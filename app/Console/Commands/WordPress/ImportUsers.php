<?php

namespace App\Console\Commands\WordPress;

use App\Services\WordPress\UserImporter;
use Illuminate\Console\Command;

class ImportUsers extends Command
{
    protected $signature = 'wordpress:import-users
        {site_url : The WordPress site root URL, e.g. https://example.com}
        {--username= : WP admin username (needed to import private fields like email/roles)}
        {--password= : WP application password (NOT the regular account password)}
        {--max=100 : Maximum number of users to import in this run}
        {--no-email : Do NOT send welcome emails to imported users}
        {--truncate : Wipe the users table before importing (DESTRUCTIVE — auto-runs only when the table is already empty)}
        {--dry-run : Preview the import without writing anything}';

    protected $description = 'Pull WordPress users from a site\'s REST API into the local users table.';

    public function handle(): int
    {
        $url = (string) $this->argument('site_url');
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            $this->error("Invalid URL: {$url}");

            return self::INVALID;
        }

        $username = $this->option('username');
        $password = $this->option('password');
        $dryRun = (bool) $this->option('dry-run');
        $sendEmail = ! (bool) $this->option('no-email');
        $forceTruncate = (bool) $this->option('truncate');
        $max = max(1, (int) $this->option('max'));

        // Extra confirmation for the destructive flag
        if ($forceTruncate && ! $dryRun) {
            $userCount = \App\Models\User::count();
            if ($userCount > 0) {
                $this->warn("WARNING: --truncate will wipe {$userCount} existing user(s) before importing.");
                if (! $this->confirm("Proceed with truncating {$userCount} user(s)?", false)) {
                    return self::FAILURE;
                }
            }
        }

        if (! $username || ! $password) {
            $this->warn('No --username/--password provided. The WP API will hide email, username, and roles. You will get placeholder emails like slug@host.local instead of real ones.');
            if (! $this->confirm('Continue without authentication?', false)) {
                return self::FAILURE;
            }
        }

        $this->line(sprintf(
            'Importing from %s — max %d users, %s, %s, %s',
            $url,
            $max,
            $dryRun ? 'DRY RUN' : 'REAL',
            $sendEmail ? 'will email new users' : 'no emails',
            $forceTruncate ? 'TRUNCATE existing users' : 'preserve existing users',
        ));

        $result = (new UserImporter($url, $username, $password))
            ->maxUsers($max)
            ->dryRun($dryRun)
            ->sendWelcomeEmail($sendEmail)
            ->allowTruncate(true)            // auto-truncate empty table is fine
            ->forceTruncate($forceTruncate)  // explicit wipe only via flag
            ->run();

        // Summary
        $this->newLine();
        $this->components->twoColumnDetail('Authenticated', $result['authenticated'] ? 'yes' : 'no');
        $this->components->twoColumnDetail('First import',  $result['is_first_import'] ? 'yes' : 'no');
        $this->components->twoColumnDetail('Truncated',     $result['truncated'] ? 'yes' : 'no');
        $this->components->twoColumnDetail('Dry run',       $result['dry_run'] ? 'yes' : 'no');
        $this->components->twoColumnDetail('Imported',      $result['imported']);
        $this->components->twoColumnDetail('Skipped',       $result['skipped']);
        $this->components->twoColumnDetail('Failed',        $result['failed']);
        if ($sendEmail && ! $dryRun) {
            $this->components->twoColumnDetail('Welcome emails sent',   $result['emailed']);
            $this->components->twoColumnDetail('Welcome emails failed', $result['email_failed']);
        }

        if (! empty($result['previews']) && $dryRun) {
            $this->newLine();
            $this->info('Preview (first 20):');
            $this->table(
                ['WP ID', 'Name', 'Email', 'Roles', 'Action'],
                array_map(
                    fn ($p) => [
                        $p['wp_id'],
                        \Illuminate\Support\Str::limit((string) $p['name'], 28),
                        \Illuminate\Support\Str::limit((string) $p['email'], 36),
                        implode(',', $p['roles']),
                        $p['would'],
                    ],
                    array_slice($result['previews'], 0, 20),
                ),
            );
        }

        if (! empty($result['errors'])) {
            $this->newLine();
            $this->error('Errors:');
            foreach (array_slice($result['errors'], 0, 10) as $err) {
                $this->line('  - ' . \Illuminate\Support\Str::limit($err, 200));
            }
        }

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
