<?php

declare(strict_types=1);

namespace Cms\Core\Services\Uploads;

use UnexpectedValueException;

/**
 * Removes private metadata (GPS position, device, capture time, XMP, IPTC, comments) from a JPEG, PNG or WebP original.
 *
 * Works on the container structure and copies the picture data byte for byte, so nothing is re-encoded and no quality
 * is lost. The colour profile stays, and so does the rotation: a phone photo that relies on the EXIF orientation gets
 * a new EXIF block holding that one tag. Data after the end of the image is dropped too, because phones append a second
 * picture there with its own EXIF. Other formats (GIF, AVIF) are left alone.
 */
final class ImageMetadataStripper
{
    /** How many leading bytes `supports()` needs. */
    public const HEAD_BYTES = 12;

    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const PNG_PRIVATE_CHUNKS = ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'];

    private const WEBP_EXIF_FLAG = 0x08;

    private const WEBP_XMP_FLAG = 0x04;

    public function supports(string $head): bool
    {
        return $this->isJpeg($head) || $this->isPng($head) || $this->isWebp($head);
    }

    /**
     * @return string|null the cleaned bytes, or null when there was nothing to remove
     *
     * @throws UnexpectedValueException when the file structure cannot be read
     */
    public function strip(string $bytes): ?string
    {
        $clean = match (true) {
            $this->isJpeg($bytes) => $this->stripJpeg($bytes),
            $this->isPng($bytes) => $this->stripPng($bytes),
            $this->isWebp($bytes) => $this->stripWebp($bytes),
            default => $bytes,
        };

        return $clean === $bytes ? null : $clean;
    }

    private function isJpeg(string $bytes): bool
    {
        return str_starts_with($bytes, "\xFF\xD8\xFF");
    }

    private function isPng(string $bytes): bool
    {
        return str_starts_with($bytes, self::PNG_SIGNATURE);
    }

    private function isWebp(string $bytes): bool
    {
        return str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP';
    }

    private function stripJpeg(string $bytes): string
    {
        $length = strlen($bytes);
        $position = 2;
        $jfif = '';
        $body = '';
        $orientation = 1;

        while ($position < $length) {
            if ($bytes[$position] !== "\xFF") {
                throw new UnexpectedValueException('JPEG marker expected.');
            }
            $position += strspn($bytes, "\xFF", $position);
            $marker = ord($bytes[$position] ?? "\x00");
            $position++;

            if ($marker === 0xD9) {
                break;
            }

            $size = $this->integer('n', $bytes, $position);
            if ($size < 2 || $position + $size > $length) {
                throw new UnexpectedValueException('JPEG segment is cut off.');
            }
            $payload = substr($bytes, $position + 2, $size - 2);
            $segment = "\xFF" . chr($marker) . substr($bytes, $position, $size);
            $position += $size;

            if ($marker === 0xE0) {
                $jfif .= $segment;
            } elseif ($marker === 0xE1 && str_starts_with($payload, "Exif\0\0")) {
                $orientation = $this->orientation(substr($payload, 6));
            } elseif (! $this->isPrivateJpegSegment($marker, $payload)) {
                $body .= $segment;
            }

            if ($marker === 0xDA) {
                // Picture data runs to the next real marker: FF00 is an escaped byte, FFD0-FFD7 are restart markers.
                $end = preg_match('/\xFF+[^\x00\xD0-\xD7\xFF]/', $bytes, $match, PREG_OFFSET_CAPTURE, $position) === 1
                    ? $match[0][1]
                    : $length;
                $body .= substr($bytes, $position, $end - $position);
                $position = $end;
            }
        }

        $exif = '';
        if ($orientation !== 1) {
            $payload = "Exif\0\0" . $this->orientationTiff($orientation);
            $exif = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
        }

        return "\xFF\xD8" . $jfif . $exif . $body . "\xFF\xD9";
    }

    /** Only the colour profile (APP2) and the Adobe colour transform (APP14) are needed to show the picture. */
    private function isPrivateJpegSegment(int $marker, string $payload): bool
    {
        return match (true) {
            $marker === 0xFE => true,
            $marker === 0xE2 => ! str_starts_with($payload, "ICC_PROFILE\0"),
            $marker === 0xEE => false,
            default => $marker >= 0xE1 && $marker <= 0xEF,
        };
    }

    private function stripPng(string $bytes): string
    {
        $length = strlen($bytes);
        $position = strlen(self::PNG_SIGNATURE);
        $header = '';
        $body = '';
        $orientation = 1;

        while ($position < $length) {
            $size = $this->integer('N', $bytes, $position);
            $type = substr($bytes, $position + 4, 4);
            if ($position + 12 + $size > $length) {
                throw new UnexpectedValueException('PNG chunk is cut off.');
            }
            $chunk = substr($bytes, $position, 12 + $size);
            $position += 12 + $size;

            if ($type === 'eXIf') {
                $orientation = $this->orientation(substr($chunk, 8, $size));
            } elseif ($type === 'IHDR') {
                $header .= $chunk;
            } elseif (! in_array($type, self::PNG_PRIVATE_CHUNKS, true)) {
                $body .= $chunk;
            }

            if ($type === 'IEND') {
                break;
            }
        }

        $exif = '';
        if ($orientation !== 1) {
            $data = 'eXIf' . $this->orientationTiff($orientation);
            $exif = pack('N', strlen($data) - 4) . $data . pack('N', crc32($data));
        }

        return self::PNG_SIGNATURE . $header . $exif . $body;
    }

    private function stripWebp(string $bytes): string
    {
        $length = min(strlen($bytes), 8 + $this->integer('V', $bytes, 4));
        $position = 12;
        $extended = null;
        $body = '';
        $orientation = 1;

        while ($position < $length) {
            $type = substr($bytes, $position, 4);
            $size = $this->integer('V', $bytes, $position + 4);
            if ($position + 8 + $size > $length) {
                throw new UnexpectedValueException('WebP chunk is cut off.');
            }
            $data = substr($bytes, $position + 8, $size);
            $position += 8 + $size + ($size % 2);

            if ($type === 'VP8X') {
                $extended = $data;
            } elseif ($type === 'EXIF') {
                $orientation = $this->orientation(str_starts_with($data, "Exif\0\0") ? substr($data, 6) : $data);
            } elseif ($type !== 'XMP ') {
                $body .= $this->webpChunk($type, $data);
            }
        }

        if ($extended !== null && $extended !== '') {
            $flags = ord($extended[0]) & ~(self::WEBP_EXIF_FLAG | self::WEBP_XMP_FLAG);
            if ($orientation !== 1) {
                $flags |= self::WEBP_EXIF_FLAG;
                $body .= $this->webpChunk('EXIF', $this->orientationTiff($orientation));
            }
            $extended[0] = chr($flags);
            $body = $this->webpChunk('VP8X', $extended) . $body;
        }

        return 'RIFF' . pack('V', strlen($body) + 4) . 'WEBP' . $body;
    }

    private function webpChunk(string $type, string $data): string
    {
        return $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 === 1 ? "\0" : '');
    }

    /** The orientation (1-8) in a TIFF block; 1, meaning "as stored", when it is missing or unreadable. */
    private function orientation(string $tiff): int
    {
        [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];

        try {
            $directory = $this->integer($long, $tiff, 4);
            $entries = $this->integer($short, $tiff, $directory);
            for ($i = 0; $i < $entries; $i++) {
                $entry = $directory + 2 + $i * 12;
                if ($this->integer($short, $tiff, $entry) === 0x0112) {
                    $value = $this->integer($short, $tiff, $entry + 8);

                    return $value >= 1 && $value <= 8 ? $value : 1;
                }
            }
        } catch (UnexpectedValueException) {
            // A broken EXIF block is dropped like any other; there is no rotation to keep.
        }

        return 1;
    }

    /** A TIFF block with one directory that holds the orientation tag and nothing else. */
    private function orientationTiff(int $orientation): string
    {
        return "MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, $orientation, 0) . pack('N', 0);
    }

    /** Read a 16-bit (`n`, `v`) or 32-bit (`N`, `V`) number. */
    private function integer(string $format, string $bytes, int $offset): int
    {
        $width = strtolower($format) === $format ? 2 : 4;
        if ($offset < 0 || $offset + $width > strlen($bytes)) {
            throw new UnexpectedValueException('The image file ends too early.');
        }

        return (int) unpack($format, $bytes, $offset)[1];
    }
}
