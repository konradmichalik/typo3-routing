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

namespace KonradMichalik\Typo3Routing\Tests\Unit\Fixtures;

use KonradMichalik\Typo3Routing\Attribute\{InvalidatesCache, Route};
use KonradMichalik\Typo3Routing\Routing\RouteControllerInterface;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * InvalidTagInvalidatesCacheController.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final class InvalidTagInvalidatesCacheController implements RouteControllerInterface
{
    #[Route(path: '/news/{id}', name: 'news_update', methods: ['PUT'])]
    #[InvalidatesCache(tags: ['news_list', 'news.item_{id}'])]
    public function update(int $id): JsonResponse
    {
        return new JsonResponse(['id' => $id]);
    }
}
