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

namespace KonradMichalik\Typo3Routing\Tests\Unit\Http;

use KonradMichalik\Ttt\Attribute\WithExtensionConfiguration;
use KonradMichalik\Ttt\Http\Requests;
use KonradMichalik\Typo3Routing\Http\CorsHandler;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\{Response, ServerRequest};

use function restore_error_handler;
use function set_error_handler;

use const E_USER_WARNING;

/**
 * CorsHandlerTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
#[CoversClass(CorsHandler::class)]
final class CorsHandlerTest extends TestCase
{
    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => []])]
    public function isDisabledWhenNoOriginsAreConfigured(): void
    {
        $handler = $this->handler();

        self::assertFalse($handler->isEnabled());
        // A disabled handler never touches the response.
        $response = $handler->decorate(new Response('php://temp', 200), $this->request('https://app.example.com'));
        self::assertSame('', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('', $response->getHeaderLine('Vary'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://app.example.com']])]
    public function isEnabledOnceAnOriginIsConfigured(): void
    {
        self::assertTrue($this->handler()->isEnabled());
    }

    #[Test]
    public function staysDisabledWhenExtensionConfigurationThrows(): void
    {
        // An unconfigured real ExtensionConfiguration needs a bootstrapped TYPO3, so this case stays a mock.
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willThrowException(new RuntimeException('not configured'));

        self::assertFalse((new CorsHandler($extensionConfiguration))->isEnabled());
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://app.example.com, https://admin.example.com']])]
    public function decorateEchoesAllowedOriginAndVary(): void
    {
        $handler = $this->handler();

        $response = $handler->decorate(new Response('php://temp', 200), $this->request('https://admin.example.com'));

        self::assertSame('https://admin.example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Origin', $response->getHeaderLine('Vary'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => '*']])]
    public function decorateReturnsWildcardWithoutCredentials(): void
    {
        $handler = $this->handler();

        $response = $handler->decorate(new Response('php://temp', 200), $this->request('https://anywhere.example'));

        self::assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('', $response->getHeaderLine('Vary'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => '*', 'allowCredentials' => '1']])]
    public function wildcardIgnoresCredentialsAndWarns(): void
    {
        // Reflecting arbitrary origins with credentials would let any website read authenticated
        // responses, so the wildcard must downgrade to plain (non-credentialed) wildcard CORS.
        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;

            return true;
        }, E_USER_WARNING);

        try {
            $handler = $this->handler();
        } finally {
            restore_error_handler();
        }

        $response = $handler->decorate(new Response('php://temp', 200), $this->request('https://anywhere.example'));

        self::assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('', $response->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('cors.allowCredentials is ignored', $warnings[0]);
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://app.example.com', 'allowCredentials' => '1']])]
    public function explicitOriginsStillAllowCredentials(): void
    {
        $handler = $this->handler();

        $response = $handler->decorate(new Response('php://temp', 200), $this->request('https://app.example.com'));

        self::assertSame('https://app.example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://app.example.com']])]
    public function decorateVariesByOriginButGrantsNothingToADisallowedOrigin(): void
    {
        $handler = $this->handler();

        $response = $handler->decorate(new Response('php://temp', 200), $this->request('https://evil.example'));

        self::assertSame('', $response->getHeaderLine('Access-Control-Allow-Origin'));
        // A shared cache must not hand this header-less variant to an allowed origin.
        self::assertSame('Origin', $response->getHeaderLine('Vary'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://app.example.com']])]
    public function decorateVariesByOriginWhenTheRequestCarriesNoOrigin(): void
    {
        $handler = $this->handler();

        $response = $handler->decorate(new Response('php://temp', 200), Requests::get('https://example.com/api/count')->build());

        self::assertSame('', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Origin', $response->getHeaderLine('Vary'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://app.example.com']])]
    public function decorateAddsVaryOriginOnlyOnceForAnAllowedOrigin(): void
    {
        $handler = $this->handler();

        $response = $handler->decorate(new Response('php://temp', 200, ['Vary' => 'Accept']), $this->request('https://app.example.com'));

        self::assertSame(['Accept', 'Origin'], $response->getHeader('Vary'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://app.example.com']])]
    public function preflightVariesByOriginButGrantsNothingToADisallowedOrigin(): void
    {
        $handler = $this->handler();

        $response = $handler->preflightResponse(['GET'], $this->request('https://evil.example'));

        self::assertSame('', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Origin', $response->getHeaderLine('Vary'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => '*']])]
    public function wildcardPreflightDoesNotVaryByOrigin(): void
    {
        $handler = $this->handler();

        $response = $handler->preflightResponse(['GET'], $this->request('https://anywhere.example'));

        self::assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('', $response->getHeaderLine('Vary'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://app.example.com', 'exposeHeaders' => 'X-Total-Count, Link']])]
    public function decorateAddsExposedHeadersWhenConfigured(): void
    {
        $handler = $this->handler();

        $response = $handler->decorate(new Response('php://temp', 200), $this->request('https://app.example.com'));

        self::assertSame('X-Total-Count, Link', $response->getHeaderLine('Access-Control-Expose-Headers'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://app.example.com', 'maxAge' => '600']])]
    public function preflightReturnsAllowedMethodsHeadersAndMaxAge(): void
    {
        $handler = $this->handler();

        $response = $handler->preflightResponse(['GET', 'POST'], $this->request('https://app.example.com'));

        self::assertSame('https://app.example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('GET, POST, OPTIONS', $response->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('Content-Type, Authorization', $response->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertSame('600', $response->getHeaderLine('Access-Control-Max-Age'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://app.example.com']])]
    public function preflightDoesNotDuplicateOptionsMethod(): void
    {
        $handler = $this->handler();

        $response = $handler->preflightResponse(['GET', 'OPTIONS'], $this->request('https://app.example.com'));

        self::assertSame('GET, OPTIONS', $response->getHeaderLine('Access-Control-Allow-Methods'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => []])]
    public function routeOverrideEnablesCorsEvenWhenTheGlobalConfigurationIsOff(): void
    {
        $handler = $this->handler();
        $override = $this->override(['https://partner.example.org']);

        self::assertFalse($handler->isEnabled());
        self::assertTrue($handler->isEnabled($override));

        $response = $handler->decorate(new Response('php://temp', 200), $this->request('https://partner.example.org'), $override);
        self::assertSame('https://partner.example.org', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => ['allowedOrigins' => 'https://admin.example.com']])]
    public function routeOverrideReplacesTheGlobalConfigurationEntirely(): void
    {
        // Global allows admin.example.com; the route override allows only partner.example.org.
        $handler = $this->handler();
        $override = $this->override(['https://partner.example.org']);

        $response = $handler->decorate(new Response('php://temp', 200), $this->request('https://admin.example.com'), $override);

        // The globally-allowed origin is not part of the route's own policy, so it's left untouched.
        self::assertSame('', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => []])]
    public function routeOverrideCarriesItsOwnCredentialsAndExposedHeaders(): void
    {
        $handler = $this->handler();
        $override = $this->override(['https://partner.example.org'], allowCredentials: true, exposeHeaders: 'X-Total-Count');

        $response = $handler->decorate(new Response('php://temp', 200), $this->request('https://partner.example.org'), $override);

        self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('X-Total-Count', $response->getHeaderLine('Access-Control-Expose-Headers'));
    }

    #[Test]
    #[WithExtensionConfiguration('typo3_routing', ['cors' => []])]
    public function preflightResponseHonoursTheRouteOverride(): void
    {
        $handler = $this->handler();
        $override = $this->override(['https://partner.example.org'], maxAge: 120);

        $response = $handler->preflightResponse(['GET'], $this->request('https://partner.example.org'), $override);

        self::assertSame('https://partner.example.org', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('120', $response->getHeaderLine('Access-Control-Max-Age'));
    }

    /**
     * @param list<string> $allowedOrigins
     *
     * @return array{allowedOrigins: list<string>, allowedHeaders: string, allowCredentials: bool, exposeHeaders: string, maxAge: int}
     */
    private function override(array $allowedOrigins, bool $allowCredentials = false, string $exposeHeaders = '', int $maxAge = 3600): array
    {
        return [
            'allowedOrigins' => $allowedOrigins,
            'allowedHeaders' => 'Content-Type, Authorization',
            'allowCredentials' => $allowCredentials,
            'exposeHeaders' => $exposeHeaders,
            'maxAge' => $maxAge,
        ];
    }

    private function handler(): CorsHandler
    {
        return new CorsHandler(new ExtensionConfiguration());
    }

    private function request(string $origin): ServerRequest
    {
        return Requests::get('https://example.com/api/count')->withHeader('Origin', $origin)->build();
    }
}
