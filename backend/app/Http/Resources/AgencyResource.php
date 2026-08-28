<?php

namespace App\Http\Resources;

use App\Support\ImageUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AgencyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Agency routes are public, so the default guard is never authenticated
        // even when a Bearer token is sent — resolve it through sanctum or
        // `is_following` is always false and the Follow button resets on reload.
        $authUser = auth('sanctum')->user();

        return [
            'id'             => $this->id,
            'business_name'  => $this->business_name,
            'slug'           => $this->slug,
            'description'    => $this->description,
            'logo'           => ImageUrl::resolve($this->logo),
            'cover_image'    => ImageUrl::resolve($this->cover_image),
            'tier'           => $this->tier,
            'is_verified'    => $this->is_verified,
            'verified_at'    => $this->verified_at?->toDateTimeString(),
            'contact_phone'  => $this->contact_phone,
            'contact_email'  => $this->contact_email,
            'follower_count' => $this->follower_count,
            'total_trips'    => $this->total_trips,
            'packages_count' => $this->whenCounted('packages'),
            'user'           => new UserResource($this->whenLoaded('user')),
            'is_following'   => $this->isFollowedBy($authUser),
            'created_at'     => $this->created_at->toDateTimeString(),
        ];
    }

    /**
     * Listing endpoints attach a `viewer_follows` count (or pre-filter the
     * followers relation) so a page of packages resolves this once for everyone
     * instead of running an EXISTS per card. Anything that hasn't done that
     * falls through to the direct check.
     */
    private function isFollowedBy(?\App\Models\User $authUser): bool
    {
        if (!$authUser) {
            return false;
        }

        if (isset($this->viewer_follows)) {
            return (bool) $this->viewer_follows;
        }

        if ($this->relationLoaded('followers')) {
            return $this->followers->contains('id', $authUser->id);
        }

        return $this->followers()->where('user_id', $authUser->id)->exists();
    }
}
