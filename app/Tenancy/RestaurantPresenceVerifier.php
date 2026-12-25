<?php

namespace App\Tenancy;

use Illuminate\Validation\DatabasePresenceVerifier;

class RestaurantPresenceVerifier extends DatabasePresenceVerifier
{
    protected function table($table)
    {
        $query = parent::table($table);
        if (in_array($table, RestaurantTables::OWNED, true)) {
            $query->where('restaurant_id', app(RestaurantContext::class)->id());
        }

        return $query;
    }
}
