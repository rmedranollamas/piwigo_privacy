<?php
declare(strict_types=1);

/**
 * Static-analysis stubs for Piwigo 16.5.0 core symbols, functions, and globals.
 * Scanned ONLY by PHPStan; never executed at runtime.
 */

define('PHPWG_ROOT_PATH', './');
define('PHPWG_PLUGINS_PATH', './plugins/');
define('PHPWG_VERSION', '16.5.0');
define('PWG_DERIVATIVE_DIR', '_data/i/');
define('PWG_API_KEY_REQUEST', false);
define('PWG_PRIVACY_GATEKEEPER', false);
define('PWG_PRIVACY_TESTING', false);

define('ACCESS_FREE', 0);
define('ACCESS_GUEST', 1);
define('ACCESS_CLASSIC', 2);
define('ACCESS_ADMINISTRATOR', 3);
define('ACCESS_WEBMASTER', 4);
define('ACCESS_CLOSED', 5);
define('EVENT_HANDLER_PRIORITY_NEUTRAL', 50);

define('MKGETDIR_PROTECT_INDEX', 1);
define('MKGETDIR_PROTECT_HTACCESS', 2);
define('MKGETDIR_DIE_ON_ERROR', 4);
define('MKGETDIR_DEFAULT', 7);

define('IMAGES_TABLE', 'piwigo_images');
define('CATEGORIES_TABLE', 'piwigo_categories');
define('IMAGE_CATEGORY_TABLE', 'piwigo_image_category');
define('IMAGE_FORMAT_TABLE', 'piwigo_image_format');
define('PSHARE_KEYS_TABLE', 'piwigo_pshare_keys');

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

class PluginMaintain
{
    /**
     * @param string $id
     */
    public function __construct($id) {}

    /**
     * @param string $plugin_version
     * @param array<int, string> $errors
     * @return void
     */
    public function install($plugin_version, &$errors = []) {}

    /**
     * @param string $plugin_version
     * @param array<int, string> $errors
     * @return void
     */
    public function activate($plugin_version, &$errors = []) {}

    /**
     * @return void
     */
    public function deactivate() {}

    /**
     * @return void
     */
    public function uninstall() {}

    /**
     * @param string $old_version
     * @param string $new_version
     * @param array<int, string> $errors
     * @return void
     */
    public function update($old_version, $new_version, &$errors = []) {}
}

class Template
{
    /**
     * @param string|array<string, mixed> $tpl_var
     */
    public function assign($tpl_var, mixed $value = null): void {}

    public function set_filename(string $handle, string $filename): bool { return true; }

    public function assign_var_from_handle(string $varname, string $handle): void {}

    public function get_template_vars(?string $varname = null): mixed { return null; }
}

final class ImageRect
{
    public float|int $l = 0;
    public float|int $t = 0;
    public float|int $r = 0;
    public float|int $b = 0;

    public function width(): float|int { return 0; }

    public function height(): float|int { return 0; }
}

final class SizingParams
{
    /** @var array<int, int|float> */
    public array $ideal_size = [0, 0];
    public float $max_crop = 0.0;
    /** @var array<int, int|float>|null */
    public ?array $min_size = null;

    /**
     * @param array<int, int|float> $ideal_size
     * @param array<int, int|float>|null $min_size
     */
    public function __construct(array $ideal_size, float $max_crop = 0.0, ?array $min_size = null) {}

    public static function classic(int $w, int $h): self { return new self([$w, $h]); }

    public static function square(int $w): self { return new self([$w, $w], 1.0, [$w, $w]); }

    /**
     * @param array<int, int|float> $in_size
     * @param ?ImageRect $crop_rect
     * @param array<int, int|float>|null $scale_size
     */
    public function compute(array $in_size, ?string $coi, ?ImageRect &$crop_rect, ?array &$scale_size): void {}
}

final class DerivativeParams
{
    public SizingParams $sizing;
    public string $type = IMG_CUSTOM;
    public int $last_mod_time = 0;
    public bool $use_watermark = false;
    public float $sharpen = 0.0;

    public function __construct(SizingParams $sizing) { $this->sizing = $sizing; }

    /**
     * @param string[] $tokens
     */
    public function add_url_tokens(array &$tokens): void {}

    /**
     * @param array<int, int|float> $in_size
     * @return array<int, int|float>
     */
    public function compute_final_size(array $in_size): array { return [0, 0]; }

    public function max_width(): int { return 0; }

    public function max_height(): int { return 0; }

    /**
     * @param array<int, int|float> $in_size
     */
    public function is_identity(array $in_size): bool { return false; }

    /**
     * @param array<int, int|float> $out_size
     */
    public function will_watermark(array $out_size): bool { return false; }
}

final class WatermarkParams
{
    public string $file = '';
    /** @var int[] */
    public array $min_size = [500, 500];
    public int $xpos = 50;
    public int $ypos = 50;
    public int $xrepeat = 0;
    public int $yrepeat = 0;
    public int $opacity = 100;
}

final class ImageStdParams
{
    /** @var array<string, int> */
    public static array $custom = [];
    public static int $quality = 95;

    /**
     * @return list<string>
     */
    public static function get_all_types(): array { return []; }

    /**
     * @return array<string, DerivativeParams>
     */
    public static function get_all_type_map(): array { return []; }

    /**
     * @return array<string, DerivativeParams>
     */
    public static function get_defined_type_map(): array { return []; }

    /**
     * @return array<string, DerivativeParams>
     */
    public static function get_disabled_type_map(): array { return []; }

    /**
     * @return array<string, string>
     */
    public static function get_undefined_type_map(): array { return []; }

    public static function get_by_type(string $type): DerivativeParams { return new DerivativeParams(SizingParams::classic(1, 1)); }

    public static function apply_global(DerivativeParams $params): void {}

    public static function get_watermark(): WatermarkParams { return new WatermarkParams(); }
}

final class SrcImage
{
    public const IS_ORIGINAL = 0x01;
    public const IS_MIMETYPE = 0x02;
    public const DIM_NOT_GIVEN = 0x04;

    public int|string|null $id = null;
    public string $rel_path = '';
    public int $rotation = 0;

    /**
     * @param array<mixed> $infos
     */
    public function __construct(array $infos) {}

    public function is_original(): int|bool { return 1; }

    public function is_mimetype(): int|bool { return 0; }

    public function has_size(): bool { return false; }

    public function get_path(): string { return ''; }

    public function get_url(): string { return ''; }

    /**
     * @return array{0: int, 1: int}|null
     */
    public function get_size(): ?array { return null; }
}

final class DerivativeImage
{
    public SrcImage $src_image;

    public function __construct(string|DerivativeParams $type, SrcImage $src_image) { $this->src_image = $src_image; }

    /**
     * @return array<string, self>
     */
    public static function get_all(mixed $src_image): array { return []; }

    public static function get_one(string $type, mixed $src_image): ?self { return null; }

    public function get_path(): string { return ''; }

    public function get_url(): string { return ''; }

    public function get_type(): string { return ''; }

    public function same_as_source(): bool { return false; }
}

class pwg_image
{
    public string $library = 'gd';

    public function __construct(string $source_filepath, ?string $library = null) {}

    public static function is_imagick(): bool { return false; }

    public static function is_ext_imagick(): bool { return false; }

    public static function is_gd(): bool { return true; }

    public static function get_library(?string $library = null, ?string $ext = null): string|false { return 'gd'; }

    public static function get_rotation_angle(string $source_filepath): ?int { return 0; }

    public static function get_rotation_code_from_angle(int $angle): int { return 0; }

    public static function get_rotation_angle_from_code(int|string $code): int { return 0; }

    public function get_width(): int { return 0; }

    public function get_height(): int { return 0; }

    public function set_compression_quality(int $quality): bool { return true; }

    public function crop(int $width, int $height, int $x, int $y): bool { return true; }

    public function strip(): bool { return true; }

    public function rotate(int $rotation): bool { return true; }

    public function resize(int $width, int $height): bool { return true; }

    public function sharpen(float|int $amount): int|bool { return 0; }

    public function compose(object $overlay, int $x, int $y, int $opacity): bool { return true; }

    public function write(string $destination_filepath): bool { return true; }

    public function destroy(): void {}
}

function check_status(int $level): void {}
function is_autorize_status(int $access_type, string $user_status = ''): bool { return true; }
function is_admin(): bool { return false; }
function is_a_guest(): bool { return true; }
function get_boolean(mixed $var): bool { return false; }
function get_root_url(): string { return './'; }
function get_absolute_root_url(bool $with_scheme = true): string { return 'https://example.com/'; }

/**
 * @param array<string, string> $condition_fields
 */
function get_sql_condition_FandF(array $condition_fields, ?string $prefix_condition = null, bool $force_one_condition = false): string { return ''; }

function original_to_representative(string $path, string $representative_ext): string { return $path; }
function original_to_format(string $path, string $format_ext): string { return $path; }
function derivative_to_url(string $t): string { return substr($t, 0, 2); }
function char_to_fraction(string $c): float { return 0.0; }
function add_event_handler(string $event, callable|string $func, int $priority = 50, ?string $include_path = null): bool { return true; }
function remove_event_handler(string $event, callable|string $func, int $priority = 50): bool { return true; }
function trigger_notify(string $event, mixed ...$args): void {}
function trigger_change(string $event, mixed $var, mixed ...$args): mixed { return $var; }
function safe_unserialize(string $str): mixed { return false; }
function pwg_query(string $query): mixed { return null; }

/**
 * @return array<string, mixed>|false|null
 */
function pwg_db_fetch_assoc(mixed $result): array|false|null { return null; }

function pwg_db_real_escape_string(string $s): string { return $s; }

/**
 * @param array<string, mixed> $datas
 * @param array<string, mixed> $where
 */
function single_update(string $table, array $datas, array $where): void {}

function mkgetdir(string $dir, int $flags = MKGETDIR_DEFAULT): bool { return true; }
function auth_key_login(string $auth_key, bool $connection_by_header = false): bool { return false; }

/**
 * @return array<string, mixed>
 */
function build_user(int $user_id, bool $use_cache = true): array { return []; }

/**
 * @return array<string, mixed>
 */
function getuserdata(int $user_id, bool $with_user_access = false): array { return []; }

function url_is_remote(string $url): bool { return false; }
function get_src_image_url_protection_handler(string $url, mixed $image): string { return $url; }
function get_element_url_protection_handler(string $url, mixed $infos): string { return $url; }
