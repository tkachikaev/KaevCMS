<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\RegistrationTurnstile;
use App\Services\MailSettings;
use App\Services\RegistrationSettings;
use App\Support\Modules\ModuleUserRegistrationRegistry;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class RegisteredUserController extends Controller
{
    public function create(RegistrationSettings $settings, MailSettings $mailSettings): View
    {
        if (! $settings->enabled()) {
            return view('theme::auth.registration-disabled', [
                'reason' => __('Website registration is temporarily disabled by the administration.'),
            ]);
        }

        if ($settings->emailVerificationRequired() && ! $mailSettings->isReady()) {
            return view('theme::auth.registration-disabled', [
                'reason' => __('Registration is temporarily unavailable because email delivery is not configured.'),
            ]);
        }

        return view('theme::auth.register', [
            'emailVerificationRequired' => $settings->emailVerificationRequired(),
            'registrationPolicy' => $settings->values(),
            'usernameRequirements' => $settings->usernameRequirements(),
            'passwordRequirements' => $settings->passwordRequirements(),
            'usernamePattern' => $settings->usernameHtmlPattern(),
        ]);
    }

    public function store(
        RegisterRequest $request,
        RegistrationSettings $settings,
        MailSettings $mailSettings,
        AuditLogger $auditLogger,
        ModuleUserRegistrationRegistry $registrationHooks,
        RegistrationTurnstile $turnstile,
    ): RedirectResponse {
        abort_unless($settings->enabled(), 403, __('New user registration is disabled.'));
        abort_if(
            $settings->emailVerificationRequired() && ! $mailSettings->isReady(),
            503,
            __('Registration is temporarily unavailable because email delivery is not configured.')
        );

        $validated = $request->validated();
        $turnstile->ensureVerified($request, RegistrationTurnstile::ACTION_REGISTRATION);
        $passwordHash = Hash::make((string) $validated['password']);
        // A referral belongs to the creation of a new CMS user, not to a later login.
        // Creating both records in one transaction prevents partially linked accounts.
        $user = DB::transaction(static function () use ($validated, $settings, $registrationHooks, $request, $passwordHash): User {
            $user = User::query()->create([
                'name' => Str::lower(trim((string) $validated['name'])),
                'email' => Str::lower(trim((string) $validated['email'])),
                'password' => $passwordHash,
                'locale' => app()->getLocale(),
            ]);

            if (! $settings->emailVerificationRequired()) {
                $user->markEmailAsVerified();
            }

            $user->forceFill(['last_login_at' => now(), 'password_set_at' => now()])->save();
            $registrationHooks->created($user, $request);

            return $user;
        });

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('auth_session_version_web', (int) $user->auth_session_version);

        $auditLogger->success(
            category: 'user',
            action: 'user.registered',
            actor: $user,
            target: $user,
            details: [
                'email_verification_required' => $settings->emailVerificationRequired(),
            ],
        );

        try {
            event(new Registered($user));
        } catch (Throwable $exception) {
            Log::warning('Unable to send registration email.', [
                'user_id' => $user->id,
                'exception_class' => $exception::class,
            ]);
            $auditLogger->failed(
                category: 'mail',
                action: 'mail.verification_failed',
                actor: $user,
                target: $user->email,
                details: ['exception_class' => $exception::class],
            );

            return redirect()
                ->to(public_route('verification.notice'))
                ->with('warning', __('The account was created, but the verification email could not be sent. Try sending it again later.'));
        }

        if ($settings->emailVerificationRequired() && ! $user->hasVerifiedEmail()) {
            $auditLogger->success(
                category: 'mail',
                action: 'mail.verification_sent',
                actor: $user,
                target: $user->email,
            );

            return redirect()
                ->to(public_route('verification.notice'))
                ->with('status', __('The account was created. Check your inbox and verify your email.'));
        }

        return redirect()
            ->to(public_route('account'))
            ->with('status', __('The account was created successfully.'));
    }
}
