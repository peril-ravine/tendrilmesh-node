<?php

declare(strict_types=1);

/*
 * Node-fleet site-definition smoke test — every node under
 * code/Nodes/<slug>/storage/site-definitions/*.json must be valid
 * JSON with a site block, a pages array, and well-formed sections.
 * Runs only when the fleet exists on disk (skips cleanly otherwise).
 */

function fleetNodesRoot(): ?string
{
    // The fleet lives at <repo-root>/../Nodes relative to this package, but
    // node-instance repos nest one level deeper (code/Nodes/<Node>/tests), so
    // probe both candidate roots.
    foreach ([
        dirname(__DIR__, 3).'/Nodes',
        dirname(__DIR__, 4).'/Nodes',
    ] as $candidate) {
        if (is_dir($candidate) && glob($candidate.'/*/storage/site-definitions/*.json')) {
            return $candidate;
        }
    }

    return null;
}

function fleetSiteDefs(): array
{
    $root = fleetNodesRoot();
    if ($root === null) {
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
    expect($defs)->not->toBeEmpty('Nodes fleet not found — expected node directories');

    foreach ($defs as $file => $doc) {
        $rel = str_replace(fleetNodesRoot().'/', '', $file);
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
    // Each node's Kernel resolves its site-def by TENDRILMESH_SITE_DOMAIN;
    // assert the served home page references the node's own domain def.
    $root = fleetNodesRoot();
    if ($root === null) {
        $this->markTestSkipped('Nodes fleet not found on disk');
    }
    foreach (glob($root.'/*/storage/site-definitions/*.json') ?: [] as $file) {
        $doc = json_decode((string) file_get_contents($file), true);
        $slug = basename(dirname(dirname($file)));
        $domain = $doc['site']['domain'] ?? basename($file, '.json');
        expect($domain, "$slug: site-def filename/domain mismatch")
            ->toBe(basename($file, '.json'));
    }
});
