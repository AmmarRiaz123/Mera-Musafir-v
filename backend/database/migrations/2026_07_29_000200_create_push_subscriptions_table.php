<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Browser push endpoints, one row per device.
 *
 * This is the third and last delivery channel for a notification: the Reverb
 * socket is instant but needs the app open, the 45-second poll is the floor but
 * also needs the app open, and this one reaches a phone with the app closed —
 * which is the only reason a travel app gets reopened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // The push service's URL for this device. Long: FCM endpoints run
            // past 200 characters, and it's the natural unique key — the same
            // browser re-subscribing must update its row, not add another.
            $table->string('endpoint', 500)->unique();

            // The keys the browser generated; both are needed to encrypt a
            // payload that only that device can read.
            $table->string('p256dh_key');
            $table->string('auth_token');

            // Helps a person recognise a device in a "signed-in devices" list.
            $table->string('user_agent')->nullable();

            $table->timestamps();

            // "Everything for this user" is the only read pattern.
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
    }
};
