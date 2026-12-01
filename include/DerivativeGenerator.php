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
    private const SAFE_RASTER_EXTS = [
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
        if ($srcWithoutExt === '' || $derivTokenStr === '') {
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
        $resolvedSource = self::resolveVerifiedSourcePath($parsed, $elementInfo, $rootPath, $config);
        $srcFullPath = $resolvedSource['fullPath'];
        $srcMtime = $resolvedSource['mtime'];
        $derivFullPath = PathAndUrlPolicy::joinRoot($rootPath, $parsed->derivativeRelPath);

        if (self::isFreshCacheFile($derivFullPath, $srcMtime, 0)) {
            return new DerivativeResult($parsed->derivativeRelPath, generatedNow: false, outcome: DerivativeResult::OUTCOME_CACHED);
        }

        $lockFp = self::acquireDerivativeLock($parsed->derivativeRelPath, $rootPath, $config);
        $tmpFile = null;
        $image = null;
        $prevAbort = null;
        $prevTimeLimit = ini_get('max_execution_time');

        try {
            if (self::isFreshCacheFile($derivFullPath, $srcMtime, 0)) {
                return new DerivativeResult($parsed->derivativeRelPath, generatedNow: false, outcome: DerivativeResult::OUTCOME_CACHED);
            }
            if (!self::ensureDir(dirname($derivFullPath))) {
                throw new HttpException(500, 'Could not create derivative cache directory');
            }

            self::assertPixelBudget($srcFullPath, $elementInfo, $parsed, $config);
            if (PHP_SAPI !== 'cli') {
                $prevAbort = ignore_user_abort(true);
                @set_time_limit(60);
            }

            $factory = self::resolveImageFactory($rootPath, $parsed->ext, $imageFactory);
            $image = self::openImageWithPhp85Guard($factory, $srcFullPath);

            self::runWithPhp85DeprecationGuard(static function () use ($image): void {
                $image->strip();
                $quality = class_exists('ImageStdParams') ? (int) ImageStdParams::$quality : 95;
                $image->set_compression_quality($quality);
            });

            $tmpFile = self::writeAndPromoteTemp($image, $derivFullPath, $parsed->ext, $srcMtime, 0);
            $image = null;

            return new DerivativeResult($parsed->derivativeRelPath, generatedNow: true, outcome: DerivativeResult::OUTCOME_GENERATED);
        } finally {
            self::cleanupTransformResources($lockFp, $tmpFile, $image, null, $prevAbort, $prevTimeLimit);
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
        $tmpFile = null;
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

            $originalSize = self::assertPixelBudget($srcFullPath, $elementInfo, $parsed, $config);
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

            $tmpFile = self::writeAndPromoteTemp(
                $image,
                $derivFullPath,
                $parsed->ext,
                $srcMtime,
                (int) $params->last_mod_time
            );
            $image = null;

            return new DerivativeResult($parsed->derivativeRelPath, generatedNow: true, outcome: DerivativeResult::OUTCOME_GENERATED);
        } finally {
            self::cleanupTransformResources($lockFp, $tmpFile, $image, $wmImage, $prevAbort, $prevTimeLimit);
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
     * @param array<string, mixed>|null $elementInfo
     * @return array{0: int, 1: int}|null
     * @throws HttpException
     */
    private static function assertPixelBudget(
        string $srcFullPath,
        ?array $elementInfo,
        ParsedDerivative $parsed,
        Config $config,
    ): ?array {
        $originalSize = null;
        if ($elementInfo !== null
            && !$parsed->isRepresentativeSource
            && isset($elementInfo['width'], $elementInfo['height'])
            && is_numeric($elementInfo['width'])
            && is_numeric($elementInfo['height'])
            && (int) $elementInfo['width'] > 0
            && (int) $elementInfo['height'] > 0
        ) {
            $originalSize = [(int) $elementInfo['width'], (int) $elementInfo['height']];
        } else {
            $imageInfo = @getimagesize($srcFullPath);
            if ($imageInfo !== false && $imageInfo[0] > 0 && $imageInfo[1] > 0) {
                $originalSize = [(int) $imageInfo[0], (int) $imageInfo[1]];
            }
        }

        if ($originalSize !== null && ($originalSize[0] * $originalSize[1]) > $config->maxSourcePixels) {
            throw new HttpException(422, 'Source image dimensions exceed safety limit');
        }

        return $originalSize;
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
            $angle = class_exists('pwg_image', false)
                ? (int) pwg_image::get_rotation_angle_from_code((string) $elementInfo['rotation'])
                : 0;
            return ['angle' => $angle, 'flip' => null];
        }

        // Check mirrored EXIF orientations (2, 4, 5, 7) when exif_read_data() is available (BUG-024).
        $flip = null;
        if (\function_exists('exif_read_data')) {
            $exif = @exif_read_data($srcFullPath, 'IFD0', false);
            $orient = is_array($exif) && isset($exif['Orientation']) && is_numeric($exif['Orientation'])
                ? (int) $exif['Orientation']
                : 0;
            if ($orient === 2) {
                return ['angle' => 0, 'flip' => 'h'];
            }
            if ($orient === 4) {
                return ['angle' => 0, 'flip' => 'v'];
            }
            if ($orient === 5) {
                return ['angle' => 270, 'flip' => 'h'];
            }
            if ($orient === 7) {
                return ['angle' => 90, 'flip' => 'h'];
            }
        }

        $detected = class_exists('pwg_image', false) ? pwg_image::get_rotation_angle($srcFullPath) : 0;
        $rotationAngle = is_numeric($detected) ? (int) $detected : 0;
        if (isset($elementInfo['id'])
            && is_numeric($elementInfo['id'])
            && \function_exists('single_update')
            && defined('IMAGES_TABLE')
            && class_exists('pwg_image', false)
        ) {
            \single_update(
                IMAGES_TABLE,
                ['rotation' => pwg_image::get_rotation_code_from_angle($rotationAngle)],
                ['id' => (int) $elementInfo['id']]
            );
        }

        return ['angle' => $rotationAngle, 'flip' => $flip];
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
        $extLower = strtolower(ltrim($ext, '.'));
        if (!in_array($extLower, ['jpg', 'jpeg', 'jpe', 'tif', 'tiff'], true) || !\function_exists('exif_read_data')) {
            return false;
        }
        $exif = @exif_read_data($derivFullPath, 'EXIF,GPS,IFD0', true);
        if (!is_array($exif)) {
            return false;
        }
        $ifd0 = is_array($exif['IFD0'] ?? null) ? $exif['IFD0'] : [];
        return isset($exif['EXIF']) || isset($exif['GPS']) || isset($ifd0['Make']) || isset($ifd0['Model']);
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
    ): ?string {
        $tmpFile = dirname($derivFullPath) . '/.tmp_' . bin2hex(random_bytes(6)) . $ext;
        self::runWithPhp85DeprecationGuard(static function () use ($image, $tmpFile): void {
            $image->write($tmpFile);
        });
        self::safeDestroy($image);

        if (!@is_file($tmpFile) || ((int) @filesize($tmpFile)) === 0) {
            return $tmpFile;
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
        return null;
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
        ?string $tmpFile,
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
        if ($tmpFile !== null && @is_file($tmpFile)) {
            @unlink($tmpFile);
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
                if ($useWatermark && $candidate->use_watermark) {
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
