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
