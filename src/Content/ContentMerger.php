<?php

declare(strict_types=1);

namespace Trellis\Node\Content;

use stdClass;

/**
 * Merges database content into a site-definition object tree.
 *
 * Sections opt in with config.contentSource naming a collection (e.g.
 * "blog", "events", "products"). The merged items land on the content
 * key the section's renderer reads — posts for blogList, events for
 * eventTimeline, and so on. config.contentKey overrides the default.
 */
final class ContentMerger
{
    /** Section type → default content key the renderer reads. */
    private const CONTENT_KEYS = [
        'blogList' => 'posts',
        'masonryGallery' => 'items',
        'showcaseGalleries' => 'items',
        'eventTimeline' => 'events',
        'tourDates' => 'dates',
        'productGrid' => 'products',
        'audioPlayer' => 'tracks',
        'memberCards' => 'members',
    ];

    public function __construct(private readonly ContentStore $store) {}

    /**
     * Inject published collection items into every section that declares
     * a contentSource. Mutates and returns the site-config object tree.
     */
    public function merge(object $config): object
    {
        foreach ($config->pages ?? [] as $page) {
            if (! $page instanceof stdClass) {
                continue;
            }
            foreach ($page->sections ?? [] as $section) {
                if ($section instanceof stdClass) {
                    $this->mergeSection($section);
                }
            }
        }

        return $config;
    }

    private function mergeSection(stdClass $section): void
    {
        $source = $section->config->contentSource ?? null;
        if (! is_string($source) || $source === '') {
            return;
        }

        $items = $this->store->published($source);
        if ($items === []) {
            return;
        }

        $type = (string) ($section->type ?? '');
        $key = $section->config->contentKey ?? self::CONTENT_KEYS[$type] ?? 'items';
        $key = is_string($key) && $key !== '' ? $key : 'items';

        $content = $section->content ?? null;
        if (! $content instanceof stdClass) {
            // String content (e.g. body HTML) can't hold a keyed list —
            // replace it only when the section explicitly wants items.
            $content = new stdClass;
            $section->content = $content;
        }

        $content->{$key} = $items;
    }
}
