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

namespace KonradMichalik\Typo3Routing\Http;

use KonradMichalik\Typo3Routing\Routing\RouteRegistry;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Symfony\Component\Routing\Exception\ExceptionInterface;

use function array_flip;
use function array_intersect_key;
use function gmdate;
use function implode;
use function sprintf;

/**
 * DeprecationHeaders.
 *
 * @internal
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final readonly class DeprecationHeaders
{
    public function __construct(
        private RouteRegistry $registry,
        private RouteUrlGenerator $urlGenerator,
    ) {}

    /**
     * Stamped on every response the matched route produces — success, a conditional 304, or any 4xx
     * from further down the gauntlet — never before the response cache write, so a cache hit still
     * carries it and a container rebuild after editing the attribute is never served a stale value.
     * A no-op for a route without #[DeprecatedRoute], or when no route matched at all.
     *
     * @param array<string, mixed> $routeParameters the matcher result: the successor takes the placeholders it declares from it
     */
    public function decorate(ResponseInterface $response, ServerRequestInterface $request, ?string $routeName, array $routeParameters = []): ResponseInterface
    {
        if (null === $routeName) {
            return $response;
        }

        $deprecation = $this->registry->getDeprecation($routeName);
        if (null === $deprecation) {
            return $response;
        }

        // RFC 9745 section 2: an Item Structured Field Date, "@" plus a Unix timestamp — never an
        // HTTP-date, which is the standard implementation mistake early drafts of the RFC invited.
        $response = $response->withHeader('Deprecation', '@'.$deprecation['since']);

        if (null !== $deprecation['sunset']) {
            // RFC 8594 section 3: an HTTP-date (IMF-fixdate), a different format for historical reasons.
            $response = $response->withHeader('Sunset', gmdate('D, d M Y H:i:s', $deprecation['sunset']).' GMT');
        }

        $links = $this->links($request, $deprecation, $routeParameters);

        return [] === $links ? $response : $response->withAddedHeader('Link', implode(', ', $links));
    }

    /**
     * @param array{since: int, sunset: int|null, successor: string|null, documentation: string|null} $deprecation
     * @param array<string, mixed>                                                                    $routeParameters
     *
     * @return list<string>
     */
    private function links(ServerRequestInterface $request, array $deprecation, array $routeParameters): array
    {
        $links = [];

        $successor = null !== $deprecation['successor'] ? $this->successorUrl($request, $deprecation['successor'], $routeParameters) : null;
        if (null !== $successor) {
            $links[] = sprintf('<%s>; rel="successor-version"', $successor);
        }

        if (null !== $deprecation['documentation']) {
            $links[] = sprintf('<%s>; rel="deprecation"', $deprecation['documentation']);
        }

        return $links;
    }

    /**
     * The successor's placeholders are filled from the matched path, other parameters stay out (they would
     * become a query string). This runs after the controller, so a URL that cannot be generated omits the
     * link instead of failing a request whose write already happened.
     *
     * @param array<string, mixed> $routeParameters
     */
    private function successorUrl(ServerRequestInterface $request, string $successor, array $routeParameters): ?string
    {
        $variables = $this->registry->getRouteCollection()->get($successor)?->compile()->getVariables() ?? [];

        try {
            return $this->urlGenerator->generate($request, $successor, array_intersect_key($routeParameters, array_flip($variables)));
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
