<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            // The WP site URL the post came from (e.g. https://example.com)
            $table->string('wordpress_source')->nullable()->index();
            // The original WP post id, so we can detect re-imports
            $table->unsignedBigInteger('wordpress_id')->nullable()->index();

            // A given WP post should map to one Story per source URL.
            $table->unique(['wordpress_source', 'wordpress_id']);
        });
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->dropUnique(['wordpress_source', 'wordpress_id']);
            $table->dropColumn(['wordpress_source', 'wordpress_id']);
        });
    }
};
