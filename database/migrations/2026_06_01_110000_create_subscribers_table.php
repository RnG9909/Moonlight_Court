<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscribers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('url')->nullable();
            $table->text('description')->nullable();

            // WordPress tracking — composite unique so re-imports are idempotent.
            $table->string('wordpress_source')->nullable()->index();
            $table->unsignedBigInteger('wordpress_id')->nullable()->index();
            $table->string('wp_username')->nullable();
            $table->string('wp_slug')->nullable();
            $table->timestamp('registered_at')->nullable();

            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();

            $table->unique(['wordpress_source', 'wordpress_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscribers');
    }
};
