<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class SecureUpload
{
    /** Max upload size in kilobytes (Laravel `max:` rule). */
    public const MAX_KB = 40960;

    /** Friendly size shown in validation errors. */
    public const MAX_MB = 40;

    /** Longest edge after light photo compress (px). Smaller = faster on shared hosting. */
    public const MAX_EDGE = 1280;

    /** JPEG / WebP quality after compress. */
    public const IMAGE_QUALITY = 78;

    public static function storeBillImage(UploadedFile $file, string $folder = 'bills'): string
    {
        // Bills/PDF receipts: store as-is (no resize)
        return self::storeImage($file, $folder, 'bill_', false);
    }

    public static function storeImage(
        UploadedFile $file,
        string $folder,
        string $prefix = 'img_',
        bool $optimize = true,
    ): string {
        $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
            $ext = 'jpg';
        }
        $name = $folder.'/'.now()->format('Y/m').'/'.uniqid($prefix, true).'.'.$ext;
        $dir = dirname($name);
        $base = basename($name);

        if (! $optimize || $ext === 'pdf' || ! function_exists('imagecreatetruecolor')) {
            return $file->storeAs($dir, $base, 'public');
        }

        $optimized = self::optimizePhotoBinary($file->getRealPath(), $ext);
        if ($optimized === null) {
            return $file->storeAs($dir, $base, 'public');
        }

        Storage::disk('public')->put($name, $optimized);

        return $name;
    }

    /**
     * Resize long edge and recompress when GD is available.
     */
    private static function optimizePhotoBinary(string $path, string $ext): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $info = @getimagesize($path);
        if (! is_array($info) || empty($info[0]) || empty($info[1])) {
            return null;
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($width < 1 || $height < 1) {
            return null;
        }

        $src = match ($ext) {
            'jpg', 'jpeg' => @imagecreatefromjpeg($path),
            'png' => @imagecreatefrompng($path),
            'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => false,
        };

        if ($src === false) {
            return null;
        }

        // Phone cameras store orientation in EXIF; browsers preview correctly but pixels stay sideways.
        $src = self::applyExifOrientation($src, $path, $ext);
        $width = imagesx($src);
        $height = imagesy($src);
        if ($width < 1 || $height < 1) {
            imagedestroy($src);

            return null;
        }

        $scale = 1.0;
        $maxEdge = max($width, $height);
        if ($maxEdge > self::MAX_EDGE) {
            $scale = self::MAX_EDGE / $maxEdge;
        }

        $newW = max(1, (int) round($width * $scale));
        $newH = max(1, (int) round($height * $scale));

        $dst = imagecreatetruecolor($newW, $newH);
        if ($dst === false) {
            imagedestroy($src);

            return null;
        }

        if (in_array($ext, ['png', 'webp'], true)) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefilledrectangle($dst, 0, 0, $newW, $newH, $transparent);
        }

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $width, $height);
        imagedestroy($src);

        ob_start();
        $ok = match ($ext) {
            'jpg', 'jpeg' => imagejpeg($dst, null, self::IMAGE_QUALITY),
            'png' => imagepng($dst, null, 6),
            'webp' => function_exists('imagewebp')
                ? imagewebp($dst, null, self::IMAGE_QUALITY)
                : false,
            default => false,
        };
        imagedestroy($dst);
        $binary = ob_get_clean();

        if (! $ok || ! is_string($binary) || $binary === '') {
            return null;
        }

        return $binary;
    }

    public static function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $url = Storage::disk('public')->url($path);
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        return rtrim((string) config('app.url'), '/').'/'.ltrim($url, '/');
    }

    /**
     * @return list<string>
     */
    public static function imageRules(bool $required = false, bool $allowPdf = false): array
    {
        $mimes = $allowPdf ? 'jpg,jpeg,png,webp,pdf' : 'jpg,jpeg,png,webp';

        return [
            $required ? 'required' : 'nullable',
            'file',
            'max:'.self::MAX_KB,
            'mimes:'.$mimes,
        ];
    }

    public static function maxMessage(string $label = 'Image'): string
    {
        return $label.' must be '.self::MAX_MB.' MB or smaller.';
    }

    /**
     * @param  list<string>  $fields  Field names → human labels
     * @return array<string, string>
     */
    public static function maxMessages(array $fields): array
    {
        $out = [];
        foreach ($fields as $field => $label) {
            $out[$field.'.max'] = self::maxMessage($label);
        }

        return $out;
    }

    /**
     * Fix sideways phone photos (EXIF Orientation). Preview in browser auto-rotates; saved pixels do not.
     *
     * @param  \GdImage|resource  $src
     * @return \GdImage|resource
     */
    private static function applyExifOrientation($src, string $path, string $ext)
    {
        if (! in_array($ext, ['jpg', 'jpeg'], true) || ! function_exists('exif_read_data')) {
            return $src;
        }

        $exif = @exif_read_data($path);
        $orientation = (int) ($exif['Orientation'] ?? 1);
        if ($orientation <= 1) {
            return $src;
        }

        $rotated = null;

        switch ($orientation) {
            case 2:
                imageflip($src, IMG_FLIP_HORIZONTAL);
                break;
            case 3:
                $rotated = imagerotate($src, 180, 0);
                break;
            case 4:
                imageflip($src, IMG_FLIP_VERTICAL);
                break;
            case 5:
                imageflip($src, IMG_FLIP_HORIZONTAL);
                $rotated = imagerotate($src, -90, 0);
                break;
            case 6:
                // 90° CW
                $rotated = imagerotate($src, -90, 0);
                break;
            case 7:
                imageflip($src, IMG_FLIP_HORIZONTAL);
                $rotated = imagerotate($src, 90, 0);
                break;
            case 8:
                // 90° CCW
                $rotated = imagerotate($src, 90, 0);
                break;
        }

        if ($rotated !== null && $rotated !== false) {
            imagedestroy($src);

            return $rotated;
        }

        return $src;
    }
}
