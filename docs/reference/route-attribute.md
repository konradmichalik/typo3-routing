[Docs](../README.md) › [Reference](../reference.md) › The `#[Route]` attribute

# The `#[Route]` attribute

```php
#[Route(path: '/api/courses/{id}', name: 'course_show', requirements: ['id' => '\d+'])]
public function show(int $id): ResponseInterface { /* … */ }
```

[`#[Route]`](../../Classes/Attribute/Route.php) on a public method of a [route controller](../usage.md) is what makes an endpoint exist: see [Define a route](../usage.md#define-a-route) for the three things a controller needs. The attribute is **repeatable**, so one method can answer several paths, and it may additionally sit on the class as a [shared prefix](#class-level-prefix-route-groups).

| Parameter      | Type                    | Default   | Description                                                              |
|----------------|-------------------------|-----------|--------------------------------------------------------------------------|
| `path`         | `string`                | –         | Full request path, relative to the site base (e.g. `/api/...`). Placeholders use the plain `{name}` form: see [Inline placeholder syntax](route-requirements.md#inline-placeholder-syntax). A trailing slash is tolerated in either direction unless that is switched off: see [Trailing slashes](../configuration.md#trailing-slashes). |
| `methods`      | `list<string>`          | `['GET']` | Allowed HTTP methods.                                                    |
| `name`         | `?string`               | `null`    | Route name; auto-derived from service id + method when omitted.          |
| `env`          | `?string`               | `null`    | Bind the route to a top-level application context (e.g. `Development`).  |
| `requirements` | `array<string, string>` | `[]`      | Constraints by parameter name → regex (`''` = presence only). See [Requirements](route-requirements.md). |
| `priority`     | `int`                   | `0`       | Match priority; higher is matched first when paths overlap. See [Priority](#priority).   |
| `defaults`     | `array<string, mixed>`  | `[]`      | Default values for path placeholders; a trailing placeholder with a default becomes optional. See [Defaults](#defaults-optional-placeholders). |
| `schemes`      | `list<string>`          | `[]`      | Allowed URI schemes (e.g. `['https']`); empty = any scheme. A request on another scheme is redirected to the first one declared. See [Schemes](../usage/host-and-scope.md#schemes). |
| `host`         | `?string`               | `null`    | Restrict the route to a specific hostname (e.g. `'api.example.com'`); null = any host. See [Host](../usage/host-and-scope.md#host). |
| `description`  | `?string`               | `null`    | Human-readable summary of what the endpoint does; surfaced in `routing:debug` and the OpenAPI export. See [Description](#description). |
| `caseInsensitive` | `?bool`              | `null`    | Match the path's and host's literal segments regardless of case. See [Case-insensitive paths](../usage/path-tolerance.md#case-insensitive-paths). |
| `exclusive`    | `?bool`                 | `null`    | Claim the class's own route prefix exclusively: an unmatched path under it becomes a 404 instead of falling through to a page. Class-level only: a method-level value is a build-time error. See [Exclusive class-level claim](../usage/route-groups.md#exclusive-class-level-claim). |
| `canonical`    | `?bool`                 | `null`    | Redirect a request that only matched a tolerated variant of this path (trailing slash, or case) to the declared path with a `308`. See [Redirecting instead of tolerating](../usage/path-tolerance.md#redirecting-instead-of-tolerating). |
| `sites`        | `?list<string>`         | `null`    | Site identifiers this route is reachable from; out of scope answers like an unmatched path. See [Site- and language-bound routes](../usage/host-and-scope.md#site--and-language-bound-routes). |
| `languages`    | `?list<int>`            | `null`    | Language ids this route is reachable in; out of scope answers like an unmatched path. See [Site- and language-bound routes](../usage/host-and-scope.md#site--and-language-bound-routes). |
| `legacyPaths`  | `list<string>`          | `[]`      | Old paths (e.g. from before a rename) that still reach this same route. See [Legacy paths for renamed routes](../usage/route-lifecycle.md#legacy-paths-for-renamed-routes). |
| `tags`         | `?list<string>`         | `null`    | OpenAPI operation tags, grouping endpoints in Swagger UI and client generators; empty falls back to the controller's service id. At class level: default for methods without their own. |
| `aliases`      | `list<string>`          | `[]`      | Alternate names this route also resolves under for URL generation; never matches a request path and never appears in `routing:debug` or the OpenAPI export as a route of its own. A collision with another route name or alias fails the build. At class level: prefixed the same way `name` is. |
| `legacyAlias`  | `bool`                  | `false`   | When true, every path in `legacyPaths` answers directly instead of redirecting. See [Legacy paths for renamed routes](../usage/route-lifecycle.md#legacy-paths-for-renamed-routes). |

Parameters that need more than a table row are explained below or on their own page: [Requirements](route-requirements.md), [Hosts, schemes, sites and languages](../usage/host-and-scope.md), [Case-insensitive paths and canonical redirects](../usage/path-tolerance.md), [Renaming and deprecating a route](../usage/route-lifecycle.md). Returning an error from a controller is [Error responses](../usage/error-responses.md). Also not on this page: how the controller method's signature is fed from the request (type coercion, enums, entity binding, variadics and `#[Param]`), which is [Typed controller arguments](../usage/arguments.md).

- [Priority](#priority)
- [Defaults (optional placeholders)](#defaults-optional-placeholders)
- [Description](#description)
- [Matched route name](#matched-route-name)
- [Class-level prefix (route groups)](#class-level-prefix-route-groups)

## Priority

When a static path and a placeholder path can both match the same URL, the one with the higher `priority` wins. Give the more specific route the higher value:

```php
#[Route(path: '/api/item/new', name: 'item_new', priority: 10)]
public function new(): ResponseInterface { /* … */ }

#[Route(path: '/api/item/{id}', name: 'item_show', requirements: ['id' => '\d+'])]
public function show(int $id): ResponseInterface { /* … */ }
```

`priority` affects match order only; `routing:debug` and URL generation are unaffected. (Often unnecessary: a `requirements` constraint like `['id' => '\d+']` already keeps `/api/item/new` from matching the `{id}` route.)

## Defaults (optional placeholders)

A `defaults` entry supplies a value for a path placeholder. When the placeholder is **trailing**, this makes the segment optional: the shorter path matches too and the default is passed to your controller.

```php
// Both /api/blog and /api/blog/{page} match. Without a page, $page arrives as 1.
#[Route(path: '/api/blog/{page}', name: 'blog', requirements: ['page' => '\d+'], defaults: ['page' => 1])]
public function blog(int $page): ResponseInterface { /* … */ }
```

The default flows through everywhere the placeholder does: it is available as a request attribute, resolved into the matching controller argument, and used by URL generation; `{routing:uri(route: 'blog')}` produces `/api/blog`, while `{routing:uri(route: 'blog', parameters: {page: 5})}` produces `/api/blog/5`.

Keys starting with `_` are reserved for internal metadata and are rejected at build time.

A default for a name that is no path or host placeholder only becomes a request attribute. It does not exempt a query or body input of the same name from its requirement: a present value is still checked, and only an absent one is accepted.

Instead of repeating the placeholder name in `defaults`, a [`#[Param]`](../usage/param-attribute.md#declaring-the-constraint-at-the-parameter) on the parameter contributes its PHP default: `public function blog(#[Param] int $page = 1)` makes the trailing `{page}` optional without a `defaults` entry.

## Description

A human-readable summary of what the endpoint does. It is deliberately not derived from PHPDoc: an explicit attribute parameter is the honest contract, whereas parsing docblocks at compile time would tie route metadata to comment formatting.

```php
#[Route(path: '/api/courses/{id}', name: 'course_show', description: 'Fetch a single course by its numeric ID, including schedule and availability.')]
public function show(int $id): ResponseInterface { /* … */ }
```

It shows up in `routing:debug` (truncated in the table, full in `--json` and the detail view) and in the OpenAPI export (see [OpenAPI](../usage/openapi.md)): a description with more than one sentence has its first sentence split off as the operation `summary`, the full text stays the `description`.

## Matched route name

A controller that takes the request can read the name of the route that matched, for logging, metrics or a self-referencing link:

```php
$request->getAttribute('routing.route'); // 'blog'
```

The value is always a string and is the route's real name, also when the request came in through one of its `legacyPaths`. It is set for HTTP requests and for [programmatic invocation](../extending.md) alike. The key `routing.route` is part of the public API and falls under the [BC promise](../extending.md#bc-promise).

## Class-level prefix (route groups)

The attribute may also sit on the **controller class**, where its `path` and `name` prefix every method route and most other parameters supply a default. That has its own page: [Route groups](../usage/route-groups.md).
