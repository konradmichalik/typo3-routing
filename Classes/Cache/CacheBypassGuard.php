<?php

declare(strict_types=1);

/*
 * This file is part of the "typo3_routing" TYPO3 CMS extension.
 *
 * (c) 2026 Konrad Michalik <hej@konradmichalik.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KonradMichalik\Typo3Routing\Cache;

use TYPO3\CMS\Core\Context\Context;

/**
 * CacheBypassGuard.
 *
 * @internal
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final readonly class CacheBypassGuard
{
    public function __construct(
        private Context $context,
    ) {}

    /**
     * A logged-in backend or frontend user neither reads nor writes the cache: the key varies by neither
     * preview state nor user groups, so a stored entry would leak to anonymous visitors.
     */
    public function isBypassed(): bool
    {
        // TYPO3 always resolves both aspects to a UserAspect, lazily creating a logged-out one when unset.
        return $this->context->getAspect('backend.user')->isLoggedIn()
            || $this->context->getAspect('frontend.user')->isLoggedIn();
    }
}
