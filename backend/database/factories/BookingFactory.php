<?php

namespace Database\Factories;

use App\Models\AgencyPackage;
use App\Models\Booking;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Booking>
 */
class BookingFactory extends Factory
{
    protected $model = Booking::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'agency_package_id' => AgencyPackage::factory(),
            'travelers_count' => 1,
            'total_amount' => 25000,
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ];
    }

    /** Vetted by the agency: the pay window is open but nothing is seated yet. */
    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => 'approved',
            'approved_at' => now(),
            'payment_due_at' => now()->addHours(BookingService::PAYMENT_WINDOW_HOURS),
        ]);
    }

    /** Approved, but the 48-hour window has already closed. */
    public function windowLapsed(): static
    {
        return $this->state(fn () => [
            'status' => 'approved',
            'approved_at' => now()->subDays(3),
            'payment_due_at' => now()->subHour(),
        ]);
    }

    public function paid(): static
    {
        return $this->state(fn () => [
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'confirmed_at' => now(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn () => [
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);
    }

    public function forTravelers(int $count, int $pricePerPerson = 25000): static
    {
        return $this->state(fn () => [
            'travelers_count' => $count,
            'total_amount' => $count * $pricePerPerson,
        ]);
    }
}
