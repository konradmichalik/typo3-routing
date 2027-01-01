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

use KonradMichalik\Typo3Routing\Http\RequestBody;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionEnum;
use ReflectionEnumBackedCase;
use Symfony\Component\DependencyInjection\Attribute\Lazy;
use TYPO3\CMS\Extbase\DomainObject\DomainObjectInterface;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;
use UnitEnum;

use function array_key_exists;
use function array_map;
use function array_push;
use function array_values;
use function in_array;
use function is_a;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function is_subclass_of;
use function sprintf;
use function strtolower;
use function trim;

/**
 * ControllerArgumentResolver.
 *
 * @internal
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final readonly class ControllerArgumentResolver
{
    public function __construct(
        // Lazy: TYPO3's PersistenceManager pulls in PageRepository, whose constructor already
        // queries the DB (a known TYPO3 core issue). RouteDispatcher, the middleware that owns
        // this resolver, runs before page-resolver, so eagerly building it here would break
        // every route, not just ones with an entity parameter.
        #[Lazy] private PersistenceManagerInterface $persistenceManager,
        private EntityAccessGuard $entityAccessGuard,
    ) {}

    /**
     * @param list<array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed, min?: int|float, max?: int|float, minLength?: int, maxLength?: int}> $specs        the controller method's parameters, in declaration order
     * @param array<string, mixed>                                                                                                                                                               $match        the matcher result (path placeholders live here, meta keys are prefixed with "_")
     * @param bool                                                                                                                                                                               $loadEntities false resolves an entity argument to its identifier instead of loading it, for callers that
     *                                                                                                                                                                                                         only need the coerced value (the response cache key) and must stay off the database
     *
     * @return list<mixed> positional arguments to spread into the controller call
     */
    public function resolve(array $specs, array $match, ServerRequestInterface $request, bool $loadEntities = true): array
    {
        $query = $request->getQueryParams();
        $body = RequestBody::toArray($request);
        $inputs = array_merge($query, $body);

        $arguments = [];
        foreach ($specs as $spec) {
            if ('variadic' === $spec['source']) {
                // A variadic expands a single input array into zero or more positional arguments.
                array_push($arguments, ...$this->resolveVariadic($inputs, $spec, $loadEntities));

                continue;
            }

            $arguments[] = match ($spec['source']) {
                'request' => $request,
                // A host placeholder travels in the same match array as a path one.
                'path', 'host' => $this->coerce($match[$spec['name']] ?? null, $spec, $loadEntities),
                'query' => $this->resolveInput($query, $spec, $loadEntities),
                'body' => $this->resolveInput($body, $spec, $loadEntities),
                'upload' => $this->resolveUpload($request, $spec),
                default => $this->resolveInput($inputs, $spec, $loadEntities),
            };
        }

        return $arguments;
    }

    /**
     * @param array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed, min?: int|float, max?: int|float, minLength?: int, maxLength?: int} $spec
     */
    private function resolveUpload(ServerRequestInterface $request, array $spec): mixed
    {
        UploadedFileArgument::assertBodyWithinPostMaxSize($request, UploadedFileArgument::postMaxSize());

        return UploadedFileArgument::find($request->getUploadedFiles(), $spec['name']) ?? $this->fallbackForMissing($spec);
    }

    /**
     * @param array<string, mixed>                                                                                                                                                         $inputs
     * @param array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed, min?: int|float, max?: int|float, minLength?: int, maxLength?: int} $spec
     *
     * @return list<mixed>
     */
    private function resolveVariadic(array $inputs, array $spec, bool $loadEntities): array
    {
        if (!array_key_exists($spec['name'], $inputs)) {
            return [];
        }

        $value = $inputs[$spec['name']];
        $items = is_array($value) ? array_values($value) : [$value];

        return array_map(fn (mixed $item): mixed => $this->coerce($item, $spec, $loadEntities), $items);
    }

    /**
     * @param array<string, mixed>                                                                                                                                                         $inputs
     * @param array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed, min?: int|float, max?: int|float, minLength?: int, maxLength?: int} $spec
     */
    private function resolveInput(array $inputs, array $spec, bool $loadEntities): mixed
    {
        // A missing value reaches coerce() as null, which falls back like an empty form field does.
        $value = $inputs[$spec['name']] ?? null;

        return $this->coerce(ArgumentConstraints::isEmptyWithDefault($value, $spec) ? null : $value, $spec, $loadEntities);
    }

    /**
     * @param array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed, min?: int|float, max?: int|float, minLength?: int, maxLength?: int} $spec
     */
    private function coerce(mixed $value, array $spec, bool $loadEntities): mixed
    {
        if (null === $value) {
            return $this->fallbackForMissing($spec);
        }

        $type = $spec['type'];
        if (null !== $type && is_subclass_of($type, UnitEnum::class, true)) {
            return $this->toEnum($value, $type, $spec['name']);
        }
        if (null !== $type && is_a($type, DomainObjectInterface::class, true)) {
            return $this->toEntity($value, $type, $spec['name'], $loadEntities);
        }

        $coerced = match ($type) {
            'int' => $this->toInt($value, $spec['name']),
            'float' => $this->toFloat($value, $spec['name']),
            'bool' => $this->toBool($value, $spec['name']),
            'array' => $this->toArray($value, $spec['name']),
            'string' => $this->toString($value, $spec['name']),
            // Untyped or mixed: pass through untouched.
            default => $value,
        };

        // Checked on the coerced value, so "010" is compared as 10. A fallback default is never checked.
        if (ArgumentConstraints::violates($coerced, $spec)) {
            throw ArgumentResolutionException::invalidValue($spec['name'], 1873046215);
        }

        return $coerced;
    }

    /**
     * Resolves an absent value: its default, null when nullable, otherwise a 400.
     *
     * @param array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed, min?: int|float, max?: int|float, minLength?: int, maxLength?: int} $spec
     */
    private function fallbackForMissing(array $spec): mixed
    {
        if ($spec['hasDefault']) {
            return $spec['default'];
        }
        if ($spec['nullable']) {
            return null;
        }

        throw new ArgumentResolutionException(sprintf('Missing required parameter: %s', $spec['name']), 1750000071);
    }

    /**
     * Maps a scalar input to a backed-enum case by matching its backing value (string-compared, so a
     * "1" from the query resolves an int-backed case). An unknown value yields a 400.
     *
     * @param class-string<UnitEnum> $enum
     */
    private function toEnum(mixed $value, string $enum, string $name): UnitEnum
    {
        if (is_int($value) || is_string($value)) {
            foreach ((new ReflectionEnum($enum))->getCases() as $case) {
                if ($case instanceof ReflectionEnumBackedCase && (string) $case->getBackingValue() === (string) $value) {
                    return $case->getValue();
                }
            }
        }

        throw ArgumentResolutionException::invalidValue($name, 1626049853);
    }

    /**
     * Resolves a path/query/body identifier to an Extbase domain object via the persistence manager.
     * A malformed identifier is a 400 (same shape check as `toInt()`); a well-shaped identifier with
     * no matching record is an `EntityNotFoundException`, mapped to a 404 by the dispatcher. Without
     * `$loadEntities` it stops after the shape check and returns the identifier as an int.
     *
     * @param class-string $class
     */
    private function toEntity(mixed $value, string $class, string $name, bool $loadEntities): object|int
    {
        if (!is_int($value) && !(is_string($value) && RequirementPattern::matches('-?\d+', $value))) {
            throw ArgumentResolutionException::invalidValue($name, 1950619448);
        }

        if (!$loadEntities) {
            return (int) $value;
        }

        $entity = $this->persistenceManager->getObjectByIdentifier($value, $class);
        // A record hidden from the visitor's frontend groups answers exactly like a missing one, so the
        // response does not reveal that it exists.
        if (!$entity instanceof DomainObjectInterface || !$this->entityAccessGuard->isAccessible($entity, (int) $value)) {
            throw new EntityNotFoundException(sprintf('No "%s" found for identifier "%s".', $class, $value), 1750000072);
        }

        return $entity;
    }

    private function toInt(mixed $value, string $name): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && RequirementPattern::matches('-?\d+', $value)) {
            return (int) $value;
        }

        throw ArgumentResolutionException::invalidValue($name, 1539193482);
    }

    private function toFloat(mixed $value, string $name): float
    {
        // is_numeric() accepts surrounding whitespace including \f, which trim() keeps without a mask.
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value) && trim($value, " \t\n\r\v\f") === $value)) {
            return (float) $value;
        }

        throw ArgumentResolutionException::invalidValue($name, 1376915260);
    }

    private function toBool(mixed $value, string $name): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            $normalized = strtolower($value);
            if (in_array($normalized, ['1', 'true', 'on', 'yes'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'off', 'no', ''], true)) {
                return false;
            }
        }

        throw ArgumentResolutionException::invalidValue($name, 1054817206);
    }

    /**
     * @return array<mixed>
     */
    private function toArray(mixed $value, string $name): array
    {
        if (is_array($value)) {
            return $value;
        }

        throw ArgumentResolutionException::invalidValue($name, 1972457332);
    }

    private function toString(mixed $value, string $name): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        throw ArgumentResolutionException::invalidValue($name, 1444744660);
    }
}
