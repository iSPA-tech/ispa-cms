<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\TemplateCssBuilder;
use App\Support\Themes\SiteTheme;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\SiteTemplates\SiteTemplatePackageBuilder;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Throwable;

/**
 * `cms:site-template-dev {name} {--css} {--off}`: shows a template's source on the local site while it is being made. It
 * links `storage/app/runtime-templates/<Name>/dev` to `site-templates/<Name>` and makes version `dev` active; the state
 * that was active before is kept next to the link, and `--off` puts it back. With `--css` it also builds the template
 * stylesheets and publishes them as the `dev` version of the template's runtime assets, so the site loads them as it
 * does for a downloaded version; run it again after a change of classes. `--off` removes those assets. Local only.
 */
final class SiteTemplateDevCommand extends Command
{
    private const PREVIOUS_FILE = '.dev-previous.json';

    protected $signature = 'cms:site-template-dev {name : Template name in site-templates/} {--css : Build the template stylesheets and publish them for the dev version} {--off : Remove the link and restore the template that was active before}';

    protected $description = 'Use a website template source on the local site (APP_ENV=local only)';

    public function handle(): int
    {
        if (! $this->laravel->environment('local')) {
            $this->error('cms:site-template-dev works only with APP_ENV=local.');

            return self::FAILURE;
        }
        $name = (string) $this->argument('name');
        if (preg_match(SiteTheme::NAME_PATTERN, $name) !== 1) {
            $this->error("\"{$name}\" is not a template name.");

            return self::FAILURE;
        }

        try {
            return $this->option('off') ? $this->off($name) : $this->on($name);
        } catch (SiteTemplateException $e) {
            $this->error($e->code() . ': ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    private function on(string $name): int
    {
        $source = SiteTemplatePackageBuilder::sourceDir($name);
        $folder = RuntimeTemplates::root() . '/' . $name;
        $link = RuntimeTemplates::versionDir($name, 'dev');
        if (file_exists($link) && ! is_link($link)) {
            $this->error("{$link} exists and is not a link; nothing was changed.");

            return self::FAILURE;
        }
        if (! is_dir($folder) && ! @mkdir($folder, 0755, true) && ! is_dir($folder)) {
            $this->error("Cannot create {$folder}.");

            return self::FAILURE;
        }

        $active = RuntimeTemplates::active();
        $alreadyOn = $active !== null && $active['template'] === $name && $active['version'] === 'dev';
        if (! $alreadyOn) {
            // Kept once: running the command again never replaces the state to restore with the dev state itself.
            file_put_contents($folder . '/' . self::PREVIOUS_FILE, json_encode($active, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
        if (is_link($link)) {
            unlink($link);
        }
        if (! @symlink($source, $link)) {
            $this->error("Cannot link {$link} to {$source}.");

            return self::FAILURE;
        }

        RuntimeTemplates::writeActive([
            'template' => $name,
            'version' => 'dev',
            'previous' => $alreadyOn ? $active['previous'] : ($active === null ? null : ['template' => $active['template'], 'version' => $active['version']]),
            'state_hash' => null,
        ]);
        $this->info("{$name} (dev) is active: the site renders site-templates/{$name}. Turn it off with --off.");
        if ($this->option('css')) {
            $this->publishCss($name, $source);
        } else {
            $this->line('The template stylesheets are not built; add --css to build and load them.');
        }

        return self::SUCCESS;
    }

    private function off(string $name): int
    {
        $folder = RuntimeTemplates::root() . '/' . $name;
        $link = RuntimeTemplates::versionDir($name, 'dev');
        $active = RuntimeTemplates::active();
        if ($active !== null && $active['template'] === $name && $active['version'] === 'dev') {
            $saved = is_file($folder . '/' . self::PREVIOUS_FILE) ? json_decode((string) file_get_contents($folder . '/' . self::PREVIOUS_FILE), true) : null;
            RuntimeTemplates::writeActive(is_array($saved) ? $saved : null);
        }
        if (is_link($link)) {
            unlink($link);
        }
        RuntimeAssets::remove(RuntimeAssets::TEMPLATES_FOLDER . '/' . $name, 'dev');
        @unlink($folder . '/' . self::PREVIOUS_FILE);
        @rmdir($folder);

        $restored = RuntimeTemplates::active();
        $this->info($restored === null ? 'No website template is active now.' : "Restored {$restored['template']} {$restored['version']}.");

        return self::SUCCESS;
    }

    /** Build the stylesheets into a temporary folder and publish them; a failed build only warns, the link stays. */
    private function publishCss(string $name, string $source): void
    {
        $files = new Filesystem();
        $tmp = storage_path('framework/site-template-dev-' . bin2hex(random_bytes(6)));
        try {
            foreach ($this->laravel->make(TemplateCssBuilder::class)->build($source) as $relative => $bytes) {
                $files->ensureDirectoryExists(dirname($tmp . '/' . $relative));
                $files->put($tmp . '/' . $relative, $bytes);
            }
            RuntimeAssets::publish(RuntimeAssets::TEMPLATES_FOLDER . '/' . $name, 'dev', $tmp);
            $this->info('The template stylesheets are built and loaded.');
        } catch (Throwable $e) {
            $this->warn('The template stylesheets could not be built: ' . $e->getMessage());
        } finally {
            $files->deleteDirectory($tmp);
        }
    }
}
