<?php

namespace DreamFactory\Core\McpServer\Tests\Security;

use DreamFactory\Core\McpServer\Models\McpOAuthAccessToken;
use DreamFactory\Core\McpServer\Utility\OAuthClientPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Security: POST /mcp/{service}/register is unauthenticated and every client
 * of a service shares one client_id, yet it returned the service's
 * client_secret to any caller (with Access-Control-Allow-Origin: *). The token
 * endpoint checked that secret with hash_equals as if it were confidential.
 * PKCE was optional and `plain` was accepted, so a code issued without a
 * challenge could be redeemed by anyone who held the code, using the secret
 * /register gives out.
 *
 * After the fix, dynamically registered clients are public clients:
 *
 *   1. /register returns no client_secret and token_endpoint_auth_method none.
 *   2. The token endpoint accepts a missing secret only when the code carries
 *      an S256 challenge, and still refuses a wrong secret.
 *   3. Only S256 is advertised and accepted; `plain` is refused everywhere a
 *      challenge enters (authorize, login, df-callback) and at verification.
 *   4. A public client's refresh token is rotated on every refresh.
 */
class DcrPublicClientPkceTest extends TestCase
{
    private const SECRET = 'configured-secret-0123456789abcdef';

    private string $controllerSrc;
    private ?object $container = null;

    protected function setUp(): void
    {
        $path = __DIR__ . '/../../src/Http/Controllers/McpOAuthController.php';
        $this->assertFileExists($path);
        $this->controllerSrc = file_get_contents($path);
    }

    protected function tearDown(): void
    {
        if ($this->container !== null) {
            \Illuminate\Database\Eloquent\Model::unsetConnectionResolver();
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
            \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
            $this->container = null;
        }
    }

    /** RFC 7636 Appendix B test vector. */
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    // ---- register / metadata ------------------------------------------------

    public function testRegisterNeverReturnsTheClientSecret(): void
    {
        $register = $this->between('public function register(', 'public function authorizeGet(');
        // The success response is the last json() in register(); the first is the 400.
        $response = substr($register, strrpos($register, 'return response()->json(['));

        $this->assertStringNotContainsString(
            "'client_secret'",
            $response,
            '/register is unauthenticated and the client is shared: its response must not carry client_secret.'
        );
        $this->assertStringContainsString("'token_endpoint_auth_method' => 'none'", $response);
    }

    public function testMetadataAdvertisesPublicClientsAndOnlyS256(): void
    {
        $meta = $this->between('public function authorizationServerMetadata(', 'public function register(');

        $this->assertMatchesRegularExpression("/'token_endpoint_auth_methods_supported'\s*=>\s*\[\s*'none'/", $meta);
        $this->assertStringContainsString("'code_challenge_methods_supported' => [OAuthClientPolicy::S256]", $meta);
        $this->assertStringNotContainsString("'plain'", $meta);
    }

    public function testEveryPathThatAcceptsAChallengeValidatesIt(): void
    {
        foreach ([
            ['public function authorizeGet(', 'public function login('],
            ['public function login(', 'public function oauthCallback('],
            ['public function dfCallback(', 'public function token('],
        ] as [$start, $end]) {
            $this->assertStringContainsString(
                'OAuthClientPolicy::challengeError(',
                $this->between($start, $end),
                "{$start} must validate code_challenge before minting a code"
            );
        }
    }

    public function testTokenGrantsUseThePolicy(): void
    {
        $code = $this->between('private function handleAuthorizationCodeGrant(', 'private function handleRefreshTokenGrant(');
        $this->assertStringContainsString('OAuthClientPolicy::clientAuth(', $code);
        $this->assertStringContainsString('OAuthClientPolicy::codeExchangeError(', $code);
        $this->assertStringNotContainsString('empty($clientSecret) ||', $code, 'a missing secret is no longer an automatic refusal');

        $refresh = $this->between('private function handleRefreshTokenGrant(', 'private function authenticateWithDreamFactory(');
        $this->assertStringContainsString('OAuthClientPolicy::clientAuth(', $refresh);
        $this->assertStringContainsString('->refresh($clientAuth === OAuthClientPolicy::AUTH_PUBLIC)', $refresh);
    }

    // ---- policy -------------------------------------------------------------

    public function testChallengeRules(): void
    {
        $this->assertNull(OAuthClientPolicy::challengeError(null, null), 'no PKCE is allowed at authorize (confidential clients)');
        $this->assertNull(OAuthClientPolicy::challengeError('', 'plain'));
        $this->assertNull(OAuthClientPolicy::challengeError(self::CHALLENGE, 'S256'));

        $this->assertNotNull(OAuthClientPolicy::challengeError(self::CHALLENGE, 'plain'));
        $this->assertNotNull(OAuthClientPolicy::challengeError(self::CHALLENGE, null), 'RFC 7636: a missing method means plain');
        $this->assertNotNull(OAuthClientPolicy::challengeError(self::CHALLENGE, 's256'));
        $this->assertNotNull(OAuthClientPolicy::challengeError('too-short', 'S256'));
        $this->assertNotNull(OAuthClientPolicy::challengeError(self::CHALLENGE . '=', 'S256'));
        $this->assertNotNull(OAuthClientPolicy::challengeError(['x'], 'S256'));
    }

    public function testVerifierRules(): void
    {
        $this->assertTrue(OAuthClientPolicy::verifyChallenge(self::CHALLENGE, 'S256', self::VERIFIER));

        $this->assertFalse(OAuthClientPolicy::verifyChallenge(self::CHALLENGE, 'S256', self::VERIFIER . 'x'));
        $this->assertFalse(OAuthClientPolicy::verifyChallenge(self::CHALLENGE, 'S256', null));
        $this->assertFalse(OAuthClientPolicy::verifyChallenge(self::VERIFIER, 'plain', self::VERIFIER), 'plain codes no longer verify');
        $this->assertFalse(OAuthClientPolicy::verifyChallenge(self::CHALLENGE, 'S256', 'short'));
    }

    public function testClientAuthentication(): void
    {
        $this->assertSame(OAuthClientPolicy::AUTH_PUBLIC, OAuthClientPolicy::clientAuth(null, self::SECRET));
        $this->assertSame(OAuthClientPolicy::AUTH_PUBLIC, OAuthClientPolicy::clientAuth('', self::SECRET));
        $this->assertSame(OAuthClientPolicy::AUTH_CONFIDENTIAL, OAuthClientPolicy::clientAuth(self::SECRET, self::SECRET));

        $this->assertSame(OAuthClientPolicy::AUTH_INVALID, OAuthClientPolicy::clientAuth('wrong', self::SECRET));
        $this->assertSame(OAuthClientPolicy::AUTH_INVALID, OAuthClientPolicy::clientAuth(['x'], self::SECRET));
        $this->assertSame(OAuthClientPolicy::AUTH_INVALID, OAuthClientPolicy::clientAuth('anything', null), 'no configured secret: nothing can match');
        $this->assertSame(OAuthClientPolicy::AUTH_INVALID, OAuthClientPolicy::clientAuth('anything', ''));
    }

    public function testCodeExchange(): void
    {
        $public = OAuthClientPolicy::AUTH_PUBLIC;
        $confidential = OAuthClientPolicy::AUTH_CONFIDENTIAL;

        // Public client: PKCE mandatory.
        $this->assertNull(OAuthClientPolicy::codeExchangeError($public, self::CHALLENGE, 'S256', self::VERIFIER));
        $this->assertNotNull(OAuthClientPolicy::codeExchangeError($public, null, null, null), 'a code without PKCE needs the secret');
        $this->assertNotNull(OAuthClientPolicy::codeExchangeError($public, self::CHALLENGE, 'S256', 'wrong-verifier-wrong-verifier-wrong-verifier'));
        $this->assertNotNull(OAuthClientPolicy::codeExchangeError($public, self::VERIFIER, 'plain', self::VERIFIER));

        // Confidential client: PKCE optional, but verified when present.
        $this->assertNull(OAuthClientPolicy::codeExchangeError($confidential, null, null, null));
        $this->assertNull(OAuthClientPolicy::codeExchangeError($confidential, self::CHALLENGE, 'S256', self::VERIFIER));
        $this->assertNotNull(OAuthClientPolicy::codeExchangeError($confidential, self::CHALLENGE, 'S256', null));

        $this->assertNotNull(OAuthClientPolicy::codeExchangeError(OAuthClientPolicy::AUTH_INVALID, self::CHALLENGE, 'S256', self::VERIFIER));
    }

    // ---- refresh rotation ---------------------------------------------------

    public function testPublicRefreshRotatesTheRefreshToken(): void
    {
        if (!class_exists(\Illuminate\Database\Eloquent\Model::class)) {
            $this->markTestSkipped('McpOAuthAccessToken is an Eloquent model — needs the DreamFactory vendor tree.');
        }
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }
        $this->bootSqlite();

        $token = McpOAuthAccessToken::createToken([
            'client_id' => 'c3a6e5f3ede8954a0f9fe7881f14e1a5',
            'user_id' => 1,
            'df_session_token' => 'jwt',
            'user_email' => 'admin@example.com',
        ]);
        $firstRefresh = $token->plainRefreshToken;
        $firstAccess = $token->plainAccessToken;

        $token->refresh();
        $this->assertSame($firstRefresh, $token->plainRefreshToken, 'confidential refresh keeps the refresh token');
        $this->assertNotSame($firstAccess, $token->plainAccessToken);
        $this->assertNotNull(McpOAuthAccessToken::findValidRefreshToken($firstRefresh));

        $token->refresh(true);
        $this->assertNotSame($firstRefresh, $token->plainRefreshToken, 'public refresh rotates the refresh token');
        $this->assertNull(McpOAuthAccessToken::findValidRefreshToken($firstRefresh), 'the old refresh token is dead');
        $this->assertNotNull(McpOAuthAccessToken::findValidRefreshToken($token->plainRefreshToken));

        // Refreshing within the second the token was issued leaves expires_at
        // unchanged; it must be written all the same (some MySQL configurations
        // reset the column in an UPDATE that omits it).
        $written = [];
        McpOAuthAccessToken::setEventDispatcher(new \Illuminate\Events\Dispatcher());
        McpOAuthAccessToken::updating(function (McpOAuthAccessToken $t) use (&$written) {
            $written = array_keys($t->getDirty());
        });
        try {
            \Carbon\Carbon::setTestNow($token->expires_at->copy()->subHours(McpOAuthAccessToken::ACCESS_TOKEN_LIFETIME_HOURS));
            $token->refresh();
        } finally {
            \Carbon\Carbon::setTestNow();
            McpOAuthAccessToken::unsetEventDispatcher();
        }
        $this->assertContains('expires_at', $written);
        $this->assertTrue($token->fresh()->expires_at->isFuture());
    }

    // ---- helpers ------------------------------------------------------------

    private function bootSqlite(): void
    {
        $container = new \Illuminate\Container\Container();
        $capsule = new \Illuminate\Database\Capsule\Manager($container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->bootEloquent();

        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        $container->instance('encrypter', new \Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC'));
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($container);
        $this->container = $container;

        $dir = __DIR__ . '/../../database/migrations/';
        (require $dir . '2025_12_05_000000_create_mcp_oauth_tables.php')->up();
        (require $dir . '2026_11_17_000000_add_client_names_to_mcp_oauth_tables.php')->up();
    }

    private function between(string $start, string $end, ?string $src = null): string
    {
        $src ??= $this->controllerSrc;
        $from = strpos($src, $start);
        $this->assertNotFalse($from, "{$start} not found");
        $to = strpos($src, $end, $from);
        $this->assertNotFalse($to, "{$end} not found");

        return substr($src, $from, $to - $from);
    }
}
