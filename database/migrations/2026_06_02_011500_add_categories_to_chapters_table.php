<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chapters', function (Blueprint $table) {
            // Same shape as stories.categories — a JSON array of local
            // Category ids. fcn_chapter supports the "category" taxonomy
            // on WP, so this round-trips on push once we map local ids
            // to WP term ids.
            $table->json('categories')->nullable()->after('chapter_group');
        });
    }

    public function down(): void
    {
        Schema::table('chapters', function (Blueprint $table) {
            $table->dropColumn('categories');
        });
    }
};
