<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Normalized plugin configuration derived from Piwigo's global $conf array.
 */
final class Config
{
    public const MODE_NGINX = 'nginx';
    public const MODE_PHP = 'php';
    public const DEFAULT_CACHE_CONTROL = 'private, max-age=300, must-revalidate';
    public const DEFAULT_CORP = 'same-origin';
    public const DEFAULT_MAX_SOURCE_PIXELS = 100_000_000;
    private const DEFAULT_SYNC_REGEX = '/^[a-zA-Z0-9-_.]+$/';

    public string $mode = self::MODE_PHP;
    public ?string $redirectHeader = null;
    public string $internalPrefix = '/_pwg_priv/';
    public ?string $externalUploadPrefix = null;
    public bool $rewriteUrls = true;
    public bool $allowWhitespaces = false;
    public bool $allowSpecialChars = false;
    public bool $debug = false;
    public bool $defaultRedirect = false;
    public ?string $defaultImage = null;
    public bool $stripMetadata = false;
    public string $cacheControl = self::DEFAULT_CACHE_CONTROL;
    public string $corp = self::DEFAULT_CORP;
    public bool $logDenials = false;
    public string $dataLocation = '_data/';
    public string $derivativeDir = '_data/i/';
    public string $syncCharsRegex = self::DEFAULT_SYNC_REGEX;
    public string $pluginDirName = 'piwigo_privacy';
    public ?string $basePath = null;
    public int $stripMetadataThreshold = 256000;
    public bool $showExif = true;
    public bool $enableFormats = false;
    public bool $guestAccess = true;
    public bool $galleryLocked = false;
    public int $maxSourcePixels = self::DEFAULT_MAX_SOURCE_PIXELS;
    public ?string $uploadDir = './upload';
    /** @var string[] */
    public array $pictureExt = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    /** @var string[] */
    public array $fileExt = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    /** @var string[] */
    public array $formatExt = ['cr2', 'tif', 'tiff', 'nef', 'dng', 'ai', 'psd'];
    /** @var array<string, string> */
    public array $mimeTypesByExt = [];

    private function __construct()
    {
    }

    /**
     * Resolves the mounted plugin directory name reliably even across symlinks.
     *
     * @param array<mixed> $server
     * @param array<mixed>|null $loadedPlugins
     */
    public static function resolvePluginDirName(
        string $realPluginDir,
        array $server = [],
        ?array $loadedPlugins = null,
        ?string $pluginsRoot = null,
    ): string {
        if (isset($server['SCRIPT_NAME']) && is_string($server['SCRIPT_NAME'])
            && preg_match('#/plugins/([^/]+)/get\.php$#', $server['SCRIPT_NAME'], $m) === 1
        ) {
            return $m[1];
        }

        $realSelf = @realpath($realPluginDir);
        if ($realSelf !== false && is_array($loadedPlugins) && $pluginsRoot !== null) {
            foreach (array_keys($loadedPlugins) as $pluginId) {
                $idStr = (string) $pluginId;
                if ($idStr !== '' && @realpath(rtrim($pluginsRoot, '/') . '/' . $idStr) === $realSelf) {
                    return $idStr;
                }
            }
        }

        $base = basename($realPluginDir);
        return $base !== '' ? $base : 'piwigo_privacy';
    }

    /**
     * @param array<mixed> $conf
     */
    public static function fromPiwigoConf(array $conf, string $pluginDirName = 'piwigo_privacy'): self
    {
        $instance = new self();
        $instance->pluginDirName = $pluginDirName !== '' ? $pluginDirName : 'piwigo_privacy';

        $rawHeader = $conf['piwigo_privacy_redirect_header'] ?? null;
        $redirectHeader = null;
        if (is_string($rawHeader) && strcasecmp(trim($rawHeader), 'X-Accel-Redirect') === 0) {
            $redirectHeader = 'X-Accel-Redirect';
        }

        $explicitMode = $conf['piwigo_privacy_mode'] ?? null;
        if ($explicitMode === self::MODE_NGINX) {
            $instance->mode = self::MODE_NGINX;
            $instance->redirectHeader = $redirectHeader ?? 'X-Accel-Redirect';
        } elseif ($explicitMode === self::MODE_PHP) {
            $instance->mode = self::MODE_PHP;
            $instance->redirectHeader = null;
        } elseif ($redirectHeader !== null) {
            $instance->mode = self::MODE_NGINX;
            $instance->redirectHeader = $redirectHeader;
        } else {
            $instance->mode = self::MODE_PHP;
            $instance->redirectHeader = null;
        }

        $instance->internalPrefix = self::sanitizePathPrefix($conf['piwigo_privacy_internal_prefix'] ?? null, '/_pwg_priv/')
            ?? '/_pwg_priv/';

        $instance->externalUploadPrefix = self::sanitizePathPrefix($conf['piwigo_privacy_external_upload_prefix'] ?? null, null);

        $defaultRewrite = ($instance->mode === self::MODE_PHP);
        $instance->rewriteUrls = array_key_exists('piwigo_privacy_rewrite_urls', $conf)
            ? self::toBool($conf['piwigo_privacy_rewrite_urls'], $defaultRewrite)
            : $defaultRewrite;

        $instance->allowWhitespaces = self::toBool($conf['piwigo_privacy_allow_whitespaces'] ?? false);
        $instance->allowSpecialChars = self::toBool($conf['piwigo_privacy_allow_special_chars'] ?? false);
        $instance->debug = self::toBool($conf['piwigo_privacy_debug'] ?? false);
        $instance->defaultRedirect = self::toBool($conf['piwigo_privacy_default_redirect'] ?? false);
        $rawDefaultImage = self::sanitizeHeaderValue($conf['piwigo_privacy_default_image'] ?? null, null);
        $instance->defaultImage = ($rawDefaultImage !== null && !str_contains($rawDefaultImage, '\\'))
            ? $rawDefaultImage
            : null;
        $instance->stripMetadata = self::toBool($conf['piwigo_privacy_strip_metadata'] ?? false);
        $instance->cacheControl = self::sanitizePrivateCacheControl($conf['piwigo_privacy_cache_control'] ?? null);
        $instance->corp = self::sanitizeCorp($conf['piwigo_privacy_corp'] ?? null);
        $instance->logDenials = self::toBool($conf['piwigo_privacy_log_denials'] ?? false);

        $dataLoc = $conf['data_location'] ?? '_data/';
        $dataLocStr = is_string($dataLoc) && $dataLoc !== '' ? $dataLoc : '_data/';
        $dataLocNorm = trim(PathAndUrlPolicy::stripRelativePrefixes($dataLocStr, false), '/');
        $instance->dataLocation = ($dataLocNorm === '' ? '_data' : $dataLocNorm) . '/';

        if (defined('PWG_DERIVATIVE_DIR')) {
            $rawDerivConst = constant('PWG_DERIVATIVE_DIR');
            $derivStr = is_string($rawDerivConst) ? $rawDerivConst : '';
            $derivTrim = trim(PathAndUrlPolicy::stripRelativePrefixes($derivStr, false), '/');
            $instance->derivativeDir = ($derivTrim === '' ? $instance->dataLocation . 'i' : $derivTrim) . '/';
        } else {
            $instance->derivativeDir = $instance->dataLocation . 'i/';
        }

        $syncRegex = $conf['sync_chars_regex'] ?? self::DEFAULT_SYNC_REGEX;
        $instance->syncCharsRegex = (is_string($syncRegex) && $syncRegex !== '' && @preg_match($syncRegex, '') !== false)
            ? $syncRegex
            : self::DEFAULT_SYNC_REGEX;

        $instance->basePath = self::sanitizePathPrefix($conf['piwigo_privacy_base_path'] ?? null, null);

        $threshold = $conf['derivatives_strip_metadata_threshold'] ?? 256000;
        $instance->stripMetadataThreshold = is_numeric($threshold) ? max(0, (int) $threshold) : 256000;
        $instance->showExif = self::toBool($conf['show_exif'] ?? true, true);
        $instance->enableFormats = self::toBool($conf['enable_formats'] ?? false);
        $instance->guestAccess = self::toBool($conf['guest_access'] ?? true, true);
        $instance->galleryLocked = self::toBool($conf['gallery_locked'] ?? false);

        $maxPixels = $conf['piwigo_privacy_max_source_pixels'] ?? self::DEFAULT_MAX_SOURCE_PIXELS;
        $instance->maxSourcePixels = is_numeric($maxPixels) && (int) $maxPixels > 0
            ? (int) $maxPixels
            : self::DEFAULT_MAX_SOURCE_PIXELS;

        $uploadDir = $conf['upload_dir'] ?? './upload';
        $instance->uploadDir = is_string($uploadDir) && $uploadDir !== ''
            ? rtrim($uploadDir, '/')
            : null;

        $instance->pictureExt = self::normalizeExtList(
            $conf['picture_ext'] ?? null,
            ['jpg', 'jpeg', 'png', 'gif', 'webp']
        );

        $defaultFileExt = array_merge(
            $instance->pictureExt,
            ['tiff', 'tif', 'mpg', 'zip', 'avi', 'mp3', 'ogg', 'pdf', 'svg', 'heic', 'vtt', 'srt']
        );
        $instance->fileExt = self::normalizeExtList($conf['file_ext'] ?? null, $defaultFileExt);

        $instance->formatExt = self::normalizeExtList(
            $conf['format_ext'] ?? null,
            ['cr2', 'tif', 'tiff', 'nef', 'dng', 'ai', 'psd']
        );

        $rawMimeMap = self::maybeUnserializeArray($conf['mime_types_for_ext'] ?? null);
        $mimeMap = [];
        if (is_array($rawMimeMap)) {
            foreach ($rawMimeMap as $ext => $types) {
                $extKey = strtolower((string) $ext);
                if (is_array($types) && isset($types[0]) && is_string($types[0]) && $types[0] !== '') {
                    $mimeMap[$extKey] = $types[0];
                } elseif (is_string($types) && $types !== '') {
                    $mimeMap[$extKey] = $types;
                }
            }
        }
        $instance->mimeTypesByExt = $mimeMap;

        return $instance;
    }

    /**
     * Full normalized gallery-relative media prefixes allowed for direct originals/sidecars
     * (never includes dataLocation or derivativeDir).
     *
     * @return string[]
     */
    public function getDirectMediaPrefixes(): array
    {
        $prefixes = ['upload/', 'galleries/'];

        if ($this->uploadDir !== null) {
            $stripped = trim(PathAndUrlPolicy::stripRelativePrefixes($this->uploadDir, true), '/');
            if ($stripped !== '' && $stripped !== '.' && $stripped !== '..') {
                $cand = $stripped . '/';
                if (!in_array($cand, $prefixes, true)) {
                    $prefixes[] = $cand;
                }
            }
        }

        return $prefixes;
    }

    /**
     * Returns allowed first path segments inside Piwigo root (for legacy /<id>/... detection & tests).
     *
     * @return string[]
     */
    public function getAllowedMediaRoots(bool $includeThemesAndPlugins = false): array
    {
        $roots = ['upload', 'galleries'];

        $derivRoot = explode('/', trim($this->derivativeDir, '/'))[0];
        if ($derivRoot !== '' && !in_array($derivRoot, $roots, true)) {
            $roots[] = $derivRoot;
        }

        $dataRoot = explode('/', trim($this->dataLocation, '/'))[0];
        if ($dataRoot !== '' && !in_array($dataRoot, $roots, true)) {
            $roots[] = $dataRoot;
        }

        if ($this->uploadDir !== null) {
            $trimmed = trim(PathAndUrlPolicy::stripRelativePrefixes($this->uploadDir, true), '/');
            if ($trimmed !== '' && $trimmed !== '.' && $trimmed !== '..') {
                $first = explode('/', $trimmed)[0];
                if ($first !== '' && $first !== '.' && $first !== '..' && !in_array($first, $roots, true)) {
                    $roots[] = $first;
                }
            }
        }

        if ($includeThemesAndPlugins) {
            $roots[] = 'themes';
            $roots[] = 'plugins';
        }

        return $roots;
    }

    /**
     * Returns concrete filesystem directories permitted for realpath() symlink containment checks.
     *
     * @return string[]
     */
    public function getAllowedRealBaseDirs(
        string $rootPath,
        bool $includeDerivativeDir = true,
        bool $includeThemesAndPlugins = false,
    ): array {
        $dirs = [
            PathAndUrlPolicy::joinRoot($rootPath, 'upload'),
            PathAndUrlPolicy::joinRoot($rootPath, 'galleries'),
        ];

        if ($this->uploadDir !== null && $this->uploadDir !== '.' && $this->uploadDir !== '..') {
            $dirs[] = PathAndUrlPolicy::joinRoot($rootPath, $this->uploadDir);
        }

        if ($includeDerivativeDir) {
            $dirs[] = PathAndUrlPolicy::joinRoot($rootPath, rtrim($this->derivativeDir, '/'));
        }

        if ($includeThemesAndPlugins) {
            $dirs[] = PathAndUrlPolicy::joinRoot($rootPath, 'themes');
            $dirs[] = PathAndUrlPolicy::joinRoot($rootPath, 'plugins');
        }

        return array_values(array_unique($dirs));
    }

    public static function toBool(mixed $value, bool $default = false): bool
    {
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (bool) $value;
        }
        if (is_string($value)) {
            $norm = strtolower(trim($value));
            if (in_array($norm, ['1', 'true', 'y', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($norm, ['', '0', 'false', 'n', 'no', 'off'], true)) {
                return false;
            }
            return $default;
        }
        return $default;
    }

    private static function sanitizeHeaderValue(mixed $value, ?string $default): ?string
    {
        if (!is_string($value) || $value === '' || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return $default;
        }
        return $value;
    }

    private static function sanitizeCorp(mixed $raw): string
    {
        $clean = self::sanitizeHeaderValue($raw, null);
        if ($clean === null) {
            return self::DEFAULT_CORP;
        }
        $normalized = strtolower(trim($clean));
        if (in_array($normalized, ['same-origin', 'same-site', 'cross-origin'], true)) {
            return $normalized;
        }
        return self::DEFAULT_CORP;
    }

    private static function sanitizePathPrefix(mixed $value, ?string $default): ?string
    {
        $clean = self::sanitizeHeaderValue($value, null);
        if ($clean === null
            || preg_match('/[?#\\\\\s]/', $clean) === 1
            || str_contains($clean, '..')
        ) {
            return $default;
        }
        return self::normalizeSlashWrapped($clean);
    }

    private static function sanitizePrivateCacheControl(mixed $raw): string
    {
        $clean = self::sanitizeHeaderValue($raw, null);
        if ($clean === null) {
            return self::DEFAULT_CACHE_CONTROL;
        }

        $tokens = self::splitCacheControlDirectives($clean);
        if ($tokens === null) {
            return self::DEFAULT_CACHE_CONTROL;
        }

        $kept = [];
        $hasUnqualifiedPrivateOrNoStore = false;

        foreach ($tokens as $token) {
            $eqPos = strpos($token, '=');
            $name = strtolower(trim($eqPos === false ? $token : substr($token, 0, $eqPos)));
            if ($name === '' || $name === 'public' || $name === 's-maxage') {
                continue;
            }
            if ($eqPos === false && ($name === 'private' || $name === 'no-store')) {
                $hasUnqualifiedPrivateOrNoStore = true;
            }
            $kept[] = $token;
        }

        if ($kept === []) {
            return self::DEFAULT_CACHE_CONTROL;
        }

        $normalized = implode(', ', $kept);
        if (!$hasUnqualifiedPrivateOrNoStore) {
            return 'private, ' . $normalized;
        }
        return $normalized;
    }

    /**
     * Splits HTTP Cache-Control header on commas outside double-quoted strings.
     * Returns null if an unclosed quote is detected.
     *
     * @return string[]|null
     */
    private static function splitCacheControlDirectives(string $raw): ?array
    {
        $tokens = [];
        $buf = '';
        $inQuotes = false;
        $escaped = false;
        $len = strlen($raw);

        for ($i = 0; $i < $len; $i++) {
            $ch = $raw[$i];
            if ($escaped) {
                $buf .= $ch;
                $escaped = false;
                continue;
            }
            if ($ch === '\\' && $inQuotes) {
                $buf .= $ch;
                $escaped = true;
                continue;
            }
            if ($ch === '"') {
                $inQuotes = !$inQuotes;
                $buf .= $ch;
                continue;
            }
            if ($ch === ',' && !$inQuotes) {
                $trimmed = trim($buf);
                if ($trimmed !== '') {
                    $tokens[] = $trimmed;
                }
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }

        if ($inQuotes) {
            return null;
        }

        $trimmed = trim($buf);
        if ($trimmed !== '') {
            $tokens[] = $trimmed;
        }

        return $tokens;
    }

    private static function normalizeSlashWrapped(string $raw): string
    {
        $trimmed = trim($raw, '/');
        return $trimmed === '' ? '/' : '/' . $trimmed . '/';
    }

    private static function maybeUnserializeArray(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && function_exists('\\safe_unserialize')) {
            return \safe_unserialize($value);
        }
        return $value;
    }

    /**
     * @param string[] $default
     * @return string[]
     */
    private static function normalizeExtList(mixed $raw, array $default): array
    {
        $resolved = self::maybeUnserializeArray($raw);
        if (!is_array($resolved)) {
            return array_values(array_unique($default));
        }

        $out = [];
        foreach ($resolved as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $ext = strtolower(trim((string) $item));
            if ($ext !== '') {
                $out[] = $ext;
            }
        }

        return array_values(array_unique($out));
    }
}
