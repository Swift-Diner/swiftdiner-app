<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class PlatformAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['before' => 'array', 'after' => 'array'];

    protected static function booted(): void
    {
        $refuse = fn () => throw new LogicException('Audit records cannot change.');
        static::updating($refuse);
        static::deleting($refuse);
    }
}
