# Reference

Every attribute and console command, with its parameters, options and defaults.

| Page | What's inside |
|------|---------------|
| [The `#[Route]` attribute](reference/route-attribute.md) | Every parameter at a glance, plus `requirements`, priority, optional placeholders, description and the matched route name |
| [Attributes](reference/attributes.md) | `#[Param]`, `#[Authenticate]`, `#[RequireRequestToken]`, `#[Cors]`, `#[RateLimit]`, `#[Cache]`, `#[InvalidatesCache]`, `#[DeprecatedRoute]` and `#[Returns]` with their parameters |
| [Console commands](reference/commands.md) | `routing:debug`, `routing:match`, `routing:lint` and `routing:openapi` |

All four commands read the same compiled registry the dispatcher uses, so what they report is what a request will do.
