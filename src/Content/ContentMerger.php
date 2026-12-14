<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Content;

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
            $pageKeys = array_values(array_unique(array_filter([
                $page->slug ?? null,
                $page->route ?? null,
            ], 'is_string')));
            foreach ($page->sections ?? [] as $section) {
                if ($section instanceof stdClass) {
                    $this->mergeSection($section);
                    $this->mergeSectionContent($section, $pageKeys);
                }
            }
        }

        return $config;
    }

    /**
     * Overlay a published section_contents row (edited via the dashboard
     * site configurator) onto the section's content. Rows match on
     * page_slug (slug or route) + section_id; data keys replace content keys.
     *
     * @param  array<int, string>  $pageKeys
     */
    private function mergeSectionContent(stdClass $section, array $pageKeys): void
    {
        $sectionId = $section->id ?? null;
        if (! is_string($sectionId) || $sectionId === '' || $pageKeys === []) {
            return;
        }

        $row = null;
        foreach ($pageKeys as $key) {
            $row = $this->store->publishedSectionContent($key, $sectionId);
            if ($row !== null) {
                break;
            }
        }
        if ($row === null || ! is_array($row['data'] ?? null) || $row['data'] === []) {
            return;
        }

        $content = $section->content ?? null;
        if (! $content instanceof stdClass) {
            $content = new stdClass;
            $section->content = $content;
        }

        foreach ($row['data'] as $key => $value) {
            if (is_string($key)) {
                $content->{$key} = $value;
            }
        }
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
