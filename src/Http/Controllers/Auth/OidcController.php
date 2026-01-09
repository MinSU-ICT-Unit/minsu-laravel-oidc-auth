<?php

namespace Minsu\LaravelOidcAuth\Http\Controllers\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Routing\Controller;
use Minsu\LaravelOidcAuth\Services\OidcService;

class OidcController extends Controller
{
    public function __construct(
        protected OidcService $oidcService
    ) {
    }

    /**
     * Redirect to IAM authorization endpoint.
     */
    public function redirect(Request $request)
    {
        // Log that the route was hit
        Log::info('OIDC Redirect route hit', [
            'url' => $request->fullUrl(),
            'method' => $request->method(),
            'ip' => $request->ip(),
        ]);
        
        try {
            // Debug: Log configuration values
            Log::info('OIDC Redirect - Configuration Check', [
                'client_id' => config('oidc-auth.client_id') ? 'SET' : 'NOT SET',
                'base_url' => config('oidc-auth.base_url'),
                'realm' => config('oidc-auth.realm'),
                'redirect_uri' => config('oidc-auth.redirect_uri'),
            ]);

            // Validate required configuration
            if (empty(config('oidc-auth.client_id'))) {
                Log::error('OIDC Client ID not configured');
                return redirect()->route('home')
                    ->withErrors(['oidc' => 'OIDC authentication is not configured. Please set OIDC_CLIENT_ID in your .env file.']);
            }

            if (empty(config('oidc-auth.base_url'))) {
                Log::error('OIDC Base URL not configured');
                return redirect()->route('home')
                    ->withErrors(['oidc' => 'OIDC authentication is not configured. Please set OIDC_BASE_URL in your .env file.']);
            }

            // Store intended URL for redirect after authentication
            if ($request->has('redirect')) {
                session(['url.intended' => $request->get('redirect')]);
            }
            
            $url = $this->oidcService->getAuthorizationUrl();
            
            // Log the full URL for debugging
            Log::info('Redirecting to IAM authorization endpoint', [
                'url' => $url,
                'url_length' => strlen($url),
                'base_url' => config('oidc-auth.base_url'),
                'realm' => config('oidc-auth.realm'),
                'url_preview' => substr($url, 0, 100) . '...',
            ]);
            
            // Verify URL is complete before redirecting
            if (strpos($url, '/realms/') === false || strpos($url, '/protocol/openid-connect/auth') === false) {
                Log::error('Invalid authorization URL generated', ['url' => $url]);
                return redirect()->route('home')
                    ->withErrors(['oidc' => 'Failed to generate authorization URL. Please check configuration.']);
            }
            
            // Ensure the URL is properly formatted
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                Log::error('Invalid URL format', ['url' => $url]);
                return redirect()->route('home')
                    ->withErrors(['oidc' => 'Invalid authorization URL format.']);
            }
            
            // Log the exact URL being redirected to
            Log::info('About to redirect', [
                'full_url' => $url,
                'url_parts' => parse_url($url),
            ]);
            
            // Force full browser redirect - use direct response to ensure it works
            // redirect()->away() should work, but this is more explicit and ensures
            // it bypasses any Inertia or middleware that might intercept it
            return response('', 302)
                ->header('Location', $url)
                ->header('Cache-Control', 'no-cache, no-store, must-revalidate');
        } catch (\Exception $e) {
            Log::error('Failed to redirect to IAM', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            
            // If in debug mode, show the error
            if (config('app.debug')) {
                return response()->json([
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                    'config' => [
                        'client_id' => config('oidc-auth.client_id') ? 'SET' : 'NOT SET',
                        'base_url' => config('oidc-auth.base_url'),
                        'realm' => config('oidc-auth.realm'),
                    ],
                ], 500);
            }
            
            return redirect()->route('home')
                ->withErrors(['oidc' => 'Failed to initialize authentication: '.$e->getMessage()]);
        }
    }

    /**
     * Handle OIDC callback.
     */
    public function callback(Request $request)
    {
        // Verify state parameter for CSRF protection
        // Check both session and cache since session cookies may not persist across cross-domain redirects
        $state = $request->query('state');
        $sessionState = session('oidc_state');
        $cacheStateExists = \Illuminate\Support\Facades\Cache::has('oidc_state_'.$state);
        
        if ($state !== $sessionState && !$cacheStateExists) {
            Log::warning('Invalid state parameter in OIDC callback', [
                'expected_session' => $sessionState,
                'received' => $state,
                'cache_exists' => $cacheStateExists,
            ]);
            return redirect()->route('home')
                ->withErrors(['oidc' => 'Invalid state parameter - possible CSRF attack']);
        }
        
        // Clear the state from cache after successful validation
        if ($cacheStateExists) {
            \Illuminate\Support\Facades\Cache::forget('oidc_state_'.$state);
        }

        // Check for error response
        if ($request->has('error')) {
            $error = $request->query('error');
            $errorDescription = $request->query('error_description');
            $state = $request->query('state');
            
            Log::error('OIDC authorization error received', [
                'error' => $error,
                'error_description' => $errorDescription,
                'state' => $state,
                'all_params' => $request->all(),
            ]);
            
            return redirect()->route('home')
                ->withErrors(['oidc' => 'Authentication failed: '.($errorDescription ?: $error)]);
        }

        $code = $request->query('code');
        if (!$code) {
            return redirect()->route('home')
                ->withErrors(['oidc' => 'Authorization code not provided']);
        }

        try {
            // Exchange code for tokens
            // Retrieve code verifier from session or cache (cache is backup for cross-domain redirects)
            $codeVerifier = session('oidc_code_verifier');
            if (!$codeVerifier && $state) {
                $codeVerifier = \Illuminate\Support\Facades\Cache::get('oidc_code_verifier_'.$state);
            }
            
            $tokens = $this->oidcService->exchangeCodeForToken($code, $codeVerifier);
            
            // Clear code verifier from both session and cache
            session()->forget('oidc_code_verifier');
            if ($state) {
                \Illuminate\Support\Facades\Cache::forget('oidc_code_verifier_'.$state);
            }

            // Get user info
            $userInfo = $this->oidcService->getUserInfo($tokens['access_token']);

            // Get user model class from config
            $userModel = config('oidc-auth.user_model', \App\Models\User::class);
            $oidcSubField = config('oidc-auth.oidc_sub_field', 'oidc_sub');

            // Find or create user by email or OIDC subject
            $oidcSub = $userInfo['sub'] ?? null;
            $user = null;

            if ($oidcSub) {
                $user = $userModel::where($oidcSubField, $oidcSub)->first();
            }

            if (!$user) {
                $user = $userModel::where('email', $userInfo['email'])->first();
            }

            if (!$user) {
                // Create new user
                $userData = [
                    'name' => $userInfo['name'] ?? $userInfo['preferred_username'] ?? $userInfo['email'],
                    'email' => $userInfo['email'],
                    'email_verified_at' => now(),
                ];
                
                if ($oidcSub) {
                    $userData[$oidcSubField] = $oidcSub;
                }
                
                $user = $userModel::create($userData);
            } else {
                // Update existing user
                $name = $userInfo['name'] ?? $userInfo['preferred_username'] ?? $userInfo['email'];
                $updateData = [];
                
                if ($user->name !== $name) {
                    $updateData['name'] = $name;
                }
                
                if ($oidcSub && $user->{$oidcSubField} !== $oidcSub) {
                    $updateData[$oidcSubField] = $oidcSub;
                }
                
                if (!empty($updateData)) {
                    $user->update($updateData);
                }
            }

            // Store tokens in session
            session([
                'oidc_access_token' => $tokens['access_token'],
                'oidc_refresh_token' => $tokens['refresh_token'] ?? null,
                'oidc_id_token' => $tokens['id_token'] ?? null,
                'oidc_expires_at' => now()->addSeconds($tokens['expires_in'] ?? 300),
            ]);

            // Clear any intended URL that might point to login page
            $request->session()->forget('url.intended');
            
            // Regenerate session ID BEFORE login to prevent session fixation
            // This is safer than regenerating after login
            $request->session()->regenerate();
            
            // Log user in using Laravel's default auth guard
            // Don't use "remember me" for OIDC - session should expire when browser closes
            // OIDC users should re-authenticate through IAM each session
            Auth::login($user, false);
            
            // Verify authentication was successful
            if (!Auth::check()) {
                Log::error('Failed to authenticate user after OIDC login', [
                    'user_id' => $user->id,
                    'user_email' => $user->email,
                ]);
                return redirect()->route('home')
                    ->withErrors(['oidc' => 'Failed to authenticate user. Please try again.']);
            }
            
            Log::info('OIDC authentication successful', [
                'user_id' => $user->id,
                'user_email' => $user->email,
                'oidc_sub' => $user->{$oidcSubField} ?? null,
                'authenticated' => Auth::check(),
                'guard' => Auth::getDefaultDriver(),
                'session_id' => $request->session()->getId(),
            ]);

            // Redirect to configured route or dashboard
            $redirectRoute = config('oidc-auth.redirect_after_login', 'dashboard');
            $redirectUrl = session()->pull('url.intended', route($redirectRoute));
            
            return redirect($redirectUrl);
        } catch (\Exception $e) {
            Log::error('OIDC authentication error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return redirect()->route('home')
                ->withErrors(['oidc' => 'Authentication failed: '.$e->getMessage()]);
        }
    }

    /**
     * Handle logout.
     */
    public function logout(Request $request)
    {
        $idToken = session('oidc_id_token');
        
        // Clear session
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        
        session()->forget([
            'oidc_access_token',
            'oidc_refresh_token',
            'oidc_id_token',
            'oidc_expires_at',
            'oidc_state',
        ]);

        // Get logout URL if we have an ID token
        $logoutUrl = null;
        if ($idToken) {
            $logoutUrl = $this->oidcService->getLogoutUrl($idToken);
        }

        // If AJAX request, return JSON
        if ($request->wantsJson() || $request->header('X-Inertia')) {
            return response()->json([
                'redirect_url' => $logoutUrl ?? route(config('oidc-auth.redirect_after_logout', 'home')),
            ]);
        }

        // Redirect to IAM logout endpoint if we have an ID token
        if ($logoutUrl) {
            return redirect($logoutUrl);
        }

        $redirectRoute = config('oidc-auth.redirect_after_logout', 'home');
        return redirect()->route($redirectRoute);
    }

    /**
     * Refresh access token.
     */
    public function refresh(Request $request)
    {
        $refreshToken = session('oidc_refresh_token');

        if (!$refreshToken) {
            return response()->json(['error' => 'No refresh token available'], 401);
        }

        try {
            $tokens = $this->oidcService->refreshToken($refreshToken);

            // Update tokens in session
            session([
                'oidc_access_token' => $tokens['access_token'],
                'oidc_refresh_token' => $tokens['refresh_token'] ?? $refreshToken,
                'oidc_id_token' => $tokens['id_token'] ?? session('oidc_id_token'),
                'oidc_expires_at' => now()->addSeconds($tokens['expires_in'] ?? 300),
            ]);

            return response()->json([
                'access_token' => $tokens['access_token'],
                'expires_in' => $tokens['expires_in'] ?? 300,
            ]);
        } catch (\Exception $e) {
            Log::error('Token refresh failed', [
                'error' => $e->getMessage(),
            ]);

            // If refresh fails, user needs to re-authenticate
            Auth::logout();
            session()->forget([
                'oidc_access_token',
                'oidc_refresh_token',
                'oidc_id_token',
                'oidc_expires_at',
            ]);

            return response()->json(['error' => 'Token refresh failed'], 401);
        }
    }
}