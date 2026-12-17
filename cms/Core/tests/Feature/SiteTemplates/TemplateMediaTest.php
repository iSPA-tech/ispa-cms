<?php

use App\Support\SiteTemplates\SiteTemplateException;
use Cms\Core\Models\Upload;
use Cms\Core\Services\OrphanUploadPurgeService;
use Cms\Core\Services\SiteTemplates\TemplateMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

uses(\Tests\TestCase::class);
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('filesystems.default', 'public');
    Storage::fake('public');
    $this->pack = base_path('tests/Fixtures/site-templates/Valid');
});

it('stores a pack file like the admin upload and attaches it to its owner', function () {
    $url = app(TemplateMedia::class)->import($this->pack, 'media/photo.jpg', 'Cms\Content\Models\Post', 41);

    $upload = Upload::query()->sole();
    expect($url)->toBe($upload->url)
        ->and($upload->type)->toBe('image')
        ->and($upload->disk)->toBe('public')
        ->and($upload->path)->toStartWith('image/')
        ->and($upload->name_alias)->toBe('photo.jpg')
        ->and($upload->custom[TemplateMedia::HASH_KEY])->toBe(hash_file('sha256', $this->pack . '/media/photo.jpg'));
    Storage::disk('public')->assertExists($upload->getTargetFile());
    expect(DB::table('upload_target_pivot')->where(['upload_id' => $upload->id, 'target_id' => 41])->count())->toBe(1);
});

it('reuses the upload for the same file and attaches each owner once', function () {
    $media = app(TemplateMedia::class);
    $first = $media->import($this->pack, 'media/photo.jpg', 'Cms\Content\Models\Post', 1);
    $again = $media->import($this->pack, 'media/photo.jpg', 'Cms\Content\Models\Post', 1);
    $other = $media->import($this->pack, 'media/photo.jpg', 'Cms\Content\Models\Post', 2);

    expect(Upload::query()->count())->toBe(1)
        ->and([$again, $other])->each->toBe($first)
        ->and(DB::table('upload_target_pivot')->count())->toBe(2);
});

it('keeps an attached upload when an orphan purge runs, and purges it once nothing uses it', function () {
    app(TemplateMedia::class)->import($this->pack, 'media/photo.jpg', 'Cms\Content\Models\Post', 7);
    $upload = Upload::query()->sole();

    expect(app(OrphanUploadPurgeService::class)->purgeIfOrphan($upload))->toBeFalse();
    expect(Upload::query()->count())->toBe(1);
});

it('refuses paths outside media, other types and missing files', function (string $relative) {
    app(TemplateMedia::class)->import($this->pack, $relative, 'Cms\Content\Models\Post', 1);
})->with(['media/../template.json', 'template.json', 'media/logo.svg', 'media/missing.jpg', '/etc/passwd'])
    ->throws(SiteTemplateException::class);

it('exports an upload back into the pack as media/<file> and leaves foreign URLs alone', function () {
    $media = app(TemplateMedia::class);
    $url = $media->import($this->pack, 'media/photo.jpg', 'Cms\Content\Models\Post', 1);
    $out = sys_get_temp_dir() . '/tpl-media-' . uniqid();

    try {
        expect($media->export($url, $out))->toBe('media/photo.jpg')
            ->and(file_get_contents($out . '/media/photo.jpg'))->toBe(file_get_contents($this->pack . '/media/photo.jpg'))
            ->and($media->export('https://example.com/a.jpg', $out))->toBe('https://example.com/a.jpg');
    } finally {
        File::deleteDirectory($out);
    }
});
