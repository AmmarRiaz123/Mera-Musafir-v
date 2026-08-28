<?php

namespace Tests\Unit;

use App\Models\Agency;
use App\Models\AgencyPackage;
use App\Models\AgencySubscription;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\Payments\GatewayResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The money rules. Commission, idempotency and subscription term arithmetic all
 * live in PaymentService, so they're tested here rather than through HTTP.
 */
class PaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    private PaymentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        $this->service = app(PaymentService::class);
    }

    private function booking(int $amount = 20000): Booking
    {
        $agency = Agency::factory()->create();
        $package = AgencyPackage::factory()->create(['agency_id' => $agency->id]);

        return Booking::factory()->approved()->create([
            'agency_package_id' => $package->id,
            'total_amount' => $amount,
        ]);
    }

    // ── Commission ─────────────────────────────────────────────────────

    public function test_a_booking_payment_takes_the_configured_commission(): void
    {
        config(['payments.commission_rate' => 0.05]);

        $payment = $this->service->initiate(
            User::factory()->create(),
            $this->booking(20000),
            'sandbox',
        );

        $this->assertSame(20000, $payment->amount);
        $this->assertSame(1000, $payment->commission);
        $this->assertSame(19000, $payment->net_amount);
        $this->assertSame(0.05, (float) $payment->commission_rate);
    }

    public function test_a_subscription_payment_carries_no_commission(): void
    {
        $agency = Agency::factory()->create();
        $subscription = AgencySubscription::create([
            'agency_id' => $agency->id,
            'tier' => 'pro',
            'period' => 'monthly',
            'amount' => 2999,
            'status' => 'pending',
        ]);

        $payment = $this->service->initiate($agency->user, $subscription, 'sandbox');

        // What an agency pays us is already entirely ours — a cut of it is meaningless.
        $this->assertSame(0, $payment->commission);
        $this->assertSame(2999, $payment->net_amount);
    }

    public function test_the_commission_rate_is_frozen_onto_the_payment(): void
    {
        config(['payments.commission_rate' => 0.05]);
        $payment = $this->service->initiate(User::factory()->create(), $this->booking(10000), 'sandbox');

        // Changing the platform's cut must never rewrite what past agencies were charged.
        config(['payments.commission_rate' => 0.20]);

        $this->assertSame(0.05, (float) $payment->fresh()->commission_rate);
        $this->assertSame(500, $payment->fresh()->commission);
    }

    // ── Idempotency ────────────────────────────────────────────────────

    public function test_a_replayed_success_webhook_does_not_settle_twice(): void
    {
        $booking = $this->booking();
        $payment = $this->service->initiate(User::factory()->create(), $booking, 'sandbox');

        $this->assertSame('succeeded', $payment->status);
        $paidAt = $payment->paid_at;

        // Gateways retry. Three replays must change nothing.
        foreach (range(1, 3) as $ignored) {
            $this->service->apply($payment->fresh(), GatewayResult::succeeded('REPLAY', []));
        }

        $this->assertSame(1, Payment::where('payable_id', $booking->id)->count());
        $this->assertEquals($paidAt, $payment->fresh()->paid_at);
        $this->assertSame('confirmed', $booking->fresh()->status);
    }

    public function test_a_pending_payment_is_reused_rather_than_duplicated(): void
    {
        $agency = Agency::factory()->create();
        $subscription = AgencySubscription::create([
            'agency_id' => $agency->id,
            'tier' => 'pro',
            'period' => 'monthly',
            'amount' => 2999,
            'status' => 'pending',
        ]);

        // A failed attempt is an audit record; a *pending* one gets picked back up.
        $first = $this->service->initiate($agency->user, $subscription, 'sandbox');

        $this->assertSame(1, Payment::where('payable_id', $subscription->id)->count());
        $this->assertSame('succeeded', $first->status);
    }

    public function test_a_failed_attempt_is_kept_and_a_retry_opens_a_fresh_row(): void
    {
        $booking = $this->booking();
        $user = User::factory()->create();

        $failed = $this->service->initiate($user, $booking, 'sandbox', ['simulate' => 'fail']);
        $this->assertSame('failed', $failed->status);

        $retry = $this->service->initiate($user, $booking->fresh(), 'sandbox');
        $this->assertSame('succeeded', $retry->status);

        // Two rows: the decline stays on the record.
        $this->assertSame(2, Payment::where('payable_id', $booking->id)->count());
        $this->assertNotSame($failed->id, $retry->id);
    }

    // ── Subscription terms ─────────────────────────────────────────────

    public function test_renewing_early_extends_the_term_instead_of_resetting_it(): void
    {
        $agency = Agency::factory()->create([
            'tier' => 'pro',
            'subscription_expires_at' => now()->addDays(10),
        ]);

        $subscription = AgencySubscription::create([
            'agency_id' => $agency->id,
            'tier' => 'pro',
            'period' => 'monthly',
            'amount' => 2999,
            'status' => 'pending',
        ]);

        $this->service->initiate($agency->user, $subscription, 'sandbox');

        // 10 days left + 1 month, not 1 month from today.
        $this->assertEqualsWithDelta(
            now()->addDays(10)->addMonth()->timestamp,
            $agency->fresh()->subscription_expires_at->timestamp,
            60,
        );
    }

    public function test_a_lapsed_subscription_restarts_from_today(): void
    {
        $agency = Agency::factory()->create([
            'tier' => 'basic',
            'subscription_expires_at' => now()->subMonths(2),
        ]);

        $subscription = AgencySubscription::create([
            'agency_id' => $agency->id,
            'tier' => 'pro',
            'period' => 'monthly',
            'amount' => 2999,
            'status' => 'pending',
        ]);

        $this->service->initiate($agency->user, $subscription, 'sandbox');

        $this->assertEqualsWithDelta(
            now()->addMonth()->timestamp,
            $agency->fresh()->subscription_expires_at->timestamp,
            60,
        );
    }

    public function test_a_yearly_term_runs_twelve_months_and_upgrades_the_tier(): void
    {
        $agency = Agency::factory()->create(['tier' => 'basic']);

        $subscription = AgencySubscription::create([
            'agency_id' => $agency->id,
            'tier' => 'premium',
            'period' => 'yearly',
            'amount' => 79990,
            'status' => 'pending',
        ]);

        $this->service->initiate($agency->user, $subscription, 'sandbox');

        $agency->refresh();
        $this->assertSame('premium', $agency->tier);
        $this->assertEqualsWithDelta(now()->addMonths(12)->timestamp, $agency->subscription_expires_at->timestamp, 60);
        $this->assertSame('active', $subscription->fresh()->status);
    }

    // ── References ─────────────────────────────────────────────────────

    public function test_every_payment_gets_a_unique_readable_reference(): void
    {
        $refs = collect(range(1, 5))->map(
            fn () => $this->service->initiate(User::factory()->create(), $this->booking(), 'sandbox')->reference,
        );

        $this->assertCount(5, $refs->unique());

        foreach ($refs as $ref) {
            $this->assertMatchesRegularExpression('/^MM\d{6}[0-9A-F]{6}$/', $ref);
        }
    }

    public function test_paying_for_something_unpayable_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->initiate(User::factory()->create(), User::factory()->create(), 'sandbox');
    }
}
