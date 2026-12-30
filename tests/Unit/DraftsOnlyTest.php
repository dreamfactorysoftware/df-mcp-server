<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\McpServer\Client\McpDaemonClient;
use DreamFactory\Core\McpServer\Models\McpServerConfig;
use DreamFactory\Core\McpServer\Models\SystemMcpServerConfig;
use DreamFactory\Core\McpServer\Support\ToolNames;
use PHPUnit\Framework\TestCase;

/** The switch `drafts_only` of a System API MCP server, and the address of this server its daemon puts into answers. */
class DraftsOnlyTest extends TestCase
{
    private static function hidden(string $class): array
    {
        return (new \ReflectionProperty($class, 'schemaHiddenFields'))->getValue();
    }

    public function testOnlyTheAdministrationServerShowsTheSwitch(): void
    {
        $this->assertContains('drafts_only', self::hidden(McpServerConfig::class));
        $this->assertNotContains('drafts_only', self::hidden(SystemMcpServerConfig::class));
        $src = file_get_contents(__DIR__ . '/../../src/Models/McpServerConfig.php');
        $this->assertStringContainsString("'drafts_only' => 'boolean'", $src);
        $case = substr($src, (int) strpos($src, "case 'drafts_only':"), 900);
        $this->assertStringContainsString("\$schema['label'] = 'Drafts only';", $case);
        $this->assertStringContainsString("\$schema['default'] = false;", $case);
    }

    public function testTheColumnIsOffForServersThatAreThere(): void
    {
        $src = file_get_contents(__DIR__ . '/../../database/migrations/2026_12_29_000000_add_drafts_only_to_mcp_server_config.php');
        $this->assertStringContainsString("\$table->boolean('drafts_only')->default(false)", $src);
        $this->assertStringContainsString("!Schema::hasColumn('mcp_server_config', 'drafts_only')", $src);
        $this->assertStringContainsString("dropColumn('drafts_only')", $src);
        $this->assertStringNotContainsString('->update(', $src);
    }

    public function testTheToolsForAWholeJobAreKnown(): void
    {
        foreach (['look_at_data', 'draft_access', 'make_live', 'try_access', 'undo'] as $tool) {
            $this->assertContains($tool, ToolNames::SYSTEM_TOOLS);
        }
    }

    public function testTheEnvelopeCarriesTheAddressOnlyWhenAsked(): void
    {
        $envelope = new \ReflectionMethod(McpDaemonClient::class, 'envelope');
        $client = (new \ReflectionClass(McpDaemonClient::class))->newInstanceWithoutConstructor();
        $this->assertFalse(isset($envelope->invoke($client, [], [], [])->_mcpPlace));
        $place = new \ReflectionProperty(McpDaemonClient::class, 'place');
        $place->setValue($client, ['origin' => 'https://api.example.test', 'interface' => 'https://api.example.test/dreamfactory/dist/#/']);
        $this->assertSame('https://api.example.test', $envelope->invoke($client, [], [], [])->_mcpPlace['origin']);
        $controller = file_get_contents(__DIR__ . '/../../src/Http/Controllers/McpStreamController.php');
        $this->assertSame(1, substr_count($controller, '->withPlace($request->getSchemeAndHttpHost())'));
    }
}
