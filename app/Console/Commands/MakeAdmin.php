<?php

namespace App\Console\Commands;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\User;
use App\Platform\PlatformActor;
use App\Platform\PlatformAudit;
use App\Platform\PlatformRole;
use App\Platform\StaffDirectory;
use App\Services\WorkspaceAccountService;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MakeAdmin extends Command
{
    /** The audit log needs a reason for every change of access. */
    private const REASON = 'Added with make:admin';

    protected $signature = 'make:admin';

    protected $description = 'Create a platform administrator, or give an existing account full platform access';

    public function handle(StaffDirectory $directory, WorkspaceAccountService $accounts, PlatformAudit $audit, PlatformActor $actor): int
    {
        if (!$this->input->isInteractive()) {
            $this->error('Run this in a terminal, because it asks for a password.');

            return self::FAILURE;
        }
        try {
            $email = Str::lower($this->prompt('email', fn () => trim((string) $this->ask('Email'))));
            $user = $this->account($email);
            if ($user && !$this->confirm("{$user->name} already uses {$user->email}. Give this account full platform access?")) {
                return self::FAILURE;
            }
            $new = $user ? null : ['name' => $this->prompt('name', fn () => $this->ask('Name')), 'password' => $this->password()];

            $actor->becomeConsole();
            DB::transaction(function () use ($user, $new, $email, $accounts, $audit, $directory) {
                if (!$user) {
                    // Whoever can run this command is trusted to give the right address, so it counts as verified.
                    $user = $accounts->create($new['name'], $email, $new['password'], verified: true);
                    $audit->record('user.created', 'succeeded', $user, reason: self::REASON);
                }
                $directory->assign($user, PlatformRole::Administrator, [], self::REASON);
            });
        } catch (ValidationException $exception) {
            $this->showErrors($exception);

            return self::FAILURE;
        }
        $this->info(($user ? 'Access granted.' : 'Admin created.')." Sign in as {$email} and open /platform.");

        return self::SUCCESS;
    }

    /** An address that is taken is never reused for a new account, whatever state the account is in. */
    private function account(string $email): ?User
    {
        $users = User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();
        if ($users->isEmpty()) {
            return null;
        }
        $user = $users->count() === 1 ? $users->first() : null;
        if (!$user || $user->trashed() || $user->status !== Status::ACTIVE || $user->is_guest === Ask::YES || !$user->restaurant_email_verified_at) {
            throw ValidationException::withMessages(['email' => 'This address belongs to an account that is inactive, deleted, or not verified. Fix that account or use another address.']);
        }

        return $user;
    }

    /** Typed at a hidden prompt only, because an option would leave it in the shell history. */
    private function password(): string
    {
        while (true) {
            $password = $this->prompt('password', fn () => $this->secret('Password, at least 8 characters'));
            if ($this->secret('Repeat the password') === $password) {
                return $password;
            }
            $this->error('The passwords do not match. Try again.');
        }
    }

    /** Asks again until the answer is valid. */
    private function prompt(string $field, Closure $ask): string
    {
        while (true) {
            try {
                return Validator::make([$field => $ask()], [$field => WorkspaceAccountService::RULES[$field]])->validate()[$field];
            } catch (ValidationException $exception) {
                $this->showErrors($exception);
            }
        }
    }

    private function showErrors(ValidationException $exception): void
    {
        foreach (Arr::flatten($exception->errors()) as $message) {
            $this->error($message);
        }
    }
}
