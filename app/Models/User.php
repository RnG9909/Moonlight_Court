<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, LogsActivity, Notifiable;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('user')
            // Explicit allow-list — never log password or remember_token
            ->logOnly(['name', 'email', 'password_changed_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'password_changed_at',
        'wordpress_source',
        'wordpress_id',
        'wp_username',
        'wp_slug',
        'wp_description',
        'wp_sync_username',
        'wp_sync_app_password',
        'google_access_token',
        'google_refresh_token',
        'google_token_expires_at',
        'google_email',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'password_changed_at' => 'datetime',
            // Encrypted at rest. Reads back as plaintext only when the
            // attribute is accessed by code that holds APP_KEY (this app).
            // Activity logging never reads it (it's not in $logFillable).
            'wp_sync_app_password' => 'encrypted',
            // Same protection for Google OAuth tokens — a leaked DB row
            // should NOT grant Google API access.
            'google_access_token' => 'encrypted',
            'google_refresh_token' => 'encrypted',
            'google_token_expires_at' => 'datetime',
        ];
    }

    /**
     * True when this user has connected their Google account AND the refresh
     * token is still on file. The access token may be expired (we'll refresh
     * it on demand) — only the refresh token gates "can we still talk to
     * Google APIs as this user?".
     */
    public function hasGoogleConnection(): bool
    {
        return ! empty($this->google_refresh_token);
    }

    public function mustChangePassword(): bool
    {
        return is_null($this->password_changed_at);
    }

    /**
     * True when this user has supplied both their WordPress username and
     * Application Password. Used by the pusher and the UI to decide whether
     * the "Push to WP" action makes sense for stories this user authored.
     */
    public function hasWordPressSyncCredentials(): bool
    {
        return ! empty($this->wp_sync_username) && ! empty($this->wp_sync_app_password);
    }
}
