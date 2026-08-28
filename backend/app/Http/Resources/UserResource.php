<?php

namespace App\Http\Resources;

use App\Support\ImageUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'type' => $this->type,
            'avatar' => ImageUrl::resolve($this->avatar),
            'bio' => $this->bio,
            'city' => $this->city,
            'gender' => $this->gender,
            'reputation_score' => $this->reputation_score,
            'is_verified' => $this->is_verified,
            'is_blocked' => $this->is_blocked,
            // Drives the admin console's visibility and route guard.
            //
            // hasRole() loads the roles relation per model, which is fine for
            // one user and an N+1 for a list of them — a 21-member trip cost 21
            // role lookups. Endpoints that render many users eager-load `roles`
            // and hit the first branch; single-user responses fall through.
            'is_admin' => $this->relationLoaded('roles')
                ? $this->roles->contains('name', 'admin')
                : $this->hasRole('admin'),
            // Lets the app route an agency to its own dashboard instead of the
            // traveller home. Only resolved for agency accounts.
            'agency_slug' => $this->type === 'agency' ? $this->agency?->slug : null,
            'preferences' => $this->preferences,
            'dm_privacy' => $this->dm_privacy,
            'roles' => $this->whenLoaded('roles', function () {
                return $this->roles->pluck('name');
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
