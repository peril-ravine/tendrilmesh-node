<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Trellis\Node\Bootstrap;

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
