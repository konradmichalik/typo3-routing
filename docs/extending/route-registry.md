[Docs](../README.md) › [Extending](../extending.md) › Reading routes

# Reading routes with `RouteRegistry`

Every class in `Classes/` carries either `@api` or `@internal` in its docblock. `@api` is the only surface covered by semver from `1.0.0`: `@internal` classes (and the `@internal`-marked methods described below) may change in a minor release without notice.

The route metadata itself is exposed through [`RouteRegistry`](../../Classes/Routing/RouteRegistry.php), fetched from the DI container:

```php
public function __construct(
    private readonly \KonradMichalik\Typo3Routing\Routing\RouteRegistry $routes,
) {}
```

`RouteRegistry` serves two purposes: reading route metadata, and providing plumbing the dispatcher/URL generator need internally. Only the metadata-reading methods below are `@api`; `getRouteCollection()`, `getMatcher()`, `getControllerLocator()`, `getAuthenticatorLocator()`, `requiresRequestToken()`, and the static `buildCollection()` are marked `@internal` on the method itself, even though the class as a whole is `@api`.

| Method | Returns |
|---|---|
| `getRoutes(): array<string, array{path, methods, controller, env, requirements, priority?, defaults?, schemes?, host?, description?}>` | Every compiled route, keyed by name |
| `getArguments(string $routeName): list<array{name, type, source, nullable, hasDefault, default, min?, max?, minLength?, maxLength?}>` | The controller method's parameters, in declaration order. The four optional keys carry a [`#[Param]` value constraint](../usage/param-attribute.md#value-constraints) and are present only when it was set |
| `getAuthenticators(string $routeName): list<array{service, options}>` | OR-combined authenticators; empty means public |
| `getRequestTokenScope(string $routeName): ?string` | The expected CSRF scope, or `null` |
| `getCacheConfig(string $routeName): ?array{lifetime, tags, ignoreParams, varyBy}` | Response-cache config, or `null` |
| `getInvalidatedCacheTags(string $routeName): list<string>` | The `#[InvalidatesCache]` tags flushed after a 2xx or 3xx response; empty when none |
| `getRateLimit(string $routeName): ?array{limit, interval, policy, keyBy}` | Rate-limit config, or `null` |
| `getCorsConfig(string $routeName): ?array{allowedOrigins, allowedHeaders, allowCredentials, exposeHeaders, maxAge}` | The route's own `#[Cors]` override, or `null` when it falls back to the global CORS configuration |
| `routeNeedsUtf8(string $routeName): bool` | Whether the route matches in UTF-8 mode (PCRE `u`): its path, host or a requirement contains a non-ASCII character or a Unicode regex construct. Pass it as `$utf8` to `schemaForType()` so enum narrowing applies the requirement the way the router does. Public API since `1.6.0` |

The per-route array shapes (the `array{...}` types above) are part of the `@api` contract: adding a key is a minor-version change, removing or renaming one is a breaking change from `1.0.0` on.

## Reference consumer: the OpenAPI export

[`Classes/OpenApi/OpenApiGenerator.php`](../../Classes/OpenApi/OpenApiGenerator.php) (internal) is the extension's own reference consumer of this API: it builds an OpenAPI 3.1 document purely from `RouteRegistry::getRoutes()`, `getArguments()`, `getAuthenticators()`, `getRequestTokenScope()`, `getCacheConfig()`, `getRateLimit()`, `getReturns()`, `getDeprecation()` and `routeNeedsUtf8()`, with no access to anything `@internal`. Reading it end to end is the fastest way to see the metadata API used for something non-trivial: parameter/request-body construction from argument specs, security scheme mapping from authenticators, response-schema construction from `#[Returns]`, and error-response generation from which modifiers are present.
