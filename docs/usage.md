# Usage

How to declare routes and add the behaviour an endpoint needs, one task per page.

| Page | What's inside |
|------|---------------|
| [Hosts, schemes, sites and languages](usage/host-and-scope.md) | Restricting where a route answers: `schemes` with its redirect, `host` with wildcards, `sites` and `languages` |
| [Case-insensitive paths and canonical redirects](usage/path-tolerance.md) | `caseInsensitive` and `canonical`: tolerating a variant of the path, or redirecting it to the declared one |
| [Renaming and deprecating a route](usage/route-lifecycle.md) | `legacyPaths` for an old path after a rename, `#[DeprecatedRoute]` with its standard headers |
| [Error responses from controllers](usage/error-responses.md) | `HttpProblemException` for expected failures, automatic JSON errors for `JsonResponse` routes |
| [Route groups](usage/route-groups.md) | A class-level `#[Route]` as a shared prefix, which parameters inherit from it, and sharing route definitions through a base class |
| [Typed controller arguments](usage/arguments.md) | Type coercion, backed enums, Extbase entity binding, variadics and uploaded files |
| [Overriding the source with `#[Param]`](usage/param-attribute.md) | Another lookup key, a pinned source, a requirement next to the parameter, a description, and `min`/`max` value constraints |
| [URL generation](usage/url-generation.md) | `routing:uri` / `routing:uris` Fluid ViewHelpers and the PHP generator, so a path is never duplicated |
| [List/detail endpoints for database records](usage/records.md) | A recipe combining the above for exposing a table, and why that stays a recipe rather than a feature |
| [Migrating an existing endpoint](usage/migrating-an-endpoint.md) | Moving a PSR-15 middleware, an `eID` script or a `typeNum` page to a `#[Route]`, with before and after code |
| [Authentication & CSRF](usage/authentication.md) | `#[Authenticate]` with a bearer token, an FE user or a BE user, class-level defaults and custom authenticators |
| [CSRF request token](usage/request-token.md) | `#[RequireRequestToken]` on state-changing calls and issuing the token with a ViewHelper |
| [Caching](usage/caching.md) | `#[Cache]` for successful `GET` responses, invalidation by tag, write route or lifetime, ETags |
| [Rate limiting](usage/rate-limiting.md) | `#[RateLimit]` per client IP or per logged-in user, and its storage backend |
| [CORS](usage/cors.md) | Cross-origin browser access, globally or per route with `#[Cors]` |
| [OpenAPI export](usage/openapi.md) | `routing:openapi`, response schemas with `#[Returns]`, and the development-only Swagger UI |

Every parameter of `#[Route]` and the other attributes is listed in [Reference](reference.md).

## Define a route

An endpoint takes three things, and none of them is configuration:

1. The controller implements the marker interface [`RouteControllerInterface`](../Classes/Routing/RouteControllerInterface.php).
1. It is registered as a service. Autoconfiguration does not discover classes by itself, so `Configuration/Services.yaml` needs a resource that covers the controller.
1. A public method carries a [`#[Route]`](../Classes/Attribute/Route.php) attribute.

```yaml
services:
  _defaults:
    autowire: true
    autoconfigure: true

  Vendor\MyPackage\Controller\:
    resource: '../Classes/Controller/*'
```

```php
use KonradMichalik\Typo3Routing\Attribute\Route;
use KonradMichalik\Typo3Routing\Routing\RouteControllerInterface;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\JsonResponse;

final readonly class CourseSearchController implements RouteControllerInterface
{
    public function __construct(/* … injected services … */) {}

    #[Route(path: '/api/course-search/count', name: 'course_search_count')]
    public function count(): ResponseInterface
    {
        return new JsonResponse(['count' => 42]);
    }
}
```

`GET /api/course-search/count` now returns that JSON. The route is discovered when the DI container is built, so a cache flush is all that publishes it.

Two consequences of that shape are worth stating up front, because they explain most of what follows:

- **The method signature is the input contract.** A controller method declares only the parameters it needs: there is no fixed signature. Type-hint `ServerRequestInterface` to receive the request; every other parameter is resolved by name from the path, query string or body and cast to its declared type. See [Typed controller arguments](usage/arguments.md).
- **Contradictions fail at build time, not at request time.** Duplicate route names, unsupported parameter shapes, a `#[Param]` default on a non-trailing placeholder, a modifier attribute on a method without a `#[Route]`: all of these stop the container build with an explicit message.

One gap in that second promise is worth knowing about if you [share route definitions through a base class](usage/route-groups.md#declare-the-route-methods-final): a method override that repeats the parent's `#[Route]` but drops a modifier it carried is not detected, because nothing in the build knows what the overridden method declared.

Once a route exists, everything else is optional: [caching, rate limiting, authentication, request tokens and CORS](background/route-features.md) are separate attributes you add next to `#[Route]`, and [`routing:debug`](reference/commands.md#routingdebug) lists what you have declared.
