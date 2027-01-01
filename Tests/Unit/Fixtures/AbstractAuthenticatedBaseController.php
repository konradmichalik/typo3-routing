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

use KonradMichalik\Typo3Routing\Attribute\{Authenticate, Route};
use KonradMichalik\Typo3Routing\Routing\RouteControllerInterface;
use KonradMichalik\Typo3Routing\Tests\Unit\Fixtures\Authentication\PassAuthenticator;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * AbstractAuthenticatedBaseController.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
#[Authenticate(PassAuthenticator::class)]
abstract class AbstractAuthenticatedBaseController implements RouteControllerInterface
{
    #[Route(path: '/api/shared', name: 'shared_ping')]
    public function ping(): JsonResponse
    {
        return new JsonResponse(['ping' => true]);
    }
}
