[Docs](../README.md) › [Reference](../reference.md) › [The `#[Route]` attribute](route-attribute.md) › Requirements

# Route requirements

`requirements` constrains parameters by name, with two enforcement layers depending on where the parameter lives:

- **Path placeholders** (a name that appears as `{name}` in the path) are enforced by the **matcher**: a violating path is treated as no match → **404**.
- **Any other name** is a required **query or POST-body** parameter, validated at **dispatch**: missing or format-violating → **400**, before your controller runs. (`''` means presence only.) When both the query and the body carry the name, each value must match.

A constraint can equivalently be written on the parameter itself with [`#[Param(requirement:)]`](../usage/param-attribute.md#declaring-the-constraint-at-the-parameter), which additionally allows an *optional but constrained* parameter.

```php
#[Route(
    path: '/api/item/{id}',
    name: 'item_show',
    // {id} → matcher (404 if not digits); q → required query/body param (400 if missing or not digits)
    requirements: ['id' => '\d+', 'q' => '\d+'],
)]
public function show(int $id, int $q): ResponseInterface
{
    // $id and $q arrive type-cast and validated — no manual reading from the request.
    // …
}
```

## Named requirement patterns

Common patterns are available as named constants on Symfony's `Requirement` enum: already bundled with this extension via `symfony/routing`, so there is nothing extra to install:

```php
use KonradMichalik\Typo3Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[Route(
    path: '/api/item/{id}',
    name: 'item_show',
    requirements: ['id' => Requirement::DIGITS],
)]
```

| Constant                 | Matches                                            |
|--------------------------|----------------------------------------------------|
| `Requirement::DIGITS`    | One or more digits (`0`, `42`, `007`).             |
| `Requirement::POSITIVE_INT` | A positive integer without leading zeros (`1`, `42`). |
| `Requirement::ASCII_SLUG`   | A hyphenated ASCII slug (`my-article-title`).   |
| `Requirement::UUID`      | Any RFC 4122 UUID.                                 |
| `Requirement::UID_BASE58`   | A base58-encoded UID (e.g. a Symfony `Ulid`/`Uuid` in short form). |
| `Requirement::DATE_YMD`  | A `YYYY-MM-DD` date.                               |
| `Requirement::CATCH_ALL` | Everything, including slashes (`.+`).              |

Any plain regex string still works, so the enum is opt-in and freely mixable: `['id' => Requirement::DIGITS, 'q' => '']`.

## Inline placeholder syntax

Symfony's inline placeholder forms are deliberately **not** supported and are rejected at container build time:

| Inline form   | What it means in Symfony                                              | Write instead                                                                             |
| ------------- | --------------------------------------------------------------------- | ----------------------------------------------------------------------------------------- |
| `{id<\d+>}`   | Inline requirement                                                    | `requirements: ['id' => '\d+']`                                                            |
| `{page?1}`    | Inline default                                                        | `defaults: ['page' => 1]`                                                                 |
| `{!page}`     | "Important" parameter, always kept in generated URLs                  | No equivalent: drop the `!`                                                                |
| `{user:id}`   | Inline entity mapping                                                 | Type-hint the entity on the parameter, see [Typed controller arguments](../usage/arguments.md)     |

They compile and match, but argument binding only recognises the plain `{name}` form, so the controller argument would silently be read from the query or body instead of the path. Rather than parse the same information a second time, a path containing one raises a `LogicException` naming the route and the offending fragment. Every entry in [`legacyPaths`](../usage/route-lifecycle.md#legacy-paths-for-renamed-routes) is checked the same way, since a legacy path becomes a route of its own and binds its arguments through the same resolver. For a container compiled before this guard existed, [`routing:lint`](commands.md#routinglint) reports the same thing as `unsupported-placeholder-syntax` without a rebuild.
