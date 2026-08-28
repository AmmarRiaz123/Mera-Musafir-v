<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Agencies vet before money changes hands, so a booking needs a state
        // between "asked" and "paid for": approved, and waiting to be paid.
        Schema::table('bookings', function (Blueprint $table) {
            $table->enum('status', ['pending', 'approved', 'confirmed', 'cancelled', 'completed'])
                ->default('pending')
                ->change();
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable()->after('confirmed_at');
            // An approved seat can't be held forever — it's capacity nobody paid for.
            $table->timestamp('payment_due_at')->nullable()->after('approved_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['approved_at', 'payment_due_at']);
        });

        // Anything mid-approval folds back to pending before the enum shrinks.
        DB::table('bookings')->where('status', 'approved')->update(['status' => 'pending']);

        Schema::table('bookings', function (Blueprint $table) {
            $table->enum('status', ['pending', 'confirmed', 'cancelled', 'completed'])
                ->default('pending')
                ->change();
        });
    }
};
