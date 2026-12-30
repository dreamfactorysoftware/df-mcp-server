<?php

namespace DreamFactory\Core\McpServer\Http\Controllers;

use DreamFactory\Core\Http\Controllers\Controller;
use DreamFactory\Core\McpServer\Models\McpOAuthAccessToken;
use DreamFactory\Core\McpServer\Models\McpOAuthAuthorizationCode;
use DreamFactory\Core\McpServer\Models\McpOAuthClient;
use DreamFactory\Core\McpServer\Models\McpServerConfig;
use DreamFactory\Core\McpServer\Support\SignInRole;
use DreamFactory\Core\McpServer\Utility\OAuthClientPolicy;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Utility\JWTUtilities;
use DreamFactory\Core\Utility\Session as DfSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use ServiceManager;

/**
 * OAuth 2.0 Authorization Server for MCP
 *
 * Implements OAuth 2.0 Authorization Code flow with PKCE support.
 */
class McpOAuthController extends Controller
{
    /**
     * Scopes this MCP authorization server issues. Advertised in both the
     * protected-resource metadata (RFC 9728, where scopes_supported is
     * RECOMMENDED and is consumed by MCP clients to build their scope request)
     * and the authorization-server metadata (RFC 8414), so keep them in one place.
     */
    private const SUPPORTED_SCOPES = ['mcp:tools', 'mcp:resources', 'mcp:prompts'];

    /**
     * Get frontend URL for login redirects
     *
     * Uses the request's base URL (respecting X-Forwarded-* headers from proxies)
     * combined with the frontend path. Can be overridden with DF_FRONTEND_URL.
     */
    private function getFrontendUrl(Request $request): string
    {
        $frontendUrl = env('DF_FRONTEND_URL');
        if ($frontendUrl) {
            return rtrim($frontendUrl, '/');
        }

        $baseUrl = $this->getBaseUrl($request);
        $frontendPath = env('DF_FRONTEND_PATH', '/dreamfactory/dist/#');
        return rtrim($baseUrl . $frontendPath, '/');
    }

    /**
     * OAuth Discovery: Protected Resource Metadata (RFC 9728)
     * GET /mcp/{service}/.well-known/oauth-protected-resource
     */
    public function protectedResourceMetadata(Request $request, string $mcpService)
    {
        $baseUrl = $this->getBaseUrl($request);

        return response()->json([
            'resource' => "{$baseUrl}/mcp/{$mcpService}",
            'authorization_servers' => ["{$baseUrl}/mcp/{$mcpService}"],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => self::SUPPORTED_SCOPES,
        ]);
    }

    /**
     * OAuth Discovery: Authorization Server Metadata (RFC 8414)
     * GET /mcp/{service}/.well-known/oauth-authorization-server
     */
    public function authorizationServerMetadata(Request $request, string $mcpService)
    {
        $baseUrl = $this->getBaseUrl($request);

        return response()->json([
            'issuer' => "{$baseUrl}/mcp/{$mcpService}",
            'authorization_endpoint' => "{$baseUrl}/mcp/{$mcpService}/authorize",
            'token_endpoint' => "{$baseUrl}/mcp/{$mcpService}/token",
            'registration_endpoint' => "{$baseUrl}/mcp/{$mcpService}/register",
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            // 'none' (public client + PKCE) is what dynamic registration hands
            // out; client_secret_post is for clients an administrator configures.
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post'],
            'code_challenge_methods_supported' => [OAuthClientPolicy::S256],
            'scopes_supported' => self::SUPPORTED_SCOPES,
        ]);
    }

    /**
     * Dynamic Client Registration (RFC 7591)
     * POST /mcp/{service}/register
     *
     * Supports MCP client registration for AI assistants like Claude Desktop.
     * Returns pre-configured credentials along with client-provided redirect_uris.
     */
    public function register(Request $request, string $mcpService)
    {
        $serviceConfig = $request->attributes->get('mcp_service_config');

        if (!$serviceConfig || empty($serviceConfig['oauth_client_id'])) {
            return response()->json([
                'error' => 'invalid_request',
                'error_description' => 'OAuth not configured for this MCP service.',
            ], 400);
        }

        $requestedRedirectUris = array_values(array_filter((array) $request->input('redirect_uris', []), 'is_string'));
        $clientName = McpOAuthClient::normalizeClientName($request->input('client_name')) ?? $mcpService;

        // Redirect URIs configured on the service are always allowed.
        $configuredUris = McpServerConfig::normalizeRedirectUris($serviceConfig['redirect_uris'] ?? null);

        // This endpoint is unauthenticated, so caller-supplied redirect_uris are
        // not persisted into the shared client unless they are loopback (native
        // apps, RFC 8252). The registered set is Claude's callbacks, the admin
        // allowlist, and loopback URIs. Anything else is dropped: add it to the
        // service's redirect_uris to allow it.
        $client = McpOAuthClient::findByClientId($serviceConfig['oauth_client_id']);
        $allowedUris = McpOAuthClient::registrableRedirectUris($requestedRedirectUris, $client->redirect_uris ?? [], $configuredUris);
        $dropped = array_values(array_filter($requestedRedirectUris, fn ($uri) => !in_array($uri, $allowedUris, true)));
        if ($dropped) {
            Log::warning('MCP OAuth: registration redirect_uris not in the allowlist were dropped; add them to the service redirect_uris to allow them', [
                'dropped' => $dropped,
                'service' => $mcpService,
            ]);
        }

        // Every client of this service shares one row, so `name` stays the first
        // registrant's. Record this caller's name against the redirect URIs it
        // registered; the token endpoint copies it onto the access token so the
        // request log attributes each token to the client that obtained it.
        $clientNames = McpOAuthClient::withRegisteredName($client->client_names ?? [], $requestedRedirectUris, $allowedUris, $clientName);

        if ($client) {
            $client->update(['redirect_uris' => $allowedUris, 'client_names' => $clientNames]);
        } else {
            McpOAuthClient::create([
                'client_id' => $serviceConfig['oauth_client_id'],
                'client_secret' => $serviceConfig['oauth_client_secret'],
                'name' => $clientName,
                'redirect_uris' => $allowedUris,
                'client_names' => $clientNames,
                'is_active' => true,
            ]);
        }
        $validatedRedirectUris = $allowedUris;

        Log::info('MCP OAuth: Client registration', [
            'client_name' => $clientName,
            'redirect_uris' => array_values($validatedRedirectUris),
            'service' => $mcpService,
        ]);

        // Return registration response per RFC 7591.
        // This endpoint is unauthenticated and every client of the service
        // shares one client_id, so a secret returned here would be handed to
        // anyone who asks. Register a public client instead: no client_secret,
        // token_endpoint_auth_method "none", PKCE S256 required at the token
        // endpoint. The service's configured secret is only for clients an
        // administrator sets up by hand.
        return response()->json([
            'client_id' => $serviceConfig['oauth_client_id'],
            'client_name' => $clientName,
            'redirect_uris' => array_values($validatedRedirectUris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => 'mcp:tools mcp:resources mcp:prompts',
        ]);
    }

    /**
     * Authorization Endpoint - Check for existing session or show login page
     * GET /mcp/{service}/authorize
     */
    public function authorizeGet(Request $request, string $mcpService)
    {
        $clientId = $request->query('client_id');
        $redirectUri = $request->query('redirect_uri');
        $state = $request->query('state');
        $codeChallenge = $request->query('code_challenge');
        $codeChallengeMethod = $request->query('code_challenge_method', 'plain');
        $responseType = $request->query('response_type', 'code');
        $scope = $request->query('scope', implode(' ', self::SUPPORTED_SCOPES));

        // Validate response_type
        if ($responseType !== 'code') {
            return $this->errorResponse('unsupported_response_type', 'Only code response type is supported');
        }

        // PKCE: a challenge, if sent, must be S256 (plain adds nothing). With
        // no challenge the token endpoint will demand the client_secret, which
        // dynamically registered clients never receive.
        if ($pkceError = OAuthClientPolicy::challengeError($codeChallenge, $codeChallengeMethod)) {
            return $this->errorResponse('invalid_request', $pkceError);
        }
        if (empty($codeChallenge)) {
            $codeChallenge = null;
            $codeChallengeMethod = null;
        }

        // Validate client_id is provided
        if (empty($clientId)) {
            return $this->errorResponse('invalid_request', 'Missing client_id');
        }

        // Get service config and validate client_id matches
        $serviceConfig = $request->attributes->get('mcp_service_config');
        if (!$serviceConfig) {
            return $this->errorResponse('server_error', 'MCP service not found');
        }

        // Validate client_id matches configured OAuth client
        if (empty($serviceConfig['oauth_client_id'])) {
            return $this->errorResponse('server_error', 'OAuth not configured for this service');
        }

        if ($clientId !== $serviceConfig['oauth_client_id']) {
            Log::warning('MCP OAuth: Invalid client_id', [
                'provided' => $clientId,
                'expected' => $serviceConfig['oauth_client_id'],
                'service' => $mcpService,
            ]);
            return $this->errorResponse('invalid_client', 'Invalid client_id');
        }

        // Validate redirect URI is present BEFORE any client lookup/creation —
        // otherwise an attacker can race the auto-create path to register
        // their own redirect_uri before the legit client.
        if (empty($redirectUri)) {
            return $this->errorResponse('invalid_request', 'Missing redirect_uri');
        }

        // Restrict scheme to http/https. Without this, javascript:, data:,
        // file://, and other schemes would be accepted as long as they passed
        // the registered-list check below.
        $parsed = parse_url($redirectUri);
        $scheme = $parsed['scheme'] ?? '';
        if (!in_array($scheme, ['http', 'https'], true)) {
            Log::warning('MCP OAuth: redirect_uri rejected (unsupported scheme)', [
                'provided' => $redirectUri,
                'scheme'   => $scheme,
                'service'  => $mcpService,
            ]);
            return $this->errorResponse('invalid_request', 'redirect_uri scheme must be http or https');
        }

        // Redirect URIs configured on the service are always allowed, no matter
        // which client registered first. This is the escape hatch for clients
        // that do not perform dynamic registration (e.g. Mistral Vibe), which
        // would otherwise be locked out by whichever client authorized first.
        $configuredUris = McpServerConfig::normalizeRedirectUris($serviceConfig['redirect_uris'] ?? null);

        // Ensure client exists in the OAuth clients table (for foreign key constraints)
        $client = McpOAuthClient::findByClientId($clientId);
        if (!$client) {
            // Create the client entry for the pre-configured credentials. When an
            // admin has configured an allowlist, seed from that instead of trusting
            // whichever client happens to authorize first.
            $client = McpOAuthClient::create([
                'client_id' => $clientId,
                'client_secret' => $serviceConfig['oauth_client_secret'],
                'name' => $mcpService,
                'redirect_uris' => !empty($configuredUris) ? $configuredUris : [$redirectUri],
                'is_active' => true,
            ]);
        }

        // Delegate to the model's strict origin-matching helper. It handles
        // the empty-registered-list case (returns true to allow first-time
        // dynamic registration) but rejects any redirect_uri whose origin
        // does not exactly match a registered entry.
        if (!$client->isValidRedirectUri($redirectUri, $configuredUris)) {
            Log::warning('MCP OAuth: redirect_uri not registered', [
                'provided'   => $redirectUri,
                'registered' => $client->redirect_uris ?? [],
                'configured' => $configuredUris,
                'service'    => $mcpService,
            ]);
            return $this->errorResponse('invalid_request', 'redirect_uri is not registered for this client');
        }

        // ============================================================
        // SSO CHECK: Try to find existing DreamFactory session
        // If user is already logged in, skip the login page entirely
        // ============================================================
        $existingSession = $this->getExistingDfSession($request);
        if ($existingSession) {
            Log::info('MCP OAuth: Found existing DF session, skipping login page', [
                'user_id' => $existingSession['id'],
                'email' => $existingSession['email'],
            ]);

            // User is already authenticated - generate code and redirect immediately
            $grant = [
                'client_id' => $clientId,
                'user_id' => $existingSession['id'],
                'redirect_uri' => $redirectUri,
                'code_challenge' => $codeChallenge,
                'code_challenge_method' => $codeChallengeMethod,
                'scope' => $scope,
                'df_session_token' => $existingSession['session_token'],
                'user_email' => $existingSession['email'],
                'user_name' => $existingSession['name'] ?? $existingSession['first_name'] ?? null,
            ];
            if ($choose = $this->roleChoiceUrl($request, $mcpService, $grant, $state)) {
                return redirect($choose);
            }
            $authCode = McpOAuthAuthorizationCode::createCode($grant);

            // Build redirect URL back to the client
            $redirectParams = ['code' => $authCode->plainCode];
            if (!empty($state)) {
                $redirectParams['state'] = $state;
            }

            $redirectUrl = $this->buildRedirectUrl($redirectUri, $redirectParams);

            return response()->view('mcp::mcp-auth-success', [
                'redirectUrl' => $redirectUrl,
            ])->withHeaders([
                'Referrer-Policy' => 'no-referrer',
            ]);
        }

        // ============================================================
        // No existing session - redirect to login page
        // ============================================================

        // Generate internal state for tracking
        $authState = bin2hex(random_bytes(16));

        // Store pending authorization in cache
        $pendingKey = 'mcp_oauth_pending_' . $authState;
        cache()->put($pendingKey, [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => $codeChallengeMethod,
            'scope' => $scope,
            'service' => $mcpService,
        ], now()->addMinutes(10));

        $baseUrl = $this->getBaseUrl($request);

        // ============================================================
        // Auto OAuth service: skip the login page entirely and kick off
        // a DreamFactory OAuth provider directly. The provider redirects
        // back to /mcp/{service}/oauth-complete with ?session_token=... ,
        // and we pre-seed ?state=<authState> so oauthComplete can look up
        // the pending record it just cached above.
        // ============================================================
        if (!empty($serviceConfig['auto_oauth_service'])) {
            $oauthServiceName = strtolower($serviceConfig['auto_oauth_service']);
            $redirectBack = "{$baseUrl}/mcp/{$mcpService}/oauth-complete?state=" . urlencode($authState);
            $dfOAuthUrl = "{$baseUrl}/api/v2/user/session?service={$oauthServiceName}&redirect=" . urlencode($redirectBack);

            Log::info('MCP OAuth: Redirecting to auto OAuth service', [
                'oauth_service' => $oauthServiceName,
                'service' => $mcpService,
            ]);

            return redirect($dfOAuthUrl);
        }

        // ============================================================
        // Check for custom login URL configuration
        // ============================================================
        if (!empty($serviceConfig['custom_login_url'])) {
            // Validate the custom login URL
            if (!McpServerConfig::isValidCustomLoginUrl($serviceConfig['custom_login_url'])) {
                Log::error('MCP OAuth: Invalid custom login URL', [
                    'url' => $serviceConfig['custom_login_url'],
                    'service' => $mcpService,
                ]);
                return $this->errorResponse('server_error', 'Invalid custom login URL configuration');
            }

            // Get available OAuth services to pass to custom login page
            $oauthServices = $this->getAvailableOAuthServices();

            // Redirect to custom login page with OAuth params
            $customLoginUrl = $this->buildRedirectUrl($serviceConfig['custom_login_url'], [
                'client_id' => $clientId,
                'redirect_uri' => $redirectUri,
                'state' => $authState,
                'code_challenge' => $codeChallenge,
                'code_challenge_method' => $codeChallengeMethod,
                'scope' => $scope,
                'original_state' => $state,
                'service' => $mcpService,
                'login_url' => "{$baseUrl}/mcp/{$mcpService}/login",
                'oauth_services' => !empty($oauthServices) ? base64_encode(json_encode($oauthServices)) : '',
                'oauth_callback_base' => "{$baseUrl}/mcp/{$mcpService}/oauth-complete",
            ]);

            Log::info('MCP OAuth: Redirecting to custom login page', [
                'custom_url' => $serviceConfig['custom_login_url'],
                'service' => $mcpService,
            ]);

            return redirect($customLoginUrl);
        }

        // ============================================================
        // Default: Redirect to DreamFactory login
        // ============================================================

        // Build the callback URL that DF will redirect to after login
        $callbackUrl = "{$baseUrl}/mcp/{$mcpService}/oauth-callback?auth_state={$authState}";

        // Redirect to DreamFactory's main login page with redirect parameter
        // DF login should redirect back to our callback after successful authentication
        $dfLoginUrl = $this->getFrontendUrl($request) . "/auth/login?redirect=" . urlencode($callbackUrl);

        return redirect($dfLoginUrl);
    }

    /**
     * Handle login form submission
     * POST /mcp/{service}/login
     */
    public function login(Request $request, string $mcpService)
    {
        $email = $request->input('email');
        $password = $request->input('password');
        $state = $request->input('state');
        $clientId = $request->input('client_id');
        $redirectUri = $request->input('redirect_uri');
        $codeChallenge = $request->input('code_challenge');
        $codeChallengeMethod = $request->input('code_challenge_method', 'S256');
        $scope = $request->input('scope', 'mcp:tools mcp:resources mcp:prompts');

        if (empty($email) || empty($password)) {
            return $this->errorResponse('invalid_request', 'Email and password are required');
        }

        // The form posts the PKCE challenge back from the browser: hold it to
        // the same rule as authorizeGet.
        if ($pkceError = OAuthClientPolicy::challengeError($codeChallenge, $codeChallengeMethod)) {
            return $this->errorResponse('invalid_request', $pkceError);
        }
        if (empty($codeChallenge)) {
            $codeChallenge = null;
            $codeChallengeMethod = null;
        }

        // Validate client_id and redirect_uri BEFORE issuing an authorization
        // code, exactly as authorizeGet does. The form posts them back from the
        // browser, so without this a code could be delivered to any origin.
        $serviceConfig = $request->attributes->get('mcp_service_config');
        if (!$serviceConfig || empty($serviceConfig['oauth_client_id']) || !is_string($clientId) || $clientId !== $serviceConfig['oauth_client_id']) {
            return $this->errorResponse('invalid_client', 'Invalid client_id');
        }
        if (empty($redirectUri) || !is_string($redirectUri)) {
            return $this->errorResponse('invalid_request', 'Missing redirect_uri');
        }
        if (!in_array(parse_url($redirectUri, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return $this->errorResponse('invalid_request', 'redirect_uri scheme must be http or https');
        }
        $configuredUris = McpServerConfig::normalizeRedirectUris($serviceConfig['redirect_uris'] ?? null);
        $client = McpOAuthClient::findByClientId($clientId);
        if (!$client || !$client->isValidRedirectUri($redirectUri, $configuredUris)) {
            Log::warning('MCP OAuth login: redirect_uri not registered', [
                'provided' => $redirectUri,
                'service'  => $mcpService,
            ]);
            return $this->errorResponse('invalid_request', 'redirect_uri is not registered for this client');
        }

        // Authenticate against DreamFactory
        try {
            $dfSession = $this->authenticateWithDreamFactory($email, $password);
        } catch (\Exception $e) {
            Log::error('MCP OAuth login failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('access_denied', 'Invalid credentials');
        }

        // Generate authorization code
        $grant = [
            'client_id' => $clientId,
            'user_id' => $dfSession['id'],
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => $codeChallengeMethod,
            'scope' => $scope,
            'df_session_token' => $dfSession['session_token'],
            'user_email' => $dfSession['email'],
            'user_name' => $dfSession['name'] ?? null,
        ];
        $pending = empty($state) ? null : cache()->get('mcp_oauth_pending_' . $state);
        if ($choose = $this->roleChoiceUrl($request, $mcpService, $grant, $pending['state'] ?? null)) {
            cache()->forget('mcp_oauth_pending_' . $state);

            return redirect($choose);
        }
        $authCode = McpOAuthAuthorizationCode::createCode($grant);

        // Build redirect URL
        $redirectParams = ['code' => $authCode->plainCode];
        if (!empty($state)) {
            // Get original state from pending authorization
            $pendingKey = 'mcp_oauth_pending_' . $state;
            if ($pending && !empty($pending['state'])) {
                $redirectParams['state'] = $pending['state'];
            }
            cache()->forget($pendingKey);
        }

        $redirectUrl = $this->buildRedirectUrl($redirectUri, $redirectParams);

        return response()->view('mcp::mcp-auth-success', [
            'redirectUrl' => $redirectUrl,
        ])->withHeaders([
            // session_token may have arrived via URL query (redirect target).
            // Prevent the URL — and any embedded token — from leaking via
            // Referer on outbound navigation from this success page.
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Handle OAuth callback after DreamFactory login
     * GET /mcp/{service}/oauth-callback
     *
     * This is called after user logs in via DreamFactory's main login page.
     * At this point, the user should have a valid DF session.
     */
    public function oauthCallback(Request $request, string $mcpService)
    {
        $authState = $request->query('auth_state');
        $sessionTokenFromUrl = $request->query('session_token'); // Token passed in URL from DF login

        if (empty($authState)) {
            return $this->errorResponse('invalid_request', 'Missing auth_state parameter');
        }

        // Retrieve pending authorization
        $pendingKey = 'mcp_oauth_pending_' . $authState;
        $pending = cache()->get($pendingKey);

        if (!$pending) {
            return $this->errorResponse('invalid_request', 'Authorization session expired. Please try again.');
        }

        // Try to get the session - check URL param first, then cookies/headers
        $existingSession = null;

        // If token passed in URL (from DF login redirect), validate it directly
        if ($sessionTokenFromUrl) {
            try {
                $existingSession = $this->validateDreamFactorySession($sessionTokenFromUrl);
                $existingSession['session_token'] = $sessionTokenFromUrl;
            } catch (\Exception $e) {
                Log::debug('MCP OAuth: Session token from URL validation failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Fallback to cookie/header check
        if (!$existingSession) {
            $existingSession = $this->getExistingDfSession($request);
        }

        if (!$existingSession) {
            // User still not authenticated - redirect back to DF login
            $baseUrl = $this->getBaseUrl($request);
            $callbackUrl = "{$baseUrl}/mcp/{$mcpService}/oauth-callback?auth_state={$authState}";
            $dfLoginUrl = $this->getFrontendUrl($request) . "/auth/login?redirect=" . urlencode($callbackUrl);

            return redirect($dfLoginUrl);
        }

        // User is authenticated - generate authorization code
        $grant = [
            'client_id' => $pending['client_id'],
            'user_id' => $existingSession['id'],
            'redirect_uri' => $pending['redirect_uri'],
            'code_challenge' => $pending['code_challenge'],
            'code_challenge_method' => $pending['code_challenge_method'] ?: 'S256',
            'scope' => $pending['scope'] ?? 'mcp:tools mcp:resources mcp:prompts',
            'df_session_token' => $existingSession['session_token'],
            'user_email' => $existingSession['email'],
            'user_name' => $existingSession['name'] ?? $existingSession['first_name'] ?? null,
        ];

        // Clean up pending authorization
        cache()->forget($pendingKey);

        if ($choose = $this->roleChoiceUrl($request, $mcpService, $grant, $pending['state'] ?? null)) {
            return redirect($choose);
        }
        $authCode = McpOAuthAuthorizationCode::createCode($grant);

        // Build redirect URL back to the original client
        $redirectParams = ['code' => $authCode->plainCode];
        if (!empty($pending['state'])) {
            $redirectParams['state'] = $pending['state'];
        }

        $redirectUrl = $this->buildRedirectUrl($pending['redirect_uri'], $redirectParams);

        return response()->view('mcp::mcp-auth-success', [
            'redirectUrl' => $redirectUrl,
        ])->withHeaders([
            // session_token may have arrived via URL query (redirect target).
            // Prevent the URL — and any embedded token — from leaking via
            // Referer on outbound navigation from this success page.
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Handle OAuth completion from DreamFactory OAuth redirect
     * GET /mcp/{service}/oauth-complete
     *
     * This endpoint receives the session_token from DF OAuth redirect
     * and completes the MCP OAuth authorization flow.
     */
    public function oauthComplete(Request $request, string $mcpService)
    {
        $sessionToken = $request->query('session_token');
        $state = $request->query('state');

        if (empty($sessionToken)) {
            return $this->errorResponse('invalid_request', 'Missing session_token from OAuth provider');
        }

        if (empty($state)) {
            return $this->errorResponse('invalid_request', 'Missing state parameter');
        }

        // Retrieve pending authorization from cache
        $pendingKey = 'mcp_oauth_pending_' . $state;
        $pending = cache()->get($pendingKey);

        if (!$pending) {
            return $this->errorResponse('invalid_request', 'Authorization session expired. Please try again.');
        }

        // Validate session token with DreamFactory
        try {
            $dfSession = $this->validateDreamFactorySession($sessionToken);
            $dfSession['session_token'] = $sessionToken;
        } catch (\Exception $e) {
            Log::error('MCP OAuth oauth-complete failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('access_denied', 'Invalid or expired session token');
        }

        // Generate authorization code
        $grant = [
            'client_id' => $pending['client_id'],
            'user_id' => $dfSession['id'],
            'redirect_uri' => $pending['redirect_uri'],
            'code_challenge' => $pending['code_challenge'],
            'code_challenge_method' => $pending['code_challenge_method'] ?? 'S256',
            'scope' => $pending['scope'] ?? 'mcp:tools mcp:resources mcp:prompts',
            'df_session_token' => $sessionToken,
            'user_email' => $dfSession['email'],
            'user_name' => $dfSession['name'] ?? $dfSession['first_name'] ?? null,
        ];

        // Clean up pending authorization
        cache()->forget($pendingKey);

        if ($choose = $this->roleChoiceUrl($request, $mcpService, $grant, $pending['state'] ?? null)) {
            return redirect($choose);
        }
        $authCode = McpOAuthAuthorizationCode::createCode($grant);

        // Build redirect URL back to the original client
        $redirectParams = ['code' => $authCode->plainCode];
        if (!empty($pending['state'])) {
            $redirectParams['state'] = $pending['state'];
        }

        $redirectUrl = $this->buildRedirectUrl($pending['redirect_uri'], $redirectParams);

        Log::info('MCP OAuth: OAuth complete, redirecting to client', [
            'redirect_uri' => $pending['redirect_uri'],
            'user_email' => $dfSession['email'],
        ]);

        return response()->view('mcp::mcp-auth-success', [
            'redirectUrl' => $redirectUrl,
        ])->withHeaders([
            // session_token may have arrived via URL query (redirect target).
            // Prevent the URL — and any embedded token — from leaking via
            // Referer on outbound navigation from this success page.
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Handle DreamFactory session token callback
     * POST /mcp/{service}/df-callback
     */
    public function dfCallback(Request $request, string $mcpService)
    {
        $sessionToken = $request->input('session_token');
        $state = $request->input('state');
        $clientId = $request->input('client_id');
        $redirectUri = $request->input('redirect_uri');
        $codeChallenge = $request->input('code_challenge');
        $originalState = $request->input('original_state');
        $scope = $request->input('scope', 'mcp:tools mcp:resources mcp:prompts');

        if (empty($sessionToken)) {
            return response()->json([
                'error' => 'invalid_request',
                'error_description' => 'Missing session_token',
            ], 400);
        }

        // The custom login page posts the challenge back; this endpoint always
        // stores it as S256, so it must be a well-formed S256 challenge.
        if ($pkceError = OAuthClientPolicy::challengeError($codeChallenge, OAuthClientPolicy::S256)) {
            return response()->json([
                'error' => 'invalid_request',
                'error_description' => $pkceError,
            ], 400);
        }
        if (empty($codeChallenge)) {
            $codeChallenge = null;
        }

        // Reject empty / non-http(s) redirect_uri before any code is minted.
        // Without this an attacker with a valid DF session can mint an
        // authorization code bound to any URL (open redirect / code theft).
        if (empty($redirectUri)) {
            return response()->json([
                'error' => 'invalid_request',
                'error_description' => 'Missing redirect_uri',
            ], 400);
        }
        $parsed = parse_url($redirectUri);
        $scheme = $parsed['scheme'] ?? '';
        if (!in_array($scheme, ['http', 'https'], true)) {
            Log::warning('MCP OAuth df-callback: redirect_uri rejected (unsupported scheme)', [
                'provided' => $redirectUri,
                'scheme'   => $scheme,
                'service'  => $mcpService,
            ]);
            return response()->json([
                'error' => 'invalid_request',
                'error_description' => 'redirect_uri scheme must be http or https',
            ], 400);
        }

        // Resolve client_id and verify the redirect_uri origin is registered.
        if (empty($clientId)) {
            return response()->json([
                'error' => 'invalid_request',
                'error_description' => 'Missing client_id',
            ], 400);
        }
        $client = McpOAuthClient::findByClientId($clientId);
        if (!$client) {
            Log::warning('MCP OAuth df-callback: unknown client_id', [
                'client_id' => $clientId,
                'service'   => $mcpService,
            ]);
            return response()->json([
                'error' => 'invalid_client',
                'error_description' => 'Unknown client_id',
            ], 400);
        }
        if (!$client->isValidRedirectUri($redirectUri)) {
            Log::warning('MCP OAuth df-callback: redirect_uri not registered', [
                'provided'   => $redirectUri,
                'registered' => $client->redirect_uris ?? [],
                'service'    => $mcpService,
            ]);
            return response()->json([
                'error' => 'invalid_request',
                'error_description' => 'redirect_uri is not registered for this client',
            ], 400);
        }

        // Validate session token with DreamFactory
        try {
            $dfSession = $this->validateDreamFactorySession($sessionToken);
        } catch (\Exception $e) {
            Log::error('MCP OAuth df-callback failed', ['error' => $e->getMessage()]);
            return response()->json([
                'error' => 'invalid_token',
                'error_description' => 'Invalid or expired session token',
            ], 401);
        }

        // Generate authorization code
        $grant = [
            'client_id' => $clientId,
            'user_id' => $dfSession['id'],
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => $codeChallenge !== null ? OAuthClientPolicy::S256 : null,
            'scope' => $scope,
            'df_session_token' => $sessionToken,
            'user_email' => $dfSession['email'],
            'user_name' => $dfSession['name'] ?? null,
        ];
        if ($choose = $this->roleChoiceUrl($request, $mcpService, $grant, $originalState)) {
            return response()->json(['redirect' => $choose]);
        }
        $authCode = McpOAuthAuthorizationCode::createCode($grant);

        // Build redirect URL
        $redirectParams = ['code' => $authCode->plainCode];
        if (!empty($originalState)) {
            $redirectParams['state'] = $originalState;
        }

        $redirectUrl = $this->buildRedirectUrl($redirectUri, $redirectParams);

        return response()->json([
            'redirect' => $redirectUrl,
        ]);
    }

    /**
     * The page that asks an administrator what the client may do, when the
     * service offers that choice (SignInRole) and this person has it; null
     * otherwise. The sign-in waits for the answer under a one-time ticket.
     */
    private function roleChoiceUrl(Request $request, string $mcpService, array $grant, $state): ?string
    {
        if (!SignInRole::offered(
            $request->attributes->get('mcp_service_config'),
            $request->attributes->get('mcp_service_type')
        ) || !SignInRole::mayChoose((int) $grant['user_id'])) {
            return null;
        }

        $ticket = bin2hex(random_bytes(32));
        cache()->put(self::ticketKey($ticket), encrypt([
            'service' => $mcpService,
            'grant'   => $grant,
            'state'   => $state,
        ]), now()->addMinutes(10));

        return $this->getBaseUrl($request) . "/mcp/{$mcpService}/connect-as?ticket={$ticket}";
    }

    private static function ticketKey(string $ticket): string
    {
        return 'mcp_oauth_connect_as_' . hash('sha256', $ticket);
    }

    /**
     * Connect as a role or as oneself
     * GET  /mcp/{service}/connect-as   the question
     * POST /mcp/{service}/connect-as   the answer: connect_as = app id of the key, or "administrator"
     */
    public function connectAs(Request $request, string $mcpService)
    {
        $ticket = $request->input('ticket');
        $answer = $request->isMethod('POST');
        $key = is_string($ticket) ? self::ticketKey($ticket) : null;
        // An answer uses the ticket up.
        $stored = $key === null ? null : ($answer ? cache()->pull($key) : cache()->get($key));
        $waiting = $stored ? decrypt($stored) : null;
        if (!$waiting || $waiting['service'] !== $mcpService) {
            return $this->errorResponse('invalid_request', 'Authorization session expired. Please try again.');
        }

        $grant = $waiting['grant'];
        $serviceId = (int) $request->attributes->get('mcp_service_id');
        if (!SignInRole::mayChoose((int) $grant['user_id'])) {
            return $this->errorResponse('access_denied', 'This account can no longer choose a role. Please sign in again.');
        }
        $choices = SignInRole::choices($serviceId);

        if (!$answer) {
            $client = McpOAuthClient::findByClientId($grant['client_id']);

            return response()->view('mcp::mcp-sign-in-role', [
                'action'  => $this->getBaseUrl($request) . "/mcp/{$mcpService}/connect-as",
                'server'  => $mcpService,
                'client'  => $client?->registeredNameFor($grant['redirect_uri']) ?? parse_url($grant['redirect_uri'], PHP_URL_HOST),
                'email'   => $grant['user_email'],
                'choices' => $choices,
                'oneself' => SignInRole::ONESELF,
                'ticket'  => $ticket,
            ])->withHeaders([
                'Referrer-Policy' => 'no-referrer',
                'Cache-Control' => 'no-store',
                'X-Frame-Options' => 'DENY',
                'Content-Security-Policy' => "frame-ancestors 'none'",
            ]);
        }

        $connectAs = $request->input('connect_as');
        if ($connectAs !== SignInRole::ONESELF) {
            $choice = is_string($connectAs) && ctype_digit($connectAs) ? ($choices[(int) $connectAs] ?? null) : null;
            if ($choice === null) {
                return $this->errorResponse('invalid_request', 'This role is not available for this server any more. Please try again.');
            }
            $grant['role_id'] = $choice['role_id'];
            $grant['app_id'] = $choice['app_id'];
        }

        $authCode = McpOAuthAuthorizationCode::createCode($grant);
        $redirectParams = ['code' => $authCode->plainCode];
        if (!empty($waiting['state'])) {
            $redirectParams['state'] = $waiting['state'];
        }

        return response()->view('mcp::mcp-auth-success', [
            'redirectUrl' => $this->buildRedirectUrl($grant['redirect_uri'], $redirectParams),
        ])->withHeaders([
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Token Endpoint
     * POST /mcp/{service}/token
     */
    public function token(Request $request, string $mcpService)
    {
        Log::info('OAuth token request', [
            'grant_type' => $request->input('grant_type'),
            'code' => $request->input('code') ? substr($request->input('code'), 0, 20) . '...' : null,
            'redirect_uri' => $request->input('redirect_uri'),
            'client_id' => $request->input('client_id'),
            'client_secret' => $request->input('client_secret') ? 'present' : 'missing',
            'code_verifier' => $request->input('code_verifier') ? 'present' : 'missing',
        ]);

        $grantType = $request->input('grant_type');

        if ($grantType === 'authorization_code') {
            return $this->handleAuthorizationCodeGrant($request, $mcpService);
        } elseif ($grantType === 'refresh_token') {
            return $this->handleRefreshTokenGrant($request, $mcpService);
        }

        return $this->tokenErrorResponse('unsupported_grant_type', 'Unsupported grant type');
    }


    /**
     * Handle authorization_code grant
     */
    private function handleAuthorizationCodeGrant(Request $request, string $mcpService)
    {
        $code = $request->input('code');
        $redirectUri = $request->input('redirect_uri');
        $clientId = $request->input('client_id');
        $clientSecret = $request->input('client_secret');
        $codeVerifier = $request->input('code_verifier');

        if (empty($code)) {
            Log::warning('OAuth token: Missing code');
            return $this->tokenErrorResponse('invalid_request', 'Missing code');
        }

        // Get service config and validate client credentials
        $serviceConfig = $request->attributes->get('mcp_service_config');
        if (!$serviceConfig || empty($serviceConfig['oauth_client_id'])) {
            return $this->tokenErrorResponse('server_error', 'OAuth not configured for this service');
        }

        // Validate client_id
        if (empty($clientId) || !hash_equals((string) $serviceConfig['oauth_client_id'], (string) $clientId)) {
            Log::warning('OAuth token: Invalid client_id', [
                'provided' => $clientId,
                'service' => $mcpService,
            ]);
            return $this->tokenErrorResponse('invalid_client', 'Invalid client_id');
        }

        // Client authentication: no secret = public client (dynamic
        // registration hands out none), which must use PKCE; a secret, if
        // sent, must be the configured one.
        $clientAuth = OAuthClientPolicy::clientAuth($clientSecret, $serviceConfig['oauth_client_secret'] ?? null);
        if ($clientAuth === OAuthClientPolicy::AUTH_INVALID) {
            Log::warning('OAuth token: Invalid client_secret', [
                'service' => $mcpService,
            ]);
            return $this->tokenErrorResponse('invalid_client', 'Invalid client_secret');
        }

        // Find and validate code
        $authCode = McpOAuthAuthorizationCode::findValidCode($code);
        if (!$authCode) {
            Log::warning('OAuth token: Invalid or expired code', ['code' => substr($code, 0, 20) . '...']);
            return $this->tokenErrorResponse('invalid_grant', 'Invalid or expired authorization code');
        }

        Log::info('OAuth token: Found auth code', [
            'stored_client_id' => $authCode->client_id,
            'request_client_id' => $clientId,
            'stored_redirect_uri' => $authCode->redirect_uri,
            'request_redirect_uri' => $redirectUri,
            'has_code_challenge' => !empty($authCode->code_challenge),
        ]);

        // Verify client matches the auth code
        if ($authCode->client_id !== $clientId) {
            Log::warning('OAuth token: Client mismatch with auth code');
            $authCode->consume();
            return $this->tokenErrorResponse('invalid_grant', 'Client mismatch');
        }

        // Verify redirect URI
        if ($authCode->redirect_uri !== $redirectUri) {
            Log::warning('OAuth token: Redirect URI mismatch', [
                'stored' => $authCode->redirect_uri,
                'request' => $redirectUri,
            ]);
            $authCode->consume();
            return $this->tokenErrorResponse('invalid_grant', 'Redirect URI mismatch');
        }

        // Verify PKCE: S256 only, and mandatory for public clients
        $pkceError = OAuthClientPolicy::codeExchangeError(
            $clientAuth,
            $authCode->code_challenge,
            $authCode->code_challenge_method,
            $codeVerifier
        );
        if ($pkceError !== null) {
            Log::warning('OAuth token: PKCE verification failed', [
                'reason' => $pkceError,
                'client_auth' => $clientAuth,
                'service' => $mcpService,
            ]);
            $authCode->consume();
            return $this->tokenErrorResponse('invalid_grant', $pkceError);
        }

        // Create access token, named for the client that registered the
        // redirect URI this code was issued to (null: log falls back to the row's name)
        $accessToken = McpOAuthAccessToken::createToken([
            'client_id' => $authCode->client_id,
            'client_name' => McpOAuthClient::findByClientId($authCode->client_id)?->registeredNameFor($authCode->redirect_uri),
            'user_id' => $authCode->user_id,
            'df_session_token' => $authCode->df_session_token,
            'user_email' => $authCode->user_email,
            'user_name' => $authCode->user_name,
            'scope' => $authCode->scope ?? 'mcp:tools mcp:resources mcp:prompts',
            'role_id' => $authCode->role_id,
            'app_id' => $authCode->app_id,
        ]);

        // Consume the authorization code
        $authCode->consume();

        $tokenResponse = [
            'access_token' => $accessToken->plainAccessToken,
            'token_type' => 'Bearer',
            'expires_in' => McpOAuthAccessToken::ACCESS_TOKEN_LIFETIME_HOURS * 3600,
            'refresh_token' => $accessToken->plainRefreshToken,
        ];

        if (!empty($accessToken->scope)) {
            $tokenResponse['scope'] = $accessToken->scope;
        }

        return response()->json($tokenResponse);
    }

    /**
     * Handle refresh_token grant
     */
    private function handleRefreshTokenGrant(Request $request, string $mcpService)
    {
        $refreshToken = $request->input('refresh_token');
        $clientId = $request->input('client_id');
        $clientSecret = $request->input('client_secret');

        if (empty($refreshToken)) {
            return $this->tokenErrorResponse('invalid_request', 'Missing refresh_token');
        }

        // Get service config and validate client credentials
        $serviceConfig = $request->attributes->get('mcp_service_config');
        if (!$serviceConfig || empty($serviceConfig['oauth_client_id'])) {
            return $this->tokenErrorResponse('server_error', 'OAuth not configured for this service');
        }

        // Validate client_id
        if (empty($clientId) || $clientId !== $serviceConfig['oauth_client_id']) {
            return $this->tokenErrorResponse('invalid_client', 'Invalid client_id');
        }

        // A secret, if sent, must be the configured one. Public clients send
        // none: their refresh token is the credential, so it is rotated below.
        $clientAuth = OAuthClientPolicy::clientAuth($clientSecret, $serviceConfig['oauth_client_secret'] ?? null);
        if ($clientAuth === OAuthClientPolicy::AUTH_INVALID) {
            return $this->tokenErrorResponse('invalid_client', 'Invalid client_secret');
        }

        $token = McpOAuthAccessToken::findValidRefreshToken($refreshToken);
        if (!$token) {
            return $this->tokenErrorResponse('invalid_grant', 'Invalid or expired refresh token');
        }

        // Verify client matches token
        if ($token->client_id !== $clientId) {
            return $this->tokenErrorResponse('invalid_grant', 'Client mismatch');
        }

        // Validate DreamFactory session is still valid
        try {
            $this->validateDreamFactorySession($token->df_session_token);
        } catch (\Exception $e) {
            $token->revoke();
            return $this->tokenErrorResponse('invalid_grant', 'DreamFactory session expired');
        }

        // Refresh the token. A public client's refresh token is rotated on
        // every use (OAuth 2.1 / RFC 9700 4.14.2), so a stolen one stops
        // working as soon as either party uses it.
        $token->refresh($clientAuth === OAuthClientPolicy::AUTH_PUBLIC);

        $tokenResponse = [
            'access_token' => $token->plainAccessToken,
            'token_type' => 'Bearer',
            'expires_in' => McpOAuthAccessToken::ACCESS_TOKEN_LIFETIME_HOURS * 3600,
            'refresh_token' => $token->plainRefreshToken,
        ];

        if (!empty($token->scope)) {
            $tokenResponse['scope'] = $token->scope;
        }

        return response()->json($tokenResponse);
    }

    /**
     * Authenticate with DreamFactory.
     *
     * Runs in-process (ServiceManager) rather than over HTTP to APP_URL: the
     * HTTP round trip needed a second PHP-FPM worker from the same pool, so a
     * busy pool made valid logins fail with "Invalid credentials" (#50).
     */
    private function authenticateWithDreamFactory(string $email, string $password): array
    {
        $credentials = ['email' => $email, 'password' => $password];

        // Try user session first
        try {
            return $this->dfRequest('user', Verbs::POST, 'session', $credentials);
        } catch (\Exception $e) {
            // Fall back to admin session endpoint
            Log::debug('MCP OAuth: User session failed, trying admin session', ['error' => $e->getMessage()]);
        }

        // Try admin session
        return $this->dfRequest('system', Verbs::POST, 'admin/session', $credentials);
    }

    /**
     * Validate a DreamFactory session token (JWT) and return the session info,
     * exactly as GET /api/v2/user/session would. Throws if the token is
     * expired, blacklisted, invalid, or belongs to an unknown user.
     */
    private function validateDreamFactorySession(string $token): array
    {
        \JWTAuth::setToken($token);
        $payload = \JWTAuth::getPayload();
        JWTUtilities::verifyUser($payload);

        DfSession::setSessionToken($token);
        DfSession::setSessionData(null, $payload->get('user_id'));

        return DfSession::getPublicInfo();
    }

    /**
     * Dispatch a REST call to a DreamFactory service in-process. The service
     * layer converts exceptions into an error response body, so surface those
     * as exceptions to keep the callers' try/catch semantics.
     */
    private function dfRequest(string $service, string $verb, string $resource, array $payload = []): array
    {
        $response = ServiceManager::handleRequest($service, $verb, $resource, [], [], $payload ?: null, null, false);
        $content = $response->getContent();
        $status = (int) $response->getStatusCode();

        if ($status >= 400) {
            $message = is_array($content)
                ? ($content['error']['message'] ?? json_encode($content))
                : (string) $content;
            throw new \RuntimeException("{$service}/{$resource} failed ({$status}): {$message}", $status);
        }

        return is_array($content) ? $content : [];
    }

    /**
     * Check for existing DreamFactory session from various sources
     *
     * This enables SSO - if user is already logged into DreamFactory,
     * they don't need to log in again for MCP OAuth.
     *
     * Checks in order:
     * 1. Authorization header (Bearer token)
     * 2. X-DreamFactory-Session-Token header
     * 3. Session cookie from Laravel session
     * 4. session_token cookie (if DF sets one)
     *
     * @param Request $request
     * @return array|null Session data with 'session_token' key, or null if no valid session
     */
    private function getExistingDfSession(Request $request): ?array
    {
        $sessionToken = null;

        // 1. Check Authorization header (Bearer token)
        $authHeader = $request->header('Authorization');
        if ($authHeader && str_starts_with($authHeader, 'Bearer ')) {
            $sessionToken = substr($authHeader, 7);
        }

        // 2. Check X-DreamFactory-Session-Token header
        if (!$sessionToken) {
            $sessionToken = $request->header('X-DreamFactory-Session-Token');
        }

        // 3. Check Laravel session for stored DF token
        if (!$sessionToken) {
            $sessionToken = session('df_session_token');
        }

        // 4. Check session_token cookie (if DreamFactory sets one)
        if (!$sessionToken) {
            $sessionToken = $request->cookie('session_token');
        }

        // 5. Check JWT cookie that DreamFactory might set
        if (!$sessionToken) {
            $sessionToken = $request->cookie('jwt_token');
        }

        if (!$sessionToken) {
            return null;
        }

        // Validate the token with DreamFactory
        try {
            $sessionData = $this->validateDreamFactorySession($sessionToken);

            // Add the session token to the response so we can use it later
            $sessionData['session_token'] = $sessionToken;

            return $sessionData;
        } catch (\Exception $e) {
            Log::debug('MCP OAuth: Existing session token validation failed', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Get base URL from request
     *
     * Handles proxies like ngrok by checking X-Forwarded-* headers
     */
    private function getBaseUrl(Request $request): string
    {
        // Prefer configured APP_URL to prevent host header injection attacks.
        // Only fall back to request headers for local/dev environments.
        $configuredUrl = rtrim(config('app.url', ''), '/');
        if (!empty($configuredUrl) && $configuredUrl !== 'http://localhost') {
            return $configuredUrl;
        }

        $scheme = $request->getScheme();
        $host = $request->getHost();

        $port = $request->getPort();
        $url = "{$scheme}://{$host}";
        if (($scheme === 'http' && $port != 80) || ($scheme === 'https' && $port != 443)) {
            $url .= ":{$port}";
        }

        return $url;
    }

    /**
     * Build URL with query parameters
     */
    private function buildRedirectUrl(string $baseUrl, array $params): string
    {
        $separator = str_contains($baseUrl, '?') ? '&' : '?';
        return $baseUrl . $separator . http_build_query($params);
    }

    /**
     * Error response for authorization endpoint
     */
    private function errorResponse(string $error, string $description)
    {
        return response()->json([
            'error' => $error,
            'error_description' => $description,
        ], 400);
    }

    /**
     * Error response for token endpoint
     */
    private function tokenErrorResponse(string $error, string $description)
    {
        $statusCode = ($error === 'invalid_client') ? 401 : 400;

        return response()->json([
            'error' => $error,
            'error_description' => $description,
        ], $statusCode);
    }

    /**
     * Get available OAuth services from DreamFactory environment
     */
    private function getAvailableOAuthServices(): array
    {
        try {
            $env = $this->dfRequest('system', Verbs::GET, 'environment');

            return $env['authentication']['oauth'] ?? [];
        } catch (\Exception $e) {
            Log::debug('MCP OAuth: Failed to fetch OAuth services', ['error' => $e->getMessage()]);
            return [];
        }
    }
}
