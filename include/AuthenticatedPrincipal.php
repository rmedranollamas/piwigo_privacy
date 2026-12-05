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
     * Fails closed when Piwigo per-image ACL allowlist mode ('IN') has no positive image IDs (SEC-003, SEC-010).
     */
    public function hasEmptyAllowlist(): bool
    {
        if (strtoupper(trim($this->imageAccessType)) === 'NOT IN') {
            return false;
        }

        return self::parsePositiveIntList($this->imageAccessList) === [];
    }

    /**
     * Parses a comma-separated Piwigo ID list into deduplicated positive integer IDs.
     *
     * @return list<int>
     */
    public static function parsePositiveIntList(string $rawList): array
    {
        $trimmed = trim($rawList);
        if ($trimmed === '') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $trimmed) as $token) {
            $part = trim($token);
            if ($part !== '' && ctype_digit($part)) {
                $id = (int) $part;
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
