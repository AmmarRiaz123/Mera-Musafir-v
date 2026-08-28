<?php

namespace Tests\Unit;

use App\Models\Agency;
use App\Models\AgencyPackage;
use App\Models\Booking;
use App\Models\TripMember;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class BookingServiceTest extends TestCase
{
    use RefreshDatabase;

    private BookingService $service;
    private AgencyPackage $package;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();

        $this->service = app(BookingService::class);

        $agencyUser = User::factory()->agency()->create();
        $agency = Agency::factory()->create(['user_id' => $agencyUser->id]);
        $this->package = AgencyPackage::factory()->create([
            'agency_id' => $agency->id,
            'max_capacity' => 10,
            'booked_count' => 0,
        ]);
    }

    private function booking(int $travellers = 1, array $attributes = []): Booking
    {
        $this->package->increment('booked_count', $travellers);

        return Booking::factory()->forTravelers($travellers)->create([
            'agency_package_id' => $this->package->id,
            ...$attributes,
        ]);
    }

    // ── Approving ──────────────────────────────────────────────────────

    public function test_approving_opens_a_48_hour_window_and_seats_nobody(): void
    {
        $booking = $this->service->approve($this->booking());

        $this->assertSame('approved', $booking->status);
        $this->assertEqualsWithDelta(
            now()->addHours(BookingService::PAYMENT_WINDOW_HOURS)->timestamp,
            $booking->payment_due_at->timestamp,
            60,
        );

        // No group trip yet — vetting is not seating.
        $this->assertNull($this->package->fresh()->trip);
    }

    public function test_approving_twice_does_not_move_the_original_approval_time(): void
    {
        $booking = $this->service->approve($this->booking());
        $firstApproval = $booking->approved_at;

        $this->travel(2)->hours();
        $booking = $this->service->approve($booking->fresh());

        $this->assertEquals($firstApproval, $booking->approved_at);
    }

    public function test_a_cancelled_booking_cannot_be_approved(): void
    {
        $booking = $this->booking(1, ['status' => 'cancelled']);

        $this->assertSame('cancelled', $this->service->approve($booking)->status);
    }

    // ── Confirming ─────────────────────────────────────────────────────

    public function test_confirming_opens_the_group_trip_with_a_chat_and_an_agency_host(): void
    {
        $booking = $this->service->confirm($this->booking(2));

        $trip = $this->package->fresh()->trip;

        $this->assertNotNull($trip);
        $this->assertNotNull($trip->chat);
        $this->assertSame('invite_only', $trip->visibility);
        $this->assertSame($this->package->agency->user_id, $trip->creator_id);

        // The agency host holds no paid seat.
        $this->assertSame(2, $trip->current_count);

        $this->assertDatabaseHas('trip_members', [
            'trip_id' => $trip->id,
            'user_id' => $this->package->agency->user_id,
            'role' => 'host',
        ]);
        $this->assertDatabaseHas('trip_members', [
            'trip_id' => $trip->id,
            'user_id' => $booking->user_id,
            'role' => 'member',
            'status' => 'joined',
        ]);
    }

    public function test_a_second_booking_joins_the_existing_trip_rather_than_making_another(): void
    {
        $this->service->confirm($this->booking(2));
        $this->service->confirm($this->booking(3));

        $this->assertSame(1, \App\Models\Trip::where('package_id', $this->package->id)->count());
        $this->assertSame(5, $this->package->fresh()->trip->current_count);
    }

    public function test_confirming_twice_does_not_seat_the_same_person_twice(): void
    {
        $booking = $this->booking(2);

        $this->service->confirm($booking);
        $this->service->confirm($booking->fresh());

        $trip = $this->package->fresh()->trip;

        $this->assertSame(2, $trip->current_count, 'A repeated confirm must not double the headcount.');
        $this->assertSame(1, TripMember::where('trip_id', $trip->id)->where('user_id', $booking->user_id)->count());
    }

    // ── Releasing ──────────────────────────────────────────────────────

    public function test_releasing_gives_back_the_package_seats_and_the_trip_place(): void
    {
        $booking = $this->booking(3);
        $this->service->confirm($booking);

        $trip = $this->package->fresh()->trip;
        $this->assertSame(3, $this->package->fresh()->booked_count);
        $this->assertSame(3, $trip->current_count);

        $this->service->release($booking->fresh());

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(0, $this->package->fresh()->booked_count);
        $this->assertSame(0, $trip->fresh()->current_count);
        $this->assertFalse(
            TripMember::where('trip_id', $trip->id)->where('user_id', $booking->user_id)->exists(),
        );
    }

    public function test_releasing_twice_releases_nothing_extra(): void
    {
        $booking = $this->booking(2);
        $this->service->confirm($booking);

        $this->service->release($booking->fresh());
        $this->service->release($booking->fresh());

        // Not -2: a second release must be a no-op, or capacity goes negative.
        $this->assertSame(0, $this->package->fresh()->booked_count);
        $this->assertSame(0, $this->package->fresh()->trip->current_count);
    }

    // ── Expiry ─────────────────────────────────────────────────────────

    public function test_an_unpaid_approved_booking_past_its_window_is_released(): void
    {
        $stale = $this->booking(2, [
            'status' => 'approved',
            'payment_status' => 'unpaid',
            'payment_due_at' => now()->subHour(),
        ]);

        $released = $this->service->expireUnpaid($this->package->id);

        $this->assertSame(1, $released);
        $this->assertSame('cancelled', $stale->fresh()->status);
        $this->assertSame(0, $this->package->fresh()->booked_count);
    }

    public function test_a_booking_still_inside_its_window_is_left_alone(): void
    {
        $fresh = $this->booking(2, [
            'status' => 'approved',
            'payment_status' => 'unpaid',
            'payment_due_at' => now()->addHours(5),
        ]);

        $this->assertSame(0, $this->service->expireUnpaid($this->package->id));
        $this->assertSame('approved', $fresh->fresh()->status);
        $this->assertSame(2, $this->package->fresh()->booked_count);
    }

    public function test_a_paid_booking_is_never_expired(): void
    {
        $paid = $this->booking(1, [
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_due_at' => now()->subWeek(),
        ]);

        $this->assertSame(0, $this->service->expireUnpaid($this->package->id));
        $this->assertSame('confirmed', $paid->fresh()->status);
    }
}
