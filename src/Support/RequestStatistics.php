<?php

namespace DreamFactory\Core\McpServer\Support;

use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\StatContext;

/**
 * Request statistics hooks for MCP requests (df-core DreamFactory\Core\Statistics).
 *
 * Every call checks that the df-core class it uses exists, so this package keeps working with a df-core that has
 * no request statistics, and never throws: statistics must not change how an MCP request is answered.
 */
final class RequestStatistics
{
    /** Longest tool name kept from a request body; longer names cannot be tool names the daemon defines. */
    private const MAX_TOOL = 128;

    /**
     * Notes the MCP method, tool, number of tool calls and outcome of this request.
     *
     * @param string $outcome ok | error | denied | unknown
     */
    public static function mcp(
        string $serviceName,
        ?int $serviceId,
        string $serviceType,
        ?string $method,
        ?string $tool,
        string $outcome,
        int $units
    ): void {
        try {
            if (class_exists(StatContext::class)) {
                StatContext::mcp($serviceName, $serviceId, $serviceType, $method, $tool, $outcome, $units);
            }
        } catch (\Throwable $e) {
        }
    }

    /** Marks this request as having reached its service (the daemon is about to be called). */
    public static function reached(): void
    {
        try {
            if (class_exists(StatContext::class)) {
                StatContext::reached();
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * Headers for a daemon request whose DreamFactory callbacks go to $baseUrl: the trace id and, when df-core
     * trusts $baseUrl's origin, the internal-call header. Empty without request statistics in df-core.
     *
     * @return array<string, string>
     */
    public static function hopHeaders(string $origin, string $baseUrl, int $serviceId = 0): array
    {
        try {
            if (class_exists(InternalHop::class)) {
                return InternalHop::headersFor($origin, $baseUrl, $serviceId);
            }
        } catch (\Throwable $e) {
        }

        return [];
    }

    /** Origin of a valid internal-call header on this request (e.g. `chat` for an AI chat tool call), or null. */
    public static function currentOrigin(): ?string
    {
        try {
            if (class_exists(InternalHop::class)) {
                return InternalHop::current();
            }
        } catch (\Throwable $e) {
        }

        return null;
    }

    /** Lets request statistics check recorded tool names against the tools an MCP service defines. */
    public static function registerToolResolver(): void
    {
        try {
            if (class_exists(Names::class) && method_exists(Names::class, 'registerToolResolver')) {
                // lookups go through the statistics connection df-core passes in (none: names stay unknown)
                Names::registerToolResolver(static fn (int $serviceId, $c = null): array => ToolNames::forService(
                    $serviceId,
                    $c instanceof \Illuminate\Database\ConnectionInterface ? $c : null
                ));
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * JSON-RPC method, first tool name and number of tools/call messages of an MCP request body (a single
     * message or a batch). Units is the number of tools/call messages, at least 1.
     *
     * @return array{0: ?string, 1: ?string, 2: int} [method, tool, units]
     */
    public static function describe(string $body): array
    {
        if ($body === '') {
            return [null, null, 1];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return ['(invalid)', null, 1];
        }
        $messages = array_is_list($decoded) ? $decoded : [$decoded];
        $method = null;
        $tool = null;
        $calls = 0;
        foreach ($messages as $m) {
            if (!is_array($m) || !isset($m['method']) || !is_string($m['method'])) {
                continue;
            }
            $method ??= $m['method'];
            if ($m['method'] === 'tools/call') {
                $calls++;
                if ($tool === null && isset($m['params']['name']) && is_string($m['params']['name'])) {
                    $tool = substr($m['params']['name'], 0, self::MAX_TOOL);
                }
            }
        }
        if ($calls > 0) {
            $method = 'tools/call';
        }

        return [$method ?? '(invalid)', $tool, max(1, $calls)];
    }

    /**
     * Outcome of an MCP request from the audit status (success | error | denied) and the daemon ledger. Failed
     * tool calls answer with HTTP 200, so when the ledger carries rpc_errors / tool_errors they decide.
     */
    public static function outcome(string $status, ?array $ledger = null): string
    {
        if ($status === 'denied') {
            return 'denied';
        }
        if ($status === 'error') {
            return 'error';
        }
        if ($status !== 'success') {
            return 'unknown';
        }
        if (is_array($ledger) && (array_key_exists('rpc_errors', $ledger) || array_key_exists('tool_errors', $ledger))) {
            return ((int)($ledger['rpc_errors'] ?? 0) + (int)($ledger['tool_errors'] ?? 0)) > 0 ? 'error' : 'ok';
        }

        return 'ok';
    }
}
