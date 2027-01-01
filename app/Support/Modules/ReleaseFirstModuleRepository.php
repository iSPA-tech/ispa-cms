<?php

declare(strict_types=1);

namespace App\Support\Modules;

use Illuminate\Support\Str;
use Nwidart\Modules\Contracts\ActivatorInterface;
use Nwidart\Modules\Laravel\LaravelFileRepository;

/**
 * Module repository where the release modules folder always wins.
 *
 * nwidart keys scanned modules by lower-cased name and lets the last scan path
 * overwrite earlier ones, so a runtime folder carrying a release module's name
 * would replace it (path, views, config, routes). This repository rescans the
 * release folder after the parent scan and puts the release entry back.
 *
 * Exception: when {@see RuntimePrecedence} prefers the runtime copy
 * of a release module (listed in runtime_modules.json, newer, compatible with
 * the release Core, placed by the installer), the runtime entry is used.
 */
class ReleaseFirstModuleRepository extends LaravelFileRepository
{
    /** @var array<string, \Nwidart\Modules\Module> Resolved modules, kept like the parent cache. */
    private static array $resolved = [];

    /**
     * The same for the one application of a test, which may use its own folders and its own activator: what the list was
     * read with, and the list. Without it each lookup reads every module.json again, which was 36,000 opened files and
     * most of the time of a test.
     *
     * @var array{0: array{0: array<int, string>, 1: ActivatorInterface}, 1: array<string, \Nwidart\Modules\Module>}|null
     */
    private ?array $resolvedInTest = null;

    /**
     * Scan all module paths; a module found in the release folder is never replaced by another path.
     *
     * @return array<string, \Nwidart\Modules\Module>
     */
    public function scan(): array
    {
        $test = $this->app->runningUnitTests() ? [$this->getScanPaths(), $this->app->make(ActivatorInterface::class)] : null;
        if ($test === null && self::$resolved !== []) {
            return self::$resolved;
        }
        if ($test !== null && $this->resolvedInTest !== null && $this->resolvedInTest[0] === $test) {
            return $this->resolvedInTest[1];
        }

        // The parent's scan, except that a module.json that is not a JSON object with a name is skipped instead of
        // stopping the boot: a broken runtime copy must leave the release copy running.
        $modules = [];
        foreach ($this->getScanPaths() as $path) {
            foreach ($this->getFiles()->glob("{$path}/module.json") ?: [] as $manifest) {
                $name = self::manifestName($manifest);
                if ($name !== null) {
                    $modules[strtolower($name)] = $this->createModule($this->app, $name, dirname($manifest));
                }
            }
        }

        $pattern = Str::finish($this->getPath(), '/*') . '/module.json';
        foreach ($this->getFiles()->glob($pattern) ?: [] as $manifest) {
            $name = self::manifestName($manifest);
            if (! is_string($name) || $name === '') {
                continue;
            }
            $key = strtolower($name);
            $directory = dirname($manifest);
            if ($name === basename($directory) && RuntimePrecedence::preferRuntime($this->app->basePath(), $name)) {
                $runtime = RuntimeModules::location($this->app->basePath()) . DIRECTORY_SEPARATOR . $name;
                if (! isset($modules[$key]) || $modules[$key]->getPath() !== $runtime) {
                    $modules[$key] = $this->createModule($this->app, $name, $runtime);
                }

                continue;
            }
            if (isset($modules[$key]) && $modules[$key]->getPath() !== $directory) {
                $modules[$key] = $this->createModule($this->app, $name, $directory);
            }
        }

        if ($test !== null) {
            $this->resolvedInTest = [$test, $modules];
        }

        return self::$resolved = $modules;
    }

    /**
     * The `name` of a module.json, or null when the file is not a JSON object with a non-empty name.
     */
    private static function manifestName(string $manifest): ?string
    {
        $json = json_decode((string) @file_get_contents($manifest), true);
        $name = is_array($json) ? ($json['name'] ?? null) : null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Drop the parent's per-process module list and this repository's static scan cache.
     *
     * A long-lived queue worker calls this after placing a module so the next lookup scans the folders again.
     */
    public function resetModules(): static
    {
        self::$resolved = [];
        $this->resolvedInTest = null;

        return parent::resetModules();
    }
}
