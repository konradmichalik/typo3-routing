# Background

Why the extension works the way it does; nothing here is needed to use it.

| Page | What's inside |
|------|---------------|
| [How it compares](background/comparison.md) | When to reach for this versus `AjaxRoutes`, custom middleware, `eID`, or Extbase plugins |
| [How it works](background/how-it-works.md) | Compile-time discovery, the runtime dispatch pipeline step by step, and the response contract every route shares |
| [Performance](background/performance.md) | What a matched route costs against a hand-written middleware, what an unrelated page request costs, and how to reproduce both |
| [Route features](background/route-features.md) | Where authentication, rate limiting, caching and CORS take effect in the pipeline, how they interact, and which are inheritable |

The short version: routes are compiled into the DI container once, a matched request costs about 0.63 ms more than a hand-written middleware, an unrelated page request costs about 0.19 ms (nearly all of it building the middleware, not routing), and `RouteRegistry` is a supported API that satellite packages can build on (see [Extending](extending.md)).
