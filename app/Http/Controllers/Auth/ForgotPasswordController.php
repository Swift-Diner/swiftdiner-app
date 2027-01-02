<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountEmailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ForgotPasswordController extends Controller
{
    public function forgotPassword(Request $request, AccountEmailService $emails): JsonResponse
    {
        $emails->sendRecoveryCode($this->email($request));

        return response()->json(['message' => 'If an account uses this email, a verification code has been sent.']);
    }

    public function verifyCode(Request $request): JsonResponse
    {
        $email = $this->email($request);
        $code = (string) $request->validate(['code' => ['required', 'digits:6']])['code'];
        $token = Str::random(64);

        DB::transaction(function () use ($email, $code, $token) {
            $row = DB::table('password_resets')->where('email', $email)->lockForUpdate()->latest('created_at')->first();
            if (!$row || $row->verified_at || now()->subMinutes(10)->gt($row->created_at)
                || !Hash::isHashed($row->token) || !Hash::check($code, $row->token)) {
                throw ValidationException::withMessages(['code' => 'The verification code is invalid or expired.']);
            }
            DB::table('password_resets')->where('email', $email)->update(['token' => Hash::make($token), 'verified_at' => now()]);
        });

        return response()->json(['message' => 'You can now reset your password.', 'reset_token' => $token]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $email = $this->email($request);
        $data = $request->validate([
            'reset_token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'string', 'min:6', 'max:72', 'confirmed'],
        ]);

        DB::transaction(function () use ($email, $data) {
            $row = DB::table('password_resets')->where('email', $email)->lockForUpdate()->latest('created_at')->first();
            $users = User::whereRaw('LOWER(email) = ?', [$email])->where('status', Status::ACTIVE)->limit(2)->get();
            if (!$row?->verified_at || now()->subMinutes(10)->gt($row->verified_at)
                || !Hash::check($data['reset_token'], $row->token) || $users->count() !== 1) {
                throw ValidationException::withMessages(['email' => 'The reset session expired. Request a new verification code.']);
            }

            $user = $users->first();
            // Resetting proves who owns the address, so a Google account connected before then has to prove it again.
            $user->forceFill(['password' => Hash::make($data['password']), 'remember_token' => Str::random(60), 'google_id' => null])->save();
            $user->tokens()->delete();
            DB::table('password_resets')->where('email', $email)->delete();
        });

        return response()->json(['message' => 'Your password has been reset.']);
    }

    private function email(Request $request): string
    {
        return Str::lower($request->validate(['email' => ['required', 'email', 'max:254']])['email']);
    }
}
