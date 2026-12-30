<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\McpServer\Support\ClientIntroduction;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/** The request log names a client as it introduces itself, for the whole session. */
class ClientIntroductionTest extends TestCase
{
    public function testTheNameIsTakenFromInitializeOnly(): void
    {
        $this->assertSame('Claude', ClientIntroduction::nameIn(self::initialize(['name' => 'claude-ai', 'title' => 'Claude'])));
        $this->assertSame('claude-code', ClientIntroduction::nameIn(self::initialize(['name' => 'claude-code', 'version' => '2'])));
        $this->assertSame('goose', ClientIntroduction::nameIn(self::initialize(['name' => 'goose', 'title' => ' '])));
        $this->assertSame('a b', ClientIntroduction::nameIn(self::initialize(['name' => "a\r\n\u{2013}b"])));
        $this->assertSame(128, strlen((string)ClientIntroduction::nameIn(self::initialize(['name' => str_repeat('x', 500)]))));
        foreach ([[], ['name' => ''], ['name' => ['x']], ['version' => '1']] as $none) {
            $this->assertNull(ClientIntroduction::nameIn(self::initialize($none)));
        }
        $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'initialize', 'clientInfo' => ['name' => 'x']]];
        $this->assertNull(ClientIntroduction::nameIn((string)json_encode($call)));
        $this->assertNull(ClientIntroduction::nameIn('initialize'));
        $this->assertNull(ClientIntroduction::nameIn(''));
    }

    public function testEveryRequestOfTheSessionHasTheName(): void
    {
        $this->withCache(function (): void {
            $first = self::request(self::initialize(['name' => 'claude-code']));
            ClientIntroduction::note('admin', $first, 'session-1');
            $this->assertSame('claude-code', ClientIntroduction::of($first));

            $later = self::request('{"jsonrpc":"2.0","id":2,"method":"tools/list"}', 'session-1');
            ClientIntroduction::note('admin', $later, null);
            $this->assertSame('claude-code', ClientIntroduction::of($later));

            foreach ([['admin', 'session-2'], ['other', 'session-1'], ['admin', null]] as [$service, $session]) {
                $other = self::request('{"jsonrpc":"2.0","id":2,"method":"tools/list"}', $session);
                ClientIntroduction::note($service, $other, null);
                $this->assertNull(ClientIntroduction::of($other));
            }
        });
    }

    public function testWithoutSessionsNothingIsNoted(): void
    {
        $this->withCache(function (): void {
            $first = self::request(self::initialize(['name' => 'claude-code']));
            ClientIntroduction::note('data', $first, null);
            $this->assertNull(ClientIntroduction::of($first), 'connecting and calling are logged under the same name');
        });
    }

    public function testACacheThatFailsChangesNothing(): void
    {
        $this->needsFramework();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(new \Illuminate\Container\Container());
        try {
            $first = self::request(self::initialize(['name' => 'claude-code']));
            ClientIntroduction::note('admin', $first, 'session-1');
            $this->assertNull(ClientIntroduction::of($first));
        } finally {
            \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        }
    }

    public function testTheControllerNotesItBeforeTheLogIsWritten(): void
    {
        $controller = (string)file_get_contents(__DIR__ . '/../../src/Http/Controllers/McpStreamController.php');
        $noted = strpos($controller, 'ClientIntroduction::note($mcpService, $request');
        $this->assertNotFalse($noted);
        $this->assertGreaterThan($noted, strpos($controller, 'RequestLogger::log($mcpService, $request, $token, $startNs, $bytesOut'));
        $logger = (string)file_get_contents(__DIR__ . '/../../src/Utility/RequestLogger.php');
        $this->assertStringContainsString('ClientIntroduction::of($request) ?? self::resolveClientName($token)', $logger);
    }

    private static function initialize(array $client): string
    {
        return (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26', 'clientInfo' => $client]]);
    }

    private static function request(string $body, ?string $session = null): Request
    {
        return Request::create('/mcp/admin', 'POST', [], [], [], $session === null ? [] : ['HTTP_MCP_SESSION_ID' => $session], $body);
    }

    private function needsFramework(): void
    {
        if (!class_exists(Request::class) || !class_exists(\Illuminate\Cache\Repository::class)) {
            $this->markTestSkipped('needs the DreamFactory vendor tree');
        }
    }

    private function withCache(\Closure $run): void
    {
        $this->needsFramework();
        $container = new \Illuminate\Container\Container();
        $container->instance('cache', new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore()));
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($container);
        try {
            $run();
        } finally {
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
            \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        }
    }
}
