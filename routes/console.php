<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use TendrilMesh\Node\Bootstrap;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('village:reseed {--seed= : Optional world seed (random when omitted)}', function () {
    $seed = $this->option('seed');
    $input = ['confirm' => 'reseed-world'];
    if ($seed !== null) {
        $input['seed'] = (int) $seed;
    }
    $bootstrap = new Bootstrap;
    $result = $bootstrap->village->handle(
        'POST', '/api/village/reseed', [], $input,
        ['role' => 'admin', 'via' => 'artisan']
    );
    $status = $result['status'] ?? 500;
    $body = $result['body'] ?? [];
    if ($status === 200) {
        $this->info('Geomap reseeded'.(isset($body['seed']) ? ' (seed '.$body['seed'].')' : ''));
        foreach (($body['villages'] ?? []) as $slug => $v) {
            $this->line(sprintf('  %-20s %s (%d,%d)', $slug, $v['name'] ?? '', $v['x'] ?? 0, $v['y'] ?? 0));
        }
        $this->comment('Cleared: '.implode(', ', $body['cleared'] ?? []));
    } else {
        $this->error('Reseed failed ('.$status.'): '.($body['error'] ?? 'unknown'));
    }
})->purpose('Regenerate the world geomap with a fresh seed and reposition every village');

Artisan::command('health:purge {--dry-run : Report expired records without deleting}', function () {
    $bootstrap = new Bootstrap;
    $counts = $bootstrap->content->purgeExpiredHealthRecords((bool) $this->option('dry-run'));
    $this->info(($this->option('dry-run') ? '[dry-run] ' : '').'Health-record purge complete.');
    foreach ($counts as $kind => $count) {
        $this->line(sprintf('  %-10s %d', $kind, $count));
    }
})->purpose('Purge health records past their retention date (notes, revisions, intake, documents)');

Artisan::command('village:decay', function () {
    $bootstrap = new Bootstrap;
    // Village runtime is opt-in (Workstream J): skip on nodes whose
    // site definition doesn't enable it and that host no settlement.
    $host = (string) ($bootstrap->config->defaultSite ?? 'localhost');
    $cfg = $bootstrap->sites->objectForDomain($host);
    if (($cfg->village ?? null) !== true) {
        $this->info('Village runtime not enabled on this node — skipping.');

        return;
    }
    $bootstrap->village->tick();
    $this->info('Village tick complete (reputation decay + event flush, self-gated).');
})->purpose('Run village maintenance now: reputation decay and pending event flush');

Artisan::command('gossip:tick', function () {
    $bootstrap = new Bootstrap;
    $bootstrap->kernel->tickGossip();
    $this->info('Gossip heartbeat sent to known peers.');
})->purpose('Force a peer_discovery gossip heartbeat now');

Artisan::command('content:backup {--dir= : Backup directory (default storage/backups)} {--keep=14 : Backups to retain}', function () {
    $bootstrap = new Bootstrap;
    $dir = $this->option('dir') ?: $bootstrap->config->storagePath.'/backups';
    $keep = max(1, (int) $this->option('keep'));
    $dest = rtrim($dir, '/').'/content-'.date('Ymd-His').'.sqlite';
    $bootstrap->content->backupTo($dest);
    $size = filesize($dest);
    $this->info('Backup written: '.$dest.' ('.round($size / 1048576, 1).' MB)');

    $files = glob(rtrim($dir, '/').'/content-*.sqlite') ?: [];
    usort($files, static fn ($a, $b) => strcmp($a, $b));
    $removed = 0;
    while (count($files) > $keep) {
        $old = array_shift($files);
        if (is_file($old) && unlink($old)) {
            $removed++;
        }
    }
    if ($removed > 0) {
        $this->comment("Pruned {$removed} backup(s) older than the newest {$keep}.");
    }
})->purpose('Back up the node content database (VACUUM INTO, safe while serving)');

Artisan::command('content:import {file : Path to a {"collection","items":[...]} JSON seed file} {--collection= : Collection name when the file is a bare item list}', function () {
    $path = (string) $this->argument('file');
    if (! is_file($path)) {
        $this->error("File not found: {$path}");

        return 1;
    }
    $bootstrap = new Bootstrap;
    $collection = $this->option('collection');
    $count = $bootstrap->content->importFile(
        $path,
        is_string($collection) && $collection !== '' ? $collection : null
    );
    $this->info("Imported {$count} item(s) into the content store.");
})->purpose('Seed content items from a JSON file into the node content store');

Artisan::command('booking:reminders', function () {
    $bootstrap = new Bootstrap;
    $sent = $bootstrap->booking->sendDueReminders();
    $this->info("Sent {$sent} appointment reminder(s).");
})->purpose('Email reminders for appointments starting within the reminder window');

Artisan::command('node:admin:seed {email : Administrator email address} {--name= : Administrator display name}', function () {
    if (! $this->input->isInteractive()) {
        $this->error('Run this command interactively so the temporary password is not passed as an argument.');

        return 1;
    }

    $email = strtolower(trim((string) $this->argument('email')));
    $name = trim((string) $this->option('name'));
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('A valid administrator email address is required.');

        return 1;
    }
    if ($name === '') {
        $name = trim((string) $this->ask('Administrator display name'));
    }
    if ($name === '') {
        $this->error('A non-empty administrator name is required.');

        return 1;
    }

    $password = (string) $this->secret('Temporary password (at least 8 characters)');
    $confirmation = (string) $this->secret('Confirm temporary password');
    if (strlen($password) < 8 || ! hash_equals($password, $confirmation)) {
        $this->error('The temporary password must be at least 8 characters and both entries must match.');

        return 1;
    }
    if (! $this->confirm("Create or reset the administrator account for {$email}?")) {
        $this->comment('No account changes made.');

        return 1;
    }

    $bootstrap = new Bootstrap;
    $userId = $bootstrap->content->ensureAdminUser(
        $name,
        $email,
        password_hash($password, PASSWORD_DEFAULT),
    );
    $this->info("Administrator account ready (user {$userId}).");
    $this->warn('Change the temporary password immediately after signing in.');

    return 0;
})->purpose('Create or reset a site administrator with an interactively entered password');
