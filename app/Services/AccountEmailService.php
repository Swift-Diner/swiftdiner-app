<?php

namespace App\Services;

use App\Enums\Status;
use App\Events\SendResetPassword;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/** Sends the verification link and recovery code emails, for users themselves and for support staff. */
class AccountEmailService
{
    public function sendVerification(User $user): void
    {
        $url = URL::temporarySignedRoute('workspace.email.verify', now()->addHour(), [
            'user' => $user->id,
            'email' => sha1($user->email),
        ]);

        Mail::raw("Verify your SwiftDinner email address:\n\n".$url, fn ($message) => $message->to($user->email)->subject('Verify your SwiftDinner email'));
    }

    /** Emails a code to the account holder. It is never returned to the caller. */
    public function sendRecoveryCode(string $email): void
    {
        $email = Str::lower($email);
        $users = User::whereRaw('LOWER(email) = ?', [$email])->where('status', Status::ACTIVE)->limit(2)->get();
        if ($users->count() !== 1) {
            return;
        }

        $code = random_int(100000, 999999);
        DB::transaction(function () use ($email, $code) {
            DB::table('password_resets')->where('email', $email)->delete();
            DB::table('password_resets')->insert([
                'email' => $email, 'token' => Hash::make((string) $code), 'created_at' => now(),
            ]);
        });
        SendResetPassword::dispatch(['email' => $users->first()->email, 'pin' => $code]);
    }
}
