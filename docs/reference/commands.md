[Docs](../README.md) › [Reference](../reference.md) › Console commands

# Console commands

```bash
vendor/bin/typo3 routing:debug [<name>] [--json] [--method=…] [--path=…] [--env=…] [--unprotected|--protected] [--cached] [--rate-limited] [--csrf] [--deprecated]
vendor/bin/typo3 routing:match <path> [--method=GET] [--scheme=https] [--host=localhost] [--site=…] [--language=…]
vendor/bin/typo3 routing:lint [--json] [--strict]
vendor/bin/typo3 routing:openapi [--title=…] [--api-version=…] [--server=…] [--pretty]
```

> [!TIP]
> All four commands read the same compiled registry as the dispatcher, so they can never drift from actual runtime behaviour.

- [`routing:debug`](#routingdebug)
  - [Filtering and inspecting](#filtering-and-inspecting)
- [`routing:match`](#routingmatch)
  - [The requirement-mismatch report](#the-requirement-mismatch-report)
- [`routing:lint`](#routinglint)
- [`routing:openapi`](#routingopenapi)

## `routing:debug`

Lists every registered route.

```bash
vendor/bin/typo3 routing:debug          # human-readable table
vendor/bin/typo3 routing:debug --json   # machine-readable (tooling / LLM)
```

The table shows name, path, methods, controller, environment binding, requirements, authenticator, CSRF scope and description.

<details>
<summary>Example output: the table for the test instance's routes under /api/example/se</summary>

```text
Attribute Routes
================

 // Filters: path~/api/example/se

 --------------------- -------------------------- --------- --------------------------------------------------------------------- ----- -------------- --------------------------------------------------------------------- ------ -------------
  Name                  Path                       Methods   Controller                                                            Env   Requirements   Auth                                                                  CSRF   Description
 --------------------- -------------------------- --------- --------------------------------------------------------------------- ----- -------------- --------------------------------------------------------------------- ------ -------------
  example_secure        /api/example/secure        GET       KonradMichalik\RoutingTest\Controller\ExampleController::secure       -     -              KonradMichalik\Typo3Routing\Authentication\BearerTokenAuthenticator   -      -
  example_secure_json   /api/example/secure-json   POST      KonradMichalik\RoutingTest\Controller\ExampleController::secureJson   -     title: \w+     KonradMichalik\Typo3Routing\Authentication\BearerTokenAuthenticator   -      -
  example_search        /api/example/search        GET       KonradMichalik\RoutingTest\Controller\ExampleController::search       -     q: \d+         -                                                                     -      -
 --------------------- -------------------------- --------- --------------------------------------------------------------------- ----- -------------- --------------------------------------------------------------------- ------ -------------
```

</details>

<details>
<summary>Example output: the JSON for one route, including the modifiers the table omits</summary>

```json
[
    {
        "name": "example_item",
        "path": "/api/example/item/{id}",
        "methods": [
            "GET"
        ],
        "controller": "KonradMichalik\\RoutingTest\\Controller\\ExampleController::item",
        "env": null,
        "requirements": {
            "id": "\\d+"
        },
        "schemes": [],
        "host": null,
        "description": null,
        "caseInsensitive": false,
        "tags": [],
        "canonical": false,
        "auth": [],
        "csrf": null,
        "cache": null,
        "invalidatesCache": [],
        "rateLimit": null,
        "arguments": [
            {
                "name": "id",
                "type": "int",
                "source": "path",
                "nullable": false,
                "hasDefault": false,
                "default": null
            }
        ],
        "sites": [],
        "languages": [],
        "deprecated": null,
        "aliases": [],
        "legacyPaths": [],
        "jsonErrors": true
    }
]
```

</details>

### Filtering and inspecting

Pass a route name as an argument: an **exact** name prints a full detail view (including cache, rate limit, and the resolved controller arguments, which the overview table omits); any other value is treated as a **name substring** filter. A route's [`description`](route-attribute.md#description) is truncated in the table but shown in full in the detail view and `--json`.

```bash
vendor/bin/typo3 routing:debug course_show     # detail view for one route
vendor/bin/typo3 routing:debug course          # substring search over names
```

Filters narrow the table (and `--json`) and combine with AND. The active filters are echoed above the table.

| Option           | Keeps routes that…                                  |
| ---------------- | --------------------------------------------------- |
| `--method=POST`  | accept the HTTP method (case-insensitive; routes with no method restriction always match) |
| `--path=/api`    | contain the substring in their path                 |
| `--env=Development` | are bound to that application context             |
| `--unprotected`  | have no authenticator (audit open endpoints)        |
| `--protected`    | are guarded by an authenticator                     |
| `--cached`       | have response caching                               |
| `--rate-limited` | have rate limiting                                  |
| `--csrf`         | require a CSRF request token                        |
| `--deprecated`   | are marked deprecated (see [Deprecating a route](../usage/route-lifecycle.md#deprecating-a-route)) |

```bash
vendor/bin/typo3 routing:debug --method=POST --protected   # protected write endpoints
vendor/bin/typo3 routing:debug --cached --json             # cached routes, machine-readable
```

## `routing:match`

Runs the same matcher the dispatcher uses, [trailing-slash tolerance](../configuration.md#trailing-slashes) included, and reports which route wins for a given path, or why none does.

```bash
vendor/bin/typo3 routing:match /api/item/new                        # which route claims this path?
vendor/bin/typo3 routing:match /api/item/42                         # placeholder route, with resolved parameters
vendor/bin/typo3 routing:match /api/orders --method=POST --host=api.example.com
```

Give the path **without the site base** (exactly as written in `#[Route]`); the leading slash is optional. `--method` (default `GET`), `--scheme` (default `https`) and `--host` (default `localhost`) simulate the request, so [`schemes`](../usage/host-and-scope.md#schemes) / [`host`](../usage/host-and-scope.md#host) constraints and [priority](route-attribute.md#priority) overlaps can be debugged. `--site` and `--language` simulate the request's site identifier and language id, so a [`sites`/`languages`](../usage/host-and-scope.md#site--and-language-bound-routes) constraint that would reject the request is reported the same way a `requirements` mismatch is, instead of silently matching.

A match prints the route name, controller, resolved path parameters and, for an [environment-bound route](../configuration.md#environment-bound-routes), a note that it is only reachable in that context (the matcher itself ignores `env`; the dispatcher enforces it at request time). A path that matches nothing exits non-zero with `No route matches`; a path that matches but rejects the method reports the allowed methods.

<details>
<summary>Example output: matching /api/example/item/42</summary>

```text
 [OK] Matched route "example_item".

 ------------ ---------------------------------------------------------------
  Route        example_item
  Controller   KonradMichalik\RoutingTest\Controller\ExampleController::item
  Parameters   id: 42
 ------------ ---------------------------------------------------------------
```

</details>

### The requirement-mismatch report

One miss gets its own report, because `No route matches` would be misleading: a [case-insensitive route](../usage/path-tolerance.md#case-insensitive-paths) whose path was found but whose `requirements` then rejected a placeholder value.

```text
 [WARNING] Path "/API/Courses/Intro-To-Php" matches route "course_show_by_slug", but the
           value "Intro-To-Php" for parameter "slug" does not satisfy its
           requirement "[a-z-]+".

 ! [NOTE] The route opted into caseInsensitive, which covers the path's literal
 !        segments only. Placeholder values and their requirements stay
 !        case-sensitive.
```

At request time this stays an ordinary `404`: the distinction is a development aid, not something the client is told.

## `routing:lint`

Audits the compiled route metadata for mistakes that are otherwise invisible until something behaves oddly in production: the same read-only, zero-runtime-cost approach as `routing:debug`. It reuses `RouteRegistry`; no new data is collected at compile time.

```bash
vendor/bin/typo3 routing:lint            # human-readable table
vendor/bin/typo3 routing:lint --json     # machine-readable (CI / tooling)
vendor/bin/typo3 routing:lint --strict   # exit 1 when any finding exists, not only error-level ones
```

| Check                                                                     | Severity | Rationale                                                                                                        |
| -------------------------------------------------------------------------- | -------- | ------------------------------------------------------------------------------------------------------------------ |
| Route path with no static prefix (e.g. `/{slug}`)                        | warning  | Opens the [path gate](../configuration.md#path-gate) for every request; the matcher alone then decides                |
| Two routes with an identical path and overlapping methods, equal priority | warning  | Match order follows registration order, which is stable but not something the author controls or can see           |
| A route fully shadowed by an identical-path route at a higher priority   | warning  | Every method it declares is already claimed first: a dead endpoint                                                |
| An `int`-typed path argument with no digits requirement                  | warning  | The path matches, then argument coercion fails, so the client gets `400` where `404` was meant                     |
| A path using inline placeholder syntax (e.g. `{id<\d+>}`)               | warning  | Rejected at build time; a container compiled before that guard binds the argument from the query/body instead of the path |
| A `FrontendUserAuthenticator`/`BackendUserAuthenticator` route accepting `POST`, `PUT`, `PATCH`, `DELETE` or any method, without [`#[RequireRequestToken]`](../usage/request-token.md) | warning  | Only the SameSite cookie attribute guards it against a cross-site form POST. Custom authenticators are not checked |
| A cached route whose controller takes the request, with [`varyBy`](../usage/caching.md#keying-a-request-taking-route) unset (`[]` is not reported) | warning  | Every unknown query or body parameter (`?x=1`, `utm_*`) writes a new cache entry. Only routes the dispatcher caches (GET, no authenticator). `varyBy` replaces `ignoreParams`, the two exclude each other |
| An exclusive prefix (`ext_conf_template.txt`) with no route inside it    | info     | Turns every path under it into a JSON `404` instead of falling through to page rendering                            |

A clean route set exits `0` with no findings. No check currently reaches `error` severity: until one does, `--strict` is the only way to fail a CI build on a finding; without it, the command always exits `0` unless a future error-level check fires.

```text
 [OK] No findings. The registered routes look clean.
```

## `routing:openapi`

Exports all registered attribute routes as an [OpenAPI 3.1](https://spec.openapis.org/oas/v3.1.0) document. What it derives from the attributes is described in [OpenAPI export](../usage/openapi.md).

```bash
vendor/bin/typo3 routing:openapi                 # compact JSON to stdout
vendor/bin/typo3 routing:openapi --pretty        # pretty-printed
vendor/bin/typo3 routing:openapi --pretty > openapi.json
```

| Option              | Effect                                                            |
| ------------------- | ----------------------------------------------------------------- |
| `--title=…`         | API title (default `TYPO3 Routing API`)                           |
| `--api-version=…`   | API version (default `1.0.0`)                                     |
| `--server=…`        | Server base URL; omitted by default, which per the OpenAPI spec means `/`. That is correct because route paths are exported in full |
| `--pretty`          | Pretty-print the JSON                                             |

<details>
<summary>Example output: an excerpt with one path, exported with a custom title and version</summary>

```json
{
    "openapi": "3.1.0",
    "info": {
        "title": "Course API",
        "version": "2.0.0"
    },
    "paths": {
        "/api/example/item/{id}": {
            "get": {
                "operationId": "example_item",
                "tags": [
                    "KonradMichalik\\RoutingTest\\Controller\\ExampleController"
                ],
                "description": "Handled by KonradMichalik\\RoutingTest\\Controller\\ExampleController::item.",
                "parameters": [
                    {
                        "name": "id",
                        "in": "path",
                        "required": true,
                        "schema": {
                            "type": "integer"
                        }
                    }
                ],
                "responses": {
                    "200": {
                        "description": "Successful response"
                    },
                    "400": {
                        "description": "Bad Request (missing or invalid parameter)",
                        "content": {
                            "application/problem+json": {
                                "schema": {
                                    "$ref": "#/components/schemas/Error"
                                }
                            }
                        }
                    },
                    "404": {
                        "description": "Not Found",
                        "content": {
                            "application/problem+json": {
                                "schema": {
                                    "$ref": "#/components/schemas/Error"
                                }
                            }
                        }
                    },
                    "405": {
                        "description": "Method Not Allowed",
                        "content": {
                            "application/problem+json": {
                                "schema": {
                                    "$ref": "#/components/schemas/Error"
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}
```

</details>
