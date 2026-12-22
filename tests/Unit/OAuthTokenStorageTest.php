<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use Carbon\Carbon;
use DreamFactory\Core\McpServer\Models\McpOAuthAccessToken;
use DreamFactory\Core\McpServer\Models\McpOAuthAuthorizationCode;
use DreamFactory\Core\McpServer\Utility\OAuthTokenDigest;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

/**
 * MCP OAuth grants and authorization codes keep digests of the values issued
 * to clients and the DreamFactory session token encrypted. Rows written by
 * earlier versions keep working, and the migration converts them.
 */
class OAuthTokenStorageTest extends TestCase
{
    private const SESSION_TOKEN = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.eyJ1c2VyX2lkIjoxLCJqdGkiOiJhYmMifQ.c2lnbmF0dXJlLXZhbHVl';

    private const CLIENT_ID = 'c3a6e5f3ede8954a0f9fe7881f14e1a5';

    private ?object $container = null;

    private ?\Illuminate\Encryption\Encrypter $encrypter = null;

    protected function setUp(): void
    {
        if (!class_exists(\Illuminate\Database\Eloquent\Model::class)) {
            $this->markTestSkipped('The OAuth models are Eloquent models — needs the DreamFactory vendor tree.');
        }
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }

        $container = new \Illuminate\Container\Container();
        $capsule = new \Illuminate\Database\Capsule\Manager($container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->bootEloquent();

        $this->encrypter = new \Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC');
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        $container->instance('encrypter', $this->encrypter);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($container);
        $this->container = $container;

        $dir = __DIR__ . '/../../database/migrations/';
        (require $dir . '2025_12_05_000000_create_mcp_oauth_tables.php')->up();
        (require $dir . '2026_11_17_000000_add_client_names_to_mcp_oauth_tables.php')->up();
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

    public function testGrantKeepsDigestsAndAnEncryptedSessionToken(): void
    {
        $token = $this->issueToken();
        $row = $this->row('mcp_oauth_access_token', $token->id);

        $this->assertSame(OAuthTokenDigest::of($token->plainAccessToken), $row->access_token);
        $this->assertSame(OAuthTokenDigest::of($token->plainRefreshToken), $row->refresh_token);
        $this->assertStringNotContainsString(self::SESSION_TOKEN, $row->df_session_token);
        $this->assertSame(self::SESSION_TOKEN, $this->encrypter->decryptString($row->df_session_token));

        $found = McpOAuthAccessToken::findValidAccessToken($token->plainAccessToken);
        $this->assertSame($token->id, $found?->id);
        $this->assertSame(self::SESSION_TOKEN, $found->getDfSessionToken());
        $this->assertArrayNotHasKey('df_session_token', $found->toArray());

        $byRefresh = McpOAuthAccessToken::findValidRefreshToken($token->plainRefreshToken);
        $this->assertSame($token->id, $byRefresh?->id);
        $this->assertSame($token->plainRefreshToken, $byRefresh->plainRefreshToken);
    }

    public function testCodeKeepsADigestAndAnEncryptedSessionToken(): void
    {
        $code = $this->issueCode();
        $row = $this->row('mcp_oauth_authorization_code', $code->id);

        $this->assertSame(OAuthTokenDigest::of($code->plainCode), $row->code);
        $this->assertStringNotContainsString(self::SESSION_TOKEN, $row->df_session_token);
        $this->assertSame(self::SESSION_TOKEN, $this->encrypter->decryptString($row->df_session_token));

        $found = McpOAuthAuthorizationCode::findValidCode($code->plainCode);
        $this->assertSame($code->id, $found?->id);
        $this->assertSame(self::SESSION_TOKEN, $found->df_session_token);
    }

    public function testStoredValuesAreNotAcceptedAsTokens(): void
    {
        $token = $this->issueToken();
        $row = $this->row('mcp_oauth_access_token', $token->id);
        $code = $this->issueCode();
        $codeRow = $this->row('mcp_oauth_authorization_code', $code->id);

        $this->assertNull(McpOAuthAccessToken::findValidAccessToken($row->access_token));
        $this->assertNull(McpOAuthAccessToken::findValidAccessToken(substr($row->access_token, strlen(OAuthTokenDigest::PREFIX))));
        $this->assertNull(McpOAuthAccessToken::findValidRefreshToken($row->refresh_token));
        $this->assertNull(McpOAuthAuthorizationCode::findValidCode($codeRow->code));
    }

    /**
     * MySQL and SQL Server compare the token columns case-insensitively by
     * default; sqlite does so with NOCASE.
     */
    public function testStoredValuesInOtherLetterCaseAreNotAcceptedOnCaseInsensitiveColumns(): void
    {
        $this->useCaseInsensitiveTokenColumns();
        $token = $this->issueToken();
        $row = $this->row('mcp_oauth_access_token', $token->id);
        $code = $this->issueCode();
        $codeRow = $this->row('mcp_oauth_authorization_code', $code->id);
        $access = bin2hex(random_bytes(32));
        $earlierId = $this->insertEarlierGrant($access, bin2hex(random_bytes(32)));
        $upper = fn (string $stored) => strtoupper(OAuthTokenDigest::PREFIX) . substr($stored, strlen(OAuthTokenDigest::PREFIX));

        $this->assertSame(1, DB::table('mcp_oauth_access_token')->where('access_token', $upper($row->access_token))->count(), 'the column ignores case');
        $this->assertNull(McpOAuthAccessToken::findValidAccessToken($upper($row->access_token)));
        $this->assertNull(McpOAuthAccessToken::findValidAccessToken(strtoupper($row->access_token)));
        $this->assertNull(McpOAuthAccessToken::findValidRefreshToken($upper($row->refresh_token)));
        $this->assertNull(McpOAuthAuthorizationCode::findValidCode($upper($codeRow->code)));
        $this->assertNull(McpOAuthAccessToken::findValidAccessToken(strtoupper($access)));

        $this->assertSame($token->id, McpOAuthAccessToken::findValidAccessToken($token->plainAccessToken)?->id);
        $this->assertSame($token->id, McpOAuthAccessToken::findValidRefreshToken($token->plainRefreshToken)?->id);
        $this->assertSame($code->id, McpOAuthAuthorizationCode::findValidCode($code->plainCode)?->id);
        $this->assertSame($earlierId, McpOAuthAccessToken::findValidAccessToken($access)?->id);
    }

    public function testRefreshKeepsOrRotatesTheRefreshToken(): void
    {
        $token = $this->issueToken();
        $refresh = $token->plainRefreshToken;
        $access = $token->plainAccessToken;

        $token->refresh();
        $this->assertSame($refresh, $token->plainRefreshToken);
        $this->assertNull(McpOAuthAccessToken::findValidAccessToken($access));
        $this->assertSame($token->id, McpOAuthAccessToken::findValidAccessToken($token->plainAccessToken)?->id);
        $this->assertSame(self::SESSION_TOKEN, McpOAuthAccessToken::findValidRefreshToken($refresh)?->getDfSessionToken());

        $token->refresh(true);
        $this->assertNull(McpOAuthAccessToken::findValidRefreshToken($refresh));
        $this->assertSame(
            OAuthTokenDigest::of($token->plainRefreshToken),
            $this->row('mcp_oauth_access_token', $token->id)->refresh_token
        );
    }

    public function testGrantWrittenByAnEarlierVersionKeepsWorkingAndIsConvertedOnRefresh(): void
    {
        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        $id = $this->insertEarlierGrant($access, $refresh);

        $found = McpOAuthAccessToken::findValidAccessToken($access);
        $this->assertSame($id, $found?->id);
        $this->assertSame(self::SESSION_TOKEN, $found->getDfSessionToken());

        $token = McpOAuthAccessToken::findValidRefreshToken($refresh);
        $token->refresh();

        $this->assertSame($refresh, $token->plainRefreshToken, 'the client keeps its refresh token');
        $row = $this->row('mcp_oauth_access_token', $id);
        $this->assertSame(OAuthTokenDigest::of($refresh), $row->refresh_token);
        $this->assertSame(OAuthTokenDigest::of($token->plainAccessToken), $row->access_token);
        $this->assertSame(self::SESSION_TOKEN, $this->encrypter->decryptString($row->df_session_token));
        $this->assertSame($id, McpOAuthAccessToken::findValidRefreshToken($refresh)?->id);
        $this->assertSame(self::SESSION_TOKEN, McpOAuthAccessToken::findValidAccessToken($token->plainAccessToken)?->getDfSessionToken());
    }

    public function testCodeWrittenByAnEarlierVersionIsStillAccepted(): void
    {
        $code = bin2hex(random_bytes(32));
        $id = $this->insertEarlierCode($code);

        $found = McpOAuthAuthorizationCode::findValidCode($code);
        $this->assertSame($id, $found?->id);
        $this->assertSame(self::SESSION_TOKEN, $found->df_session_token);
    }

    public function testGrantMadeUnderAnotherApplicationKeyYieldsNoSessionToken(): void
    {
        $token = $this->issueToken();
        $this->container->instance('encrypter', new \Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC'));
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();

        $found = McpOAuthAccessToken::findValidAccessToken($token->plainAccessToken);

        $this->assertSame($token->id, $found?->id);
        $this->assertNotSame(self::SESSION_TOKEN, $found->getDfSessionToken());
        $this->assertSame(0, substr_count($found->getDfSessionToken(), '.'), 'not a session token');
    }

    public function testMigrationConvertsRowsWrittenByEarlierVersions(): void
    {
        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        $id = $this->insertEarlierGrant($access, $refresh);
        $code = bin2hex(random_bytes(32));
        $codeId = $this->insertEarlierCode($code);
        $current = $this->issueToken();
        $currentRow = $this->row('mcp_oauth_access_token', $current->id);
        $before = $this->row('mcp_oauth_access_token', $id);

        $migration = $this->migration();
        $migration->up();

        $row = $this->row('mcp_oauth_access_token', $id);
        $this->assertSame(OAuthTokenDigest::of($access), $row->access_token);
        $this->assertSame(OAuthTokenDigest::of($refresh), $row->refresh_token);
        $this->assertSame(self::SESSION_TOKEN, $this->encrypter->decryptString($row->df_session_token));
        $this->assertSame($before->expires_at, $row->expires_at);
        $this->assertSame($before->refresh_token_expires_at, $row->refresh_token_expires_at);
        $codeRow = $this->row('mcp_oauth_authorization_code', $codeId);
        $this->assertSame(OAuthTokenDigest::of($code), $codeRow->code);
        $this->assertSame(self::SESSION_TOKEN, $this->encrypter->decryptString($codeRow->df_session_token));
        $this->assertEquals($currentRow, $this->row('mcp_oauth_access_token', $current->id), 'rows stored this way already are left alone');

        // Connected clients keep working with the values they hold.
        $this->assertSame($id, McpOAuthAccessToken::findValidAccessToken($access)?->id);
        $this->assertSame(self::SESSION_TOKEN, McpOAuthAccessToken::findValidAccessToken($access)->getDfSessionToken());
        $this->assertSame($id, McpOAuthAccessToken::findValidRefreshToken($refresh)?->id);
        $this->assertSame($codeId, McpOAuthAuthorizationCode::findValidCode($code)?->id);

        // Running it again changes nothing.
        $this->assertSame(0, $migration->convert('mcp_oauth_access_token', ['access_token', 'refresh_token']));
        $this->assertSame(0, $migration->convert('mcp_oauth_authorization_code', ['code']));

        // MySQL resets the first TIMESTAMP column in an UPDATE that omits it; sqlite cannot show that.
        $this->assertStringContainsString(
            "\$values['expires_at'] = \$row->expires_at;",
            file_get_contents($this->migrationFile())
        );
    }

    private function issueToken(): McpOAuthAccessToken
    {
        return McpOAuthAccessToken::createToken([
            'client_id' => self::CLIENT_ID,
            'user_id' => 1,
            'df_session_token' => self::SESSION_TOKEN,
            'user_email' => 'admin@example.com',
        ]);
    }

    private function issueCode(): McpOAuthAuthorizationCode
    {
        return McpOAuthAuthorizationCode::createCode([
            'client_id' => self::CLIENT_ID,
            'user_id' => 1,
            'redirect_uri' => 'http://127.0.0.1:41001/cb',
            'df_session_token' => self::SESSION_TOKEN,
            'user_email' => 'admin@example.com',
        ]);
    }

    /** A grant as earlier versions stored it: the values as issued, the session token unencrypted. */
    private function insertEarlierGrant(string $access, string $refresh): int
    {
        return DB::table('mcp_oauth_access_token')->insertGetId([
            'access_token' => $access,
            'refresh_token' => $refresh,
            'client_id' => self::CLIENT_ID,
            'user_id' => 1,
            'df_session_token' => self::SESSION_TOKEN,
            'user_email' => 'admin@example.com',
            'expires_at' => Carbon::now()->addHour()->format('Y-m-d H:i:s'),
            'refresh_token_expires_at' => Carbon::now()->addDays(7)->format('Y-m-d H:i:s'),
            'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function insertEarlierCode(string $code): int
    {
        return DB::table('mcp_oauth_authorization_code')->insertGetId([
            'code' => $code,
            'client_id' => self::CLIENT_ID,
            'user_id' => 1,
            'redirect_uri' => 'http://127.0.0.1:41001/cb',
            'df_session_token' => self::SESSION_TOKEN,
            'user_email' => 'admin@example.com',
            'expires_at' => Carbon::now()->addMinutes(10)->format('Y-m-d H:i:s'),
            'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ]);
    }

    /** Recreates the (empty) token tables with case-insensitive token columns. */
    private function useCaseInsensitiveTokenColumns(): void
    {
        foreach (['mcp_oauth_access_token' => ['access_token', 'refresh_token'], 'mcp_oauth_authorization_code' => ['code']] as $table => $columns) {
            $sql = DB::selectOne("select sql from sqlite_master where type = 'table' and name = ?", [$table])->sql;
            foreach ($columns as $column) {
                $sql = preg_replace('/("' . $column . '" varchar)/', '$1 collate nocase', $sql, 1, $count);
                $this->assertSame(1, $count, $column);
            }
            DB::statement('drop table "' . $table . '"');
            DB::statement($sql);
        }
    }

    private function row(string $table, int $id): object
    {
        return DB::table($table)->where('id', $id)->first();
    }

    private function migrationFile(): string
    {
        return __DIR__ . '/../../database/migrations/2026_12_18_000000_store_mcp_oauth_token_digests.php';
    }

    private function migration(): object
    {
        return require $this->migrationFile();
    }
}
