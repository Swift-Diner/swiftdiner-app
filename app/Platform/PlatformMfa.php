<?php

namespace App\Platform;

use App\Models\Platform\PlatformStaff;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/** Second-factor enrolment and checks. A check belongs to one sign-in token and expires with it. */
class PlatformMfa
{
    public function __construct(private Totp $totp) {}

    /** @return array{secret: string, qr: string} */
    public function startEnrolment(PlatformStaff $staff): array
    {
        if ($staff->usesAuthenticator()) {
            throw ValidationException::withMessages(['code' => 'An authenticator app is already set up for this account.']);
        }
        $secret = $this->totp->newSecret();
        $staff->update(['totp_secret' => $secret, 'totp_last_step' => null]);
        $uri = $this->totp->uri($secret, config('billing.platform.name').' Platform', $staff->user->email);

        return ['secret' => $secret, 'qr' => 'data:image/svg+xml;base64,'.base64_encode((string) QrCode::format('svg')->size(220)->generate($uri))];
    }

    /** @return list<string>  Recovery codes, shown once. */
    public function finishEnrolment(PlatformStaff $staff, PersonalAccessToken $token, string $code): array
    {
        return DB::transaction(function () use ($staff, $token, $code) {
            $staff = PlatformStaff::active()->lockForUpdate()->findOrFail($staff->id);
            if ($staff->usesAuthenticator() || !$staff->totp_secret || !$this->useCode($staff, $code)) {
                $this->reject();
            }
            $codes = array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, 8));
            $staff->update(['totp_confirmed_at' => now(), 'recovery_codes' => array_map($this->hash(...), $codes)]);
            // Other sign-ins must pass the new check themselves.
            DB::table('platform_verifications')->where('user_id', $staff->user_id)->delete();
            $this->remember($token, $staff->user_id);

            return $codes;
        });
    }

    /** Returns true when a recovery code was used instead of the app. */
    public function verify(PlatformStaff $staff, PersonalAccessToken $token, string $code): bool
    {
        return DB::transaction(function () use ($staff, $token, $code) {
            $staff = PlatformStaff::active()->lockForUpdate()->findOrFail($staff->id);
            if (!$staff->usesAuthenticator()) {
                $this->reject();
            }
            $recovered = false;
            if (!$this->useCode($staff, $code)) {
                $this->useRecoveryCode($staff, $code) ?: $this->reject();
                $recovered = true;
            }
            $this->remember($token, $staff->user_id);

            return $recovered;
        });
    }

    /** Turns the check off. It takes a code, so that a borrowed session cannot remove it. */
    public function disable(PlatformStaff $staff, PersonalAccessToken $token, string $code): void
    {
        DB::transaction(function () use ($staff, $token, $code) {
            $this->verify($staff, $token, $code);
            $this->forget($staff->fresh());
        });
    }

    /** Helps a colleague who lost their phone. They sign in again and can enrol a new one. */
    public function reset(PlatformStaff $staff): void
    {
        $this->forget($staff);
        User::find($staff->user_id)?->tokens()->delete();
    }

    public function verifiedAt(PersonalAccessToken $token): ?Carbon
    {
        $time = DB::table('platform_verifications')->where('token_id', $token->id)->where('user_id', $token->tokenable_id)->value('verified_at');
        $verified = $time ? Carbon::parse($time) : null;

        return $verified?->gt(now()->subHours(config('billing.platform.session_hours'))) ? $verified : null;
    }

    public function isFresh(PersonalAccessToken $token): bool
    {
        return (bool) $this->verifiedAt($token)?->gt(now()->subMinutes(config('billing.platform.fresh_minutes')));
    }

    private function forget(PlatformStaff $staff): void
    {
        $staff->update(['totp_secret' => null, 'totp_confirmed_at' => null, 'totp_last_step' => null, 'recovery_codes' => null]);
        DB::table('platform_verifications')->where('user_id', $staff->user_id)->delete();
    }

    private function useCode(PlatformStaff $staff, string $code): bool
    {
        $step = preg_match('/\A\d{6}\z/', $code) ? $this->totp->match($staff->totp_secret, $code, $staff->totp_last_step) : null;
        if ($step !== null) {
            $staff->update(['totp_last_step' => $step]);
        }

        return $step !== null;
    }

    private function useRecoveryCode(PlatformStaff $staff, string $code): bool
    {
        $hash = $this->hash(Str::lower(trim($code)));
        $left = array_values(array_filter($staff->recovery_codes ?? [], fn ($saved) => !hash_equals($saved, $hash)));
        if (count($left) === count($staff->recovery_codes ?? [])) {
            return false;
        }
        $staff->update(['recovery_codes' => $left]);

        return true;
    }

    private function remember(PersonalAccessToken $token, int $userId): void
    {
        DB::table('platform_verifications')->updateOrInsert(['token_id' => $token->id], ['user_id' => $userId, 'verified_at' => now()]);
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, config('app.key'));
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['code' => 'The code is wrong or was already used. Enter the next code from your app.']);
    }
}
