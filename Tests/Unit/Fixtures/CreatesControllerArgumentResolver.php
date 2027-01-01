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

use KonradMichalik\Typo3Routing\Routing\{ControllerArgumentResolver, EntityAccessGuard};
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Extbase\Persistence\Generic\Mapper\DataMapper;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;

/**
 * CreatesControllerArgumentResolver.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
trait CreatesControllerArgumentResolver
{
    /**
     * The access guard sees no TCA in unit tests, so every resolved entity counts as accessible.
     */
    private function createControllerArgumentResolver(?PersistenceManagerInterface $persistenceManager = null): ControllerArgumentResolver
    {
        return new ControllerArgumentResolver(
            $persistenceManager ?? $this->createMock(PersistenceManagerInterface::class),
            new EntityAccessGuard($this->createMock(DataMapper::class), $this->createMock(ConnectionPool::class), new Context()),
        );
    }
}
