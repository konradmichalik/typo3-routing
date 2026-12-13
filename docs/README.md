# Documentation

Everything about `typo3_routing` beyond the README, one chapter per kind of question.

| Chapter | What's inside |
|---------|---------------|
| [Usage](usage.md) | Declaring routes, typed arguments, URL generation, authentication, caching, rate limiting, CORS and the OpenAPI export |
| [Configuration](configuration.md) | Every extension setting: path gate, trailing slashes, exclusive prefixes, environment-bound routes, middleware placement |
| [Reference](reference.md) | `#[Route]` and every other attribute with its parameters, and the four console commands |
| [Extending](extending.md) | Reading compiled routes through `RouteRegistry`, invoking a route without HTTP, the JSON Schema per argument, and the BC promise |
| [Background](background.md) | How it compares, how it works, where route features take effect, and measured performance |

New here? [Define a route](usage.md#define-a-route) is all you need to ship an endpoint. Every other page is opt-in, and no setting in [Configuration](configuration.md) is required.
