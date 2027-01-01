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

use KonradMichalik\Typo3Routing\Attribute\{Cache, Route};
use KonradMichalik\Typo3Routing\Routing\RouteControllerInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * CacheVaryByWithIgnoreParamsController.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final class CacheVaryByWithIgnoreParamsController implements RouteControllerInterface
{
    #[Route(path: '/api/list', name: 'cache_vary_by_ignore')]
    #[Cache(lifetime: 60, ignoreParams: ['utm_source'], varyBy: ['page'])]
    public function list(ServerRequestInterface $request): JsonResponse
    {
        return new JsonResponse([]);
    }
}
