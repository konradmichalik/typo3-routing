<?php

declare(strict_types=1);

/*
 * This file is part of the "typo3_routing" TYPO3 CMS extension.
 *
 * (c) 2026-2027 Konrad Michalik <hej@konradmichalik.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KonradMichalik\Typo3Routing\Attribute;

use Attribute;

/**
 * Cache.
 *
 * @api
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Cache
{
    /**
     * @param int               $lifetime     Time to live in seconds (default: one day)
     * @param list<string>      $tags         Static cache tags for invalidation; a tag matching a table name is flushed when a record of that table changes (e.g. ['tx_news_domain_model_news']). A tag outside the TYPO3 tag pattern fails the build
     * @param list<string>      $ignoreParams Query parameters excluded from the cache key (e.g. an individual ['search'] parameter)
     * @param list<string>|null $varyBy       Allow list for a route whose controller takes the request: only these top-level query and body keys enter the cache key, an empty list lets none in, null (default) lets all but ignoreParams in. A list, empty or not, excludes ignoreParams and fails the build on a route without a request argument
     */
    public function __construct(
        public int $lifetime = 86400,
        public array $tags = [],
        public array $ignoreParams = [],
        public ?array $varyBy = null,
    ) {}
}
