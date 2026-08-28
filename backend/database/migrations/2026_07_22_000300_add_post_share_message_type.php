<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a community post be shared into a DM as its own message type, so the
 * chat can render a preview card instead of a bare link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->enum('type', ['text', 'trip_invite', 'post_share'])
                ->default('text')
                ->change();
        });
    }

    public function down(): void
    {
        // Anything already shared becomes a plain text message before the enum shrinks.
        DB::table('conversation_messages')->where('type', 'post_share')->update(['type' => 'text']);

        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->enum('type', ['text', 'trip_invite'])
                ->default('text')
                ->change();
        });
    }
};
