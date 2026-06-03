<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // OAuth tokens are stored encrypted at rest via the model's
            // `encrypted` cast — see User::casts(). Without that, anyone
            // who could read the database row could also call Google APIs
            // as that user.
            //
            // text(): refresh tokens can be quite long (200+ chars when
            // wrapped in the encryption envelope) and access tokens are
            // longer still. text columns avoid silent truncation.
            $table->text('google_access_token')->nullable();
            $table->text('google_refresh_token')->nullable();

            // When the access token will expire. Used by GoogleDocsExporter
            // to decide whether to refresh BEFORE calling Docs API (avoids
            // a 401 round-trip on every export).
            $table->timestamp('google_token_expires_at')->nullable();

            // The Google account email the tokens belong to. Cosmetic — we
            // show it in the user form so the admin can see WHICH account
            // they're authenticated as. Not used for any auth decision.
            $table->string('google_email', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'google_access_token',
                'google_refresh_token',
                'google_token_expires_at',
                'google_email',
            ]);
        });
    }
};
