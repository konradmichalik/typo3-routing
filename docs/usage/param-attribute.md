[Docs](../README.md) › [Usage](../usage.md) › [Typed controller arguments](arguments.md) › Overriding the source with `#[Param]`

# Overriding the source with `#[Param]`

By default the lookup key is the parameter name and the source is auto-derived. The [`#[Param]`](../../Classes/Attribute/Param.php) attribute overrides these, and can state the parameter's constraint next to the parameter itself:

| Argument      | Description                                                            |
|---------------|------------------------------------------------------------------------|
| `name`        | Read a different input/path key than the parameter name.               |
| `source`      | Pin the source: `path`, `query`, `body` (form or JSON), or `input` (query + body). |
| `requirement` | Regex the value must satisfy, equivalent to a [`requirements`](../reference/route-requirements.md) entry on the `#[Route]`. |
| `description` | Human-readable summary of the parameter, surfaced in the [OpenAPI export](openapi.md). |
| `min`, `max`  | Inclusive range of an `int` or `float` parameter. See [Value constraints](#value-constraints). |
| `minLength`, `maxLength` | Inclusive length of a `string` parameter, in characters. See [Value constraints](#value-constraints). |

```php
use KonradMichalik\Typo3Routing\Attribute\Param;

#[Route(path: '/api/search', name: 'search')]
public function search(
    #[Param(name: 'q')] string $term,        // reads ?q=… into $term
    #[Param(source: 'body')] int $page = 1,  // only from the request body (form or JSON)
): ResponseInterface {
    // …
}
```

## Declaring the constraint at the parameter

A `requirement` is folded into the route's `requirements` at build time, keyed by the **wire name**: so with `#[Param(name: 'q', requirement: '\w+')] string $term` the constraint lands under `q`, not `term`. Enforcement, `routing:debug` and the OpenAPI export are therefore identical to declaring it on the `#[Route]`; only the place you write it differs.

The reason to prefer it is that a `#[Param]` also carries the parameter's **PHP default** into the route:

```php
// Equivalent to requirements: ['page' => '\d+'], defaults: ['page' => 1] on the #[Route] —
// but the signature now states the optionality itself.
#[Route(path: '/api/blog/{page}', name: 'blog')]
public function blog(#[Param(requirement: '\d+')] int $page = 1): ResponseInterface { /* … */ }
```

Two rules follow from this:

- **A parameter with a `#[Param]` requirement *and* a PHP default is optional but still constrained.** A missing value falls back to the default instead of yielding a `400`; a value that *is* present is still checked against the regex. On the `#[Route]` a non-path requirement is always mandatory, so this combination can only be expressed here. Only the `#[Param]`'s own requirement is relaxed: `#[Route(requirements: ['page' => '\d+'])]` on `int $page = 1` stays mandatory, PHP default or not.
- **Only `#[Param]`-carrying parameters contribute.** A parameter without the attribute behaves exactly as before: a PHP default alone never makes a path placeholder optional.

`name` is resolved *before* the source is inferred, so the lookup key decides where the value comes from: `#[Param(name: 'page')] int $number` on a `/api/blog/{page}` route reads the **path** placeholder, and its default is hoisted like any other.

## Documenting the parameter

`description` is the per-parameter counterpart to `#[Route(description:)]`, which summarises the *operation*. It reaches the OpenAPI document as the parameter's `description`, or, for a body parameter, as the `description` of its property in the request-body schema. Parameters without one stay free of the key entirely.

```php
#[Route(path: '/api/courses', name: 'courses_filter')]
public function filter(
    #[Param(requirement: '\d+', description: 'Page number, 1-based.')] int $page = 1,
): ResponseInterface { /* … */ }
```

## Value constraints

`min`/`max` bound a number and `minLength`/`maxLength` bound the length of a string, so range and length checks no longer have to be repeated in every controller:

```php
#[Route(path: '/api/courses', name: 'courses_search')]
public function search(
    #[Param(min: 1, max: 100)] int $limit = 20,
    #[Param(name: 'q', minLength: 2, maxLength: 200)] ?string $term = null,
): ResponseInterface { /* … */ }
```

- **Checked before the controller is called**, on the value after type coercion: `?limit=010` is compared as `10`. A value outside the bounds answers `400` with the same problem response as a value that cannot be coerced, naming the wire parameter (`Invalid value for parameter: q`). All bounds are inclusive.
- **Length counts characters, not bytes** (`mb_strlen`): `äöü` has a length of 3.
- **A number that overflows to infinity never passes a range**: `?ratio=1e999` on `#[Param(min: 0)] float $ratio` is a `400`.
- **Only a received value is checked at request time.** A missing or empty parameter falls back to its PHP default unchecked, so `string $q = ''` with `minLength: 2` accepts both a missing `q` and an empty `?q=`. A path placeholder is the exception, see below.
- **Path placeholders answer `400` too.** A `requirement` decides whether the route matches at all, so its violation is a `404`. A constraint is checked once the route is known, like the type of the value, so `/api/blog/0` with `#[Param(min: 1)] int $page` is a `400`, the same as `/api/blog/abc` for an `int $page` without a requirement.
- **A variadic is checked per element**: `#[Param(min: 1)] int ...$ids` rejects `?ids[]=3&ids[]=0`.
- **`routing:debug <route>`** lists them in the argument's line (`$limit (int, from input, min: 1, max: 100)`), and `getArguments()` reports them as optional keys for [consumers of the metadata API](../extending.md).
- **The [OpenAPI export](openapi.md)** states them as `minimum`, `maximum`, `minLength` and `maxLength` on the schema of the path or query parameter, or of the request-body property.

Rejected at build time, so the route definition never contradicts itself:

- A key **constrained** on both the method's `#[Route]` and a `#[Param]`, or **defaulted** on both: the two could disagree, and the `#[Param]` would silently win. A *class-level* `#[Route]` requirement or default is only a base and stays overridable.
- `requirement: ''` on a defaulted parameter; `''` means "must be present", which the default contradicts.
- A default on a placeholder that is not at the end of the path: only a trailing placeholder can become optional, so the default would be silently inert.
- `min`/`max` on anything but an `int` or `float` parameter, and `minLength`/`maxLength` on anything but a `string` parameter. Untyped and `mixed` parameters, backed enums and entities have no single value to compare, so a constraint there is rejected rather than ignored.
- `min` greater than `max`, `minLength` greater than `maxLength`, or a negative length: no value could pass.
- A `min` or `max` of `INF`, `-INF` or `NAN`: it bounds nothing and cannot be exported to JSON.
- A float `min` or `max` on an `int` parameter, even a whole number like `5.0`. `min: 1.1, max: 1.9` holds no integer, and a float beyond 2^53 cannot be compared exactly. Write the bound as an int.
- A parameter a controller argument reads (query, body, input or variadic) listed in [`#[Cache(ignoreParams:)]`](caching.md), constrained or not. The cache answers before the argument is resolved, so every value would get the first cached response, and an invalid value the cached `200`.
- A PHP default outside the bounds on a path or host placeholder, such as `/list/{limit}` with `#[Param(max: 100)] int $limit = 500`. The router fills a left-out segment with the default, which would then answer `400`. The same applies to a `#[Route(defaults:)]` entry for that placeholder, on the method or the class.
