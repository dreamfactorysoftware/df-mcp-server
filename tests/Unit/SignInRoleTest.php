<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\McpServer\Models\McpOAuthAccessToken;
use DreamFactory\Core\McpServer\Models\McpOAuthAuthorizationCode;
use DreamFactory\Core\McpServer\Models\McpServerConfig;
use DreamFactory\Core\McpServer\Models\SystemMcpServerConfig;
use DreamFactory\Core\McpServer\Support\SignInRole;
use DreamFactory\Core\Models\App;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An administrator may connect an AI client with one of the roles of the MCP
 * server instead of with everything they may do themselves. The role is kept
 * with the sign-in and looked at again on every call.
 */
class SignInRoleTest extends TestCase
{
    private const SERVICE = 11;
    private const ADMIN = 1;
    private const READER_KEY = 21;

    private ?object $db = null;

    protected function setUp(): void
    {
        if (!class_exists(App::class) || !class_exists(\Illuminate\Database\Capsule\Manager::class)) {
            $this->markTestSkipped('Needs the DreamFactory vendor tree.');
        }
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }
        foreach (['Cache', 'Config', 'DB', 'Schema', 'Log'] as $facade) {
            class_exists($facade) || class_alias("Illuminate\\Support\\Facades\\$facade", $facade);
        }

        $container = new \Illuminate\Container\Container();
        \Illuminate\Container\Container::setInstance($container);
        $container->instance('config', new \Illuminate\Config\Repository(['df' => ['default_cache_ttl' => 300]]));
        $container->instance('log', new \Psr\Log\NullLogger());
        $container->instance('cache', new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore()));
        $container->instance('encrypter', new \Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC'));
        $capsule = new \Illuminate\Database\Capsule\Manager($container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $container->instance('db', $capsule->getDatabaseManager());
        $schema = $capsule->getConnection()->getSchemaBuilder();
        $container->instance('db.schema', $schema);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        $this->db = $capsule->getConnection();

        $schema->create('role', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->boolean('is_active');
        });
        $schema->create('app', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->string('api_key');
            $t->boolean('is_active');
            $t->integer('role_id')->nullable();
        });
        $schema->create('role_service_access', function ($t) {
            $t->increments('id');
            $t->integer('role_id');
            $t->integer('service_id')->nullable();
            $t->string('component')->nullable();
            $t->integer('verb_mask');
        });
        $schema->create('user_to_app_to_role', function ($t) {
            $t->increments('id');
            $t->integer('user_id');
            $t->integer('app_id');
            $t->integer('role_id');
        });
        $schema->create('mcp_server_config', fn ($t) => $t->integer('service_id'));
        $dir = __DIR__ . '/../../database/migrations/';
        foreach (['2025_12_05_000000_create_mcp_oauth_tables', '2026_11_17_000000_add_client_names_to_mcp_oauth_tables', '2026_12_26_000000_add_sign_in_role_to_mcp_tables'] as $m) {
            (require $dir . $m . '.php')->up();
        }

        $this->db->table('role')->insert([
            ['id' => 1, 'name' => 'reader', 'is_active' => 1],
            ['id' => 2, 'name' => 'Clerk', 'is_active' => 1],
            ['id' => 3, 'name' => 'stopped', 'is_active' => 0],
            ['id' => 4, 'name' => 'elsewhere', 'is_active' => 1],
        ]);
        $this->db->table('role_service_access')->insert([
            ['role_id' => 1, 'service_id' => self::SERVICE, 'component' => '*', 'verb_mask' => 31],
            ['role_id' => 2, 'service_id' => self::SERVICE, 'component' => '*', 'verb_mask' => 31],
            ['role_id' => 3, 'service_id' => self::SERVICE, 'component' => '*', 'verb_mask' => 31],
            ['role_id' => 4, 'service_id' => 99, 'component' => '*', 'verb_mask' => 31],
        ]);
        $this->db->table('app')->insert([
            ['id' => self::READER_KEY, 'name' => 'reader key', 'api_key' => 'k21', 'is_active' => 1, 'role_id' => 1],
            ['id' => 22, 'name' => 'clerk key', 'api_key' => 'k22', 'is_active' => 1, 'role_id' => 2],
            ['id' => 23, 'name' => 'stopped key', 'api_key' => 'k23', 'is_active' => 0, 'role_id' => 1],
            ['id' => 24, 'name' => 'stopped role', 'api_key' => 'k24', 'is_active' => 1, 'role_id' => 3],
            ['id' => 25, 'name' => 'other server', 'api_key' => 'k25', 'is_active' => 1, 'role_id' => 4],
            ['id' => 26, 'name' => 'no role', 'api_key' => 'k26', 'is_active' => 1, 'role_id' => null],
        ]);
        $this->person(self::ADMIN, true);
        $this->person(2, false);
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            \Illuminate\Database\Eloquent\Model::unsetConnectionResolver();
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication(null);
            \Illuminate\Container\Container::setInstance(null);
        }
    }

    public function testOffUnlessTheServiceOffersIt(): void
    {
        $this->assertFalse(SignInRole::offered(null, 'mcp'));
        $this->assertFalse(SignInRole::offered([], 'mcp'));
        $this->assertFalse(SignInRole::offered(['sign_in_role_choice' => false], 'mcp'));
        $this->assertTrue(SignInRole::offered(['sign_in_role_choice' => true], 'mcp'));
        $this->assertFalse(SignInRole::offered(['sign_in_role_choice' => true], 'system_mcp'));
    }

    public function testOnlyAnAdministratorWithoutARoleOfTheirOwnIsAsked(): void
    {
        $this->assertTrue(SignInRole::mayChoose(self::ADMIN));
        $this->assertFalse(SignInRole::mayChoose(2), 'not an administrator');
        $this->db->table('user_to_app_to_role')->insert(['user_id' => self::ADMIN, 'app_id' => 22, 'role_id' => 2]);
        $this->assertFalse(SignInRole::mayChoose(self::ADMIN), 'an administrator limited by a role');
    }

    public function testActiveKeysWhoseRoleMayConnectAreOfferedByRoleName(): void
    {
        $this->assertSame([
            22 => ['app_id' => 22, 'key' => 'clerk key', 'role_id' => 2, 'role' => 'Clerk'],
            21 => ['app_id' => 21, 'key' => 'reader key', 'role_id' => 1, 'role' => 'reader'],
        ], SignInRole::choices(self::SERVICE));
        $this->assertSame([], SignInRole::choices(12));
    }

    public function testTheChosenRoleRunsOnItsKey(): void
    {
        $this->assertSame('k21', SignInRole::apiKeyFor($this->signIn(1, self::READER_KEY)));
    }

    public static function changes(): array
    {
        return [
            'key stopped'          => ['app', self::READER_KEY, ['is_active' => 0]],
            'key with another role' => ['app', self::READER_KEY, ['role_id' => 2]],
            'key without a role'   => ['app', self::READER_KEY, ['role_id' => null]],
            'role stopped'         => ['role', 1, ['is_active' => 0]],
        ];
    }

    #[DataProvider('changes')]
    public function testASignInEndsWhenItsKeyOrRoleChanges(string $table, int $id, array $change): void
    {
        $token = $this->signIn(1, self::READER_KEY);
        $this->db->table($table)->where('id', $id)->update($change);
        $this->assertNull(SignInRole::apiKeyFor($token));
    }

    public function testASignInEndsWithTheKeyAndWithTheAdministrator(): void
    {
        $token = $this->signIn(1, self::READER_KEY);
        $this->person(self::ADMIN, false);
        $this->assertNull(SignInRole::apiKeyFor($token));
        $this->person(self::ADMIN, true);
        $this->db->table('app')->delete(self::READER_KEY);
        $this->assertNull(SignInRole::apiKeyFor($token));
        $this->assertNull(SignInRole::apiKeyFor($this->signIn(1, null)), 'a role without its key is no sign-in');
    }

    public function testTheChoiceIsKeptWithTheCodeAndTheToken(): void
    {
        $code = McpOAuthAuthorizationCode::createCode($this->grant() + ['redirect_uri' => 'https://claude.ai/cb', 'code_challenge' => 'c', 'role_id' => 1, 'app_id' => self::READER_KEY]);
        $this->assertSame([1, self::READER_KEY], [$code->fresh()->role_id, $code->fresh()->app_id]);
        $token = $this->signIn($code->role_id, $code->app_id);
        $found = McpOAuthAccessToken::findValidAccessToken($token->plainAccessToken);
        $this->assertSame([1, self::READER_KEY], [$found->role_id, $found->app_id]);
    }

    public function testASignInAsOneselfWritesNothingNew(): void
    {
        $this->assertNull($this->signIn(null, null)->fresh()->role_id);
        // As on an instance whose migrations have not run yet.
        (require __DIR__ . '/../../database/migrations/2026_12_26_000000_add_sign_in_role_to_mcp_tables.php')->down();
        $token = $this->signIn(null, null);
        $this->assertNull($token->fresh()->role_id);
        $this->assertNull($token->fresh()->app_id);
    }

    public function testNotASettingOfTheSystemMcpService(): void
    {
        $hidden = (new \ReflectionProperty(SystemMcpServerConfig::class, 'schemaHiddenFields'))->getValue();
        $this->assertContains('sign_in_role_choice', $hidden);
        $this->assertContains('sign_in_role_choice', (new McpServerConfig())->getFillable());
    }

    /** Every way to sign in asks before a code is issued, and the answer uses its ticket up. */
    public function testEverySignInAsksBeforeACodeIsIssued(): void
    {
        $src = file_get_contents(__DIR__ . '/../../src/Http/Controllers/McpOAuthController.php');
        $this->assertSame(6, substr_count($src, 'McpOAuthAuthorizationCode::createCode($grant)'));
        $this->assertSame(6, substr_count($src, 'McpOAuthAuthorizationCode::createCode('));
        $this->assertSame(5, substr_count($src, 'if ($choose = $this->roleChoiceUrl('));
        $this->assertStringContainsString('$answer ? cache()->pull($key) : cache()->get($key)', $src);

        $stream = file_get_contents(__DIR__ . '/../../src/Http/Controllers/McpStreamController.php');
        $chosen = substr($stream, strpos($stream, 'if ($token->role_id !== null'), 1100);
        $this->assertStringContainsString("'session_token' => null", $chosen);
        $this->assertStringContainsString("'user_id' => null", $chosen);
    }

    private function person(int $id, bool $admin): void
    {
        \Cache::put('user:' . $id, ['id' => $id, 'is_sys_admin' => $admin], 300);
    }

    private function grant(): array
    {
        return ['client_id' => 'c1', 'user_id' => self::ADMIN, 'df_session_token' => 's', 'user_email' => 'admin@example.com'];
    }

    private function signIn(?int $roleId, ?int $appId): McpOAuthAccessToken
    {
        return McpOAuthAccessToken::createToken($this->grant() + ['role_id' => $roleId, 'app_id' => $appId]);
    }
}
