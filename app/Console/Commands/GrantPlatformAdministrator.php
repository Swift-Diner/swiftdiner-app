<?php

namespace App\Console\Commands;

use App\Enums\Status;
use App\Models\Platform\PlatformStaff;
use App\Models\User;
use App\Platform\PlatformActor;
use App\Platform\PlatformRole;
use App\Platform\StaffDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class GrantPlatformAdministrator extends Command
{
    protected $signature = 'platform:grant-administrator {email : A verified SwiftDinner account} {--reason= : Recorded in the audit log} {--recover : Allow this when an administrator already exists}';

    protected $description = 'Make a verified account the first platform administrator';

    public function handle(StaffDirectory $directory, PlatformActor $actor): int
    {
        $users = User::whereRaw('LOWER(email) = ?', [Str::lower($this->argument('email'))])->limit(2)->get();
        $user = $users->count() === 1 ? $users->first() : null;
        if (!$user || $user->status !== Status::ACTIVE || !$user->restaurant_email_verified_at) {
            $this->error('Choose an active account whose email address is verified.');

            return self::FAILURE;
        }
        $exists = PlatformStaff::active()->where('role', PlatformRole::Administrator)->exists();
        if ($exists && !$this->option('recover')) {
            $this->error('An administrator already exists and can add staff at /platform. Use --recover if every administrator has lost access.');

            return self::FAILURE;
        }
        $reason = $this->option('reason') ?: ($exists ? null : 'First platform administrator');
        if (!$reason) {
            $this->error('Give a --reason for the audit log.');

            return self::FAILURE;
        }
        if (!$this->confirm("Give {$user->email} full platform access?", !$this->input->isInteractive())) {
            return self::FAILURE;
        }

        $actor->becomeConsole();
        $directory->assign($user, PlatformRole::Administrator, [], $reason);
        $this->info('Access granted. Sign in and open /platform. Two-step sign-in is optional and can be turned on there.');

        return self::SUCCESS;
    }
}
