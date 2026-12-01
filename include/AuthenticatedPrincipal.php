<?php
declare(strict_types=1);

namespace PiwigoPrivacy;

/**
 * Immutable snapshot of the authenticated visitor and verified Piwigo permission cache.
 * Eliminates dual $GLOBALS['user'] vs parameter split-brain inside AccessVerifier.
 */
final class AuthenticatedPrincipal
{
    public function __construct(
        public readonly int $userId,
        public readonly bool $isAdmin,
        public readonly bool $isGuest,
        public readonly bool $statusAuthorized,
        public readonly int $level,
        public readonly bool $enabledHigh,
        public readonly string $forbiddenCategories,
        public readonly string $imageAccessType,
        public readonly string $imageAccessList,
        public readonly bool $permissionCacheVerified = true,
    ) {
    }

    public function denyStatusCode(): int
    {
        return $this->isGuest ? 401 : 403;
    }

    /**
     * Fails closed when Piwigo per-image ACL allowlist mode ('IN') has an empty allowlist (SEC-003).
     */
    public function hasEmptyAllowlist(): bool
    {
        return strtoupper(trim($this->imageAccessType)) !== 'NOT IN'
            && trim($this->imageAccessList) === '';
    }
}
