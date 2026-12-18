<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\Exceptions\ServiceUnavailableException;
use DreamFactory\Core\McpServer\Client\McpDaemonClient;
use DreamFactory\Core\McpServer\Support\FunctionTools;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

/**
 * Function custom tools while DF_SCRIPTING_DISABLE turns off all scripting: not sent to the daemon, and enabled
 * ones not saved. With the setting unset or naming engines only, nothing changes.
 */
class FunctionToolsScriptingSettingTest extends TestCase
{
    private ?Container $previous = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(\DreamFactory\Core\Utility\ScriptingSetting::class)) {
            $this->markTestSkipped('Needs the df-core vendor tree (DF_VENDOR_AUTOLOAD).');
        }

        $this->previous = Container::getInstance();
        $app = new Container();
        Container::setInstance($app);
        $app->instance('config', new Repository(['df' => ['scripting' => ['disable' => null]]]));
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        parent::tearDown();
    }

    private const API = ['name' => 'get_status', 'tool_type' => 'api', 'http_method' => 'GET', 'url' => 'https://example.com/status'];
    private const FUNCTION = ['name' => 'add_numbers', 'tool_type' => 'function', 'function' => 'return 1;'];
    private const BODY_ONLY = ['name' => 'body_only', 'function' => 'return 2;'];

    private function config(): array
    {
        return ['disabled_tools' => [], 'custom_tools' => [self::FUNCTION, self::API, self::BODY_ONLY]];
    }

    private function envelopeConfig(array $config): array
    {
        $client = (new \ReflectionClass(McpDaemonClient::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(McpDaemonClient::class, 'envelope');

        return json_decode(json_encode($method->invoke($client, ['id' => 1], $config, [])), true)['_mcpConfig'];
    }

    public function testIsFunctionToolMatchesTheDaemon(): void
    {
        $this->assertTrue(FunctionTools::isFunctionTool(self::FUNCTION));
        $this->assertTrue(FunctionTools::isFunctionTool(self::BODY_ONLY));
        $this->assertTrue(FunctionTools::isFunctionTool(['tool_type' => 'function']));
        $this->assertTrue(FunctionTools::isFunctionTool(['url' => '', 'function' => '0']));
        $this->assertFalse(FunctionTools::isFunctionTool(self::API));
        $this->assertFalse(FunctionTools::isFunctionTool(['url' => 'https://example.com', 'function' => 'return 1;']));
        $this->assertFalse(FunctionTools::isFunctionTool(['function' => '']));
    }

    public function testToolsUnchangedUnlessAllScriptingIsDisabled(): void
    {
        foreach ([null, 'nodejs', 'false', ''] as $setting) {
            config(['df.scripting.disable' => $setting]);
            $this->assertSame($this->config(), FunctionTools::withAvailableTools($this->config()));
            $this->assertSame($this->config()['custom_tools'], $this->envelopeConfig($this->config())['custom_tools']);
            FunctionTools::checkAvailable($this->config()['custom_tools']);
        }
    }

    public function testFunctionToolsAreNotSentWhenAllScriptingIsDisabled(): void
    {
        config(['df.scripting.disable' => 'all']);

        $this->assertSame([self::API], FunctionTools::withAvailableTools($this->config())['custom_tools']);
        $this->assertSame([self::API], $this->envelopeConfig($this->config())['custom_tools']);
        $this->assertSame(['disabled_tools' => []], FunctionTools::withAvailableTools(['disabled_tools' => []]));
    }

    public function testEnabledFunctionToolsAreNotSavedWhenAllScriptingIsDisabled(): void
    {
        config(['df.scripting.disable' => 'true']);

        FunctionTools::checkAvailable([self::API, ['name' => 'x', 'url' => 'https://example.com', 'function' => 'return 1;']]);
        foreach ([false, 'false', 0, '0'] as $off) {
            FunctionTools::checkAvailable([self::FUNCTION + ['enabled' => $off], self::BODY_ONLY + ['enabled' => $off]]);
        }

        foreach ([
            'add_numbers' => self::FUNCTION,
            'body_only'   => self::BODY_ONLY,
            'typed'       => ['name' => 'typed', 'type' => 'function', 'enabled' => true],
        ] as $name => $tool) {
            try {
                FunctionTools::checkAvailable([self::API, $tool]);
                $this->fail("refused: $name");
            } catch (ServiceUnavailableException $ex) {
                $this->assertSame(503, $ex->getStatusCode());
                $this->assertSame(
                    "A function tool ($name) is not available while all scripting is disabled for this instance. " .
                    'Save it with enabled set to false, or remove it.',
                    $ex->getMessage()
                );
            }
        }
    }

    public function testEveryPathToTheDaemonUsesTheAvailableTools(): void
    {
        $client = file_get_contents(__DIR__ . '/../../src/Client/McpDaemonClient.php');
        $this->assertSame(2, substr_count($client, 'FunctionTools::withAvailableTools($config)'));
        $this->assertStringContainsString("'_mcpConfig' => FunctionTools::withAvailableTools(\$config),", $client);

        // before SCM bodies are fetched and lookups for function bodies are resolved
        $stream = file_get_contents(__DIR__ . '/../../src/Http/Controllers/McpStreamController.php');
        $filter = strpos($stream, 'FunctionTools::withAvailableTools($config)');
        $this->assertNotFalse($filter);
        $this->assertLessThan(strpos($stream, '$this->resolveScmFunctionBodies('), $filter);
        $this->assertLessThan(strpos($stream, '$this->extractFunctionSecrets('), $filter);

        // before anything is stored
        $config = file_get_contents(__DIR__ . '/../../src/Models/McpServerConfig.php');
        preg_match('/function setConfig\(.*?\n    }\n/s', $config, $m);
        $this->assertNotEmpty($m);
        $this->assertLessThan(strpos($m[0], 'parent::setConfig('), strpos($m[0], 'FunctionTools::checkAvailable($customTools)'));
    }
}
