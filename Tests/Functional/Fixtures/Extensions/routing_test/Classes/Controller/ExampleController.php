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

namespace KonradMichalik\RoutingTest\Controller;

use KonradMichalik\RoutingTest\Domain\Model\Item;
use KonradMichalik\RoutingTest\Dto\ItemDto;
use KonradMichalik\RoutingTest\Enum\Status;
use KonradMichalik\Typo3Routing\Attribute\{Authenticate, Cache, Cors, DeprecatedRoute, InvalidatesCache, Param, RateLimit, RequireRequestToken, Returns, Route};
use KonradMichalik\Typo3Routing\Authentication\BearerTokenAuthenticator;
use KonradMichalik\Typo3Routing\Http\HttpProblemException;
use KonradMichalik\Typo3Routing\Routing\RouteControllerInterface;
use Psr\Http\Message\{ServerRequestInterface, UploadedFileInterface};
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * ExampleController.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class ExampleController implements RouteControllerInterface
{
    #[Route(path: '/api/example/count', name: 'example_count', aliases: ['example_count_legacy'])]
    public function count(): JsonResponse
    {
        return new JsonResponse(['count' => 3]);
    }

    #[Route(path: '/api/example/secure', name: 'example_secure')]
    #[Authenticate(BearerTokenAuthenticator::class, options: ['envName' => 'ROUTING_TEST_TOKEN'])]
    public function secure(): JsonResponse
    {
        // Reachable only with a valid "Authorization: Bearer <token>" matching the env variable.
        return new JsonResponse(['secure' => true]);
    }

    #[Route(path: '/api/example/token', methods: ['POST'], name: 'example_token')]
    #[RequireRequestToken(scope: 'routing/example-token')]
    public function token(): JsonResponse
    {
        // Reachable only with a valid request token of the matching scope.
        return new JsonResponse(['ok' => true]);
    }

    #[Route(path: '/api/example/limited', name: 'example_limited')]
    #[RateLimit(limit: 1, interval: '1 minute', policy: 'sliding_window')]
    public function limited(): JsonResponse
    {
        return new JsonResponse(['limited' => true]);
    }

    #[Route(path: '/api/example/secure-json', methods: ['POST'], name: 'example_secure_json', requirements: ['title' => '\w+'])]
    #[Authenticate(BearerTokenAuthenticator::class, options: ['envName' => 'ROUTING_TEST_TOKEN'])]
    public function secureJson(string $title): JsonResponse
    {
        return new JsonResponse(['title' => $title]);
    }

    #[Route(path: '/api/example/limited-json', methods: ['POST'], name: 'example_limited_json')]
    #[RateLimit(limit: 1, interval: '1 minute', policy: 'sliding_window')]
    public function limitedJson(string $title): JsonResponse
    {
        return new JsonResponse(['title' => $title]);
    }

    #[Route(path: '/api/example/submit', methods: ['POST'], name: 'example_submit')]
    public function submit(ServerRequestInterface $request): JsonResponse
    {
        // The request itself stays injectable for handlers that need headers, body, attributes, …
        return new JsonResponse(['submitted' => true, 'method' => $request->getMethod()]);
    }

    #[Route(path: '/api/example/dev', name: 'example_dev', env: 'Development')]
    public function dev(): JsonResponse
    {
        return new JsonResponse(['dev' => true]);
    }

    #[Route(path: '/api/example/item/{id}', name: 'example_item', requirements: ['id' => '\d+'])]
    public function item(int $id): JsonResponse
    {
        // The path placeholder arrives type-cast to int (encoded as a JSON number).
        return new JsonResponse(['id' => $id]);
    }

    #[Route(path: '/api/example/search', name: 'example_search', requirements: ['q' => '\d+'])]
    public function search(int $q): JsonResponse
    {
        // A query parameter, type-cast to int.
        return new JsonResponse(['q' => $q]);
    }

    #[Route(path: '/api/example/deprecated-search', name: 'example_deprecated_search', requirements: ['q' => '\d+'])]
    #[DeprecatedRoute(since: '2026-01-01')]
    public function deprecatedSearch(int $q): JsonResponse
    {
        // Deprecated without a cache: proves the headers ride on a plain 400 too.
        return new JsonResponse(['q' => $q]);
    }

    #[Route(path: '/api/example/range', name: 'example_range')]
    public function range(int $from, int $to = 10, ?string $label = null): JsonResponse
    {
        // Mixed sources with defaults: required + optional query parameters.
        return new JsonResponse(['from' => $from, 'to' => $to, 'label' => $label]);
    }

    #[Route(path: '/api/example/blog/{page}', name: 'example_blog', requirements: ['page' => '\d+'], defaults: ['page' => 1])]
    public function blog(int $page): JsonResponse
    {
        // A trailing placeholder with a default: /api/example/blog resolves page=1, /blog/5 resolves 5.
        return new JsonResponse(['page' => $page]);
    }

    #[Route(path: '/api/example/sorted', name: 'example_sorted', requirements: ['sort' => 'asc|desc'], defaults: ['sort' => 'asc'])]
    public function sorted(ServerRequestInterface $request): JsonResponse
    {
        // A default for a name that is no placeholder: a request attribute, while ?sort= is still checked.
        return new JsonResponse(['attribute' => $request->getAttributes()['sort'] ?? null, 'query' => $request->getQueryParams()['sort'] ?? null]);
    }

    #[Route(path: '/api/example/status/{status}', name: 'example_status')]
    public function status(Status $status): JsonResponse
    {
        // A backed enum resolved from a path placeholder.
        return new JsonResponse(['status' => $status->value]);
    }

    #[Route(path: '/api/example/entity/{item}', name: 'example_entity')]
    public function entity(Item $item): JsonResponse
    {
        // A path placeholder resolved directly to the hydrated Extbase domain object.
        return new JsonResponse(['id' => $item->getUid(), 'title' => $item->getTitle()]);
    }

    #[Route(path: '/api/example/tags', name: 'example_tags')]
    public function tags(string ...$tags): JsonResponse
    {
        // Variadic: ?tags[]=a&tags[]=b expands to ('a', 'b').
        return new JsonResponse(['tags' => $tags]);
    }

    #[Route(path: '/api/example/aliased', name: 'example_aliased')]
    public function aliased(#[Param(name: 'q')] string $term): JsonResponse
    {
        // #[Param] reads the query key "q" into a differently named parameter.
        return new JsonResponse(['term' => $term]);
    }

    #[Route(path: '/api/example/paged', name: 'example_paged')]
    public function paged(#[Param(min: 1, max: 100)] int $limit = 20, #[Param(name: 'q', maxLength: 5)] string $term = ''): JsonResponse
    {
        return new JsonResponse(['limit' => $limit, 'q' => $term]);
    }

    #[Route(path: '/api/example/cached', name: 'example_cached')]
    #[Cache(lifetime: 3600, tags: ['pages'])]
    public function cached(): JsonResponse
    {
        // A fresh token each call — identical across requests proves a cache hit.
        return new JsonResponse(['token' => bin2hex(random_bytes(8))]);
    }

    #[Route(path: '/api/example/cached-page', name: 'example_cached_page', caseInsensitive: true)]
    #[Cache(lifetime: 3600, tags: ['pages'])]
    public function cachedPage(int $page = 1): JsonResponse
    {
        return new JsonResponse(['page' => $page, 'token' => bin2hex(random_bytes(8))]);
    }

    #[Route(path: '/api/example/cached-request', name: 'example_cached_request')]
    #[Cache(lifetime: 3600, tags: ['pages'])]
    public function cachedRequest(ServerRequestInterface $request): JsonResponse
    {
        return new JsonResponse(['query' => $request->getQueryParams(), 'token' => bin2hex(random_bytes(8))]);
    }

    #[Route(path: '/api/example/cached-unvaried', name: 'example_cached_unvaried')]
    #[Cache(lifetime: 3600, tags: ['pages'], varyBy: [])]
    public function cachedUnvaried(ServerRequestInterface $request): JsonResponse
    {
        return new JsonResponse(['token' => bin2hex(random_bytes(8))]);
    }

    #[Route(path: '/api/example/invalidate', methods: ['POST'], name: 'example_invalidate')]
    #[InvalidatesCache(tags: ['pages'])]
    public function invalidate(): JsonResponse
    {
        // Stands in for a write through Extbase or the QueryBuilder, which never reaches the DataHandler hook.
        return new JsonResponse(['invalidated' => true]);
    }

    #[Route(path: '/api/example/record/{id}', methods: ['GET'], name: 'example_record')]
    #[Cache(lifetime: 3600, tags: ['tx_routingtest_domain_model_item_{id}'])]
    public function record(string $id): JsonResponse
    {
        return new JsonResponse(['id' => $id, 'token' => bin2hex(random_bytes(8))]);
    }

    #[Route(path: '/api/example/record/{id}', methods: ['POST'], name: 'example_record_update')]
    #[InvalidatesCache(tags: ['tx_routingtest_domain_model_item_{id}'])]
    public function updateRecord(string $id): JsonResponse
    {
        return new JsonResponse(['updated' => $id]);
    }

    #[Route(path: '/api/example/invalidate-rejected', methods: ['POST'], name: 'example_invalidate_rejected')]
    #[InvalidatesCache(tags: ['pages'])]
    public function invalidateRejected(): never
    {
        throw new HttpProblemException(422, 'Validation failed');
    }

    #[Route(path: '/api/example/old-item/{id}', name: 'example_old_item', requirements: ['id' => '\d+'])]
    #[DeprecatedRoute(since: '2026-01-01', successor: 'example_item')]
    public function oldItem(int $id): JsonResponse
    {
        return new JsonResponse(['id' => $id]);
    }

    #[Route(path: '/api/example/deprecated', name: 'example_deprecated')]
    #[Cache(lifetime: 3600, tags: ['pages'])]
    #[DeprecatedRoute(since: '2026-01-01', sunset: '2026-12-31', successor: 'example_count', documentation: 'https://example.com/migrate')]
    public function deprecated(): JsonResponse
    {
        return new JsonResponse(['token' => bin2hex(random_bytes(8))]);
    }

    #[Route(path: '/api/example/json', methods: ['POST', 'PUT'], name: 'example_json')]
    public function json(string $title, int $priority = 0): JsonResponse
    {
        // Typed arguments resolved from an application/json body (POST and PUT alike).
        return new JsonResponse(['title' => $title, 'priority' => $priority]);
    }

    #[Route(path: '/api/example/optional-json', methods: ['POST'], name: 'example_optional_json')]
    public function optionalJson(int $priority = 0): JsonResponse
    {
        // Every body argument is optional: an absent or empty body must still succeed.
        return new JsonResponse(['priority' => $priority]);
    }

    #[Route(path: '/api/example/upload', methods: ['POST'], name: 'example_upload')]
    public function upload(UploadedFileInterface $file, string $title, ?UploadedFileInterface $thumb = null): JsonResponse
    {
        return new JsonResponse([
            'file' => $file->getClientFilename(),
            'content' => (string) $file->getStream(),
            'title' => $title,
            'thumb' => $thumb?->getClientFilename(),
        ]);
    }

    #[Route(path: '/api/example/restricted', name: 'example_restricted', schemes: ['https'], host: 'example.com')]
    public function restricted(): JsonResponse
    {
        return new JsonResponse(['restricted' => true]);
    }

    #[Route(path: '/api/example/problem', name: 'example_problem')]
    public function problem(): never
    {
        // A controller-thrown problem: mapped to a 409 application/problem+json response.
        throw new HttpProblemException(409, 'Item already processed');
    }

    #[Route(path: '/api/example/cors-override', name: 'example_cors_override')]
    #[Cors(allowedOrigins: ['https://partner.example.org'])]
    public function corsOverride(): JsonResponse
    {
        // #[Cors] applies even when no global CORS configuration is set for this test instance.
        return new JsonResponse(['ok' => true]);
    }

    #[Route(path: '/api/example/canonical', name: 'example_canonical', canonical: true)]
    public function canonical(): JsonResponse
    {
        return new JsonResponse(['canonical' => true]);
    }

    #[Route(path: '/api/example/canonical-item/{id}', name: 'example_canonical_item', requirements: ['id' => '\d+'], canonical: true)]
    public function canonicalItem(int $id): JsonResponse
    {
        return new JsonResponse(['id' => $id]);
    }

    #[Route(path: '/api/example/scoped-site', name: 'example_scoped_site', sites: ['main'])]
    public function scopedSite(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    #[Route(path: '/api/example/scoped-site-other', name: 'example_scoped_site_other', sites: ['other-site'])]
    public function scopedSiteOther(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    #[Route(path: '/api/example/scoped-language', name: 'example_scoped_language', languages: [0])]
    public function scopedLanguage(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    #[Route(path: '/api/example/scoped-language-other', name: 'example_scoped_language_other', languages: [1])]
    public function scopedLanguageOther(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    #[Route(path: '/api/example/shared-env', name: 'example_shared_env_read', methods: ['GET'])]
    public function sharedEnvRead(): JsonResponse
    {
        return new JsonResponse(['read' => true]);
    }

    #[Route(path: '/api/example/shared-env', name: 'example_shared_env_write', methods: ['POST'], env: 'Development')]
    public function sharedEnvWrite(): JsonResponse
    {
        return new JsonResponse(['written' => true]);
    }

    #[Route(path: '/api/example/item-dto/{id}', name: 'example_item_dto', requirements: ['id' => '\d+'])]
    #[Returns(ItemDto::class)]
    #[Returns(status: 404, description: 'Item not found')]
    public function itemDto(int $id): JsonResponse
    {
        return new JsonResponse(['id' => $id, 'title' => 'Example']);
    }

    #[Route(path: '/api/example/über-uns', name: 'example_umlaut')]
    public function umlaut(): JsonResponse
    {
        // A non-ASCII literal path: compiles with the derived "utf8" option and answers the
        // percent-encoded request path a real client sends.
        return new JsonResponse(['ok' => true]);
    }

    #[Route(path: '/api/example/tags/{name}', name: 'example_unicode_tag', requirements: ['name' => '\p{L}+'])]
    public function unicodeTag(string $name): JsonResponse
    {
        // A Unicode-aware requirement on an otherwise ASCII path.
        return new JsonResponse(['name' => $name]);
    }

    #[Route(path: '/api/example/graphemes/{cluster}', name: 'example_grapheme_cluster', requirements: ['cluster' => '\X+'])]
    public function graphemeCluster(string $cluster): JsonResponse
    {
        // \X (extended grapheme cluster) is another construct that needs the derived "utf8" option.
        return new JsonResponse(['cluster' => $cluster]);
    }

    #[Route(path: '/api/example/renamed', name: 'example_renamed', legacyPaths: ['/api/example/old-name'])]
    public function renamed(): JsonResponse
    {
        return new JsonResponse(['renamed' => true]);
    }

    #[Route(path: '/api/example/aliased-legacy', name: 'example_aliased_legacy', legacyPaths: ['/api/example/old-aliased'], legacyAlias: true)]
    public function aliasedLegacy(): JsonResponse
    {
        return new JsonResponse(['aliased' => true]);
    }
}
