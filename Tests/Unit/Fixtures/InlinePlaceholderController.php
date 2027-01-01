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

use KonradMichalik\Typo3Routing\Attribute\Route;
use KonradMichalik\Typo3Routing\Routing\RouteControllerInterface;

/**
 * InlinePlaceholderController.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final class InlinePlaceholderController implements RouteControllerInterface
{
    #[Route(path: '/api/user/{id<\d+>}', name: 'user_detail')]
    public function detail(int $id): void {}
}
