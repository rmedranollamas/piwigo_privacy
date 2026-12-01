<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Validated, normalized representation of an incoming media or derivative request.
 */
final class ParsedRequest
{
    public readonly bool $cacheBuster;

    public function __construct(
        public readonly string $normalizedPath,
        public readonly ?int $imgId,
        public readonly bool $isDerivativeRequest,
        public readonly bool $ajaxload,
        bool|string|null $cacheBuster,
        public readonly ?string $pshareKey,
        public readonly string $method = 'GET',
        public readonly ?string $cacheBusterValue = null,
        public readonly ?string $authKey = null,
    ) {
        $this->cacheBuster = is_bool($cacheBuster) ? $cacheBuster : ($cacheBuster !== null && $cacheBuster !== '');
    }
}
