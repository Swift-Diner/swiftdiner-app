<?php

namespace App\Services;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Creates accounts that sign in with their own email address, whoever asks for them. */
class WorkspaceAccountService
{
    public const RULES = [
        'name' => ['required', 'string', 'max:190'],
        'email' => ['required', 'email', 'max:254'],
        'password' => ['required', 'string', 'min:8', 'max:72'],
    ];

    /**
     * Expects values that passed RULES. Set $verified only when someone trusted vouches for the address.
     *
     * @throws ValidationException when the address already belongs to an account, even a deleted one
     */
    public function create(string $name, string $email, string $password, bool $verified = false): User
    {
        $email = Str::lower($email);

        try {
            return DB::transaction(function () use ($name, $email, $password, $verified) {
                if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                    throw $this->duplicate();
                }
                $user = new User([
                    'name' => $name,
                    'username' => Str::slug($name).'-'.Str::lower(Str::random(8)),
                    'email' => $email,
                    'password' => Hash::make($password),
                    'is_guest' => Ask::NO,
                    'status' => Status::ACTIVE,
                ]);
                $user->workspace_registered = true;
                if ($verified) {
                    $user->forceFill(['email_verified_at' => now(), 'restaurant_email_verified_at' => now()]);
                }
                $user->save();
                DB::table('workspace_email_addresses')->insert(['email' => $email, 'user_id' => $user->id]);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate();
        }
    }

    private function duplicate(): ValidationException
    {
        return ValidationException::withMessages(['email' => 'An account already uses this email address. Sign in to continue.']);
    }
}
