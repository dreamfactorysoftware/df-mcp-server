<?php

namespace DreamFactory\Core\McpServer\Models\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps the DreamFactory session token of an MCP grant encrypted with the
 * application key (APP_KEY), the way Eloquent's "encrypted" cast does. Rows
 * written by earlier versions hold the token as issued; it is read as it is
 * until the row is written again.
 */
class EncryptedSessionToken implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::decrypt($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : self::encrypt((string) $value);
    }

    public static function encrypt(string $token): string
    {
        return Model::currentEncrypter()->encryptString($token);
    }

    /**
     * The session token in a stored value; a value that is not encrypted is
     * returned as it is.
     */
    public static function decrypt(mixed $stored): ?string
    {
        if ($stored === null) {
            return null;
        }

        try {
            return Model::currentEncrypter()->decryptString((string) $stored);
        } catch (DecryptException) {
            return (string) $stored;
        }
    }

    public static function isEncrypted(mixed $stored): bool
    {
        if (!is_string($stored) || $stored === '') {
            return false;
        }

        try {
            Model::currentEncrypter()->decryptString($stored);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
}
