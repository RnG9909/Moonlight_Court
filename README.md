# Moonlight Court Admin Panel

Filament-powered admin panel for [whitemoonlightcourt.com](https://whitemoonlightcourt.com) — a Fictioneer-based WordPress fiction site. Manages stories, chapters, authors, subscribers, taxonomies, and provides bidirectional sync (import/push) with WordPress via the REST API.

## Stack

| Layer | Tech |
|---|---|
| Runtime | PHP 8.2+, Composer 2+ |
| Framework | Laravel 12 |
| Admin UI | Filament 4 |
| Database | MySQL 8 / MariaDB 10.6+ |
| Frontend build | Vite 7 + Tailwind 4 |
| RBAC | Spatie Permission + Filament Shield |
| Audit | Spatie Activity Log |
| WordPress connector | Custom importers + companion mu-plugin |

## Features

### Content modules
- **Stories** — title, description (rich text), short code, status, visibility, publish date, cover image, categories, tags, genres, content warnings, age rating, story progress
- **Chapters** — title, slug, content, parent story link, author, sort order, list title, group label, status, visibility
- **Categories / Tags / Genres** — full CRUD with role-scoped listings
- **Users** — RBAC via Shield, force-password-change flow, welcome emails on creation, per-user WordPress credentials
- **Subscribers** — read-only audience records (no login, no role) imported from WP

### WordPress integration
- **Import from WP** — users, subscribers, stories, chapters via REST API. Handles Fictioneer's custom taxonomies (`fcn_genre`, `fcn_fandom`, `fcn_character`, `fcn_content_warning`), categories, tags, cover images, smart-quote normalization
- **One-click full migration** at `/admin/run-full-migration` — chains all four importers in sequence
- **Push to WP** — per-user encrypted credentials, automatic dispatch on save, manual push action per row
- **Parent-story resolution** — three-tier fallback: `fictioneer_chapter_story` meta → WP category match → title-prefix linker
- **Short code normalization** — story `short_code` auto-rewrites to match dominant chapter title prefix
- **Activity log** — every model change recorded with causer + before/after diff

### Infrastructure
- Queue-backed sync jobs (`ShouldBeUnique`, exponential backoff, 3 retries)
- Soft deletes everywhere
- Audit fields (`created_by`, `updated_by`, `deleted_by`) on all primary entities
- Scrollable Filament forms via injected CSS (panel-wide)
- Stale-error self-healing on chapter re-imports

## Requirements

- **PHP** 8.2 or higher
- **Composer** 2+
- **Node.js** 20+ and npm (for asset builds)
- **MySQL** 8 or **MariaDB** 10.6+
- A WordPress site with REST API enabled (for sync features)
- Optional: [Laravel Herd](https://herd.laravel.com) or Valet for local dev

## Local setup

```bash
# 1. Clone and install deps
git clone <repo-url> mlc-admin-panel
cd mlc-admin-panel
composer install
npm install

# 2. Environment
cp .env.example .env
php artisan key:generate

# Edit .env to set:
#   - DB_* (connect to your local MySQL)
#   - WORDPRESS_SYNC_URL (e.g. https://whitemoonlightcourt.com)
#   - MAIL_* (optional, for welcome emails)

# 3. Database
php artisan migrate --seed

# 4. RBAC setup (Filament Shield)
php artisan shield:install admin

# 5. Create a super admin
php artisan tinker
>>> $u = App\Models\User::create([
...     'name' => 'Admin',
...     'email' => 'admin@example.com',
...     'password' => bcrypt('your-strong-password'),
...     'password_changed_at' => now(),
... ]);
>>> $u->assignRole('super_admin');

# 6. Build assets + serve
npm run dev          # in one terminal
php artisan serve    # in another (or use Herd at https://mlc-admin-panel.test)

# 7. Start the queue worker (in a third terminal)
php artisan queue:work --queue=wordpress,default
```

Visit `http://localhost:8000/admin/login` (or your Herd URL) and log in.

## Configuration

### Required environment variables

```dotenv
APP_KEY=base64:...                # generate via php artisan key:generate
APP_URL=https://your-domain.test

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=mlc_admin
DB_USERNAME=...
DB_PASSWORD=...

WORDPRESS_SYNC_URL=https://your-wp-site.com
WORDPRESS_SYNC_ENABLED=true       # master switch — set false to disable all sync
WORDPRESS_AUTO_PUSH=true          # auto-dispatch push job on local save

# Optional
WORDPRESS_SYNC_POST_TYPE=fcn_story
WORDPRESS_SYNC_CHAPTER_POST_TYPE=fcn_chapter
WORDPRESS_SYNC_QUEUE_NAME=wordpress

# Mail (Gmail App Password example)
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=your-email@gmail.com
MAIL_PASSWORD=your-app-password
MAIL_FROM_ADDRESS=your-email@gmail.com
MAIL_FROM_NAME="Moonlight Court"
```

See `.env.example` for the full list.

### WordPress companion plugin (required for bidirectional chapter sync)

The Fictioneer `fcn_chapter` post type doesn't expose its meta to the REST API by default. To enable round-tripping of chapter→story links and rich Fictioneer metadata:

1. Open `docs/wordpress-companion-plugin/expose-fcn-meta.php`
2. Upload via WordPress admin → **Plugins → Add New → Upload Plugin** (single PHP file is fine; you can also wrap it in a `.zip`)
3. Activate
4. Verify by visiting `https://your-wp-site.com/wp-json/moonlight/v1/ping` — should report `version: 1.1.0`

Without this plugin, the chapter importer still works via the WP-category fallback (each chapter's category resolves its parent story), but `fictioneer_chapter_story` meta won't round-trip on push.

## Importing from WordPress

### One-click full migration
1. Log in to `/admin/login`
2. Tools → **Run Full Migration**
3. Fill WP URL + admin username + Application Password
4. Click **Run Full Migration**

Chains: users → subscribers → stories → chapters with full post-import normalization (parent linking, category auto-fill, short_code rewrite). Idempotent — safe to re-run.

### Per-resource import
- Tools → **Import from WordPress** — pick one resource type, customize per-run

### Generating a WordPress Application Password
WordPress admin → **Users → Profile → Application Passwords** → name it `MLC Sync` → Add → copy the generated 24-char password.

## Queue worker

The push jobs run on the `wordpress` queue by default:

```bash
php artisan queue:work --queue=wordpress,default --tries=3 --backoff=30,120,300
```

**In production**, supervise it with Supervisor or systemd. Example Supervisor config:

```ini
[program:mlc-queue]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/mlc-admin-panel/artisan queue:work --queue=wordpress,default --tries=3
autostart=true
autorestart=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/mlc-admin-panel/storage/logs/queue.log
stopwaitsecs=3600
```

Reload after deploys:
```bash
php artisan queue:restart
```

## Deployment

A bash script for server-side deploys lives at `deploy.sh`. Run it on the production server after pushing to the deploy branch:

```bash
ssh user@your-server
cd /var/www/mlc-admin-panel
bash deploy.sh
```

What it does:
1. Drops into maintenance mode
2. `git fetch && git reset --hard` to the deploy branch
3. `composer install --no-dev --optimize-autoloader`
4. `npm ci && npm run build`
5. Runs migrations (`--force`)
6. Caches config, routes, views, events
7. Re-creates the storage symlink
8. Restarts the queue worker via `queue:restart`
9. Exits maintenance mode

See `deploy.sh` for the full script and customization knobs.

## Project structure

```
app/
├── Filament/                 # Admin panel resources, pages, schemas
│   ├── Concerns/             # ScopesToOwner, etc.
│   ├── Pages/                # ImportFromWordPress, RunFullMigration, ForceChangePassword
│   └── Resources/            # Stories, Chapters, Users, Subscribers, Categories, Tags, Genres
├── Http/Middleware/          # ForcePasswordChange
├── Jobs/WordPress/           # PushStoryToWordPress, PushChapterToWordPress
├── Models/                   # Story, Chapter, User, Category, ...
├── Services/WordPress/       # StoryImporter, ChapterImporter, ChapterParentLinker, StoryPusher, ChapterPusher
└── Support/                  # TextNormalizer

config/
├── filament-shield.php       # RBAC config
└── wordpress.php             # Sync config

database/
├── migrations/               # Schema
└── seeders/                  # StatusSeeder, etc.

docs/
└── wordpress-companion-plugin/
    └── expose-fcn-meta.php   # mu-plugin for WP

resources/
└── views/
    └── filament/             # Custom Filament views (partials, pages)
```

## Roles and permissions

Set up by Filament Shield:
- `super_admin` — bypasses every permission check
- Resource permissions auto-generated: `view_any_X`, `view_X`, `create_X`, `update_X`, `delete_X`, etc.

To regenerate after adding a new resource:
```bash
php artisan shield:generate --all --panel=admin
```

## Database conventions

- All primary entities (`stories`, `chapters`, `users`, `categories`, `tags`, `genres`) use soft deletes
- Audit columns: `created_by`, `updated_by`, `deleted_by` foreign keys to `users.id`
- Status lookups via the `statuses` table scoped by `model_name` (a Spatie-style polymorphic enum table)
- `wordpress_id` + `wordpress_source` on every imported entity for dedupe

## Troubleshooting

| Symptom | Fix |
|---|---|
| `rename(...): Access is denied` on Filament pages | Windows file lock on view cache → `php artisan view:clear` then hard refresh |
| Push job fails with "no credentials" | Author's `wp_sync_username` + `wp_sync_app_password` not set → edit user, fill in WordPress sync section |
| Push returns 401 `rest_cannot_edit` | Wrong WP username (use LOGIN username, not display name) or revoked Application Password |
| Push returns 403 `rest_cannot_edit` | WP user lacks `edit_others_posts` — raise to Editor or Administrator |
| Chapter stays orphan after import | Plugin v1.1.0 not installed; manually link in chapter edit form, or set `chapter_prefix` on parent Story |
| Queue worker not picking up new code | `php artisan queue:restart` after each deploy |

## License

Internal project. All rights reserved by Moonlight Court.
