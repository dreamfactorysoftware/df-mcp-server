<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\McpServer\Http\Controllers\InternalMcpCatalogController;
use PHPUnit\Framework\TestCase;

/**
 * Catalog preview (issue #64) source wiring:
 *  - GET /_internal/ai/mcp-catalog is registered under df.auth_check and
 *    admin-gated before anything else runs,
 *  - the preview resolves the backend catalog through the SAME
 *    AvailableServices::resolve() the proxy uses, inside a role-seeded
 *    session that is restored afterwards,
 *  - the daemon is asked for a preview (no _mcpPayload) — never a real MCP
 *    request, and no audit row is written,
 *  - the daemon computes the list through the real registration path.
 */
class CatalogPreviewWiringTest extends TestCase
{
    private function src(string $rel): string
    {
        $path = __DIR__ . '/../../' . $rel;
        $this->assertFileExists($path);
        return file_get_contents($path);
    }

    public function testAPlannedChangeIsAnsweredAsADifferenceOfTheTwoLists(): void
    {
        $list = static fn (string ...$names) => array_map(static fn ($name) => ['name' => $name], $names);
        $this->assertSame(
            ['count' => 3, 'added' => ['metric_total_lent'], 'removed' => ['old']],
            InternalMcpCatalogController::difference($list('a', 'b', 'old'), $list('a', 'b', 'metric_total_lent'))
        );

        $planned = new \ReflectionMethod(InternalMcpCatalogController::class, 'planned');
        $ask = static fn (string $query) => $planned->invoke(null, \Illuminate\Http\Request::create('/x?' . $query));
        $this->assertSame([null, []], $ask('role_id=3'), 'nothing planned: the answer is as before');
        $this->assertSame([[], [12, 15]], $ask('approve=12,15,x'));
        $this->assertSame([['semantic_catalog' => true, 'semantic_tools' => false], []], $ask('semantic_catalog=1&semantic_tools=false'));
    }

    public function testAServerCanBeDescribedBeforeItExists(): void
    {
        $draft = new \ReflectionMethod(InternalMcpCatalogController::class, 'draft');
        $ask = static fn (string $query) => $draft->invoke(null, \Illuminate\Http\Request::create('/x?' . $query));
        $this->assertNull($ask('role_id=3'), 'nothing described');
        $this->assertSame(
            ['exposed_services' => ['crm', 'hr'], 'tool_style' => 'merged', 'lazy_mode' => 'auto'],
            $ask('exposed_services=crm,hr')
        );
        $this->assertSame(
            ['exposed_services' => ['crm'], 'tool_style' => 'prefixed', 'lazy_mode' => 'auto', 'disabled_tools' => ['search'], 'allow_writes' => false, 'semantic_catalog' => true],
            $ask('exposed_services=crm&tool_style=prefixed&disabled_tools=search&allow_writes=false&semantic_catalog=1')
        );
    }

    public function testWhatAnAdministratorGetsIsSaidBesideTheRole(): void
    {
        $tables = ['lending' => ['borrower', 'loan'], 'files_db' => ['a']];
        $this->assertSame([
            'table_count' => 3, 'writes' => true, 'asked_for_role' => false,
            'backends' => [
                ['name' => 'lending', 'table_count' => 2, 'tables' => ['borrower', 'loan'], 'beyond_role_count' => 1, 'beyond_role' => ['borrower']],
                ['name' => 'files_db', 'table_count' => 1, 'tables' => ['a'], 'beyond_role_count' => 0, 'beyond_role' => []],
            ],
        ], InternalMcpCatalogController::administrator($tables, ['lending' => ['borrower'], 'files_db' => []], []));

        $unknown = InternalMcpCatalogController::administrator(
            ['lending' => null, 'b' => ['a']], null, ['allow_writes' => false, 'sign_in_role_choice' => true]
        );
        $this->assertNull($unknown['table_count'], 'a database that cannot be listed: the number is not known');
        $this->assertSame(['name' => 'lending', 'table_count' => null, 'tables' => null], $unknown['backends'][0]);
        $this->assertFalse($unknown['writes']);
        $this->assertTrue($unknown['asked_for_role']);
    }

    public function testArgumentSchemasStayObjects(): void
    {
        $json = '{"tools":[{"name":"get_tables","inputSchema":{"type":"object","properties":{}}},{"name":"plain"}]}';
        $preview = \DreamFactory\Core\McpServer\Client\McpDaemonClient::withSchemasAsSent(json_decode($json, true), $json);
        $this->assertSame($json, json_encode($preview));
    }

    public function testRouteIsRegisteredUnderAuthCheck(): void
    {
        $s = $this->src('src/ServiceProvider.php');
        $this->assertMatchesRegularExpression(
            "/Route::middleware\\('df\\.auth_check'\\)->get\\(\\s*'_internal\\/ai\\/mcp-catalog',\\s*\\[InternalMcpCatalogController::class, 'preview'\\]/s",
            $s
        );
    }

    public function testPreviewIsAdminGatedAndSharesTheCatalogResolver(): void
    {
        $s = $this->src('src/Http/Controllers/InternalMcpCatalogController.php');

        $gate = strpos($s, 'if (!Session::isSysAdmin())');
        $body = strpos($s, 'public function preview(');
        $this->assertNotFalse($gate);
        $this->assertNotFalse($body);
        $this->assertLessThan(strpos($s, '$request->get(', $body), $gate, 'admin gate runs before any input is read');

        // One catalog path, the shared one, evaluated as the previewed role.
        $this->assertSame(1, substr_count($s, 'AvailableServices::resolve('));
        $run = strpos($s, 'RoleSession::run(');
        $this->assertNotFalse($run);
        $this->assertGreaterThan(strpos($s, '= $asRole(function () use ($resolve'), strpos($s, '$available = $resolve();'), 'resolve() runs inside the role session');
        $this->assertGreaterThan($run, strpos($s, 'RoleSession::backendAccess('), 'verbs are read as the role');
        // Named semantic tools: read as the role, and only where it may GET _spec (how the daemon loads them).
        $this->assertGreaterThan($run, strpos($s, '$this->semantics($available)'));
        // Both switches, as the daemon decides it.
        $this->assertStringContainsString("\$named = !empty(\$config['semantic_tools']) && !empty(\$config['semantic_catalog']);", $s);
        $this->assertStringContainsString("checkServicePermission(Verbs::GET, \$name, '_spec', ServiceRequestorTypes::API, false)", $s);
        $this->assertStringContainsString('Role::getCachedInfo($roleId)', $s);
        $this->assertStringContainsString("App::getCachedInfo(\$appId, 'role_id')", $s);
        $this->assertStringNotContainsString('getServiceListByGroup', $s);

        // Daemon routing and gating as the proxy does it; type-gated to the data plane.
        $this->assertStringContainsString('DaemonTarget::forServiceType(McpServiceTypes::DATA)', $s);
        $this->assertStringContainsString("if (!\$target['enabled'])", $s);
        $this->assertStringContainsString('!== McpServiceTypes::DATA', $s);

        // Preview, never a real MCP exchange, never an audit row.
        $this->assertStringContainsString('->catalogPreview(', $s);
        $this->assertStringNotContainsString('proxyRequest(', $s);
        $this->assertStringNotContainsString('rpcStateless(', $s);
        $this->assertStringNotContainsString('RequestLogger', $s);
        $this->assertStringNotContainsString('_mcpPayload', $s);
    }

    /** request_access is in the preview for whom it is in the list of tools. */
    public function testPreviewSaysWhetherTheCallerIsAnAgent(): void
    {
        $s = $this->src('src/Http/Controllers/InternalMcpCatalogController.php');
        $said = strpos($s, "\$config['caller_is_agent'] = McpDaemonClient::isForAgent(\$appId, \$roleId);");
        $this->assertNotFalse($said);
        $this->assertLessThan(strpos($s, '->catalogPreview('), $said);

        $this->assertFalse(\DreamFactory\Core\McpServer\Client\McpDaemonClient::isForAgent(null, null));
    }

    public function testDaemonClientPreviewCarriesTheEnvelopeConfigButNoPayload(): void
    {
        $s = $this->src('src/Client/McpDaemonClient.php');
        $start = strpos($s, 'public function catalogPreview(');
        $this->assertNotFalse($start);
        $end = strpos($s, 'private static function internalKeyHeader(');
        $method = substr($s, $start, $end - $start);

        $this->assertStringContainsString("'/mcp/catalog/preview'", $method);
        $this->assertStringContainsString("'_mcpConfig'", $method);
        $this->assertStringContainsString("'_mcpAvailableServices' => array_values(\$availableServices)", $method);
        $this->assertStringContainsString('self::internalKeyHeader()', $method);
        $this->assertStringNotContainsString('_mcpPayload', $method);
        $this->assertStringNotContainsString('X-DreamFactory-Session-Token', $method);
        $this->assertStringNotContainsString('X-DreamFactory-API-Key', $method);
    }

    public function testRoleSessionRestoresTheCallerEvenOnFailure(): void
    {
        $s = $this->src('src/Support/RoleSession.php');
        // backendAccess unions every row for the service (any component) and
        // only falls back to the service-wide lookup when the role has none.
        $this->assertStringContainsString("Session::get('role.services')", $s);
        $this->assertStringContainsString("\$mask |= (int) (\$row['verb_mask'] ?? 0);", $s);
        $this->assertMatchesRegularExpression('/if \(\$rows === 0\) \{\s*\$fallback = Session::getServicePermissions\(\$service\);/s', $s);
        $this->assertStringContainsString('VerbsMask::maskToArray($mask)', $s);
        $this->assertStringContainsString("\\Session::forget('user');", $s);
        $this->assertStringContainsString('Session::setRoleInfo($roleInfo);', $s);
        $this->assertMatchesRegularExpression(
            '/\} finally \{\s*\\\\Session::flush\(\);\s*\\\\Session::put\(\$snapshot\);/s',
            $s
        );
    }

    public function testDaemonPreviewRouteIsKeyGatedAndUsesTheRealRegistrationPath(): void
    {
        $server = $this->src('daemon/src/server.ts');
        $route = strpos($server, "app.post('/mcp/catalog/preview'");
        $this->assertNotFalse($route);
        $gate = strpos($server, "app.use('/mcp', internalKeyGate);");
        $call = strpos($server, 'previewCatalog(', $route);
        $this->assertNotFalse($gate);
        $this->assertNotFalse($call);
        $this->assertLessThan($route, $gate, 'internal key gate is mounted before the preview route');

        // The proxied request and the preview parse the config through one function.
        $this->assertStringContainsString('parseMcpConfig(mcpConfigData)', $server);

        $svc = $this->src('daemon/src/services/catalog-preview.service.ts');
        $this->assertStringContainsString('createServer(', $svc);
        $this->assertStringContainsString('parseMcpConfig(', $svc);
        $this->assertStringContainsString('parseAvailableServicesList(', $svc);
        $this->assertStringContainsString('client.listTools()', $svc);
        $this->assertStringNotContainsString('DreamFactoryService', $svc, 'no DreamFactory calls');
        $this->assertStringNotContainsString('callTool(', $svc, 'nothing is executed');
    }

    public function testANewServerPassesOnApprovedMeaningsWhenThereAreSome(): void
    {
        $capsule = new \Illuminate\Database\Capsule\Manager();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $container = new \Illuminate\Container\Container();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
        $before = \Illuminate\Support\Facades\Facade::getFacadeApplication();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($container);
        try {
            $available = [['name' => 'crm', 'category' => 'database'], ['name' => 'hr'], ['name' => 'files', 'category' => 'file']];
            $none = [['name' => 'crm', 'count' => 0], ['name' => 'hr', 'count' => 0]];
            $this->assertSame(['total' => 0, 'databases' => $none, 'new_servers' => ['semantic_catalog' => false]], InternalMcpCatalogController::approvedMeanings($available));

            $schema = $capsule->getConnection()->getSchemaBuilder();
            $schema->create('service', function ($t) {
                $t->increments('id');
                $t->string('name');
            });
            $schema->create('semantic_entry', function ($t) {
                $t->integer('service_id');
                $t->string('status');
            });
            $capsule->getConnection()->table('service')->insert([['name' => 'crm'], ['name' => 'hr'], ['name' => 'shop']]);
            $capsule->getConnection()->table('semantic_entry')->insert([
                ['service_id' => 1, 'status' => 'approved'], ['service_id' => 1, 'status' => 'approved'], ['service_id' => 1, 'status' => 'draft'], ['service_id' => 3, 'status' => 'approved'],
            ]);
            $found = InternalMcpCatalogController::approvedMeanings($available);
            $this->assertSame([2, 2, 0, true], [$found['total'], $found['databases'][0]['count'], $found['databases'][1]['count'], $found['new_servers']['semantic_catalog']]);
            $this->assertFalse(InternalMcpCatalogController::approvedMeanings([['name' => 'hr']])['new_servers']['semantic_catalog']);
        } finally {
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
            \Illuminate\Support\Facades\Facade::setFacadeApplication($before);
        }
    }
}
