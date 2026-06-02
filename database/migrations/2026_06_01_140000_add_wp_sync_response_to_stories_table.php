<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            // Captures what WP actually returned after a push — the actual
            // status (might differ from what we asked for if WP coerced it),
            // the permalink, the wp_id, and the post type confirmation.
            $table->json('wp_sync_response')->nullable()->after('wp_sync_error');
        });
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->dropColumn('wp_sync_response');
        });
    }
};
