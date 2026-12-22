<?php

namespace DreamFactory\Core\McpServer\Utility;

/**
 * Stored form of the MCP OAuth bearer values: access tokens, refresh tokens and
 * authorization codes. They are only ever compared with what a client
 * presents, so the tables keep a SHA-256 digest of each, marked by a prefix.
 * The values themselves are 256 random bits, so a plain digest is enough.
 *
 * Rows written by earlier versions hold the values as issued (64 lowercase hex
 * characters, no prefix). Those are still matched as they are, so clients
 * connected through such a version keep working. Any other presented value is
 * only ever matched by its own digest, and a match is confirmed byte for byte
 * (matches()), whatever the collation of the column.
 *
 * Pure functions, no framework: unit-testable without a DreamFactory install.
 */
class OAuthTokenDigest
{
    public const PREFIX = 'sha256:';

    /** The form of every value issued: bin2hex(random_bytes(32)). */
    private const ISSUED_FORM = '/^[0-9a-f]{64}$/D';

    /**
     * The stored form of a value issued to a client.
     */
    public static function of(string $value): string
    {
        return self::PREFIX . hash('sha256', $value);
    }

    public static function isDigest(mixed $stored): bool
    {
        return is_string($stored) && str_starts_with($stored, self::PREFIX);
    }

    /**
     * The stored values that match a value a client presents.
     *
     * @return string[]
     */
    public static function lookupValues(string $presented): array
    {
        if (!preg_match(self::ISSUED_FORM, $presented)) {
            return [self::of($presented)];
        }

        return [self::of($presented), $presented];
    }

    /**
     * Whether a stored value matches a value a client presents. Compares exact
     * bytes, so a row that a database collation considers equal (other letter
     * case, width or accents) is not accepted.
     */
    public static function matches(?string $stored, string $presented): bool
    {
        if ($stored === null) {
            return false;
        }
        foreach (self::lookupValues($presented) as $value) {
            if (hash_equals($stored, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored form of a value read from a row: a value stored as issued
     * becomes its digest, a digest stays as it is.
     */
    public static function storedForm(?string $stored): ?string
    {
        return ($stored === null || self::isDigest($stored)) ? $stored : self::of($stored);
    }
}
