<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates;

use App\Support\SiteTemplates\SiteTemplateException;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Models\Upload;
use Cms\Core\Services\StorageReconciliationService;
use Cms\Core\Services\Uploads\UploadFileStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Moves pictures between a website template pack (`media/<file>`) and the media centre.
 *
 * An import stores the file the way the admin media upload does (same folder layout, same upload row, same preview
 * variants and R2 copy) and attaches it to the record that uses it, so an orphan purge keeps it. Uploads are keyed
 * by the SHA-256 of the file: importing the same picture again reuses the upload.
 */
final class TemplateMedia
{
    /** Key of the content hash inside the upload's `custom` column. */
    public const HASH_KEY = 'template_media_sha256';

    /** Category of the upload/target pivot row, the same one the page editor uses for pictures inside content. */
    public const TARGET_CATEGORY = 'content';

    private const MIME = [
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif',
    ];

    public function __construct(private readonly UploadFileStore $store, private readonly StorageReconciliationService $storage)
    {
    }

    /** Import a pack file, copy a new upload to R2 at once, and return the public URL. */
    public function import(string $packDir, string $relative, string $ownerType, int $ownerId): string
    {
        $result = $this->importDetailed($packDir, $relative, $ownerType, $ownerId);
        $this->syncToCloud([$result]);

        return $result['url'];
    }

    /**
     * Import without the R2 copy, for a caller that runs inside a transaction: it calls {@see syncToCloud()} after the
     * commit, or {@see discard()} when the import fails.
     *
     * @return array{url: string, created: bool, disk: string, files: list<string>, upload_id: int}
     *         `files` are the storage paths a new upload wrote (original and variants); empty for a reused upload.
     */
    public function importDetailed(string $packDir, string $relative, ?string $ownerType = null, ?int $ownerId = null): array
    {
        $file = $this->packFile($packDir, $relative);
        $hash = hash_file('sha256', $file);
        $created = false;
        $files = [];

        $upload = $this->findByHash($hash);
        if ($upload === null) {
            $upload = $this->create($file, $relative, $hash);
            // Written paths are known before anything else can fail: the original first, then each variant.
            $files = $this->store->warmPreview($upload, false);
            $created = true;
        }

        if ($ownerType !== null && $ownerId !== null) {
            try {
                $this->attach($upload, $ownerType, $ownerId);
            } catch (\Throwable $e) {
                // The caller never sees this upload, so its files are removed here.
                $this->discard([['disk' => $upload->disk ?: 'public', 'files' => $files]]);

                throw $e;
            }
        }

        return [
            'url' => $upload->url,
            'created' => $created,
            'disk' => $upload->disk ?: 'public',
            'files' => $files,
            'upload_id' => (int) $upload->id,
        ];
    }

    /**
     * Copy the file behind a media URL into `<packDir>/media` and return `media/<file>`. A URL that is not an upload of
     * this site comes back unchanged.
     */
    public function export(string $url, string $packDir): string
    {
        $upload = $this->uploadForUrl($url);
        if ($upload === null) {
            return $url;
        }

        $disk = Storage::disk($upload->disk ?: 'public');
        $source = $upload->getTargetFile();
        if (! $disk->exists($source)) {
            return $url;
        }
        $bytes = $disk->get($source);
        $hash = hash('sha256', $bytes);

        $name = basename((string) ($upload->name_alias ?: $upload->name));
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?: 'image';
        $dir = rtrim($packDir, '/') . '/media';
        File::ensureDirectoryExists($dir);
        if (is_file($dir . '/' . $name) && hash_file('sha256', $dir . '/' . $name) !== $hash) {
            $name = substr($hash, 0, 8) . '-' . $name;
        }
        file_put_contents($dir . '/' . $name, $bytes);

        return 'media/' . $name;
    }

    /** Whether a `media/<file>` of the pack exists and may be imported. */
    public function exists(string $packDir, string $relative): bool
    {
        try {
            $this->packFile($packDir, $relative);

            return true;
        } catch (SiteTemplateException) {
            return false;
        }
    }

    private function packFile(string $packDir, string $relative): string
    {
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (! str_starts_with($relative, 'media/') || str_contains($relative, '..') || str_contains($relative, '\\')
            || ! isset(self::MIME[$extension])) {
            throw new SiteTemplateException('media_path_invalid', "Media path is not allowed: {$relative}");
        }
        $file = rtrim($packDir, '/') . '/' . $relative;
        $real = realpath($file);
        $root = realpath(rtrim($packDir, '/') . '/media');
        if ($real === false || $root === false || ! str_starts_with($real, $root . DIRECTORY_SEPARATOR) || ! is_file($real)) {
            throw new SiteTemplateException('media_missing', "Media file is missing: {$relative}");
        }

        return $real;
    }

    private function findByHash(string $hash): ?Upload
    {
        $upload = Upload::query()->where('custom->' . self::HASH_KEY, $hash)->orderBy('id')->first();

        // An upload whose file is gone cannot be reused.
        return $upload !== null && Storage::disk($upload->disk ?: 'public')->exists($upload->getTargetFile()) ? $upload : null;
    }

    private function create(string $file, string $relative, string $hash): Upload
    {
        // Same disk, folder layout and row as the admin upload by type.
        $disk = (string) config('filesystems.default', 'public');
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        $name = str(pathinfo($relative, PATHINFO_FILENAME))->slug() . '-' . substr($hash, 0, 12) . '.' . $extension;
        $size = @getimagesize($file);

        $upload = $this->store->store(new \Illuminate\Http\File($file), $disk, 'image/' . now()->format('Y/m'), $name, [
            'type' => 'image',
            'name_alias' => pathinfo($relative, PATHINFO_BASENAME),
            'extension' => $extension,
            'file_size' => filesize($file),
            'mime_type' => self::MIME[$extension],
            'user_id' => auth()->id(),
            'target_folder' => 'images',
            'category' => 'images',
            'main' => false,
            'dimensions' => ['width' => $size[0] ?? 0, 'height' => $size[1] ?? 0],
            'config' => ['requiredLogin' => false, 'allowComment' => false, 'featured' => false, 'showApi' => false, 'roles' => []],
            'custom' => ['view' => 0, 'downloaded' => 0, 'priority' => 0, self::HASH_KEY => $hash],
        ]);

        try {
            event(new AuditLogEvent('upload.image', $upload->toArray(), Upload::class, $upload->id, 'fa fa-cloud-upload', 'success'));
        } catch (\Throwable $e) {
            report($e);
        }

        return $upload;
    }

    /**
     * Copy the files of newly created uploads to R2. Run it after the commit of the import that created them.
     *
     * @param list<array{disk: string, files: list<string>, upload_id: int}> $created
     */
    public function syncToCloud(array $created): void
    {
        foreach ($created as $entry) {
            $upload = $entry['files'] === [] ? null : Upload::query()->find($entry['upload_id']);
            if ($upload !== null) {
                $this->store->syncCloud($upload, $entry['files']);
            }
        }
    }

    /**
     * Delete the files of uploads whose import failed: the recorded paths, and any variant a half-finished warm-up
     * left next to the original.
     *
     * @param list<array{disk: string, files: list<string>}> $created
     */
    public function discard(array $created): void
    {
        foreach ($created as $entry) {
            $disk = $entry['disk'];
            $paths = $entry['files'];
            if ($paths !== []) {
                $paths = array_merge($paths, $this->storage->filesForBasePath($paths[0], $disk));
            }
            foreach (array_unique($paths) as $path) {
                Storage::disk($disk)->delete($path);
            }
        }
    }

    private function attach(Upload $upload, string $ownerType, int $ownerId): void
    {
        DB::table(\Cms\Core\Constants\CoreTableConstant::UPLOAD_TARGET_PIVOT)->updateOrInsert(
            [
                'upload_id' => $upload->id, 'target_type' => $ownerType, 'target_id' => $ownerId,
                'category' => self::TARGET_CATEGORY,
            ],
            ['main' => false, 'order' => 0],
        );
    }

    /** The upload behind a public URL of this site (local `/storage/...` or the CDN base), if any. */
    private function uploadForUrl(string $url): ?Upload
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $relative = null;
        if (($pos = strpos($path, '/storage/')) !== false) {
            $relative = substr($path, $pos + strlen('/storage/'));
        } else {
            $cdn = (string) config('filesystems.disks.r2.url');
            if ($cdn !== '' && str_starts_with($url, rtrim($cdn, '/') . '/')) {
                $relative = ltrim(substr($url, strlen(rtrim($cdn, '/'))), '/');
            }
        }
        if ($relative === null || $relative === '') {
            return null;
        }

        return Upload::query()->where('path', dirname($relative))->where('name', basename($relative))->first();
    }
}
