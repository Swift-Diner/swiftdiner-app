<?php

namespace App\Services;

use App\Enums\Ask;
use App\Enums\Status;
use App\Exceptions\GoogleSignInRefused;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Two\User as GoogleUser;

/** Finds, connects or creates the account behind a Google sign-in. */
class GoogleAccountService
{
    public function __construct(private WorkspaceAccountService $accounts) {}

    /**
     * @return array{user: User, created: bool, password_removed: bool}
     *
     * @throws GoogleSignInRefused
     */
    public function resolve(GoogleUser $google): array
    {
        $id = (string) $google->getId();
        $email = Str::lower(trim((string) $google->getEmail()));
        $profile = $google->getRaw();
        if ($id === '' || $email === '' || !filter_var($profile['email_verified'] ?? false, FILTER_VALIDATE_BOOL)) {
            throw GoogleSignInRefused::unconfirmedEmail();
        }

        // Google's ID never changes or gets reused, unlike an email address, so it always comes first.
        if ($user = User::withTrashed()->where('google_id', $id)->first()) {
            return $this->result(SignInService::allows($user) ? $user : throw GoogleSignInRefused::unavailable());
        }

        // Google only vouches for addresses it runs. It checked any other address once, maybe under an earlier owner.
        $vouched = Str::endsWith($email, '@gmail.com') || !empty($profile['hd']);
        $matches = User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->get();
        if ($matches->isEmpty()) {
            return $this->create($google, $id, $email, $vouched);
        }

        $usable = $matches->filter(SignInService::allows(...));
        if ($usable->count() !== 1) {
            throw GoogleSignInRefused::unavailable();
        }

        return $vouched ? $this->connect($usable->first(), $id) : throw GoogleSignInRefused::needsPassword();
    }

    private function create(GoogleUser $google, string $id, string $email, bool $vouched): array
    {
        $name = Str::limit(trim((string) $google->getName()), 190, '') ?: Str::before($email, '@');
        $user = DB::transaction(function () use ($name, $id, $email, $vouched) {
            $user = $this->accounts->create($name, $email, Str::random(64), $vouched);
            $user->forceFill(['google_id' => $id])->save();

            return $user;
        });

        return $this->result($user, created: true);
    }

    private function connect(User $account, string $id): array
    {
        return DB::transaction(function () use ($account, $id) {
            $user = User::whereKey($account->id)->where('status', Status::ACTIVE)->where('is_guest', Ask::NO)->lockForUpdate()->first();
            if (!$user || $user->email !== $account->email) {
                throw GoogleSignInRefused::unavailable();
            }
            if ($user->google_id && $user->google_id !== $id) {
                throw GoogleSignInRefused::needsPassword();
            }

            $user->google_id = $id;
            $unconfirmed = !$user->restaurant_email_verified_at;
            if ($unconfirmed) {
                // Nobody had proved they own this address, so the password may belong to someone else.
                $user->forceFill([
                    'password' => Hash::make(Str::random(64)),
                    'remember_token' => Str::random(60),
                    'email_verified_at' => $user->email_verified_at ?? now(),
                    'restaurant_email_verified_at' => now(),
                ]);
                $user->tokens()->delete();
            }
            $user->save();

            return $this->result($user, passwordRemoved: $unconfirmed);
        });
    }

    private function result(User $user, bool $created = false, bool $passwordRemoved = false): array
    {
        return ['user' => $user, 'created' => $created, 'password_removed' => $passwordRemoved];
    }
}
