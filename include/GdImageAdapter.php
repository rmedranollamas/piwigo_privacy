<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

use GdImage;

/**
 * PHP 8.2-8.5 native GdImage adapter fixing Piwigo 16.5.0 GD WebP die(),
 * PHP 8.5 imagedestroy() E_DEPRECATED warnings, alpha-channel preservation,
 * and mirrored EXIF orientations (2, 4, 5, 7).
 */
final class GdImageAdapter
{
    public string $library = 'gd';
    private ?GdImage $image = null;
    private int $quality = 95;
    private string $sourcePath;

    /**
     * @throws HttpException
     */
    public function __construct(string $sourceFilepath)
    {
        $this->sourcePath = $sourceFilepath;
        if (!@is_file($sourceFilepath) || !@is_readable($sourceFilepath)) {
            throw new HttpException(404, 'Image source file not found');
        }

        $ext = PathAndUrlPolicy::extension($sourceFilepath);
        if (!self::supportsExtension($ext)) {
            throw new HttpException(415, 'Unsupported GD image extension');
        }

        $img = match ($ext) {
            'jpg', 'jpeg', 'jpe' => @imagecreatefromjpeg($sourceFilepath),
            'png' => @imagecreatefrompng($sourceFilepath),
            'gif' => @imagecreatefromgif($sourceFilepath),
            'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourceFilepath) : false,
            'avif' => function_exists('imagecreatefromavif') ? @imagecreatefromavif($sourceFilepath) : false,
            'bmp' => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($sourceFilepath) : false,
            default => false,
        };

        if (!$img instanceof GdImage) {
            throw new HttpException(422, 'Unable to decode GD image source');
        }

        if ($ext === 'png' || $ext === 'webp' || $ext === 'avif' || $ext === 'gif') {
            imagealphablending($img, false);
            imagesavealpha($img, true);
        }

        $this->image = $img;
    }

    public static function supportsExtension(string $ext): bool
    {
        return match (strtolower($ext)) {
            'jpg', 'jpeg', 'jpe', 'png', 'gif' => true,
            'webp' => function_exists('imagecreatefromwebp') && function_exists('imagewebp'),
            'avif' => function_exists('imagecreatefromavif') && function_exists('imageavif'),
            'bmp' => function_exists('imagecreatefrombmp') && function_exists('imagebmp'),
            default => false,
        };
    }

    public function get_width(): int
    {
        return $this->image instanceof GdImage ? imagesx($this->image) : 0;
    }

    public function get_height(): int
    {
        return $this->image instanceof GdImage ? imagesy($this->image) : 0;
    }

    public function rotate(int $rotation): bool
    {
        if (!$this->image instanceof GdImage) {
            return false;
        }
        $normalized = (($rotation % 360) + 360) % 360;
        if ($normalized === 0) {
            return true;
        }
        $transparent = imagecolorallocatealpha($this->image, 0, 0, 0, 127);
        $bg = is_int($transparent) ? $transparent : 0;
        $rotated = @imagerotate($this->image, (float) $normalized, $bg);
        if (!$rotated instanceof GdImage) {
            return false;
        }
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);
        $this->image = $rotated;
        return true;
    }

    public function flipHorizontal(): bool
    {
        if (!$this->image instanceof GdImage) {
            return false;
        }
        return imageflip($this->image, IMG_FLIP_HORIZONTAL);
    }

    public function flipVertical(): bool
    {
        if (!$this->image instanceof GdImage) {
            return false;
        }
        return imageflip($this->image, IMG_FLIP_VERTICAL);
    }

    public function crop(int $width, int $height, int $x, int $y): bool
    {
        if (!$this->image instanceof GdImage) {
            return false;
        }
        $w = max(1, $width);
        $h = max(1, $height);
        $dest = $this->createCanvas($w, $h);
        if (!$dest instanceof GdImage) {
            return false;
        }

        $src = $this->image;
        $this->image = $dest;
        return imagecopy($dest, $src, 0, 0, $x, $y, $w, $h);
    }

    public function resize(int $width, int $height): bool
    {
        if (!$this->image instanceof GdImage) {
            return false;
        }
        $w = max(1, $width);
        $h = max(1, $height);
        $dest = $this->createCanvas($w, $h);
        if (!$dest instanceof GdImage) {
            return false;
        }

        $src = $this->image;
        $this->image = $dest;
        return imagecopyresampled($dest, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));
    }

    public function sharpen(float|int $amount): int
    {
        if ((float) $amount <= 0.0 || !$this->image instanceof GdImage || !function_exists('imageconvolution')) {
            return 0;
        }
        $amt = (float) $amount;
        $center = 8.0 + (20.0 / $amt);
        $matrix = [
            [-1.0, -1.0, -1.0],
            [-1.0, $center, -1.0],
            [-1.0, -1.0, -1.0],
        ];
        $divisor = array_sum(array_map('array_sum', $matrix));
        return imageconvolution($this->image, $matrix, $divisor, 0) ? 1 : 0;
    }

    public function compose(object $overlay, int $x, int $y, int $opacity): bool
    {
        if (!$this->image instanceof GdImage) {
            return false;
        }
        $ovImg = null;
        if ($overlay instanceof self && $overlay->image instanceof GdImage) {
            $ovImg = $overlay->image;
        } elseif (property_exists($overlay, 'image') && is_object($overlay->image) && property_exists($overlay->image, 'image')) {
            $candidate = $overlay->image->image;
            if ($candidate instanceof GdImage) {
                $ovImg = $candidate;
            }
        }
        if (!$ovImg instanceof GdImage) {
            return false;
        }

        $ow = imagesx($ovImg);
        $oh = imagesy($ovImg);
        $cut = imagecreatetruecolor($ow, $oh);
        if (!$cut instanceof GdImage) {
            return false;
        }

        imagecopy($cut, $this->image, 0, 0, $x, $y, $ow, $oh);
        imagealphablending($cut, true);
        imagecopy($cut, $ovImg, 0, 0, 0, 0, $ow, $oh);
        imagecopymerge($this->image, $cut, $x, $y, 0, 0, $ow, $oh, max(0, min(100, $opacity)));
        return true;
    }

    public function strip(): bool
    {
        // Re-encoding a GdImage canvas naturally omits EXIF/IPTC/XMP APP segments.
        return true;
    }

    public function set_compression_quality(int $quality): bool
    {
        $this->quality = max(1, min(100, $quality));
        return true;
    }

    public function write(string $destinationFilepath): void
    {
        if (!$this->image instanceof GdImage) {
            throw new HttpException(500, 'GD image canvas missing');
        }

        $ext = PathAndUrlPolicy::extension($destinationFilepath);
        $ok = match ($ext) {
            'jpg', 'jpeg', 'jpe' => @imagejpeg($this->image, $destinationFilepath, $this->quality),
            'png' => @imagepng($this->image, $destinationFilepath),
            'gif' => @imagegif($this->image, $destinationFilepath),
            'webp' => function_exists('imagewebp') ? @imagewebp($this->image, $destinationFilepath, $this->quality) : false,
            'avif' => function_exists('imageavif') ? @imageavif($this->image, $destinationFilepath, $this->quality) : false,
            'bmp' => function_exists('imagebmp') ? @imagebmp($this->image, $destinationFilepath) : false,
            default => throw new HttpException(415, 'Unsupported derivative output format'),
        };

        if (!$ok) {
            throw new HttpException(500, 'Failed to write GD derivative from ' . basename($this->sourcePath));
        }
    }

    public function destroy(): void
    {
        // Rely on PHP 8 GdImage refcounting (avoids PHP 8.5 imagedestroy() deprecation).
        $this->image = null;
    }

    private function createCanvas(int $w, int $h): GdImage|false
    {
        $cw = max(1, $w);
        $ch = max(1, $h);
        $dest = imagecreatetruecolor($cw, $ch);
        if ($dest instanceof GdImage) {
            imagealphablending($dest, false);
            imagesavealpha($dest, true);
            $transparent = imagecolorallocatealpha($dest, 0, 0, 0, 127);
            if (is_int($transparent)) {
                imagefilledrectangle($dest, 0, 0, $cw - 1, $ch - 1, $transparent);
            }
        }
        return $dest;
    }
}
