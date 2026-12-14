# Extending

This page is for tooling built **on top of** this extension: a documentation generator, a static analyzer, an API client generator, or a satellite package like the [`typo3-routing-mcp`](https://github.com/konradmichalik/typo3-routing-mcp) MCP server that turns registered routes into callable tools. If you only want to *declare* routes, see [Define a route](usage.md#define-a-route) instead; this page is about *reading* the routes another package has declared.

| Page | What's inside |
|------|---------------|
| [Reading routes with `RouteRegistry`](extending/route-registry.md) | The `@api` surface, every metadata method with its return shape, and the OpenAPI export as a reference consumer |
| [Invoking a route without an HTTP request](extending/route-invoker.md) | `RouteInvoker`: what it replicates, what it skips, and the credential and rate-limit boundaries it shifts to the caller |
| [Describing an argument as JSON Schema](extending/json-schema.md) | `JsonSchemaMapper`: the type mapping, enum narrowing by requirements, and DTO schemas for `#[Returns]` |

## Replacing the dispatcher's 404

[`UnmatchedRouteResponseEvent`](../Classes/Event/UnmatchedRouteResponseEvent.php) (`@api`) is a PSR-14 event dispatched before the dispatcher sends its own `404` for an unmatched path inside an exclusive prefix. A route hidden by `env`, `sites` or `languages` counts as unmatched, so it takes the same way. `getRequest()` and `getPath()` describe the request, `setResponse()` replaces the default. See [Shaping the 404](configuration.md#shaping-the-404) for a listener.

## What's deliberately not exposed

- **Compile-time internals** (`RouteCompilerPass`, `CollectedRoutes`, `ArgumentSpecFactory`, `CorsResolver`) exist only to build the arrays `RouteRegistry` holds. They run once per container build and are never available at runtime: there is nothing to consume there even if you wanted to.
- **Dispatch internals** (`RouteDispatcher`, `ControllerInvoker`, `ControllerArgumentResolver`, `AccessGuard`, `CorsPreflightResolver`, the `Cache`/`RateLimit`/`Http` namespaces) implement request handling. Their behavior is documented (see [How it works](background/how-it-works.md), [Configuration](configuration.md)) but their classes are not a PHP API: nothing about them is meant to be called, extended, or type-hinted against from outside. `ControllerInvoker` in particular is the step-sharing collaborator behind both `RouteDispatcher` and `RouteInvoker`: consume the latter, never it.
- **Commands** (`routing:debug`, `routing:match`, `routing:lint`, `routing:openapi`) are a documented, stable *CLI* interface (arguments, options, `--json` output shape), but the PHP command classes themselves (including the `RouteTableFormatter` helper behind `routing:debug`) are `@internal`; consume the CLI, not the classes.
- **The Swagger UI route** (`SwaggerUiController`, see [Swagger UI](usage/openapi.md#swagger-ui-development-only)) is a development-only HTTP endpoint, not a PHP extension point: consume it over HTTP like any other route, not by referencing the controller class.

## BC promise

Starting at `1.0.0`, `@api`-marked classes (and `@api`-marked methods on otherwise-`@internal` classes) follow [semantic versioning](https://semver.org/): a minor release adds but never removes or changes existing public signatures; a breaking change to `@api` surface requires a major version. `@internal` classes and methods may change (including removal) in any release, including a patch release, without that counting as a breaking change.

There is currently no automated check enforcing this boundary (e.g. a PHPStan rule flagging `@internal` symbols referenced from outside their own namespace): a `@internal`/`@api` mismatch would be caught in code review, not CI. This may be revisited if it becomes a real problem in practice.
