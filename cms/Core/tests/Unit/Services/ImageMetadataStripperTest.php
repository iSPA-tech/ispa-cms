<?php

declare(strict_types=1);

uses(\Cms\Core\Tests\TestCase::class, \Illuminate\Foundation\Testing\RefreshDatabase::class);

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Interfaces\UploadInterface;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Upload;
use Cms\Core\Services\Uploads\ImageMetadataStripper;
use Cms\Core\Services\Uploads\UploadFileStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/** A TIFF block as a phone writes it: orientation 6 and a GPS directory with latitude 10 degrees 30 minutes north. */
function gpsTiff(): string
{
    $entry = static fn (int $tag, int $type, int $count, string $value): string => pack('nnN', $tag, $type, $count) . $value;

    return "MM\0*" . pack('N', 8)
        . pack('n', 2) . $entry(0x0112, 3, 1, pack('nn', 6, 0)) . $entry(0x8825, 4, 1, pack('N', 38)) . pack('N', 0)
        . pack('n', 2) . $entry(1, 2, 2, "N\0\0\0") . $entry(2, 5, 3, pack('N', 68)) . pack('N', 0)
        . pack('N6', 10, 1, 30, 1, 0, 1);
}

function plainImage(string $format): string
{
    $image = imagecreatetruecolor(48, 32);
    for ($x = 0; $x < 48; $x++) {
        imageline($image, $x, 0, $x, 31, imagecolorallocate($image, $x * 5, 255 - $x * 5, ($x * 37) % 256));
    }
    ob_start();
    match ($format) {
        'jpg' => imagejpeg($image, null, 90),
        'png' => imagepng($image),
        'webp' => imagewebp($image, null, 90),
    };

    return (string) ob_get_clean();
}

function jpegSegment(int $marker, string $payload): string
{
    return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
}

function photoWithPrivateMetadata(string $format): string
{
    $plain = plainImage($format);

    if ($format === 'jpg') {
        return "\xFF\xD8" . jpegSegment(0xE1, "Exif\0\0" . gpsTiff())
            . jpegSegment(0xE1, "http://ns.adobe.com/xap/1.0/\0SECRET-XMP")
            . jpegSegment(0xE2, "ICC_PROFILE\0\x01\x01KEEP-ICC")
            . jpegSegment(0xE2, "MPF\0SECRET-MPF") . jpegSegment(0xED, 'SECRET-IPTC') . jpegSegment(0xFE, 'SECRET-COMMENT')
            . substr($plain, 2) . "\xFF\xD8" . jpegSegment(0xE1, "Exif\0\0" . gpsTiff()) . 'SECRET-SECOND-PICTURE';
    }

    if ($format === 'png') {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

        // The signature and IHDR take the first 33 bytes.
        return substr($plain, 0, 33) . $chunk('eXIf', gpsTiff()) . $chunk('tEXt', "Comment\0SECRET-TEXT") . substr($plain, 33);
    }

    $chunk = static fn (string $type, string $data): string => $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 ? "\0" : '');
    $body = $chunk('VP8X', "\x0C\0\0\0" . substr(pack('V', 47), 0, 3) . substr(pack('V', 31), 0, 3))
        . substr($plain, 12) . $chunk('EXIF', gpsTiff()) . $chunk('XMP ', 'SECRET-XMP');

    return 'RIFF' . pack('V', strlen($body) + 4) . 'WEBP' . $body;
}

/** @return list<int> */
function imagePixels(string $bytes): array
{
    $image = imagecreatefromstring($bytes);
    $pixels = [];
    for ($y = 0; $y < imagesy($image); $y++) {
        for ($x = 0; $x < imagesx($image); $x++) {
            $pixels[] = imagecolorat($image, $x, $y);
        }
    }

    return $pixels;
}

test('private metadata goes, the picture and its rotation stay', function (string $format) {
    $photo = photoWithPrivateMetadata($format);
    $clean = (new ImageMetadataStripper())->strip($photo);

    expect($photo)->toContain(pack('N6', 10, 1, 30, 1, 0, 1))
        ->and($clean)->toBeString()
        ->and($clean)->not->toContain(pack('N6', 10, 1, 30, 1, 0, 1))
        ->and($clean)->not->toContain('SECRET')
        ->and($clean)->toContain(pack('nnNn', 0x0112, 3, 1, 6))
        ->and(imagePixels($clean))->toBe(imagePixels($photo))
        ->and((new ImageMetadataStripper())->strip($clean))->toBeNull();
})->with(['jpg', 'png', 'webp']);

test('PHP reads the rotation but no position from a cleaned jpeg, and the colour profile is kept', function () {
    $read = static fn (string $bytes): array => exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes)) ?: [];
    $photo = photoWithPrivateMetadata('jpg');
    $clean = (new ImageMetadataStripper())->strip($photo);

    expect($read($photo))->toHaveKey('GPSLatitude')
        ->and($read($clean))->not->toHaveKey('GPSLatitude')
        ->and($read($clean)['Orientation'])->toBe(6)
        ->and($clean)->toContain('KEEP-ICC');
});

test('a progressive jpeg with several scans keeps every pixel', function () {
    $image = imagecreatefromstring(plainImage('jpg'));
    imageinterlace($image, true);
    ob_start();
    imagejpeg($image, null, 90);
    $plain = (string) ob_get_clean();
    $photo = "\xFF\xD8" . jpegSegment(0xE1, "Exif\0\0" . gpsTiff()) . substr($plain, 2);

    expect(substr_count($plain, "\xFF\xDA"))->toBeGreaterThan(1)
        ->and(imagePixels((new ImageMetadataStripper())->strip($photo)))->toBe(imagePixels($plain));
});

test('a cut-off file is reported and other formats are left alone', function () {
    $stripper = new ImageMetadataStripper();

    expect($stripper->strip('GIF89a whatever'))->toBeNull()
        ->and($stripper->supports('%PDF-1.7 abc'))->toBeFalse()
        ->and(fn () => $stripper->strip("\xFF\xD8\xFF\xE1\xFF\xFFshort"))->toThrow(UnexpectedValueException::class);
});

test('the upload store writes the cleaned original and records its real size', function (string $format) {
    Storage::fake('public');
    $photo = photoWithPrivateMetadata($format);

    $upload = (new UploadFileStore(app(UploadInterface::class)))->store(
        UploadedFile::fake()->createWithContent('photo.' . $format, $photo),
        'public',
        'image/2026/12',
        'photo.' . $format,
        ['type' => 'image', 'mime_type' => 'image/jpeg', 'file_size' => strlen($photo)],
    );

    $stored = Storage::disk('public')->get('image/2026/12/photo.' . $format);

    expect($stored)->not->toContain('SECRET')
        ->and($stored)->not->toContain(pack('N6', 10, 1, 30, 1, 0, 1))
        ->and((int) $upload->file_size)->toBe(strlen($stored));
})->with(['jpg', 'png', 'webp']);

test('the admin media upload publishes a photo without its position', function () {
    Storage::fake('public');
    config(['filesystems.default' => 'public']);
    $staff = User::query()->create(['name' => 'Staff', 'email' => 'photo@test.local', 'password' => 'x']);
    $staff->forceFill(['type' => UserType::WEBMASTER])->save();
    $permission = Permission::query()->firstOrCreate(['group' => 'upload', 'name' => 'create'], ['title' => 'upload create']);
    $role = Role::query()->create(['name' => 'photo', 'user_id' => $staff->id]);
    $role->permissions()->attach($permission->id);
    $staff->roles()->attach($role->id);
    Sanctum::actingAs($staff);

    $file = UploadedFile::fake()->createWithContent('photo.jpg', photoWithPrivateMetadata('jpg'));
    $this->post('https://localhost/api/v2/admin/upload/image', ['file' => $file], ['Accept' => 'application/json'])->assertOk();

    $upload = Upload::query()->sole();
    $stored = Storage::disk('public')->get($upload->getTargetFile());

    expect($stored)->not->toContain('SECRET')
        ->and($stored)->not->toContain(pack('N6', 10, 1, 30, 1, 0, 1))
        ->and((int) $upload->file_size)->toBe(strlen($stored));
});

test('a file the stripper cannot read, and a file that is no image, are stored unchanged', function (string $name, string $bytes) {
    Storage::fake('public');

    (new UploadFileStore(app(UploadInterface::class)))
        ->store(UploadedFile::fake()->createWithContent($name, $bytes), 'public', 'files', $name, ['type' => 'document', 'file_size' => strlen($bytes)]);

    expect(Storage::disk('public')->get('files/' . $name))->toBe($bytes);
})->with([
    'cut-off jpeg' => ['broken.jpg', "\xFF\xD8\xFF\xE1\xFF\xFFshort"],
    'pdf' => ['paper.pdf', '%PDF-1.7 SECRET stays'],
]);
