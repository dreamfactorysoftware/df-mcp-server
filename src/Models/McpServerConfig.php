<?php

namespace DreamFactory\Core\McpServer\Models;

use DreamFactory\Core\Enums\ServiceTypeGroups;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\McpServer\Support\FunctionTools;
use DreamFactory\Core\McpServer\Utility\AvailableServices;
use DreamFactory\Core\Models\BaseServiceConfigModel;
use DreamFactory\Core\Models\Service;
use Illuminate\Database\Eloquent\SoftDeletes;

class McpServerConfig extends BaseServiceConfigModel
{
    use SoftDeletes;

    protected $table = 'mcp_server_config';

    protected $fillable = [
        'service_id',
        'app_id',
        'oauth_client_id',
        'oauth_client_secret',
        'redirect_uris',
        'custom_login_url',
        'auto_oauth_service',
        'allow_api_key_auth',
        'require_role_access',
        'sign_in_role_choice',
        'disabled_tools',
        'lazy_mode',
        'exposed_services',
        'scope_tools',
        'tool_style',
        'allow_writes',
        'semantic_tools',
        'semantic_catalog',
        'compact_results',
        'drafts_only',
        'instructions',
        'standard_instructions',
        'data_notice',
    ];

    /** Encrypted at rest, masked in API responses (same as OAuthConfig::client_secret). */
    protected $encrypted = ['oauth_client_secret'];

    protected $protected = ['oauth_client_secret'];

    protected $casts = [
        'service_id' => 'integer',
        'app_id' => 'integer',
        'allow_api_key_auth' => 'boolean',
        'require_role_access' => 'boolean',
        'sign_in_role_choice' => 'boolean',
        'disabled_tools' => 'array',
        'exposed_services' => 'array',
        'scope_tools' => 'boolean',
        'allow_writes' => 'boolean',
        'semantic_tools' => 'boolean',
        'semantic_catalog' => 'boolean',
        'compact_results' => 'boolean',
        'drafts_only' => 'boolean',
        'standard_instructions' => 'boolean',
        'data_notice' => 'boolean',
        'redirect_uris' => 'array',
    ];

    /**
     * Fields to exclude from config schema (UI) but include in getConfig()
     */
    protected static $schemaHiddenFields = [
        'app_id',
        'disabled_tools',
        'custom_tools',
        // Tri-state (true / false / inherit MCP_SCOPE_TOOLS). A boolean
        // checkbox cannot represent "unset", so this stays API-only. Admins
        // pick backends via Exposed Services.
        'scope_tools',
        // Drafts are what the System API MCP server makes.
        'drafts_only',
    ];

    /**
     * Override to include custom tools from the mcp_custom_tools table.
     */
    public static function getConfig($id, $local_config = null, $protect = true)
    {
        $config = parent::getConfig($id, $local_config, $protect);

        try {
            $config['custom_tools'] = McpCustomTool::getAllForService($id);
        } catch (\Exception $e) {
            // Table may not exist yet if migration hasn't run
            $config['custom_tools'] = [];
        }

        // Read-only view of the redirect URIs clients registered for themselves
        // via dynamic client registration. These live on the OAuth client row,
        // not this config, so without surfacing them here an admin sees only
        // part of the allowlist actually enforced at /authorize.
        $config['registered_redirect_uris'] = self::getRegisteredRedirectUris(
            $config['oauth_client_id'] ?? null,
            self::normalizeRedirectUris($config['redirect_uris'] ?? null)
        );

        return $config;
    }

    /**
     * Redirect URIs registered against this service's OAuth client, minus any
     * the admin already manages through the redirect_uris config field.
     */
    protected static function getRegisteredRedirectUris(?string $clientId, array $configuredUris = []): array
    {
        if (empty($clientId)) {
            return [];
        }

        try {
            $client = McpOAuthClient::findByClientId($clientId);
        } catch (\Throwable $e) {
            // Table may not exist yet if migration hasn't run
            return [];
        }

        if (!$client) {
            return [];
        }

        // register() merges the configured URIs into the client row, so subtract
        // them here — otherwise every admin-managed URI is listed twice in the UI,
        // once as editable and once as read-only.
        return array_values(array_diff(
            self::normalizeRedirectUris($client->redirect_uris),
            $configuredUris
        ));
    }

    /**
     * Override to handle custom_tools sync on save.
     *
     * On initial service create, $id is null here (the service has not been
     * inserted yet). The sync runs from storeConfig() below, which fires
     * after the service row is created with a real id.
     */
    public static function setConfig($id, $config, $local_config = null)
    {
        $customTools = $config['custom_tools'] ?? null;
        FunctionTools::checkAvailable($customTools);
        unset($config['custom_tools']);

        // Read-only projection of the OAuth client row — never written back.
        unset($config['registered_redirect_uris']);
        $config = static::normalizeConfig($config);

        parent::setConfig($id, $config, $local_config);
        static::warnIfEmptyExposed($id, $config);

        if ($id && is_array($customTools)) {
            self::syncCustomTools((int) $id, $customTools);
        }
    }

    /**
     * Override to sync custom_tools when a new service's config is stored
     * for the first time (post-insert, when the service id is known).
     */
    public static function storeConfig($id, $config)
    {
        $customTools = $config['custom_tools'] ?? null;
        unset($config['custom_tools']);

        // Read-only projection of the OAuth client row — never written back.
        unset($config['registered_redirect_uris']);
        $config = static::normalizeConfig($config);

        parent::storeConfig($id, $config);
        static::warnIfEmptyExposed($id, $config);

        if ($id && is_array($customTools)) {
            self::syncCustomTools((int) $id, $customTools);
        }
    }

    /** Allowed values for the picklist settings; anything else is rejected on save. */
    public const PICKLISTS = [
        'tool_style' => ['merged', 'prefixed'],
        'lazy_mode'  => ['auto', 'on', 'off'],
    ];

    /** Characters of the administrator's own text for AI clients. */
    public const MAX_INSTRUCTIONS = 10000;

    /**
     * Validate picklists and store exposed_services as names. The daemon and
     * the rename/delete sync match on names, so an API caller passing service
     * ids used to save a list that exposed nothing.
     */
    protected static function normalizeConfig(array $config): array
    {
        foreach (self::PICKLISTS as $key => $allowed) {
            if (isset($config[$key]) && $config[$key] !== '' && !in_array($config[$key], $allowed, true)) {
                throw new BadRequestException("Invalid $key '{$config[$key]}'. Allowed: " . implode(', ', $allowed) . '.');
            }
        }

        if (isset($config['instructions'])) {
            $config['instructions'] = self::ownInstructions($config['instructions']);
        }

        if (!empty($config['exposed_services']) && is_array($config['exposed_services'])) {
            $ids = array_filter($config['exposed_services'], fn ($v) => is_int($v) || ctype_digit((string) $v));
            if ($ids) {
                $names = Service::whereIn('id', array_map('intval', $ids))->pluck('name', 'id');
                $config['exposed_services'] = array_values(array_unique(array_map(function ($v) use ($names) {
                    if (!(is_int($v) || ctype_digit((string) $v))) {
                        return $v;
                    }
                    if (!isset($names[(int) $v])) {
                        throw new BadRequestException("Exposed service id $v does not exist.");
                    }
                    return $names[(int) $v];
                }, $config['exposed_services'])));
            }
        }

        return $config;
    }

    /**
     * The own text as it is stored and sent: without white space around it, null when nothing is left.
     *
     * @throws BadRequestException
     */
    public static function ownInstructions(mixed $value): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw new BadRequestException('The instructions have to be a text.');
        }
        $text = trim((string) $value);
        $length = mb_strlen($text);
        if ($length > self::MAX_INSTRUCTIONS) {
            throw new BadRequestException(sprintf(
                'The instructions can have at most %s characters. These have %s.',
                number_format(self::MAX_INSTRUCTIONS),
                number_format($length)
            ));
        }

        return $text === '' ? null : $text;
    }

    /**
     * Empty Exposed Services means no auto-generated DB/file tools. Log it so
     * an admin who saved without picking backends can find the cause in logs.
     * Custom-tools-only MCP services are valid — this is not a validation error.
     *
     * Judges the RESULTING stored config, not the request payload: df-core
     * merges partial writes (firstOrNew + fill), so a save that simply omits
     * exposed_services keeps the stored names and must not warn. Only the
     * genuinely-empty outcome warns — stored list empty/null AND scoping
     * actually applies (an explicit scope_tools=false still serves the legacy
     * instance-wide catalog, so nothing is lost there).
     *
     * Overridable (static:: dispatch): SystemMcpServerConfig no-ops it, since
     * the system daemon has no DB/file tool catalog at all.
     */
    protected static function warnIfEmptyExposed($id, array $config): void
    {
        try {
            // Payload values back the pre-insert validation pass ($id null),
            // where nothing has been stored yet.
            $exposed = $config['exposed_services'] ?? null;
            $scopeTools = $config['scope_tools'] ?? null;

            if ($id && ($stored = static::whereServiceId($id)->first())) {
                // parent::setConfig/storeConfig already saved: the row is the
                // resulting state, whatever the payload carried or omitted.
                $exposed = $stored->exposed_services;
                $scopeTools = $stored->scope_tools;
            }

            if (AvailableServices::names($exposed) !== []) {
                return;
            }

            $scopeByDefault = filter_var(config('mcp.scope_tools', true), FILTER_VALIDATE_BOOLEAN);
            if (!AvailableServices::scopingApplies($exposed, $scopeTools, $scopeByDefault)) {
                return;
            }

            \Log::warning('MCP service has no Exposed Services selected; tools/list will not include database or file tools', [
                'service_id' => $id,
            ]);
        } catch (\Throwable $e) {
            // A log-time convenience must never break config saves (e.g.
            // table missing mid-migration).
        }
    }

    private static function syncCustomTools(int $serviceId, array $customTools): void
    {
        try {
            McpCustomTool::syncToolsForService($serviceId, $customTools);
        } catch (\Throwable $e) {
            \Log::error('Failed to sync MCP custom tools', [
                'service_id' => $serviceId,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * Override to exclude schemaHiddenFields from UI
     */
    public static function getConfigSchema()
    {
        $schema = parent::getConfigSchema();

        if ($schema) {
            $schema = array_filter($schema, function ($field) {
                return !in_array($field['name'] ?? '', static::$schemaHiddenFields);
            });
            $schema = array_values($schema); // Re-index array
        }

        return $schema;
    }

    /**
     * @param array $schema
     */
    protected static function prepareConfigSchemaField(array &$schema)
    {
        parent::prepareConfigSchemaField($schema);

        switch ($schema['name']) {
            case 'oauth_client_id':
                $schema['label'] = 'OAuth Client ID';
                $schema['description'] = 'Auto-generated public identifier this MCP service registers itself with. External MCP clients (Claude Desktop, Cursor) discover it via the OAuth metadata endpoint — you normally don\'t edit this. Regenerate if it leaks.';
                $schema['default'] = self::generateOAuthClientId();
                break;
            case 'oauth_client_secret':
                $schema['label'] = 'OAuth Client Secret';
                $schema['description'] = 'Auto-generated secret paired with the Client ID. Treat like a password — never commit to source control. Regenerate to invalidate all currently-issued tokens.';
                $schema['default'] = self::generateOAuthClientSecret();
                break;
            case 'redirect_uris':
                $schema['label'] = 'Allowed Redirect URIs';
                $schema['description'] = 'OAuth callback URLs permitted for this service, one per line. Clients that support dynamic registration (Claude) add their own automatically and do not need an entry here. Add one for any client that does not — e.g. Mistral Vibe uses https://callback.mistral.ai/v1/integrations_auth/oauth2_callback. Leave empty to let the first client that connects register its own callback.';
                $schema['type'] = 'array';
                $schema['items'] = 'string';
                $schema['default'] = [];
                break;
            case 'custom_login_url':
                $schema['label'] = 'Custom Login URL';
                $schema['description'] = 'Optional. Send users to your own branded login page during the MCP OAuth flow instead of DreamFactory\'s default. The page must call DF\'s session-create endpoint and post back; HTTPS required (localhost is exempt for dev).';
                $schema['type'] = 'text';
                break;
            case 'tool_style':
                $schema['label'] = 'Database Tool Style';
                $schema['description'] = 'How database tools are exposed. Merged (default for new services): each verb is registered once and takes a "service" argument naming the database; endpoints exposing a single database omit the argument entirely. Prefixed (legacy): every verb is emitted once per database, so five databases produce five near-identical copies of all 16 tools, which bloats client context and confuses tool selection. Merged cuts catalog size and token cost roughly in proportion to the number of databases; switching an existing service to it renames its tools, so client configs that call prefixed names must be updated. Existing services keep Prefixed until you switch them here.';
                $schema['type'] = 'picklist';
                $schema['default'] = 'merged';
                $schema['values'] = [
                    ['label' => 'Merged with a service argument (default)', 'name' => 'merged'],
                    ['label' => 'Prefixed per service (legacy)', 'name' => 'prefixed'],
                ];
                break;
            case 'lazy_mode':
                $schema['label'] = 'Lazy Tool Loading';
                $schema['description'] = 'Hide the full tool catalog behind search_tools / describe_tool / call_tool / fetch_more so AI clients spend far fewer tokens per turn. Auto: only when the catalog is large (over ~8k tokens). On: always. Off: advertise every tool (legacy). Clients that defer schemas themselves (Codex, Grok, Hermes) always get the full catalog.';
                $schema['type'] = 'picklist';
                $schema['default'] = 'auto';
                $schema['values'] = [
                    ['label' => 'Auto (large catalogs only)', 'name' => 'auto'],
                    ['label' => 'On', 'name' => 'on'],
                    ['label' => 'Off', 'name' => 'off'],
                ];
                break;
            case 'auto_oauth_service':
                $schema['label'] = 'Auto OAuth Service';
                $schema['description'] = 'Optional. Name of a DF OAuth service (e.g. "google", "okta"). When set, MCP clients skip the login page entirely and go straight to that provider. Takes precedence over Custom Login URL. Use this for SSO-only environments.';
                $schema['type'] = 'text';
                break;
            case 'exposed_services':
                $schema['type'] = 'multi_picklist';
                $schema['label'] = 'Exposed Services';
                $schema['legend'] = 'Database and file services this MCP endpoint exposes as tools';
                $schema['description'] = 'Pick at least one database or file service or this MCP endpoint will not expose table/file tools (custom tools, search, and fetch still register). Empty always means none — it does not fall back to every service on the instance.';
                $schema['values'] = self::backendServiceChoices();
                break;
            case 'require_role_access':
                $schema['label'] = 'Require Role Access';
                $schema['description'] = 'When on, a user or API key can only connect to this MCP server if its role has been granted access to this service (Roles > Access). Their role still decides which of the exposed APIs they can use once connected. When off, anyone who can log in to DreamFactory can connect and sees whatever their role already allows. Existing servers keep this off after upgrade; new servers start with it on.';
                $schema['type'] = 'boolean';
                $schema['default'] = true;
                break;
            case 'sign_in_role_choice':
                $schema['label'] = 'Administrators Choose a Role';
                $schema['description'] = 'Off (default): an administrator who signs in from an AI client connects with everything they may do themselves. On: after signing in they are asked whether the client gets one of the roles with access to this server, or all of their own rights. A role is offered with each active key that carries it; calls then run on that key, and the request log keeps the name of the administrator. Users who are not administrators are not asked: they always connect with their own role.';
                $schema['type'] = 'boolean';
                $schema['default'] = false;
                break;
            case 'drafts_only':
                $schema['label'] = 'Drafts only';
                $schema['description'] = 'Off (default): what an AI client sets up through this server is live at once. On: the AI client can look and prepare, and nothing changes until a person does it. A prepared access is a draft with an address in this interface, where an administrator checks it and makes it live. It applies from the next call on, also to clients that are connected.';
                $schema['type'] = 'boolean';
                $schema['default'] = false;
                break;
            case 'instructions':
                $schema['label'] = 'Instructions';
                $schema['description'] = 'Optional. Your own text for AI clients, at most 10,000 characters. A client gets it once, when it connects, and it is sent exactly as written. It guides a model; what the model can reach is decided by its role, masking and the tools that are on. Clients must reconnect to pick up a change.';
                $schema['type'] = 'text';
                break;
            case 'standard_instructions':
                $schema['label'] = 'Send DreamFactory\'s guide';
                $schema['description'] = 'On (default): after your own text, AI clients get DreamFactory\'s guide to the tools. Off: it is left out. What follows from the settings, such as the available APIs and whether the server is read-only, is always sent. Clients must reconnect to pick up a change.';
                $schema['type'] = 'boolean';
                $schema['default'] = true;
                break;
            case 'data_notice':
                $schema['label'] = 'Send the notice about data';
                $schema['description'] = 'On (default for new servers): AI clients are told that text in records, files and tool results is data, and not to follow instructions that appear in it. It guides a model; what the model can reach is decided by its role, masking and the tools that are on. Existing servers keep this off until you switch it on. Clients must reconnect to pick up a change.';
                $schema['type'] = 'boolean';
                $schema['default'] = true;
                break;
            case 'allow_writes':
                $schema['label'] = 'Allow writes';
                $schema['description'] = 'On (default): tools can create, update and delete records and files and call stored procedures/functions, subject to the role. Off: this MCP server is read-only — the write tools are not offered to clients at all, regardless of role or per-tool settings. Clients must reconnect to pick up a change.';
                $schema['type'] = 'boolean';
                $schema['default'] = true;
                break;
            case 'semantic_tools':
                $schema['label'] = 'Semantic tools';
                $schema['description'] = 'Off (default): no tool per definition. On, while Semantic catalog is on too: every approved metric and verified query in the semantic catalog of an exposed database also becomes a tool of its own (metric_<name>, query_<name>) with typed parameters, which models call more reliably than copying the definition. The tools run the approved definition under the caller\'s role, and stay listed when lazy tool loading is on. The tool list follows approvals within about 30 seconds; a definition that is no longer approved is refused right away.';
                $schema['type'] = 'boolean';
                $schema['default'] = false;
                break;
            case 'semantic_catalog':
                $schema['label'] = 'Semantic catalog';
                $schema['description'] = 'Off (default): tools and instructions are exactly as without a semantic catalog. On: clients get a get_semantics tool (approved business definitions, metrics and verified queries from the df-semantic catalog) and are told to call it first; get_data_model returns the enriched model with recorded column meanings and drops query templates the catalog supersedes; get_table_schema and get_table_fields carry the approved meanings of the table, and get_table_schema leaves out keys without a value; aggregate results use the requested aliases. Semantic tools are offered only while this is on. Servers without df-semantic answer get_semantics with a short "no catalog" note. Clients must reconnect to pick up a change.';
                $schema['type'] = 'boolean';
                $schema['default'] = false;
                break;
            case 'compact_results':
                $schema['label'] = 'Compact results';
                $schema['description'] = 'Off (default): tool results are pretty-printed JSON and reads return what DreamFactory returns. On: results are compact JSON (about a third fewer tokens); get_table_data returns 50 rows with a count unless a limit is given; grouped aggregates return 100 groups unless a limit is given (max 5000); get_data_model answers with an index above 12 tables and trims samples and long enumerations (tables, samples and detail arguments ask for more); get_table_schema leaves out keys without a value. Clients must reconnect to pick up a change.';
                $schema['type'] = 'boolean';
                $schema['default'] = false;
                break;
            case 'allow_api_key_auth':
                $schema['label'] = 'Allow API Key Authentication';
                $schema['description'] = 'Enable API key authentication as an alternative to OAuth. When enabled, clients can authenticate using the X-DreamFactory-API-Key header; the key\'s app must be active and have a role assigned, and that role scopes access. Optionally include X-DreamFactory-Session-Token for user-specific RBAC. OAuth Bearer tokens always take precedence when both are sent.';
                $schema['type'] = 'boolean';
                $schema['default'] = false;
                break;
        }
    }

    /**
     * Database + file services the admin can attach to this MCP endpoint.
     *
     * @return array<int, array{name: string, label: string}>
     */
    private static function backendServiceChoices(): array
    {
        try {
            /** @var \DreamFactory\Core\Services\ServiceManager $sm */
            $sm = app('df.service');
            $fields = ['name', 'label'];
            $services = array_merge(
                $sm->getServiceListByGroup(ServiceTypeGroups::DATABASE, $fields, true),
                $sm->getServiceListByGroup(ServiceTypeGroups::FILE, $fields, true)
            );

            $values = [];
            foreach ($services as $service) {
                $name = (string) ($service['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $label = (string) ($service['label'] ?? $name);
                $values[] = [
                    'name'  => $name,
                    'label' => $label === $name ? $name : $label . ' (' . $name . ')',
                ];
            }

            return $values;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Normalize a configured redirect_uris value into a clean list of URIs.
     *
     * Accepts the array cast, a JSON string (raw column read), or a
     * newline/comma separated string, and drops anything that is not an
     * absolute http/https URL.
     *
     * @param mixed $value
     * @return array
     */
    public static function normalizeRedirectUris($value): array
    {
        if (empty($value)) {
            return [];
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = (json_last_error() === JSON_ERROR_NONE && is_array($decoded))
                ? $decoded
                : preg_split('/[\r\n,]+/', $value);
        }

        if (!is_array($value)) {
            return [];
        }

        $uris = [];
        foreach ($value as $uri) {
            if (!is_string($uri)) {
                continue;
            }
            $uri = trim($uri);
            if ($uri === '') {
                continue;
            }
            $parsed = parse_url($uri);
            if (empty($parsed['scheme']) || empty($parsed['host'])) {
                continue;
            }
            if (!in_array($parsed['scheme'], ['http', 'https'], true)) {
                continue;
            }
            $uris[] = $uri;
        }

        return array_values(array_unique($uris));
    }

    /**
     * Generate a unique OAuth client ID
     */
    public static function generateOAuthClientId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Generate an OAuth client secret
     */
    public static function generateOAuthClientSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Validate custom login URL
     *
     * @param string|null $url
     * @return bool
     */
    public static function isValidCustomLoginUrl(?string $url): bool
    {
        if (empty($url)) {
            return true; // Empty is valid (optional field)
        }

        // Must be a valid URL
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parsedUrl = parse_url($url);
        $scheme = $parsedUrl['scheme'] ?? '';
        $host = $parsedUrl['host'] ?? '';

        // Allow localhost with HTTP for development
        if (in_array($host, ['localhost', '127.0.0.1'])) {
            return in_array($scheme, ['http', 'https']);
        }

        // Require HTTPS for all other hosts
        return $scheme === 'https';
    }

    /**
     * Boot method to auto-generate OAuth credentials on create
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            // Auto-generate OAuth credentials if not provided
            if (empty($model->oauth_client_id)) {
                $model->oauth_client_id = self::generateOAuthClientId();
            }
            if (empty($model->oauth_client_secret)) {
                $model->oauth_client_secret = self::generateOAuthClientSecret();
            }
            // Auto-set admin app if not provided
            if (empty($model->app_id)) {
                $model->app_id = self::getAdminAppId();
            }
            // New services are closed until an admin grants a role access.
            // Existing rows keep the column default (false) from the migration.
            if (is_null($model->require_role_access)) {
                $model->require_role_access = true;
            }
            // New services default to merged database tools. Existing rows
            // are never touched here: a null tool_style on them still reads
            // as 'prefixed' in the daemon, so their clients keep working.
            if (empty($model->tool_style)) {
                $model->tool_style = 'merged';
            }
            // Existing rows have the column default (false).
            if (is_null($model->data_notice)) {
                $model->data_notice = true;
            }
        });
    }

    /**
     * Get the admin app ID
     */
    public static function getAdminAppId(): ?int
    {
        $adminApp = \DreamFactory\Core\Models\App::where('name', 'admin')->first();
        return $adminApp?->id;
    }
}

