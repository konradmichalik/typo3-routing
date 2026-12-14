[Docs](../README.md) › [Usage](../usage.md) › Migrating an existing endpoint

# Migrating an existing endpoint

Most projects already answer API requests through a PSR-15 middleware, an `eID` script or a `typeNum` page. This guide moves each of them to a `#[Route]`, using a course search that returns JSON as the example.

- [Which starting point fits](#which-starting-point-fits)
- [From a PSR-15 middleware](#from-a-psr-15-middleware)
- [From an `eID` script](#from-an-eid-script)
- [From a `typeNum` page](#from-a-typenum-page)
- [Checklist after the move](#checklist-after-the-move)

## Which starting point fits

| You have | Moves to a route? |
|----------|-------------------|
| Middleware that guards a path such as `/api/...`, reads the query and returns a `JsonResponse` | Yes. This is the case routes are built for. |
| `eID` script that returns JSON, a file or a fragment | Yes, with a new URL. |
| `typeNum` page that only prints JSON, XML or a download | Yes. |
| `typeNum` page or plugin that needs TypoScript, content elements or the page tree | No. See [When to reach for something else](../background/comparison.md#when-to-reach-for-something-else). |
| Middleware that decorates another extension's response and owns no path | No. A route registers an endpoint, it does not filter foreign responses. |

## From a PSR-15 middleware

<details>
<summary>Before: the PSR-15 middleware</summary>

```php
final class CourseCountMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly CourseRepository $courses) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getUri()->getPath() !== '/api/course-search/count') {
            return $handler->handle($request);
        }
        $query = $request->getQueryParams();
        $categories = $query['category'] ?? [];
        if (!is_array($categories)) {
            $categories = [];
        }

        return new JsonResponse(['count' => $this->courses->count($categories)]);
    }
}
```

```php
// Configuration/RequestMiddlewares.php
return [
    'frontend' => [
        'vendor/site/course-count' => [
            'target' => CourseCountMiddleware::class,
            'after' => ['typo3/cms-frontend/site'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
    ],
];
```

</details>

The path lives in PHP and again in the JavaScript that calls it. Path matching, the query cast and the pass-through for other requests are written by hand in every middleware.

### After

```php
final readonly class CourseSearchController implements RouteControllerInterface
{
    public function __construct(private CourseRepository $courses) {}

    #[Route(path: '/api/course-search/count', name: 'course_search_count')]
    public function count(array $category = []): ResponseInterface
    {
        return new JsonResponse(['count' => $this->courses->count($category)]);
    }
}
```

Delete the middleware class and its `RequestMiddlewares.php` entry, then flush the caches. The controller needs no registration beyond the autoconfiguration already in `Services.yaml`.

Two behaviours differ from the hand-written version:

- A scalar where the signature says `array` answers `400`. The middleware silently fell back to `[]`. See [Typed controller arguments](arguments.md).
- Only `GET` is allowed unless `methods` says otherwise. Other methods answer `405`.

### Caching and access control

A cache built by hand with `CacheManager` becomes an attribute. Tag invalidation works through the DataHandler, so the manual flush listener usually goes away:

```php
#[Route(path: '/api/jobs', name: 'jobs_index')]
#[Cache(lifetime: 86400, tags: ['tx_site_domain_model_job'])]
public function index(): ResponseInterface { /* … */ }
```

A token check inside the middleware becomes `#[Authenticate]`. Routes are public by default, so add it before you delete the old guard. Both are covered in [Caching](caching.md) and [Authentication](authentication.md).

## From an `eID` script

<details>
<summary>Before: the eID script</summary>

```php
// ext_localconf.php
$GLOBALS['TYPO3_CONF_VARS']['FE']['eID_include']['course_suggest'] = CourseSuggestHandler::class . '::process';
```

```php
final class CourseSuggestHandler
{
    public function process(ServerRequestInterface $request): ResponseInterface
    {
        $term = (string)($request->getQueryParams()['term'] ?? '');

        return new JsonResponse(GeneralUtility::makeInstance(CourseRepository::class)->suggest($term));
    }
}
```

</details>

Called as `/?eID=course_suggest&term=yoga`. Dependencies come from `makeInstance()` and input handling is manual.

### After

```php
#[Route(path: '/api/course-suggest', name: 'course_suggest')]
public function suggest(string $term = ''): ResponseInterface
{
    return new JsonResponse($this->courses->suggest($term));
}
```

Remove the `eID_include` line. The new URL is `/api/course-suggest?term=yoga`.

`legacyPaths` matches the request path, and `/?eID=...` is just the root path, so the route cannot redirect the old URL. Update every caller in the same release. If third parties call it, keep the `eID` registered until they have switched. [`routing:uri` and `routing:uris`](url-generation.md) give templates the new path without repeating it.

## From a `typeNum` page

<details>
<summary>Before: the typeNum page</summary>

```typoscript
routing_json = PAGE
routing_json {
    typeNum = 1700
    config {
        disableAllHeaderCode = 1
        additionalHeaders.10.header = Content-Type: application/json
    }
    10 = USER
    10.userFunc = Vendor\Site\Controller\CourseController->listAction
}
```

</details>

Called as `/?type=1700`. The output rides on a page, TypoScript and the rendering chain.

### After

```php
#[Route(path: '/api/courses', name: 'courses_index')]
public function index(): ResponseInterface
{
    return new JsonResponse($this->courses->all());
}
```

Remove the `PAGE` object. The dispatcher runs after `typo3/cms-frontend/site` and before `typo3/cms-frontend/page-resolver`, so a route has the site and language of the request, but no resolved page, no TypoScript and no content elements. If the old output reads any of them, the endpoint stays a page type. Only the output moves: pass what it needs from the page as route arguments.

## Checklist after the move

| Check | Why |
|-------|-----|
| The new route appears in [`routing:debug`](../reference/commands.md#routingdebug) | Confirms discovery. A missing route is usually a missing `RouteControllerInterface`. |
| Every old caller uses the new URL | `legacyPaths` helps only for renamed paths, see [Renaming and deprecating a route](route-lifecycle.md). |
| Protected endpoints carry `#[Authenticate]` | A route is public until it says otherwise. |
| Mistyped paths under the API prefix answer a JSON `404` | Optional, set `exclusivePrefixes` in [Configuration](../configuration.md#exclusive-path-prefixes). |
| The old middleware, `eID_include` line or `PAGE` object is deleted | Otherwise two handlers answer the same URL. |
