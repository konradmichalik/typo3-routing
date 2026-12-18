# AGENTS.md

Guidance for coding agents working in this repository.

## Project overview

TYPO3 extension `typo3_routing` (`konradmichalik/typo3-routing`). It registers frontend endpoints via PHP attributes on controller methods, the attribute-based counterpart to the backend-only `Configuration/Backend/AjaxRoutes.php`. Response-format agnostic (JSON, HTML, XML, downloads).

- Extension key: `typo3_routing` (not `routing`, to avoid a clash with core page routing)
- Namespace: `KonradMichalik\Typo3Routing\`
- PHP: `~8.2 || ~8.3 || ~8.4 || ~8.5 || ~8.6`
- TYPO3: `^13.4 || ^14.0`

## Structure

- `Classes/Attribute/`: `#[Route]` (repeatable), `#[Authenticate]`, `#[Cache]`, `#[InvalidatesCache]`, `#[Cors]`, `#[RateLimit]`, `#[Param]`, `#[Returns]`, `#[RequireRequestToken]`, `#[DeprecatedRoute]`
- `Classes/DependencyInjection/RouteCompilerPass`: reflects `#[Route]` attributes of `RouteControllerInterface` services at container compile time into a plain array injected into `RouteRegistry`. Duplicate route names fail the build
- `Classes/Routing/`: `RouteRegistry`, `RouteMatcher` (trailing-slash retry, opt-in case-insensitive matching, scheme redirects), `PathPrefixGate`, `RouteControllerInterface`
- `Classes/Middleware/RouteDispatcher`: frontend middleware. Order: path gate, match (routes invisible by `env`, `sites` or `languages` are left out by `RouteMatcher`, checked in `SiteLanguageScope`), rate limit, response cache, dispatch. Registered in `Configuration/RequestMiddlewares.php` after `typo3/cms-frontend/site` and before `typo3/cms-frontend/page-resolver`
- `Classes/Http/`: base-path resolving, URL generation, CORS, error responses, conditional GET
- `Classes/Event/`: `UnmatchedRouteResponseEvent`, PSR-14, lets a listener replace the dispatcher's own 404
- `Classes/Authentication/`, `Classes/Cache/`, `Classes/RateLimit/`, `Classes/OpenApi/`, `Classes/Command/`, `Classes/ViewHelpers/`, `Classes/Controller/`
- `Configuration/`: `Services.php` (registers the compiler pass), `Services.yaml` (`RouteDispatcher` and `RouteUrlGenerator` are public), `RequestMiddlewares.php`
- `ext_conf_template.txt`: all extension settings, documented in `docs/configuration.md`
- `docs/`: user documentation on the repo-docs chapter catalog (usage, configuration, reference, extending, background), indexed in `docs/README.md`. A change to an attribute, command, setting or `@api` class updates its page in the same commit
- `.ddev/`: managed by the DDEV add-on `konradmichalik/ddev-typo3-multi-version-extension`, never edited by hand
- `Tests/Unit/`, `Tests/Functional/`: PHPUnit tests, fixture extensions `routing_test` and `routing_benchmark` under `Tests/Functional/Fixtures/Extensions/`
- `Tests/CGL/`: isolated Composer project with the code style and analysis tooling. Its `composer.lock` is committed and updated by Renovate, so tool releases only reach CI through a Renovate PR

Routes are discovered at container compile time. There is no runtime scanning and no second cache, invalidation rides on the DI container cache. Route definitions are injected as a plain array so they bake into the compiled container.

Gotchas:

- Discovery reflects the concrete controller. Attributes on an abstract parent's methods are inherited, but PHP drops method attributes on an override. An override that repeats `#[Route]` without the parent's `#[Authenticate]` becomes a public endpoint, the compiler pass cannot detect that
- Class-level attributes are never inherited, `CompilerWarnings::warnIfClassAttributesAreNotInherited()` warns at build time when a parent class declares one the concrete controller does not repeat
- The EditorConfig step needs `.git` visible in the container. After `git init`, run `ddev restart`

## Development commands

Requires [DDEV](https://ddev.readthedocs.io/en/stable/). Quality tools live in `Tests/CGL/`, invoked via `ddev cgl` or `composer cgl`.

```bash
ddev start
ddev cgl lint                  # Composer, EditorConfig, language files, PHP CS Fixer
ddev cgl fix                   # auto-fix
ddev cgl sca                   # PHPStan
ddev cgl migration             # Rector
ddev cgl analyze               # missing and unused Composer dependencies

ddev install all               # real TYPO3 13 and 14 instances under .Build/<version>
ddev 14 typo3 routing:debug    # TYPO3 CLI in one instance
```

## Testing

```bash
ddev composer test             # unit and functional tests, no coverage
ddev composer test:coverage    # both suites with coverage (pcov), merged by phpcov into .Build/coverage/clover.xml
ddev composer test:unit        # unit tests only
ddev composer test:functional  # functional tests only
```

Functional tests use SQLite unless `typo3DatabaseDriver` is set in the environment. Both PHPUnit configs fail on warnings and risky tests. Unit tests use `konradmichalik/ttt`, registered as PHPUnit extension in `phpunit.xml` only, not in `phpunit.functional.xml`. The unit bootstrap `Tests/Unit/UnitTestsBootstrap.php` initializes the TYPO3 `Environment` once per process.

CI runs PHPUnit through a reusable workflow on PHP 8.2 to 8.6, TYPO3 13.4 and 14.3, with highest and lowest dependencies, unit and functional tests in every job. It also runs CGL (PHPStan against the locked TYPO3 13.4 and against 14.3), a security workflow and OpenSSF Scorecard.

Translation files and keys are checked by `ddev composer lint:translations` (`move-elevator/typo3-translation-validator`, validation errors, orphans and missing references fail the run). The validator is not in `composer.json`: `.github/workflows/translations.yml` calls the reusable translations workflow, which installs it in CI. Locally add it first with `ddev composer config allow-plugins.move-elevator/composer-translation-validator true` and `ddev composer require --dev move-elevator/typo3-translation-validator`, and restore `composer.json` and `composer.lock` afterwards.

## Code style and static analysis

- PHPStan level 8 with `phpstan-typo3-preset` (`Tests/CGL/phpstan.neon`). Custom request attributes need a `requestGetAttributeMapping` entry. Exceptions go below the marked line with a comment, the baseline is a last resort
- Dead code detection (`shipmonk/dead-code-detector` with `konradmichalik/phpstan-typo3-dead-code`) runs inside `ddev cgl sca`, usages in tests do not count. Public API that nothing in the repository calls needs `@api`. `#[Route]` targets are unknown to the detector and need a scoped ignore (identifier and path) with a reason below the marked line in `Tests/CGL/phpstan.neon`. `sca:php` loads `Tests/CGL/phpstan-autoload.php`, the project autoloader plus a stand-in parent for the deliberately broken `Tests/Support/Broken` classes
- The ttt PHPStan rule `ttt.directGlobalState` (`Tests/CGL/phpstan.neon`) flags direct changes of `$GLOBALS`, `putenv()` and singletons in unit tests. Use the ttt attribute instead. Where the value is no constant expression, ignore the identifier with a reason
- PHP CS Fixer with `konradmichalik/php-cs-fixer-preset` (`Tests/CGL/.php-cs-fixer.php`). It generates the license header, run `ddev cgl fix:php`
- Rector for TYPO3 and PHP 8.2 modernization (`Tests/CGL/rector.php`)
- `declare(strict_types=1)` everywhere, `final readonly` where sensible
- Keep 100% line coverage
- Read the current time from the injected `Context` (`$this->context->getAspect('date')`). `time()`, `date()` without a timestamp and `new DateTimeImmutable()` without an argument are disallowed in `Classes/`. Tests that reach such code need `#[FreezeTime]` from ttt
- New exception codes are `1750000xxx`. Take the next number above the highest one on `main` and in open pull requests; `ExceptionCodeUniquenessTest` fails on any ten-digit code used twice, `konradmichalik/phpstan-exception-codes` on any `throw` without a code between `1000000000` and `2147483647`

## Git workflow

- Branch from `main`, open a pull request
- Commit format: `<type>: <description>` with type one of feat, fix, refactor, docs, test, chore, perf, ci
- The type is mandatory on commits and on PR titles. `.github/workflows/pr-labels.yml` turns it into a label and `.github/release.yml` sorts the generated release notes by it: `feat` and `perf` are Improved, `fix` is Fixed, `docs` is Documentation, `chore(deps)` is Dependencies, `refactor`, `test`, `ci` and `chore` are Changed. Other types end up in Other changes. The scope `security` (`fix(security):`) marks a security fix, a `!` (`feat!:`) a breaking change
- No co-author trailers
