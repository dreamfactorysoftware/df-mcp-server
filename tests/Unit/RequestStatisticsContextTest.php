<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\McpServer\Support\RequestStatistics;
use DreamFactory\Core\McpServer\Support\ToolNames;
use DreamFactory\Core\McpServer\Utility\RequestLogger;
use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * The df-core side of request statistics for MCP requests, against a minimal container (config, request and a
 * sqlite database): RequestLogger notes the MCP request even when the audit row is not written, the daemon
 * headers carry the internal-call header only for a trusted base URL, the bridge keeps the origin of the call
 * that reached it, and recorded tool names are checked against the service's tools.
 *
 * Skipped when the vendor tree's df-core has no request statistics.
 */
class RequestStatisticsContextTest extends TestCase
{
    private const TRACE = 'trace-0123456789';
    private array $server = [];

    protected function setUp(): void
    {
        if (!class_exists(StatContext::class) || !class_exists(\Illuminate\Database\Capsule\Manager::class)) {
            $this->markTestSkipped('df-core in this vendor tree has no request statistics.');
        }
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }
        $this->server = $_SERVER;
        $_SERVER['SERVER_PORT'] = '80';

        $container = new \Illuminate\Container\Container();
        \Illuminate\Container\Container::setInstance($container);
        $container->instance('config', new \Illuminate\Config\Repository([
            'app' => ['key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'url' => 'https://df.example.com'],
            'df' => ['stats' => ['internal_base_url' => '']],
            'mcp' => ['audit_logging' => ['enabled' => false]],
        ]));
        $capsule = new \Illuminate\Database\Capsule\Manager($container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $container->instance('db', $capsule->getDatabaseManager());
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($container);

        $schema = $capsule->getConnection()->getSchemaBuilder();
        $schema->create('service', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->string('type');
        });
        $schema->create('mcp_custom_tools', function ($t) {
            $t->increments('id');
            $t->integer('service_id');
            $t->string('name');
            $t->timestamp('deleted_at')->nullable();
        });
        $capsule->getConnection()->table('service')->insert([
            ['id' => 5, 'name' => 'agent_mcp', 'type' => 'mcp'],
            ['id' => 6, 'name' => 'sysmcp', 'type' => 'system_mcp'],
            ['id' => 10, 'name' => 'Orders-DB', 'type' => 'mysql'],
        ]);
        $capsule->getConnection()->table('mcp_custom_tools')->insert([
            ['service_id' => 5, 'name' => 'weather_lookup', 'deleted_at' => null],
            ['service_id' => 5, 'name' => 'retired_tool', 'deleted_at' => '2026-01-01 00:00:00'],
            ['service_id' => 6, 'name' => 'not_for_system', 'deleted_at' => null],
        ]);

        $this->resetStatistics();
    }

    protected function tearDown(): void
    {
        if (class_exists(StatContext::class)) {
            $this->resetStatistics();
        }
        if ($this->server) {
            $_SERVER = $this->server;
        }
        if (class_exists(\Illuminate\Container\Container::class)) {
            \Illuminate\Container\Container::setInstance(null);
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        }
    }

    private function resetStatistics(): void
    {
        StatContext::reset();
        InternalHop::reset();
        TraceId::reset();
        Names::reset();
        \DreamFactory\Core\Statistics\Config::reset();
    }

    private function bindRequest(array $headers = []): Request
    {
        $r = Request::create('/mcp/agent_mcp', 'POST');
        $r->headers->set(TraceId::HEADER, self::TRACE);
        foreach ($headers as $k => $v) {
            $r->headers->set($k, $v);
        }
        \Illuminate\Container\Container::getInstance()->instance('request', $r);

        return $r;
    }

    private function mcpRequest(string $body, array $attributes = []): Request
    {
        $r = Request::create('/mcp/agent_mcp', 'POST', [], [], [], [], $body);
        foreach ($attributes as $k => $v) {
            $r->attributes->set($k, $v);
        }

        return $r;
    }

    public function testBatchIsNotedWithItsToolCallsWhenAuditLoggingIsOff(): void
    {
        $body = json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'orders_db_get_tables']],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'weather_lookup']],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'call_tool']],
        ]);
        $request = $this->mcpRequest($body, ['mcp_service_id' => 5, 'mcp_service_type' => 'mcp']);

        RequestLogger::log('agent_mcp', $request, null, hrtime(true), 10, 'success', null, ['tool_errors' => 1, 'rpc_errors' => 0]);

        $mcp = StatContext::snapshot()['mcp'];
        $this->assertSame('agent_mcp', $mcp['svc_name']);
        $this->assertSame(5, $mcp['svc_id']);
        $this->assertSame('mcp', $mcp['svc_type']);
        $this->assertSame('tools/call', $mcp['method']);
        $this->assertSame('orders_db_get_tables', $mcp['tool']);
        $this->assertSame(3, $mcp['units']);
        $this->assertSame('error', $mcp['outcome']);
    }

    public function testUnknownServiceIsStillNoted(): void
    {
        config(['mcp.audit_logging.enabled' => true]);
        $request = $this->mcpRequest('{"jsonrpc":"2.0","id":1,"method":"initialize"}');

        RequestLogger::log('no_such_service', $request, null, hrtime(true), 0, 'error', 'MCP service not found');

        $mcp = StatContext::snapshot()['mcp'];
        $this->assertSame('no_such_service', $mcp['svc_name']);
        $this->assertSame(0, $mcp['svc_id']);
        $this->assertSame('initialize', $mcp['method']);
        $this->assertSame(1, $mcp['units']);
        $this->assertSame('error', $mcp['outcome']);
    }

    public function testStatisticsStatusDoesNotChangeTheAuditStatus(): void
    {
        $request = $this->mcpRequest('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"get_tables"}}');

        RequestLogger::log('agent_mcp', $request, null, hrtime(true), 10, 'success', statisticsStatus: 'error');
        $this->assertSame('error', StatContext::snapshot()['mcp']['outcome']);

        StatContext::reset();
        RequestLogger::log('agent_mcp', $request, null, hrtime(true), 10, 'success');
        $this->assertSame('ok', StatContext::snapshot()['mcp']['outcome']);
    }

    public function testNoteOnlyWritesNoAuditRow(): void
    {
        config(['mcp.audit_logging.enabled' => true]);
        $db = \Illuminate\Database\Capsule\Manager::connection();
        $db->enableQueryLog();

        RequestLogger::noteOnly('agent_mcp', $this->mcpRequest('{"jsonrpc":"2.0","id":1,"method":"initialize"}'), 'error');

        $this->assertSame('error', StatContext::snapshot()['mcp']['outcome']);
        $this->assertSame([], $db->getQueryLog());
    }

    public function testDeniedRequest(): void
    {
        RequestLogger::log('agent_mcp', $this->mcpRequest(''), null, hrtime(true), 0, 'denied', 'no grant');
        $this->assertSame('denied', StatContext::snapshot()['mcp']['outcome']);
        $this->assertSame('', StatContext::snapshot()['mcp']['method']);
    }

    public function testTrustedBaseGetsTheInternalCallHeader(): void
    {
        $this->bindRequest();
        $h = RequestStatistics::hopHeaders('mcp', 'http://127.0.0.1/api/v2', 5);
        $this->assertSame(self::TRACE, $h[TraceId::HEADER]);
        $this->assertMatchesRegularExpression('/^v1\.\d+\.mcp\.5\.[A-Za-z0-9_-]{22}$/', $h[InternalHop::HEADER]);
        $this->assertSame(substr(hash('sha256', self::TRACE), 0, 8), StatContext::snapshot()['trace8']);

        $app = RequestStatistics::hopHeaders('mcp', 'https://df.example.com/api/v2', 5);
        $this->assertArrayHasKey(InternalHop::HEADER, $app, 'APP_URL is trusted');
    }

    public function testUntrustedBaseGetsOnlyTheTraceHeader(): void
    {
        $this->bindRequest();
        $h = RequestStatistics::hopHeaders('mcp', 'http://elsewhere.example/api/v2', 5);
        $this->assertSame([TraceId::HEADER => self::TRACE], $h);
        $this->assertSame(LineFormat::HOP_UNTRUSTED_BASE, StatContext::snapshot()['flags'] & LineFormat::HOP_UNTRUSTED_BASE);
    }

    public function testBridgeKeepsTheOriginOfTheCallThatReachedIt(): void
    {
        $chatHop = InternalHop::mint(self::TRACE, 'chat', 9, time() + 60);
        $this->bindRequest([InternalHop::HEADER => $chatHop]);
        $this->assertSame('chat', RequestStatistics::currentOrigin());
        $h = RequestStatistics::hopHeaders(RequestStatistics::currentOrigin() ?? 'mcp', 'http://127.0.0.1/api/v2', 5);
        $this->assertSame(['chat', 5], InternalHop::verify($this->bindRequest([InternalHop::HEADER => $h[InternalHop::HEADER]])));

        InternalHop::reset();
        $this->bindRequest();
        $this->assertNull(RequestStatistics::currentOrigin(), 'external caller of the bridge');
    }

    public function testToolNamesAreCheckedAgainstTheServiceTools(): void
    {
        RequestStatistics::registerToolResolver();
        $this->assertSame('~unknown', Names::tool(5, 'weather_lookup'), 'no statistics connection: no lookups');
        Names::reset();
        RequestStatistics::registerToolResolver();
        $db = \Illuminate\Database\Capsule\Manager::connection();
        Names::useConnection($db);

        $this->assertSame('orders_db_get_table_data', Names::tool(5, 'orders_db_get_table_data'));
        $this->assertSame('get_table_data', Names::tool(5, 'get_table_data'), 'merged tool style');
        $this->assertSame('weather_lookup', Names::tool(5, 'weather_lookup'), 'custom tool');
        $this->assertSame('~unknown', Names::tool(5, 'retired_tool'), 'deleted custom tool');
        $this->assertSame('~unknown', Names::tool(5, 'drop_everything'));
        $this->assertSame('list_roles', Names::tool(6, 'list_roles'), 'system_mcp tool');
        $this->assertSame('~unknown', Names::tool(6, 'get_table_data'), 'data tools are not system tools');
        $this->assertSame('~unknown', Names::tool(6, 'not_for_system'));
        $this->assertSame('~unknown', Names::tool(99, 'get_tables'), 'unknown service');
        $this->assertContains('call_tool', ToolNames::forService(5, $db));
        $this->assertSame([], ToolNames::forService(5));
    }
}
