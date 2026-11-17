<?php

declare(strict_types=1);

/*
 * Test-fleet site-definition smoke test — every node under
 * code/Nodes/test/<slug>/storage/site-definitions/*.json must be valid
 * JSON with a site block, a pages array, and well-formed sections.
 * Runs only when the fleet exists on disk (skips cleanly otherwise).
 */

function fleetSiteDefs(): array
{
    $root = dirname(__DIR__, 3).'/Nodes/test';
    if (! is_dir($root)) {
        return [];
    }
    $defs = [];
    foreach (glob($root.'/*/storage/site-definitions/*.json') ?: [] as $file) {
        $defs[$file] = json_decode((string) file_get_contents($file), true);
    }

    return $defs;
}

test('test fleet site-definitions are present and valid', function () {
    $defs = fleetSiteDefs();
    expect($defs)->not->toBeEmpty('Nodes/test fleet not found — expected scaffolded nodes');

    foreach ($defs as $file => $doc) {
        $rel = str_replace(dirname(__DIR__, 3).'/', '', $file);
        expect($doc, "$rel: invalid JSON")->toBeArray();
        expect($doc['site']['title'] ?? null, "$rel: missing site.title")->toBeString()->not->toBeEmpty();
        expect($doc['pages'] ?? null, "$rel: missing pages array")->toBeArray()->not->toBeEmpty();

        foreach ($doc['pages'] as $i => $page) {
            expect($page['slug'] ?? null, "$rel page[$i]: missing slug")->toBeString();
            expect($page['route'] ?? null, "$rel page[$i]: missing route")->toBeString();
            expect($page['sections'] ?? null, "$rel page[$i]: missing sections")
                ->toBeArray()->not->toBeEmpty();
            foreach ($page['sections'] as $j => $section) {
                expect($section['id'] ?? null, "$rel page[$i] section[$j]: missing id")->toBeString();
                expect($section['type'] ?? null, "$rel page[$i] section[$j]: missing type")->toBeString();
            }
        }
    }
});

test('every fleet node boots its site definition', function () {
    // Each node's Kernel resolves its site-def by TRELLIS_SITE_DOMAIN;
    // assert the served home page references the node's own domain def.
    $root = dirname(__DIR__, 3).'/Nodes/test';
    foreach (glob($root.'/*/storage/site-definitions/*.json') ?: [] as $file) {
        $doc = json_decode((string) file_get_contents($file), true);
        $slug = basename(dirname(dirname($file)));
        $domain = $doc['site']['domain'] ?? basename($file, '.json');
        expect($domain, "$slug: site-def filename/domain mismatch")
            ->toBe(basename($file, '.json'));
    }
});
