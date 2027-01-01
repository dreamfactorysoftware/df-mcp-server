<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\McpServer\Http\Controllers\InternalMcpCatalogController;
use DreamFactory\Core\McpServer\Models\McpServerConfig;
use DreamFactory\Core\McpServer\Models\SystemMcpServerConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/** What an AI client is told at connect: the settings `instructions`, `standard_instructions` and `data_notice` of both MCP types. */
class InstructionsTest extends TestCase
{
    private static function src(string $rel): string
    {
        return file_get_contents(__DIR__ . '/../../' . $rel);
    }

    /** As it is called on save, before the config is written. */
    private static function saved(string $class, array $config): array
    {
        return (new \ReflectionMethod($class, 'normalizeConfig'))->invoke(null, $config);
    }

    public function testServersThatAreThereKeepTheirText(): void
    {
        $capsule = new \Illuminate\Database\Capsule\Manager();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $container = new \Illuminate\Container\Container();
        $container->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
        $before = Facade::getFacadeApplication();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        try {
            $migration = require __DIR__ . '/../../database/migrations/2027_01_01_000000_add_instructions_to_mcp_server_config.php';
            $migration->up(); // no table yet

            $capsule->getConnection()->getSchemaBuilder()->create('mcp_server_config', fn ($t) => $t->integer('service_id'));
            $rows = fn () => $capsule->getConnection()->table('mcp_server_config');
            $rows()->insert(['service_id' => 1]);
            $migration->up();
            $migration->up(); // a second time changes nothing
            $row = $rows()->first();
            $this->assertNull($row->instructions);
            $this->assertEquals([1, 0], [$row->standard_instructions, $row->data_notice], 'the guide is sent, the notice is not');

            $migration->down();
            $this->assertSame(['service_id'], array_keys((array) $rows()->first()));
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($before);
        }
    }

    public function testNewServersHaveTheNotice(): void
    {
        $model = self::src('src/Models/McpServerConfig.php');
        $start = strpos($model, 'static::creating(function ($model)');
        $hook = substr($model, $start, strpos($model, '});', $start) - $start);
        $this->assertMatchesRegularExpression('/if \(is_null\(\$model->data_notice\)\) \{\s*\$model->data_notice = true;/', $hook);
        $this->assertSame(1, substr_count($model, '->data_notice = '), 'nowhere else');

        $case = substr($model, strpos($model, "case 'data_notice':"), 900);
        $this->assertStringContainsString("\$schema['default'] = true;", $case);
    }

    public function testBothTypesShowTheSettings(): void
    {
        foreach ([McpServerConfig::class, SystemMcpServerConfig::class] as $class) {
            $hidden = (new \ReflectionProperty($class, 'schemaHiddenFields'))->getValue();
            $fillable = (new \ReflectionClass($class))->newInstanceWithoutConstructor()->getFillable();
            foreach (['instructions', 'standard_instructions', 'data_notice'] as $name) {
                $this->assertNotContains($name, $hidden, "$class $name");
                $this->assertContains($name, $fillable, "$class $name");
            }
        }
    }

    public function testTheOwnTextIsTrimmedAndOtherwiseLeftAsItIs(): void
    {
        foreach ([McpServerConfig::class, SystemMcpServerConfig::class] as $class) {
            $text = "Amounts are in €.\r\n\n- \"quotes\" <b>\\ `get_tables`";
            $this->assertSame(['instructions' => $text], self::saved($class, ['instructions' => "\n  $text \n"]));
            $this->assertSame(['instructions' => null], self::saved($class, ['instructions' => " \n\t"]));
            $this->assertSame(['instructions' => null], self::saved($class, ['instructions' => null]));
            $this->assertSame([], self::saved($class, []), 'what is not sent is not touched');
            $most = str_repeat('é', McpServerConfig::MAX_INSTRUCTIONS);
            $this->assertSame($most, self::saved($class, ['instructions' => "$most "])['instructions'], 'characters are counted, not bytes');
        }
    }

    public function testTooLongATextIsRefusedWithBothNumbers(): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('The instructions can have at most 10,000 characters. These have 10,412.');
        self::saved(SystemMcpServerConfig::class, ['instructions' => str_repeat('x', 10412)]);
    }

    public function testSomethingElseThanATextIsRefused(): void
    {
        $this->expectException(BadRequestException::class);
        self::saved(McpServerConfig::class, ['instructions' => ['a']]);
    }

    public function testThePreviewTakesChangesThatAreNotSaved(): void
    {
        $ask = static fn (string $what, array $body) => (new \ReflectionMethod(InternalMcpCatalogController::class, $what))->invoke(null, Request::create('/x', 'POST', $body));
        $this->assertSame([], $ask('told', ['service' => 'a']), 'not said: as it is stored');
        $this->assertSame(
            ['instructions' => 'Be brief.', 'standard_instructions' => false, 'data_notice' => true],
            $ask('told', ['instructions' => ' Be brief. ', 'standard_instructions' => 'false', 'data_notice' => true])
        );
        $this->assertSame(['instructions' => null], $ask('told', ['instructions' => '']));
        $this->assertSame(
            ['exposed_services' => ['crm', 'hr'], 'disabled_tools' => [], 'allow_writes' => false, 'drafts_only' => true],
            $ask('settings', ['exposed_services' => 'crm,hr', 'disabled_tools' => '', 'allow_writes' => '0', 'drafts_only' => 'true'])
        );
    }

    public function testALongTextGoesInABodyNeverInAHeader(): void
    {
        $this->assertMatchesRegularExpression(
            "/Route::middleware\\('df\\.auth_check'\\)->post\\(\\s*'_internal\\/ai\\/mcp-catalog',\\s*\\[InternalMcpCatalogController::class, 'preview'\\]/s",
            self::src('src/ServiceProvider.php')
        );
        $this->assertStringContainsString(
            "\$headers['X-Mcp-Config'] = json_encode(array_diff_key(\$config, ['instructions' => true]));",
            self::src('src/Client/McpDaemonClient.php')
        );
    }
}
