<div align="center">

![Extension icon](Resources/Public/Icons/Extension.png)

# TYPO3 extension `typo3_routing`

[![Latest Stable Version](https://typo3-badges.dev/badge/typo3_routing/version/shields.svg)](https://extensions.typo3.org/extension/typo3_routing)
[![Supported TYPO3 versions](https://typo3-badges.dev/badge/typo3_routing/typo3/shields.svg)](https://extensions.typo3.org/extension/typo3_routing)
[![Supported PHP Versions](https://img.shields.io/packagist/dependency-v/konradmichalik/typo3-routing/php?logo=php)](https://packagist.org/packages/konradmichalik/typo3-routing)
[![Coverage](https://coveralls.io/repos/github/konradmichalik/typo3-routing/badge.svg?branch=main)](https://coveralls.io/github/konradmichalik/typo3-routing)
[![CGL](https://img.shields.io/github/actions/workflow/status/konradmichalik/typo3-routing/cgl.yml?label=cgl&logo=github)](https://github.com/konradmichalik/typo3-routing/actions/workflows/cgl.yml)
[![Tests](https://img.shields.io/github/actions/workflow/status/konradmichalik/typo3-routing/tests.yml?label=tests&logo=github)](https://github.com/konradmichalik/typo3-routing/actions/workflows/tests.yml)
[![License](https://poser.pugx.org/konradmichalik/typo3-routing/license)](LICENSE.md)

</div>

This extension lets you register **frontend endpoints via PHP attributes** on controller methods — the path, its typed arguments and its caching, rate limiting, authentication and CORS policy all declared where the endpoint lives. It is response-format agnostic: return JSON, HTML, XML, or a download.

The frontend has no equivalent to the backend-only [`Configuration/Backend/AjaxRoutes.php`](https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/ApiOverview/Backend/Ajax.html); closing that gap is where this extension started, though a `#[Route]` today carries considerably more than a path-to-controller mapping.

> [!NOTE]
> The goal is a familiar, Symfony-Routing-like developer experience: declare a frontend endpoint with a single `#[Route]` attribute instead of wiring a custom middleware and duplicating the path across PHP and JavaScript.

## ✨ Features

- [**Attribute routing**](docs/routes/route-attribute.md): declare an endpoint with `#[Route]` on a controller method, grouped by a class-level prefix if needed
- [**Typed arguments**](docs/routes/arguments.md): methods receive type-cast path, query and body values, with optional value constraints
- [**URL generation**](docs/routes/url-generation.md): a Fluid ViewHelper and a PHP generator, so a path lives in one place
- [**Opt-in route features**](docs/features/README.md): caching, rate limiting, authentication with CSRF protection, and CORS, each as its own attribute
- [**Tooling**](docs/operating/commands.md): `routing:debug` lists and audits every route, `routing:openapi` exports an OpenAPI 3.1 document

## 🔥 Installation

### Requirements

* TYPO3 13.4 LTS or 14.x
* PHP 8.2, 8.3, 8.4, 8.5, or 8.6

### Composer

[![Packagist](https://img.shields.io/packagist/v/konradmichalik/typo3-routing?label=version&logo=packagist)](https://packagist.org/packages/konradmichalik/typo3-routing)
[![Packagist Downloads](https://img.shields.io/packagist/dt/konradmichalik/typo3-routing?color=brightgreen)](https://packagist.org/packages/konradmichalik/typo3-routing)

```bash
composer require konradmichalik/typo3-routing
```

### TER

[![TER version](https://typo3-badges.dev/badge/typo3_routing/version/shields.svg)](https://extensions.typo3.org/extension/typo3_routing)
[![TER downloads](https://typo3-badges.dev/badge/typo3_routing/downloads/shields.svg)](https://extensions.typo3.org/extension/typo3_routing)

Download the zip file from [TYPO3 extension repository (TER)](https://extensions.typo3.org/extension/typo3_routing).

## 🚀 Quick start

Implement [`RouteControllerInterface`](Classes/Routing/RouteControllerInterface.php), register the controller as a service, and annotate a public method with `#[Route]`:

```php
use KonradMichalik\Typo3Routing\Attribute\Route;
use KonradMichalik\Typo3Routing\Routing\RouteControllerInterface;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\JsonResponse;

final readonly class CourseSearchController implements RouteControllerInterface
{
    #[Route(path: '/api/course-search/count', name: 'course_search_count')]
    public function count(): ResponseInterface
    {
        return new JsonResponse(['count' => 42]);
    }
}
```

That's it: `GET /api/course-search/count` now returns your JSON.

Everything else is opt-in on top of that. A route can take typed arguments, validate input, cache its response, and throttle clients, all declared with attributes, while the controller stays plain:

```php
use Symfony\Component\Routing\Requirement\Requirement;

#[Route(path: '/api/courses/{id}', name: 'course_show', requirements: ['id' => Requirement::DIGITS])]
#[Cache(lifetime: 3600, tags: ['tx_courses_domain_model_course'])]
#[RateLimit(limit: 60, interval: '1 minute')]
public function show(int $id, int $page = 1): ResponseInterface
{
    // $id  ← path placeholder, cast to int (404 if not digits)
    // $page ← ?page=… query param, defaults to 1
    return new JsonResponse(/* … */);
}
```

See [The `#[Route]` attribute](docs/routes/route-attribute.md) for the full reference and [Typed controller arguments](docs/routes/arguments.md) for how the signature is fed.

## 📚 Documentation

Full documentation lives in [`docs/`](docs/README.md), grouped into four parts. The performance figures have a row of their own:

| Part | What's inside |
|------|---------------|
| [Defining routes](docs/routes/README.md) | The `#[Route]` attribute, route groups, typed controller arguments, and URL generation — the only part you need to ship an endpoint |
| [Route features](docs/features/README.md) | The opt-in attributes: `#[Authenticate]`, `#[Cache]`, `#[RateLimit]`, `#[Cors]`, and how they interact |
| [Operating it](docs/operating/README.md) | Every extension setting, the `routing:debug`, `routing:match` and `routing:lint` commands, and the OpenAPI export |
| [Background](docs/background/README.md) | How it compares to the alternatives, how it works underneath, measured performance, and the `@api` surface for tooling |
| [Performance](docs/background/performance.md) | About 0.63 ms per matched request compared to a hand-written middleware, about 0.19 ms on an ordinary page request, and how to reproduce both |

> [!TIP]
> Want to expose these routes to AI agents/MCP clients? <img src="https://github.com/konradmichalik/typo3-routing-mcp/raw/main/Resources/Public/Icons/Extension.png?raw=true" width="16" height="16" alt=""> [`typo3-routing-mcp`](https://github.com/konradmichalik/typo3-routing-mcp) adds a `#[McpTool]` attribute next to an existing `#[Route]` and serves it over Streamable HTTP.

> [!TIP]
> Consuming APIs instead of offering endpoints? <img src="https://github.com/konradmichalik/typo3-outbound/raw/main/Resources/Public/Icons/Extension.png?raw=true" width="16" height="16" alt=""> [`typo3-outbound`](https://github.com/konradmichalik/typo3-outbound) describes external APIs as PHP interfaces with attributes.

## 🧑‍💻 Contributing

Please have a look at [`CONTRIBUTING.md`](CONTRIBUTING.md).

## ⭐ License

This project is licensed under [GNU General Public License 2.0 (or later)](LICENSE.md).
