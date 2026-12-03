<?php

namespace Edalzell\StatamicFeatures;

use Edalzell\Features\Extension;
use Edalzell\Features\Features as LaravelFeature;
use Edalzell\StatamicFeatures\Attributes\AllowOn;
use Illuminate\Console\Command;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Fieldset;
use Statamic\Facades\YAML;
use Statamic\Query\Scopes\Scope;
use Statamic\Statamic;

class Extensions extends Extension
{
    /** @var array<string, string> slug => root path */
    private array $booted = [];

    /**
     * Deferred until every provider has booted. Statamic runs its booted callbacks once, while the app boots,
     * so a feature booted later adds its middleware right away instead of leaving a callback for the next app.
     */
    public function boot(LaravelFeature $laravelFeature): void
    {
        $feature = new Feature($laravelFeature);

        $this->bootSerializableClasses($feature);

        $feature->app()->booted(fn () => $this->bootFeature($feature));

        Statamic::hasBooted()
            ? $this->bootMiddlewareGroups($feature)
            : Statamic::booted(fn () => $this->bootMiddlewareGroups($feature));
    }

    public function routeGroups(): array
    {
        return [
            'actions' => $this->loadActionRoutes(...),
            'cp' => $this->loadCpRoutes(...),
            'web' => $this->loadWebRoutes(...),
        ];
    }

    /**
     * @param  class-string<Scope>  $scope
     * @return array<int, class-string>
     */
    private function allowedOn(string $scope): array
    {
        return collect((new ReflectionClass($scope))->getAttributes(AllowOn::class))
            ->flatMap(fn (ReflectionAttribute $attribute) => $attribute->newInstance()->repositories)
            ->all();
    }

    private function alreadyBooted(Feature $feature): bool
    {
        $path = $this->booted[$slug = $feature->slug()] ?? null;

        throw_if(
            ! is_null($path) && $path !== $feature->rootPath(),
            new RuntimeException("Features at [{$path}] and [{$feature->rootPath()}] both have the slug [{$slug}]."),
        );

        $this->booted[$slug] ??= $feature->rootPath();

        return ! is_null($path);
    }

    private function bootAssets(Feature $feature): static
    {
        $publishables = $feature->publishables();
        $scripts = $feature->scripts();
        $stylesheets = $feature->stylesheets();
        $vite = $feature->vite();

        if (! empty($publishables)) {
            $this->publish($feature, array_map(fn (string $to) => $feature->publicPath($to), $publishables));
        }

        collect($scripts)->each(fn (string $path) => Statamic::script($feature->slug(), $this->publishAsset($feature, $path, 'js')));
        collect($stylesheets)->each(fn (string $path) => Statamic::style($feature->slug(), $this->publishAsset($feature, $path, 'css')));

        if (! is_null($vite)) {
            $this->registerVite($feature, $vite);
        }

        if (! empty([...$publishables, ...$scripts, ...$stylesheets]) || ! is_null($vite)) {
            Statamic::afterInstalled(fn (Command $command) => $this->publishAssets($feature, $command));
        }

        return $this;
    }

    private function bootBlueprints(Feature $feature): static
    {
        if (File::isDirectory($path = $feature->pathTo('resources/blueprints'))) {
            Blueprint::addNamespace($feature->slug(), $path);
        }

        return $this;
    }

    private function bootExtensions(Feature $feature): static
    {
        $feature->extensions()->each(fn (string $extension) => $extension::register());

        return $this;
    }

    private function bootFeature(Feature $feature): void
    {
        if ($this->alreadyBooted($feature)) {
            return;
        }

        $this
            ->bootBlueprints($feature)
            ->bootExtensions($feature)
            ->bootFieldsets($feature)
            ->bootGlobalBlueprints($feature)
            ->bootQueryScopes($feature)
            ->bootAssets($feature)
            ->bootUpdateScripts($feature);
    }

    private function bootFieldsets(Feature $feature): static
    {
        if (File::isDirectory($path = $feature->pathTo('resources/fieldsets'))) {
            Fieldset::addNamespace($feature->slug(), $path);
        }

        return $this;
    }

    private function bootGlobalBlueprints(Feature $feature): static
    {
        $feature->globalBlueprints()->each(fn (string $path, string $handle) => Blueprint::setFallback(
            "globals.{$handle}",
            fn () => Blueprint::make()->setContents(YAML::file($path)->parse()),
        ));

        return $this;
    }

    private function bootMiddlewareGroups(Feature $feature): static
    {
        $router = $feature->app()->make(Router::class);

        collect($feature->middlewareGroups('statamic.middleware_groups'))
            ->each(fn (array $middleware, string $group) => collect($middleware)
                ->each(fn (string $class) => $router->pushMiddlewareToGroup($group, $class)));

        // Reversed, so the group ends up in the order they are listed.
        collect($feature->middlewareGroups('statamic.prepend_middleware_groups'))
            ->each(fn (array $middleware, string $group) => collect($middleware)
                ->reverse()
                ->each(fn (string $class) => $router->prependMiddlewareToGroup($group, $class)));

        return $this;
    }

    private function bootQueryScopes(Feature $feature): static
    {
        $feature->scopes()->each(fn (string $scope) => collect($this->allowedOn($scope))
            ->each(fn (string $repository) => $repository::allowQueryScope($scope)));

        return $this;
    }

    private function bootSerializableClasses(Feature $feature): static
    {
        $existing = config('cache.serializable_classes');

        if (is_null($existing) || $existing === true) {
            return $this;
        }

        config([
            'cache.serializable_classes' => array_merge(
                is_array($existing) ? $existing : [],
                $feature->serializableClasses(),
            ),
        ]);

        return $this;
    }

    private function bootUpdateScripts(Feature $feature): static
    {
        if (($scripts = $feature->updateScripts())->isEmpty() || is_null($addon = $feature->addon())) {
            return $this;
        }

        $scripts->each(fn (string $script) => $script::register($addon->package()));

        return $this;
    }

    private function loadActionRoutes(string $path, LaravelFeature $laravelFeature): void
    {
        Statamic::pushActionRoutes(fn () => Route::prefix($laravelFeature->slug())->group($path));
    }

    private function loadCpRoutes(string $path): void
    {
        Statamic::pushCpRoutes(fn () => Route::group([], $path));
    }

    private function loadWebRoutes(string $path): void
    {
        Statamic::pushWebRoutes(fn () => Route::group([], $path));
    }

    /**
     * @param  array<string, string>  $paths
     */
    private function publish(Feature $feature, array $paths): void
    {
        (new ReflectionMethod($feature->provider(), 'publishes'))->invoke($feature->provider(), $paths, $feature->slug());
    }

    private function publishAsset(Feature $feature, string $path, string $folder): string
    {
        throw_unless(
            is_file($path),
            new RuntimeException("Asset [{$path}] of feature [{$feature->slug()}] does not exist."),
        );

        $this->publish($feature, [$path => $feature->publicPath("{$folder}/".basename($path))]);

        return basename($path).'?v='.filemtime($path);
    }

    private function publishAssets(Feature $feature, Command $command): void
    {
        $command->call('vendor:publish', ['--force' => true, '--tag' => $feature->slug()]);
    }

    /**
     * @param  array<string, mixed>|string|array<int, string>  $config
     */
    private function registerVite(Feature $feature, array|string $config): void
    {
        if (is_string($config) || ! Arr::isAssoc($config)) {
            $config = ['input' => $config];
        }

        $publicDirectory = $config['publicDirectory'] ?? 'public';
        $buildDirectory = $config['buildDirectory'] ?? 'build';
        $slug = $feature->slug();

        $this->publish($feature, [
            $feature->pathTo("{$publicDirectory}/{$buildDirectory}").'/' => public_path("vendor/{$slug}/{$buildDirectory}/"),
        ]);

        Statamic::vite($slug, [
            'hotFile' => $config['hotFile'] ?? $feature->pathTo("{$publicDirectory}/hot"),
            'buildDirectory' => "vendor/{$slug}/{$buildDirectory}",
            'input' => $config['input'],
        ]);
    }
}
