<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stories', function (Blueprint $table) {
            $table->id();
            $table->string('short_code', 8)->unique();
            $table->string('title', 255);
            $table->longText('description')->nullable();

            $table->foreignId('status_id')->constrained('statuses')->restrictOnDelete();
            $table->foreignId('visibility_id')->constrained('visibilities')->restrictOnDelete();
            $table->timestamp('publish_date')->nullable();
            $table->json('categories')->nullable();
            $table->json('tags')->nullable();
            $table->json('genres');
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->json('content_warning')->nullable();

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
        Schema::dropIfExists('stories');
    }
};
