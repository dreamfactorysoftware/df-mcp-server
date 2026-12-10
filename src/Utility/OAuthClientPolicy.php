<?php

namespace DreamFactory\Core\McpServer\Utility;

/**
 * Client authentication and PKCE rules for the MCP OAuth endpoints.
 *
 * Every MCP service has one shared OAuth client, and dynamic registration is
 * open to anyone, so a secret handed out by /register is known to every caller
 * and protects nothing. Clients that register dynamically are therefore public
 * clients (RFC 6749 2.1): they get no secret and must prove possession of the
 * code with PKCE S256 (RFC 7636, OAuth 2.1). The service's configured
 * client_secret remains for clients an administrator sets up by hand; when a
 * client sends a secret it must be the right one.
 *
 * Pure functions, no framework: unit-testable without a DreamFactory install.
 */
class OAuthClientPolicy
{
    public const S256 = 'S256';

    /** The client sent no secret: a public client, PKCE required. */
    public const AUTH_PUBLIC = 'public';

    /** The client sent the configured secret. */
    public const AUTH_CONFIDENTIAL = 'confidential';

    /** The client sent a secret that does not match. */
    public const AUTH_INVALID = 'invalid';

    /**
     * Check a PKCE challenge at the authorization endpoint, before a code is
     * minted. No challenge at all is allowed here (a confidential client may
     * skip PKCE); the token endpoint then demands the secret. A challenge
     * that is present must be S256: `plain` puts the verifier itself in the
     * authorization URL, so it adds nothing against code interception.
     *
     * @return string|null null when acceptable, else an error description
     */
    public static function challengeError(mixed $challenge, mixed $method): ?string
    {
        if ($challenge === null || $challenge === '') {
            return null;
        }
        if (!is_string($challenge)) {
            return 'code_challenge must be a string';
        }
        // RFC 7636 4.3: a missing method means plain.
        if ($method !== self::S256) {
            return 'code_challenge_method must be S256';
        }
        // BASE64URL(SHA256(verifier)) without padding is exactly 43 characters.
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)) {
            return 'code_challenge is not a valid S256 challenge';
        }

        return null;
    }

    /**
     * Verify a code_verifier against the challenge stored with the code.
     * Only S256 is accepted; a code stored with any other method fails.
     */
    public static function verifyChallenge(string $challenge, mixed $method, mixed $verifier): bool
    {
        // The hash match is the proof; the verifier's RFC 7636 4.1 format is
        // not enforced, so clients that worked before keep working.
        if ($method !== self::S256 || !is_string($verifier) || $verifier === '') {
            return false;
        }
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }

    /**
     * How the client authenticated at the token endpoint.
     *
     * @return string one of AUTH_PUBLIC, AUTH_CONFIDENTIAL, AUTH_INVALID
     */
    public static function clientAuth(mixed $providedSecret, mixed $configuredSecret): string
    {
        if ($providedSecret === null || $providedSecret === '') {
            return self::AUTH_PUBLIC;
        }
        if (!is_string($providedSecret) || !is_string($configuredSecret) || $configuredSecret === ''
            || !hash_equals($configuredSecret, $providedSecret)) {
            return self::AUTH_INVALID;
        }

        return self::AUTH_CONFIDENTIAL;
    }

    /**
     * Whether an authorization code may be exchanged, given how the client
     * authenticated and the PKCE data stored with the code.
     *
     * @return string|null null when the exchange may proceed, else an error description
     */
    public static function codeExchangeError(string $clientAuth, mixed $storedChallenge, mixed $storedMethod, mixed $verifier): ?string
    {
        if ($clientAuth === self::AUTH_INVALID) {
            return 'Invalid client_secret';
        }
        if ($storedChallenge !== null && $storedChallenge !== '') {
            return self::verifyChallenge((string) $storedChallenge, $storedMethod, $verifier)
                ? null
                : 'Invalid code_verifier';
        }
        if ($clientAuth === self::AUTH_PUBLIC) {
            return 'PKCE (S256) is required for clients without a client_secret';
        }

        return null;
    }
}
