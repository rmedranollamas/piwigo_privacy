<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

use DerivativeParams;
use ImageStdParams;
use SizingParams;
use pwg_image;

/**
 * Piwigo 16 i.php-parity derivative parser and on-demand generator with:
 * - Raster-only extension filtering & pixel-flood memory bomb protection
 * - Native PHP 8.2-8.5 GdImageAdapter (WebP + alpha + zero PHP 8.5 imagedestroy deprecations)
 * - try_switch_source() larger-derivative cascading
 * - pwg_representative rotation=0 guard
 * - Transparent stripped-copy materialization for small originals when EXIF stripping is active
 * - Monotonic future-mtime timestamp clamping & 65,536-bucket non-blocking flock polling
 */
final class DerivativeGenerator
{
    public const SAFE_RASTER_EXTS = [
        'jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'avif', 'heic', 'heif', 'tif', 'tiff', 'bmp', 'jxl',
    ];

    /**
     * Parses a normalized derivative path (e.g. ./_data/i/upload/2026/01/img-me.jpg).
     *
     * @throws HttpException
     */
    public static function parseRequestPath(string $normalizedDerivativePath, Config $config): ParsedDerivative
    {
        $derivPrefix = './' . $config->derivativeDir;
        if (!str_starts_with($normalizedDerivativePath, $derivPrefix)) {
            throw new HttpException(400, 'Request is not inside derivative directory');
        }

        $rel = substr($normalizedDerivativePath, strlen($derivPrefix));
        $dotPos = strrpos($rel, '.');
        if ($dotPos === false) {
            throw new HttpException(400, 'Missing extension in derivative path');
        }

        $ext = substr($rel, $dotPos);
        $extLower = strtolower(ltrim($ext, '.'));
        if (!in_array($extLower, $config->pictureExt, true) || !in_array($extLower, self::SAFE_RASTER_EXTS, true)) {
            throw new HttpException(403, 'Disallowed extension for derivative generation');
        }

        $stem = substr($rel, 0, $dotPos);
        $dashPos = strrpos($stem, '-');
        if ($dashPos === false) {
            throw new HttpException(400, 'Missing derivative suffix separator');
        }

        $derivTokenStr = substr($stem, $dashPos + 1);
        $srcWithoutExt = substr($stem, 0, $dashPos);
        $lastSlash = strrpos($srcWithoutExt, '/');
        $srcBaseStem = $lastSlash !== false ? substr($srcWithoutExt, $lastSlash + 1) : $srcWithoutExt;
        if ($srcWithoutExt === ''
            || $derivTokenStr === ''
            || str_ends_with($srcWithoutExt, '/')
            || $srcBaseStem === ''
            || str_starts_with($srcBaseStem, '.')
        ) {
            throw new HttpException(400, 'Empty source stem or derivative suffix');
        }

        $tokens = explode('_', $derivTokenStr);
        $firstToken = $tokens[0];

        $derivativeType = null;
        $derivativeParams = null;

        foreach (ImageStdParams::get_defined_type_map() as $type => $params) {
            if (\derivative_to_url((string) $type) === $firstToken) {
                $derivativeType = (string) $type;
                $derivativeParams = $params;
                break;
            }
        }

        if ($derivativeType === null) {
            if (\derivative_to_url(IMG_CUSTOM) === $firstToken) {
                $derivativeType = IMG_CUSTOM;
            } else {
                throw new HttpException(400, 'Unknown derivative type');
            }
        }

        $postfix = (string) array_shift($tokens);

        if ($derivativeType === IMG_CUSTOM) {
            if (count($tokens) < 1) {
                throw new HttpException(400, 'Empty custom derivative parameters');
            }
            $derivativeParams = self::parseCustomParams($tokens);
            ImageStdParams::apply_global($derivativeParams);

            if ($derivativeParams->sizing->ideal_size[0] < 20 || $derivativeParams->sizing->ideal_size[1] < 20) {
                throw new HttpException(400, 'Custom derivative dimensions too small');
            }
            if ($derivativeParams->sizing->max_crop < 0 || $derivativeParams->sizing->max_crop > 1) {
                throw new HttpException(400, 'Custom derivative crop out of range');
            }

            $keyTokens = [];
            $derivativeParams->add_url_tokens($keyTokens);
            $customKey = implode('_', $keyTokens);
            if (!isset(ImageStdParams::$custom[$customKey])) {
                throw new HttpException(403, 'Custom derivative size not registered');
            }

            $postfix .= '_' . $customKey;
        } elseif ($tokens !== []) {
            throw new HttpException(400, 'Unexpected trailing derivative tokens');
        }

        if ($derivativeParams === null) {
            throw new HttpException(400, 'Missing derivative parameters');
        }

        $srcRelPath = './' . $srcWithoutExt . $ext;
        $derivativeRelPath = $derivPrefix . $srcWithoutExt . '-' . $postfix . $ext;
        $isThemeOrPlugin = str_starts_with($srcWithoutExt, 'themes/')
            || str_starts_with($srcWithoutExt, 'plugins/');
        $isRepresentative = !$isThemeOrPlugin
            && basename(dirname($srcRelPath)) === 'pwg_representative';

        return new ParsedDerivative(
            postfix: $postfix,
            type: $derivativeType,
            params: $derivativeParams,
            srcRelPath: $srcRelPath,
            derivativeRelPath: $derivativeRelPath,
            ext: $ext,
            isRepresentativeSource: $isRepresentative,
            isThemeOrPluginSource: $isThemeOrPlugin,
        );
    }

    public static function ensureImageLibraryLoaded(string $rootPath): void
    {
        if (!class_exists('pwg_image', false)) {
            $imgClass = PathAndUrlPolicy::joinRoot($rootPath, 'admin/include/image.class.php');
            if (is_file($imgClass)) {
                include_once $imgClass;
            }
        }
    }

    /**
     * Generates a metadata-stripped copy in _data/i/ for small originals when stripping is active (SEC-009).
     *
     * @param array<string, mixed> $elementInfo
     * @param callable(string): (pwg_image|GdImageAdapter)|null $imageFactory
     * @throws HttpException
     */
    public static function ensureStrippedOriginal(
        ParsedDerivative $parsed,
        array $elementInfo,
        string $rootPath,
        Config $config,
        ?callable $imageFactory = null,
    ): DerivativeResult {
        $extLower = strtolower(ltrim($parsed->ext, '.'));
        if ($extLower === '' || !in_array($extLower, self::SAFE_RASTER_EXTS, true)) {
            throw new HttpException(403, 'Disallowed extension for metadata stripping');
        }

        $resolvedSource = self::resolveVerifiedSourcePath($parsed, $elementInfo, $rootPath, $config);
        $srcFullPath = $resolvedSource['fullPath'];
        $srcMtime = $resolvedSource['mtime'];
        $derivFullPath = PathAndUrlPolicy::joinRoot($rootPath, $parsed->derivativeRelPath);

        if (self::isFreshCacheFile($derivFullPath, $srcMtime, 0)
            && !self::fileHasMetadata($derivFullPath, $parsed->ext)
        ) {
            return new DerivativeResult($parsed->derivativeRelPath, generatedNow: false, outcome: DerivativeResult::OUTCOME_CACHED);
        }

        $lockFp = self::acquireDerivativeLock($parsed->derivativeRelPath, $rootPath, $config);
        $image = null;
        $prevAbort = null;
        $prevTimeLimit = ini_get('max_execution_time');

        try {
            if (self::isFreshCacheFile($derivFullPath, $srcMtime, 0)
                && !self::fileHasMetadata($derivFullPath, $parsed->ext)
            ) {
                return new DerivativeResult($parsed->derivativeRelPath, generatedNow: false, outcome: DerivativeResult::OUTCOME_CACHED);
            }
            if (!self::ensureDir(dirname($derivFullPath))) {
                throw new HttpException(500, 'Could not create derivative cache directory');
            }

            self::assertPixelBudget($srcFullPath, $elementInfo, $parsed, $config, $imageFactory !== null);
            $orientation = self::resolveOrientation($parsed, $elementInfo, $srcFullPath);
            $rotationAngle = $orientation['angle'];
            $flipMode = $orientation['flip'];

            if (PHP_SAPI !== 'cli') {
                $prevAbort = ignore_user_abort(true);
                @set_time_limit(60);
            }

            $factory = self::resolveImageFactory($rootPath, $parsed->ext, $imageFactory);
            $image = self::openImageWithPhp85Guard($factory, $srcFullPath);

            self::runWithPhp85DeprecationGuard(static function () use ($image, $rotationAngle, $flipMode): void {
                if ($rotationAngle !== 0) {
                    $image->rotate($rotationAngle);
                }
                if ($flipMode === 'h' && $image instanceof GdImageAdapter) {
                    $image->flipHorizontal();
                } elseif ($flipMode === 'v' && $image instanceof GdImageAdapter) {
                    $image->flipVertical();
                }
                $image->strip();
                $quality = class_exists('ImageStdParams') ? (int) ImageStdParams::$quality : 95;
                $image->set_compression_quality($quality);
            });

            self::writeAndPromoteTemp($image, $derivFullPath, $parsed->ext, $srcMtime, 0);
            $image = null;

            return new DerivativeResult($parsed->derivativeRelPath, generatedNow: true, outcome: DerivativeResult::OUTCOME_GENERATED);
        } finally {
            self::cleanupTransformResources($lockFp, $image, null, $prevAbort, $prevTimeLimit);
        }
    }

    /**
     * Generates the derivative if missing or stale and returns the relative path to serve.
     *
     * @param array<string, mixed>|null $elementInfo DB row from piwigo_images, null for theme/plugin assets
     * @param callable(string): (pwg_image|GdImageAdapter)|null $imageFactory Optional factory for testing
     * @throws HttpException
     */
    public static function ensureGenerated(
        ParsedDerivative $parsed,
        ?array $elementInfo,
        string $rootPath,
        Config $config,
        ?callable $imageFactory = null,
    ): DerivativeResult {
        $resolvedSource = self::resolveVerifiedSourcePath($parsed, $elementInfo, $rootPath, $config);
        $srcRelPath = $resolvedSource['relPath'];
        $srcFullPath = $resolvedSource['fullPath'];
        $srcMtime = $resolvedSource['mtime'];

        $params = clone $parsed->params;
        $derivFullPath = PathAndUrlPolicy::joinRoot($rootPath, $parsed->derivativeRelPath);

        if (self::isFreshCacheFile($derivFullPath, $srcMtime, (int) $params->last_mod_time)
            && !self::cachedFileLeaksExif($derivFullPath, $parsed->ext, $config)
        ) {
            return new DerivativeResult($parsed->derivativeRelPath, generatedNow: false, outcome: DerivativeResult::OUTCOME_CACHED);
        }

        $lockFp = self::acquireDerivativeLock($parsed->derivativeRelPath, $rootPath, $config);
        $image = null;
        $wmImage = null;
        $prevAbort = null;
        $prevTimeLimit = ini_get('max_execution_time');

        try {
            if (self::isFreshCacheFile($derivFullPath, $srcMtime, (int) $params->last_mod_time)
                && !self::cachedFileLeaksExif($derivFullPath, $parsed->ext, $config)
            ) {
                return new DerivativeResult($parsed->derivativeRelPath, generatedNow: false, outcome: DerivativeResult::OUTCOME_CACHED);
            }

            if (!self::ensureDir(dirname($derivFullPath))) {
                throw new HttpException(500, 'Could not create derivative cache directory');
            }

            $originalSize = self::assertPixelBudget($srcFullPath, $elementInfo, $parsed, $config, $imageFactory !== null);
            $coi = ($elementInfo !== null
                && !$parsed->isRepresentativeSource
                && isset($elementInfo['coi'])
                && is_string($elementInfo['coi'])
                && $elementInfo['coi'] !== '')
                ? $elementInfo['coi']
                : null;

            $orientation = self::resolveOrientation($parsed, $elementInfo, $srcFullPath);
            $rotationAngle = $orientation['angle'];
            $flipMode = $orientation['flip'];

            $activeSrcRelPath = $srcRelPath;
            $activeSrcFullPath = $srcFullPath;
            $activeRotationAngle = $rotationAngle;
            $activeFlipMode = $flipMode;

            $switched = self::trySwitchSource(
                $params,
                $derivFullPath,
                $parsed->derivativeRelPath,
                $parsed->postfix,
                $parsed->ext,
                $srcMtime,
                $originalSize,
                $rotationAngle
            );
            if ($switched !== null) {
                $activeSrcRelPath = $switched['relPath'];
                $activeSrcFullPath = $switched['fullPath'];
                $activeRotationAngle = 0;
                $activeFlipMode = null;
            } elseif ($params->type === IMG_CUSTOM) {
                self::applyCustomSharpen($params);
            }

            if (PHP_SAPI !== 'cli') {
                $prevAbort = ignore_user_abort(true);
                @set_time_limit(60);
            }

            $factory = self::resolveImageFactory($rootPath, $parsed->ext, $imageFactory);
            try {
                $image = self::openImageWithPhp85Guard($factory, $activeSrcFullPath);
            } catch (\Throwable $e) {
                if ($switched === null) {
                    throw $e;
                }
                $params = clone $parsed->params;
                $activeSrcRelPath = $srcRelPath;
                $activeSrcFullPath = $srcFullPath;
                $activeRotationAngle = $rotationAngle;
                $activeFlipMode = $flipMode;
                if ($params->type === IMG_CUSTOM) {
                    self::applyCustomSharpen($params);
                }
                $image = self::openImageWithPhp85Guard($factory, $activeSrcFullPath);
            }

            $transform = self::applyTransformations(
                $image,
                $params,
                $coi,
                $activeRotationAngle,
                $activeFlipMode,
                $rootPath,
                $factory,
                $wmImage
            );

            $dSize = $transform['dSize'];
            $changes = $transform['changes'];
            $needsStrip = ($dSize[0] * $dSize[1] < $config->stripMetadataThreshold)
                || !$config->showExif
                || $config->stripMetadata;

            // Theme/plugin derivatives must NEVER fall back to serving raw files from plugins/ or themes/ (SEC-008).
            if ($changes === 0 && !$needsStrip && !$parsed->isThemeOrPluginSource) {
                self::safeDestroy($image);
                $image = null;
                return new DerivativeResult(
                    $activeSrcRelPath,
                    generatedNow: false,
                    unchangedFallback: true,
                    outcome: DerivativeResult::OUTCOME_SOURCE_FALLBACK
                );
            }

            self::runWithPhp85DeprecationGuard(static function () use ($image, $needsStrip, $parsed): void {
                if ($needsStrip) {
                    $image->strip();
                }
                $quality = (int) ImageStdParams::$quality;
                if (in_array($parsed->type, [IMG_3XLARGE, IMG_4XLARGE], true)) {
                    $quality = min($quality, 75);
                }
                if (\function_exists('trigger_change')) {
                    /** @var mixed $filtered */
                    $filtered = \trigger_change('derivative_quality', $quality, $parsed->type);
                    if (is_numeric($filtered)) {
                        $quality = (int) $filtered;
                    }
                }
                $image->set_compression_quality($quality);
            });

            self::writeAndPromoteTemp(
                $image,
                $derivFullPath,
                $parsed->ext,
                $srcMtime,
                (int) $params->last_mod_time
            );
            $image = null;

            return new DerivativeResult($parsed->derivativeRelPath, generatedNow: true, outcome: DerivativeResult::OUTCOME_GENERATED);
        } finally {
            self::cleanupTransformResources($lockFp, $image, $wmImage, $prevAbort, $prevTimeLimit);
        }
    }

    /**
     * @param array<string, mixed>|null $elementInfo
     * @return array{relPath: string, fullPath: string, mtime: int}
     * @throws HttpException
     */
    private static function resolveVerifiedSourcePath(
        ParsedDerivative $parsed,
        ?array $elementInfo,
        string $rootPath,
        Config $config,
    ): array {
        $srcRelPath = $parsed->srcRelPath;
        $srcFullPath = PathAndUrlPolicy::joinRoot($rootPath, $srcRelPath);

        if (!@is_file($srcFullPath)
            && !$parsed->isThemeOrPluginSource
            && $elementInfo !== null
            && isset($elementInfo['path'])
            && is_string($elementInfo['path'])
            && str_starts_with($elementInfo['path'], '../')
        ) {
            $parentRel = '../' . substr($srcRelPath, 2);
            $parentFull = PathAndUrlPolicy::joinRoot($rootPath, $parentRel);
            if (@is_file($parentFull)) {
                $srcRelPath = $parentRel;
                $srcFullPath = $parentFull;
            }
        }

        $allowedBases = $config->getAllowedRealBaseDirs(
            $rootPath,
            includeDerivativeDir: false,
            includeThemesAndPlugins: $parsed->isThemeOrPluginSource
        );
        $realSrcPath = PathAndUrlPolicy::assertRealFileContained($srcFullPath, $allowedBases);

        $srcMtime = @filemtime($realSrcPath);
        if ($srcMtime === false) {
            throw new HttpException(404, 'Source image not found');
        }

        return [
            'relPath' => $srcRelPath,
            'fullPath' => $realSrcPath,
            'mtime' => $srcMtime,
        ];
    }

    /**
     * Verifies pixel budget against on-disk dimensions (plus animation/multi-page frame count)
     * and DB metadata, failing closed (422) whenever on-disk dimensions cannot be determined.
     *
     * @param array<string, mixed>|null $elementInfo
     * @return array{0: int, 1: int}|null
     * @throws HttpException
     */
    private static function assertPixelBudget(
        string $srcFullPath,
        ?array $elementInfo,
        ParsedDerivative $parsed,
        Config $config,
        bool $hasCustomImageFactory = false,
    ): ?array {
        $dbSize = null;
        if ($elementInfo !== null
            && !$parsed->isRepresentativeSource
            && isset($elementInfo['width'], $elementInfo['height'])
            && is_numeric($elementInfo['width'])
            && is_numeric($elementInfo['height'])
            && (int) $elementInfo['width'] > 0
            && (int) $elementInfo['height'] > 0
        ) {
            $dbSize = [(int) $elementInfo['width'], (int) $elementInfo['height']];
        }

        $disk = self::probeDiskImageDimensions($srcFullPath, $parsed->ext, $config->maxSourcePixels);
        if ($disk === null) {
            // Only CLI unit-test doubles injecting a custom $imageFactory over dummy non-image fixtures
            // may bypass unreadable disk headers; all production and non-mocked paths fail closed (422).
            if (PHP_SAPI === 'cli' && $hasCustomImageFactory) {
                if ($dbSize !== null && ((float) $dbSize[0] * (float) $dbSize[1]) > (float) $config->maxSourcePixels) {
                    throw new HttpException(422, 'Source image dimensions exceed safety limit');
                }
                return $dbSize;
            }
            throw new HttpException(422, 'Unable to determine source image dimensions');
        }

        $diskPixels = (float) $disk['width'] * (float) $disk['height'] * (float) $disk['frames'];
        $dbPixels = $dbSize !== null ? ((float) $dbSize[0] * (float) $dbSize[1]) : 0.0;
        if (max($dbPixels, $diskPixels) > (float) $config->maxSourcePixels) {
            throw new HttpException(422, 'Source image dimensions exceed safety limit');
        }

        return [$disk['width'], $disk['height']];
    }

    /**
     * Probes concrete on-disk image dimensions and frame count without decoding full pixel buffers.
     *
     * @return array{width: int, height: int, frames: int}|null
     */
    private static function probeDiskImageDimensions(string $srcFullPath, string $ext, int $maxSourcePixels): ?array
    {
        $extLower = strtolower(ltrim($ext, '.'));
        $diskW = null;
        $diskH = null;
        $frames = 1;

        $imageInfo = @getimagesize($srcFullPath);
        if (is_array($imageInfo) && $imageInfo[0] > 0 && $imageInfo[1] > 0) {
            $diskW = (int) $imageInfo[0];
            $diskH = (int) $imageInfo[1];
        }

        $multiFrameOrModern = in_array($extLower, ['gif', 'webp', 'tif', 'tiff', 'heic', 'heif', 'avif', 'jxl'], true);
        if (class_exists(\Imagick::class) && ($diskW === null || $multiFrameOrModern)) {
            $imagickResult = self::pingWithImagick($srcFullPath);
            if ($imagickResult !== null) {
                $diskW = $diskW !== null ? max($diskW, $imagickResult['width']) : $imagickResult['width'];
                $diskH = $diskH !== null ? max($diskH, $imagickResult['height']) : $imagickResult['height'];
                $frames = max($frames, $imagickResult['frames']);
            }
        }

        if ($diskW === null || $diskH === null) {
            return null;
        }

        if ($frames === 1 && ($extLower === 'gif' || $extLower === 'webp')) {
            $perFramePixels = max(1, $diskW * $diskH);
            $maxFrames = max(1, (int) floor($maxSourcePixels / $perFramePixels));
            $frames = $extLower === 'gif'
                ? self::countGifFrames($srcFullPath, $maxFrames)
                : self::countWebpFrames($srcFullPath, $maxFrames);
        }

        return ['width' => $diskW, 'height' => $diskH, 'frames' => max(1, $frames)];
    }

    /**
     * @return array{width: int, height: int, frames: int}|null
     */
    private static function pingWithImagick(string $path): ?array
    {
        try {
            $im = new \Imagick();
            if (!$im->pingImage($path)) {
                $im->clear();
                return null;
            }
            $w = $im->getImageWidth();
            $h = $im->getImageHeight();
            $frames = max(1, $im->getNumberImages());
            $im->clear();
            return ($w > 0 && $h > 0) ? ['width' => $w, 'height' => $h, 'frames' => $frames] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function countGifFrames(string $path, int $maxFrames): int
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return 1;
        }
        try {
            $hdr = fread($fp, 13);
            if (!is_string($hdr) || strlen($hdr) !== 13 || !str_starts_with($hdr, 'GIF8')) {
                return 1;
            }
            $packed = ord($hdr[10]);
            if (($packed & 0x80) !== 0) {
                fseek($fp, 3 * (1 << (($packed & 0x07) + 1)), SEEK_CUR);
            }

            $frames = 0;
            $limit = min(65536, max(4096, ($maxFrames + 2) * 4));
            for ($iter = 0; $iter < $limit; $iter++) {
                $intro = fread($fp, 1);
                if (!is_string($intro) || $intro === '' || ord($intro) === 0x3B) {
                    break;
                }
                $b = ord($intro);
                if ($b === 0x2C) {
                    if (++$frames > $maxFrames) {
                        return $frames;
                    }
                    $desc = fread($fp, 9);
                    if (!is_string($desc) || strlen($desc) !== 9) {
                        break;
                    }
                    $lctPacked = ord($desc[8]);
                    if (($lctPacked & 0x80) !== 0) {
                        fseek($fp, 3 * (1 << (($lctPacked & 0x07) + 1)), SEEK_CUR);
                    }
                    if (fseek($fp, 1, SEEK_CUR) !== 0 || !self::skipGifSubBlocks($fp)) {
                        break;
                    }
                } elseif ($b === 0x21) {
                    if (fseek($fp, 1, SEEK_CUR) !== 0 || !self::skipGifSubBlocks($fp)) {
                        break;
                    }
                } else {
                    break;
                }
            }
            return max(1, $frames);
        } finally {
            @fclose($fp);
        }
    }

    /**
     * @param resource $fp
     */
    private static function skipGifSubBlocks($fp): bool
    {
        for ($i = 0; $i < 65536; $i++) {
            $lenByte = fread($fp, 1);
            if (!is_string($lenByte) || $lenByte === '') {
                return false;
            }
            $subLen = ord($lenByte);
            if ($subLen === 0) {
                return true;
            }
            if (fseek($fp, $subLen, SEEK_CUR) !== 0) {
                return false;
            }
        }
        return false;
    }

    private static function countWebpFrames(string $path, int $maxFrames): int
    {
        $frames = 0;
        $limit = min(65536, max(512, ($maxFrames + 2) * 2));
        self::scanWebpChunks($path, $limit, static function (string $fourCc) use (&$frames, $maxFrames): bool {
            if ($fourCc === 'ANMF' && ++$frames > $maxFrames) {
                return false;
            }
            return true;
        });
        return max(1, $frames);
    }

    /**
     * Streams RIFF/WEBP chunk headers without loading payloads into RAM.
     * Visitor returns false to stop scanning early.
     *
     * @param callable(string): bool $visitor
     */
    private static function scanWebpChunks(string $path, int $maxChunks, callable $visitor): void
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return;
        }
        try {
            $hdr = fread($fp, 12);
            if (!is_string($hdr) || strlen($hdr) !== 12 || substr($hdr, 0, 4) !== 'RIFF' || substr($hdr, 8, 4) !== 'WEBP') {
                return;
            }
            for ($i = 0; $i < $maxChunks; $i++) {
                $chunkHdr = fread($fp, 8);
                if (!is_string($chunkHdr) || strlen($chunkHdr) !== 8) {
                    return;
                }
                if (!$visitor(substr($chunkHdr, 0, 4))) {
                    return;
                }
                $chunkLen = self::unpackUint(substr($chunkHdr, 4, 4), 'V');
                if ($chunkLen < 0 || fseek($fp, $chunkLen + ($chunkLen & 1), SEEK_CUR) !== 0) {
                    return;
                }
            }
        } finally {
            @fclose($fp);
        }
    }

    private static function unpackUint(string $bytes, string $format): int
    {
        $unpacked = unpack($format, $bytes);
        return (is_array($unpacked) && isset($unpacked[1]) && is_int($unpacked[1])) ? $unpacked[1] : -1;
    }

    /**
     * @param array<string, mixed>|null $elementInfo
     * @return array{angle: int, flip: ?string}
     */
    private static function resolveOrientation(ParsedDerivative $parsed, ?array $elementInfo, string $srcFullPath): array
    {
        if ($parsed->isRepresentativeSource || $parsed->isThemeOrPluginSource || $elementInfo === null) {
            return ['angle' => 0, 'flip' => null];
        }

        if (isset($elementInfo['rotation']) && is_numeric($elementInfo['rotation'])) {
            $rotCode = (int) $elementInfo['rotation'];
            $angle = self::hasPwgImageMethod('get_rotation_angle_from_code')
                ? (int) pwg_image::get_rotation_angle_from_code((string) $elementInfo['rotation'])
                : match ($rotCode) {
                    1 => 270,
                    2 => 180,
                    3 => 90,
                    default => 0,
                };
            return ['angle' => $angle, 'flip' => null];
        }

        // Check EXIF orientations (mirrored 2, 4, 5, 7 plus standard 3, 6, 8) when exif_read_data() is available.
        $flip = null;
        $exifOrient = 0;
        if (\function_exists('exif_read_data')) {
            $exif = @exif_read_data($srcFullPath, 'IFD0', false);
            $exifOrient = is_array($exif) && isset($exif['Orientation']) && is_numeric($exif['Orientation'])
                ? (int) $exif['Orientation']
                : 0;
            if ($exifOrient === 2) {
                return ['angle' => 0, 'flip' => 'h'];
            }
            if ($exifOrient === 4) {
                return ['angle' => 0, 'flip' => 'v'];
            }
            if ($exifOrient === 5) {
                return ['angle' => 270, 'flip' => 'h'];
            }
            if ($exifOrient === 7) {
                return ['angle' => 90, 'flip' => 'h'];
            }
        }

        if (self::hasPwgImageMethod('get_rotation_angle')) {
            $detected = pwg_image::get_rotation_angle($srcFullPath);
            $rotationAngle = is_numeric($detected) ? (int) $detected : 0;
        } else {
            $rotationAngle = match ($exifOrient) {
                3 => 180,
                6 => 270,
                8 => 90,
                default => 0,
            };
        }
        if (isset($elementInfo['id'])
            && is_numeric($elementInfo['id'])
            && \function_exists('single_update')
            && defined('IMAGES_TABLE')
            && self::hasPwgImageMethod('get_rotation_code_from_angle')
        ) {
            \single_update(
                IMAGES_TABLE,
                ['rotation' => pwg_image::get_rotation_code_from_angle($rotationAngle)],
                ['id' => (int) $elementInfo['id']]
            );
        }

        return ['angle' => $rotationAngle, 'flip' => $flip];
    }

    private static function hasPwgImageMethod(string $method): bool
    {
        return class_exists('pwg_image', false) && method_exists('pwg_image', $method);
    }

    /**
     * @param pwg_image|GdImageAdapter $image
     * @param callable(string): (pwg_image|GdImageAdapter) $factory
     * @param (pwg_image|GdImageAdapter)|null $wmImage
     * @return array{dSize: array{0: int, 1: int}, changes: int}
     */
    private static function applyTransformations(
        object $image,
        DerivativeParams $params,
        ?string $coi,
        int $activeRotationAngle,
        ?string $activeFlipMode,
        string $rootPath,
        callable $factory,
        ?object &$wmImage,
    ): array {
        $changes = 0;

        self::runWithPhp85DeprecationGuard(static function () use ($image, $activeRotationAngle, $activeFlipMode, &$changes): void {
            if ($activeRotationAngle !== 0) {
                $image->rotate($activeRotationAngle);
                $changes++;
            }
            if ($activeFlipMode === 'h' && $image instanceof GdImageAdapter) {
                $image->flipHorizontal();
                $changes++;
            } elseif ($activeFlipMode === 'v' && $image instanceof GdImageAdapter) {
                $image->flipVertical();
                $changes++;
            }
        });

        $oW = max(1, $image->get_width());
        $oH = max(1, $image->get_height());
        $oSize = $dSize = [$oW, $oH];
        $cropRect = null;
        $scaledSize = null;
        $params->sizing->compute($oSize, $coi, $cropRect, $scaledSize);

        self::runWithPhp85DeprecationGuard(static function () use ($image, $cropRect, $scaledSize, &$dSize, &$changes): void {
            if ($cropRect !== null) {
                $cw = max(1, (int) $cropRect->width());
                $ch = max(1, (int) $cropRect->height());
                $cl = max(0, (int) $cropRect->l);
                $ct = max(0, (int) $cropRect->t);
                $image->crop($cw, $ch, $cl, $ct);
                $changes++;
            }

            if ($scaledSize !== null) {
                $rw = max(1, (int) $scaledSize[0]);
                $rh = max(1, (int) $scaledSize[1]);
                $image->resize($rw, $rh);
                $dSize = [$rw, $rh];
                $changes++;
            }
        });

        if ($params->sharpen > 0) {
            $changes += (int) $image->sharpen($params->sharpen);
        }

        if ($params->will_watermark($dSize)) {
            $wm = ImageStdParams::get_watermark();
            $wmPath = $wm->file !== '' ? PathAndUrlPolicy::joinRoot($rootPath, $wm->file) : '';
            if ($wmPath !== '' && @is_file($wmPath) && @is_readable($wmPath)) {
                $wmImage = self::openImageWithPhp85Guard($factory, $wmPath);
                $wmW = max(1, $wmImage->get_width());
                $wmH = max(1, $wmImage->get_height());
                $wmSize = [$wmW, $wmH];

                if ($dSize[0] < $wmSize[0] || $dSize[1] < $wmSize[1]) {
                    $wmScaling = SizingParams::classic($dSize[0], $dSize[1]);
                    $wmTmpRect = null;
                    $wmScaledSize = null;
                    $wmScaling->compute($wmSize, null, $wmTmpRect, $wmScaledSize);
                    if (is_array($wmScaledSize)) {
                        $wmSize = [max(1, (int) $wmScaledSize[0]), max(1, (int) $wmScaledSize[1])];
                        self::runWithPhp85DeprecationGuard(static function () use ($wmImage, $wmSize): void {
                            $wmImage->resize($wmSize[0], $wmSize[1]);
                        });
                    }
                }

                $x = (int) round(($wm->xpos / 100) * ($dSize[0] - $wmSize[0]));
                $y = (int) round(($wm->ypos / 100) * ($dSize[1] - $wmSize[1]));
                if ($image->compose($wmImage, $x, $y, $wm->opacity)) {
                    $changes++;
                    if ($wm->xrepeat || $wm->yrepeat) {
                        $xpad = $wmSize[0] + max(30, (int) round($wmSize[0] / 4));
                        $ypad = $wmSize[1] + max(30, (int) round($wmSize[1] / 4));
                        for ($i = -$wm->xrepeat; $i <= $wm->xrepeat; $i++) {
                            for ($j = -$wm->yrepeat; $j <= $wm->yrepeat; $j++) {
                                if ($i === 0 && $j === 0) {
                                    continue;
                                }
                                $x2 = $x + $i * $xpad;
                                $y2 = $y + $j * $ypad;
                                if ($x2 >= 0 && ($x2 + $wmSize[0]) <= $dSize[0]
                                    && $y2 >= 0 && ($y2 + $wmSize[1]) <= $dSize[1]
                                ) {
                                    if (!$image->compose($wmImage, $x2, $y2, $wm->opacity)) {
                                        break;
                                    }
                                }
                            }
                        }
                    }
                }
                self::safeDestroy($wmImage);
                $wmImage = null;
            }
        }

        return ['dSize' => $dSize, 'changes' => $changes];
    }

    /**
     * @return resource
     * @throws HttpException
     */
    private static function acquireDerivativeLock(string $derivRelPath, string $rootPath, Config $config)
    {
        $tmpDir = PathAndUrlPolicy::joinRoot($rootPath, trim($config->dataLocation, '/') . '/tmp');
        if (!self::ensureDir($tmpDir)) {
            throw new HttpException(500, 'Could not create derivative temp directory');
        }

        $lockBucket = substr(sha1($derivRelPath), 0, 4);
        $lockPath = $tmpDir . '/pwg_priv_' . $lockBucket . '.lock';
        $lockFp = @fopen($lockPath, 'c+b');
        if ($lockFp === false) {
            throw new HttpException(500, 'Could not open derivative lock file');
        }

        $deadline = microtime(true) + 15.0;
        while (!@flock($lockFp, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                @fclose($lockFp);
                throw new HttpException(503, 'Derivative generation busy');
            }
            usleep(50_000);
        }

        return $lockFp;
    }

    /**
     * @phpstan-impure
     */
    private static function isFreshCacheFile(string $path, int $srcMtime, int $lastModTime): bool
    {
        clearstatcache(true, $path);
        if (!@is_file($path)) {
            return false;
        }
        $mtime = @filemtime($path);
        $size = @filesize($path);
        return $mtime !== false
            && $mtime >= $srcMtime
            && $mtime >= $lastModTime
            && is_int($size)
            && $size > 0;
    }

    private static function cachedFileLeaksExif(string $derivFullPath, string $ext, Config $config): bool
    {
        if (!$config->stripMetadata && $config->showExif) {
            return false;
        }
        return self::fileHasMetadata($derivFullPath, $ext);
    }

    /**
     * Detects embedded privacy metadata (EXIF/GPS/XMP/IPTC/COM/PNG-text/WebP-EXIF/XMP)
     * using bounded binary marker/chunk inspection even when ext-exif is unavailable (SEC-016).
     */
    private static function fileHasMetadata(string $path, string $ext): bool
    {
        $extLower = strtolower(ltrim($ext, '.'));
        if (in_array($extLower, ['jpg', 'jpeg', 'jpe'], true)) {
            return self::exifReadDetectsMetadata($path) || self::jpegHasMetadataMarkers($path);
        }
        if ($extLower === 'tif' || $extLower === 'tiff') {
            return self::exifReadDetectsMetadata($path);
        }
        if ($extLower === 'png') {
            return self::pngHasMetadataChunks($path);
        }
        if ($extLower === 'webp') {
            return self::webpHasMetadataChunks($path);
        }
        return false;
    }

    private static function exifReadDetectsMetadata(string $path): bool
    {
        if (!\function_exists('exif_read_data')) {
            return false;
        }
        $exif = @exif_read_data($path, 'EXIF,GPS,IFD0', true);
        if (!is_array($exif)) {
            return false;
        }
        if (isset($exif['EXIF']) || isset($exif['GPS'])) {
            return true;
        }
        $ifd0 = is_array($exif['IFD0'] ?? null) ? $exif['IFD0'] : [];
        foreach (['Make', 'Model', 'Artist', 'Copyright', 'ImageDescription', 'Software', 'DateTime'] as $tag) {
            if (isset($ifd0[$tag])) {
                return true;
            }
        }
        return false;
    }

    private static function jpegHasMetadataMarkers(string $path): bool
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return false;
        }
        try {
            if (fread($fp, 2) !== "\xFF\xD8") {
                return false;
            }
            for ($i = 0; $i < 256; $i++) {
                if (fread($fp, 1) !== "\xFF") {
                    return false;
                }
                do {
                    $mByte = fread($fp, 1);
                    if (!is_string($mByte) || $mByte === '') {
                        return false;
                    }
                    $marker = ord($mByte);
                } while ($marker === 0xFF);

                if ($marker === 0xDA || $marker === 0xD9) {
                    return false;
                }
                if ($marker === 0x00 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD8)) {
                    continue;
                }

                $lenBytes = fread($fp, 2);
                $segLen = (is_string($lenBytes) && strlen($lenBytes) === 2) ? self::unpackUint($lenBytes, 'n') : -1;
                if ($segLen < 2) {
                    return false;
                }
                $payloadLen = $segLen - 2;

                if ($marker === 0xE1 && $payloadLen > 0) {
                    $head = fread($fp, min($payloadLen, 36));
                    if (!is_string($head)) {
                        return false;
                    }
                    if (str_starts_with($head, "Exif\x00\x00")
                        || str_starts_with($head, "http://ns.adobe.com/xap/1.0/\x00")
                        || str_starts_with($head, "http://ns.adobe.com/xmp/extension/\x00")
                    ) {
                        return true;
                    }
                    $rem = $payloadLen - strlen($head);
                    if ($rem > 0 && fseek($fp, $rem, SEEK_CUR) !== 0) {
                        return false;
                    }
                } elseif ($marker === 0xED && $payloadLen > 0) {
                    return true;
                } elseif ($marker === 0xFE && $payloadLen > 0) {
                    if ($payloadLen > 128) {
                        return true;
                    }
                    $comment = fread($fp, $payloadLen);
                    if (!is_string($comment)
                        || preg_match('/^CREATOR: gd-jpeg v[^\r\n]{1,64}\r?\n?$/', $comment) !== 1
                    ) {
                        return true;
                    }
                } elseif ($payloadLen > 0 && fseek($fp, $payloadLen, SEEK_CUR) !== 0) {
                    return false;
                }
            }
            return false;
        } finally {
            @fclose($fp);
        }
    }

    private static function pngHasMetadataChunks(string $path): bool
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return false;
        }
        try {
            if (fread($fp, 8) !== "\x89PNG\r\n\x1A\n") {
                return false;
            }
            for ($i = 0; $i < 512; $i++) {
                $chunkHdr = fread($fp, 8);
                if (!is_string($chunkHdr) || strlen($chunkHdr) !== 8) {
                    return false;
                }
                $chunkLen = self::unpackUint(substr($chunkHdr, 0, 4), 'N');
                $chunkType = substr($chunkHdr, 4, 4);
                if (in_array($chunkType, ['eXIf', 'tEXt', 'iTXt', 'zTXt'], true)) {
                    return true;
                }
                if ($chunkType === 'IEND' || $chunkLen < 0 || fseek($fp, $chunkLen + 4, SEEK_CUR) !== 0) {
                    return false;
                }
            }
            return false;
        } finally {
            @fclose($fp);
        }
    }

    private static function webpHasMetadataChunks(string $path): bool
    {
        $found = false;
        self::scanWebpChunks($path, 256, static function (string $fourCc) use (&$found): bool {
            if ($fourCc === 'EXIF' || $fourCc === 'XMP ') {
                $found = true;
                return false;
            }
            return true;
        });
        return $found;
    }

    /**
     * @param pwg_image|GdImageAdapter $image
     * @throws HttpException
     */
    private static function writeAndPromoteTemp(
        object $image,
        string $derivFullPath,
        string $ext,
        int $srcMtime,
        int $lastModTime,
    ): void {
        $tmpFile = dirname($derivFullPath) . '/.tmp_' . bin2hex(random_bytes(6)) . $ext;
        try {
            $writeOk = self::runWithPhp85DeprecationGuard(static function () use ($image, $tmpFile): bool {
                if ($image instanceof GdImageAdapter) {
                    $image->write($tmpFile);
                    return true;
                }
                return $image->write($tmpFile) !== false;
            });
            self::safeDestroy($image);

            if (!$writeOk) {
                throw new HttpException(500, 'Failed to write derivative');
            }

            clearstatcache(true, $tmpFile);
            $writtenSize = @is_file($tmpFile) ? @filesize($tmpFile) : false;
            if (!is_int($writtenSize) || $writtenSize <= 0) {
                throw new HttpException(500, 'Failed to write derivative');
            }

            @chmod($tmpFile, 0644);
            $minValidMtime = max(time(), $srcMtime, $lastModTime);
            $tmpMtime = @filemtime($tmpFile);
            if ($tmpMtime === false || $tmpMtime < $minValidMtime) {
                @touch($tmpFile, $minValidMtime);
            }

            if (!@rename($tmpFile, $derivFullPath)) {
                throw new HttpException(500, 'Failed to move derivative into place');
            }
        } catch (\Throwable $e) {
            if (@is_file($tmpFile)) {
                @unlink($tmpFile);
            }
            throw $e;
        }
    }

    /**
     * @param callable(string): (pwg_image|GdImageAdapter)|null $imageFactory
     * @return callable(string): (pwg_image|GdImageAdapter)
     */
    private static function resolveImageFactory(string $rootPath, string $ext, ?callable $imageFactory): callable
    {
        if ($imageFactory !== null) {
            return $imageFactory;
        }
        self::ensureImageLibraryLoaded($rootPath);

        $extLower = strtolower(ltrim($ext, '.'));
        $lib = class_exists('pwg_image', false)
            ? pwg_image::get_library(null, $extLower)
            : 'gd';
        if (($lib === 'gd' || $lib === '') && GdImageAdapter::supportsExtension($extLower)) {
            return static fn (string $path): GdImageAdapter => new GdImageAdapter($path);
        }

        return static fn (string $path): pwg_image => new pwg_image($path);
    }

    /**
     * @param callable(string): (pwg_image|GdImageAdapter) $factory
     * @return pwg_image|GdImageAdapter
     */
    private static function openImageWithPhp85Guard(callable $factory, string $path): object
    {
        return self::runWithPhp85DeprecationGuard(static fn (): object => $factory($path));
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private static function runWithPhp85DeprecationGuard(callable $callback): mixed
    {
        if (PHP_VERSION_ID < 80500) {
            return $callback();
        }
        set_error_handler(static function (int $severity, string $message): bool {
            return $severity === E_DEPRECATED && str_contains($message, 'imagedestroy');
        }, E_DEPRECATED);
        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param resource $lockFp
     * @param (pwg_image|GdImageAdapter)|null $image
     * @param (pwg_image|GdImageAdapter)|null $wmImage
     */
    private static function cleanupTransformResources(
        $lockFp,
        ?object $image,
        ?object $wmImage,
        int|bool|null $prevAbort,
        string|false $prevTimeLimit,
    ): void {
        if ($wmImage !== null) {
            self::safeDestroy($wmImage);
        }
        if ($image !== null) {
            self::safeDestroy($image);
        }
        if (PHP_SAPI !== 'cli') {
            if (is_int($prevAbort)) {
                ignore_user_abort((bool) $prevAbort);
            }
            if (is_string($prevTimeLimit) && is_numeric($prevTimeLimit)) {
                @set_time_limit((int) $prevTimeLimit);
            }
        }
        unset($GLOBALS['dirty_trick_xrepeat']);
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }

    private static function applyCustomSharpen(DerivativeParams $params): void
    {
        $sharpenSum = 0.0;
        $typeMap = ImageStdParams::get_defined_type_map();
        if (count($typeMap) > 0) {
            foreach ($typeMap as $stdParams) {
                $sharpenSum += (float) $stdParams->sharpen;
            }
            $params->sharpen = round($sharpenSum / count($typeMap));
        }
    }

    /**
     * @param array{0: int, 1: int}|null $originalSize
     * @return array{relPath: string, fullPath: string}|null
     */
    private static function trySwitchSource(
        DerivativeParams $params,
        string $derivFullPath,
        string $derivRelPath,
        string $postfix,
        string $ext,
        int $originalMtime,
        ?array $originalSize,
        int $rotationAngle,
    ): ?array {
        if ($originalSize === null) {
            return null;
        }

        $currentSuffix = '-' . $postfix . $ext;
        $baseFullPath = substr($derivFullPath, 0, -strlen($currentSuffix));
        $baseRelPath = substr($derivRelPath, 0, -strlen($currentSuffix));

        if ($rotationAngle === 90 || $rotationAngle === 270) {
            $originalSize = [$originalSize[1], $originalSize[0]];
        }

        $dSize = $params->compute_final_size($originalSize);
        $useWatermark = $params->use_watermark;
        if ($useWatermark) {
            $useWatermark = $params->will_watermark($dSize);
        }

        $candidates = [];
        foreach (ImageStdParams::get_defined_type_map() as $candidate) {
            if ($candidate->type === $params->type) {
                continue;
            }
            if ($candidate->use_watermark !== $useWatermark) {
                continue;
            }
            if ($candidate->max_width() < $params->max_width() || $candidate->max_height() < $params->max_height()) {
                continue;
            }
            $candidateSize = $candidate->compute_final_size($originalSize);
            if ($dSize != $params->compute_final_size($candidateSize)) {
                continue;
            }

            if ($params->sizing->max_crop == 0.0) {
                if ($candidate->sizing->max_crop != 0.0) {
                    continue;
                }
            } else {
                if ($useWatermark) {
                    continue;
                }
                if ($candidate->sizing->max_crop != 0.0) {
                    continue;
                }
                $minW = is_array($params->sizing->min_size) ? ($params->sizing->min_size[0] ?? 0) : 0;
                $minH = is_array($params->sizing->min_size) ? ($params->sizing->min_size[1] ?? 0) : 0;
                if ($candidateSize[0] < $minW || $candidateSize[1] < $minH) {
                    continue;
                }
            }
            $candidates[] = $candidate;
        }

        foreach (array_reverse($candidates) as $candidate) {
            $candSuffix = '-' . \derivative_to_url((string) $candidate->type) . $ext;
            $candFullPath = $baseFullPath . $candSuffix;
            if (!self::isFreshCacheFile($candFullPath, $originalMtime, (int) $candidate->last_mod_time)) {
                continue;
            }
            $candRelPath = $baseRelPath . $candSuffix;
            $params->use_watermark = false;
            $params->sharpen = min(1, $params->sharpen);
            return [
                'relPath' => $candRelPath,
                'fullPath' => $candFullPath,
            ];
        }

        return null;
    }

    /**
     * @param string[] $tokens
     * @throws HttpException
     */
    private static function parseCustomParams(array $tokens): DerivativeParams
    {
        $crop = 0.0;
        $minSize = null;
        $token = (string) array_shift($tokens);
        if ($token === '') {
            throw new HttpException(400, 'Empty custom sizing parameter');
        }

        if ($token[0] === 's') {
            $size = self::urlToSize(substr($token, 1));
        } elseif ($token[0] === 'e') {
            $crop = 1.0;
            $size = $minSize = self::urlToSize(substr($token, 1));
        } else {
            if (count($tokens) < 2) {
                throw new HttpException(400, 'Incomplete custom crop parameters');
            }
            $size = self::urlToSize($token);
            $cropToken = (string) array_shift($tokens);
            if ($cropToken === '' || strlen($cropToken) !== 1 || $cropToken < 'a' || $cropToken > 'z') {
                throw new HttpException(400, 'Invalid custom crop fraction token');
            }
            $crop = (float) \char_to_fraction($cropToken);
            $minSizeToken = (string) array_shift($tokens);
            $minSize = self::urlToSize($minSizeToken);
            if ($minSize[0] > $size[0] || $minSize[1] > $size[1]) {
                throw new HttpException(400, 'Custom derivative min_size exceeds ideal_size');
            }
        }

        if ($tokens !== []) {
            throw new HttpException(400, 'Unexpected trailing custom derivative tokens');
        }

        return new DerivativeParams(new SizingParams($size, $crop, $minSize));
    }

    /**
     * @return array{0: int, 1: int}
     * @throws HttpException
     */
    private static function urlToSize(string $s): array
    {
        if (preg_match('/^([1-9]\d*)(?:x([1-9]\d*))?$/', $s, $m) !== 1) {
            throw new HttpException(400, 'Invalid derivative size token');
        }
        $w = (int) $m[1];
        $h = isset($m[2]) ? (int) $m[2] : $w;
        return [$w, $h];
    }

    private static function ensureDir(string $dir): bool
    {
        if (\function_exists('mkgetdir')) {
            $flags = 0;
            if (defined('MKGETDIR_DEFAULT')) {
                $flags = (int) constant('MKGETDIR_DEFAULT');
                if (defined('MKGETDIR_DIE_ON_ERROR')) {
                    $flags &= ~((int) constant('MKGETDIR_DIE_ON_ERROR'));
                }
            }
            $ok = $flags !== 0 ? (bool) \mkgetdir($dir, $flags) : (bool) \mkgetdir($dir);
            return $ok || is_dir($dir);
        }
        if (is_dir($dir)) {
            return is_writable($dir);
        }
        return @mkdir($dir, 0755, true) || is_dir($dir);
    }

    /**
     * @param pwg_image|GdImageAdapter $image
     */
    private static function safeDestroy(object $image): void
    {
        $library = '';
        if ($image instanceof GdImageAdapter) {
            $library = $image->library;
        } elseif ($image instanceof pwg_image) {
            $library = $image->library !== '' ? $image->library : pwg_image::get_library();
        }

        if (PHP_VERSION_ID >= 80500 && $library === 'gd') {
            return;
        }
        self::runWithPhp85DeprecationGuard(static function () use ($image): void {
            $image->destroy();
        });
    }
}
