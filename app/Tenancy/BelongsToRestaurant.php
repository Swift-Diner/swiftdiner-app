<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

trait BelongsToRestaurant
{
    public static function bootBelongsToRestaurant(): void
    {
        static::addGlobalScope('restaurant', function (Builder $builder) {
            $builder->where($builder->getModel()->qualifyColumn('restaurant_id'), app(RestaurantContext::class)->id());
        });

        static::creating(function (Model $model) {
            $model->restaurant_id = app(RestaurantContext::class)->id();
        });

        static::saving(function (Model $model) {
            $restaurantId = app(RestaurantContext::class)->id();
            if (!$restaurantId) {
                return;
            }

            foreach (RestaurantTables::REFERENCES[$model->getTable()] ?? [] as $column => $table) {
                $value = $model->getAttribute($column);
                if ($value && $model->isDirty($column)
                    && !DB::table($table)->where('restaurant_id', $restaurantId)->where('id', $value)->exists()) {
                    throw ValidationException::withMessages([$column => 'Choose a record from this restaurant.']);
                }
            }
        });
    }
}
