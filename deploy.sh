#!/usr/bin/env bash
#
# Moonlight Court — production deploy script
# Run on the deploy host: `bash deploy.sh`
#
# Assumptions:
#   - Working directory is the project root (where artisan lives)
#   - Git remote `origin` is configured and the branch in $DEPLOY_BRANCH exists
#   - `php`, `composer`, `npm` are on PATH for the deploying user
#   - The runtime user (e.g. www-data) owns storage/ and bootstrap/cache/,
#     OR the deploying user can sudo without password to chown them
#
# Customize the variables at the top of the script for your environment.
# Override at runtime via:  DEPLOY_BRANCH=staging bash deploy.sh
#
# Exit codes:
#   0   success
#   1   precondition failure (missing tool, wrong directory, etc.)
#   2   step-level failure (caught by `set -e` and the trap)
#

set -Eeuo pipefail
shopt -s inherit_errexit

# =====================================================================
# Configuration — override via environment to customize without editing.
# =====================================================================

DEPLOY_BRANCH="${DEPLOY_BRANCH:-main}"             # Git branch to deploy
RUNTIME_USER="${RUNTIME_USER:-www-data}"           # User that runs PHP-FPM / queue / web
MAINTENANCE_SECRET="${MAINTENANCE_SECRET:-}"       # Optional bypass token for `artisan down`
RUN_NPM_BUILD="${RUN_NPM_BUILD:-true}"             # Set false to skip JS/CSS build (npm-less hosts)
RUN_MIGRATIONS="${RUN_MIGRATIONS:-true}"           # Set false to skip migrations (e.g. read-only follower)
WARM_OPCACHE="${WARM_OPCACHE:-true}"               # Re-warm OPcache after deploy
LOG_DIR="${LOG_DIR:-storage/logs}"
LOG_FILE="${LOG_DIR}/deploy-$(date +%Y%m%d-%H%M%S).log"

# =====================================================================
# Helpers
# =====================================================================

# Colours (skipped when not a TTY)
if [[ -t 1 ]]; then
    C_GREEN='\033[1;32m'; C_YELLOW='\033[1;33m'; C_RED='\033[1;31m'; C_BLUE='\033[1;34m'; C_NC='\033[0m'
else
    C_GREEN=''; C_YELLOW=''; C_RED=''; C_BLUE=''; C_NC=''
fi

mkdir -p "$LOG_DIR"

log() {
    local ts; ts="$(date '+%Y-%m-%d %H:%M:%S')"
    printf "${C_BLUE}[%s]${C_NC} %s\n" "$ts" "$*" | tee -a "$LOG_FILE"
}

ok() {
    local ts; ts="$(date '+%Y-%m-%d %H:%M:%S')"
    printf "${C_GREEN}[%s] ✓ %s${C_NC}\n" "$ts" "$*" | tee -a "$LOG_FILE"
}

warn() {
    local ts; ts="$(date '+%Y-%m-%d %H:%M:%S')"
    printf "${C_YELLOW}[%s] ! %s${C_NC}\n" "$ts" "$*" | tee -a "$LOG_FILE" >&2
}

die() {
    local ts; ts="$(date '+%Y-%m-%d %H:%M:%S')"
    printf "${C_RED}[%s] ✗ %s${C_NC}\n" "$ts" "$*" | tee -a "$LOG_FILE" >&2
    exit 1
}

# Failure trap — exits maintenance mode if we crashed mid-deploy so the
# site doesn't stay locked. Always logs the failing line for forensic clarity.
on_error() {
    local exit_code=$?
    local line=$1
    warn "Deploy FAILED at line $line (exit $exit_code). Bringing site back up — review $LOG_FILE."
    php artisan up >/dev/null 2>&1 || true
    exit "$exit_code"
}
trap 'on_error $LINENO' ERR

# =====================================================================
# Pre-flight checks
# =====================================================================

[[ -f artisan ]] || die "Not in a Laravel project root (no artisan file). cd to the project root and re-run."
[[ -f composer.json ]] || die "composer.json missing."
[[ -d .git ]] || die "No .git directory — this script expects a git checkout, not a tarball deploy."

command -v php >/dev/null || die "php not on PATH."
command -v composer >/dev/null || die "composer not on PATH."

if [[ "$RUN_NPM_BUILD" == "true" ]]; then
    command -v npm >/dev/null || die "npm not on PATH (set RUN_NPM_BUILD=false to skip asset build)."
fi

log "===================================================================="
log "Moonlight Court deploy — branch: $DEPLOY_BRANCH"
log "Log file: $LOG_FILE"
log "===================================================================="

# Capture current HEAD before pull so a manual rollback is trivial:
#   git reset --hard <hash-printed-here>
PREVIOUS_HEAD="$(git rev-parse HEAD)"
log "Previous HEAD: $PREVIOUS_HEAD"

# =====================================================================
# 1. Maintenance mode
# =====================================================================

log "Entering maintenance mode..."
DOWN_ARGS=(--retry=15 --refresh=15)
if [[ -n "$MAINTENANCE_SECRET" ]]; then
    DOWN_ARGS+=(--secret="$MAINTENANCE_SECRET")
fi
php artisan down "${DOWN_ARGS[@]}" || warn "Could not enter maintenance mode (already down?)"

# =====================================================================
# 2. Pull latest code
# =====================================================================

log "Fetching origin..."
git fetch --quiet --prune origin

log "Resetting to origin/${DEPLOY_BRANCH}..."
git reset --hard "origin/${DEPLOY_BRANCH}"

NEW_HEAD="$(git rev-parse HEAD)"
log "New HEAD: $NEW_HEAD"

if [[ "$PREVIOUS_HEAD" == "$NEW_HEAD" ]]; then
    warn "No new commits since previous deploy — running through anyway to refresh caches."
fi

# =====================================================================
# 3. Composer install (production)
# =====================================================================

log "Installing composer dependencies (no-dev, optimized)..."
composer install \
    --no-interaction \
    --no-dev \
    --optimize-autoloader \
    --prefer-dist \
    --no-progress

ok "Composer dependencies installed."

# =====================================================================
# 4. Asset build (Vite)
# =====================================================================

if [[ "$RUN_NPM_BUILD" == "true" ]]; then
    log "Installing npm dependencies (clean)..."
    # `npm ci` is faster and exact-match-only — fails fast on package-lock drift.
    npm ci --silent --no-audit --no-fund

    log "Building production assets (Vite)..."
    npm run build

    ok "Frontend built."
else
    warn "Skipping npm build (RUN_NPM_BUILD=false)."
fi

# =====================================================================
# 5. Database migrations
# =====================================================================

if [[ "$RUN_MIGRATIONS" == "true" ]]; then
    log "Running database migrations..."
    php artisan migrate --force
    ok "Migrations applied."
else
    warn "Skipping migrations (RUN_MIGRATIONS=false)."
fi

# =====================================================================
# 6. Storage symlink (idempotent — only creates if missing)
# =====================================================================

if [[ ! -L public/storage ]]; then
    log "Creating storage symlink..."
    php artisan storage:link
else
    log "Storage symlink already in place."
fi

# =====================================================================
# 7. Cache config / routes / views / events
# =====================================================================

log "Clearing stale caches..."
php artisan optimize:clear

log "Building production caches..."
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

# Filament needs its component cache built or the panel can throw on first hit.
# Safe-fail: artisan returns non-zero if no components changed; ignore.
php artisan filament:cache-components 2>/dev/null || true

# Refresh icon cache when Heroicons / Blade Icons changed.
php artisan icons:cache 2>/dev/null || true

ok "Caches built."

# =====================================================================
# 8. Permissions (only if runtime user differs from deploy user)
# =====================================================================

if [[ "$(id -un)" != "$RUNTIME_USER" ]]; then
    log "Setting ownership of storage/ and bootstrap/cache/ to $RUNTIME_USER..."
    if sudo -n true 2>/dev/null; then
        sudo chown -R "$RUNTIME_USER:$RUNTIME_USER" storage bootstrap/cache
        sudo chmod -R 775 storage bootstrap/cache
    else
        warn "sudo not available without password — skipping chown."
        warn "If the web server can't write to storage/, run as $RUNTIME_USER:"
        warn "  chown -R $RUNTIME_USER:$RUNTIME_USER storage bootstrap/cache"
    fi
else
    log "Already running as $RUNTIME_USER — skipping permission step."
fi

# =====================================================================
# 9. Queue worker restart (signals long-running workers to gracefully exit)
# =====================================================================

log "Signalling queue workers to restart..."
php artisan queue:restart
ok "Queue workers will restart on their next iteration."

# =====================================================================
# 10. OPcache reset (when supported by your PHP-FPM setup)
# =====================================================================

if [[ "$WARM_OPCACHE" == "true" ]]; then
    log "Resetting OPcache (best-effort)..."
    # `cachetool` is the cleanest; fall back to a noop if absent.
    if command -v cachetool >/dev/null 2>&1; then
        cachetool opcache:reset 2>/dev/null || warn "cachetool opcache:reset failed (continuing)."
    else
        warn "cachetool not installed — OPcache will refresh naturally as files load. Install via:"
        warn "  composer global require gordalina/cachetool"
    fi
fi

# =====================================================================
# 11. Out of maintenance mode
# =====================================================================

log "Exiting maintenance mode..."
php artisan up

# =====================================================================
# Done
# =====================================================================

log "===================================================================="
ok "Deploy completed successfully."
log "Previous HEAD: $PREVIOUS_HEAD"
log "New HEAD:      $NEW_HEAD"
log ""
log "Rollback (if needed): git reset --hard $PREVIOUS_HEAD && bash deploy.sh"
log "===================================================================="
