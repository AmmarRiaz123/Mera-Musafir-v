<?php

namespace Database\Factories;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        $amount = 20000;
        $rate = (float) config('payments.commission_rate', 0.05);
        $commission = (int) round($amount * $rate);

        return [
            'user_id' => User::factory(),
            'payable_type' => (new Booking)->getMorphClass(),
            'payable_id' => Booking::factory(),
            'gateway' => 'sandbox',
            'reference' => 'MM' . now()->format('ymd') . strtoupper(fake()->unique()->bothify('??####')),
            'amount' => $amount,
            'commission' => $commission,
            'net_amount' => $amount - $commission,
            'commission_rate' => $rate,
            'status' => 'pending',
        ];
    }

    public function succeeded(): static
    {
        return $this->state(fn () => ['status' => 'succeeded', 'paid_at' => now()]);
    }

    public function failed(string $reason = 'The bank declined this payment.'): static
    {
        return $this->state(fn () => ['status' => 'failed', 'failure_reason' => $reason]);
    }
}
