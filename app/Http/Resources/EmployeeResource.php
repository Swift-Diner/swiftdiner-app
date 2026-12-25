<?php

namespace App\Http\Resources;

use App\Tenancy\RestaurantContext;
use App\Tenancy\RestaurantPeople;

use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function toArray($request): array
    {
        $scoped = app(RestaurantContext::class)->id() !== null;
        $membership = $scoped ? $this->selectedRestaurantMembership : null;
        $role = $scoped ? $membership?->role : $this->roles->first();
        $people = app(RestaurantPeople::class);

        return [
            "id"           => $this->id,
            "name"         => $this->name,
            "username"     => $this->username,
            "email"        => $this->email,
            "branch_id"    => $scoped ? $people->branchId($this->resource) : $this->branch_id,
            "phone"        => $this->phone === null ? '' : $this->phone,
            "status"       => $this->status,
            "role_id"      => $role?->id,
            "role"         => $role?->name,
            "image"        => $this->image,
            "country_code" => $this->country_code,
            "can_manage_account" => !$scoped || $people->canManageAccount($this->resource),
        ];
    }
}
