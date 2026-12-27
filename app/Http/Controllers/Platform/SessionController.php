<?php

namespace App\Http\Controllers\Platform;

use App\Platform\PlatformActor;
use App\Platform\PlatformAudit;
use App\Platform\PlatformMfa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class SessionController extends PlatformController
{
    private const ATTEMPTS = 10;

    public function __construct(private PlatformActor $actor, private PlatformMfa $mfa, private PlatformAudit $audit) {}

    public function show(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        return response()->json([
            'name' => config('billing.platform.name'),
            'role' => $this->actor->staff->role->label(),
            'permissions' => $this->actor->staff->permissionNames(),
            'mfa' => [
                'enrolled' => $this->actor->staff->usesAuthenticator(),
                'verified' => $this->mfa->verifiedAt($token) !== null,
                'recovery_codes_left' => count($this->actor->staff->recovery_codes ?? []),
            ],
        ]);
    }

    /** Asks for the password again, so that a borrowed session cannot register its own device. */
    public function enrol(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password:sanctum']]);

        return response()->json($this->mfa->startEnrolment($this->actor->staff));
    }

    public function confirm(Request $request): JsonResponse
    {
        $codes = $this->attempt(fn () => $this->mfa->finishEnrolment($this->actor->staff, $request->user()->currentAccessToken(), $this->code($request)));
        $this->audit->record('staff.mfa_enrolled', 'succeeded', $request->user());

        return response()->json(['recovery_codes' => $codes])->header('Cache-Control', 'no-store');
    }

    public function verify(Request $request): JsonResponse
    {
        $recovered = $this->attempt(fn () => $this->mfa->verify($this->actor->staff, $request->user()->currentAccessToken(), $this->code($request)));
        if ($recovered) {
            $this->audit->record('staff.recovery_code_used', 'succeeded', $request->user());
        }

        return response()->json(['verified' => true]);
    }

    public function disable(Request $request): JsonResponse
    {
        $this->attempt(fn () => $this->audit->change('staff.mfa_disabled', $request->user(), null, null, [],
            fn () => $this->mfa->disable($this->actor->staff, $request->user()->currentAccessToken(), $this->code($request))));

        return response()->json(['message' => 'Two-step sign-in is off.']);
    }

    private function code(Request $request): string
    {
        return preg_replace('/\s+/', '', $request->validate(['code' => ['required', 'string', 'max:20']])['code']);
    }

    /** Wrong codes are limited per person, not per address, and each lockout is recorded. */
    private function attempt(callable $check): mixed
    {
        $key = 'platform-mfa:'.$this->actor->id();
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            throw ValidationException::withMessages(['code' => 'Too many wrong codes. Try again in an hour.']);
        }
        try {
            $result = $check();
        } catch (ValidationException $exception) {
            if (RateLimiter::hit($key, 3600) === self::ATTEMPTS) {
                $this->audit->record('staff.mfa_locked', 'failed', $this->actor->user);
            }
            throw $exception;
        }
        RateLimiter::clear($key);

        return $result;
    }
}
