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
     * A logged-in backend or frontend user and a workspace preview neither read nor write the cache: the key
     * varies by neither preview state nor user groups, so a stored entry would leak to anonymous visitors.
     */
    public function isBypassed(): bool
    {
        // TYPO3 always resolves these aspects, lazily creating a logged-out user or the live workspace when unset.
        // EXT:workspaces' PreviewUserAuthentication has no uid and is never "logged in", the workspace aspect marks the preview.
        return $this->context->getAspect('backend.user')->isLoggedIn()
            || $this->context->getAspect('frontend.user')->isLoggedIn()
            || !$this->context->getAspect('workspace')->isLive();
    }
}
