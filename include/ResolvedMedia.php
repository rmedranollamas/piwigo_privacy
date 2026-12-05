<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Authorized media target ready for derivative generation or direct serving.
 */
final class ResolvedMedia
{
    public const KIND_ORIGINAL = 'original';
    public const KIND_STRIPPED_ORIGINAL = 'stripped_original';
    public const KIND_REPRESENTATIVE = 'representative';
    public const KIND_FORMAT = 'format';
    public const KIND_DERIVATIVE = 'derivative';
    public const KIND_DERIVATIVE_THEME = 'derivative_theme';

    /**
     * @param array<string, mixed>|null $elementInfo
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $serveRelPath,
        public readonly ?array $elementInfo,
        public readonly ?ParsedDerivative $parsedDerivative,
        public readonly bool $enabledHigh,
        public readonly bool $grantedViaPshare = false,
        public readonly bool $grantedViaAuthKey = false,
    ) {
    }

    /**
     * @param array<string, mixed> $elementInfo
     */
    public static function forOriginal(
        string $serveRelPath,
        array $elementInfo,
        bool $enabledHigh,
        bool $grantedViaPshare = false,
        bool $grantedViaAuthKey = false,
    ): self {
        return new self(
            self::KIND_ORIGINAL,
            $serveRelPath,
            $elementInfo,
            null,
            $enabledHigh,
            $grantedViaPshare,
            $grantedViaAuthKey,
        );
    }

    /**
     * @param array<string, mixed> $elementInfo
     */
    public static function forStrippedOriginal(
        string $sourceRelPath,
        string $strippedCacheRelPath,
        array $elementInfo,
        bool $enabledHigh,
        bool $grantedViaPshare = false,
        bool $grantedViaAuthKey = false,
        bool $isRepresentativeSource = false,
    ): self {
        return new self(
            self::KIND_STRIPPED_ORIGINAL,
            $strippedCacheRelPath,
            $elementInfo,
            new ParsedDerivative(
                postfix: 'stripped',
                type: 'stripped',
                params: new \DerivativeParams(\SizingParams::classic(1, 1)),
                srcRelPath: $sourceRelPath,
                derivativeRelPath: $strippedCacheRelPath,
                ext: '.' . PathAndUrlPolicy::extension($sourceRelPath),
                isRepresentativeSource: $isRepresentativeSource,
                isThemeOrPluginSource: false,
            ),
            $enabledHigh,
            $grantedViaPshare,
            $grantedViaAuthKey,
        );
    }

    /**
     * @param array<string, mixed> $elementInfo
     */
    public static function forGalleryDerivative(
        ParsedDerivative $parsedDerivative,
        array $elementInfo,
        bool $enabledHigh,
        bool $grantedViaPshare = false,
        bool $grantedViaAuthKey = false,
    ): self {
        return new self(
            self::KIND_DERIVATIVE,
            $parsedDerivative->derivativeRelPath,
            $elementInfo,
            $parsedDerivative,
            $enabledHigh,
            $grantedViaPshare,
            $grantedViaAuthKey,
        );
    }

    public static function forThemeDerivative(
        ParsedDerivative $parsedDerivative,
        bool $enabledHigh = false,
    ): self {
        return new self(
            self::KIND_DERIVATIVE_THEME,
            $parsedDerivative->derivativeRelPath,
            null,
            $parsedDerivative,
            $enabledHigh,
        );
    }
}
