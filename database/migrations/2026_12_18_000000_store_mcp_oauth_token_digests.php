<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MCP OAuth grants and authorization codes keep a SHA-256 digest of the access
 * token, refresh token and code (OAuthTokenDigest), and the DreamFactory
 * session token encrypted with the application key. This converts the rows
 * written by earlier versions, so connected MCP clients keep working with the
 * tokens they hold.
 *
 * Idempotent: digests and encrypted values are left as they are.
 */
return new class extends Migration
{
    /** Same as OAuthTokenDigest::PREFIX. */
    private const DIGEST_PREFIX = 'sha256:';

    public function up(): void
    {
        $this->convert('mcp_oauth_access_token', ['access_token', 'refresh_token']);
        $this->convert('mcp_oauth_authorization_code', ['code']);
    }

    /**
     * Digests cannot be turned back into the values they were made from.
     * Earlier versions do not find the converted rows, so MCP clients connect
     * again there; nothing else reads these tables.
     */
    public function down(): void
    {
    }

    /**
     * @param string[] $digestColumns
     *
     * @return int number of rows changed
     */
    public function convert(string $table, array $digestColumns): int
    {
        if (!Schema::hasTable($table)) {
            return 0;
        }

        $changed = 0;
        DB::table($table)->chunkById(200, function ($rows) use ($table, $digestColumns, &$changed) {
            foreach ($rows as $row) {
                $values = [];
                foreach ($digestColumns as $column) {
                    $value = $row->{$column};
                    if ($value !== null && !str_starts_with($value, self::DIGEST_PREFIX)) {
                        $values[$column] = self::DIGEST_PREFIX . hash('sha256', $value);
                    }
                }
                if (!$this->isEncrypted($row->df_session_token)) {
                    $values['df_session_token'] = Crypt::encryptString((string) $row->df_session_token);
                }
                if ($values) {
                    // MySQL servers without explicit_defaults_for_timestamp set the
                    // first TIMESTAMP column to the current time in an UPDATE that omits it.
                    $values['expires_at'] = $row->expires_at;
                    DB::table($table)->where('id', $row->id)->update($values);
                    $changed++;
                }
            }
        });

        return $changed;
    }

    private function isEncrypted(mixed $value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }

        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
