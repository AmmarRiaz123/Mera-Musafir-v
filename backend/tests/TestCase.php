<?php

namespace Tests;

use App\Models\GroupChat;
use App\Models\Trip;
use App\Models\TripMember;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\PermissionRegistrar;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Spatie caches the role table. Factories create roles on the fly, so a
        // stale cache would make hasRole() answer for the previous test's data.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // The array cache store lives for the whole PHP process, so rate-limit
        // counters and matching caches would otherwise leak from one test into
        // the next — and a test's result would depend on what ran before it.
        Cache::flush();
    }

    /**
     * Seat a user on a trip the way the app does — the membership row and the
     * headcount move together. Doing this by hand in each test is how counts
     * quietly drift out of sync with reality.
     */
    protected function seatMember(Trip $trip, User $user, string $role = 'member', string $status = 'joined'): TripMember
    {
        $member = TripMember::updateOrCreate(
            ['trip_id' => $trip->id, 'user_id' => $user->id],
            [
                'status' => $status,
                'role' => $role,
                'joined_at' => $status === 'joined' ? now() : null,
            ],
        );

        if ($status === 'joined') {
            $trip->increment('current_count');
            $trip->refresh();
        }

        return $member;
    }

    /**
     * A trip with its host seated and its chat created — what TripController@store
     * actually leaves behind, which factories alone don't reproduce.
     */
    protected function hostedTrip(User $host, array $attributes = []): Trip
    {
        $trip = Trip::factory()->create([...$attributes, 'creator_id' => $host->id]);

        $this->seatMember($trip, $host, role: 'host');

        GroupChat::create(['trip_id' => $trip->id, 'name' => $trip->title . ' Chat']);

        return $trip->refresh();
    }
}
