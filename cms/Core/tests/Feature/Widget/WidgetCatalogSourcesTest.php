<?php

declare(strict_types=1);

use Cms\Core\Services\Widget\Catalog\WidgetCatalogSources;
use Illuminate\Support\Facades\File;

uses(Cms\Core\Tests\TestCase::class);

// Publishers are the core catalog plus every project folder that ships one; the core names no project.

beforeEach(function (): void {
    $this->projectsRoot = sys_get_temp_dir() . '/catalog-projects-' . uniqid();
    foreach (['Zeta/Database/Seeders/exported', 'Alpha/Database/Seeders/exported', 'NoCatalog/views'] as $dir) {
        File::ensureDirectoryExists($this->projectsRoot . '/' . $dir);
    }
    config(['ispa-cms.widget_catalog_projects_path' => $this->projectsRoot, 'ispa-cms.widget_catalog_templates_path' => $this->projectsRoot . '/no-templates']);
});

afterEach(function (): void {
    File::deleteDirectory($this->projectsRoot);
});

it('lists the core catalog first, then every project that ships a catalog', function (): void {
    expect(WidgetCatalogSources::publishers())->toBe([WidgetCatalogSources::ISPA, 'Alpha', 'Zeta'])
        ->and(WidgetCatalogSources::directory('Zeta'))->toBe($this->projectsRoot . '/Zeta/Database/Seeders/exported');
});

it('lets a project without a catalog yet receive its first export, and refuses unknown publishers', function (): void {
    expect(WidgetCatalogSources::directory('NoCatalog'))->toBe($this->projectsRoot . '/NoCatalog/Database/Seeders/exported');
    expect(fn () => WidgetCatalogSources::directory('Missing'))->toThrow(InvalidArgumentException::class);
    expect(fn () => WidgetCatalogSources::directory('../Zeta'))->toThrow(InvalidArgumentException::class);
});

it('lists a website template catalog from site-templates/<Name>/widgets/catalog under the template name', function (): void {
    $templates = sys_get_temp_dir() . '/catalog-templates-' . uniqid();
    File::ensureDirectoryExists($templates . '/Sample/widgets/catalog');
    File::put($templates . '/Sample/template.json', '{}');
    File::ensureDirectoryExists($templates . '/Draft');
    File::put($templates . '/Draft/template.json', '{}');
    config(['ispa-cms.widget_catalog_templates_path' => $templates]);
    try {
        expect(WidgetCatalogSources::publishers())->toBe([WidgetCatalogSources::ISPA, 'Alpha', 'Zeta', 'Sample'])
            ->and(WidgetCatalogSources::directory('Sample'))->toBe($templates . '/Sample/widgets/catalog')
            // A template without a catalog yet receives its first export there.
            ->and(WidgetCatalogSources::directory('Draft'))->toBe($templates . '/Draft/widgets/catalog')
            ->and(WidgetCatalogSources::isTemplatePublisher('Sample'))->toBeTrue()
            ->and(WidgetCatalogSources::isTemplatePublisher('Draft'))->toBeTrue()
            ->and(WidgetCatalogSources::isTemplatePublisher('Zeta'))->toBeFalse()
            ->and(WidgetCatalogSources::isTemplatePublisher(WidgetCatalogSources::ISPA))->toBeFalse();
    } finally {
        File::deleteDirectory($templates);
    }
});

it('keeps website template sources out of the project folders', function (): void {
    config(['ispa-cms.widget_catalog_projects_path' => null, 'ispa-cms.widget_catalog_templates_path' => null]);
    $templates = array_map('basename', glob(base_path('site-templates/*'), GLOB_ONLYDIR) ?: []);

    expect(array_intersect($templates, get_project_list()))->toBe([]);
    foreach ($templates as $name) {
        if (is_dir(base_path("site-templates/{$name}/widgets/catalog"))) {
            expect(WidgetCatalogSources::isTemplatePublisher($name))->toBeTrue();
        }
    }
});
