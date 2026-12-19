<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\McpServer\Enums\McpServiceTypes;
use DreamFactory\Core\McpServer\Support\DaemonTarget;
use PHPUnit\Framework\TestCase;

/**
 * DaemonTarget is the single decision point for "which Node daemon serves
 * this MCP service type". `system_mcp` must go to df-system-mcp-server
 * (config mcp.system_daemon.*); every other type keeps the bundled data
 * daemon (config mcp.daemon.*). Config is injected so no app is needed.
 */
class DaemonTargetTest extends TestCase
{
    private function mcpConfig(): array
    {
        return [
            'daemon' => [
                'enabled' => true,
                'url'     => 'http://data-daemon:8006/',
            ],
            'system_daemon' => [
                'enabled' => true,
                'url'     => 'http://df-system-mcp:3700',
            ],
        ];
    }

    public function testSystemTypeResolvesToSystemDaemon(): void
    {
        $target = DaemonTarget::forServiceType('system_mcp', $this->mcpConfig());

        $this->assertSame('system_mcp', $target['type']);
        $this->assertSame('http://df-system-mcp:3700', $target['url']);
        $this->assertTrue($target['enabled']);
        $this->assertSame('System API MCP daemon', $target['label']);
        $this->assertSame('MCP_SYSTEM_DAEMON_ENABLED', $target['enabled_env']);
        $this->assertStringContainsString('MCP_SYSTEM_DAEMON_ENABLED=true', $target['disabled_message']);
        $this->assertStringContainsString('df-system-mcp-server', $target['disabled_message']);
    }

    public function testDataTypeResolvesToDataDaemonAndTrimsTrailingSlash(): void
    {
        $target = DaemonTarget::forServiceType('mcp', $this->mcpConfig());

        $this->assertSame('mcp', $target['type']);
        $this->assertSame('http://data-daemon:8006', $target['url']);
        $this->assertTrue($target['enabled']);
        $this->assertSame('MCP daemon', $target['label']);
        $this->assertSame('MCP_DAEMON_ENABLED', $target['enabled_env']);
    }

    public function testNullAndUnknownTypesFallBackToDataDaemon(): void
    {
        foreach ([null, '', 'something_else'] as $type) {
            $target = DaemonTarget::forServiceType($type, $this->mcpConfig());
            $this->assertSame('http://data-daemon:8006', $target['url'], var_export($type, true));
            $this->assertSame('mcp', $target['type']);
        }
    }

    public function testEnabledFlagIsPerDaemon(): void
    {
        $config = $this->mcpConfig();
        $config['system_daemon']['enabled'] = false;

        $this->assertFalse(DaemonTarget::forServiceType('system_mcp', $config)['enabled']);
        $this->assertTrue(DaemonTarget::forServiceType('mcp', $config)['enabled']);

        $config['system_daemon']['enabled'] = 'false'; // env() string form
        $this->assertFalse(DaemonTarget::forServiceType('system_mcp', $config)['enabled']);
        $config['system_daemon']['enabled'] = 'true';
        $this->assertTrue(DaemonTarget::forServiceType('system_mcp', $config)['enabled']);
    }

    public function testDefaultsWhenSectionsMissing(): void
    {
        $system = DaemonTarget::forServiceType('system_mcp', []);
        $this->assertSame(DaemonTarget::SYSTEM_DEFAULT_URL, $system['url']);
        $this->assertTrue($system['enabled'], 'system daemon defaults to enabled');

        $data = DaemonTarget::forServiceType('mcp', []);
        $this->assertSame(DaemonTarget::DATA_DEFAULT_URL, $data['url']);
        $this->assertTrue($data['enabled'], 'data daemon defaults to enabled (matches config/mcp.php)');
    }

    public function testBaseUrlPrecedence(): void
    {
        // Nothing configured: no base_url (callers fall back to APP_URL, then loopback).
        $config = $this->mcpConfig();
        $this->assertNull(DaemonTarget::forServiceType('system_mcp', $config)['base_url']);
        $this->assertNull(DaemonTarget::forServiceType('mcp', $config)['base_url']);

        // Shared internal base applies to both.
        $config['daemon']['internal_base_url'] = 'http://127.0.0.1/';
        $this->assertSame('http://127.0.0.1', DaemonTarget::forServiceType('mcp', $config)['base_url']);
        $this->assertSame('http://127.0.0.1', DaemonTarget::forServiceType('system_mcp', $config)['base_url']);

        // The system daemon's own base wins for system_mcp only.
        $config['system_daemon']['base_url'] = 'http://web';
        $this->assertSame('http://web', DaemonTarget::forServiceType('system_mcp', $config)['base_url']);
        $this->assertSame('http://127.0.0.1', DaemonTarget::forServiceType('mcp', $config)['base_url']);
    }

    public function testInternalBaseUrlPrefersConfiguredBase(): void
    {
        $this->assertSame(
            'http://web',
            DaemonTarget::internalBaseUrl(['base_url' => 'http://web'], 'https://df.example.com', '8080')
        );
    }

    public function testInternalBaseUrlFallsBackToAppUrl(): void
    {
        $this->assertSame(
            'https://df.example.com',
            DaemonTarget::internalBaseUrl(['base_url' => null], 'https://df.example.com/', '443')
        );
        $this->assertSame(
            'http://localhost',
            DaemonTarget::internalBaseUrl([], 'http://localhost', null)
        );
    }

    public function testInternalBaseUrlFallsBackToLoopback(): void
    {
        foreach ([null, '', '   ', 'not a url', 'ftp://df.example.com', '/relative'] as $appUrl) {
            $this->assertSame(
                'http://127.0.0.1:8080',
                DaemonTarget::internalBaseUrl(['base_url' => null], $appUrl, '8080'),
                var_export($appUrl, true)
            );
        }
        $this->assertSame('http://127.0.0.1', DaemonTarget::internalBaseUrl([], null, 80));
        $this->assertSame('http://127.0.0.1', DaemonTarget::internalBaseUrl([], null, null));
        $this->assertSame('http://127.0.0.1', DaemonTarget::internalBaseUrl([], null, 'x'));
        $this->assertSame('http://127.0.0.1', DaemonTarget::internalBaseUrl([], null, 70000));
    }

    public function testAppUrlThatCannotBeReachedFallsBackToLoopback(): void
    {
        $seen = [];
        $reachable = function (string $url) use (&$seen) {
            $seen[] = $url;

            return false;
        };
        $this->assertSame(
            'http://127.0.0.1:8080',
            DaemonTarget::internalBaseUrl(['base_url' => null], 'https://df.example.com/', '8080', $reachable)
        );
        $this->assertSame(['https://df.example.com'], $seen);
        $this->assertSame(
            'http://web',
            DaemonTarget::internalBaseUrl(['base_url' => 'http://web'], 'https://df.example.com', '8080', $reachable),
            'a configured base is used as it is'
        );
        $this->assertCount(1, $seen);
    }

    public function testConnectionTest(): void
    {
        $calls = [];
        DaemonTarget::forgetProbes();
        DaemonTarget::$connector = function (string $host, int $port, float $timeout) use (&$calls) {
            $calls[] = $host . ':' . $port;

            return $host === 'up.example';
        };
        try {
            $this->assertTrue(DaemonTarget::canConnect('https://up.example'));
            $this->assertFalse(DaemonTarget::canConnect('http://down.example:8080/'));
            $this->assertTrue(DaemonTarget::canConnect('https://up.example/'));
            $this->assertSame(['up.example:443', 'down.example:8080'], $calls, 'results are reused');

            DaemonTarget::$connector = function () {
                throw new \RuntimeException('no sockets');
            };
            $this->assertTrue(DaemonTarget::canConnect('http://other.example'), 'a test that cannot run keeps APP_URL');
        } finally {
            DaemonTarget::$connector = null;
            DaemonTarget::forgetProbes();
        }
    }

    public function testRealConnectionTestIsShort(): void
    {
        DaemonTarget::forgetProbes();
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        $this->assertTrue(DaemonTarget::canConnect('http://127.0.0.1:' . $port));
        fclose($server);
        DaemonTarget::forgetProbes();
        $start = microtime(true);
        $this->assertFalse(DaemonTarget::canConnect('http://127.0.0.1:' . $port));
        $this->assertLessThan(DaemonTarget::PROBE_TIMEOUT + 0.5, microtime(true) - $start);
        DaemonTarget::forgetProbes();
    }

    public function testFrameworkDefaultAppUrlIsNotUsed(): void
    {
        if (!class_exists(\Illuminate\Container\Container::class) || !class_exists(\Illuminate\Config\Repository::class)) {
            $this->markTestSkipped('needs illuminate/container and illuminate/config');
        }
        $saved = $_SERVER;
        $container = new \Illuminate\Container\Container();
        \Illuminate\Container\Container::setInstance($container);
        try {
            $_SERVER['SERVER_PORT'] = '8080';
            // APP_URL not set: app.url holds the framework default, mcp.app_url is null
            $container->instance('config', new \Illuminate\Config\Repository([
                'app' => ['url' => 'http://localhost'],
                'mcp' => ['app_url' => null],
            ]));
            $this->assertSame('http://127.0.0.1:8080/api/v2', DaemonTarget::apiBaseUrl(['base_url' => null]));
        } finally {
            $_SERVER = $saved;
            \Illuminate\Container\Container::setInstance(null);
        }
    }

    public function testApiBaseUrlIgnoresTheIncomingHost(): void
    {
        $saved = $_SERVER;
        try {
            $_SERVER['HTTP_HOST'] = 'example.invalid';
            $_SERVER['SERVER_NAME'] = 'example.invalid';
            $_SERVER['SERVER_PORT'] = '8080';
            $base = DaemonTarget::apiBaseUrl(['base_url' => null]);
            $this->assertStringNotContainsString('example.invalid', $base);
            $this->assertStringEndsWith('/api/v2', $base);

            $this->assertSame('http://web/api/v2', DaemonTarget::apiBaseUrl(['base_url' => 'http://web']));
        } finally {
            $_SERVER = $saved;
        }
    }

    public function testEnumHelpers(): void
    {
        $this->assertSame(['mcp', 'system_mcp'], McpServiceTypes::all());
        $this->assertTrue(McpServiceTypes::isSystem('system_mcp'));
        $this->assertFalse(McpServiceTypes::isSystem('mcp'));
        $this->assertFalse(McpServiceTypes::isSystem(null));
    }
}
