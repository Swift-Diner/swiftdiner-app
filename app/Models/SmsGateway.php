<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsGateway extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope('platform', fn ($query) => $query->whereNull('sms_gateways.restaurant_id'));
    }

    protected $table = "sms_gateways";
    protected $fillable = ['name', 'slug', 'misc', 'status'];
    protected $casts = [
        'id'     => 'integer',
        'name'   => 'string',
        'slug'   => 'string',
        'misc'   => 'string',
        'status' => 'integer',
    ];


    public function gatewayOptions(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(GatewayOption::class, 'model')->withoutGlobalScope('restaurant')->whereNull('restaurant_id');
    }
}
