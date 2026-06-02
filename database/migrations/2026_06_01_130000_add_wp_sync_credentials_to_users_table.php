<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('wp_sync_username')->nullable()->after('wp_description');
            // Encrypted at the model layer (Eloquent's `encrypted` cast).
            // text() rather than string() to give the ciphertext room.
            $table->text('wp_sync_app_password')->nullable()->after('wp_sync_username');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['wp_sync_username', 'wp_sync_app_password']);
        });
    }
};
