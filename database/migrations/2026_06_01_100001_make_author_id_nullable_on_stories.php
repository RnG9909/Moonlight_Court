<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotent — survives an earlier partial run.
        if ($this->foreignKeyExists('stories', 'author_id')) {
            Schema::table('stories', function (Blueprint $table) {
                $table->dropForeign(['author_id']);
            });
        }

        Schema::table('stories', function (Blueprint $table) {
            $table->unsignedBigInteger('author_id')->nullable()->change();
        });

        if (! $this->foreignKeyExists('stories', 'author_id')) {
            Schema::table('stories', function (Blueprint $table) {
                $table->foreign('author_id')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if ($this->foreignKeyExists('stories', 'author_id')) {
            Schema::table('stories', function (Blueprint $table) {
                $table->dropForeign(['author_id']);
            });
        }

        Schema::table('stories', function (Blueprint $table) {
            $table->unsignedBigInteger('author_id')->nullable(false)->change();
        });

        Schema::table('stories', function (Blueprint $table) {
            $table->foreign('author_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    private function foreignKeyExists(string $table, string $column): bool
    {
        $rows = DB::select("
            SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL
        ", [$table, $column]);

        return ! empty($rows);
    }
};
