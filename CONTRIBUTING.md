# Contributing

Thank you for considering contributing to this project! Every contribution is welcome and helps improve the quality of the project. To ensure a smooth process and maintain high code quality, please follow the steps below.

## Requirements

- [DDEV](https://ddev.readthedocs.io/en/stable/)

## Preparation

```bash
# Clone repository
git clone https://github.com/konradmichalik/typo3-routing.git
cd typo3-routing

# Start the project with DDEV
ddev start

# Install dependencies
ddev composer install
```

## Run linters

```bash
# All linters
ddev composer cgl lint

# Specific linters
ddev composer cgl lint:composer
ddev composer cgl lint:editorconfig
ddev composer cgl lint:language
ddev composer cgl lint:php

# Fix all CGL issues
ddev composer cgl fix

# Fix specific CGL issues
ddev composer cgl fix:composer
ddev composer cgl fix:editorconfig
ddev composer cgl fix:php
```

## Run static code analysis

```bash
# All static code analyzers
ddev composer cgl sca

# Specific static code analyzers
ddev composer cgl sca:php

# Composer dependency analysis
ddev composer cgl analyze
```

## Run migrations

```bash
# Rector, dry run first
ddev composer cgl migration:rector -- --dry-run
ddev composer cgl migration
```

## Run tests

```bash
# Unit tests
ddev composer test:unit

# Functional tests
ddev composer test:functional

# Full suite with code coverage
ddev composer test:coverage
```

Coverage uses pcov, which `.ddev/config.yaml` installs.

## TYPO3 Setup

For testing the extension, you need to set up the TYPO3 instances.

```bash
# Install all TYPO3 versions, which are supported by the extension
ddev install all

# Or install specific TYPO3 versions
ddev install 13
ddev install 14

# Open the overview page
ddev launch

# Run TYPO3 specific commands
ddev 14 typo3 cache:flush
ddev all typo3 database:updateschema
```

## Performance benchmark

To check whether attribute routing is meaningfully slower than a conventional middleware, the `routing_benchmark` fixture extension exposes matched endpoint pairs: one served by `typo3-routing` (`/api/bench/routing/*`), one by a hand-rolled PSR-15 middleware (`/api/bench/plain/*`) that returns byte-for-byte identical responses. Server-side timings are recorded by [`konradmichalik/typo3-request-profiler`][2] (pinned to `dev-main` until the `TYPO3_REQUEST_PROFILER_FORCE` opt-in is released) and aggregated into a comparison table.

```bash
# Install an instance (profiler + benchmark fixture are pulled in automatically)
ddev install 13

# Run the benchmark (default 50 requests per endpoint)
ddev benchmark            # lowest supported version
ddev benchmark 13 100     # version 13, 100 requests per endpoint
```

Each scenario (no arguments, path parameter, query parameter, entity resolution) is run interleaved after a warmup, then `timing.total_ms` is reported per variant with the routing-vs-plain delta. The dispatch overhead is in the order of ~0.1-0.3 ms per request, negligible against a full frontend request, so the large percentage delta on the cheaper scenarios is an artifact of the near-zero plain-middleware baseline. The entity-resolution scenario's plain counterpart performs the same `PersistenceManagerInterface::getObjectByIdentifier()` lookup as the routing side, so that comparison isolates dispatch overhead from the DB round trip; its delta lands in the same absolute range as the scalar scenarios, showing entity resolution adds no disproportionate cost beyond typo3-routing's normal argument-resolution overhead.

## Submit a pull request

After completing your work, **open a pull request** and provide a description of your changes. Ideally, your PR should reference an issue that explains the problem you are addressing. Update the matching page in [docs/](docs/README.md) in the same pull request when a change affects an attribute, a console command, a setting or an extension point.

All mentioned code quality tools will run automatically on every pull request. For more details, see the relevant [workflows][1].

[1]: .github/workflows
[2]: https://github.com/konradmichalik/typo3-request-profiler
