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

namespace KonradMichalik\Typo3Routing\Tests\Unit\Routing;

use KonradMichalik\Typo3Routing\Routing\EntityAccessGuard;
use KonradMichalik\Typo3Routing\Tests\Unit\Fixtures\Entity\Item;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Extbase\Persistence\Generic\Mapper\DataMapper;

/**
 * EntityAccessGuardTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
#[CoversClass(EntityAccessGuard::class)]
final class EntityAccessGuardTest extends TestCase
{
    #[Test]
    public function allowsAnEntityWhoseTableHasNoFrontendGroupColumnWithoutQuerying(): void
    {
        $dataMapper = $this->createMock(DataMapper::class);
        $dataMapper->method('convertClassNameToTableName')->willReturn('tx_without_fe_group');
        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->expects(self::never())->method('getQueryBuilderForTable');

        self::assertTrue((new EntityAccessGuard($dataMapper, $connectionPool, new Context()))->isAccessible(new Item(), 1));
    }
}
