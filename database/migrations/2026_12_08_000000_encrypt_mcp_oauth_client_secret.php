<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * McpServerConfig now lists oauth_client_secret in $encrypted, so the model
 * decrypts the column on every read. Encrypt the plain-text values already
 * stored. The column becomes TEXT first: an encrypted 64-character secret is
 * about 300 characters and does not fit VARCHAR(255).
 *
 * Safe to run twice: a value that already decrypts is left alone. Soft-deleted
 * rows are included, because the model reads them again on restore.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('mcp_server_config', 'oauth_client_secret')) {
            return;
        }

        Schema::table('mcp_server_config', function (Blueprint $table) {
            $table->text('oauth_client_secret')->nullable()->change();
        });

        $this->rewrite(fn (string $v) => $this->isEncrypted($v) ? null : Crypt::encrypt($v));
    }

    public function down(): void
    {
        if (!Schema::hasColumn('mcp_server_config', 'oauth_client_secret')) {
            return;
        }

        // The column stays TEXT: a plain value fits either type.
        $this->rewrite(fn (string $v) => $this->isEncrypted($v) ? Crypt::decrypt($v) : null);
    }

    /** Apply $change to every stored secret; a null result leaves the row alone. */
    private function rewrite(callable $change): void
    {
        $rows = DB::table('mcp_server_config')
            ->whereNotNull('oauth_client_secret')
            ->where('oauth_client_secret', '<>', '')
            ->get(['service_id', 'oauth_client_secret']);

        foreach ($rows as $row) {
            if (null !== $value = $change((string) $row->oauth_client_secret)) {
                DB::table('mcp_server_config')
                    ->where('service_id', $row->service_id)
                    ->update(['oauth_client_secret' => $value]);
            }
        }
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decrypt($value);

            return true;
        } catch (DecryptException $e) {
            return false;
        }
    }
};
