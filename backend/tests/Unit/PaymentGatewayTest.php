<?php

namespace Tests\Unit;

use App\Models\Payment;
use App\Services\Payments\EasyPaisaGateway;
use App\Services\Payments\GatewayManager;
use App\Services\Payments\JazzCashGateway;
use App\Services\Payments\SandboxGateway;
use App\Services\Payments\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The three real providers can't be exercised end to end without merchant
 * credentials, so what's tested here is the contract that keeps them safe:
 * an unconfigured gateway is never offered, and never settles anything.
 */
class PaymentGatewayTest extends TestCase
{
    use RefreshDatabase;

    public function test_unconfigured_gateways_report_themselves_unconfigured(): void
    {
        config([
            'payments.gateways.jazzcash' => ['merchant_id' => null, 'password' => null, 'integrity_salt' => null],
            'payments.gateways.easypaisa' => ['store_id' => null, 'account_num' => null, 'hash_key' => null],
            'payments.gateways.stripe' => ['secret' => null, 'webhook_secret' => null],
        ]);

        $this->assertFalse(app(JazzCashGateway::class)->isConfigured());
        $this->assertFalse(app(EasyPaisaGateway::class)->isConfigured());
        $this->assertFalse(app(StripeGateway::class)->isConfigured());
    }

    public function test_jazzcash_becomes_configured_once_all_three_credentials_exist(): void
    {
        config(['payments.gateways.jazzcash' => [
            'merchant_id' => 'MC1234',
            'password' => 'secret',
            'integrity_salt' => 'salt',
            'endpoint' => 'https://example.test',
        ]]);

        $this->assertTrue(app(JazzCashGateway::class)->isConfigured());

        // A partial credential set must not count as configured.
        config(['payments.gateways.jazzcash' => [
            'merchant_id' => 'MC1234',
            'password' => null,
            'integrity_salt' => 'salt',
            'endpoint' => 'https://example.test',
        ]]);

        $this->assertFalse(app(JazzCashGateway::class)->isConfigured());
    }

    public function test_an_unconfigured_gateway_refuses_to_charge_rather_than_pretending(): void
    {
        config(['payments.gateways.jazzcash' => ['merchant_id' => null, 'password' => null, 'integrity_salt' => null]]);

        $payment = Payment::factory()->make(['amount' => 5000, 'reference' => 'MM260101ABCDEF']);
        $result = app(JazzCashGateway::class)->charge($payment);

        $this->assertSame('failed', $result->status);
        $this->assertNotSame('succeeded', $result->status);
    }

    public function test_only_configured_gateways_are_offered_to_the_user(): void
    {
        config([
            'payments.gateways.jazzcash' => ['merchant_id' => null, 'password' => null, 'integrity_salt' => null],
            'payments.gateways.easypaisa' => ['store_id' => null, 'account_num' => null, 'hash_key' => null],
            'payments.gateways.stripe' => ['secret' => null, 'webhook_secret' => null],
        ]);

        $available = collect(app(GatewayManager::class)->available())->pluck('name');

        // Locally only the sandbox is usable — showing JazzCash and then failing
        // at the moment of payment is the worst possible dead end.
        $this->assertSame(['sandbox'], $available->all());
    }

    public function test_the_sandbox_gateway_refuses_to_load_in_production(): void
    {
        $this->assertTrue(app(SandboxGateway::class)->isConfigured());

        app()->detectEnvironment(fn () => 'production');

        $this->assertFalse(
            app(SandboxGateway::class)->isConfigured(),
            'The sandbox must never be selectable on a live deployment.',
        );
    }

    public function test_an_unknown_gateway_name_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(GatewayManager::class)->driver('bitcoin');
    }

    public function test_the_sandbox_can_simulate_a_decline(): void
    {
        $payment = Payment::factory()->make(['amount' => 5000, 'reference' => 'MM260101ABCDEF']);
        $gateway = app(SandboxGateway::class);

        $this->assertSame('succeeded', $gateway->charge($payment)->status);
        $this->assertSame('failed', $gateway->charge($payment, ['simulate' => 'fail'])->status);
    }

    public function test_stripe_ignores_webhook_events_it_does_not_understand(): void
    {
        $gateway = app(StripeGateway::class);

        $this->assertNull($gateway->handleCallback(['type' => 'customer.created', 'data' => ['object' => []]]));

        $succeeded = $gateway->handleCallback([
            'type' => 'payment_intent.succeeded',
            'data' => ['object' => ['id' => 'pi_123']],
        ]);

        $this->assertSame('succeeded', $succeeded->status);
        $this->assertSame('pi_123', $succeeded->reference);
    }
}
