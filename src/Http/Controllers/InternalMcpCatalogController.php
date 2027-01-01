<?php

declare(strict_types=1);

namespace DreamFactory\Core\McpServer\Http\Controllers;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Http\Controllers\Controller;
use DreamFactory\Core\McpServer\Client\McpDaemonClient;
use DreamFactory\Core\McpServer\Enums\McpServiceTypes;
use DreamFactory\Core\McpServer\Models\McpServerConfig;
use DreamFactory\Core\McpServer\Support\DaemonTarget;
use DreamFactory\Core\McpServer\Support\RoleSession;
use DreamFactory\Core\McpServer\Support\SignInRole;
use DreamFactory\Core\McpServer\Utility\AvailableServices;
use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Utility\Session;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin-only catalog preview (issue #64): what tools/list would return from an
 * MCP service for a chosen role — or an API key's app role — before anyone
 * connects. No MCP session, no daemon session, no audit row, nothing executed.
 *
 * The daemon owns the verb lists, prefix rules, aggregator thresholds, facade
 * names and the lazy decision, so it computes the list (POST
 * /mcp/catalog/preview). PHP contributes what the proxy would have sent for
 * that role — the service config and the role-scoped backend catalog from the
 * shared AvailableServices helper — plus the role's verbs per backend (union
 * over every row for that service, with component scoping flagged), so the
 * UI can mark tools that are advertised but denied at call time.
 *
 * With administrator=true it also says what an administrator gets who signs
 * in to the same server, and with exposed_services in place of a service it
 * answers for a server that is about to be created.
 *
 * approved_meanings says how many approved entries the semantic catalog has
 * for each database behind the server, and whether a new server is best
 * created with semantic_catalog on. Servers that exist stay as they are.
 *
 * `instructions` is the text a client gets when it connects, in its parts and
 * as a whole. The request can carry changes that are not saved yet; with
 * only=instructions it is the whole answer. For a System API MCP server the
 * list is the same for everybody, so there is no role to name.
 */
class InternalMcpCatalogController extends Controller
{
    private const LAZY_MODES = ['auto', 'on', 'off'];

    /** Table names per database in the administrator's part; table_count has them all. */
    private const TABLES_LISTED = 500;

    /** Switches that can be asked about before they are saved. */
    private const DRAFT_FLAGS = ['allow_writes', 'semantic_catalog', 'semantic_tools', 'compact_results', 'sign_in_role_choice', 'drafts_only'];

    private const MEANINGS = 'semantic_entry';
    private const ENRICHER = 'DreamFactory\\Core\\Semantic\\Enricher\\SemanticModelEnricher';

    public function preview(Request $request): JsonResponse
    {
        if (!Session::isSysAdmin()) {
            return $this->fail(403, 'Admin access required.');
        }

        $ref = (string) $request->get('service', '');
        $draft = $ref === '' ? self::draft($request) : null;
        $service = $this->mcpService($ref);
        if ($service === null && $draft === null) {
            return $this->fail(404, 'MCP service not found.');
        }
        $type = $service === null ? McpServiceTypes::DATA : $service->getType();
        if (!McpServiceTypes::isEndpoint($type)) {
            return $this->fail(400, 'Only MCP services have a tool catalog to preview.');
        }
        try {
            $told = self::told($request);
        } catch (BadRequestException $e) {
            return $this->fail(400, $e->getMessage());
        }
        $onlyInstructions = $request->get('only') === 'instructions';
        if ($type !== McpServiceTypes::DATA) {
            return $this->system($request, $service, $told, $onlyInstructions);
        }

        $appId = $request->get('app_id');
        $appId = is_numeric($appId) ? (int) $appId : null;
        $roleId = $request->get('role_id');
        $roleId = is_numeric($roleId) ? (int) $roleId : null;
        if ($appId !== null) {
            // An API-key client runs under its app's default role (ApiKeyAuth
            // rejects keys whose app has none), so preview that role.
            try {
                $roleId = (int) (App::getCachedInfo($appId, 'role_id') ?? 0) ?: null;
            } catch (\Throwable $e) {
                return $this->fail(404, 'App not found.');
            }
            if ($roleId === null) {
                return $this->fail(400, 'That app has no default role; API-key clients using it are rejected.');
            }
        }
        $administrator = $request->boolean('administrator');
        if ($roleId === null && !$administrator && !$onlyInstructions) {
            return $this->fail(400, 'role_id or app_id is required.');
        }

        $roleInfo = null;
        if ($roleId !== null) {
            try {
                $roleInfo = Role::getCachedInfo($roleId);
            } catch (\Throwable $e) {
                $roleInfo = null;
            }
            if (!is_array($roleInfo) || empty($roleInfo['id'])) {
                return $this->fail(404, 'Role not found.');
            }
        }

        $target = DaemonTarget::forServiceType(McpServiceTypes::DATA);
        if (!$target['enabled']) {
            return $this->fail(503, $target['disabled_message']);
        }

        $config = $service === null ? $draft + ['data_notice' => true] : $service->getConfig();
        $config = $told + ($onlyInstructions ? self::settings($request) : []) + (is_array($config) ? $config : []);
        $config['caller_is_agent'] = McpDaemonClient::isForAgent($appId, $roleId);
        $name = $service === null ? 'preview' : $service->getName();
        $lazyMode = (string) $request->get('lazy_mode', '');
        $lazyMode = in_array($lazyMode, self::LAZY_MODES, true) ? $lazyMode : null;
        $clientName = self::clientName($request);

        // The switches of a draft describe it; there is nothing yet that they would change.
        [$planned, $approve] = $service === null || $onlyInstructions ? [null, []] : self::planned($request);

        // Resolve the catalog and the verb masks AS the previewed role, then
        // hand the admin their own session back. Without a role the preview is
        // the administrator's own.
        $roleActive = (bool) ($roleInfo['is_active'] ?? true);
        $asRole = static fn (callable $fn): mixed => $roleInfo === null ? $fn() : RoleSession::run($roleInfo, $appId, $fn);
        $resolve = static fn (): array => AvailableServices::resolve($name, $config);
        [$availableServices, $backends, $semantics, $semanticsThen] = $asRole(function () use ($resolve, $config, $roleActive, $planned, $approve): array {
            $available = $resolve();
            $backends = array_map(static fn (array $s): array => [
                'name'     => $s['name'],
                'type'     => $s['type'] ?? null,
                'category' => $s['category'] ?? 'database',
            ] + RoleSession::backendAccess($s['name'], $roleActive), $available);

            // Named tools need both switches, as in the daemon (parseMcpConfig).
            $named = !empty($config['semantic_tools']) && !empty($config['semantic_catalog']);

            $now = $named ? $this->semantics($available) : [];
            if ($planned === null) {
                return [$available, $backends, $now, []];
            }
            $then = $planned + $config;
            $named = !empty($then['semantic_tools']) && !empty($then['semantic_catalog']);

            return [$available, $backends, $now, $named ? $this->semantics($available, $approve) : []];
        });

        $preview = (new McpDaemonClient($target['url']))->catalogPreview(
            $name, $config, $availableServices, $clientName, $lazyMode, $semantics, $request->boolean('details')
        );
        if (isset($preview['error'])) {
            return $this->fail((int) ($preview['status'] ?? 502), (string) $preview['error']);
        }
        $answer = [
            'service' => $service === null ? null : self::named($service),
            'role'    => $roleInfo === null ? null : ['id' => (int) $roleInfo['id'], 'name' => $roleInfo['name'] ?? null, 'is_active' => $roleActive],
            'app_id'  => $appId,
            'client'  => $clientName,
        ];
        if ($onlyInstructions) {
            return response()->json($answer + ['instructions' => $preview['instructions'] ?? null]);
        }
        if ($planned !== null) {
            $then = (new McpDaemonClient($target['url']))->catalogPreview(
                $name, $planned + $config, $availableServices, $clientName, $lazyMode, $semanticsThen
            );
            if (isset($then['error'])) {
                return $this->fail((int) ($then['status'] ?? 502), (string) $then['error']);
            }
            $preview['planned'] = self::difference($preview['tools'] ?? [], $then['tools'] ?? []);
        }
        if ($administrator) {
            $tables = $this->tables($roleInfo === null ? $availableServices : $resolve());
            $unread = $roleInfo === null ? null : $asRole(static fn (): array => self::notRead($tables, $roleActive));
            $preview['administrator'] = self::administrator($tables, $unread, $config);
        }

        return response()->json($answer + [
            'lazy_mode'  => $lazyMode ?? ($config['lazy_mode'] ?? 'auto'),
            'tool_style' => $config['tool_style'] ?? 'prefixed',
            'backends'   => $backends,
            'approved_meanings' => self::approvedMeanings($availableServices),
        ] + $preview);
    }

    /**
     * The same for a System API MCP server: its daemon has the tools and the
     * text, and nothing of them depends on who connects.
     *
     * @param array<string, mixed> $told see told()
     */
    private function system(Request $request, object $service, array $told, bool $onlyInstructions): JsonResponse
    {
        $target = DaemonTarget::forServiceType(McpServiceTypes::SYSTEM);
        if (!$target['enabled']) {
            return $this->fail(503, $target['disabled_message']);
        }
        $stored = $service->getConfig();
        $clientName = self::clientName($request);
        $preview = (new McpDaemonClient($target['url']))->catalogPreview(
            $service->getName(), $told + self::settings($request) + (is_array($stored) ? $stored : []), [], $clientName, details: true
        );
        if (isset($preview['error'])) {
            return $this->fail((int) ($preview['status'] ?? 502), (string) $preview['error']);
        }

        return response()->json(['service' => self::named($service), 'role' => null, 'app_id' => null, 'client' => $clientName]
            + ($onlyInstructions ? ['instructions' => $preview['instructions'] ?? null] : $preview));
    }

    /** @return array{id: int, name: string, type: string} */
    private static function named(object $service): array
    {
        return ['id' => $service->getServiceId(), 'name' => $service->getName(), 'type' => $service->getType()];
    }

    private static function clientName(Request $request): string
    {
        return trim((string) $request->get('client', '')) ?: 'df-admin-preview';
    }

    /**
     * What a client is told, as far as the request says it.
     *
     * @return array<string, mixed>
     * @throws BadRequestException when the text could not be saved
     */
    private static function told(Request $request): array
    {
        $told = $request->has('instructions') ? ['instructions' => McpServerConfig::ownInstructions($request->get('instructions'))] : [];

        return $told + self::flags($request, ['standard_instructions', 'data_notice']);
    }

    /**
     * The other settings, as far as the request says them.
     *
     * @return array<string, mixed>
     */
    private static function settings(Request $request): array
    {
        $settings = [];
        foreach (['exposed_services', 'disabled_tools'] as $list) {
            if ($request->has($list)) {
                $settings[$list] = AvailableServices::names($request->get($list));
            }
        }
        if (in_array($request->get('tool_style'), ['merged', 'prefixed'], true)) {
            $settings['tool_style'] = $request->get('tool_style');
        }

        return $settings + self::flags($request, self::DRAFT_FLAGS);
    }

    /**
     * @param string[] $names
     * @return array<string, bool>
     */
    private static function flags(Request $request, array $names): array
    {
        $flags = [];
        foreach ($names as $name) {
            $value = AvailableServices::boolOrNull($request->get($name));
            if ($value !== null) {
                $flags[$name] = $value;
            }
        }

        return $flags;
    }

    /**
     * The config of a server that does not exist yet, from the request; null
     * when none is described. What is not said is as in a newly created one.
     *
     * @return array<string, mixed>|null
     */
    private static function draft(Request $request): ?array
    {
        $settings = self::settings($request);
        if (empty($settings['exposed_services'])) {
            return null;
        }

        return array_replace(['exposed_services' => [], 'tool_style' => 'merged', 'lazy_mode' => 'auto'], $settings);
    }

    /**
     * The tables of each database, by the names the API uses; null where they
     * cannot be listed.
     *
     * @param array<int, array<string, mixed>> $available
     * @return array<string, string[]|null> service name => tables
     */
    private function tables(array $available): array
    {
        $out = [];
        foreach ($available as $s) {
            if (($s['category'] ?? 'database') !== 'database') {
                continue;
            }
            $name = (string) ($s['name'] ?? '');
            $out[$name] = null;
            try {
                $service = app('df.service')->getService($name);
                if (method_exists($service, 'getTableNames')) {
                    $out[$name] = [];
                    foreach ($service->getTableNames() as $table) {
                        $out[$name][] = is_object($table) ? (string) $table->getName(true) : (string) $table;
                    }
                    sort($out[$name], SORT_NATURAL | SORT_FLAG_CASE);
                }
            } catch (\Throwable $e) {
                $out[$name] = null;
            }
        }

        return $out;
    }

    /**
     * Of these tables, the ones the current (previewed) session may not read.
     *
     * @param array<string, string[]|null> $tables
     * @return array<string, string[]>
     */
    private static function notRead(array $tables, bool $roleActive): array
    {
        $out = [];
        foreach ($tables as $service => $names) {
            $out[$service] = array_values(array_filter($names ?? [], static fn (string $table): bool => !$roleActive
                || !Session::checkServicePermission(Verbs::GET, (string) $service, '_table/' . $table, ServiceRequestorTypes::API, false)));
        }

        return $out;
    }

    /**
     * What an administrator gets who signs in to this server: every table of
     * the databases behind it, whatever the roles for it may read.
     *
     * @param array<string, string[]|null>  $tables
     * @param array<string, string[]>|null  $unread what the previewed role may not read
     * @param array<string, mixed>          $config
     * @return array<string, mixed>
     */
    public static function administrator(array $tables, ?array $unread, array $config): array
    {
        $backends = [];
        foreach ($tables as $service => $names) {
            $backends[] = [
                'name'        => (string) $service,
                'table_count' => $names === null ? null : count($names),
                'tables'      => $names === null ? null : array_slice($names, 0, self::TABLES_LISTED),
            ] + ($unread === null ? [] : [
                'beyond_role_count' => $names === null ? null : count($unread[$service] ?? []),
                'beyond_role'       => $names === null ? null : array_slice($unread[$service] ?? [], 0, self::TABLES_LISTED),
            ]);
        }

        return [
            'table_count'    => in_array(null, $tables, true) ? null : array_sum(array_map('count', $tables)),
            // Off is an explicit value, as the daemon reads it (parseMcpConfig).
            'writes'         => AvailableServices::boolOrNull($config['allow_writes'] ?? null) !== false,
            'asked_for_role' => SignInRole::offered($config, McpServiceTypes::DATA),
            'backends'       => $backends,
        ];
    }

    /**
     * What the caller is about to change: the service's semantic switches
     * (semantic_catalog, semantic_tools) and the entries to be approved
     * (approve=12,15). Null when nothing is planned.
     *
     * @return array{0: ?array<string, bool>, 1: int[]}
     */
    private static function planned(Request $request): array
    {
        $flags = [];
        foreach (['semantic_catalog', 'semantic_tools'] as $flag) {
            $value = filter_var($request->get($flag), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($request->get($flag) !== null && $value !== null) {
                $flags[$flag] = $value;
            }
        }
        $approve = array_values(array_filter(array_map('intval', explode(',', (string) $request->get('approve', '')))));

        return [$flags === [] && $approve === [] ? null : $flags, $approve];
    }

    /**
     * How the tool list will differ.
     *
     * @return array{count: int, added: string[], removed: string[]}
     */
    public static function difference(array $now, array $then): array
    {
        $now = array_column($now, 'name');
        $then = array_column($then, 'name');

        return [
            'count'   => count($then),
            'added'   => array_values(array_diff($then, $now)),
            'removed' => array_values(array_diff($now, $then)),
        ];
    }

    /**
     * Approved semantic catalog of each database, as the current (previewed)
     * session sees it. The daemon reads it with GET _spec, so a role without
     * that gets no named tools for the service; nor does a service that fails.
     *
     * @param array<int, array<string, mixed>> $available
     * @param int[] $approve entries read as if they were approved
     * @return array<string, mixed> service name => semantics block
     */
    private function semantics(array $available, array $approve = []): array
    {
        if ($approve !== []) {
            // df-semantic is optional, and earlier versions of it cannot preview.
            return method_exists(self::ENRICHER, 'withApproved')
                ? (self::ENRICHER)::withApproved($approve, fn () => $this->semantics($available))
                : $this->semantics($available);
        }
        $out = [];
        foreach ($available as $s) {
            $name = (string) ($s['name'] ?? '');
            if (($s['category'] ?? 'database') !== 'database'
                || !Session::checkServicePermission(Verbs::GET, $name, '_spec', ServiceRequestorTypes::API, false)) {
                continue;
            }
            try {
                $service = app('df.service')->getService($name);
                $block = method_exists($service, 'getDataModelSemantics') ? ($service->getDataModelSemantics()['semantics'] ?? null) : null;
            } catch (\Throwable $e) {
                continue;
            }
            if ($block) {
                $out[$name] = $block;
            }
        }

        return $out;
    }

    /**
     * Approved entries of the semantic catalog, by database.
     *
     * @param array<int, array<string, mixed>> $available
     * @return array{total: int, databases: array<int, array{name: string, count: int}>, new_servers: array{semantic_catalog: bool}}
     */
    public static function approvedMeanings(array $available): array
    {
        $names = [];
        foreach ($available as $s) {
            if (($s['category'] ?? 'database') === 'database') {
                $names[] = (string) ($s['name'] ?? '');
            }
        }
        $counts = [];
        try {
            // df-semantic is optional.
            if ($names !== [] && Schema::hasTable(self::MEANINGS)) {
                $counts = DB::table(self::MEANINGS . ' as m')->join('service as s', 's.id', '=', 'm.service_id')
                    ->where('m.status', 'approved')->whereIn('s.name', $names)
                    ->groupBy('s.name')->selectRaw('s.name as name, count(*) as entries')->pluck('entries', 'name')->all();
            }
        } catch (\Throwable $e) {
            $counts = [];
        }
        $databases = array_map(static fn (string $name): array => ['name' => $name, 'count' => (int) ($counts[$name] ?? 0)], $names);
        $total = array_sum(array_column($databases, 'count'));

        return ['total' => $total, 'databases' => $databases, 'new_servers' => ['semantic_catalog' => $total > 0]];
    }

    /** Look an MCP service up by name or numeric id; null when it does not exist. */
    private function mcpService(string $ref): ?object
    {
        if ($ref === '') {
            return null;
        }
        try {
            /** @var \DreamFactory\Core\Services\ServiceManager $manager */
            $manager = app('df.service');
            $service = ctype_digit($ref) ? $manager->getServiceById((int) $ref) : $manager->getService($ref);
        } catch (\Throwable $e) {
            return null;
        }

        return is_object($service) && method_exists($service, 'getType') ? $service : null;
    }

    private function fail(int $status, string $message): JsonResponse
    {
        return response()->json(['error' => ['message' => $message]], $status);
    }
}
