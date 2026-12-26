<?php

declare(strict_types=1);

namespace Cms\Core\Services\Uploads;

use Cms\Core\Interfaces\UploadInterface;
use Cms\Core\Models\Upload;
use Cms\Core\Services\ImageVariantService;
use Cms\Core\Services\UploadR2EagerSyncService;
use Illuminate\Http\File as HttpFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * The write side of an upload, shared by the admin media upload and the website template importer: put the file on
 * a disk, create the upload row, and warm the preview variants with their R2 copy.
 */
final class UploadFileStore
{
    public function __construct(private readonly UploadInterface $uploads)
    {
    }

    /**
     * Write `$file` to `<folder>/<fileName>` on the disk and create the upload row. `$row` holds the caller's columns;
     * `disk`, `path` and `name` are set here, and `file_size` when the written file is smaller than the uploaded one.
     * When the row cannot be created the written file is removed again.
     *
     * @param array<string, mixed> $row
     */
    public function store(HttpFile|UploadedFile $file, string $disk, string $folder, string $fileName, array $row): Upload
    {
        $cleanedSize = $this->write($file, $disk, $folder, $fileName);
        if ($cleanedSize !== null) {
            $row['file_size'] = $cleanedSize;
        }

        try {
            return $this->uploads->create($row + ['disk' => $disk, 'path' => $folder, 'name' => $fileName]);
        } catch (Throwable $e) {
            Storage::disk($disk)->delete($folder . '/' . $fileName);

            throw $e;
        }
    }

    /**
     * Write the file, an image without its private metadata (GPS position, device, capture time).
     *
     * @return int|null the size written when metadata was removed, null when the file was written unchanged
     */
    public function write(HttpFile|UploadedFile $file, string $disk, string $folder, string $fileName): ?int
    {
        //  Explicit 0775 matches config/filesystems.php's public disk dir permission; the implicit 0755 default
        //  strips group-write, so a non-owner CLI process can't write into a dir this created.
        File::ensureDirectoryExists(Storage::disk($disk)->path($folder), 0775);

        $clean = $this->withoutPrivateMetadata($file);
        $written = $clean === null
            ? Storage::disk($disk)->putFileAs($folder, $file, $fileName)
            : Storage::disk($disk)->put($folder . '/' . $fileName, $clean);

        if (! $written) {
            throw new RuntimeException('The file could not be written to the disk.');
        }

        return $clean === null ? null : strlen($clean);
    }

    /** The cleaned bytes, or null when the file is no supported image or has nothing to remove. */
    private function withoutPrivateMetadata(HttpFile|UploadedFile $file): ?string
    {
        $stripper = new ImageMetadataStripper();
        $path = $file->getPathname();

        if (! $stripper->supports((string) file_get_contents($path, false, null, 0, ImageMetadataStripper::HEAD_BYTES))) {
            return null;
        }

        try {
            return $stripper->strip((string) file_get_contents($path));
        } catch (UnexpectedValueException $e) {
            //  A damaged image is still accepted, as before; only its metadata could not be removed.
            Log::warning('Upload image metadata could not be removed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Generate every preview variant the upload's contexts produce and, unless `$syncCloud` is false, copy the
     * original and the variants to R2 at once. Failures are logged, never thrown.
     *
     * @return list<string> the storage paths written: the original first, then each variant
     */
    public function warmPreview(Upload $upload, bool $syncCloud = true): array
    {
        $paths = [$upload->getTargetFile()];

        try {
            $variants = app(ImageVariantService::class);
            // Original first (already on disk), then every variant this upload's contexts actually produce.
            foreach ($variants->contextsForUpload($upload) as $context) {
                foreach ($variants->ensureContext($upload, $context) as $variant) {
                    if (($variant['status'] ?? null) === 'ready' && ! empty($variant['path'])) {
                        $paths[] = $variant['path'];
                    }
                }
            }

            if ($syncCloud) {
                $this->syncCloud($upload, $paths);
            }
        } catch (Throwable $e) {
            Log::warning('Upload preview variant warmup failed', ['upload_id' => $upload->id, 'error' => $e->getMessage()]);
        }

        return $paths;
    }

    /** Copy storage paths of an upload to R2 now (smallest first, inside the request, as the admin upload does). */
    public function syncCloud(Upload $upload, array $paths): void
    {
        app(UploadR2EagerSyncService::class)->syncEagerly($upload->id, $paths, $upload->disk ?: 'public');
    }
}
