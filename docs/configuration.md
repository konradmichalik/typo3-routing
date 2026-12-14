# Configuration

**Nothing here is required to make routes work.** The performance-critical part, the [path gate](#path-gate), is derived from your `#[Route]` paths at container build time and cannot be configured out of sync with them. Every setting below changes behaviour you may or may not want; the defaults are the behaviour most installations should keep.

All of them live under **Settings → Extension Configuration → typo3_routing**.

| Setting | Default | Documented in |
|---------|---------|---------------|
| `exclusivePrefixes` | *(empty)* | [Exclusive path prefixes](#exclusive-path-prefixes) |
| `trailingSlash` | `1` | [Trailing slashes](#trailing-slashes) |
| `bearerTokenEnvName` | `ROUTING_BEARER_TOKEN` | [Authentication](usage/authentication.md#bearertokenauthenticator) |
| `cors.allowedOrigins` | *(empty)* | [CORS](usage/cors.md#global-configuration) |
| `cors.allowedHeaders` | `Content-Type, Authorization` | [CORS](usage/cors.md#global-configuration) |
| `cors.allowCredentials` | `0` | [CORS](usage/cors.md#global-configuration) |
| `cors.exposeHeaders` | *(empty)* | [CORS](usage/cors.md#global-configuration) |
| `cors.maxAge` | `3600` | [CORS](usage/cors.md#global-configuration) |
| `swaggerUi` | `0` | [OpenAPI export](usage/openapi.md#swagger-ui-development-only) |

- [Before going live](#before-going-live)
- [Path gate](#path-gate)
- [Trailing slashes](#trailing-slashes)
- [Exclusive path prefixes](#exclusive-path-prefixes)
  - [Shaping the 404](#shaping-the-404)
- [Environment-bound routes](#environment-bound-routes)
- [Middleware placement](#middleware-placement)

## Before going live

- **Nothing is cached separately.** Route discovery rides on the DI container cache, so a cache flush is the only publishing step.
- **Unmatched paths fall through to page rendering by default.** If API clients should get a machine-readable `404` for a mistyped endpoint instead of the TYPO3 error page, set [`exclusivePrefixes`](#exclusive-path-prefixes); it is the one setting most API installations end up wanting.
- **Secrets stay out of the configuration.** Only the *name* of the environment variable holding a bearer token is ever stored, never its value. The [deployment notes](usage/authentication.md#deployment-notes-bearer) list the three things that reliably break in the transition to production.

## Path gate

The dispatcher only reaches the matcher for paths that could plausibly belong to a route. That gate is **derived from your `#[Route]` paths at container compile time**: the static leading segment of every path (plus its slashless form where it ends in a slash, so the [trailing-slash tolerance](#trailing-slashes) below can do its work), baked into the compiled container next to the compiled matcher, merged with the [exclusive path prefixes](#exclusive-path-prefixes) below (configured and class-level alike): an exclusively claimed path space must reach the dispatcher even where it holds no route at all. It needs no configuration and cannot drift out of sync with your routes: put an endpoint at `/webhook/stripe` and the gate covers it automatically.

A path outside the gate falls through to normal page rendering. With no routes registered and no exclusive prefix configured, the gate is empty and rejects everything. The gate decision itself takes well under a microsecond; what a page request still pays is constructing the middleware, see [What an unrelated page request costs](background/performance.md#what-an-unrelated-page-request-costs).

> [!NOTE]
> A route whose path starts with a placeholder (e.g. `/{slug}`) has no static prefix, so it opens the gate for every path: the matcher then decides. That is unavoidable and correct: such a route can match anywhere.

Route paths in the `#[Route]` attribute are always written in full.

## Trailing slashes

A route declared as `/api/example` also answers `/api/example/`, and a path declared *with* a trailing slash equally answers the form without one: the same endpoint never needs a second `#[Route]`. Both forms return the response directly; there is no redirect, so API clients never pay a second round trip.

| Setting         | Description                                                                                  | Default |
|-----------------|----------------------------------------------------------------------------------------------|---------|
| `trailingSlash` | Tolerate a trailing slash the route did not declare (and its absence where it did). `0` matches paths strictly as declared. | `1`     |

The tolerance costs nothing in the normal case: the extra match attempt only runs once the exact path has already failed to match.

Two things stay untouched by it:

- **The declared form stays canonical.** Generated URLs ([`{routing:uri()}`, `RouteUrlGenerator`](usage/url-generation.md)) keep exactly the form you wrote, and so do the route exports that report it: [`routing:debug`](reference/commands.md#routingdebug) and the [OpenAPI document](usage/openapi.md).
- **`405` beats the retry.** A path that matches a route under the active `trailingSlash` policy but uses the wrong HTTP method answers `405` with its `Allow` header (listing only routes visible in the current context, see [Environment-bound routes](#environment-bound-routes)). With `trailingSlash: 0`, the opposite-slash form is not a path match at all and stays a plain `404`, not a `405`.

Case is a separate matter and has no global switch: a route opts into it individually with `#[Route(caseInsensitive: true)]`, see [Case-insensitive paths](usage/path-tolerance.md#case-insensitive-paths).

## Exclusive path prefixes

You can reserve path spaces **exclusively** for attribute routes, feeding them into the [path gate](#path-gate) above so a path inside them reaches the dispatcher even where no route claims it. Inside them a path matching no route returns a JSON `404` instead of falling through to page rendering.

| Setting             | Description                                                                                       | Default   |
|---------------------|---------------------------------------------------------------------------------------------------|-----------|
| `exclusivePrefixes` | Comma-separated list of path spaces reserved for the API, e.g. `/api/, /va/`. **Empty disables it.** | *(empty)* |

This is **not** needed to make routes work, only to control what happens to unmatched paths:

| Request                                    | `exclusivePrefixes` empty (default) | `exclusivePrefixes = /api/` |
|--------------------------------------------|-------------------------------------|-----------------------------|
| `/api/example` (matches a route)           | dispatched                          | dispatched                  |
| `/api/typo` (matches nothing)              | page rendering → TYPO3 404 page     | JSON `404`                  |
| `/api/item/abc` (violates a requirement)   | page rendering → TYPO3 404 page     | JSON `404`                  |
| `/some/page`                               | page rendering                      | page rendering              |

A path that matches a route's shape but the wrong HTTP method always gets a hard `405` regardless, since that path was deliberately claimed by that route. A route invisible in the current context claims nothing: its path answers like any unmatched one.

Reach for `exclusivePrefixes` when API clients should receive machine-readable errors for mistyped endpoints. Leave it empty when your routes coexist with ordinary pages.

### Shaping the 404

The dispatcher dispatches [`UnmatchedRouteResponseEvent`](../Classes/Event/UnmatchedRouteResponseEvent.php) before it sends this `404`, so a listener can answer with its own body, for example a link to the API documentation:

```php
use KonradMichalik\Typo3Routing\Event\UnmatchedRouteResponseEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Http\JsonResponse;

#[AsEventListener]
final class ApiNotFound
{
    public function __invoke(UnmatchedRouteResponseEvent $event): void
    {
        if (str_starts_with($event->getPath(), '/api/')) {
            $event->setResponse(new JsonResponse(['error' => 'No endpoint at '.$event->getPath(), 'documentation' => 'https://example.com/api-docs'], 404));
        }
    }
}
```

- **It fires after every matcher tier.** A trailing-slash or case variant, a legacy path or a scheme redirect still reaches its route.
- **It also covers hidden routes.** A route hidden by [`env`](#environment-bound-routes), `sites` or `languages` inside an exclusive prefix answers through the same event, and the event carries no route data, so a hidden route stays indistinguishable from a missing one.
- **It does not cover a controller's own `404`**, such as an [entity](usage/arguments.md#entity-resolution) without a matching record, or a path outside any exclusive prefix, which falls through to page rendering.
- Without a listener response, the default JSON `404` is sent. The usual headers (request id, CORS) are added either way.

## Environment-bound routes

A route with `env: 'Development'` only exists while the top-level application context matches (case-insensitive). Outside that context the route behaves as if it does not exist: no ExpressionLanguage, just a match-time check against `Environment::getContext()`. Its path answers exactly like an unmatched one (`404` inside an [exclusive prefix](#exclusive-path-prefixes), page rendering otherwise), for every method: it never causes a `405`, and a visible route on the same path advertises only its own methods, in `Allow` as in a CORS preflight.

```php
#[Route(path: '/api/debug/dump', name: 'debug_dump', env: 'Development')]
public function dump(ServerRequestInterface $request): ResponseInterface { /* … */ }
```

A class-level `#[Route(env:)]` supplies the default for every method route that does not set its own, so a whole debug controller can be bound to one context at once.

## Middleware placement

The dispatcher middleware runs in the **frontend** stack, **after** `typo3/cms-frontend/site` (it needs the resolved site/language context) and after both auth middlewares (`typo3/cms-frontend/backend-user-authentication` and `typo3/cms-frontend/authentication`) and **before** `typo3/cms-frontend/page-resolver`.

This default covers every built-in [authenticator](usage/authentication.md): the `frontend.user` / `backend.user` context aspects and the request token in the `SecurityAspect` (provided by the core request-token middleware, which runs even earlier) are all populated before the dispatcher's access checks.

> [!NOTE]
> A purely public or Bearer-only setup needs neither auth middleware. For a marginally earlier short-circuit (as long as no route uses the FE/BE-user authenticators) disable the dispatcher's own middleware (`konradmichalik/typo3-routing/dispatcher`) in your `Configuration/RequestMiddlewares.php` and re-register it under a new identifier with only `'after' => ['typo3/cms-frontend/site']`. Redefining `after` on the existing identifier does not work: TYPO3 merges middleware definitions recursively, so the original auth-middleware constraints would still apply alongside whatever you add.
