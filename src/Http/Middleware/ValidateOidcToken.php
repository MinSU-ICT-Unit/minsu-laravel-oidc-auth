<?php

namespace Minsu\LaravelOidcAuth\Http\Middleware;

use Closure;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ValidateOidcToken
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (!$token) {
            return response()->json(['error' => 'Unauthorized - No token provided'], 401);
        }

        try {
            // Get JWKS from IAM server
            $jwksResponse = Http::get(
                config('oidc-auth.base_url').'/realms/'.config('oidc-auth.realm').'/protocol/openid-connect/certs'
            );

            if (!$jwksResponse->successful()) {
                throw new \Exception('Failed to fetch JWKS');
            }

            $jwks = $jwksResponse->json();

            // Decode token header to get key ID
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                throw new \Exception('Invalid token format');
            }

            $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
            $kid = $header['kid'] ?? null;

            if (!$kid) {
                throw new \Exception('Token header missing key ID');
            }

            // Find matching key
            $key = collect($jwks['keys'])->firstWhere('kid', $kid);

            if (!$key) {
                throw new \Exception('Key not found in JWKS');
            }

            // Convert JWK to PEM (simplified - in production, use a proper library)
            $publicKey = $this->jwkToPem($key);

            // Get discovery document to verify issuer
            $discovery = app(\Minsu\LaravelOidcAuth\Services\OidcService::class)->getDiscoveryDocument();
            $expectedIssuer = $discovery['issuer'] ?? config('oidc-auth.base_url').'/realms/'.config('oidc-auth.realm');

            // Verify and decode token
            $decoded = JWT::decode($token, new Key($publicKey, 'RS256'));

            // Validate issuer
            if (config('oidc-auth.validate_issuer') && $decoded->iss !== $expectedIssuer) {
                throw new \Exception('Token issuer mismatch');
            }

            // Validate audience (if configured)
            if (config('oidc-auth.validate_audience') && config('oidc-auth.client_id')) {
                $audience = is_array($decoded->aud ?? null) ? $decoded->aud : [$decoded->aud ?? null];
                if (!in_array(config('oidc-auth.client_id'), $audience)) {
                    throw new \Exception('Token audience mismatch');
                }
            }

            // Attach user info to request
            $request->attributes->set('oidc_user', $decoded);
            $request->attributes->set('oidc_user_id', $decoded->sub ?? null);

            return $next($request);
        } catch (\Exception $e) {
            Log::warning('Token validation failed', [
                'error' => $e->getMessage(),
                'token_preview' => substr($token, 0, 20).'...',
            ]);

            return response()->json(['error' => 'Invalid token: '.$e->getMessage()], 401);
        }
    }

    /**
     * Convert JWK to PEM format.
     * Note: This is a simplified implementation. For production use, consider
     * using a library like phpseclib for proper RSA key conversion.
     */
    protected function jwkToPem(array $jwk): string
    {
        // This is a simplified conversion. In production, use phpseclib or similar
        // For now, we'll use the n and e values directly if available
        if (isset($jwk['n']) && isset($jwk['e'])) {
            // Basic PEM construction - this is simplified
            // For production, use a proper library like phpseclib
            $modulus = base64_decode(strtr($jwk['n'], '-_', '+/'));
            $exponent = base64_decode(strtr($jwk['e'], '-_', '+/'));

            // Build RSA public key structure
            // This is a basic implementation - production should use phpseclib
            $components = [
                'modulus' => $modulus,
                'exponent' => $exponent,
            ];

            // Return as PEM (simplified - use proper library in production)
            // For now, we'll try to use the key directly if it's in PEM format
            if (isset($jwk['x5c'][0])) {
                $cert = "-----BEGIN CERTIFICATE-----\n".chunk_split($jwk['x5c'][0], 64, "\n")."-----END CERTIFICATE-----\n";
                return openssl_pkey_get_public($cert) ? openssl_pkey_get_public($cert) : $cert;
            }

            // Fallback: Try to construct from modulus and exponent
            // This requires phpseclib for proper implementation
            throw new \Exception('JWK to PEM conversion requires phpseclib or x5c certificate');
        }

        throw new \Exception('Invalid JWK format');
    }
}