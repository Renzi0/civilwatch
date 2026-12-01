<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Storage of report photos (the citizen's and the office's "after" photo). */
class ReportPhoto
{
    const FOLDER = 'report-photos';

    /** @return array{path: string, url: string} */
    public static function store(UploadedFile $file): array
    {
        $path = $file->store(self::FOLDER, 'public');
        self::stripJpegMetadata(Storage::disk('public')->path($path));

        return ['path' => $path, 'url' => Storage::disk('public')->url($path)];
    }

    /** Delete a stored photo by its URL; anything outside our folder is left alone. */
    public static function deleteByUrl(?string $url): void
    {
        if ($url && preg_match('#/storage/(' . self::FOLDER . '/[A-Za-z0-9]+\.[a-z]+)$#', $url, $m)) {
            Storage::disk('public')->delete($m[1]);
        }
    }

    /**
     * Remove EXIF metadata (GPS position, device, timestamps) from an
     * uploaded JPEG by re-encoding it. Photos are served publicly from
     * /storage/report-photos, and phone cameras embed the exact location of
     * the photographer — often the reporter's home. The camera orientation
     * is applied first so the image doesn't end up rotated.
     *
     * Best effort: needs the GD extension (bundled with XAMPP's PHP). If GD
     * is missing or the file isn't a readable JPEG, the original is kept.
     */
    private static function stripJpegMetadata(string $path): void
    {
        if (! function_exists('imagecreatefromjpeg') || ! is_file($path)) {
            return;
        }

        $info = @getimagesize($path);
        if (! $info || ($info[2] ?? null) !== IMAGETYPE_JPEG) {
            return;
        }

        $img = @imagecreatefromjpeg($path);
        if (! $img) {
            return;
        }

        if (function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            $rotated = match ($orientation) {
                3       => imagerotate($img, 180, 0),
                6       => imagerotate($img, -90, 0),
                8       => imagerotate($img, 90, 0),
                default => null,
            };
            if ($rotated) {
                imagedestroy($img);
                $img = $rotated;
            }
        }

        // imagejpeg() writes no EXIF/XMP blocks.
        @imagejpeg($img, $path, 85);
        imagedestroy($img);
    }
}
