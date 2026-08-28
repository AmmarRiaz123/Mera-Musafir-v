<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyPackage;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\TripMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The vet-then-pay lifecycle: request → agency approves → traveller pays within
 * 48h → seat confirmed and seated on the package's group trip.
 */
class BookingPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $agencyUser;
    private Agency $agency;
    private AgencyPackage $package;
    private User $traveller;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();

        $this->agencyUser = User::factory()->agency()->create();
        $this->agency = Agency::factory()->pro()->create(['user_id' => $this->agencyUser->id]);
        $this->package = AgencyPackage::factory()->priced(10000)->create([
            'agency_id' => $this->agency->id,
            'max_capacity' => 10,
        ]);
        $this->traveller = User::factory()->create();
    }

    private function book(int $travellers = 1): Booking
    {
        $this->actingAs($this->traveller, 'sanctum')
            ->postJson("/api/v1/packages/{$this->package->slug}/book", ['travelers_count' => $travellers])
            ->assertSuccessful();

        return Booking::where('user_id', $this->traveller->id)->sole();
    }

    // ── Requesting ─────────────────────────────────────────────────────

    public function test_booking_totals_price_by_traveller_count_and_starts_pending(): void
    {
        $booking = $this->book(3);

        $this->assertSame('pending', $booking->status);
        $this->assertSame('unpaid', $booking->payment_status);
        $this->assertSame(30000, $booking->total_amount);
        $this->assertSame(3, $this->package->fresh()->booked_count);
    }

    public function test_an_agency_account_cannot_book_any_package(): void
    {
        $otherAgencyUser = User::factory()->agency()->create();
        Agency::factory()->create(['user_id' => $otherAgencyUser->id]);

        $this->actingAs($otherAgencyUser, 'sanctum')
            ->postJson("/api/v1/packages/{$this->package->slug}/book", ['travelers_count' => 1])
            ->assertStatus(403)
            ->assertJsonPath('code', 'agency_cannot_book');
    }

    public function test_a_package_cannot_be_overbooked(): void
    {
        $this->actingAs($this->traveller, 'sanctum')
            ->postJson("/api/v1/packages/{$this->package->slug}/book", ['travelers_count' => 11])
            ->assertStatus(422);

        $this->assertSame(0, $this->package->fresh()->booked_count);
    }

    public function test_a_draft_package_cannot_be_booked(): void
    {
        $draft = AgencyPackage::factory()->draft()->create(['agency_id' => $this->agency->id]);

        $this->actingAs($this->traveller, 'sanctum')
            ->postJson("/api/v1/packages/{$draft->slug}/book", ['travelers_count' => 1])
            ->assertStatus(422);
    }

    public function test_the_same_traveller_cannot_hold_two_active_bookings(): void
    {
        $this->book();

        $this->actingAs($this->traveller, 'sanctum')
            ->postJson("/api/v1/packages/{$this->package->slug}/book", ['travelers_count' => 1])
            ->assertStatus(422);
    }

    // ── Paying ─────────────────────────────────────────────────────────

    public function test_a_traveller_cannot_pay_before_the_agency_approves(): void
    {
        $booking = $this->book();

        $this->actingAs($this->traveller, 'sanctum')
            ->postJson('/api/v1/payments/initiate', ['type' => 'booking', 'id' => $booking->id])
            ->assertStatus(422)
            ->assertJsonPath('message', "The agency hasn't approved this booking yet — you'll be able to pay once they do.");

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_nobody_can_pay_for_someone_elses_booking(): void
    {
        $booking = $this->book();
        $booking->update(['status' => 'approved', 'payment_due_at' => now()->addDay()]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/v1/payments/initiate', ['type' => 'booking', 'id' => $booking->id])
            ->assertStatus(403);
    }

    public function test_the_full_happy_path_confirms_the_seat_and_seats_them_on_the_group_trip(): void
    {
        $booking = $this->book(2);

        // Agency approves — opens a payment window, seats nobody yet.
        $this->actingAs($this->agencyUser, 'sanctum')
            ->postJson("/api/v1/packages/{$this->package->slug}/bookings/{$booking->id}/confirm")
            ->assertSuccessful();

        $booking->refresh();
        $this->assertSame('approved', $booking->status);
        $this->assertNotNull($booking->payment_due_at);

        // Traveller pays through the sandbox gateway, which settles inline.
        $this->actingAs($this->traveller, 'sanctum')
            ->postJson('/api/v1/payments/initiate', ['type' => 'booking', 'id' => $booking->id])
            ->assertSuccessful();

        $booking->refresh();
        $this->assertSame('confirmed', $booking->status);
        $this->assertSame('paid', $booking->payment_status);

        $payment = Payment::where('payable_id', $booking->id)->sole();
        $this->assertSame('succeeded', $payment->status);
        $this->assertSame(20000, $payment->amount);

        // 5% platform commission, stored on the row.
        $this->assertSame(1000, $payment->commission);
        $this->assertSame(19000, $payment->net_amount);

        // Seated on the auto-created group trip — by seats, not by head.
        $trip = $this->package->fresh()->trip;
        $this->assertNotNull($trip, 'Paying should open the package group trip.');
        $this->assertNotNull($trip->chat, 'The group trip must have a chat.');
        $this->assertDatabaseHas('trip_members', [
            'trip_id' => $trip->id,
            'user_id' => $this->traveller->id,
            'status' => 'joined',
        ]);
        $this->assertSame(2, $trip->current_count, 'A party of two fills two seats.');
    }

    public function test_a_declined_payment_leaves_the_booking_approved_and_unpaid(): void
    {
        $booking = $this->book();
        $booking->update(['status' => 'approved', 'payment_due_at' => now()->addDay()]);

        $this->actingAs($this->traveller, 'sanctum')
            ->postJson('/api/v1/payments/initiate', [
                'type' => 'booking',
                'id' => $booking->id,
                'simulate' => 'fail',
            ])
            // 402 Payment Required — the request was fine, the bank said no.
            ->assertStatus(402);

        $booking->refresh();
        $this->assertSame('approved', $booking->status);
        $this->assertSame('unpaid', $booking->payment_status);
        $this->assertSame('failed', Payment::where('payable_id', $booking->id)->sole()->status);
    }

    public function test_payment_is_refused_once_the_window_has_lapsed(): void
    {
        $booking = $this->book();
        $booking->update([
            'status' => 'approved',
            'approved_at' => now()->subDays(3),
            'payment_due_at' => now()->subHour(),
        ]);

        $this->actingAs($this->traveller, 'sanctum')
            ->postJson('/api/v1/payments/initiate', ['type' => 'booking', 'id' => $booking->id])
            ->assertStatus(422);

        // And the seat goes back to the package rather than being held forever.
        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(0, $this->package->fresh()->booked_count);
    }

    public function test_a_refund_gives_back_the_seat_and_the_trip_place(): void
    {
        $booking = $this->book(2);
        $booking->update(['status' => 'approved', 'payment_due_at' => now()->addDay()]);

        $this->actingAs($this->traveller, 'sanctum')
            ->postJson('/api/v1/payments/initiate', ['type' => 'booking', 'id' => $booking->id])
            ->assertSuccessful();

        $payment = Payment::where('payable_id', $booking->id)->sole();
        $trip = $this->package->fresh()->trip;
        $this->assertSame(2, $trip->current_count);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/payments/{$payment->id}/refund")
            ->assertSuccessful();

        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame('cancelled', $booking->fresh()->status);

        // Seats come back on every axis — package, trip headcount, membership.
        $this->assertSame(0, $this->package->fresh()->booked_count);
        $this->assertSame(0, $trip->fresh()->current_count);
        $this->assertFalse(
            TripMember::where('trip_id', $trip->id)->where('user_id', $this->traveller->id)->exists(),
        );
    }
}
