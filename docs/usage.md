# Defining routes

An endpoint takes three things, and none of them is configuration:

1. The controller implements the marker interface [`RouteControllerInterface`](../Classes/Routing/RouteControllerInterface.php).
2. It is registered as a service — autoconfiguration in your `Configuration/Services.yaml` is enough.
3. A public method carries a [`#[Route]`](../Classes/Attribute/Route.php) attribute.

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

| Page | What's inside |
|------|---------------|
| [The `#[Route]` attribute](reference/route-attribute.md) | Every parameter at a glance, plus `requirements`, priority, optional placeholders, description and the matched route name |
| [Hosts, schemes, sites and languages](usage/host-and-scope.md) | Restricting where a route answers: `schemes` with its redirect, `host` with wildcards, `sites` and `languages` |
| [Case-insensitive paths and canonical redirects](usage/path-tolerance.md) | `caseInsensitive` and `canonical`: tolerating a variant of the path, or redirecting it to the declared one |
| [Renaming and deprecating a route](usage/route-lifecycle.md) | `legacyPaths` for an old path after a rename, `#[DeprecatedRoute]` with its standard headers |
| [Error responses from controllers](usage/error-responses.md) | `HttpProblemException` for expected failures, automatic JSON errors for `JsonResponse` routes |
| [Route groups](usage/route-groups.md) | A class-level `#[Route]` as a shared prefix, which parameters inherit from it, and sharing route definitions through a base class |
| [Typed controller arguments](usage/arguments.md) | Type coercion, backed enums, Extbase entity binding, variadics, uploaded files, and overriding the source with `#[Param]` |
| [URL generation](usage/url-generation.md) | `routing:uri` / `routing:uris` Fluid ViewHelpers and the PHP generator, so a path is never duplicated |
| [List/detail endpoints for database records](usage/records.md) | A recipe combining the above for exposing a table, and why that stays a recipe rather than a feature |
| [Migrating an existing endpoint](usage/migrating-an-endpoint.md) | Moving a PSR-15 middleware, an `eID` script or a `typeNum` page to a `#[Route]`, with before and after code |

Two consequences of that shape are worth stating up front, because they explain most of what follows:

- **The method signature is the input contract.** A controller method declares only the parameters it needs — there is no fixed signature. Type-hint `ServerRequestInterface` to receive the request; every other parameter is resolved by name from the path, query string or body and cast to its declared type. See [Typed controller arguments](usage/arguments.md).
- **Contradictions fail at build time, not at request time.** Duplicate route names, unsupported parameter shapes, a `defaults` entry on a non-trailing placeholder, a modifier attribute on a method without a `#[Route]` — all of these stop the container build with an explicit message.

One gap in that second promise is worth knowing about if you [share route definitions through a base class](usage/route-groups.md#declare-the-route-methods-final): a method override that repeats the parent's `#[Route]` but drops a modifier it carried is not detected, because nothing in the build knows what the overridden method declared.

Once a route exists, everything else is optional: [caching, rate limiting, authentication, request tokens and CORS](background/route-features.md) are separate attributes you add next to `#[Route]`, and [`routing:debug`](reference/commands.md#routingdebug) lists what you have declared.
