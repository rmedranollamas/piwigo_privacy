<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Output of DerivativeGenerator pointing to the verified local relative path to serve.
 */
final class DerivativeResult
{
    public const OUTCOME_CACHED = 'cached';
    public const OUTCOME_GENERATED = 'generated';
    public const OUTCOME_SOURCE_FALLBACK = 'source_fallback';

    public readonly string $outcome;

    public function __construct(
        public readonly string $relPath,
        public readonly bool $generatedNow,
        public readonly bool $unchangedFallback = false,
        ?string $outcome = null,
    ) {
        if ($outcome !== null) {
            $this->outcome = $outcome;
        } elseif ($unchangedFallback) {
            $this->outcome = self::OUTCOME_SOURCE_FALLBACK;
        } elseif ($generatedNow) {
            $this->outcome = self::OUTCOME_GENERATED;
        } else {
            $this->outcome = self::OUTCOME_CACHED;
        }
    }
}
