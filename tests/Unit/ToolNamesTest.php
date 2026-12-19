<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\McpServer\Support\ToolNames;
use PHPUnit\Framework\TestCase;

/**
 * ToolNames mirrors the tool names the data daemon registers. These checks read the daemon sources, so a tool
 * added there without a matching entry here fails the suite instead of being recorded as unknown.
 */
class ToolNamesTest extends TestCase
{
    private static function daemon(string $rel): string
    {
        return (string) file_get_contents(__DIR__ . '/../../daemon/src/services/' . $rel);
    }

    public function testVerbListsMatchTheDaemon(): void
    {
        preg_match_all("/^\s+name: '([a-z_]+)',/m", self::daemon('tools.service.ts'), $db);
        preg_match_all("/^\s+name: '([a-z_]+)',/m", self::daemon('file-api.tools.ts'), $file);
        $this->assertNotEmpty($db[1]);
        $this->assertNotEmpty($file[1]);
        $this->assertEqualsCanonicalizing($db[1], ToolNames::DATABASE_VERBS);
        $this->assertEqualsCanonicalizing($file[1], ToolNames::FILE_VERBS);
    }

    public function testGlobalToolsMatchTheDaemon(): void
    {
        $found = [];
        foreach (['api-connector.tools.ts', 'global-tools.service.ts', 'tools.service.ts', 'file-api.tools.ts'] as $f) {
            preg_match_all("/registerTool\(\s*'([a-z_]+)'/", self::daemon($f), $m);
            $found = array_merge($found, $m[1]);
        }
        preg_match_all("/facade\('([a-z_]+)'/", self::daemon('lazy.service.ts'), $m);
        $found = array_merge($found, $m[1]);

        $this->assertEqualsCanonicalizing(array_unique($found), ToolNames::GLOBAL_TOOLS);
    }

    public function testSnapshotToolsAreAllKnown(): void
    {
        $snapshot = json_decode(self::daemon('tools.snapshot.json'), true);
        $known = ToolNames::dataTools(['ordersdb', 'crm']);
        foreach ($snapshot as $tool) {
            $this->assertContains($tool['name'], $known);
        }
    }

    public function testPrefixMatchesTheDaemon(): void
    {
        $this->assertSame('orders_db', ToolNames::prefix('Orders-DB'));
        $this->assertSame('a_b', ToolNames::prefix('__a..b__'));
        $this->assertSame('', ToolNames::prefix('---'));
        $this->assertStringContainsString(".replace(/[^a-z0-9]/g, '_')", (string) file_get_contents(__DIR__ . '/../../daemon/src/services/tool-utils.ts'));
    }

    public function testDataToolsIncludePrefixedAndCustomNames(): void
    {
        $names = ToolNames::dataTools(['mysql', '---'], ['my_tool', '', 7]);
        $this->assertContains('mysql_get_tables', $names);
        $this->assertContains('mysql_list_files', $names);
        $this->assertContains('get_tables', $names);
        $this->assertContains('my_tool', $names);
        $this->assertNotContains('_get_tables', $names);
        $this->assertSame(count($names), count(array_unique($names)));
    }
}
