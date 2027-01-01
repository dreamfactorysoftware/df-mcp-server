<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\McpServer\Models\McpServerConfig;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

/**
 * oauth_client_secret is encrypted at rest and masked in API responses, and
 * the migration encrypts values stored before that. Real model, real
 * Encrypter, sqlite in memory. Needs the DreamFactory vendor tree.
 */
class OAuthClientSecretEncryptionTest extends TestCase
{
    private const MASK = '**********';
    private const MIGRATION = __DIR__ . '/../../database/migrations/2026_12_08_000000_encrypt_mcp_oauth_client_secret.php';

    private ?object $container = null;

    protected function setUp(): void
    {
        if (!class_exists(\Illuminate\Database\Capsule\Manager::class)
            || !class_exists(\DreamFactory\Core\Models\BaseServiceConfigModel::class)) {
            $this->markTestSkipped('Needs the full DreamFactory vendor tree (set DF_VENDOR_AUTOLOAD).');
        }
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }

        // df-core's Encryptable trait uses the app's global `Crypt` alias.
        class_exists('Crypt') || class_alias(\Illuminate\Support\Facades\Crypt::class, 'Crypt');

        $container = new \Illuminate\Container\Container();
        \Illuminate\Container\Container::setInstance($container);
        $container->instance('config', new \Illuminate\Config\Repository([]));
        $container->instance('encrypter', new \Illuminate\Encryption\Encrypter(str_repeat('k', 32), 'AES-256-CBC'));

        $capsule = new \Illuminate\Database\Capsule\Manager($container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->bootEloquent();
        $container->instance('db', $capsule->getDatabaseManager());
        $schema = $capsule->getDatabaseManager()->connection()->getSchemaBuilder();
        $container->instance('db.schema', $schema);

        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($container);
        $this->container = $container;

        // The column as the original migration made it: VARCHAR(255).
        $schema->create('mcp_server_config', function ($table) {
            $table->integer('service_id')->primary();
            $table->integer('app_id')->nullable();
            $table->string('oauth_client_id', 100)->nullable();
            $table->string('oauth_client_secret', 255)->nullable();
            $table->boolean('require_role_access')->default(false);
            $table->string('tool_style')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        if ($this->container !== null) {
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
            \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
            \Illuminate\Container\Container::setInstance(null);
            $this->container = null;
        }
    }

    private function stored(int $serviceId): ?string
    {
        return DB::table('mcp_server_config')->where('service_id', $serviceId)->value('oauth_client_secret');
    }

    public function testSecretIsEncryptedAtRestAndMaskedInTheApiView(): void
    {
        McpServerConfig::setConfig(7, ['oauth_client_id' => 'cid', 'oauth_client_secret' => 'plain-secret']);

        $this->assertNotSame('plain-secret', $this->stored(7));
        $this->assertSame('plain-secret', $this->container['encrypter']->decrypt($this->stored(7)));

        // API responses (protect = true) show the mask; the OAuth controller
        // reads through ServiceManager (protect = false) and needs the value.
        $this->assertSame(self::MASK, McpServerConfig::getConfig(7)['oauth_client_secret']);
        $this->assertSame('plain-secret', McpServerConfig::getConfig(7, null, false)['oauth_client_secret']);
    }

    public function testSavingTheMaskKeepsTheStoredSecret(): void
    {
        McpServerConfig::setConfig(7, ['oauth_client_id' => 'cid', 'oauth_client_secret' => 'plain-secret']);

        // The admin UI sends back what GET returned.
        McpServerConfig::setConfig(7, ['oauth_client_id' => 'cid2', 'oauth_client_secret' => self::MASK]);

        $config = McpServerConfig::getConfig(7, null, false);
        $this->assertSame('cid2', $config['oauth_client_id']);
        $this->assertSame('plain-secret', $config['oauth_client_secret']);
    }

    public function testMigrationEncryptsStoredPlainTextOnceAndDownRestoresIt(): void
    {
        $secret = bin2hex(random_bytes(32)); // what generateOAuthClientSecret() makes
        DB::table('mcp_server_config')->insert([
            ['service_id' => 1, 'oauth_client_secret' => $secret, 'deleted_at' => null],
            ['service_id' => 2, 'oauth_client_secret' => 'soft-deleted', 'deleted_at' => '2026-01-01 00:00:00'],
            ['service_id' => 3, 'oauth_client_secret' => null, 'deleted_at' => null],
        ]);

        $migration = require self::MIGRATION;
        $migration->up();

        $encrypted = $this->stored(1);
        $this->assertGreaterThan(255, strlen($encrypted), 'the reason the column must be TEXT');
        $this->assertSame($secret, McpServerConfig::getConfig(1, null, false)['oauth_client_secret']);
        $this->assertSame('soft-deleted', $this->container['encrypter']->decrypt($this->stored(2)));
        $this->assertNull($this->stored(3));

        $migration->up();
        $this->assertSame($encrypted, $this->stored(1), 'a second run must not encrypt twice');

        $migration->down();
        $this->assertSame($secret, $this->stored(1));
    }
}
