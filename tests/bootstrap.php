<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Cache-Control: private, no-store');
    exit;
}

require_once __DIR__ . '/../vendor/autoload.php';

use PiwigoPrivacy\MediaResponder;
use Tester\Environment;

Environment::setup();

/**
 * Creates an isolated temporary directory and schedules recursive cleanup on shutdown.
 */
function create_test_temp_dir(string $prefix = 'pwg_priv_'): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(5));
    mkdir($dir, 0700, true);
    register_shutdown_function(static function () use ($dir): void {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $entry) {
            if ($entry->isLink() || !$entry->isDir()) {
                @unlink($entry->getPathname());
            } else {
                @rmdir($entry->getPathname());
            }
        }
        @rmdir($dir);
    });
    return $dir;
}

if (!class_exists('FakeResponse', false)) {
    final class FakeResponse
    {
        public ?int $status = null;
        /** @var string[] */
        public array $headers = [];
        public string $body = '';

        public function createResponder(): MediaResponder
        {
            return new MediaResponder(
                statusEmitter: function (int $c): void { $this->status = $c; },
                headerEmitter: function (string $h): void { $this->headers[] = $h; },
                bodyEmitter: function (string $b): void { $this->body .= $b; },
            );
        }

        public function hasHeaderPrefix(string $prefix): bool
        {
            foreach ($this->headers as $h) {
                if (stripos($h, $prefix) === 0) {
                    return true;
                }
            }
            return false;
        }

        public function getHeader(string $name): ?string
        {
            $needle = strtolower($name) . ':';
            foreach ($this->headers as $h) {
                if (str_starts_with(strtolower($h), $needle)) {
                    return trim(substr($h, strlen($needle)));
                }
            }
            return null;
        }
    }
}

/**
 * Loads minimal Piwigo core derivative classes (SizingParams, DerivativeParams,
 * ImageStdParams, WatermarkParams) from lightweight test mirrors compatible with Piwigo 16.5.0.
 */
function init_piwigo_derivative_models(): void
{
    if (!defined('IMG_SQUARE')) {
        define('IMG_SQUARE', 'square');
        define('IMG_THUMB', 'thumb');
        define('IMG_XXSMALL', '2small');
        define('IMG_XSMALL', 'xsmall');
        define('IMG_SMALL', 'small');
        define('IMG_MEDIUM', 'medium');
        define('IMG_LARGE', 'large');
        define('IMG_XLARGE', 'xlarge');
        define('IMG_XXLARGE', 'xxlarge');
        define('IMG_3XLARGE', '3xlarge');
        define('IMG_4XLARGE', '4xlarge');
        define('IMG_CUSTOM', 'custom');
    }

    if (!function_exists('derivative_to_url')) {
        function derivative_to_url(string $t): string
        {
            return substr($t, 0, 2);
        }
        function size_to_url(array $s): string
        {
            return $s[0] === $s[1] ? (string) $s[0] : $s[0] . 'x' . $s[1];
        }
        function char_to_fraction(string $c): float
        {
            return (ord($c) - ord('a')) / 25;
        }
        function fraction_to_char(float $f): string
        {
            return chr(ord('a') + (int) round($f * 25));
        }
        function original_to_representative(string $path, string $ext): string
        {
            $pos = strrpos($path, '/');
            $p = $pos !== false ? substr_replace($path, 'pwg_representative/', $pos + 1, 0) : 'pwg_representative/' . $path;
            $d = strrpos($p, '.');
            return $d !== false ? substr_replace($p, $ext, $d + 1) : $p . '.' . $ext;
        }
        function original_to_format(string $path, string $ext): string
        {
            $pos = strrpos($path, '/');
            $p = $pos !== false ? substr_replace($path, 'pwg_format/', $pos + 1, 0) : 'pwg_format/' . $path;
            $d = strrpos($p, '.');
            return $d !== false ? substr_replace($p, $ext, $d + 1) : $p . '.' . $ext;
        }
        function get_boolean(mixed $var): bool
        {
            if (is_bool($var)) {
                return $var;
            }
            return in_array(strtolower((string) $var), ['true', '1', 'y', 'yes'], true);
        }
    }

    if (!class_exists('ImageRect', false)) {
        final class ImageRect
        {
            public int $l = 0;
            public int $t = 0;
            public int $r = 0;
            public int $b = 0;
            public function __construct(array $l)
            {
                $this->r = (int) $l[0];
                $this->b = (int) $l[1];
            }
            public function width(): int { return $this->r - $this->l; }
            public function height(): int { return $this->b - $this->t; }
            public function crop_h(int|float $pixels, ?string $coi): void
            {
                if ($this->width() <= $pixels) return;
                $tlcrop = (int) floor($pixels / 2);
                $this->l += $tlcrop;
                $this->r -= (int) ($pixels - $tlcrop);
            }
            public function crop_v(int|float $pixels, ?string $coi): void
            {
                if ($this->height() <= $pixels) return;
                $tlcrop = (int) floor($pixels / 2);
                $this->t += $tlcrop;
                $this->b -= (int) ($pixels - $tlcrop);
            }
        }

        final class SizingParams
        {
            public function __construct(
                public array $ideal_size,
                public float $max_crop = 0.0,
                public ?array $min_size = null,
            ) {}
            public static function classic(int $w, int $h): self { return new self([$w, $h]); }
            public static function square(int $w): self { return new self([$w, $w], 1.0, [$w, $w]); }
            public function add_url_tokens(array &$tokens): void
            {
                if ($this->max_crop == 0.0) {
                    $tokens[] = 's' . size_to_url($this->ideal_size);
                } elseif ($this->max_crop == 1.0 && $this->min_size !== null && $this->ideal_size == $this->min_size) {
                    $tokens[] = 'e' . size_to_url($this->ideal_size);
                } else {
                    $tokens[] = size_to_url($this->ideal_size);
                    $tokens[] = fraction_to_char($this->max_crop);
                    $tokens[] = size_to_url($this->min_size ?? $this->ideal_size);
                }
            }
            public function compute(array $in_size, ?string $coi, ?ImageRect &$crop_rect, ?array &$scale_size): void
            {
                $destCrop = new ImageRect($in_size);
                if ($this->max_crop > 0 && $this->min_size !== null) {
                    $ratioW = $destCrop->width() / $this->ideal_size[0];
                    $ratioH = $destCrop->height() / $this->ideal_size[1];
                    if ($ratioW > 1 || $ratioH > 1) {
                        if ($ratioW > $ratioH) {
                            $h = $destCrop->height() / $ratioW;
                            if ($h < $this->min_size[1]) {
                                $idealCropPx = $destCrop->width() - floor($destCrop->height() * $this->ideal_size[0] / $this->min_size[1]);
                                $maxCropPx = round($this->max_crop * $destCrop->width());
                                $destCrop->crop_h(min($idealCropPx, $maxCropPx), $coi);
                            }
                        } else {
                            $w = $destCrop->width() / $ratioH;
                            if ($w < $this->min_size[0]) {
                                $idealCropPx = $destCrop->height() - floor($destCrop->width() * $this->ideal_size[1] / $this->min_size[0]);
                                $maxCropPx = round($this->max_crop * $destCrop->height());
                                $destCrop->crop_v(min($idealCropPx, $maxCropPx), $coi);
                            }
                        }
                    }
                }
                $scale_size = [$destCrop->width(), $destCrop->height()];
                $ratioW = $destCrop->width() / $this->ideal_size[0];
                $ratioH = $destCrop->height() / $this->ideal_size[1];
                if ($ratioW > 1 || $ratioH > 1) {
                    if ($ratioW > $ratioH) {
                        $scale_size[0] = $this->ideal_size[0];
                        $scale_size[1] = (int) floor(1e-6 + $scale_size[1] / $ratioW);
                    } else {
                        $scale_size[0] = (int) floor(1e-6 + $scale_size[0] / $ratioH);
                        $scale_size[1] = $this->ideal_size[1];
                    }
                } else {
                    $scale_size = null;
                }
                $crop_rect = ($destCrop->width() != $in_size[0] || $destCrop->height() != $in_size[1]) ? $destCrop : null;
            }
        }

        final class DerivativeParams
        {
            public string $type = IMG_CUSTOM;
            public int $last_mod_time = 0;
            public bool $use_watermark = false;
            public float $sharpen = 0.0;
            public function __construct(public SizingParams $sizing) {}
            public function add_url_tokens(array &$tokens): void { $this->sizing->add_url_tokens($tokens); }
            public function compute_final_size(array $in_size): array
            {
                $this->sizing->compute($in_size, null, $cropRect, $scaleSize);
                return $scaleSize ?? $in_size;
            }
            public function max_width(): int { return (int) $this->sizing->ideal_size[0]; }
            public function max_height(): int { return (int) $this->sizing->ideal_size[1]; }
            public function is_identity(array $in_size): bool
            {
                return $in_size[0] <= $this->sizing->ideal_size[0] && $in_size[1] <= $this->sizing->ideal_size[1];
            }
            public function will_watermark(array $out_size): bool
            {
                if (!$this->use_watermark) return false;
                $min = ImageStdParams::get_watermark()->min_size;
                return $min[0] <= $out_size[0] || $min[1] <= $out_size[1];
            }
        }

        final class WatermarkParams
        {
            public string $file = '';
            public array $min_size = [500, 500];
            public int $xpos = 50;
            public int $ypos = 50;
            public int $xrepeat = 0;
            public int $yrepeat = 0;
            public int $opacity = 100;
        }

        final class ImageStdParams
        {
            /** @var array<string, DerivativeParams> */
            public static array $type_map = [];
            /** @var array<string, DerivativeParams> */
            public static array $disabled_type_map = [];
            /** @var array<string, int> */
            public static array $custom = [];
            public static int $quality = 95;
            public static ?WatermarkParams $watermark = null;

            /** @return list<string> */
            public static function get_all_types(): array
            {
                return [
                    IMG_SQUARE, IMG_THUMB, IMG_XXSMALL, IMG_XSMALL, IMG_SMALL,
                    IMG_MEDIUM, IMG_LARGE, IMG_XLARGE, IMG_XXLARGE, IMG_3XLARGE, IMG_4XLARGE,
                ];
            }

            /** @return array<string, DerivativeParams> */
            public static function get_default_sizes(): array
            {
                $sizes = [
                    IMG_SQUARE  => new DerivativeParams(SizingParams::square(120)),
                    IMG_THUMB   => new DerivativeParams(SizingParams::classic(144, 144)),
                    IMG_XXSMALL => new DerivativeParams(SizingParams::classic(240, 240)),
                    IMG_XSMALL  => new DerivativeParams(SizingParams::classic(432, 324)),
                    IMG_SMALL   => new DerivativeParams(SizingParams::classic(576, 432)),
                    IMG_MEDIUM  => new DerivativeParams(SizingParams::classic(792, 594)),
                    IMG_LARGE   => new DerivativeParams(SizingParams::classic(1008, 756)),
                    IMG_XLARGE  => new DerivativeParams(SizingParams::classic(1224, 918)),
                    IMG_XXLARGE => new DerivativeParams(SizingParams::classic(1656, 1242)),
                    IMG_3XLARGE => new DerivativeParams(SizingParams::classic(2232, 1674)),
                    IMG_4XLARGE => new DerivativeParams(SizingParams::classic(3000, 2250)),
                ];
                foreach ($sizes as $type => $p) {
                    $p->type = $type;
                    $p->last_mod_time = 1700000000;
                }
                return $sizes;
            }

            public static function resetDefaults(): void
            {
                self::$watermark = new WatermarkParams();
                self::$quality = 95;
                self::$custom = [];
                $all = self::get_default_sizes();
                // Matches Piwigo 16.5.0: IMG_3XLARGE and IMG_4XLARGE are defined in default sizes
                // but disabled by default in $disabled_type_map.
                self::$disabled_type_map = [
                    IMG_3XLARGE => $all[IMG_3XLARGE],
                    IMG_4XLARGE => $all[IMG_4XLARGE],
                ];
                unset($all[IMG_3XLARGE], $all[IMG_4XLARGE]);
                self::$type_map = $all;
            }

            /** @return array<string, DerivativeParams> */
            public static function get_defined_type_map(): array { return self::$type_map; }

            /** @return array<string, DerivativeParams> */
            public static function get_disabled_type_map(): array { return self::$disabled_type_map; }

            /** @return array<string, string> */
            public static function get_undefined_type_map(): array
            {
                $allTypes = self::get_all_types();
                $undefined = [];
                for ($i = 0, $n = count($allTypes); $i < $n; $i++) {
                    $toCheck = $allTypes[$i];
                    if (!isset(self::$type_map[$toCheck])) {
                        for ($j = $i - 1; $j >= 0; $j--) {
                            $target = $allTypes[$j];
                            if (isset(self::$type_map[$target])) {
                                $undefined[$toCheck] = $target;
                                break;
                            }
                        }
                    }
                }
                return $undefined;
            }

            /** @return array<string, DerivativeParams> */
            public static function get_all_type_map(): array
            {
                $all = self::$type_map;
                foreach (self::get_undefined_type_map() as $type => $fallback) {
                    $all[$type] = self::$type_map[$fallback];
                }
                return $all;
            }

            public static function get_by_type(string $type): DerivativeParams
            {
                if (isset(self::$type_map[$type])) {
                    return self::$type_map[$type];
                }
                $all = self::get_all_type_map();
                if (isset($all[$type])) {
                    return $all[$type];
                }
                if (isset(self::$disabled_type_map[$type])) {
                    return self::$disabled_type_map[$type];
                }
                $defaults = self::get_default_sizes();
                return $defaults[$type] ?? $defaults[IMG_XXLARGE];
            }

            public static function apply_global(DerivativeParams $params): void
            {
                $wm = self::get_watermark();
                $params->use_watermark = $wm->file !== ''
                    && ($wm->min_size[0] <= $params->sizing->ideal_size[0] || $wm->min_size[1] <= $params->sizing->ideal_size[1]);
            }

            public static function get_watermark(): WatermarkParams
            {
                return self::$watermark ??= new WatermarkParams();
            }
        }
        ImageStdParams::resetDefaults();
    }

    if (!class_exists('SrcImage', false)) {
        final class SrcImage
        {
            public const IS_ORIGINAL = 0x01;
            public const IS_MIMETYPE = 0x02;
            public const DIM_NOT_GIVEN = 0x04;

            public int|string|null $id = null;
            public string $rel_path = '';
            public int $rotation = 0;
            private int $flags = 0;
            /** @var array{0: int, 1: int}|null */
            private ?array $size = null;

            /** @param array<string, mixed> $infos */
            public function __construct(array $infos)
            {
                global $conf;
                $this->id = isset($infos['id']) && (is_int($infos['id']) || is_string($infos['id'])) ? $infos['id'] : null;
                $picExts = (is_array($conf ?? null) && isset($conf['picture_ext']) && is_array($conf['picture_ext']))
                    ? $conf['picture_ext']
                    : ['jpg', 'jpeg', 'png', 'gif', 'webp'];
                $path = isset($infos['path']) && is_scalar($infos['path']) ? (string) $infos['path'] : '';
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                if (in_array($ext, $picExts, true)) {
                    $this->flags |= self::IS_ORIGINAL;
                    $this->rel_path = $path;
                } elseif (!empty($infos['representative_ext']) && is_scalar($infos['representative_ext'])) {
                    $this->rel_path = original_to_representative($path, (string) $infos['representative_ext']);
                } else {
                    $this->flags |= self::IS_MIMETYPE;
                    $this->rel_path = original_to_representative($path, 'jpg');
                }

                if (isset($infos['width'], $infos['height'])
                    && is_numeric($infos['width'])
                    && is_numeric($infos['height'])
                ) {
                    $w = (int) $infos['width'];
                    $h = (int) $infos['height'];
                    $this->rotation = isset($infos['rotation']) && is_numeric($infos['rotation'])
                        ? ((int) $infos['rotation']) % 4
                        : 0;
                    if ($this->rotation % 2 !== 0) {
                        [$w, $h] = [$h, $w];
                    }
                    $this->size = [$w, $h];
                } elseif (!array_key_exists('width', $infos)) {
                    $this->flags |= self::DIM_NOT_GIVEN;
                }
            }

            public function is_original(): int { return $this->flags & self::IS_ORIGINAL; }
            public function is_mimetype(): int { return $this->flags & self::IS_MIMETYPE; }
            public function has_size(): bool { return $this->size !== null; }
            public function get_path(): string { return './' . ltrim($this->rel_path, './'); }
            /** @return array{0: int, 1: int}|null */
            public function get_size(): ?array { return $this->size; }
        }

        final class DerivativeImage
        {
            public bool $isSame;
            public string $type;

            public function __construct(string|DerivativeParams $type, public SrcImage $src)
            {
                $p = is_string($type) ? ImageStdParams::get_by_type($type) : $type;
                $this->type = $p->type;
                $s = $src->get_size();
                $this->isSame = $s !== null
                    && $p->is_identity($s)
                    && !$p->will_watermark($s)
                    && $src->rotation === 0;
            }

            /** @param SrcImage|array<string, mixed> $src */
            public static function get_one(string $type, SrcImage|array $src): ?self
            {
                $srcImg = $src instanceof SrcImage ? $src : new SrcImage($src);
                $defined = ImageStdParams::get_defined_type_map();
                if (isset($defined[$type])) {
                    return new self($defined[$type], $srcImg);
                }
                $undefined = ImageStdParams::get_undefined_type_map();
                if (isset($undefined[$type]) && isset($defined[$undefined[$type]])) {
                    return new self($defined[$undefined[$type]], $srcImg);
                }
                return null;
            }

            public function same_as_source(): bool { return $this->isSame; }
        }
    }
}
