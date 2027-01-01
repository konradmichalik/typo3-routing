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

namespace KonradMichalik\Typo3Routing\Tests\Functional\Middleware;

use KonradMichalik\Ttt\Assertion\JsonAssertions;
use KonradMichalik\Ttt\Http\RequestBuilder;
use KonradMichalik\Ttt\Traits\EnvVarSandbox;
use KonradMichalik\Typo3Routing\Cache\ResponseCacheManager;
use KonradMichalik\Typo3Routing\Http\RouteUrlGenerator;
use KonradMichalik\Typo3Routing\Middleware\RouteDispatcher;
use PHPUnit\Framework\Attributes\{DataProvider, Test};
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;
use TYPO3\CMS\Core\Context\{Context, SecurityAspect};
use TYPO3\CMS\Core\Http\{Response, ServerRequest, Stream};
use TYPO3\CMS\Core\Security\RequestToken;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * RouteDispatcherTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class RouteDispatcherTest extends FunctionalTestCase
{
    use EnvVarSandbox;
    use JsonAssertions;

    protected bool $initializeDatabase = false;

    protected array $testExtensionsToLoad = [
        'typo3_routing',
        __DIR__.'/../Fixtures/Extensions/routing_test',
    ];

    /**
     * A transient backend keeps the rate-limit buckets in-process and free of a DB cache table.
     */
    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'caching' => [
                'cacheConfigurations' => [
                    'typo3_routing_ratelimit' => [
                        'frontend' => VariableFrontend::class,
                        'backend' => TransientMemoryBackend::class,
                    ],
                    // Keeps the response cache in-process so ETag/conditional-GET behaviour is testable
                    // without a database cache table.
                    'typo3_routing' => [
                        'frontend' => VariableFrontend::class,
                        'backend' => TransientMemoryBackend::class,
                    ],
                ],
            ],
        ],
    ];

    #[Test]
    public function dispatchesMatchingRouteToController(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/count'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"count":3}', (string) $response->getBody());
    }

    /**
     * The route declares `/api/example/count` without a trailing slash; both forms reach it, so the
     * same endpoint never needs a second #[Route].
     */
    #[Test]
    public function dispatchesMatchingRouteWithAnAddedTrailingSlash(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/count/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"count":3}', (string) $response->getBody());
    }

    #[Test]
    public function mapsAControllerThrownProblemToAProblemDetailsResponse(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/problem'));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertJsonStringEqualsJsonString(
            '{"type":"about:blank","title":"Conflict","status":409,"detail":"Item already processed"}',
            (string) $response->getBody(),
        );
    }

    /**
     * No prefix is claimed exclusively here (the default), so an unmatched path — whether unknown, in
     * violation of a requirement, or barred by scheme/host — stays the page router's business. See
     * ExclusivePrefixesTest for the same paths under a configured claim.
     */
    #[Test]
    public function fallsThroughForUnknownPathWhenNothingIsClaimedExclusively(): void
    {
        $sentinel = new Response('php://temp', 418);

        $response = $this->process($this->request('GET', 'https://example.com/api/example/missing'), $sentinel);

        self::assertSame($sentinel, $response);
    }

    #[Test]
    public function returnsMethodNotAllowedWithAllowHeader(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/submit'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('POST', $response->getHeaderLine('Allow'));
    }

    #[Test]
    public function fallsThroughForPathOutsideThePrefix(): void
    {
        $sentinel = new Response('php://temp', 418);

        $response = $this->process($this->request('GET', 'https://example.com/some/page'), $sentinel);

        self::assertSame($sentinel, $response);
    }

    /**
     * Nothing is claimed exclusively here, so a hidden route falls through to the page router exactly
     * like an unknown path. See ExclusivePrefixesTest for the 404 under a configured claim.
     */
    #[Test]
    public function hidesEnvBoundRouteOutsideItsContext(): void
    {
        // The functional test runs in the "Testing" context, so the Development-bound route is invisible.
        $sentinel = new Response('php://temp', 418);

        $response = $this->process($this->request('GET', 'https://example.com/api/example/dev'), $sentinel);

        self::assertSame($sentinel, $response);
    }

    #[Test]
    public function answersAWrongMethodOnAnEnvBoundRouteOutsideItsContextLikeAnUnknownPath(): void
    {
        $sentinel = new Response('php://temp', 418);

        $response = $this->process($this->request('POST', 'https://example.com/api/example/dev'), $sentinel);

        self::assertSame($sentinel, $response);
    }

    /**
     * "example_shared_env_write" (POST) is bound to Development, so in "Testing" only the GET route of
     * the shared path exists — for its own method and for the hidden route's alike.
     */
    #[Test]
    #[DataProvider('methodsNotAllowedOnTheSharedPath')]
    public function aVisibleRouteSharingThePathWithAnEnvBoundOneOnlyAdvertisesItsOwnMethods(string $method): void
    {
        $response = $this->process($this->request($method, 'https://example.com/api/example/shared-env'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET', $response->getHeaderLine('Allow'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methodsNotAllowedOnTheSharedPath(): iterable
    {
        yield 'a method no route declares' => ['DELETE'];
        yield 'the hidden route\'s method' => ['POST'];
    }

    #[Test]
    public function doesNotRedirectAnExactPathMatchOnACanonicalRoute(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/canonical'));

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function redirectsATrailingSlashVariantOfACanonicalRouteToItsDeclaredPath(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/canonical/'));

        self::assertSame(308, $response->getStatusCode());
        self::assertSame('/api/example/canonical', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function redirectsAPlaceholderRouteToTheConcretePathIncludingTheSiteBase(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/sub/api/example/canonical-item/42/', 'https://example.com/sub/'));

        self::assertSame(308, $response->getStatusCode());
        self::assertSame('/sub/api/example/canonical-item/42', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function dispatchesARouteScopedToTheRequestsSite(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/scoped-site'));

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function hidesARouteScopedToADifferentSite(): void
    {
        $sentinel = new Response('php://temp', 418);

        $response = $this->process($this->request('GET', 'https://example.com/api/example/scoped-site-other'), $sentinel);

        self::assertSame($sentinel, $response);
    }

    #[Test]
    public function dispatchesARouteScopedToTheRequestsLanguage(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/scoped-language'));

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function hidesARouteScopedToADifferentLanguage(): void
    {
        $sentinel = new Response('php://temp', 418);

        $response = $this->process($this->request('GET', 'https://example.com/api/example/scoped-language-other'), $sentinel);

        self::assertSame($sentinel, $response);
    }

    #[Test]
    public function redirectsALegacyPathToTheDeclaredPathByDefault(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/old-name'));

        self::assertSame(308, $response->getStatusCode());
        self::assertSame('/api/example/renamed', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function anAliasedLegacyPathAnswersDirectlyWithoutARedirect(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/old-aliased'));

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Location'));
        self::assertJsonStringEqualsJsonString('{"aliased":true}', (string) $response->getBody());
    }

    #[Test]
    public function doesNotRedirectTheDeclaredPathOfARouteWithALegacyPath(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/renamed'));

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function routeOwnCorsAttributeAppliesWithoutAnyGlobalCorsConfiguration(): void
    {
        // This test instance has no cors.* extension configuration at all — the global policy is off.
        $response = $this->process(
            $this->request('GET', 'https://example.com/api/example/cors-override')
                ->withHeader('Origin', 'https://partner.example.org'),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('https://partner.example.org', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function hidesTheSwaggerUiRoutesOutsideDevelopmentByDefault(): void
    {
        // Inert by default: the functional suite runs in "Testing" (not "Development"), so both routes
        // are hidden and, with nothing claimed exclusively, fall through like any unknown path.
        $sentinel = new Response('php://temp', 418);

        self::assertSame($sentinel, $this->process($this->request('GET', 'https://example.com/api/_routing/openapi.json'), $sentinel));
        self::assertSame($sentinel, $this->process($this->request('GET', 'https://example.com/api/_routing/docs'), $sentinel));
    }

    #[Test]
    public function passesPathPlaceholderAsTypedControllerArgument(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/item/42'));

        self::assertSame(200, $response->getStatusCode());
        // The controller declares `int $id`; the placeholder is cast and encoded as a JSON number.
        self::assertJsonStringEqualsJsonString('{"id":42}', (string) $response->getBody());
    }

    #[Test]
    public function returnsBadRequestWhenRequiredInputParameterIsMissing(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/search'));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function returnsBadRequestWhenRequiredInputParameterViolatesFormat(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/search?q=foo'));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function dispatchesWhenRequiredInputParameterMatches(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/search?q=42'));

        self::assertSame(200, $response->getStatusCode());
        // `int $q` arrives type-cast.
        self::assertJsonStringEqualsJsonString('{"q":42}', (string) $response->getBody());
    }

    #[Test]
    public function returnsBadRequestWhenAnInputWithARouteDefaultViolatesItsRequirement(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/sorted?sort=evil'));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function dispatchesWhenAnInputWithARouteDefaultSatisfiesItsRequirement(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/sorted?sort=desc'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"attribute":"asc","query":"desc"}', (string) $response->getBody());
    }

    #[Test]
    public function keepsANonPlaceholderRouteDefaultAsRequestAttributeWhenTheInputIsAbsent(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/sorted'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"attribute":"asc","query":null}', (string) $response->getBody());
    }

    #[Test]
    public function appliesDefaultsForOmittedOptionalArguments(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/range?from=3'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"from":3,"to":10,"label":null}', (string) $response->getBody());
    }

    #[Test]
    public function resolvesAllTypedArgumentsWhenProvided(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/range?from=3&to=7&label=days'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"from":3,"to":7,"label":"days"}', (string) $response->getBody());
    }

    #[Test]
    public function returnsBadRequestWhenRequiredTypedArgumentIsMissing(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/range'));

        self::assertSame(400, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Bad Request","status":400,"detail":"Missing required parameter: from"}', (string) $response->getBody());
    }

    #[Test]
    public function returnsBadRequestWhenTypedArgumentCannotBeCoerced(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/range?from=abc'));

        self::assertSame(400, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Bad Request","status":400,"detail":"Invalid value for parameter: from"}', (string) $response->getBody());
    }

    #[Test]
    public function returnsBadRequestWhenATypedIntegerCarriesATrailingNewline(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/range?from=12%0A'));

        self::assertSame(400, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Bad Request","status":400,"detail":"Invalid value for parameter: from"}', (string) $response->getBody());
    }

    #[Test]
    public function returnsBadRequestWhenAQueryRequirementIsMetOnlyBeforeATrailingNewline(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/search?q=12%0A'));

        self::assertSame(400, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Bad Request","status":400,"detail":"Invalid value for parameter: q"}', (string) $response->getBody());
    }

    #[Test]
    public function returnsBadRequestNamingTheWireParameterWhenAParamRangeIsViolated(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/paged?limit=101'));

        self::assertSame(400, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Bad Request","status":400,"detail":"Invalid value for parameter: limit"}', (string) $response->getBody());
    }

    #[Test]
    public function countsAParamLengthInCharactersNotBytes(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/paged?limit=100&q='.rawurlencode('äöüßé')));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"limit":100,"q":"äöüßé"}', (string) $response->getBody());
    }

    #[Test]
    public function resolvesBackedEnumFromPathPlaceholder(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/status/active'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"status":"active"}', (string) $response->getBody());
    }

    #[Test]
    public function returnsNotFoundForUnknownEnumPlaceholder(): void
    {
        // The matcher accepts any segment, but the enum cannot be resolved → 400.
        $response = $this->process($this->request('GET', 'https://example.com/api/example/status/bogus'));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function spreadsVariadicQueryArrayIntoArguments(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/tags?tags[]=php&tags[]=typo3'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"tags":["php","typo3"]}', (string) $response->getBody());
    }

    #[Test]
    public function resolvesParamNameOverrideFromQuery(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/aliased?q=hello'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"term":"hello"}', (string) $response->getBody());
    }

    #[Test]
    public function stripsSiteBaseBeforeMatching(): void
    {
        $response = $this->process(
            $this->request('GET', 'https://example.com/sub/api/example/count', 'https://example.com/sub/'),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"count":3}', (string) $response->getBody());
    }

    #[Test]
    public function blocksRequestsExceedingTheRateLimitWith429(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/limited'));
        $second = $this->process($this->request('GET', 'https://example.com/api/example/limited'));

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(429, $second->getStatusCode());
        self::assertNotSame('', $second->getHeaderLine('Retry-After'));

        $body = (string) $second->getBody();
        self::assertJsonPath($body, 'type', 'about:blank');
        self::assertJsonPath($body, 'title', 'Too Many Requests');
        self::assertJsonPath($body, 'status', 429);
        self::assertJsonPath($body, 'retryAfter', (int) $second->getHeaderLine('Retry-After'));
    }

    #[Test]
    public function includesRateLimitHeadersOnTheContainerWiredDispatcher(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/limited'));

        self::assertSame('1', $response->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame('0', $response->getHeaderLine('X-RateLimit-Remaining'));
    }

    #[Test]
    public function reportsACacheMissThenHitViaTheStatusHeader(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/cached'));
        $second = $this->process($this->request('GET', 'https://example.com/api/example/cached'));

        self::assertSame('MISS', $first->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $second->getHeaderLine('X-TYPO3-API-Cache'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function clientCacheControlDirectives(): iterable
    {
        yield 'no-cache' => ['no-cache'];
        yield 'no-store' => ['no-store'];
    }

    #[Test]
    #[DataProvider('clientCacheControlDirectives')]
    public function aClientCacheControlHeaderDoesNotSkipTheCacheRead(string $cacheControl): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/cached'));
        $second = $this->process(
            $this->request('GET', 'https://example.com/api/example/cached')->withHeader('Cache-Control', $cacheControl),
        );

        self::assertSame('HIT', $second->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame((string) $first->getBody(), (string) $second->getBody());
    }

    #[Test]
    #[DataProvider('clientCacheControlDirectives')]
    public function aClientCacheControlHeaderDoesNotSkipTheCacheWrite(string $cacheControl): void
    {
        $first = $this->process(
            $this->request('GET', 'https://example.com/api/example/cached')->withHeader('Cache-Control', $cacheControl),
        );
        $second = $this->process(
            $this->request('GET', 'https://example.com/api/example/cached')->withHeader('Cache-Control', $cacheControl),
        );

        self::assertSame('MISS', $first->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $second->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function aSuccessfulWriteRouteFlushesTheCachedGetResponse(): void
    {
        $this->process($this->request('GET', 'https://example.com/api/example/cached'));
        $cached = $this->process($this->request('GET', 'https://example.com/api/example/cached'));
        $write = $this->process($this->request('POST', 'https://example.com/api/example/invalidate'));
        $after = $this->process($this->request('GET', 'https://example.com/api/example/cached'));

        self::assertSame('HIT', $cached->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame(200, $write->getStatusCode());
        self::assertSame('MISS', $after->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function storesAResponseUnderTheTagItsPathPlaceholderResolvesTo(): void
    {
        $this->process($this->request('GET', 'https://example.com/api/example/record/5'));
        $this->process($this->request('GET', 'https://example.com/api/example/record/6'));

        $this->get(ResponseCacheManager::class)->flushByTags(['tx_routingtest_domain_model_item_5']);

        self::assertSame('MISS', $this->process($this->request('GET', 'https://example.com/api/example/record/5'))->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $this->process($this->request('GET', 'https://example.com/api/example/record/6'))->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function aWriteRouteFlushesOnlyTheRecordItsPathMatched(): void
    {
        $this->process($this->request('GET', 'https://example.com/api/example/record/5'));
        $this->process($this->request('GET', 'https://example.com/api/example/record/6'));

        $write = $this->process($this->request('POST', 'https://example.com/api/example/record/5'));

        self::assertSame(200, $write->getStatusCode());
        self::assertSame('MISS', $this->process($this->request('GET', 'https://example.com/api/example/record/5'))->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $this->process($this->request('GET', 'https://example.com/api/example/record/6'))->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function storesAnUnsafePathValueUnderItsHashedTag(): void
    {
        $this->process($this->request('GET', 'https://example.com/api/example/record/a.b'));

        $this->get(ResponseCacheManager::class)->flushByTags(['tx_routingtest_domain_model_item_h'.substr(hash('sha256', 'a.b'), 0, 16)]);

        self::assertSame('MISS', $this->process($this->request('GET', 'https://example.com/api/example/record/a.b'))->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function aWriteRouteFlushesTheHashedTagAnUnsafePathValueWasStoredUnder(): void
    {
        $this->process($this->request('GET', 'https://example.com/api/example/record/a.b'));
        $this->process($this->request('GET', 'https://example.com/api/example/record/a-b'));

        $this->process($this->request('POST', 'https://example.com/api/example/record/a.b'));

        self::assertSame('MISS', $this->process($this->request('GET', 'https://example.com/api/example/record/a.b'))->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $this->process($this->request('GET', 'https://example.com/api/example/record/a-b'))->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function aRejectedWriteRouteLeavesTheCachedGetResponse(): void
    {
        $this->process($this->request('GET', 'https://example.com/api/example/cached'));
        $write = $this->process($this->request('POST', 'https://example.com/api/example/invalidate-rejected'));
        $after = $this->process($this->request('GET', 'https://example.com/api/example/cached'));

        self::assertSame(422, $write->getStatusCode());
        self::assertSame('HIT', $after->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function headSharesTheCacheEntryAGetRequestWrote(): void
    {
        $get = $this->process($this->request('GET', 'https://example.com/api/example/cached'));
        $head = $this->process($this->request('HEAD', 'https://example.com/api/example/cached'));

        self::assertSame('MISS', $get->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $head->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function headWritesTheCacheEntryAFollowingGetThenReads(): void
    {
        $head = $this->process($this->request('HEAD', 'https://example.com/api/example/cached'));
        $get = $this->process($this->request('GET', 'https://example.com/api/example/cached'));

        self::assertSame('MISS', $head->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $get->getHeaderLine('X-TYPO3-API-Cache'));
        // The entry HEAD primed serves the subsequent GET's full body, not an empty one.
        self::assertNotSame('', (string) $get->getBody());
    }

    #[Test]
    public function anUndeclaredQueryParameterSharesTheCacheEntry(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=2&x=1'));
        $undeclared = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=2&x=2'));
        $otherPage = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=3&x=1'));

        self::assertSame('MISS', $first->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $undeclared->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('MISS', $otherPage->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function valuesTheControllerReceivesIdenticallyShareTheCacheEntry(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=1'));
        $leadingZero = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=01'));
        $manyZeros = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=0001'));
        $missing = $this->process($this->request('GET', 'https://example.com/api/example/cached-page'));
        $empty = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page='));

        self::assertSame('MISS', $first->getHeaderLine('X-TYPO3-API-Cache'));
        foreach ([$leadingZero, $manyZeros, $missing, $empty] as $response) {
            self::assertSame('HIT', $response->getHeaderLine('X-TYPO3-API-Cache'));
            self::assertSame((string) $first->getBody(), (string) $response->getBody());
        }
    }

    #[Test]
    public function anInvalidValueAnswers400AndNeverTouchesTheCache(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=abc'));
        $second = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=abc'));
        $valid = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=1'));

        self::assertSame(400, $first->getStatusCode());
        self::assertSame(400, $second->getStatusCode());
        self::assertSame('MISS', $first->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('MISS', $second->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame(200, $valid->getStatusCode());
        self::assertSame('MISS', $valid->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function anInvalidValueIsNotServedFromAnEntryOfTheValidOnes(): void
    {
        $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=1'));
        $invalid = $this->process($this->request('GET', 'https://example.com/api/example/cached-page?page=abc'));

        self::assertSame(400, $invalid->getStatusCode());
    }

    #[Test]
    public function aRouteTakingTheRequestVariesOnTheFullQuery(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/cached-request?x=1'));
        $other = $this->process($this->request('GET', 'https://example.com/api/example/cached-request?x=2'));
        $repeat = $this->process($this->request('GET', 'https://example.com/api/example/cached-request?x=1'));

        self::assertSame('MISS', $first->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('MISS', $other->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $repeat->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function aRouteWithAnEmptyVaryByServesEveryQueryFromOneEntry(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/cached-unvaried?x=1'));
        $other = $this->process($this->request('GET', 'https://example.com/api/example/cached-unvaried?x=2'));

        self::assertSame('MISS', $first->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $other->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame((string) $first->getBody(), (string) $other->getBody());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pathVariantsOfOneUrl(): iterable
    {
        yield 'trailing slash' => ['https://example.com/api/example/cached', 'https://example.com/api/example/cached/'];
        yield 'leading slashes' => ['https://example.com/api/example/cached', 'https://example.com//api/example/cached'];
        yield 'case' => ['https://example.com/api/example/cached-page', 'https://example.com/API/Example/Cached-Page'];
    }

    #[Test]
    #[DataProvider('pathVariantsOfOneUrl')]
    public function pathVariantsOfOneUrlShareTheCacheEntry(string $url, string $variant): void
    {
        $first = $this->process($this->request('GET', $url));
        $second = $this->process($this->request('GET', $variant));

        self::assertSame('MISS', $first->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $second->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function twoSitesOnOneHostWithDifferentBasePathsDoNotShareTheCacheEntry(): void
    {
        $en = $this->process($this->request('GET', 'https://example.com/en/api/example/cached', 'https://example.com/en/', 'en'));
        $de = $this->process($this->request('GET', 'https://example.com/de/api/example/cached', 'https://example.com/de/', 'de'));

        self::assertSame('MISS', $en->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('MISS', $de->getHeaderLine('X-TYPO3-API-Cache'));
    }

    #[Test]
    public function headResponseHasAnEmptyBodyRegardlessOfCacheState(): void
    {
        $miss = $this->process($this->request('HEAD', 'https://example.com/api/example/cached'));
        $hit = $this->process($this->request('HEAD', 'https://example.com/api/example/cached'));

        self::assertSame('', (string) $miss->getBody());
        self::assertSame('', (string) $hit->getBody());
        self::assertSame('', $miss->getHeaderLine('Content-Length'));
        self::assertSame('', $hit->getHeaderLine('Content-Length'));
    }

    #[Test]
    public function headWithMatchingIfNoneMatchYieldsNotModifiedWithNoBody(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/cached'));
        $etag = $first->getHeaderLine('ETag');

        $second = $this->process(
            $this->request('HEAD', 'https://example.com/api/example/cached')->withHeader('If-None-Match', $etag),
        );

        self::assertSame(304, $second->getStatusCode());
        self::assertSame($etag, $second->getHeaderLine('ETag'));
        self::assertSame('', (string) $second->getBody());
    }

    #[Test]
    public function headOnARouteNotDeclaringGetStillYieldsMethodNotAllowedWithAllowHeader(): void
    {
        $response = $this->process($this->request('HEAD', 'https://example.com/api/example/submit'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('POST', $response->getHeaderLine('Allow'));
        self::assertSame('', (string) $response->getBody());
    }

    #[Test]
    public function headResponseCarriesTheSameCorrelationAndRateLimitHeadersAsGet(): void
    {
        $response = $this->process($this->request('HEAD', 'https://example.com/api/example/limited'));

        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $response->getHeaderLine('X-Request-ID'));
        self::assertSame('1', $response->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame('0', $response->getHeaderLine('X-RateLimit-Remaining'));
    }

    #[Test]
    public function headResponseCarriesTheSameCorsHeaderAsGet(): void
    {
        $response = $this->process(
            $this->request('HEAD', 'https://example.com/api/example/cors-override')
                ->withHeader('Origin', 'https://partner.example.org'),
        );

        self::assertSame('https://partner.example.org', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function stampsACorrelationIdOnEveryResponse(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/count'));

        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $response->getHeaderLine('X-Request-ID'));
    }

    #[Test]
    public function matchesRouteWhenSchemeAndHostAreSatisfied(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/restricted'));

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function redirectsToTheDeclaredSchemeWhenOnlyTheSchemeIsWrong(): void
    {
        $response = $this->process($this->request('GET', 'http://example.com/api/example/restricted?foo=bar'));

        self::assertSame(308, $response->getStatusCode());
        self::assertSame('https://example.com/api/example/restricted?foo=bar', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function keepsTheSiteBaseInTheSchemeRedirectLocation(): void
    {
        $response = $this->process($this->request('GET', 'http://example.com/sub/api/example/restricted', 'https://example.com/sub/'));

        self::assertSame(308, $response->getStatusCode());
        self::assertSame('https://example.com/sub/api/example/restricted', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function dispatchesBearerProtectedRouteWithAMatchingToken(): void
    {
        $this->setEnvVar('ROUTING_TEST_TOKEN', 'super-secret');

        $request = $this->request('GET', 'https://example.com/api/example/secure')
            ->withHeader('Authorization', 'Bearer super-secret');

        $response = $this->process($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"secure":true}', (string) $response->getBody());
    }

    #[Test]
    public function rejectsBearerProtectedRouteWithAWrongToken(): void
    {
        $this->setEnvVar('ROUTING_TEST_TOKEN', 'super-secret');

        $request = $this->request('GET', 'https://example.com/api/example/secure')
            ->withHeader('Authorization', 'Bearer nope');

        $response = $this->process($request);

        self::assertSame(401, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Unauthorized","status":401}', (string) $response->getBody());
    }

    #[Test]
    public function failsClosedWhenTheBearerTokenEnvVariableIsNotSet(): void
    {
        // No ROUTING_TEST_TOKEN in the environment — the route must be unreachable, not open.
        $request = $this->request('GET', 'https://example.com/api/example/secure')
            ->withHeader('Authorization', 'Bearer anything');

        self::assertSame(401, $this->process($request)->getStatusCode());
    }

    #[Test]
    public function rejectsAnUnauthenticatedMalformedBodyWith401BeforeReadingIt(): void
    {
        $this->setEnvVar('ROUTING_TEST_TOKEN', 'super-secret');

        $response = $this->process($this->jsonRequest('POST', 'https://example.com/api/example/secure-json', '{"title":'));

        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function rejectsAnUnauthenticatedRequestMissingARequiredParameterWith401(): void
    {
        $this->setEnvVar('ROUTING_TEST_TOKEN', 'super-secret');

        $response = $this->process($this->jsonRequest('POST', 'https://example.com/api/example/secure-json', '{}'));

        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function validatesTheBodyOfAnAuthenticatedRequest(): void
    {
        $this->setEnvVar('ROUTING_TEST_TOKEN', 'super-secret');

        $response = $this->process(
            $this->jsonRequest('POST', 'https://example.com/api/example/secure-json', '{"title":')
                ->withHeader('Authorization', 'Bearer super-secret'),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertJsonPath((string) $response->getBody(), 'detail', 'Malformed JSON request body');
    }

    #[Test]
    public function aBadBodyOnARateLimitedRouteConsumesATokenAndCarriesTheQuotaHeaders(): void
    {
        $bad = $this->process($this->jsonRequest('POST', 'https://example.com/api/example/limited-json', '{"title":'));
        $next = $this->process($this->jsonRequest('POST', 'https://example.com/api/example/limited-json', '{"title":"hello"}'));

        self::assertSame(400, $bad->getStatusCode());
        self::assertSame('1', $bad->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame('0', $bad->getHeaderLine('X-RateLimit-Remaining'));
        self::assertSame(429, $next->getStatusCode());
    }

    #[Test]
    public function rejectsAStateChangingRequestWithoutARequestToken(): void
    {
        $response = $this->process($this->request('POST', 'https://example.com/api/example/token'));

        self::assertSame(403, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Forbidden","status":403}', (string) $response->getBody());
    }

    #[Test]
    public function rejectsALowercaseStateChangingRequestWithoutARequestToken(): void
    {
        $response = $this->process($this->request('post', 'https://example.com/api/example/token'));

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function dispatchesAStateChangingRequestWithAMatchingRequestToken(): void
    {
        // Simulate what the core RequestTokenMiddleware does: provide the decoded token in the SecurityAspect.
        SecurityAspect::provideIn($this->get(Context::class))
            ->setReceivedRequestToken(RequestToken::create('routing/example-token'));

        $response = $this->process($this->request('POST', 'https://example.com/api/example/token'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"ok":true}', (string) $response->getBody());
    }

    #[Test]
    public function bindsJsonBodyToTypedArgumentsOnPost(): void
    {
        $response = $this->process($this->jsonRequest('POST', 'https://example.com/api/example/json', '{"title":"hello","priority":5}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"title":"hello","priority":5}', (string) $response->getBody());
    }

    #[Test]
    public function bindsJsonBodyToTypedArgumentsOnPut(): void
    {
        $response = $this->process($this->jsonRequest('PUT', 'https://example.com/api/example/json', '{"title":"updated"}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"title":"updated","priority":0}', (string) $response->getBody());
    }

    #[Test]
    public function returnsBadRequestWhenJsonBodyMissesARequiredParameter(): void
    {
        $response = $this->process($this->jsonRequest('POST', 'https://example.com/api/example/json', '{"priority":5}'));

        self::assertSame(400, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Bad Request","status":400,"detail":"Missing required parameter: title"}', (string) $response->getBody());
    }

    #[Test]
    public function returnsBadRequestNamingTheBodyAsTheCauseForMalformedJson(): void
    {
        $response = $this->process($this->jsonRequest('POST', 'https://example.com/api/example/json', '{"title":'));

        self::assertSame(400, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Bad Request","status":400,"detail":"Malformed JSON request body"}', (string) $response->getBody());
    }

    #[Test]
    public function returnsBadRequestWhenTheJsonBodyDecodesToAScalar(): void
    {
        $response = $this->process($this->jsonRequest('POST', 'https://example.com/api/example/json', '"just a string"'));

        self::assertSame(400, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Bad Request","status":400,"detail":"JSON request body must be a JSON object"}', (string) $response->getBody());
    }

    #[Test]
    public function returnsUnsupportedMediaTypeForANonEmptyBodyUnderAnUnreadableContentType(): void
    {
        $response = $this->process(
            $this->rawBodyRequest('POST', 'https://example.com/api/example/json', 'title=hello', 'text/plain'),
        );

        self::assertSame(415, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Accept-Post'));
        self::assertJsonStringEqualsJsonString('{"type":"about:blank","title":"Unsupported Media Type","status":415,"detail":"Unsupported request body content type"}', (string) $response->getBody());
    }

    #[Test]
    public function acceptsAFormEncodedBodyOnABodyBindingRoute(): void
    {
        $response = $this->process(
            $this->rawBodyRequest('POST', 'https://example.com/api/example/json', 'title=hello&priority=5', 'application/x-www-form-urlencoded')
                ->withParsedBody(['title' => 'hello', 'priority' => '5']),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"title":"hello","priority":5}', (string) $response->getBody());
    }

    #[Test]
    public function isUnaffectedByTheContentTypeWhenTheRouteBindsNoBodyArguments(): void
    {
        $response = $this->process(
            $this->rawBodyRequest('GET', 'https://example.com/api/example/count', 'irrelevant', 'text/plain'),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function succeedsWithAnEmptyBodyWhenEveryBodyArgumentIsOptional(): void
    {
        $response = $this->process($this->jsonRequest('POST', 'https://example.com/api/example/optional-json', ''));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"priority":0}', (string) $response->getBody());
    }

    #[Test]
    public function attachesAnETagToCachedGetResponses(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/cached'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('"'.hash('sha256', (string) $response->getBody()).'"', $response->getHeaderLine('ETag'));
    }

    #[Test]
    public function answersConditionalGetWithNotModified(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/cached'));
        $etag = $first->getHeaderLine('ETag');

        $second = $this->process(
            $this->request('GET', 'https://example.com/api/example/cached')->withHeader('If-None-Match', $etag),
        );

        self::assertSame(304, $second->getStatusCode());
        self::assertSame($etag, $second->getHeaderLine('ETag'));
        self::assertSame('', (string) $second->getBody());
    }

    #[Test]
    public function stampsDeprecationHeadersOnASuccessResponseAndACacheHit(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/deprecated'));
        $second = $this->process($this->request('GET', 'https://example.com/api/example/deprecated'));

        self::assertSame('MISS', $first->getHeaderLine('X-TYPO3-API-Cache'));
        self::assertSame('HIT', $second->getHeaderLine('X-TYPO3-API-Cache'));

        foreach ([$first, $second] as $response) {
            self::assertMatchesRegularExpression('/^@\d+$/', $response->getHeaderLine('Deprecation'));
            self::assertMatchesRegularExpression('/^\w{3}, \d{2} \w{3} \d{4} \d{2}:\d{2}:\d{2} GMT$/', $response->getHeaderLine('Sunset'));
            self::assertStringContainsString('rel="successor-version"', $response->getHeaderLine('Link'));
            self::assertStringContainsString('rel="deprecation"', $response->getHeaderLine('Link'));
        }
    }

    #[Test]
    public function pointsTheSuccessorLinkAtTheSamePlaceholderValue(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/old-item/7'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('</api/example/item/7>; rel="successor-version"', $response->getHeaderLine('Link'));
    }

    #[Test]
    public function stampsDeprecationHeadersOnAConditionalNotModifiedResponse(): void
    {
        $first = $this->process($this->request('GET', 'https://example.com/api/example/deprecated'));
        $etag = $first->getHeaderLine('ETag');

        $notModified = $this->process(
            $this->request('GET', 'https://example.com/api/example/deprecated')->withHeader('If-None-Match', $etag),
        );

        self::assertSame(304, $notModified->getStatusCode());
        self::assertMatchesRegularExpression('/^@\d+$/', $notModified->getHeaderLine('Deprecation'));
    }

    #[Test]
    public function stampsDeprecationHeadersOnABadRequestResponse(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/deprecated-search'));

        self::assertSame(400, $response->getStatusCode());
        self::assertMatchesRegularExpression('/^@\d+$/', $response->getHeaderLine('Deprecation'));
        // No sunset/successor/documentation was declared for this route.
        self::assertSame('', $response->getHeaderLine('Sunset'));
        self::assertSame('', $response->getHeaderLine('Link'));
    }

    #[Test]
    public function omitsDeprecationHeadersForARouteWithoutTheAttribute(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/count'));

        self::assertSame('', $response->getHeaderLine('Deprecation'));
        self::assertSame('', $response->getHeaderLine('Sunset'));
        self::assertSame('', $response->getHeaderLine('Link'));
    }

    #[Test]
    public function matchesANonAsciiRouteViaThePercentEncodedRequestPath(): void
    {
        // TYPO3's Uri never decodes the path; a real client sends exactly this over the wire.
        $response = $this->process($this->request('GET', 'https://example.com/api/example/%C3%BCber-uns'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"ok":true}', (string) $response->getBody());
    }

    #[Test]
    public function enforcesAUnicodeAwareRequirementOnAPathPlaceholder(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/tags/%C3%BCber'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"name":"über"}', (string) $response->getBody());
    }

    #[Test]
    public function enforcesAGraphemeClusterRequirementOnAPathPlaceholder(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/graphemes/%C3%BCber'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"cluster":"über"}', (string) $response->getBody());
    }

    /**
     * No prefix is claimed exclusively here (the default), so a path violating the placeholder's own
     * requirement stays the page router's business, same as any other unmatched path — see the note on
     * fallsThroughForUnknownPathWhenNothingIsClaimedExclusively().
     */
    #[Test]
    public function fallsThroughForASegmentViolatingTheUnicodeAwareRequirement(): void
    {
        $sentinel = new Response('php://temp', 418);

        $response = $this->process($this->request('GET', 'https://example.com/api/example/tags/123'), $sentinel);

        self::assertSame($sentinel, $response);
    }

    #[Test]
    public function generatesReachableUrlIncludingSiteBase(): void
    {
        $generator = $this->get(RouteUrlGenerator::class);
        $request = $this->request('GET', 'https://example.com/sub/', 'https://example.com/sub/');

        self::assertSame('/sub/api/example/count', $generator->generate($request, 'example_count'));
    }

    #[Test]
    public function generatesTheSameUrlThroughARouteAlias(): void
    {
        $generator = $this->get(RouteUrlGenerator::class);
        $request = $this->request('GET', 'https://example.com/', 'https://example.com/');

        self::assertSame('/api/example/count', $generator->generate($request, 'example_count_legacy'));
    }

    #[Test]
    public function matchesShorterPathForTrailingPlaceholderWithDefault(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/blog'));

        self::assertSame(200, $response->getStatusCode());
        // The controller receives the default, type-cast to int.
        self::assertJsonStringEqualsJsonString('{"page":1}', (string) $response->getBody());
    }

    #[Test]
    public function explicitSegmentOverridesTheRouteDefault(): void
    {
        $response = $this->process($this->request('GET', 'https://example.com/api/example/blog/5'));

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"page":5}', (string) $response->getBody());
    }

    #[Test]
    public function generatesUrlOmittingTrailingSegmentThatEqualsItsDefault(): void
    {
        $generator = $this->get(RouteUrlGenerator::class);
        $request = $this->request('GET', 'https://example.com/');

        // Omitted / equal to the default → shorter URL; a differing value keeps the segment.
        self::assertSame('/api/example/blog', $generator->generate($request, 'example_blog'));
        self::assertSame('/api/example/blog/5', $generator->generate($request, 'example_blog', ['page' => 5]));
    }

    private function process(ServerRequestInterface $request, ?ResponseInterface $fallThrough = null): ResponseInterface
    {
        $dispatcher = $this->get(RouteDispatcher::class);

        return $dispatcher->process($request, $this->handler($fallThrough ?? new Response('php://temp', 200)));
    }

    private function request(string $method, string $url, string $base = 'https://example.com/', string $siteIdentifier = 'main'): ServerRequest
    {
        $site = new Site($siteIdentifier, 1, [
            'base' => $base,
            'languages' => [
                [
                    'languageId' => 0,
                    'title' => 'English',
                    'locale' => 'en_US.UTF-8',
                    'base' => $base,
                ],
            ],
        ]);

        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

        return (new RequestBuilder($method, $url))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage())
            ->withQueryParams($query) // @phpstan-ignore argument.type (a plain array literal of strings, the builder only types the keys as string)
            ->build();
    }

    private function jsonRequest(string $method, string $url, string $body): ServerRequest
    {
        return $this->rawBodyRequest($method, $url, $body, 'application/json');
    }

    private function rawBodyRequest(string $method, string $url, string $body, string $contentType): ServerRequest
    {
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($body);
        $stream->rewind();

        return $this->request($method, $url)
            ->withBody($stream)
            ->withHeader('Content-Type', $contentType);
    }

    private function handler(ResponseInterface $response): RequestHandlerInterface
    {
        return new class($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }
}
