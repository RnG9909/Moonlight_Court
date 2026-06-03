<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crawled_stories', function (Blueprint $table) {
            $table->id();

            // The URL the user pasted. Indexed so we can find duplicates fast.
            // Not UNIQUE — the same URL might be re-crawled later for a fresh
            // snapshot, and soft-deleted rows shouldn't block re-submission.
            $table->string('source_url', 2048);
            $table->index(['source_url'], 'crawled_stories_source_url_idx');

            // Hostname extracted from source_url ("example.com"). Lets us
            // filter / group by site cheaply, and enables future site-specific
            // crawler rules without touching this table.
            $table->string('source_domain', 255)->nullable()->index();

            // What we successfully extracted. All three nullable until the
            // crawl actually completes.
            $table->string('title', 500)->nullable();
            $table->string('author', 255)->nullable();
            $table->longText('synopsis')->nullable();

            // Lifecycle:
            //   pending   — created, not yet crawled
            //   crawled   — fetch succeeded, fields populated
            //   failed    — fetch error or parse error (see error_message)
            //   exported  — Google Doc has been created from this row
            $table->string('status', 16)->default('pending')->index();

            // Populated when the row is exported to Google Docs. We keep both
            // the doc id (stable, for API operations) and the URL (so the
            // admin can click straight through).
            $table->string('google_doc_id', 64)->nullable();
            $table->string('google_doc_url', 512)->nullable();

            // Human-readable failure reason — what crawl/export pipeline step
            // failed and why. Cleared on a successful re-crawl.
            $table->text('error_message')->nullable();

            $table->timestamp('crawled_at')->nullable();
            $table->timestamp('exported_at')->nullable();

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
        Schema::dropIfExists('crawled_stories');
    }
};
