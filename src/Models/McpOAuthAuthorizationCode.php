<?php

namespace DreamFactory\Core\McpServer\Models;

use Carbon\Carbon;
use DreamFactory\Core\McpServer\Models\Casts\EncryptedSessionToken;
use DreamFactory\Core\McpServer\Utility\OAuthClientPolicy;
use DreamFactory\Core\McpServer\Utility\OAuthTokenDigest;
use Illuminate\Database\Eloquent\Model;

/**
 * An MCP OAuth authorization code. code holds a digest of the value sent to
 * the client (OAuthTokenDigest), and df_session_token is kept encrypted with
 * the application key.
 */
class McpOAuthAuthorizationCode extends Model
{
    const UPDATED_AT = null;

    protected $table = 'mcp_oauth_authorization_code';

    protected $fillable = [
        'code',
        'client_id',
        'user_id',
        'redirect_uri',
        'code_challenge',
        'code_challenge_method',
        'scope',
        'role_id',
        'app_id',
        'df_session_token',
        'user_email',
        'user_name',
        'expires_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'role_id' => 'integer',
        'app_id' => 'integer',
        'df_session_token' => EncryptedSessionToken::class,
        'expires_at' => 'datetime',
    ];

    protected $hidden = ['df_session_token'];

    /**
     * The code as sent to the client, on the instance that issued it.
     */
    public ?string $plainCode = null;

    /**
     * Code expiration time in minutes
     */
    const CODE_LIFETIME_MINUTES = 10;

    /**
     * Generate a new authorization code
     */
    public static function createCode(array $data): self
    {
        // Clean up expired codes first
        static::cleanExpired();

        $code = bin2hex(random_bytes(32));

        $authCode = static::create([
            'code' => OAuthTokenDigest::of($code),
            'client_id' => $data['client_id'],
            'user_id' => $data['user_id'],
            'redirect_uri' => $data['redirect_uri'],
            'code_challenge' => $data['code_challenge'] ?? null,
            'code_challenge_method' => $data['code_challenge_method'] ?? null,
            'scope' => $data['scope'] ?? null,
            'df_session_token' => $data['df_session_token'],
            'user_email' => $data['user_email'],
            'user_name' => $data['user_name'] ?? null,
            'expires_at' => Carbon::now()->addMinutes(self::CODE_LIFETIME_MINUTES),
        ] + array_filter(
            // Only for a sign-in with a role (SignInRole).
            ['role_id' => $data['role_id'] ?? null, 'app_id' => $data['app_id'] ?? null]
        ));
        $authCode->plainCode = $code;

        return $authCode;
    }

    /**
     * Find and validate an authorization code
     */
    public static function findValidCode(string $code): ?self
    {
        return static::whereIn('code', OAuthTokenDigest::lookupValues($code))
            ->where('expires_at', '>', Carbon::now())
            ->get()
            ->first(fn (self $row) => OAuthTokenDigest::matches($row->code, $code));
    }

    /**
     * Clean up expired authorization codes
     */
    public static function cleanExpired(): int
    {
        return static::where('expires_at', '<', Carbon::now())->delete();
    }

    /**
     * Consume the authorization code (use once and delete)
     */
    public function consume(): bool
    {
        return $this->delete();
    }

    /**
     * Verify PKCE code_verifier against stored code_challenge.
     * S256 only; a code without a challenge has nothing to verify (whether
     * that is acceptable is OAuthClientPolicy::codeExchangeError's call).
     */
    public function verifyCodeChallenge(string $codeVerifier): bool
    {
        if (empty($this->code_challenge)) {
            return true;
        }

        return OAuthClientPolicy::verifyChallenge($this->code_challenge, $this->code_challenge_method, $codeVerifier);
    }

    /**
     * Get the client associated with this code
     */
    public function client()
    {
        return $this->belongsTo(McpOAuthClient::class, 'client_id', 'client_id');
    }
}
