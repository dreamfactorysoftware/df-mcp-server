<?php

namespace DreamFactory\Core\McpServer\Client;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use DreamFactory\Core\McpServer\Support\FunctionTools;
use DreamFactory\Core\McpServer\Support\InternalKey;
use DreamFactory\Core\McpServer\Support\RequestStatistics;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * HTTP Client for communicating with MCP Daemon Server
 */
class McpDaemonClient
{
    private string $daemonUrl;
    private int $timeout;
    /** @var array<string, array{secret: string[], maps: string[]}>|null sent as _mcpSecretFields on POSTs */
    private ?array $secretFields = null;
    /** @var array{origin: string, interface: string}|null sent as _mcpPlace on POSTs */
    private ?array $place = null;

    public function __construct(?string $daemonUrl = null)
    {
        $this->daemonUrl = $daemonUrl ?? config('mcp.daemon.url', 'http://127.0.0.1:8006');
        // Upper bound on how long one PHP-FPM worker is held per proxied call.
        // The daemon caps each of its own REST sub-calls at 30s, so this only
        // matters for tools that chain many sub-calls.
        $this->timeout = (int) config('mcp.daemon.timeout', 300);
    }

    /**
     * Send a secret field manifest (see SecretFieldManifest) with every POST envelope, as
     * `_mcpSecretFields`. Only the System API MCP daemon reads it. GET/DELETE requests carry
     * their config in a header, so the manifest is never added there.
     */
    public function withSecretFields(array $manifest): self
    {
        $this->secretFields = $manifest;

        return $this;
    }

    /**
     * Send the address people reach this server at with every POST envelope, as `_mcpPlace`. The daemon calls the
     * server under an internal address, which is of no use in an answer.
     *
     * @param string $origin of the call that is running, for a server whose address nobody entered
     */
    public function withPlace(string $origin): self
    {
        $place = \DreamFactory\Core\System\Components\ServerPlace::class;
        $known = class_exists($place) ? $place::origin() : null;
        $this->place = [
            'origin' => $known ?? $origin,
            'interface' => ($known !== null && method_exists($place, 'page') ? $place::page('') : null) ?? $origin . '/dreamfactory/dist/#/',
        ];

        return $this;
    }

    /**
     * The trace id for the daemon. For a test made in the admin interface it carries the mark by which the server
     * knows the data calls of the tool as tests too; the request log has the id without it.
     */
    private static function traceId(): string
    {
        $trace = \DreamFactory\Core\Utility\TraceId::class;

        return method_exists($trace, 'forward') ? $trace::forward() : $trace::get();
    }

    /**
     * Whether a preview is for an agent: by its key, or, where only a role is known, whether an agent has that role.
     */
    public static function isForAgent(?int $appId, ?int $roleId): bool
    {
        $agent = \DreamFactory\Core\Agents\Models\Agent::class;
        try {
            return $appId !== null
                ? self::isAgentKey(\DreamFactory\Core\Models\App::getApiKeyByAppId($appId))
                : $roleId !== null && class_exists($agent) && $agent::whereRoleId($roleId)->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Whether this is the key of an agent: only agents are offered the tool request_access. */
    private static function isAgentKey(?string $apiKey): bool
    {
        $agent = \DreamFactory\Core\Agents\Models\Agent::class;
        try {
            return !empty($apiKey) && class_exists($agent) && $agent::whereApiKey($apiKey)->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The POST envelope sent to the daemon. */
    private function envelope(mixed $payload, array $config, array $availableServices): object
    {
        $envelope = (object) [
            '_mcpPayload' => $payload,
            '_mcpConfig' => FunctionTools::withAvailableTools($config),
            '_mcpAvailableServices' => $availableServices ?: [],
        ];
        if ($this->secretFields) {
            $envelope->_mcpSecretFields = $this->secretFields;
        }
        if ($this->place) {
            $envelope->_mcpPlace = $this->place;
        }

        return $envelope;
    }

    /**
     * Proxy request to daemon server
     *
     * @param array $authResult Auth result from McpStreamController with keys:
     *        auth_type ('oauth'|'api_key'), session_token (?string),
     *        api_key (?string), app_id (?int)
     * @param array $availableServices Pre-resolved list of available services (bypasses RBAC)
     */
    public function proxyRequest(Request $request, string $mcpService, array $config, string $baseUrl, array $authResult, array $availableServices = []): Response|JsonResponse|StreamedResponse
    {
        try {
            $client = new \GuzzleHttp\Client([
                'timeout' => $this->timeout,
            ]);

            $headers = [
                'X-Mcp-Base-Url' => $baseUrl,
                'Accept' => 'application/json, text/event-stream',
                // Platform trace id: the daemon re-attaches this to its DF REST
                // sub-calls so all rows of one MCP action join on one id.
                \DreamFactory\Core\Utility\TraceId::HEADER => self::traceId(),
            ];
            $headers += self::internalKeyHeader();
            $headers += self::clientNameHeader($authResult);
            // Request statistics: the daemon returns X-DreamFactory-Hop on its
            // callbacks to $baseUrl, so they are recorded as internal calls of
            // this MCP request. Added only when the server trusts $baseUrl.
            $mcpServiceId = $request->attributes->get('mcp_service_id');
            $headers += RequestStatistics::hopHeaders('mcp', $baseUrl, is_int($mcpServiceId) ? $mcpServiceId : 0);

            // Session token when present (OAuth, or API key + layered session
            // token). Absent for API-key-only auth — the daemon's DF REST
            // calls then run on the key alone, under the key app's role.
            $dfSessionToken = $authResult['session_token'] ?? null;
            if (!empty($dfSessionToken)) {
                $headers['X-DreamFactory-Session-Token'] = $dfSessionToken;
            }

            $clientApiKey = $authResult['api_key'] ?? null;
            if (!empty($clientApiKey)) {
                // API-key auth: forward the caller's own key so downstream DF
                // REST calls carry the same app/role identity that was gated.
                $headers['X-DreamFactory-API-Key'] = $clientApiKey;
                Log::debug('MCP using client-provided API key', ['auth_type' => $authResult['auth_type'] ?? null]);
            } else {
                // OAuth auth: pass the configured app's key (required for non-admin users)
                $appId = $config['app_id'] ?? null;
                Log::debug('MCP API Key lookup', ['app_id' => $appId, 'config_keys' => array_keys($config)]);
                if ($appId) {
                    $apiKey = \DreamFactory\Core\Models\App::getApiKeyByAppId($appId);
                    Log::debug('MCP API Key result', ['app_id' => $appId, 'api_key_found' => !empty($apiKey)]);
                    if ($apiKey) {
                        $headers['X-DreamFactory-API-Key'] = $apiKey;
                    }
                }
            }

            $config['caller_is_agent'] = self::isAgentKey($headers['X-DreamFactory-API-Key'] ?? null);

            // Copy relevant headers from original request
            foreach ($request->headers->all() as $key => $values) {
                $lowerKey = strtolower($key);
                if (in_array($lowerKey, ['content-type', 'mcp-session-id', 'last-event-id'])) {
                    $headers[$key] = $values[0] ?? '';
                }
            }

            // Build the request body: merge the original MCP JSON-RPC payload with
            // config metadata.  For POST initialisation requests the original body is
            // a JSON-RPC object; we wrap it so the daemon can extract both the MCP
            // payload and the DreamFactory-specific metadata from the body instead of
            // oversized HTTP headers (Node.js enforces a 16 KB total-header limit).
            $originalBody = $request->getContent();
            $body = $originalBody;

            // Only wrap the body for POST requests (MCP protocol init / tool calls).
            // GET/DELETE requests don't carry a JSON body.
            if ($request->method() === 'POST') {
                // Use json_decode WITHOUT assoc flag to preserve empty objects ({} vs [])
                // PHP's json_decode($str, true) converts {} to [] which breaks JSON-RPC schemas
                $mcpPayload = json_decode($originalBody);
                $body = json_encode($this->envelope($mcpPayload, $config, $availableServices));
                // Override Content-Type since we're wrapping the payload
                $headers['content-type'] = 'application/json';
            } else {
                // For non-POST requests, pass config via headers (these are smaller
                // requests like session resumption that don't carry disabled_tools).
                // The instructions are only for initialize, and too long for a header.
                $headers['X-Mcp-Config'] = json_encode(array_diff_key($config, ['instructions' => true]));
                // The role's rules are for tool calls, which are POSTs; a header has little room.
                $availableServices = array_map(static fn (array $s): array => array_diff_key($s, ['access' => true]), $availableServices);
                // Always send the list, including [] — an omitted header makes
                // the daemon fall back to GET /system/service and undo scoping.
                $headers['X-Mcp-Available-Services'] = json_encode(array_values($availableServices));
            }

            $daemonPath = "/mcp/{$mcpService}";
            $response = $client->request($request->method(), $this->daemonUrl . $daemonPath, [
                'headers' => $headers,
                'body' => $body,
                'expect' => false,
            ]);

            $status = $response->getStatusCode();
            $contentType = $response->getHeaderLine('Content-Type') ?: 'application/json';

            if (str_contains(strtolower($contentType), 'text/event-stream')) {
                return $this->streamSseResponse($response, $status, $contentType);
            }

            return $this->buildJsonResponse($response, $status, $contentType);

        } catch (\GuzzleHttp\Exception\ClientException $e) {
            $body = (string) $e->getResponse()?->getBody();
            Log::error('MCP daemon client error', [
                'mcpService' => $mcpService,
                'status' => $e->getResponse()?->getStatusCode(),
                'body' => $body,
            ]);

            return response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => [
                    'code' => -32000,
                    'message' => 'Client error from daemon',
                    'data' => $body ? json_decode($body, true) : null,
                ],
            ], $e->getResponse()?->getStatusCode() ?? 400);

        } catch (\GuzzleHttp\Exception\ConnectException $e) {
            // cURL 28 = the daemon accepted the request but did not finish
            // answering within the timeout. Not a "daemon down" condition.
            if (($e->getHandlerContext()['errno'] ?? null) === CURLE_OPERATION_TIMEOUTED) {
                Log::error('MCP daemon request timed out', [
                    'mcpService' => $mcpService,
                    'timeout' => $this->timeout,
                    'error' => $e->getMessage(),
                ]);

                return response()->json([
                    'jsonrpc' => '2.0',
                    'id' => null,
                    'error' => [
                        'code' => -32000,
                        'message' => "MCP daemon did not respond within {$this->timeout}s (backend busy or timed out)",
                    ],
                ], 504);
            }

            Log::error('Failed to connect to MCP daemon', [
                'daemonUrl' => $this->daemonUrl,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'error' => 'MCP daemon is not reachable at ' . $this->daemonUrl
                    . '. Start it (data daemon: scripts/start-daemon.sh; System API daemon:'
                    . ' scripts/start-system-daemon.sh or its container) or fix MCP_DAEMON_URL / MCP_SYSTEM_DAEMON_URL.',
            ], 503);

        } catch (\GuzzleHttp\Exception\ServerException $e) {
            $body = (string) $e->getResponse()?->getBody();
            Log::error('MCP daemon server error', [
                'mcpService' => $mcpService,
                'status' => $e->getResponse()?->getStatusCode(),
                'body' => $body,
            ]);

            return response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => [
                    'code' => -32000,
                    'message' => 'Daemon server error',
                    'data' => $body ? json_decode($body, true) : null,
                ],
            ], 500);

        } catch (\Throwable $e) {
            Log::error('MCP daemon proxy error', [
                'mcpService' => $mcpService,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => [
                    'code' => -32000,
                    'message' => 'Server error: ' . $e->getMessage(),
                ],
            ], 500);
        }
    }

    /**
     * Run a complete MCP exchange for a first-party caller that speaks bare
     * JSON-RPC with no session handshake of its own (e.g. df-ai-chat's
     * McpToolClient). The StreamableHTTP transport is session-stateful, so we
     * perform initialize + notifications/initialized and then the caller's
     * actual request under one throwaway session, returning the final
     * JSON-RPC response.
     *
     * ponytail: opens a fresh MCP session per call. Fine for chat's
     * list-then-call cadence; cache the session id per (service,dfSessionToken)
     * if a hot tool loop ever makes the two extra round-trips matter.
     *
     * @param array $jsonRpc The caller's JSON-RPC request (method/params/id).
     * @param int $mcpServiceId Id of the MCP service, bound into the internal-call header
     * @return array Decoded JSON-RPC response object from the daemon.
     */
    public function rpcStateless(
        string $mcpService,
        array $config,
        string $baseUrl,
        string $dfSessionToken,
        array $availableServices,
        array $jsonRpc,
        int $mcpServiceId = 0
    ): array {
        $client = new \GuzzleHttp\Client(['timeout' => $this->timeout]);
        $url = $this->daemonUrl . "/mcp/{$mcpService}";

        $headers = [
            'X-Mcp-Base-Url'               => $baseUrl,
            'X-DreamFactory-Session-Token' => $dfSessionToken,
            'Content-Type'                 => 'application/json',
            'Accept'                       => 'application/json, text/event-stream',
        ];
        $headers += self::internalKeyHeader();
        $headers[\DreamFactory\Core\Utility\TraceId::HEADER] = self::traceId();
        // Request statistics: keep the origin of the internal call that reached
        // this bridge (e.g. an AI chat turn), else label the callbacks as MCP.
        $headers += RequestStatistics::hopHeaders(RequestStatistics::currentOrigin() ?? 'mcp', $baseUrl, $mcpServiceId);
        $headers['X-Mcp-Client-Name'] = 'df-ai-chat';
        if ($appId = ($config['app_id'] ?? null)) {
            if ($apiKey = \DreamFactory\Core\Models\App::getApiKeyByAppId($appId)) {
                $headers['X-DreamFactory-API-Key'] = $apiKey;
            }
        }

        $config['caller_is_agent'] = self::isAgentKey($headers['X-DreamFactory-API-Key'] ?? null);

        // Standard MCP handshake: initialize -> notifications/initialized ->
        // the caller's real request, threading the minted session id.
        //
        // NOTE (blocked): the daemon's StreamableHTTP transport runs with
        // enableJsonResponse and tears the session down (transport.onclose ->
        // sessions.delete) right after each POST response, so the id captured
        // from initialize is already gone by the follow-up POST ("Server not
        // initialized"). Batching initialize with the call is also rejected
        // ("Only one initialization request is allowed"). This client is
        // therefore correct but cannot complete until the daemon keeps a
        // JSON-mode session alive across POSTs (short TTL) or exposes an
        // internal one-shot endpoint. See handoff.md.
        //
        // Empty params must serialize as {} not [], or the transport rejects
        // the message as invalid JSON-RPC.
        $jsonRpc = self::restoreEmptyJsonObjects($jsonRpc);

        $envelope = fn (array $payload) => json_encode($this->envelope($payload, $config, $availableServices));
        // $headers is captured by reference — the Mcp-Session-Id added after
        // initialize must be sent on the follow-up POSTs.
        $post = function (array $payload) use ($client, $url, &$headers, $envelope) {
            return $client->post($url, [
                'headers'     => $headers,
                'body'        => $envelope($payload),
                'expect'      => false,
                'http_errors' => false,
            ]);
        };

        $init = $post([
            'jsonrpc' => '2.0',
            'id'      => 'init',
            'method'  => 'initialize',
            'params'  => [
                'protocolVersion' => '2024-11-05',
                'capabilities'    => (object) [],
                'clientInfo'      => ['name' => 'df-ai-chat', 'version' => '1.0'],
            ],
        ]);
        $sessionId = $init->getHeaderLine('Mcp-Session-Id');
        if ($sessionId !== '') {
            $headers['Mcp-Session-Id'] = $sessionId;
        }

        $post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $resp = $post($jsonRpc);

        return $this->decodeDaemonBody((string) $resp->getBody());
    }

    /**
     * Who is calling, on every proxied request. The daemon's lazy facade
     * gives passthrough clients (codex, grok, hermes) the full catalog, but in
     * stateless mode it only ever sees clientInfo on the initialize request,
     * which is a different HTTP request from tools/list. Forward the name we
     * already know server-side: the OAuth client row's registered
     * client_name, or the app name for API-key auth.
     *
     * @return array<string, string>
     */
    public static function clientNameHeader(array $authResult): array
    {
        $name = null;
        $token = $authResult['token'] ?? null;
        if ($token instanceof \DreamFactory\Core\McpServer\Models\McpOAuthAccessToken) {
            $name = \DreamFactory\Core\McpServer\Utility\RequestLogger::resolveClientName($token);
        } elseif ($appId = ($authResult['app_id'] ?? null)) {
            $name = \DreamFactory\Core\Models\App::find($appId)?->name;
        }
        $value = self::clientHeaderValue($name);

        return $value === null ? [] : ['X-Mcp-Client-Name' => $value];
    }

    /**
     * Header-safe form of a client-supplied name: printable ASCII only (the
     * OAuth client registered it, so it is untrusted), capped at 128 chars.
     */
    public static function clientHeaderValue(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $clean = trim(substr((string) preg_replace('/[^\x20-\x7E]+/', '', $name), 0, 128));

        return $clean === '' ? null : $clean;
    }

    /**
     * Ask the data daemon what tools/list would advertise for this service
     * config + PHP-scoped backend catalog + client name, without opening an
     * MCP session (POST /mcp/catalog/preview). Carries the same _mcpConfig and
     * _mcpAvailableServices a proxied envelope would, but never an
     * _mcpPayload — nothing is executed and no audit row is written.
     *
     * @param array<string, mixed> $config
     * @param array<int, array<string, mixed>> $availableServices
     * @param array<string, mixed> $semantics approved catalog per database service, as the role sees it (semantic_catalog and semantic_tools)
     * @param bool $details each tool also with its argument schema and its size
     * @return array<string, mixed> the daemon's preview, or ['error' => string, 'status' => int]
     */
    public function catalogPreview(
        string $mcpService,
        array $config,
        array $availableServices,
        string $clientName,
        ?string $lazyMode = null,
        array $semantics = [],
        bool $details = false
    ): array {
        $body = [
            'serviceName'           => $mcpService,
            '_mcpConfig'            => FunctionTools::withAvailableTools($config) ?: (object) [],
            '_mcpAvailableServices' => array_values($availableServices),
            'clientName'            => $clientName,
        ];
        if ($lazyMode !== null) {
            $body['lazyMode'] = $lazyMode;
        }
        if ($semantics !== []) {
            $body['_mcpSemantics'] = $semantics;
        }
        if ($details) {
            $body['details'] = true;
        }

        try {
            $client = new \GuzzleHttp\Client(['timeout' => $this->timeout]);
            $response = $client->post($this->daemonUrl . '/mcp/catalog/preview', [
                'headers'     => ['Content-Type' => 'application/json'] + self::internalKeyHeader(),
                'body'        => json_encode($body),
                'expect'      => false,
                'http_errors' => false,
            ]);
        } catch (\GuzzleHttp\Exception\ConnectException $e) {
            Log::error('Failed to connect to MCP daemon for catalog preview', [
                'daemonUrl' => $this->daemonUrl,
                'error'     => $e->getMessage(),
            ]);

            return ['error' => 'MCP daemon is not reachable at ' . $this->daemonUrl, 'status' => 503];
        }

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);
        if ($status >= 400 || !is_array($decoded) || !isset($decoded['tools'])) {
            Log::error('MCP daemon catalog preview failed', ['mcpService' => $mcpService, 'status' => $status]);

            return [
                'error'  => 'MCP daemon catalog preview failed (HTTP ' . $status . ')'
                    . (is_array($decoded) && isset($decoded['error']) ? ': ' . json_encode($decoded['error']) : ''),
                'status' => 502,
            ];
        }

        return $details ? self::withSchemasAsSent($decoded, (string) $response->getBody()) : $decoded;
    }

    /**
     * The argument schemas as objects: an empty `properties` of a tool without
     * arguments stays `{}` in the answer and does not become a list.
     */
    public static function withSchemasAsSent(array $preview, string $json): array
    {
        $sent = json_decode($json);
        foreach (['tools', 'facade_tools'] as $list) {
            foreach ($preview[$list] ?? [] as $i => $tool) {
                if (isset($tool['inputSchema'])) {
                    $preview[$list][$i]['inputSchema'] = $sent->{$list}[$i]->inputSchema;
                }
            }
        }

        return $preview;
    }

    /**
     * Shared-secret header for the daemons, sent on every call. The data daemon
     * rejects /mcp/* without it (fail closed); df-system-mcp-server enforces it
     * when MCP_INTERNAL_KEY is set on its side.
     *
     * @return array<string, string>
     */
    private static function internalKeyHeader(): array
    {
        $key = self::internalKey();

        return $key !== '' ? ['X-Mcp-Internal-Key' => $key] : [];
    }

    /** MCP_INTERNAL_KEY, else the generated key in storage/framework (see Support\InternalKey). */
    public static function internalKey(): string
    {
        $key = InternalKey::resolve((string) config('mcp.daemon.internal_key'), self::internalKeyFile());
        if ($key === '') {
            Log::error('MCP internal key unavailable: MCP_INTERNAL_KEY is unset and ' . self::internalKeyFile()
                . ' could not be written. The MCP daemon will reject every call.');
        }

        return $key;
    }

    public static function internalKeyFile(): string
    {
        return (string) config('mcp.daemon.internal_key_file') ?: storage_path(InternalKey::FILE);
    }

    /**
     * Decode a daemon response body that is either a plain JSON-RPC object or
     * an SSE frame ("event: message\ndata: {...}"). Returns the last JSON-RPC
     * object found, or an empty array.
     */
    /**
     * json_decode(..., true) upstream (Mcp::handleRpcBridge) collapses empty
     * JSON objects to PHP empty arrays, which re-serialize as [] — rejected by
     * the daemon's JSON-RPC / zod validation. Restore {} where the MCP schema
     * requires an object: top-level `params`, and `params.arguments` for an
     * argument-less tools/call.
     */
    public static function restoreEmptyJsonObjects(array $jsonRpc): array
    {
        if (($jsonRpc['params'] ?? null) === []) {
            $jsonRpc['params'] = (object) [];
        }
        if (is_array($jsonRpc['params'] ?? null) && (($jsonRpc['params']['arguments'] ?? null) === [])) {
            $jsonRpc['params']['arguments'] = (object) [];
        }

        return $jsonRpc;
    }

    private function decodeDaemonBody(string $body): array
    {
        $trimmed = ltrim($body);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $decoded = json_decode($trimmed, true);
            return is_array($decoded) ? $decoded : [];
        }

        $result = [];
        foreach (preg_split('/\r?\n/', $body) as $line) {
            if (str_starts_with($line, 'data:')) {
                $decoded = json_decode(trim(substr($line, 5)), true);
                if (is_array($decoded)) {
                    $result = $decoded;
                }
            }
        }
        return $result;
    }

    private function streamSseResponse($response, int $status, string $contentType)
    {
        $headers = [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ];

        // Copy headers from daemon response
        foreach ($response->getHeaders() as $name => $values) {
            if (strtolower($name) === 'content-type') {
                continue;
            }
            $headers[$name] = implode(', ', $values);
        }

        // Do NOT call ignore_user_abort(true) — we want PHP to detect when the
        // client disconnects so the worker is freed immediately.
        if (function_exists('set_time_limit')) {
            @set_time_limit(300); // Hard cap: 5 minutes max for any SSE stream
        }

        return response()->stream(function () use ($response) {
            $body = $response->getBody();
            while (!$body->eof()) {
                // Check if the client has disconnected — frees the PHP-FPM worker
                // instead of holding it until the daemon closes the connection.
                if (connection_aborted()) {
                    break;
                }
                echo $body->read(8192);
                if (function_exists('ob_flush')) @ob_flush();
                if (function_exists('flush')) @flush();
            }
        }, $status, $headers);
    }

    private function buildJsonResponse($response, int $status, string $contentType)
    {
        $body = (string) $response->getBody();
        $resp = response($body, $status)
            ->header('Content-Type', $contentType);

        // Copy headers from daemon response
        foreach ($response->getHeaders() as $name => $values) {
            if (strtolower($name) === 'content-type') {
                continue;
            }
            $resp->header($name, implode(', ', $values));
        }

        return $resp;
    }
}
