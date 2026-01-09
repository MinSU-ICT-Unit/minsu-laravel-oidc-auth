<?php

namespace Minsu\LaravelOidcAuth\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OidcService
{
    protected string $baseUrl;
    protected string $realm;
    protected ?string $clientId;
    protected ?string $clientSecret;
    protected string $redirectUri;
    protected string $postLogoutRedirectUri;
    protected string $scope;

    public function __construct()
    {
        $this->baseUrl = config('oidc-auth.base_url');
        $this->realm = config('oidc-auth.realm');
        $this->clientId = config('oidc-auth.client_id');
        $this->clientSecret = config('oidc-auth.client_secret');
        $this->redirectUri = config('oidc-auth.redirect_uri');
        $this->postLogoutRedirectUri = config('oidc-auth.post_logout_redirect_uri');
        $this->scope = config('oidc-auth.scope');
    }

    /**
     * Get the authorization URL for OIDC authentication.
     */
    public function getAuthorizationUrl(array $params = [], bool $usePkce = true): string
    {
        if (empty($this->clientId)) {
            throw new \Exception('OIDC Client ID is not configured. Please set OIDC_CLIENT_ID in your .env file.');
        }

        if (empty($this->baseUrl)) {
            throw new \Exception('OIDC Base URL is not configured. Please set OIDC_BASE_URL in your .env file.');
        }

        // Generate state for CSRF protection
        // Store in both session and cache to ensure persistence across redirects
        $state = bin2hex(random_bytes(16));
        session(['oidc_state' => $state]);
        // Also store in cache with a short TTL (5 minutes) as backup
        Cache::put('oidc_state_'.$state, true, now()->addMinutes(5));

        $defaults = [
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'scope' => $this->scope,
            'redirect_uri' => url($this->redirectUri),
            'state' => $state,
        ];

        // Add PKCE (always use PKCE for security, especially for public clients)
        // The IAM server requires PKCE for public clients, and it's a security best practice for all clients
        if ($usePkce) {
            // Generate PKCE parameters
            $codeVerifier = bin2hex(random_bytes(32));
            $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
            
            $defaults['code_challenge'] = $codeChallenge;
            $defaults['code_challenge_method'] = 'S256';
            
            // Store code verifier in both session and cache for reliability across redirects
            session(['oidc_code_verifier' => $codeVerifier]);
            Cache::put('oidc_code_verifier_'.$state, $codeVerifier, now()->addMinutes(5));
        }

        $params = array_merge($defaults, $params);

        // Filter out null and empty values to avoid validation errors
        $params = array_filter($params, function($value) {
            return $value !== null && $value !== '';
        });

        $query = http_build_query($params);

        $authUrl = "{$this->baseUrl}/realms/{$this->realm}/protocol/openid-connect/auth?{$query}";
        
        // Log for debugging
        Log::debug('Generated authorization URL', [
            'base_url' => $this->baseUrl,
            'realm' => $this->realm,
            'url_length' => strlen($authUrl),
            'has_query' => strpos($authUrl, '?') !== false,
        ]);

        return $authUrl;
    }

    /**
     * Exchange authorization code for tokens.
     */
    public function exchangeCodeForToken(string $code, ?string $codeVerifier = null): array
    {
        $data = [
            'grant_type' => 'authorization_code',
            'client_id' => $this->clientId,
            'code' => $code,
            'redirect_uri' => url($this->redirectUri),
        ];

        if ($this->clientSecret) {
            $data['client_secret'] = $this->clientSecret;
        }

        if ($codeVerifier) {
            $data['code_verifier'] = $codeVerifier;
        }

        // Make stateless request - don't send cookies or session data
        // This is a server-to-server request, not a browser request
        $response = Http::asForm()
            ->withoutRedirecting()
            ->withOptions([
                'allow_redirects' => false,
            ])
            ->post(
                "{$this->baseUrl}/realms/{$this->realm}/protocol/openid-connect/token",
                $data
            );

        if (!$response->successful()) {
            Log::error('Token exchange failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            throw new \Exception('Token exchange failed: '.$response->body());
        }

        return $response->json();
    }

    /**
     * Get user information using access token.
     */
    public function getUserInfo(string $accessToken): array
    {
        // Make stateless request - don't send cookies or session data
        // Only send the Bearer token for authentication
        $response = Http::withToken($accessToken)
            ->withoutRedirecting()
            ->withOptions([
                'allow_redirects' => false,
            ])
            ->get(
                "{$this->baseUrl}/realms/{$this->realm}/protocol/openid-connect/userinfo"
            );

        if (!$response->successful()) {
            Log::error('UserInfo request failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            throw new \Exception('UserInfo request failed');
        }

        return $response->json();
    }

    /**
     * Get OIDC discovery document.
     */
    public function getDiscoveryDocument(): array
    {
        $cacheKey = 'oidc_discovery_'.$this->realm;

        if (!config('oidc-auth.cache_discovery')) {
            return $this->fetchDiscoveryDocument();
        }

        return Cache::remember($cacheKey, config('oidc-auth.cache_discovery_ttl', 3600), function () {
            return $this->fetchDiscoveryDocument();
        });
    }

    /**
     * Fetch discovery document from IAM server.
     */
    protected function fetchDiscoveryDocument(): array
    {
        $response = Http::get(
            "{$this->baseUrl}/realms/{$this->realm}/.well-known/openid-configuration"
        );

        if (!$response->successful()) {
            throw new \Exception('Failed to fetch discovery document');
        }

        return $response->json();
    }

    /**
     * Get JWKS (JSON Web Key Set) for token validation.
     */
    public function getJwks(): array
    {
        $cacheKey = 'oidc_jwks_'.$this->realm;

        return Cache::remember($cacheKey, config('oidc-auth.cache_discovery_ttl', 3600), function () {
            $response = Http::get(
                "{$this->baseUrl}/realms/{$this->realm}/protocol/openid-connect/certs"
            );

            if (!$response->successful()) {
                throw new \Exception('Failed to fetch JWKS');
            }

            return $response->json();
        });
    }

    /**
     * Refresh access token using refresh token.
     */
    public function refreshToken(string $refreshToken): array
    {
        $data = [
            'grant_type' => 'refresh_token',
            'client_id' => $this->clientId,
            'refresh_token' => $refreshToken,
        ];

        if ($this->clientSecret) {
            $data['client_secret'] = $this->clientSecret;
        }

        // Make stateless request - don't send cookies or session data
        $response = Http::asForm()
            ->withoutRedirecting()
            ->withOptions([
                'allow_redirects' => false,
            ])
            ->post(
                "{$this->baseUrl}/realms/{$this->realm}/protocol/openid-connect/token",
                $data
            );

        if (!$response->successful()) {
            Log::error('Token refresh failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            throw new \Exception('Token refresh failed: '.$response->body());
        }

        return $response->json();
    }

    /**
     * Revoke a token.
     */
    public function revokeToken(string $token, string $tokenTypeHint = 'refresh_token'): bool
    {
        $data = [
            'token' => $token,
            'token_type_hint' => $tokenTypeHint,
        ];

        if ($this->clientSecret) {
            $data['client_secret'] = $this->clientSecret;
        }

        // Make stateless request - don't send cookies or session data
        $response = Http::asForm()
            ->withoutRedirecting()
            ->withOptions([
                'allow_redirects' => false,
            ])
            ->post(
                "{$this->baseUrl}/realms/{$this->realm}/protocol/openid-connect/revoke",
                $data
            );

        return $response->successful();
    }

    /**
     * Get logout URL.
     */
    public function getLogoutUrl(?string $idToken = null): string
    {
        $params = [
            'redirect_uri' => url($this->postLogoutRedirectUri),
        ];

        if ($idToken) {
            $params['id_token_hint'] = $idToken;
        }

        $query = http_build_query($params);

        return "{$this->baseUrl}/realms/{$this->realm}/protocol/openid-connect/logout?{$query}";
    }

    /**
     * Get registration URL.
     * After successful registration:
     * 1. If auto-logged in: redirects back to OIDC callback with code
     * 2. If requires verification: redirects to IAM login, then back to callback
     * The callback will handle authentication and redirect to dashboard.
     * 
     * Uses the same PKCE flow as login for security (required by IAM server).
     */
    public function getRegistrationUrl(array $params = [], bool $usePkce = true): string
    {
        if (empty($this->clientId)) {
            throw new \Exception('OIDC Client ID is not configured. Please set OIDC_CLIENT_ID in your .env file.');
        }

        if (empty($this->baseUrl)) {
            throw new \Exception('OIDC Base URL is not configured. Please set OIDC_BASE_URL in your .env file.');
        }

        // Generate state for CSRF protection (same as login flow)
        $state = bin2hex(random_bytes(16));
        session(['oidc_state' => $state]);
        Cache::put('oidc_state_'.$state, true, now()->addMinutes(5));

        // Default parameters - same structure as login flow
        $defaults = [
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'scope' => $this->scope,
            'redirect_uri' => url($this->redirectUri), // Use the OIDC callback as redirect_uri
            'state' => $state,
        ];

        // Add PKCE (required for public clients and security best practice)
        // The IAM server requires PKCE for registration flow as well
        if ($usePkce) {
            // Generate PKCE parameters (same as login flow)
            $codeVerifier = bin2hex(random_bytes(32));
            $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
            
            $defaults['code_challenge'] = $codeChallenge;
            $defaults['code_challenge_method'] = 'S256';
            
            // Store code verifier in both session and cache for reliability across redirects
            session(['oidc_code_verifier' => $codeVerifier]);
            Cache::put('oidc_code_verifier_'.$state, $codeVerifier, now()->addMinutes(5));
        }

        // Merge with any additional parameters
        $params = array_merge($defaults, $params);

        // Filter out null and empty values to avoid validation errors
        $params = array_filter($params, function($value) {
            return $value !== null && $value !== '';
        });

        $query = http_build_query($params);

        // Standard Keycloak registration endpoint
        // After registration, redirects back to our callback endpoint
        // This allows the OIDC callback to handle the code exchange if user is auto-logged in
        // OR if user needs to login after registration, the redirect_uri will be used for the login flow
        return "{$this->baseUrl}/realms/{$this->realm}/protocol/openid-connect/registrations?{$query}";
    }
}