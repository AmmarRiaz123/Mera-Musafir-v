<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Widens community posts from "text + one image" to a richer Instagram-style
 * post: more categories, image/video/GIF media, and an optional music track.
 */
return new class extends Migration
{
    private const TYPES_NEW = ['story', 'tip', 'review', 'announcement', 'companion', 'question', 'alert', 'gear', 'budget', 'safety'];
    private const TYPES_OLD = ['story', 'tip', 'review', 'announcement'];

    public function up(): void
    {
        Schema::table('community_posts', function (Blueprint $table) {
            $table->enum('type', self::TYPES_NEW)->default('story')->change();
        });

        Schema::table('community_posts', function (Blueprint $table) {
            // Replaces `image`. Holds a stored path OR an external URL (a Giphy
            // GIF is hotlinked rather than copied onto our disk).
            $table->string('media_url')->nullable()->after('body');
            $table->enum('media_type', ['image', 'video', 'gif'])->nullable()->after('media_url');

            // Track chosen from the royalty-free catalogue:
            // { provider, id, title, artist, audio_url, cover }
            $table->json('audio')->nullable()->after('media_type');
        });

        // Carry existing images across so nothing loses its picture.
        DB::table('community_posts')
            ->whereNotNull('image')
            ->where('image', '<>', '')
            ->update([
                'media_url'  => DB::raw('image'),
                'media_type' => 'image',
            ]);

        Schema::table('community_posts', function (Blueprint $table) {
            $table->dropColumn('image');
        });
    }

    public function down(): void
    {
        Schema::table('community_posts', function (Blueprint $table) {
            $table->string('image')->nullable()->after('body');
        });

        DB::table('community_posts')
            ->where('media_type', 'image')
            ->update(['image' => DB::raw('media_url')]);

        // Anything using a new category falls back to a story before the enum shrinks.
        DB::table('community_posts')
            ->whereNotIn('type', self::TYPES_OLD)
            ->update(['type' => 'story']);

        Schema::table('community_posts', function (Blueprint $table) {
            $table->enum('type', self::TYPES_OLD)->default('story')->change();
        });

        Schema::table('community_posts', function (Blueprint $table) {
            $table->dropColumn(['media_url', 'media_type', 'audio']);
        });
    }
};
