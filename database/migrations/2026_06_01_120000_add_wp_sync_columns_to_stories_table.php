<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            // idle | pending | synced | failed
            $table->string('wp_sync_status', 16)->default('idle')->after('wordpress_id')->index();
            $table->timestamp('wp_synced_at')->nullable()->after('wp_sync_status');
            $table->text('wp_sync_error')->nullable()->after('wp_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->dropColumn(['wp_sync_status', 'wp_synced_at', 'wp_sync_error']);
        });
    }
};
