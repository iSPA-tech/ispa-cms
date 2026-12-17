<?php

declare(strict_types=1);

use App\Support\Themes\SiteTheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->projects = storage_path('framework/testing/make-theme-render-' . bin2hex(random_bytes(4)));
    mkdir($this->projects, 0755, true);
    SiteTheme::useProjectsPath($this->projects);
});

afterEach(function () {
    SiteTheme::useProjectsPath(null);
    File::deleteDirectory($this->projects);
});

it('renders the home page of a new theme through its host', function () {
    Artisan::call('cms:make-theme', ['name' => 'Parish', '--host' => 'MyParish']);
    $this->withoutVite();
    config(['ispa-cms.folder' => 'MyParish::']);
    View::addNamespace('MyParish', [$this->projects . '/MyParish/views', $this->projects . '/Parish/views']);
    app('translator')->addNamespace('theme', $this->projects . '/Parish/lang');
    app()->setLocale('vi');

    $html = view('MyParish::index', ['posts' => collect()])->render();

    expect($html)->toContain('Chưa có bài viết nào')
        ->toContain('text-site-ink-900')
        ->toMatch('/<html[^>]*lang="vi"/');
});
