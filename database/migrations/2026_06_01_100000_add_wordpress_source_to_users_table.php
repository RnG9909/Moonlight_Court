<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('wordpress_source')->nullable()->after('password_changed_at')->index();
            $table->unsignedBigInteger('wordpress_id')->nullable()->after('wordpress_source')->index();
            $table->string('wp_username')->nullable()->after('wordpress_id');
            $table->string('wp_slug')->nullable()->after('wp_username');
            $table->text('wp_description')->nullable()->after('wp_slug');

            $table->unique(['wordpress_source', 'wordpress_id']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['wordpress_source', 'wordpress_id']);
            $table->dropColumn(['wordpress_source', 'wordpress_id', 'wp_username', 'wp_slug', 'wp_description']);
        });
    }
};
