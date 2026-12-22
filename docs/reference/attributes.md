[Docs](../README.md) › [Reference](../reference.md) › Attributes

# Attributes

Every attribute that sits next to a [`#[Route]`](route-attribute.md), with its parameters and defaults; the linked usage page explains when to use it.

| Attribute | Target | Purpose |
| --- | --- | --- |
| [`#[Route]`](route-attribute.md) | Method (repeatable), class (once) | Declares the endpoint |
| [`#[Param]`](#param) | Parameter | Overrides the source, name or constraints of one controller argument |
| [`#[Authenticate]`](#authenticate) | Method, class, repeatable | Requires a credential checked by an authenticator |
| [`#[RequireRequestToken]`](#requirerequesttoken) | Method | Verifies TYPO3's request token on state-changing calls |
| [`#[Cors]`](#cors) | Method, class | Replaces the global CORS policy for the route |
| [`#[RateLimit]`](#ratelimit) | Method, class | Throttles requests per client IP or per user |
| [`#[Cache]`](#cache) | Method | Caches successful `GET` responses |
| [`#[InvalidatesCache]`](#invalidatescache) | Method | Flushes cache tags after a successful write |
| [`#[DeprecatedRoute]`](#deprecatedroute) | Method, class | Announces the end of a route through response headers |
| [`#[Returns]`](#returns) | Method, repeatable | Describes a response for the OpenAPI export |

On a class, `#[Authenticate]`, `#[Cors]`, `#[RateLimit]` and `#[DeprecatedRoute]` supply the default for every method route without its own; the method's attribute replaces the class-level one entirely.

## `#[Param]`

Overrides how one controller argument is read. Usage: [Overriding the source with `#[Param]`](../usage/param-attribute.md).

| Parameter | Type | Default | Meaning |
| --- | --- | --- | --- |
| `name` | `?string` | `null` | Input or path key to read instead of the parameter name |
| `source` | `?string` | `null` | Pins the value source: `path`, `query`, `body` or `input` (query and body) |
| `requirement` | `?string` | `null` | Regex the value must satisfy, hoisted into the route's requirements |
| `description` | `?string` | `null` | Summary of the parameter for the OpenAPI export |
| `min`, `max` | `int\|float\|null` | `null` | Smallest and largest accepted value (inclusive) of an int or float parameter |
| `minLength`, `maxLength` | `?int` | `null` | Fewest and most characters (not bytes) a string parameter accepts |

```php
public function search(#[Param(name: 'q', source: 'query', minLength: 3)] string $term): ResponseInterface
```

## `#[Authenticate]`

Requires a credential, checked by a registered authenticator service before the controller runs. Usage: [Authentication & CSRF](../usage/authentication.md#authenticate).

| Parameter | Type | Default | Meaning |
| --- | --- | --- | --- |
| `authenticator` | `class-string` | required | Class name of a registered `RouteAuthenticatorInterface` service; its contract is verified at build time |
| `options` | `array<string, mixed>` | `[]` | Passed verbatim to `authenticate()` |

```php
#[Authenticate(BearerTokenAuthenticator::class, options: ['envName' => 'PARTNER_A_TOKEN'])]
```

## `#[RequireRequestToken]`

Verifies TYPO3's request token on `POST`, `PUT`, `PATCH` and `DELETE` requests. Usage: [`#[RequireRequestToken]` (CSRF)](../usage/request-token.md).

| Parameter | Type | Default | Meaning |
| --- | --- | --- | --- |
| `scope` | `?string` | `null` | Token scope; `null` means `routing/<routeName>` |

```php
#[RequireRequestToken]
```

## `#[Cors]`

Replaces the global CORS configuration entirely for the route, or at class level for every method route without its own `#[Cors]`; it is not merged with the global settings. Usage: [Per-route overrides with `#[Cors]`](../usage/cors.md#per-route-overrides-with-cors).

| Parameter | Type | Default | Meaning |
| --- | --- | --- | --- |
| `allowedOrigins` | `list<string>` | required | Origins allowed to call the route, or `['*']` for any. `['*']` together with `allowCredentials: true` fails the build |
| `allowCredentials` | `bool` | `false` | Allows credentialed requests (cookies, `Authorization` header); requires an explicit origin list |
| `allowedHeaders` | `string` | `'Content-Type, Authorization'` | Request headers a client may send (`Access-Control-Allow-Headers`) |
| `exposeHeaders` | `string` | `''` | Response headers exposed to the browser (`Access-Control-Expose-Headers`) |
| `maxAge` | `int` | `3600` | Seconds the browser may cache the preflight result (`Access-Control-Max-Age`) |

```php
#[Cors(allowedOrigins: ['https://app.example.com'], allowCredentials: true)]
```

## `#[RateLimit]`

Throttles a route; a rejected request gets `429` with `Retry-After`. Usage: [Rate limiting](../usage/rate-limiting.md).

| Parameter | Type | Default | Meaning |
| --- | --- | --- | --- |
| `limit` | `int` | `60` | Maximum number of requests within the interval |
| `interval` | `string` | `'1 minute'` | Time window as a relative date string, e.g. `'10 seconds'` |
| `policy` | `string` | `'sliding_window'` | Limiter policy: `sliding_window` or `fixed_window` |
| `keyBy` | `string` | `'ip'` | Throttle per `ip`, or per `user` (the logged-in frontend user, falling back to IP for anonymous requests) |

```php
#[RateLimit(limit: 5, interval: '1 hour', keyBy: 'user')]
```

## `#[Cache]`

Caches successful `GET` responses. Usage: [Caching](../usage/caching.md).

| Parameter | Type | Default | Meaning |
| --- | --- | --- | --- |
| `lifetime` | `int` | `86400` | Time to live in seconds |
| `tags` | `list<string>` | `[]` | Cache tags: `{table}` is flushed when any record of that table changes, `{table}_{uid}` when that record does, and a `{name}` placeholder takes a path parameter's value. A tag outside the TYPO3 tag pattern fails the build |
| `ignoreParams` | `list<string>` | `[]` | Query parameters excluded from the cache key |
| `varyBy` | `?list<string>` | `null` | Allow list of the query and body keys that enter the cache key of a request-taking route: `null` sets no allow list (all keys except `ignoreParams`), `[]` lets no key in. A list excludes `ignoreParams` |

```php
#[Cache(lifetime: 3600, tags: ['tx_news_domain_model_news'])]
```

## `#[InvalidatesCache]`

Flushes cache tags once a write route answered with a `2xx` or `3xx` status. Usage: [Invalidating from a write route](../usage/caching.md#invalidating-from-a-write-route).

| Parameter | Type | Default | Meaning |
| --- | --- | --- | --- |
| `tags` | `list<string>` | required | `#[Cache]` tags to flush; placeholders resolve from the write route's path, and an empty list or an unbound placeholder fails the build |

```php
#[InvalidatesCache(tags: ['tx_news_domain_model_news'])]
```

## `#[DeprecatedRoute]`

Marks a route as deprecated: it feeds the `Deprecation`, `Sunset` and `Link` response headers (RFC 9745, RFC 8594), `deprecated: true` in the OpenAPI export, and `routing:debug`. Usage: [Deprecating a route](../usage/route-lifecycle.md#deprecating-a-route).

| Parameter | Type | Default | Meaning |
| --- | --- | --- | --- |
| `since` | `string` | required | When the route became deprecated, in any format `DateTimeImmutable` accepts; an unparseable value fails the build |
| `sunset` | `?string` | `null` | When the route stops being supported, same format; a date before `since` fails the build |
| `successor` | `?string` | `null` | Route name replacing this one, sent as `Link: rel="successor-version"` with its placeholders taken from the matched path; an unknown route name, or a required placeholder the deprecated route lacks, fails the build |
| `documentation` | `?string` | `null` | URL with migration guidance, sent as `Link: rel="deprecation"` |

```php
#[DeprecatedRoute(since: '2026-03-01', sunset: '2026-09-01', successor: 'v2_course_show')]
```

## `#[Returns]`

Describes one response of the route for the OpenAPI export; repeat it per status code. Usage: [Declaring a response schema](../usage/openapi.md#declaring-a-response-schema).

| Parameter | Type | Default | Meaning |
| --- | --- | --- | --- |
| `schema` | `?class-string` | `null` | DTO class whose public properties describe the body, mapped through `JsonSchemaMapper`; `null` for a response without a body |
| `status` | `int` | `200` | HTTP status code this response describes |
| `collection` | `bool` | `false` | The body is a JSON array of `schema` instead of a single instance |
| `description` | `?string` | `null` | Response description; a default per status code is used when omitted |

```php
#[Returns(CourseDto::class, collection: true)]
#[Returns(status: 404)]
```
