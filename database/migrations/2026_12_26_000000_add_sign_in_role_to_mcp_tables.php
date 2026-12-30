<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Signing in with a role: the switch on an MCP service (default false) and,
 * on a sign-in, the role that was chosen with the key that carries it. Both
 * stay null for a sign-in as oneself. Adds columns only.
 */
return new class extends Migration
{
    private const SIGN_INS = ['mcp_oauth_authorization_code', 'mcp_oauth_access_token'];

    public function up(): void
    {
        if (Schema::hasTable('mcp_server_config') && !Schema::hasColumn('mcp_server_config', 'sign_in_role_choice')) {
            Schema::table('mcp_server_config', function (Blueprint $table) {
                $table->boolean('sign_in_role_choice')->default(false);
            });
        }
        foreach (self::SIGN_INS as $name) {
            foreach (['role_id', 'app_id'] as $column) {
                if (Schema::hasTable($name) && !Schema::hasColumn($name, $column)) {
                    Schema::table($name, function (Blueprint $table) use ($column) {
                        $table->unsignedInteger($column)->nullable();
                    });
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::SIGN_INS as $name) {
            if (Schema::hasColumn($name, 'role_id')) {
                // Without the columns these would be sign-ins as the person.
                Schema::getConnection()->table($name)->whereNotNull('role_id')->delete();
            }
            foreach (['role_id', 'app_id'] as $column) {
                if (Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
        if (Schema::hasColumn('mcp_server_config', 'sign_in_role_choice')) {
            Schema::table('mcp_server_config', fn (Blueprint $table) => $table->dropColumn('sign_in_role_choice'));
        }
    }
};
