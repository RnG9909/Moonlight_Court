<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chapters', function (Blueprint $table) {
            $table->id();

            // Parent story. Nullable because imports may arrive before the
            // companion plugin is updated (no fictioneer_chapter_story meta
            // exposed → chapter arrives orphan), and the admin needs to fix
            // the link manually. cascadeOnDelete would silently lose those
            // chapters when their parent gets removed, so we restrict instead.
            $table->foreignId('story_id')->nullable()->constrained('stories')->restrictOnDelete()->index();

            $table->string('title', 255);
            // Slug used as the chapter URL on the WP side. Up to 200 chars to
            // accommodate long auto-generated slugs from titles like
            // "Chapter 5 — A very long descriptive title".
            $table->string('slug', 200)->nullable()->index();
            $table->longText('content')->nullable();

            // Chapter "List title" — Fictioneer's optional alternate title used
            // in the chapter list (when the prose title is too long). Stored
            // verbatim so we can round-trip with fictioneer_chapter_list_title.
            $table->string('list_title', 255)->nullable();
            // Group / volume label. Optional grouping shown above a set of
            // chapters in the story's chapter list.
            $table->string('chapter_group', 255)->nullable();
            // Position within the story (chapter ordering). Lower = earlier.
            // Manual reordering writes this; the importer uses WP publish date
            // as the initial ordering. NOT unique within a story — gaps and
            // duplicates are fine and easier to manage than tight invariants.
            $table->unsignedInteger('sort_order')->default(0)->index();

            $table->foreignId('status_id')->constrained('statuses')->restrictOnDelete();
            $table->foreignId('visibility_id')->constrained('visibilities')->restrictOnDelete();
            $table->timestamp('publish_date')->nullable();

            // Author. Nullable so an unlinked author doesn't block the row.
            // nullOnDelete to keep the chapter when the user is removed.
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();

            // === WordPress sync (mirror of stories) ===
            $table->string('wordpress_source')->nullable()->index();
            $table->unsignedBigInteger('wordpress_id')->nullable()->index();
            $table->unique(['wordpress_source', 'wordpress_id']);

            // idle | pending | synced | failed
            $table->string('wp_sync_status', 16)->default('idle')->index();
            $table->timestamp('wp_synced_at')->nullable();
            $table->text('wp_sync_error')->nullable();
            $table->json('wp_sync_response')->nullable();

            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chapters');
    }
};
