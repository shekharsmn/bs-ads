<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuditMcpOAuthController extends Controller
{
    public const SCOPE = 'audit:read';
    public const SESSION_KEY = 'audit_mcp_authorization';

    public static function resource(): string
    {
        return config('audit_mcp.issuer').'/mcp';
    }

    public static function enabled(): bool
    {
        return config('audit_mcp.enabled') && filled(config('audit_mcp.client_secret')) && filled(config('audit_mcp.client_id'));
    }

    public function protectedResource()
    {
        abort_unless(self::enabled(), 404);

        return response()->json(['resource' => self::resource(), 'authorization_servers' => [config('audit_mcp.issuer')], 'scopes_supported' => [self::SCOPE], 'bearer_methods_supported' => ['header']]);
    }

    public function metadata()
    {
        abort_unless(self::enabled(), 404);
        $issuer = config('audit_mcp.issuer');

        return response()->json(['issuer' => $issuer, 'authorization_response_iss_parameter_supported' => true, 'authorization_endpoint' => $issuer.'/mcp/oauth/authorize', 'token_endpoint' => $issuer.'/mcp/oauth/token', 'revocation_endpoint' => $issuer.'/mcp/oauth/revoke', 'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code', 'refresh_token'], 'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic'], 'code_challenge_methods_supported' => ['S256'], 'scopes_supported' => [self::SCOPE]]);
    }

    public function authorizeRequest(Request $request)
    {
        abort_unless(self::enabled(), 404);
        // OAuth state is opaque client data; Gemini can send more than 1,000 characters.
        $validator = Validator::make($request->query(), ['client_id' => 'required|string|max:200', 'redirect_uri' => 'required|url|max:1000', 'response_type' => 'required|in:code', 'scope' => 'sometimes|string|max:100', 'state' => 'sometimes|string|max:4096', 'resource' => 'required|string|max:1000', 'code_challenge' => 'required|regex:/^[A-Za-z0-9_-]{43}$/', 'code_challenge_method' => 'required|in:S256']);
        abort_if($validator->fails(), 400, 'Invalid OAuth authorization request.');
        $data = $validator->validated();
        abort_unless(hash_equals(config('audit_mcp.client_id'), $data['client_id']) && in_array($data['redirect_uri'], config('audit_mcp.redirect_uris'), true) && $data['resource'] === self::resource() && ($data['scope'] ?? self::SCOPE) === self::SCOPE, 400, 'Invalid OAuth client, redirect URI, resource or scope.');
        $request->session()->put(self::SESSION_KEY, $data + ['requested_at' => now()->timestamp, 'scope' => self::SCOPE]);

        return redirect('/mcp/oauth/consent');
    }

    public function consent(Request $request)
    {
        abort_unless(self::enabled(), 404);
        $data = $this->pending($request);
        if (! Auth::check()) {
            return redirect('/api/auth/google/redirect');
        }
        if (! $this->eligible(Auth::user())) {
            $request->session()->forget(self::SESSION_KEY);

            return $this->redirectResult($data, ['error' => 'access_denied']);
        }

        return response()->view('audit-mcp-consent', ['user' => Auth::user()])->header('Cache-Control', 'no-store')->header('X-Frame-Options', 'DENY');
    }

    public function approve(Request $request)
    {
        abort_unless(self::enabled(), 404);
        $data = $this->pending($request);
        $request->session()->forget(self::SESSION_KEY);
        if ($request->input('decision') !== 'allow' || ! $this->eligible(Auth::user())) {
            return $this->redirectResult($data, ['error' => 'access_denied']);
        }
        $code = Str::random(64);
        Cache::put($this->key('code', $code), $data + ['user_id' => Auth::id()], now()->addMinutes(5));

        return $this->redirectResult($data, ['code' => $code]);
    }

    public function token(Request $request)
    {
        abort_unless(self::enabled(), 404);
        if (! $this->validClient($request)) return $this->oauthError('invalid_client', 401);
        if ($request->input('resource') !== self::resource()) return $this->oauthError('invalid_target');
        $grant = $request->input('grant_type');
        if ($grant === 'authorization_code') {
            $code = $request->input('code');
            $verifier = $request->input('code_verifier');
            if (! is_string($code) || ! is_string($verifier) || ! preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) return $this->oauthError('invalid_grant');
            $key = $this->key('code', $code);
            $data = Cache::lock($key.':lock', 10)->block(3, function () use ($key, $verifier, $request) {
                $data = Cache::get($key);
                if (! $data || $data['redirect_uri'] !== $request->input('redirect_uri') || ! hash_equals($data['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='))) return null;
                Cache::forget($key);

                return $data;
            });
        } elseif ($grant === 'refresh_token') {
            $refresh = $request->input('refresh_token');
            if (! is_string($refresh) || strlen($refresh) !== 64) return $this->oauthError('invalid_grant');
            $key = $this->key('refresh', $refresh);
            $data = Cache::lock($key.':lock', 10)->block(3, function () use ($key) {
                $data = Cache::pull($key);
                if ($data) Cache::forget($data['access_key']);

                return $data;
            });
        } else {
            return $this->oauthError('unsupported_grant_type');
        }
        if (! $data || $data['client_id'] !== config('audit_mcp.client_id') || $data['resource'] !== self::resource() || $data['scope'] !== self::SCOPE || ! $this->eligible(User::find($data['user_id']))) return $this->oauthError('invalid_grant');
        $access = Str::random(64);
        $refresh = Str::random(64);
        $accessKey = $this->key('access', $access);
        $refreshKey = $this->key('refresh', $refresh);
        $identity = ['user_id' => $data['user_id'], 'resource' => self::resource(), 'scope' => self::SCOPE, 'client_id' => config('audit_mcp.client_id')];
        Cache::put($accessKey, $identity + ['refresh_key' => $refreshKey], now()->addHour());
        Cache::put($refreshKey, $identity + ['access_key' => $accessKey], now()->addDays(30));

        return response()->json(['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => 3600, 'refresh_token' => $refresh, 'scope' => self::SCOPE])->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }

    public function revoke(Request $request)
    {
        abort_unless(self::enabled(), 404);
        if (! $this->validClient($request)) return $this->oauthError('invalid_client', 401);
        $token = $request->input('token');
        if (is_string($token) && strlen($token) === 64) {
            $access = Cache::pull($this->key('access', $token));
            $refresh = Cache::pull($this->key('refresh', $token));
            if ($access) Cache::forget($access['refresh_key']);
            if ($refresh) Cache::forget($refresh['access_key']);
        }

        return response('', 200)->header('Cache-Control', 'no-store');
    }

    public function user(Request $request): ?User
    {
        $token = $request->bearerToken();
        if (! self::enabled() || ! is_string($token) || strlen($token) !== 64) return null;
        $data = Cache::get($this->key('access', $token));
        if (! $data || $data['resource'] !== self::resource() || $data['scope'] !== self::SCOPE || $data['client_id'] !== config('audit_mcp.client_id')) return null;
        $user = User::find($data['user_id']);

        return $this->eligible($user) ? $user : null;
    }

    private function eligible(?User $user): bool
    {
        return $user && ! $user->disabled_at && ! $user->isClient() && $user->canRunPerformanceAudits();
    }

    private function key(string $kind, string $token): string
    {
        return 'audit-mcp:'.$kind.':'.hash('sha256', $token);
    }

    private function pending(Request $request): array
    {
        $data = $request->session()->get(self::SESSION_KEY);
        abort_unless($data && $data['requested_at'] >= now()->subMinutes(10)->timestamp, 400, 'Authorization request expired. Reconnect from your MCP client.');

        return $data;
    }

    private function redirectResult(array $data, array $params)
    {
        if (isset($data['state'])) $params['state'] = $data['state'];
        $params['iss'] = config('audit_mcp.issuer');
        $separator = str_contains($data['redirect_uri'], '?') ? '&' : '?';

        return redirect()->away($data['redirect_uri'].$separator.http_build_query($params, '', '&', PHP_QUERY_RFC3986))->header('Cache-Control', 'no-store');
    }

    private function validClient(Request $request): bool
    {
        $client = $request->getUser() ?: $request->input('client_id');
        $secret = $request->getPassword() ?: $request->input('client_secret');

        return is_string($client) && is_string($secret) && hash_equals(config('audit_mcp.client_id'), $client) && hash_equals(config('audit_mcp.client_secret'), $secret);
    }

    private function oauthError(string $error, int $status = 400)
    {
        return response()->json(['error' => $error], $status)->header('Cache-Control', 'no-store');
    }
}
