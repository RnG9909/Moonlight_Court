<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            // The author's manual shorthand for this story used as the prefix
            // in chapter titles, e.g. "LDL" for "Lazy Daily Life", which
            // matches the WP chapter title "LDL | Chapter 3.2".
            // Distinct from short_code (which is the local 8-char identifier
            // auto-generated from the slug) because authors invent their own
            // acronyms that don't track our slug derivation.
            // Nullable: not every story needs one — the matcher falls back
            // to short_code and to title acronym.
            $table->string('chapter_prefix', 20)->nullable()->after('short_code')->index();
        });
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->dropColumn('chapter_prefix');
        });
    }
};
