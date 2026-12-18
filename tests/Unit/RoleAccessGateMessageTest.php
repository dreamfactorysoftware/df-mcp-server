<?php

namespace DreamFactory\Core\McpServer\Tests\Unit;

use DreamFactory\Core\McpServer\Utility\RoleAccessGate;
use PHPUnit\Framework\TestCase;

/**
 * Refusal text of the "Require role access" switch: an identity with a role is told the role
 * needs access to the service; a signed-in user without a role for the app in use is told
 * which app and where to assign one.
 */
class RoleAccessGateMessageTest extends TestCase
{
    public function testRoleWithoutGrant(): void
    {
        $this->assertSame(
            "Forbidden: role #5 has no access to MCP service 'mcp_sales'. "
            . 'An administrator must grant the role access to this service before it can connect.',
            RoleAccessGate::composeRefusal('mcp_sales', 5)
        );
    }

    public function testUserWithoutRoleForTheApp(): void
    {
        $missing = "No role is assigned to user 'pat@example.com' for app 'admin', and the app has no default role.";

        $this->assertSame(
            "Forbidden: no access to MCP service 'mcp_sales'. {$missing} The role also needs access to this MCP service.",
            RoleAccessGate::composeRefusal('mcp_sales', null, $missing)
        );
    }

    public function testIdentityWithoutRoleOrExplanation(): void
    {
        $this->assertStringStartsWith(
            "Forbidden: this identity has no access to MCP service 'mcp_sales'.",
            RoleAccessGate::composeRefusal('mcp_sales', null)
        );
    }

    public function testRoleWinsOverExplanation(): void
    {
        $this->assertStringStartsWith(
            "Forbidden: role #5 has no access",
            RoleAccessGate::composeRefusal('mcp_sales', 5, 'unused')
        );
    }

    public function testDenialMessageForASessionWithARole(): void
    {
        $this->bootSession();
        \Session::put('role.id', 5);

        $this->assertStringStartsWith(
            "Forbidden: role #5 has no access to MCP service 'mcp_sales'.",
            RoleAccessGate::denialMessage('mcp_sales')
        );
    }

    public function testDenialMessageForASessionWithoutRoleOrApp(): void
    {
        $this->bootSession();

        $this->assertStringStartsWith(
            "Forbidden: this identity has no access to MCP service 'mcp_sales'.",
            RoleAccessGate::denialMessage('mcp_sales')
        );
    }

    /**
     * Minimal Laravel container with an array session, enough for df-core's Session. Skipped standalone.
     */
    private function bootSession(): void
    {
        if (!class_exists(\Illuminate\Container\Container::class)
            || !class_exists(\DreamFactory\Core\Utility\Session::class)
        ) {
            $this->markTestSkipped('Needs the DreamFactory vendor tree (Illuminate container + df-core Session).');
        }

        $container = new \Illuminate\Container\Container();
        \Illuminate\Container\Container::setInstance($container);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($container);
        $container->instance('config', new \Illuminate\Config\Repository([]));
        $container->instance('session', new \Illuminate\Session\Store(
            'testing',
            new \Illuminate\Session\ArraySessionHandler(120)
        ));
        $container->instance('log', new class {
            public function __call(string $method, array $args): void
            {
            }
        });
        foreach (['Session', 'Cache', 'Config'] as $alias) {
            if (!class_exists($alias, false)) {
                class_alias('Illuminate\\Support\\Facades\\' . $alias, $alias);
            }
        }
    }

    protected function tearDown(): void
    {
        if (class_exists(\Illuminate\Container\Container::class, false)) {
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
            \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
            \Illuminate\Container\Container::setInstance(null);
        }

        parent::tearDown();
    }
}
