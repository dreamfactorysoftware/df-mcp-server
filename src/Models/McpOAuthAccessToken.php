<?php

namespace DreamFactory\Core\McpServer\Models;

use Carbon\Carbon;
use DreamFactory\Core\McpServer\Models\Casts\EncryptedSessionToken;
use DreamFactory\Core\McpServer\Utility\OAuthTokenDigest;
use Illuminate\Database\Eloquent\Model;

/**
 * An MCP OAuth grant. access_token and refresh_token hold digests of the values
 * issued to the client (OAuthTokenDigest), and df_session_token is kept
 * encrypted with the application key.
 */
class McpOAuthAccessToken extends Model
{
    const UPDATED_AT = null;

    protected $table = 'mcp_oauth_access_token';

    protected $fillable = [
        'access_token',
        'refresh_token',
        'client_id',
        'client_name',
        'user_id',
        'df_session_token',
        'user_email',
        'user_name',
        'scope',
        'role_id',
        'app_id',
        'expires_at',
        'refresh_token_expires_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'role_id' => 'integer',
        'app_id' => 'integer',
        'df_session_token' => EncryptedSessionToken::class,
        'expires_at' => 'datetime',
        'refresh_token_expires_at' => 'datetime',
    ];

    protected $hidden = ['df_session_token'];

    /**
     * The access token as issued to the client, on the instance that issued it.
     */
    public ?string $plainAccessToken = null;

    /**
     * The refresh token as issued to the client, on the instance that issued
     * it or was found by it.
     */
    public ?string $plainRefreshToken = null;

    /**
     * Access token lifetime in hours
     */
    const ACCESS_TOKEN_LIFETIME_HOURS = 1;

    /**
     * Refresh token lifetime in days
     */
    const REFRESH_TOKEN_LIFETIME_DAYS = 7;

    /**
     * Generate a new access token
     */
    public static function createToken(array $data): self
    {
        $accessToken = bin2hex(random_bytes(32));
        $refreshToken = bin2hex(random_bytes(32));

        $token = static::create([
            'access_token' => OAuthTokenDigest::of($accessToken),
            'refresh_token' => OAuthTokenDigest::of($refreshToken),
            'client_id' => $data['client_id'],
            'client_name' => $data['client_name'] ?? null,
            'user_id' => $data['user_id'],
            'df_session_token' => $data['df_session_token'],
            'user_email' => $data['user_email'],
            'user_name' => $data['user_name'] ?? null,
            'scope' => $data['scope'] ?? null,
            'expires_at' => Carbon::now()->addHours(self::ACCESS_TOKEN_LIFETIME_HOURS),
            'refresh_token_expires_at' => Carbon::now()->addDays(self::REFRESH_TOKEN_LIFETIME_DAYS),
        ] + array_filter(
            // Only for a sign-in with a role (SignInRole).
            ['role_id' => $data['role_id'] ?? null, 'app_id' => $data['app_id'] ?? null]
        ));
        $token->plainAccessToken = $accessToken;
        $token->plainRefreshToken = $refreshToken;

        return $token;
    }

    /**
     * Find valid access token
     */
    public static function findValidAccessToken(string $token): ?self
    {
        return static::whereIn('access_token', OAuthTokenDigest::lookupValues($token))
            ->where('expires_at', '>', Carbon::now())
            ->get()
            ->first(fn (self $row) => OAuthTokenDigest::matches($row->access_token, $token));
    }

    /**
     * Find valid refresh token
     */
    public static function findValidRefreshToken(string $token): ?self
    {
        $found = static::whereIn('refresh_token', OAuthTokenDigest::lookupValues($token))
            ->where('refresh_token_expires_at', '>', Carbon::now())
            ->get()
            ->first(fn (self $row) => OAuthTokenDigest::matches($row->refresh_token, $token));
        if ($found) {
            $found->plainRefreshToken = $token;
        }

        return $found;
    }

    /**
     * Refresh the token: a new access token, and with $rotateRefreshToken a
     * new refresh token as well (public clients, which have no secret to
     * bind the refresh token to). The refresh token's expiry is unchanged.
     */
    public function refresh(bool $rotateRefreshToken = false): self
    {
        if ($rotateRefreshToken) {
            $this->plainRefreshToken = bin2hex(random_bytes(32));
            $this->refresh_token = OAuthTokenDigest::of($this->plainRefreshToken);
        } else {
            // A row written by an earlier version holds the refresh token as issued.
            $this->refresh_token = OAuthTokenDigest::storedForm($this->refresh_token);
        }
        if (!EncryptedSessionToken::isEncrypted($this->getRawOriginal('df_session_token'))) {
            // Such a row also keeps the session token unencrypted.
            $this->df_session_token = $this->df_session_token;
        }
        $this->plainAccessToken = bin2hex(random_bytes(32));
        $this->access_token = OAuthTokenDigest::of($this->plainAccessToken);
        $this->expires_at = Carbon::now()->addHours(self::ACCESS_TOKEN_LIFETIME_HOURS);
        // Always write expires_at, even when a refresh within the same second
        // leaves it unchanged: MySQL servers without explicit_defaults_for_timestamp
        // set this column to the current time in an UPDATE that omits it.
        unset($this->original['expires_at']);
        $this->save();

        return $this;
    }

    /**
     * Check if access token is expired
     */
    public function isExpired(): bool
    {
        return Carbon::now()->greaterThan($this->expires_at);
    }

    /**
     * Revoke the token
     */
    public function revoke(): bool
    {
        return $this->delete();
    }

    /**
     * Get the DreamFactory session token (for API calls)
     */
    public function getDfSessionToken(): string
    {
        return $this->df_session_token;
    }

    /**
     * Get the client associated with this token
     */
    public function client()
    {
        return $this->belongsTo(McpOAuthClient::class, 'client_id', 'client_id');
    }
}
