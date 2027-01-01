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

namespace KonradMichalik\Typo3Routing\Routing;

use Symfony\Component\DependencyInjection\Attribute\Lazy;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\{Connection, ConnectionPool};
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendGroupRestriction;
use TYPO3\CMS\Extbase\DomainObject\{AbstractDomainObject, DomainObjectInterface};
use TYPO3\CMS\Extbase\Persistence\Generic\Mapper\DataMapper;

use function array_unique;
use function array_values;
use function count;
use function is_string;

/**
 * EntityAccessGuard.
 *
 * @internal
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final readonly class EntityAccessGuard
{
    public function __construct(
        // Lazy like the persistence manager in ControllerArgumentResolver: a route without an entity
        // argument never builds the Extbase persistence stack.
        #[Lazy] private DataMapper $dataMapper,
        private ConnectionPool $connectionPool,
        private Context $context,
    ) {}

    /**
     * Routes run before TYPO3 sets the global frontend request, so Extbase applies its backend enable
     * fields and never `fe_group`: checked here for every record row the entity was built from.
     */
    public function isAccessible(DomainObjectInterface $entity, int $requestedUid): bool
    {
        $table = $this->dataMapper->convertClassNameToTableName($entity::class);
        $groupField = $GLOBALS['TCA'][$table]['ctrl']['enablecolumns']['fe_group'] ?? '';
        if (!is_string($groupField) || '' === $groupField) {
            return true;
        }

        $uids = array_values(array_unique([
            $requestedUid,
            (int) $entity->getUid(),
            (int) $entity->_getProperty(AbstractDomainObject::PROPERTY_LOCALIZED_UID),
        ]));
        // Without a frontend user (RouteInvoker on the CLI) the aspect has no groups; treat that caller
        // like an anonymous visitor, whose groups are 0 and -1 ("hide at login").
        $groupIds = $this->context->getPropertyFromAspect('frontend.user', 'groupIds') ?: [0, -1];
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll()->add(new FrontendGroupRestriction($groupIds));
        $visible = $queryBuilder->count('uid')
            ->from($table)
            ->where($queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)))
            ->executeQuery()
            ->fetchOne();

        return (int) $visible === count($uids);
    }
}
