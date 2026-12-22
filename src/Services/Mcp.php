<?php

namespace DreamFactory\Core\McpServer\Services;

use DreamFactory\Core\Enums\ApiOptions;
use DreamFactory\Core\McpServer\Client\McpDaemonClient;
use DreamFactory\Core\McpServer\Enums\McpServiceTypes;
use DreamFactory\Core\McpServer\Support\DaemonTarget;
use DreamFactory\Core\McpServer\Support\SecretFieldManifest;
use DreamFactory\Core\McpServer\Utility\AvailableServices;
use DreamFactory\Core\Services\BaseRestService;
use DreamFactory\Core\Utility\ResourcesWrapper;
use Illuminate\Support\Str;

class Mcp extends BaseRestService
{
    protected function getMcpEndpoint(): string
    {
        return url('/mcp/' . $this->name);
    }

    protected function handleGET()
    {
        if ($this->request->getParameterAsBool(ApiOptions::AS_ACCESS_LIST)) {
            return ResourcesWrapper::wrapResources($this->getAccessList());
        }

        return [
            'service_id' => $this->id,
            'mcp_endpoint' => $this->getMcpEndpoint(),
        ];
    }

    protected function handlePOST()
    {
        // First-party internal callers (e.g. df-ai-chat) reach the MCP
        // protocol here at POST /api/v2/{service}/rpc, authenticating with a
        // DreamFactory session token + API key rather than the external OAuth
        // Bearer flow. DF's RBAC pipeline has already authenticated this
        // request, so the caller's role — mapped from their LDAP/Entra group
        // at login — is live in the session and governs every downstream
        // tool call the daemon makes on their behalf.
        if ($this->resource === 'rpc') {
            return $this->handleRpcBridge();
        }

        return [
            'ok' => true,
            'message' => 'MCP server configuration updated successfully',
            'server' => [
                'mcp_endpoint' => $this->getMcpEndpoint(),
            ],
        ];
    }

    /**
     * Bridge a JSON-RPC MCP request from a session-authenticated first-party
     * caller to the MCP daemon, reusing the exact proxy the OAuth path uses.
     * The only difference from {@see McpStreamController::processMcpRequest}
     * is the front-door auth: here the DF pipeline has already established the
     * session, so the caller's role scopes the tool surface and the daemon's
     * data calls run under that role (region filters, verb masks, and all).
     */
    protected function handleRpcBridge()
    {
        $request = request();

        $dfSessionToken = (string) ($request->header('X-DreamFactory-Session-Token') ?? '');
        if ($dfSessionToken === '') {
            return response()->json([
                'jsonrpc' => '2.0',
                'id'      => null,
                'error'   => ['code' => -32001, 'message' => 'Unauthorized: DreamFactory session required'],
            ], 401);
        }

        $target = DaemonTarget::forServiceType($this->getType());
        if (!$target['enabled']) {
            return response()->json([
                'jsonrpc' => '2.0',
                'id'      => null,
                'error'   => ['code' => -32000, 'message' => $target['disabled_message']],
            ], 503);
        }

        $config = $this->getConfig();

        // Resolve accessible services server-side (role-filtered, then scoped
        // to this MCP service when configured) so the daemon never has to call
        // GET /system/service — which a least-privilege role legitimately can't
        // reach. SystemMcp overrides the hook with [] — the system daemon never
        // auto-mounts DB/file services.
        $availableServices = $this->resolveAvailableServices();

        $baseUrl = DaemonTarget::apiBaseUrl($target);

        $jsonRpc = json_decode((string) $request->getContent(), true);
        if (!is_array($jsonRpc)) {
            return response()->json([
                'jsonrpc' => '2.0',
                'id'      => null,
                'error'   => ['code' => -32700, 'message' => 'Parse error: body is not valid JSON-RPC'],
            ], 400);
        }

        // The caller (df-ai-chat) speaks bare JSON-RPC with no session
        // handshake, so run the full initialize/initialized/call exchange
        // against the session-stateful daemon and return the final response.
        $startNs = hrtime(true);
        try {
            $result = $this->daemonClient()->rpcStateless(
                $this->name,
                is_array($config) ? $config : [],
                $baseUrl,
                $dfSessionToken,
                $availableServices,
                $jsonRpc,
                (int) $this->id,
            );
        } catch (\Throwable $e) {
            // no audit row (as before); request statistics note the failed call, and the error is thrown as it is
            try {
                \DreamFactory\Core\McpServer\Utility\RequestLogger::noteOnly((string) $this->name, $request, 'error');
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }

        // First-party calls get the same audit row as OAuth clients — the
        // session-authed bridge must not be an invisible path in the ledger.
        try {
            // A tool call that fails comes back as a result with isError set.
            $toolError = !empty($result['result']['isError']);
            $status = $toolError || array_key_exists('error', $result) ? 'error' : 'success';
            $bytesOut = strlen((string) json_encode($result));
            // request statistics count JSON-RPC errors and tool results flagged isError as failed, as the audit status does
            \DreamFactory\Core\McpServer\Utility\RequestLogger::log(
                $this->name, $request, null, $startNs, $bytesOut, $status,
                $toolError ? 'Tool returned an error result' : null,
                statisticsStatus: self::rpcResultFailed($result) ? 'error' : $status,
            );
        } catch (\Throwable $ignored) {
            /* audit logging must never break the response */
        }

        // Return the decoded JSON-RPC object directly — DreamFactory serializes
        // the array as the JSON body. Returning a Laravel Response here would
        // get double-wrapped into a raw HTTP dump.
        return $result;
    }

    /**
     * For request statistics, a bridged JSON-RPC response failed when it is a
     * JSON-RPC error or a tool result flagged isError (tool failures are not
     * JSON-RPC errors). The audit row keeps its own status.
     */
    public static function rpcResultFailed(mixed $result): bool
    {
        if (!is_array($result)) {
            return false;
        }
        if (array_key_exists('error', $result)) {
            return true;
        }

        return is_array($result['result'] ?? null) && ($result['result']['isError'] ?? false) === true;
    }

    /**
     * Daemon client bound to the daemon that serves this service's type
     * (data daemon for `mcp`, df-system-mcp-server for `system_mcp`). The system daemon
     * also gets the secret field manifest it masks service configs with.
     */
    protected function daemonClient(): McpDaemonClient
    {
        $target = DaemonTarget::forServiceType($this->getType());
        $client = new McpDaemonClient($target['url']);
        if (McpServiceTypes::isSystem($target['type'])) {
            $client->withSecretFields(SecretFieldManifest::cached());
        }

        return $client;
    }

    /**
     * Role-filtered DB + file service list the daemon auto-exposes as tools,
     * scoped to this MCP service's Exposed Services selection when configured
     * (see AvailableServices — the same helper the OAuth stream path uses).
     * SystemMcp overrides this with [] — the system daemon serves the System
     * API itself and never auto-mounts DB/file services.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function resolveAvailableServices(): array
    {
        $config = $this->getConfig();

        return AvailableServices::resolve($this->name, is_array($config) ? $config : []);
    }

    /**
     * {@inheritdoc}
     */
    protected function getApiDocPaths(): array
    {
        $studly = Str::studly($this->name ?? 'mcp');

        return [
            '/' => [
                'get' => [
                    'summary' => 'Retrieve MCP service configuration',
                    'description' => sprintf(
                        'Returns the MCP endpoint (%s) clients should use.',
                        $this->getMcpEndpoint()
                    ),
                    'operationId' => 'get' . $studly . 'McpService',
                    'responses' => [
                        '200' => [
                            '$ref' => '#/components/responses/McpServiceInfoResponse',
                        ],
                    ],
                ],
                'post' => [
                    'summary' => 'Refresh MCP configuration',
                    'description' => 'Validates the stored configuration and returns the MCP endpoint metadata.',
                    'operationId' => 'sync' . $studly . 'McpService',
                    'requestBody' => [
                        '$ref' => '#/components/requestBodies/McpConfigRequest',
                    ],
                    'responses' => [
                        '200' => [
                            '$ref' => '#/components/responses/McpConfigUpdateResponse',
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    protected function getApiDocRequests(): array
    {
        return [
            'McpConfigRequest' => [
                'description' => 'Optional payload for updating/validating MCP configuration',
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/McpConfigRequest'],
                    ],
                ],
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    protected function getApiDocResponses(): array
    {
        return [
            'McpServiceInfoResponse' => [
                'description' => 'MCP service configuration details',
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/McpServiceInfo'],
                    ],
                ],
            ],
            'McpConfigUpdateResponse' => [
                'description' => 'MCP configuration update confirmation',
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/McpConfigUpdateResult'],
                    ],
                ],
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    protected function getApiDocSchemas(): array
    {
        $endpoint = $this->getMcpEndpoint();

        return [
            'McpServiceInfo' => [
                'type' => 'object',
                'description' => 'MCP service configuration returned by GET request.',
                'properties' => [
                    'service_id' => [
                        'type' => 'integer',
                        'format' => 'int32',
                        'description' => 'Internal DreamFactory service identifier.',
                    ],
                    'mcp_endpoint' => [
                        'type' => 'string',
                        'description' => 'Fully-qualified MCP endpoint URL clients should call.',
                        'example' => $endpoint,
                    ],
                ],
                'required' => ['service_id', 'mcp_endpoint'],
            ],
            'McpConfigUpdateResult' => [
                'type' => 'object',
                'description' => 'Result of MCP configuration update via POST request.',
                'properties' => [
                    'ok' => [
                        'type' => 'boolean',
                        'description' => 'Indicates whether the MCP configuration update succeeded.',
                    ],
                    'message' => [
                        'type' => 'string',
                        'description' => 'Human readable summary of the operation result.',
                    ],
                    'server' => [
                        '$ref' => '#/components/schemas/McpServerInfo',
                    ],
                ],
                'required' => ['ok', 'message', 'server'],
            ],
            'McpServerInfo' => [
                'type' => 'object',
                'description' => 'MCP server endpoint information.',
                'properties' => [
                    'mcp_endpoint' => [
                        'type' => 'string',
                        'description' => 'MCP endpoint URL for this service.',
                        'example' => $endpoint,
                    ],
                ],
                'required' => ['mcp_endpoint'],
            ],
            'McpConfigRequest' => [
                'type' => 'object',
                'description' => 'Optional payload for validating MCP configuration.',
                'properties' => [],
            ],
        ];
    }
}
