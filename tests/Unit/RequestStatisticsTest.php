<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\McpServer\Services\Mcp;
use DreamFactory\Core\McpServer\Support\RequestStatistics;
use PHPUnit\Framework\TestCase;

/**
 * Request statistics for MCP requests: what RequestLogger notes (method, tool, number of tool calls, outcome),
 * where the stream controller marks the request as reaching its service, and which internal-call headers the
 * daemon client sends. The parsing and outcome rules are pure; the df-core cases run only when the vendor tree
 * has DreamFactory\Core\Statistics (RequestStatisticsContextTest).
 */
class RequestStatisticsTest extends TestCase
{
    private static function src(string $rel): string
    {
        return (string) file_get_contents(__DIR__ . '/../../' . $rel);
    }

    public function testSingleToolCall(): void
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'db_get_tables']]);
        $this->assertSame(['tools/call', 'db_get_tables', 1], RequestStatistics::describe($body));
    }

    public function testBatchCountsEveryToolCall(): void
    {
        $body = json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'a']],
            ['jsonrpc' => '2.0', 'method' => 'notifications/progress'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'b']],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'c']],
        ]);
        $this->assertSame(['tools/call', 'a', 3], RequestStatistics::describe($body));
    }

    public function testOtherMethodsCountOnce(): void
    {
        $this->assertSame(['initialize', null, 1], RequestStatistics::describe('{"jsonrpc":"2.0","id":1,"method":"initialize"}'));
        $this->assertSame(['tools/list', null, 1], RequestStatistics::describe('[{"jsonrpc":"2.0","id":1,"method":"tools/list"}]'));
        $this->assertSame([null, null, 1], RequestStatistics::describe(''), 'GET / DELETE carry no body');
        $this->assertSame(['(invalid)', null, 1], RequestStatistics::describe('not json'));
        $this->assertSame(['(invalid)', null, 1], RequestStatistics::describe('{"id":1}'));
        $this->assertSame(['tools/call', null, 1], RequestStatistics::describe('{"method":"tools/call","params":{"name":7}}'));
    }

    public function testToolNameIsBounded(): void
    {
        $body = json_encode(['method' => 'tools/call', 'params' => ['name' => str_repeat('x', 500)]]);
        $this->assertSame(128, strlen((string) RequestStatistics::describe($body)[1]));
    }

    public function testOutcomeComesFromTheLedgerWhenItHasErrorCounters(): void
    {
        $this->assertSame('ok', RequestStatistics::outcome('success'));
        $this->assertSame('ok', RequestStatistics::outcome('success', ['mode' => 'direct']));
        $this->assertSame('ok', RequestStatistics::outcome('success', ['rpc_errors' => 0, 'tool_errors' => 0]));
        $this->assertSame('error', RequestStatistics::outcome('success', ['tool_errors' => 1]));
        $this->assertSame('error', RequestStatistics::outcome('success', ['rpc_errors' => '2']));
        $this->assertSame('error', RequestStatistics::outcome('error', ['rpc_errors' => 0]));
        $this->assertSame('denied', RequestStatistics::outcome('denied'));
        $this->assertSame('unknown', RequestStatistics::outcome('other'));
    }

    public function testBridgeTreatsToolResultsWithIsErrorAsFailed(): void
    {
        if (!class_exists(\DreamFactory\Core\Services\BaseRestService::class)) {
            $this->markTestSkipped('Mcp extends BaseRestService — needs the DreamFactory vendor tree.');
        }
        $this->assertFalse(Mcp::rpcResultFailed(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => []]]));
        $this->assertFalse(Mcp::rpcResultFailed(['result' => ['isError' => false]]));
        $this->assertTrue(Mcp::rpcResultFailed(['result' => ['content' => [], 'isError' => true]]));
        $this->assertTrue(Mcp::rpcResultFailed(['error' => ['code' => -32601]]));
        $this->assertFalse(Mcp::rpcResultFailed(null));

        $bridge = self::src('src/Services/Mcp.php');
        $this->assertStringContainsString('statisticsStatus: self::rpcResultFailed($result) ? \'error\' : $status,', $bridge);
        $this->assertStringContainsString('(int) $this->id,', $bridge, 'the bridge binds its service id into the header');
    }

    public function testBridgeAuditRowsAreWrittenAsBefore(): void
    {
        $bridge = self::src('src/Services/Mcp.php');
        // the audit status counts JSON-RPC errors and tool results flagged isError, and a call that throws writes no audit row
        $this->assertStringContainsString(
            '$status = $toolError || array_key_exists(\'error\', $result) ? \'error\' : \'success\';', $bridge);
        $start = strpos($bridge, '} catch (\Throwable $e) {');
        $catch = substr($bridge, $start, strpos($bridge, 'throw $e;', $start) + 9 - $start);
        $this->assertStringNotContainsString('RequestLogger::log(', $catch);
        $this->assertStringContainsString('RequestLogger::noteOnly(', $catch);
        // the note has its own catch, so the call's own error is what the caller gets
        $this->assertMatchesRegularExpression(
            '/try \{\s*\\\\[A-Za-z\\\\]*RequestLogger::noteOnly\([^;]*;\s*\} catch \(\\\\Throwable \$ignored\) \{\s*\}\s*throw \$e;/',
            $catch
        );
    }

    public function testLoggerNotesStatisticsBeforeEveryEarlyReturn(): void
    {
        $logger = self::src('src/Utility/RequestLogger.php');
        $note = strpos($logger, 'self::noteStatistics(');
        $this->assertNotFalse($note);
        $this->assertLessThan(strpos($logger, "config('mcp.audit_logging.enabled'"), $note);
        $this->assertLessThan(strpos($logger, 'if ($serviceId === null)'), $note);
    }

    public function testStreamControllerMarksReachedRightBeforeTheDaemonCall(): void
    {
        $controller = self::src('src/Http/Controllers/McpStreamController.php');
        $reached = strpos($controller, 'RequestStatistics::reached();');
        $proxy = strpos($controller, '$client->proxyRequest(');
        $this->assertNotFalse($reached);
        $this->assertLessThan($proxy, $reached);
        // Nothing that can still refuse the request runs between the two.
        $this->assertStringNotContainsString('return ', substr($controller, $reached, $proxy - $reached));

        $middleware = self::src('src/Http/Middleware/McpStreamMiddleware.php');
        $this->assertStringContainsString("\$request->attributes->set('mcp_service_id', \$serviceId);", $middleware);
    }

    public function testDaemonClientAddsInternalCallHeaders(): void
    {
        $client = self::src('src/Client/McpDaemonClient.php');
        $proxy = substr($client, strpos($client, 'public function proxyRequest'), strpos($client, 'public function rpcStateless') - strpos($client, 'public function proxyRequest'));
        $rpc = substr($client, strpos($client, 'public function rpcStateless'));

        $this->assertStringContainsString("RequestStatistics::hopHeaders('mcp', \$baseUrl, ", $proxy);
        $this->assertStringContainsString("RequestStatistics::hopHeaders(RequestStatistics::currentOrigin() ?? 'mcp', \$baseUrl, \$mcpServiceId)", $rpc);
        $this->assertStringContainsString('TraceId::HEADER] = \\DreamFactory\\Core\\Utility\\TraceId::get();', $rpc, 'the bridge sends the trace id');
    }

    public function testEveryStatisticsCallIsGuarded(): void
    {
        $helper = self::src('src/Support/RequestStatistics.php');
        preg_match_all('/(StatContext|InternalHop|Names)::[a-zA-Z]+\(/', $helper, $calls);
        $this->assertNotEmpty($calls[0]);
        foreach (array_unique($calls[1]) as $class) {
            $this->assertStringContainsString("class_exists({$class}::class)", $helper, $class);
        }
        // Only the helper touches df-core statistics classes.
        foreach (['src/Utility/RequestLogger.php', 'src/Client/McpDaemonClient.php', 'src/Http/Controllers/McpStreamController.php', 'src/Services/Mcp.php', 'src/ServiceProvider.php'] as $f) {
            $this->assertStringNotContainsString('Core\\Statistics\\', self::src($f), $f);
        }
    }
}
