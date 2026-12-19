<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\AuditTrail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class WorkspaceAuthController extends Controller
{
    public function redirect()
    {
        abort_unless(config('services.google_workspace.client_id'), 503, 'Google Workspace SSO is not configured.');
        $state = Str::random(48);
        Cache::put('workspace_sso:'.$state, true, now()->addMinutes(10));
        $allowedDomains = $this->allowedDomains();
        $params = http_build_query([
            'client_id' => config('services.google_workspace.client_id'),
            'redirect_uri' => config('services.google_workspace.redirect_uri'),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'hd' => count($allowedDomains) === 1 ? $allowedDomains[0] : '*',
            'prompt' => 'select_account',
            'state' => $state,
        ]);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.$params);
    }

    public function callback(Request $request, AuditTrail $audit)
    {
        $frontend = rtrim(config('services.google_workspace.frontend_url'), '/');
        if ($request->query('error')) {
            return $this->oauthFailure($frontend, 'Google sign-in was cancelled or denied.', [
                'provider_error' => mb_substr((string) $request->query('error'), 0, 100),
            ]);
        }
        abort_unless(Cache::pull('workspace_sso:'.(string) $request->query('state')), 419, 'SSO state expired.');
        try {
            $token = Http::asForm()->connectTimeout(5)->timeout(20)->post('https://oauth2.googleapis.com/token', [
                'code' => $request->query('code'), 'client_id' => config('services.google_workspace.client_id'),
                'client_secret' => config('services.google_workspace.client_secret'), 'redirect_uri' => config('services.google_workspace.redirect_uri'),
                'grant_type' => 'authorization_code',
            ]);
            $token->throw();
            $profile = Http::withToken($token->json('access_token'))->connectTimeout(5)->timeout(20)->retry(2, 250, null, false)->get('https://openidconnect.googleapis.com/v1/userinfo');
            $profile->throw();
        } catch (Throwable $error) {
            return $this->oauthFailure($frontend, 'Google sign-in could not be completed.', [
                'exception' => $error::class,
            ]);
        }
        $email = strtolower((string) $profile->json('email'));
        $allowedDomains = $this->allowedDomains();
        $hostedDomain = strtolower((string) $profile->json('hd'));
        abort_unless(
            $profile->json('email_verified') && in_array($hostedDomain, $allowedDomains, true),
            403,
            'Only verified accounts from an allowed Google Workspace domain may sign in.'
        );
        $bootstrapEmail = strtolower(trim((string) config('services.google_workspace.bootstrap_admin_email', '')));
        $shouldBootstrap = $bootstrapEmail !== ''
            && hash_equals($bootstrapEmail, $email)
            && User::query()->where('role', 'admin')->whereNull('disabled_at')->doesntExist();
        $invitation = UserInvitation::where('email', $email)->first();
        abort_if($invitation?->role === UserRole::Client || User::query()->where('email', $email)->where('role', UserRole::Client->value)->exists(), 403, 'Client accounts sign in with an emailed magic link.');
        abort_if($invitation?->revoked_at && ! $invitation->accepted_at, 403, 'This invitation has been revoked. Ask an administrator to restore access.');
        $pendingInvitation = $invitation && ! $invitation->accepted_at && ! $invitation->revoked_at ? $invitation : null;
        $user = DB::transaction(function () use ($email, $profile, $shouldBootstrap, $pendingInvitation) {
            $user = User::firstOrNew(['email' => $email]);
            abort_if($user->exists && $user->disabled_at, 403, 'This account has been disabled.');
            $user->fill([
                'name' => $profile->json('name') ?: Str::before($email, '@'),
                'google_subject' => $profile->json('sub'), 'avatar_url' => $profile->json('picture'),
                'email_verified_at' => now(), 'last_login_at' => now(),
            ]);
            if (! $user->exists) {
                $user->role = $shouldBootstrap ? 'admin' : ($pendingInvitation?->role?->value ?? 'viewer');
                $user->run_performance_audits = $shouldBootstrap || (bool) $pendingInvitation?->run_performance_audits;
                $user->run_content_audits = $shouldBootstrap || (bool) $pendingInvitation?->run_content_audits;
                $user->use_data_inspector = $shouldBootstrap || (bool) $pendingInvitation?->use_data_inspector;
            }
            $user->save();
            if ($pendingInvitation) {
                $user->clients()->sync($pendingInvitation->clients()->pluck('clients.id')->all());
                $pendingInvitation->update(['accepted_at' => now()]);
            }
            return $user;
        });
        if ($pendingInvitation) {
            $audit->record('access.invitation_accepted', $user, ['status' => 'pending', 'invitation_id' => $pendingInvitation->id], [
                'status' => 'active', 'role' => $user->role->value, 'client_ids' => $user->clients()->pluck('clients.id')->all(),
                'run_performance_audits' => $user->canRunPerformanceAudits(), 'run_content_audits' => $user->canRunContentAudits(),
                'use_data_inspector' => $user->canUseDataInspector(),
            ], null, $user, $request);
        }
        abort_if($user->disabled_at, 403, 'This account has been disabled.');
        Auth::login($user, true);
        $request->session()->regenerate();

        $mcpAuthorization = $request->session()->get(\App\Http\Controllers\AuditMcpOAuthController::SESSION_KEY);
        if (\App\Http\Controllers\AuditMcpOAuthController::enabled() && ($mcpAuthorization['requested_at'] ?? 0) >= now()->subMinutes(10)->timestamp) {
            return redirect('/mcp/oauth/consent');
        }
        $request->session()->forget(\App\Http\Controllers\AuditMcpOAuthController::SESSION_KEY);

        return redirect()->away($frontend);
    }

    private function oauthFailure(string $frontend, string $message, array $context = [])
    {
        $reference = strtolower(Str::random(12));
        Log::warning('Google Workspace OAuth failed.', ['reference' => $reference, ...$context]);

        return redirect()->away($frontend.'/login?error='.urlencode($message.' Reference: '.$reference));
    }

    /** @return list<string> */
    private function allowedDomains(): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $domain): string => strtolower(trim((string) $domain)),
            (array) config('services.google_workspace.allowed_domains', [])
        ))));
    }
}
