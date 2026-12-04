<?php

/** Backend-neutral UTC expiration semantics for managed API keys. */
final class ApiKeyExpirationPolicy
{
    public static function normalize(?string $expiresAt): ?string
    {
        if ($expiresAt === null) {
            return null;
        }
        if (!self::valid($expiresAt)) {
            throw new InvalidArgumentException('Invalid API-key expiration timestamp.');
        }
        return $expiresAt;
    }

    public static function valid(mixed $expiresAt): bool
    {
        if (!is_string($expiresAt)
            || strlen($expiresAt) !== 25
            || !str_ends_with($expiresAt, '+00:00')) {
            return false;
        }
        try {
            $value = new DateTimeImmutable($expiresAt);
        } catch (Throwable) {
            return false;
        }
        return $value->getOffset() === 0 && $value->format(DATE_ATOM) === $expiresAt;
    }

    public static function expired(?string $expiresAt, ?DateTimeImmutable $at = null): bool
    {
        if ($expiresAt === null) {
            return false;
        }
        $expiry = new DateTimeImmutable(self::normalize($expiresAt));
        $now = $at ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        return $expiry <= $now;
    }
}
