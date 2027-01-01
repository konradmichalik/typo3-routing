<?php

declare(strict_types=1);

/*
 * This file is part of the "typo3_routing" TYPO3 CMS extension.
 *
 * (c) 2026-2027 Konrad Michalik <hej@konradmichalik.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Standalone benchmark runner. Fires matched routing/plain endpoint pairs against a running
 * TYPO3 frontend and aggregates the per-request `timing.total_ms` recorded by
 * konradmichalik/typo3-request-profiler. Invoked by the `ddev benchmark` command.
 *
 * Usage: php benchmark.php <baseUrl> <count> <profilesDir>
 */

// A function-scope `global` is always defined for PHPStan, unlike the bare $argv of the script scope.
$arguments = (static function (): array {
    global $argv;

    return $argv;
})();
if (count($arguments) < 4) {
    fwrite(\STDERR, "Usage: php benchmark.php <baseUrl> <count> <profilesDir>\n");
    exit(1);
}

$baseUrl = rtrim($arguments[1], '/');
$count = max(1, (int) $arguments[2]);
$profilesDir = $arguments[3];
$warmup = 5;

/*
 * Matched scenario pairs: each routing endpoint has a byte-for-byte identical plain counterpart.
 * The only difference is how the request is dispatched. 'status' is the HTTP status both variants are
 * expected to answer with, defaulting to 200; it sits on the scenario rather than the variant because
 * a pair that redirects always redirects on both sides, that being the point of the pairing.
 */
$scenarios = [
    'noop (no arguments)' => [
        'routing' => '/api/bench/routing/noop',
        'plain' => '/api/bench/plain/noop',
    ],
    'path parameter {id}' => [
        'routing' => '/api/bench/routing/item/42',
        'plain' => '/api/bench/plain/item/42',
    ],
    'query parameter ?q' => [
        'routing' => '/api/bench/routing/search?q=42',
        'plain' => '/api/bench/plain/search?q=42',
    ],
    'entity resolution {item}' => [
        'routing' => '/api/bench/routing/entity/1',
        'plain' => '/api/bench/plain/entity/1',
    ],
    // Two requests against one declaration. The exact-casing row answers "does the opt-in cost
    // anything when it is not needed", the mixed-casing row answers "what does the tolerance cost
    // when it fires". The plain side serves both from a single strcasecmp, so its two rows should
    // come out equal and act as the control for that pair.
    'caseInsensitive (exact)' => [
        'routing' => '/api/bench/routing/ci',
        'plain' => '/api/bench/plain/ci',
    ],
    'caseInsensitive (mixed)' => [
        'routing' => '/API/Bench/Routing/CI',
        'plain' => '/API/Bench/Plain/CI',
    ],
    // v1.2.0: DeprecationHeaders::decorate() stamped on every response of a deprecated route —
    // Deprecation, Sunset, and two Link entries (one resolved through RouteUrlGenerator).
    'DeprecatedRoute' => [
        'routing' => '/api/bench/routing/deprecated',
        'plain' => '/api/bench/plain/deprecated',
    ],
    // v1.2.0: SiteLanguageScope's two in_array() checks, on a route that opted in and is in scope.
    'sites/languages scope' => [
        'routing' => '/api/bench/routing/scoped',
        'plain' => '/api/bench/plain/scoped',
    ],
    // v1.2.0: `canonical: true` requested at its declared path — must cost the same as any other
    // static route, canonicalRedirect() returns immediately on `_canonicalVariant === false`.
    'canonical (exact)' => [
        'routing' => '/api/bench/routing/canonical',
        'plain' => '/api/bench/plain/canonical',
    ],
    // v1.2.0: the same route requested via the tolerated trailing-slash variant — canonicalRedirect()
    // now builds a 308 through RouteUrlGenerator::generate(), against a hand-rolled literal redirect.
    'canonical (redirects)' => [
        'routing' => '/api/bench/routing/canonical/',
        'plain' => '/api/bench/plain/canonical/',
        'status' => 308,
    ],
    // v1.2.0: a legacy path redirecting to its current route (legacyRedirect(), default behaviour).
    'legacyPaths (redirects)' => [
        'routing' => '/api/bench/routing/legacy-old',
        'plain' => '/api/bench/plain/legacy-old',
        'status' => 308,
    ],
    // v1.2.0: `legacyAlias: true` — the old path served directly, legacyRedirect() short-circuits.
    'legacyPaths (alias)' => [
        'routing' => '/api/bench/routing/alias-old',
        'plain' => '/api/bench/plain/alias-old',
    ],
    // #[Cache] on a warm entry (every measured request is a HIT): key built from the coerced `page`
    // plus one cache read, against a hand-rolled key and read. See PlainBenchmarkMiddleware::cached().
    'Cache (hit)' => [
        'routing' => '/api/bench/routing/cached?page=3',
        'plain' => '/api/bench/plain/cached?page=3',
    ],
    // #[RateLimit] far below its limit: one limiter consume per request, against the same work by hand.
    'RateLimit (accepted)' => [
        'routing' => '/api/bench/routing/ratelimited',
        'plain' => '/api/bench/plain/ratelimited',
    ],
];

/**
 * The upfront smoke test (step 1) only proves each endpoint answered 200 once; without re-checking
 * every measured request too, a transient 404 (or any other non-2xx) during the timed loop would
 * silently record that failure's latency as if it were the real endpoint's, corrupting the numbers
 * with no indication anything went wrong.
 */
function request(string $url, int $expectedStatus): void
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        \CURLOPT_RETURNTRANSFER => true,
        \CURLOPT_SSL_VERIFYPEER => false,
        \CURLOPT_SSL_VERIFYHOST => 0,
        \CURLOPT_TIMEOUT => 30,
        \CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if (false === $body || $status !== $expectedStatus) {
        throw new RuntimeException(sprintf('Benchmark request failed for %s: expected HTTP %d, got HTTP %d %s', $url, $expectedStatus, $status, $error), 1000000003);
    }
}

/**
 * @param list<float> $values
 */
function percentile(array $values, float $p): float
{
    if ([] === $values) {
        return 0.0;
    }
    sort($values);
    $index = ($p / 100) * (count($values) - 1);
    $lower = (int) floor($index);
    $upper = (int) ceil($index);
    if ($lower === $upper) {
        return $values[$lower];
    }
    $weight = $index - $lower;

    return $values[$lower] * (1 - $weight) + $values[$upper] * $weight;
}

echo "typo3-routing performance benchmark\n";
echo "  base URL : {$baseUrl}\n";
echo "  requests : {$count} per endpoint ({$warmup} warmup, interleaved)\n";
echo "  profiles : {$profilesDir}\n\n";

// 1. Smoke-test every endpoint and bail early on an unexpected status, otherwise the numbers are
//    meaningless. Most scenarios expect 200; the redirect scenarios expect 308.
foreach ($scenarios as $label => $pair) {
    $expected = $pair['status'] ?? 200;
    foreach (['routing', 'plain'] as $variantName) {
        $ch = curl_init($baseUrl.$pair[$variantName]);
        curl_setopt_array($ch, [
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_SSL_VERIFYPEER => false,
            \CURLOPT_SSL_VERIFYHOST => 0,
            \CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, \CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($expected !== $status) {
            fwrite(\STDERR, "ERROR: {$variantName} endpoint {$pair[$variantName]} returned HTTP {$status}, expected {$expected}.\n");
            fwrite(\STDERR, '       Body: '.substr((string) $body, 0, 300)."\n");
            fwrite(\STDERR, "       Are both fixture extensions installed and caches flushed?\n");
            exit(1);
        }
    }
}

// 2. Clear previous profiles so only this run's requests are aggregated.
if (is_dir($profilesDir)) {
    foreach (glob($profilesDir.'/*.json') ?: [] as $file) {
        @unlink($file);
    }
} else {
    fwrite(\STDERR, "ERROR: profiles directory not found: {$profilesDir}\n");
    fwrite(\STDERR, "       Is konradmichalik/typo3-request-profiler installed and TYPO3_REQUEST_PROFILER_FORCE=1 set?\n");
    exit(1);
}

// 3. Warmup (opcode/realpath caches, autoloader) — not measured.
foreach ($scenarios as $pair) {
    $expected = $pair['status'] ?? 200;
    for ($i = 0; $i < $warmup; ++$i) {
        request($baseUrl.$pair['routing'], $expected);
        request($baseUrl.$pair['plain'], $expected);
    }
}

// Discard warmup profiles too.
foreach (glob($profilesDir.'/*.json') ?: [] as $file) {
    @unlink($file);
}

// 4. Measured run — interleave routing/plain to average out system-load drift.
echo 'Running';
for ($i = 0; $i < $count; ++$i) {
    foreach ($scenarios as $pair) {
        $expected = $pair['status'] ?? 200;
        request($baseUrl.$pair['routing'], $expected);
        request($baseUrl.$pair['plain'], $expected);
    }
    if (0 === $i % 10) {
        echo '.';
    }
}
echo " done.\n\n";

// 5. Aggregate timing.total_ms from the profiles, keyed by request path.
$timingsByPath = [];
foreach (glob($profilesDir.'/*.json') ?: [] as $file) {
    try {
        $data = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        continue;
    }
    if (!is_array($data) || !isset($data['url'], $data['timing']['total_ms'])) {
        continue;
    }
    $path = parse_url((string) $data['url'], \PHP_URL_PATH) ?: '';
    $timingsByPath[$path][] = (float) $data['timing']['total_ms'];
}

/**
 * @param array<string, list<float>> $timingsByPath
 *
 * @return array{n: int, min: float, avg: float, median: float, p95: float, max: float}|null
 */
function statsFor(array $timingsByPath, string $url): ?array
{
    $path = parse_url($url, \PHP_URL_PATH) ?: '';
    if (!isset($timingsByPath[$path]) || [] === $timingsByPath[$path]) {
        return null;
    }
    $values = $timingsByPath[$path];

    return [
        'n' => count($values),
        'min' => min($values),
        'avg' => array_sum($values) / count($values),
        'median' => percentile($values, 50),
        'p95' => percentile($values, 95),
        'max' => max($values),
    ];
}

// 6. Report.
$header = sprintf("%-22s %-8s %8s %8s %8s %8s %8s %8s\n", 'Scenario', 'Variant', 'n', 'min', 'avg', 'median', 'p95', 'max');
echo $header;
echo str_repeat('-', strlen($header))."\n";

$verdicts = [];
foreach ($scenarios as $label => $pair) {
    $routing = statsFor($timingsByPath, $pair['routing']);
    $plain = statsFor($timingsByPath, $pair['plain']);
    foreach (['routing' => $routing, 'plain' => $plain] as $variant => $s) {
        if (null === $s) {
            printf("%-22s %-8s %8s\n", $label, $variant, 'n/a');
            continue;
        }
        printf(
            "%-22s %-8s %8d %7.2f %7.2f %7.2f %7.2f %7.2f\n",
            'routing' === $variant ? $label : '',
            $variant,
            $s['n'],
            $s['min'],
            $s['avg'],
            $s['median'],
            $s['p95'],
            $s['max'],
        );
    }
    if (null !== $routing && null !== $plain) {
        $deltaMedian = $routing['median'] - $plain['median'];
        $pct = $plain['median'] > 0 ? ($deltaMedian / $plain['median']) * 100 : 0.0;
        $verdicts[$label] = [$deltaMedian, $pct];
        printf("%-22s %-8s %8s %7s  Δ median %+.2f ms (%+.1f%%)\n", '', '→', '', '', $deltaMedian, $pct);
    }
    echo "\n";
}

echo "Summary (median routing − plain, lower is closer to a hand-rolled middleware):\n";
foreach ($verdicts as $label => [$delta, $pct]) {
    printf("  %-22s %+.2f ms  (%+.1f%%)\n", $label, $delta, $pct);
}
echo "\nAll timings are server-side wall-clock (timing.total_ms) from typo3-request-profiler.\n";
