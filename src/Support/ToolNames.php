<?php

namespace DreamFactory\Core\McpServer\Support;

use DreamFactory\Core\McpServer\Enums\McpServiceTypes;
use Illuminate\Database\ConnectionInterface;

/**
 * Tool names an MCP service can answer to, for request statistics: a recorded
 * tools/call keeps its tool name only when it is one of these, so names sent
 * by clients that no daemon defines are recorded as unknown.
 *
 * The lists mirror the data daemon (daemon/src/services) and the
 * df-system-mcp-server daemon (src/tools/index.ts TOOL_NAMES); ToolNamesTest
 * checks them against the data daemon's sources. Named semantic tools are
 * generated from the semantic catalog and are not listed.
 */
final class ToolNames
{
    /** Registered once per endpoint (agent tools, cross-service tools, connector stubs, lazy facade). */
    public const GLOBAL_TOOLS = [
        'discover_services', 'request_access',
        'list_apis', 'all_get_tables', 'all_find_table', 'all_get_stored_procedures', 'all_get_stored_functions',
        'all_get_resources', 'all_list_files',
        'search', 'fetch',
        'search_tools', 'list_tools', 'describe_tool', 'call_tool', 'fetch_more',
    ];

    /** Database verbs: bare in the merged tool style, `<service>_<verb>` in the prefixed style. */
    public const DATABASE_VERBS = [
        'get_api_spec', 'get_semantics', 'get_data_model', 'get_tables', 'get_table_schema', 'get_table_data',
        'create_records', 'update_records', 'delete_records', 'get_table_fields', 'get_table_relationships',
        'get_stored_procedures', 'call_stored_procedure', 'get_stored_functions', 'call_stored_function',
        'get_database_resources', 'aggregate_data',
    ];

    /** File verbs: bare in the merged tool style, `<service>_<verb>` in the prefixed style. */
    public const FILE_VERBS = [
        'list_files', 'get_file', 'create_file', 'get_file_properties', 'create_folder', 'delete_file',
    ];

    /** df-system-mcp-server tools (system_mcp services). */
    public const SYSTEM_TOOLS = [
        'list_services', 'get_service', 'create_service', 'update_service', 'delete_service',
        'list_service_types', 'get_service_type_schema', 'get_environment',
        'list_roles', 'create_role', 'get_role', 'update_role',
        'list_apps', 'create_app', 'get_app',
        'list_admins', 'get_access_audit', 'call_system_api',
        'look_at_data', 'draft_access', 'make_live', 'try_access', 'undo',
    ];

    /**
     * Every tool name the MCP service with this id can define: built-in names (bare and prefixed with each
     * service's name, as the daemon prefixes them) and the service's custom tools. Read through $c, the request
     * statistics connection (with its time limits); empty without one, or for an unknown id.
     *
     * @return string[]
     */
    public static function forService(int $serviceId, ?ConnectionInterface $c = null): array
    {
        if ($c === null) {
            return [];
        }
        $service = $c->table('service')->where('id', $serviceId)->first(['id', 'name', 'type']);
        if (!$service) {
            return [];
        }
        if (McpServiceTypes::isSystem((string) $service->type)) {
            return self::SYSTEM_TOOLS;
        }

        $custom = $c->table('mcp_custom_tools')
            ->where('service_id', $serviceId)->whereNull('deleted_at')->pluck('name')->all();

        return self::dataTools($c->table('service')->pluck('name')->all(), $custom);
    }

    /**
     * @param string[] $serviceNames names of services a data endpoint may expose
     * @param string[] $customTools  the endpoint's custom tool names
     * @return string[]
     */
    public static function dataTools(array $serviceNames, array $customTools = []): array
    {
        $verbs = array_merge(self::DATABASE_VERBS, self::FILE_VERBS);
        $names = array_merge(self::GLOBAL_TOOLS, $verbs);
        foreach ($serviceNames as $serviceName) {
            $prefix = self::prefix((string)$serviceName);
            if ($prefix === '') {
                continue;
            }
            foreach ($verbs as $verb) {
                $names[] = $prefix . '_' . $verb;
            }
        }
        foreach ($customTools as $tool) {
            if (is_string($tool) && $tool !== '') {
                $names[] = $tool;
            }
        }

        return array_values(array_unique($names));
    }

    /** The daemon's tool prefix for a service name (sanitizeApiName in daemon/src/services/tool-utils.ts). */
    public static function prefix(string $serviceName): string
    {
        $p = preg_replace('/[^a-z0-9]/', '_', strtolower($serviceName));
        $p = preg_replace('/_+/', '_', (string)$p);

        return trim((string)$p, '_');
    }
}
