<?php

namespace DreamFactory\Core\McpServer\Support;

use DreamFactory\Core\McpServer\Enums\McpServiceTypes;

/**
 * Single place that decides which Node daemon a given MCP service type talks to.
 *
 *   system_mcp     -> config('mcp.system_daemon.*')  (df-system-mcp-server)
 *   anything else  -> config('mcp.daemon.*')         (bundled data daemon)
 */
final class DaemonTarget
{
    public const DATA_DEFAULT_URL = 'http://127.0.0.1:8006';
    public const SYSTEM_DEFAULT_URL = 'http://127.0.0.1:3700';

    /** Seconds a connection test to APP_URL may take before the daemons are given 127.0.0.1 instead. */
    public const PROBE_TIMEOUT = 1.0;
    /** Seconds the result of that test is reused (in this process and in a small file under storage/framework). */
    public const PROBE_TTL = 300;

    /** @var array<string, array{0: bool, 1: int}> connection test results by "host:port": [reachable, checked at] */
    private static array $probes = [];

    /** @var (callable(string, int, float): bool)|null replaces the connection test (tests) */
    public static $connector = null;

    /**
     * @param string|null $type      Service type name (e.g. 'mcp', 'system_mcp').
     * @param array|null  $mcpConfig The `mcp` config array. When null, the
     *                               Laravel config('mcp') is used. Injectable so
     *                               the resolver is testable without an app.
     *
     * @return array{type:string, url:string, base_url:?string, enabled:bool, label:string, enabled_env:string, disabled_message:string}
     */
    public static function forServiceType(?string $type, ?array $mcpConfig = null): array
    {
        if ($mcpConfig === null) {
            $mcpConfig = function_exists('config') ? (array) config('mcp', []) : [];
        }
        $internalBase = $mcpConfig['daemon']['internal_base_url'] ?? null;

        if (McpServiceTypes::isSystem($type)) {
            $section = (array) ($mcpConfig['system_daemon'] ?? []);
            $label = 'System API MCP daemon';
            $enabledEnv = 'MCP_SYSTEM_DAEMON_ENABLED';
            $url = $section['url'] ?? self::SYSTEM_DEFAULT_URL;
            // On this host (the default) the daemon can reach DreamFactory the same way the
            // data daemon does. A sidecar container needs its own way back (base_url, e.g.
            // http://web); the shared internal base is the next best guess.
            $baseUrl = !empty($section['base_url']) ? $section['base_url'] : $internalBase;
            $enabled = self::toBool($section['enabled'] ?? true);
            $disabledMessage = $label . ' is disabled. Set ' . $enabledEnv . '=true and start df-system-mcp-server'
                . ' (scripts/start-system-daemon.sh, or its container).';
            $resolvedType = McpServiceTypes::SYSTEM;
        } else {
            $section = (array) ($mcpConfig['daemon'] ?? []);
            $label = 'MCP daemon';
            $enabledEnv = 'MCP_DAEMON_ENABLED';
            $url = $section['url'] ?? self::DATA_DEFAULT_URL;
            $baseUrl = $internalBase;
            $enabled = self::toBool($section['enabled'] ?? true);
            $disabledMessage = $label . ' is disabled. Please set ' . $enabledEnv . '=true and run the Node daemon.';
            $resolvedType = McpServiceTypes::DATA;
        }

        return [
            'type'             => $resolvedType,
            'url'              => rtrim((string) $url, '/'),
            'base_url'         => empty($baseUrl) ? null : rtrim((string) $baseUrl, '/'),
            'enabled'          => $enabled,
            'label'            => $label,
            'enabled_env'      => $enabledEnv,
            'disabled_message' => $disabledMessage,
        ];
    }

    /**
     * DreamFactory API base the daemon calls back (sent as X-Mcp-Base-Url).
     *
     * The address is decided by the server, never by the incoming request:
     * the configured base URL for this target when set (MCP_SYSTEM_DAEMON_BASE_URL
     * or MCP_INTERNAL_BASE_URL); else APP_URL when it is set and this server can
     * connect to it; else the loopback address of the local web server
     * (http://127.0.0.1 on the port this request arrived on).
     */
    public static function apiBaseUrl(array $target): string
    {
        $appUrl = null;
        if (function_exists('config')) {
            try {
                // app.url is never empty (the framework default is http://localhost),
                // so APP_URL is read from this package's config (null when unset)
                $appUrl = config('mcp.app_url');
            } catch (\Throwable $e) {
                $appUrl = null;
            }
        }

        return self::internalBaseUrl(
            $target,
            is_string($appUrl) ? $appUrl : null,
            $_SERVER['SERVER_PORT'] ?? null,
            [self::class, 'canConnect']
        ) . '/api/v2';
    }

    /**
     * Base URL (no trailing slash) DreamFactory is called back on: the target's
     * configured base URL, else $appUrl when $reachable accepts it (or no test is
     * given), else http://127.0.0.1[:$serverPort].
     *
     * @param (callable(string): bool)|null $reachable
     */
    public static function internalBaseUrl(
        array $target,
        ?string $appUrl,
        int|string|null $serverPort,
        ?callable $reachable = null
    ): string {
        $configured = $target['base_url'] ?? null;
        if (is_string($configured) && self::isHttpUrl($configured)) {
            return rtrim(trim($configured), '/');
        }
        if (is_string($appUrl) && self::isHttpUrl($appUrl)) {
            $appUrl = rtrim(trim($appUrl), '/');
            if ($reachable === null || $reachable($appUrl)) {
                return $appUrl;
            }
        }

        return self::loopbackBaseUrl($serverPort);
    }

    /**
     * True when this server can open a TCP connection to $url's host and port
     * (at most PROBE_TIMEOUT seconds). The result is reused for PROBE_TTL
     * seconds. When the test itself cannot run, the URL is used.
     */
    public static function canConnect(string $url): bool
    {
        try {
            $parts = parse_url($url);
            $host = (string) ($parts['host'] ?? '');
            $port = (int) ($parts['port'] ?? (strtolower((string) ($parts['scheme'] ?? '')) === 'https' ? 443 : 80));
            if ($host === '') {
                return true;
            }
            $key = strtolower($host) . ':' . $port;
            $now = time();
            if (isset(self::$probes[$key]) && self::$probes[$key][1] > $now - self::PROBE_TTL) {
                return self::$probes[$key][0];
            }
            $file = self::probeFile($key);
            if ($file && is_file($file) && ($at = @filemtime($file)) !== false && $at > $now - self::PROBE_TTL
                && in_array($v = @file_get_contents($file), ['0', '1'], true)) {
                self::$probes[$key] = [$v === '1', $at];

                return $v === '1';
            }
            if (self::$connector !== null) {
                $ok = (bool) (self::$connector)($host, $port, self::PROBE_TIMEOUT);
            } else {
                $fp = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $error, self::PROBE_TIMEOUT);
                $ok = is_resource($fp);
                if ($ok) {
                    fclose($fp);
                }
            }
            self::$probes[$key] = [$ok, $now];
            if ($file) {
                if (!$ok && class_exists(\Illuminate\Support\Facades\Log::class)) {
                    try {
                        \Illuminate\Support\Facades\Log::warning("MCP daemons call DreamFactory back on 127.0.0.1: APP_URL ($host:$port)"
                            . ' cannot be reached from this server. Set MCP_INTERNAL_BASE_URL to choose the address.');
                    } catch (\Throwable $e) {
                    }
                }
                $tmp = $file . '.' . bin2hex(random_bytes(3)) . '.tmp';
                if (@file_put_contents($tmp, $ok ? '1' : '0') !== false) {
                    @rename($tmp, $file) || @unlink($tmp);
                }
            }

            return $ok;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** File that shares a connection test result between processes, or null when storage is not available. */
    private static function probeFile(string $key): ?string
    {
        try {
            return function_exists('storage_path') ? storage_path('framework/mcp-callback-' . substr(sha1($key), 0, 12)) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Forgets connection test results kept in this process (tests). */
    public static function forgetProbes(): void
    {
        self::$probes = [];
    }

    /** http://127.0.0.1 on the given port of the local web server (no port suffix for 80 or unknown). */
    public static function loopbackBaseUrl(int|string|null $serverPort): string
    {
        $port = is_numeric($serverPort) ? (int) $serverPort : 0;

        return ($port > 0 && $port <= 65535 && $port !== 80) ? 'http://127.0.0.1:' . $port : 'http://127.0.0.1';
    }

    private static function isHttpUrl(string $url): bool
    {
        $parts = parse_url(trim($url));

        return is_array($parts)
            && !empty($parts['host'])
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true);
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        }

        return (bool) $value;
    }
}
