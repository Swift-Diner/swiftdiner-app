<?php

namespace App\Platform;

use App\Models\Platform\PlatformStaff;
use App\Models\User;
use Illuminate\Support\Str;

/** The verified staff member behind the current request, or the operator running a command. */
class PlatformActor
{
    public ?PlatformStaff $staff = null;

    public ?User $user = null;

    public string $label = 'system';

    private ?string $correlationId = null;

    public function become(User $user, PlatformStaff $staff): void
    {
        $this->user = $user;
        $this->staff = $staff;
        $this->label = Str::limit((string) $user->email, 180, '');
    }

    /** Commands have no signed-in user, so they are recorded under the operating system account that runs them. */
    public function becomeConsole(): void
    {
        $account = function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid()) : false;
        $this->label = 'console:'.($account['name'] ?? 'unknown');
    }

    public function id(): ?int
    {
        return $this->user?->id;
    }

    public function can(PlatformPermission $permission): bool
    {
        return (bool) $this->staff?->allows($permission);
    }

    public function correlationId(): string
    {
        return $this->correlationId ??= (string) Str::uuid();
    }
}
