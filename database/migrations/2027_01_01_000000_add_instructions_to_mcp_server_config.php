<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an AI client is told when it connects: a text of the administrator's own, whether DreamFactory's guide is sent,
 * and the sentence about data. The defaults leave the text of existing servers as it is. Adds columns only.
 */
return new class extends Migration
{
    private const COLUMNS = ['instructions', 'standard_instructions', 'data_notice'];

    public function up(): void
    {
        if (!Schema::hasTable('mcp_server_config')) {
            return;
        }
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('mcp_server_config', $column)) {
                continue;
            }
            Schema::table('mcp_server_config', fn (Blueprint $table) => $column === 'instructions'
                ? $table->text($column)->nullable()
                : $table->boolean($column)->default($column === 'standard_instructions'));
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('mcp_server_config', $column)) {
                Schema::table('mcp_server_config', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
