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

namespace KonradMichalik\Typo3Routing\Tests\Unit\DependencyInjection;

use KonradMichalik\Typo3Routing\Attribute\{Authenticate, Cache, Route};
use KonradMichalik\Typo3Routing\DependencyInjection\CompilerWarnings;
use KonradMichalik\Typo3Routing\Routing\RouteControllerInterface;
use KonradMichalik\Typo3Routing\Tests\Unit\Fixtures\{DropsAuthenticateOnOverrideController, DropsOneAliasOnOverrideController, DropsOneInheritedRouteController, InheritsClassAuthenticateController, InheritsProtectedRouteCleanlyController, NarrowsAuthenticateOnOverrideController, OrCombinedAuthenticateBaseController, OverridesPlainMethodController, ProtectedRouteBaseController, RepeatsAuthenticateOnOverrideController, RepeatsBothAliasesOnOverrideController, RepeatsBothAuthenticateOnOverrideController, RepeatsClassAuthenticateController, TwoAliasRouteBaseController, TwoRouteBaseController, UnprefixedInheritingController};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

use function restore_error_handler;
use function set_error_handler;

use const E_USER_WARNING;

/**
 * CompilerWarningsTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
#[CoversClass(CompilerWarnings::class)]
final class CompilerWarningsTest extends TestCase
{
    #[Test]
    public function warnsWhenAParentsClassLevelAuthenticateDoesNotReachTheSubclass(): void
    {
        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfClassAttributesAreNotInherited(new ReflectionClass(InheritsClassAuthenticateController::class), 'inherits_auth'));

        self::assertSame(['"inherits_auth" extends "KonradMichalik\\Typo3Routing\\Tests\\Unit\\Fixtures\\AbstractAuthenticatedBaseController", which declares a class-level #[Authenticate]. PHP does not inherit class attributes, so it does not apply to the routes of this controller: repeat it on "KonradMichalik\\Typo3Routing\\Tests\\Unit\\Fixtures\\InheritsClassAuthenticateController".'], $warnings);
    }

    #[Test]
    public function warnsWhenAParentsClassLevelRouteDoesNotReachTheSubclass(): void
    {
        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfClassAttributesAreNotInherited(new ReflectionClass(UnprefixedInheritingController::class), 'unprefixed'));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('class-level #[Route]', $warnings[0]);
    }

    #[Test]
    public function staysSilentWhenTheSubclassRepeatsTheParentsClassLevelAttribute(): void
    {
        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfClassAttributesAreNotInherited(new ReflectionClass(RepeatsClassAuthenticateController::class), 'repeats_auth'));

        self::assertSame([], $warnings);
    }

    #[Test]
    public function staysSilentWhenNoParentDeclaresAClassLevelAttribute(): void
    {
        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfClassAttributesAreNotInherited(new ReflectionClass(InheritsProtectedRouteCleanlyController::class), 'clean'));

        self::assertSame([], $warnings);
    }

    #[Test]
    public function findOverriddenRouteMethodReturnsNullWhenTheDeclaringClassHasNoParent(): void
    {
        $method = new ReflectionMethod(InheritsProtectedRouteCleanlyController::class, 'detail');

        self::assertNull((new CompilerWarnings())->findOverriddenRouteMethod($method, Route::class));
    }

    #[Test]
    public function findOverriddenRouteMethodReturnsNullWhenTheParentHasNoSameNamedMethod(): void
    {
        $method = new ReflectionMethod(TwoRouteBaseController::class, 'a');

        self::assertNull((new CompilerWarnings())->findOverriddenRouteMethod($method, Route::class));
    }

    #[Test]
    public function findOverriddenRouteMethodReturnsNullWhenTheParentMethodCarriesNoRoute(): void
    {
        $method = new ReflectionMethod(OverridesPlainMethodController::class, 'helper');

        self::assertNull((new CompilerWarnings())->findOverriddenRouteMethod($method, Route::class));
    }

    #[Test]
    public function findOverriddenRouteMethodReturnsTheParentMethodWhenItDeclaresARoute(): void
    {
        $method = new ReflectionMethod(DropsOneInheritedRouteController::class, 'b');

        $overridden = (new CompilerWarnings())->findOverriddenRouteMethod($method, Route::class);

        self::assertInstanceOf(ReflectionMethod::class, $overridden);
        self::assertSame(TwoRouteBaseController::class, $overridden->getDeclaringClass()->getName());
    }

    #[Test]
    public function warnIfControllerHasNoRouteStaysSilentWhenTheControllerHasOne(): void
    {
        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfControllerHasNoRoute(true, 'some_service', RouteControllerInterface::class));

        self::assertSame([], $warnings);
    }

    #[Test]
    public function warnIfControllerHasNoRouteWarnsWhenTheControllerHasNone(): void
    {
        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfControllerHasNoRoute(false, 'some_service', RouteControllerInterface::class));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('"some_service" implements', $warnings[0]);
        self::assertStringContainsString('declares no #[Route]', $warnings[0]);
    }

    #[Test]
    public function warnIfRouteWasDroppedStaysSilentWhenThereIsNoOverride(): void
    {
        $method = new ReflectionMethod(TwoRouteBaseController::class, 'a');

        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfRouteWasDropped(null, $method, 'some_service'));

        self::assertSame([], $warnings);
    }

    #[Test]
    public function warnIfRouteWasDroppedWarnsWhenAnOverrideExists(): void
    {
        $overridden = new ReflectionMethod(TwoRouteBaseController::class, 'b');
        $override = new ReflectionMethod(DropsOneInheritedRouteController::class, 'b');

        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfRouteWasDropped($overridden, $override, 'drops_one'));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('"drops_one::b()" overrides', $warnings[0]);
        self::assertStringContainsString('does not repeat all its #[Route] attributes', $warnings[0]);
        self::assertStringContainsString('route_b', $warnings[0]);
    }

    #[Test]
    public function warnIfRouteWasDroppedWarnsWhenAnOverrideKeepsOnlyOneOfTwoAliases(): void
    {
        $overridden = new ReflectionMethod(TwoAliasRouteBaseController::class, 'list');
        $override = new ReflectionMethod(DropsOneAliasOnOverrideController::class, 'list');

        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfRouteWasDropped($overridden, $override, 'drops_alias'));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('"drops_alias::list()" overrides', $warnings[0]);
        self::assertStringContainsString('alias_b', $warnings[0]);
        self::assertStringNotContainsString('alias_a,', $warnings[0]);
    }

    #[Test]
    public function warnIfRouteWasDroppedStaysSilentWhenBothAliasesAreRepeatedInAnyOrder(): void
    {
        $overridden = new ReflectionMethod(TwoAliasRouteBaseController::class, 'list');
        $override = new ReflectionMethod(RepeatsBothAliasesOnOverrideController::class, 'list');

        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfRouteWasDropped($overridden, $override, 'repeats_both'));

        self::assertSame([], $warnings);
    }

    #[Test]
    public function warnIfAModifierWasDroppedStaysSilentWhenThereIsNoOverride(): void
    {
        $method = new ReflectionMethod(ProtectedRouteBaseController::class, 'detail');

        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfAModifierWasDropped(null, $method, 'some_service', [Authenticate::class => '#[Authenticate]']));

        self::assertSame([], $warnings);
    }

    #[Test]
    public function warnIfAModifierWasDroppedStaysSilentWhenNothingWasDropped(): void
    {
        $overridden = new ReflectionMethod(ProtectedRouteBaseController::class, 'detail');
        $override = new ReflectionMethod(RepeatsAuthenticateOnOverrideController::class, 'detail');

        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfAModifierWasDropped($overridden, $override, 'repeats', [Authenticate::class => '#[Authenticate]']));

        self::assertSame([], $warnings);
    }

    #[Test]
    public function warnIfAModifierWasDroppedWarnsWithTheDroppedLabel(): void
    {
        $overridden = new ReflectionMethod(ProtectedRouteBaseController::class, 'detail');
        $override = new ReflectionMethod(DropsAuthenticateOnOverrideController::class, 'detail');

        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfAModifierWasDropped($overridden, $override, 'drops_auth', [Authenticate::class => '#[Authenticate]']));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('"drops_auth::detail()" overrides', $warnings[0]);
        self::assertStringContainsString('drops #[Authenticate]', $warnings[0]);
    }

    #[Test]
    public function warnIfAModifierWasDroppedWarnsWhenAnOverrideKeepsOnlyOneOfTwoOrCombinedInstances(): void
    {
        $overridden = new ReflectionMethod(OrCombinedAuthenticateBaseController::class, 'detail');
        $override = new ReflectionMethod(NarrowsAuthenticateOnOverrideController::class, 'detail');

        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfAModifierWasDropped($overridden, $override, 'narrows', [Authenticate::class => '#[Authenticate]']));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('"narrows::detail()" overrides', $warnings[0]);
        self::assertStringContainsString('drops #[Authenticate]', $warnings[0]);
    }

    #[Test]
    public function warnIfAModifierWasDroppedStaysSilentWhenBothOrCombinedInstancesAreRepeatedInAnyOrder(): void
    {
        $overridden = new ReflectionMethod(OrCombinedAuthenticateBaseController::class, 'detail');
        $override = new ReflectionMethod(RepeatsBothAuthenticateOnOverrideController::class, 'detail');

        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfAModifierWasDropped($overridden, $override, 'repeats_both', [Authenticate::class => '#[Authenticate]']));

        self::assertSame([], $warnings);
    }

    #[Test]
    public function warnIfAModifierWasDroppedIgnoresAModifierClassTheParentNeverHad(): void
    {
        $overridden = new ReflectionMethod(ProtectedRouteBaseController::class, 'detail');
        $override = new ReflectionMethod(RepeatsAuthenticateOnOverrideController::class, 'detail');

        // The parent has #[Authenticate] but no #[Cache]; nothing to drop for a class it never had.
        $warnings = $this->captureWarnings(static fn () => (new CompilerWarnings())->warnIfAModifierWasDropped($overridden, $override, 'repeats', [Cache::class => '#[Cache]']));

        self::assertSame([], $warnings);
    }

    #[Test]
    public function warnIfUploadWithoutPostWarnsForAnUploadRouteWithoutPost(): void
    {
        $warnings = $this->captureWarnings(fn () => (new CompilerWarnings())->warnIfUploadWithoutPost([$this->spec('body'), $this->spec('upload')], ['PUT', 'PATCH'], 'replace', 'ctrl::replace()'));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('Route "replace" (ctrl::replace()) binds the uploaded file "file"', $warnings[0]);
        self::assertStringContainsString('PUT, PATCH', $warnings[0]);
    }

    #[Test]
    public function warnIfUploadWithoutPostWarnsForAnUploadRouteThatAlsoAllowsPutOrPatch(): void
    {
        $warnings = $this->captureWarnings(fn () => (new CompilerWarnings())->warnIfUploadWithoutPost([$this->spec('upload')], ['POST', 'PUT', 'PATCH'], 'replace', 'ctrl::replace()'));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('Route "replace" (ctrl::replace()) binds the uploaded file "file" and also allows PUT, PATCH', $warnings[0]);
        self::assertStringContainsString('only POST delivers the file', $warnings[0]);
    }

    /**
     * @param list<string> $methods
     */
    #[Test]
    #[DataProvider('silentUploadRoutes')]
    public function warnIfUploadWithoutPostStaysSilent(string $source, array $methods): void
    {
        $warnings = $this->captureWarnings(fn () => (new CompilerWarnings())->warnIfUploadWithoutPost([$this->spec($source)], $methods, 'replace', 'ctrl::replace()'));

        self::assertSame([], $warnings);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function silentUploadRoutes(): iterable
    {
        yield 'upload on POST' => ['upload', ['GET', 'POST']];
        yield 'upload on any method' => ['upload', []];
        yield 'no upload' => ['body', ['PUT']];
    }

    /**
     * @return array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed}
     */
    private function spec(string $source): array
    {
        return ['name' => 'file', 'type' => null, 'source' => $source, 'nullable' => false, 'hasDefault' => false, 'default' => null];
    }

    /**
     * @return list<string>
     */
    private function captureWarnings(callable $callback): array
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;

            return true;
        }, E_USER_WARNING);

        try {
            $callback();
        } finally {
            restore_error_handler();
        }

        return $warnings;
    }
}
