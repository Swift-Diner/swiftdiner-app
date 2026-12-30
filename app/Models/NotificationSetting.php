<?php

namespace App\Models;

use App\Tenancy\RestaurantSettings;

use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class NotificationSetting extends Model implements HasMedia
{
    protected static function booted(): void
    {
        static::addGlobalScope('platform', RestaurantSettings::platformScope(...));
    }

    use InteractsWithMedia;

    protected $table = "settings";

}
