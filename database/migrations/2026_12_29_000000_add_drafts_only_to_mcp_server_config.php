<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The switch by which a System API MCP server only prepares changes and leaves making them to a person. Adds a column only. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mcp_server_config') && !Schema::hasColumn('mcp_server_config', 'drafts_only')) {
            Schema::table('mcp_server_config', function (Blueprint $table) {
                $table->boolean('drafts_only')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mcp_server_config', 'drafts_only')) {
            Schema::table('mcp_server_config', fn (Blueprint $table) => $table->dropColumn('drafts_only'));
        }
    }
};
