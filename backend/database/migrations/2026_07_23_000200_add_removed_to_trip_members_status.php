<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A host-removed member is distinct from one who left on their own: a
        // kick has to be sticky, so rejoining needs host approval.
        Schema::table('trip_members', function (Blueprint $table) {
            $table->enum('status', ['pending', 'joined', 'declined', 'left', 'removed'])
                ->default('pending')
                ->change();
        });
    }

    public function down(): void
    {
        // Fold any removed rows back to 'left' before shrinking the enum.
        DB::table('trip_members')->where('status', 'removed')->update(['status' => 'left']);

        Schema::table('trip_members', function (Blueprint $table) {
            $table->enum('status', ['pending', 'joined', 'declined', 'left'])
                ->default('pending')
                ->change();
        });
    }
};
