[Docs](../README.md) › [Extending](../extending.md) › Invoking a route

# Invoking a route without an HTTP request

Reading metadata is one half of consuming routes; the other is *calling* one for a given set of values, without an inbound request against the route's own path: an MCP server turning routes into callable tools, a job replaying a stored payload, a smoke-test harness. [`RouteInvoker`](../../Classes/Routing/RouteInvoker.php) is the `@api` seam for that, fetched from the container like the registry:

```php
public function __construct(
    private readonly \KonradMichalik\Typo3Routing\Routing\RouteInvoker $invoker,
) {}

// …
$response = $this->invoker->invoke('example_item', ['id' => 42], $request);
```

`invoke(string $routeName, array $input, ServerRequestInterface $request): ResponseInterface`

- **`$routeName`**: a name from `getRoutes()`. An unknown name is a programming error rather than an HTTP condition, so it throws `InvalidArgumentException` instead of answering 404.
- **`$input`**: a flat map of argument values, keyed by the **wire name** the argument is read under: `getArguments()`'s `name`, which `#[Param(name: …)]` may have set to something other than the PHP parameter name. Each value is placed where that argument's `source` expects it (path segment, query parameter, JSON body, or the uploaded files), so all seven sources (`path`, `query`, `body`, `input`, `request`, `variadic`, `upload`) resolve exactly as they would for an inbound request. An `upload` value must be a `Psr\Http\Message\UploadedFileInterface` or `null` (absent); anything else answers `400`. With a file among the inputs, the body fields travel as the parsed body of a `multipart/form-data` request instead of a JSON payload, as they would over HTTP. Keys no argument and no requirement claims are ignored. The eighth source, `host`, is the exception: `RouteInvoker` does not generate URLs for routes whose [`host`](../usage/host-and-scope.md#wildcards-and-multiple-hosts) carries a placeholder, so such routes answer `404` here even when `$input` contains the host value.
- **`$request`**: the calling request. It supplies the context a controller may depend on (`site`, `language`, the authenticated user, the credentials) and is deliberately required: there is no sensible default for *which site* a programmatic invocation happens in. A caller without an inbound request (a CLI process, say) has to build one.

The request the controller finally sees is synthesised from it: the route's first declared method, the route's own URL as the request target, the inputs in query and body, path placeholders additionally exposed as request attributes, the route name under `routing.route`; and always a fresh body stream, so nothing of the calling request's own payload can bleed into a body-sourced argument.

## What it replicates, and what it skips

| Step | Programmatic invocation | Why |
|---|---|---|
| Env filter (`Route::$env`) | enforced → 404 | a route unreachable over HTTP must stay unreachable |
| Site/language scope (`Route::$sites`/`$languages`) | enforced → 404 | mirrors the dispatcher: a route out of scope for the calling request's site/language must stay unreachable |
| Mandatory placeholders, path `requirements` | enforced → 404 | such a path could never have matched, so it must not reach a controller |
| Authentication (`#[Authenticate]`) | enforced → 401, before the input checks | a route's own access rule, independent of transport |
| `fe_group` of a bound entity | enforced → 404 | checked against the `frontend.user` context aspect; without a frontend user the caller counts as an anonymous visitor |
| Query/body `requirements` | enforced → 400 | part of the route's input contract |
| Request token (`#[RequireRequestToken]`) | **skipped** | CSRF protects browser-initiated state changes; no browser is involved, and the calling client's token is not the target route's |
| CORS, including preflight | **skipped** | no browser, no origin to negotiate |
| Rate limiting (`#[RateLimit]`) | **skipped** | HTTP-transport abuse control, not correctness |
| Response cache (`#[Cache]`, ETag, conditional GET) | **skipped** | a transport-level performance mechanism; an invocation always sees fresh output |
| Cache invalidation (`#[InvalidatesCache]`) | enforced after a 2xx or 3xx response | the write happened, so the cached responses it touched are stale whichever transport triggered it |

One consequence is worth spelling out: a violated path requirement and a route invisible in the current context (`env`, `sites`, `languages`) are the cases where the answer *differs* from an HTTP call by design. Over HTTP such a path matches no route, so the middleware declines (unless `exclusivePrefixes` claims it) and the page router takes over. An invocation names the route explicitly and has no page to fall back to, so the answer stands as a 404.

Exception handling is the dispatcher's, so error semantics match a real call to the same route: an unresolvable argument is a 400, a missing entity a 404, a controller-thrown [`HttpProblemException`](../../Classes/Http/HttpProblemException.php) keeps its own status, and every other exception stays untouched for TYPO3's error handling. `Tests/Functional/Routing/RouteInvokerTest.php` pins that agreement route by route.

## The two boundaries this shifts to you

**Credentials.** The synthetic request carries the calling request's headers verbatim, so `#[Authenticate]` is checked against whatever the caller presented: a bearer token reaching your own endpoint is the token checked against the target route's expectation. If those are not meant to be the same secret, the invocation answers 401; it never waves authentication through.

**Abuse control.** Because rate limiting is skipped, a consumer that re-exposes routes over its own transport takes over responsibility for rate limiting and authorisation *there*. `RouteInvoker` is a seam for trusted in-process callers, not a guard against the caller.
