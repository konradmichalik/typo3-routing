# Documentation

Four groups, roughly in the order you meet them: declare a route, add the behaviour it needs, run it in an installation, understand what it does underneath.

New here? [Defining routes](usage.md) is the only group you need to read to ship an endpoint. Everything in [Route features](background/route-features.md) is opt-in, and [Configuration](configuration.md) has no required setting.

## [Defining routes](usage.md)

The everyday surface: what you write on a controller to make an endpoint exist.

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
