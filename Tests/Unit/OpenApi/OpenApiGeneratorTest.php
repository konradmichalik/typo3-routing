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

namespace KonradMichalik\Typo3Routing\Tests\Unit\OpenApi;

use KonradMichalik\Typo3Routing\Authentication\BearerTokenAuthenticator;
use KonradMichalik\Typo3Routing\Controller\SwaggerUiController;
use KonradMichalik\Typo3Routing\OpenApi\{JsonSchemaMapper, OpenApiGenerator, ResponsesBuilder};
use KonradMichalik\Typo3Routing\Routing\RouteRegistry;
use KonradMichalik\Typo3Routing\Tests\Unit\Fixtures\Dto\Collision\CourseDto as CollidingCourseDto;
use KonradMichalik\Typo3Routing\Tests\Unit\Fixtures\Dto\{CourseDto, NullableFieldsDto};
use KonradMichalik\Typo3Routing\Tests\Unit\Fixtures\Entity\Item;
use KonradMichalik\Typo3Routing\Tests\Unit\Fixtures\Enum\{Priority, Spelling, Status};
use LogicException;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * OpenApiGeneratorTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
#[CoversClass(OpenApiGenerator::class)]
final class OpenApiGeneratorTest extends TestCase
{
    #[Test]
    public function emitsDocumentHeaderInfoAndServer(): void
    {
        $document = $this->generate();

        self::assertSame('3.1.0', $document['openapi']);
        self::assertSame(['title' => 'My API', 'version' => '2.0.0'], $document['info']);
        self::assertSame([['url' => '/api/']], $document['servers']);
    }

    #[Test]
    public function omitsServersWhenServerIsEmpty(): void
    {
        $document = $this->generator($this->registry())->generate('My API', '2.0.0', '');

        self::assertArrayNotHasKey('servers', $document);
    }

    #[Test]
    public function marksADeprecatedRouteAsDeprecatedInTheOperation(): void
    {
        /** @var array<string, array{path: string, methods: list<string>, controller: string, env: string|null, requirements: array<string, string>}> $routes */
        $routes = ['x' => ['path' => '/api/x', 'methods' => ['GET'], 'controller' => 'ctrl::x', 'env' => null, 'requirements' => []]];
        $registry = new RouteRegistry($routes, new ServiceLocator([]), deprecations: ['x' => ['since' => 1, 'sunset' => null, 'successor' => null, 'documentation' => null]]);

        $document = $this->generator($registry)->generate('My API', '2.0.0', '/api/');

        self::assertTrue($document['paths']['/api/x']['get']['deprecated']);
    }

    #[Test]
    public function documentsTheRequestTokenForbiddenOnlyOnProtectedMethods(): void
    {
        /** @var array<string, array{path: string, methods: list<string>, controller: string, env: string|null, requirements: array<string, string>}> $routes */
        $routes = ['x' => ['path' => '/api/x', 'methods' => ['GET', 'POST'], 'controller' => 'ctrl::x', 'env' => null, 'requirements' => []]];
        $registry = new RouteRegistry($routes, new ServiceLocator([]), requestTokenScopes: ['x' => 'routing/x']);

        $paths = $this->generator($registry)->generate('My API', '2.0.0', '/api/')['paths']['/api/x'];

        self::assertArrayNotHasKey(403, $paths['get']['responses']);
        self::assertArrayHasKey(403, $paths['post']['responses']);
    }

    #[Test]
    public function omitsTheDeprecatedFlagForARouteWithoutTheAttribute(): void
    {
        $document = $this->generate();

        self::assertArrayNotHasKey('deprecated', $document['paths']['/api/v1/items/{id}']['get']);
    }

    #[Test]
    public function aRouteAliasNeverAppearsAsAPathOfItsOwn(): void
    {
        /** @var array<string, array{path: string, methods: list<string>, controller: string, env: string|null, requirements: array<string, string>}> $routes */
        $routes = ['x' => ['path' => '/api/x', 'methods' => ['GET'], 'controller' => 'ctrl::x', 'env' => null, 'requirements' => []]];
        $registry = new RouteRegistry($routes, new ServiceLocator([]), aliases: ['legacy_x' => 'x']);

        $document = $this->generator($registry)->generate('My API', '2.0.0', '/api/');

        $paths = $document['paths'];
        self::assertIsArray($paths);
        self::assertSame(['/api/x'], array_keys($paths));
    }

    #[Test]
    public function mapsPathAndQueryParametersWithTypeAndEnumSchema(): void
    {
        $operation = $this->generate()['paths']['/api/v1/items/{id}']['get'];

        self::assertSame('items_show', $operation['operationId']);
        self::assertSame(['ctrl'], $operation['tags']);

        [$id, $status] = $operation['parameters'];
        self::assertSame(['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']], $id);
        self::assertSame('status', $status['name']);
        self::assertSame('query', $status['in']);
        self::assertFalse($status['required']);
        self::assertSame(['type' => 'string', 'enum' => ['active', 'inactive']], $status['schema']);
    }

    #[Test]
    public function neverEmitsAHostPlaceholderAsAPathParameter(): void
    {
        /** @var array<string, array{path: string, methods: list<string>, controller: string, env: string|null, requirements: array<string, string>, host?: string|null}> $routes */
        $routes = ['tenant' => ['path' => '/api/status', 'methods' => ['GET'], 'controller' => 'ctrl::status', 'env' => null, 'requirements' => ['subdomain' => '\w+'], 'host' => '{subdomain}.example.com']];
        $arguments = ['tenant' => [['name' => 'subdomain', 'type' => 'string', 'source' => 'host', 'nullable' => false, 'hasDefault' => false, 'default' => null]]];
        $registry = new RouteRegistry($routes, new ServiceLocator([]), arguments: $arguments);

        $operation = $this->generator($registry)->generate('My API', '2.0.0', '/api/')['paths']['/api/status']['get'];

        // A host placeholder is not part of the path template, so OpenAPI has no place for it.
        self::assertArrayNotHasKey('parameters', $operation);
        self::assertArrayNotHasKey(400, $operation['responses']);
    }

    #[Test]
    public function documentsTheBadRequestOfAConstrainedHostPlaceholder(): void
    {
        /** @var array<string, array{path: string, methods: list<string>, controller: string, env: string|null, requirements: array<string, string>, host?: string|null}> $routes */
        $routes = ['tenant' => ['path' => '/api/status', 'methods' => ['GET'], 'controller' => 'ctrl::status', 'env' => null, 'requirements' => [], 'host' => '{subdomain}.example.com']];
        $arguments = ['tenant' => [['name' => 'subdomain', 'type' => 'string', 'source' => 'host', 'nullable' => false, 'hasDefault' => false, 'default' => null, 'maxLength' => 20]]];
        $registry = new RouteRegistry($routes, new ServiceLocator([]), arguments: $arguments);

        $operation = $this->generator($registry)->generate('My API', '2.0.0', '/api/')['paths']['/api/status']['get'];

        self::assertArrayNotHasKey('parameters', $operation);
        self::assertArrayHasKey(400, $operation['responses']);
    }

    #[Test]
    public function usesTheRoutesOwnTagsInsteadOfTheServiceIdWhenSet(): void
    {
        $operation = $this->generate()['paths']['/api/v1/items-tagged']['get'];

        self::assertSame(['Items', 'Catalog'], $operation['tags']);
    }

    #[Test]
    public function addsParamDescriptionToTheParameterAndOmitsItWhenAbsent(): void
    {
        [$id, $status] = $this->generate()['paths']['/api/v1/items/{id}']['get']['parameters'];

        self::assertSame('Filter by publication status.', $status['description']);
        // A parameter without a #[Param] description stays free of the key entirely.
        self::assertArrayNotHasKey('description', $id);
    }

    #[Test]
    public function addsParamDescriptionToABodyProperty(): void
    {
        $schema = $this->generate()['paths']['/api/v1/items']['post']['requestBody']['content']['application/json']['schema'];

        self::assertSame('Human-readable item title.', $schema['properties']['title']['description']);
    }

    #[Test]
    public function buildsRequestBodyForBodyParametersOnUnsafeMethods(): void
    {
        $operation = $this->generate()['paths']['/api/v1/items']['post'];

        self::assertArrayNotHasKey('parameters', $operation);
        $schema = $operation['requestBody']['content']['application/json']['schema'];
        self::assertSame('object', $schema['type']);
        self::assertSame(['type' => 'string', 'description' => 'Human-readable item title.'], $schema['properties']['title']);
        self::assertSame(['title'], $schema['required']);
        self::assertTrue($operation['requestBody']['required']);
    }

    #[Test]
    public function attachesSecurityAndErrorResponsesFromRouteFeatures(): void
    {
        $document = $this->generate();
        $operation = $document['paths']['/api/v1/items']['post'];

        self::assertSame([['bearerAuth' => []]], $operation['security']);
        self::assertSame(['type' => 'http', 'scheme' => 'bearer'], $document['components']['securitySchemes']['bearerAuth']);

        // POST with body + auth + request token + rate limit exercises every generic error response.
        // Numeric string keys are normalised to ints by PHP; json_encode serialises them as "200" etc.
        self::assertSame(
            [200, 400, 401, 403, 404, 405, 429],
            array_keys($operation['responses']),
        );
        self::assertSame(
            '#/components/schemas/Error',
            $operation['responses'][400]['content']['application/problem+json']['schema']['$ref'],
        );
    }

    #[Test]
    public function definesTheSharedErrorSchema(): void
    {
        $schema = $this->generate()['components']['schemas']['Error'];

        self::assertSame('object', $schema['type']);
        self::assertSame(['type', 'title', 'status'], $schema['required']);
        self::assertSame('string', $schema['properties']['type']['type']);
        self::assertSame('string', $schema['properties']['title']['type']);
        self::assertSame('integer', $schema['properties']['status']['type']);
        self::assertSame('string', $schema['properties']['detail']['type']);
    }

    #[Test]
    public function mapsScalarVariadicAndUntypedQueryParameterSchemas(): void
    {
        $params = $this->schemasByName($this->features()['paths']['/api/types']['get']['parameters']);

        self::assertSame(['type' => 'number'], $params['f']);
        self::assertSame(['type' => 'boolean'], $params['b']);
        // items is an empty schema object ({} in JSON), so compare structurally.
        self::assertSame('array', $params['arr']['type']);
        self::assertArrayHasKey('items', $params['arr']);
        self::assertSame('{}', json_encode($params['m']));
        // Untyped input becomes a raw string, and a requirement regex becomes the pattern.
        self::assertSame(['type' => 'string', 'pattern' => '[a-z]+'], $params['raw']);
        // A variadic parameter is exposed as a query parameter.
        self::assertSame(['type' => 'integer'], $params['ids']);
    }

    #[Test]
    public function mapsIntBackedEnumToIntegerSchema(): void
    {
        $params = $this->schemasByName($this->features()['paths']['/api/types']['get']['parameters']);

        self::assertSame(['type' => 'integer', 'enum' => [1, 5]], $params['level']);
    }

    /**
     * A requirement on an enum-typed argument narrows the exported `enum` to what the route accepts —
     * without it the document would advertise values the router rejects with a 404.
     */
    #[Test]
    public function narrowsEnumParameterSchemaToTheCasesTheRequirementAccepts(): void
    {
        $params = $this->schemasByName($this->features()['paths']['/api/types']['get']['parameters']);

        self::assertSame(['type' => 'string', 'enum' => ['active']], $params['state']);
    }

    /**
     * `\p{L}` makes the route UTF-8, so the router accepts `zoë`; the exported `enum` has to keep it.
     */
    #[Test]
    public function narrowsEnumParameterSchemaInUtf8ModeOnAUtf8Route(): void
    {
        $params = $this->schemasByName($this->features()['paths']['/api/spelling-utf8']['get']['parameters']);

        self::assertSame(['type' => 'string', 'enum' => ['zoe', 'zoë']], $params['name']);
    }

    /**
     * `zo..` is plain ASCII, so the route stays in byte mode, where the two bytes of `ë` fill both dots.
     */
    #[Test]
    public function narrowsEnumParameterSchemaInByteModeOnAByteModeRoute(): void
    {
        $params = $this->schemasByName($this->features()['paths']['/api/spelling-bytes']['get']['parameters']);

        self::assertSame(['type' => 'string', 'enum' => ['zoë']], $params['name']);
    }

    /**
     * An Extbase-entity-typed argument is resolved from a record UID, so the export describes the UID.
     */
    #[Test]
    public function mapsExtbaseDomainObjectToIntegerUidSchema(): void
    {
        $params = $this->schemasByName($this->features()['paths']['/api/types']['get']['parameters']);

        self::assertSame(['type' => 'integer'], $params['item']);
    }

    #[Test]
    public function exportsParamConstraintsOnPathAndBodySchemas(): void
    {
        $operation = $this->features()['paths']['/api/constrained/{page}']['post'];

        self::assertSame(['type' => 'number', 'minimum' => 0, 'maximum' => 1.5], $this->schemasByName($operation['parameters'])['page']);
        self::assertSame(['type' => 'string', 'minLength' => 2, 'maxLength' => 200], $operation['requestBody']['content']['application/json']['schema']['properties']['q']);
    }

    #[Test]
    public function describesARouteWithAnUploadAsAMultipartFormBody(): void
    {
        $operation = $this->features()['paths']['/api/upload']['post'];

        self::assertSame(['multipart/form-data'], array_keys($operation['requestBody']['content']));
        self::assertTrue($operation['requestBody']['required']);
        self::assertSame([
            'type' => 'object',
            'properties' => [
                'file' => ['type' => 'string', 'format' => 'binary'],
                'thumb' => ['type' => 'string', 'format' => 'binary'],
                'title' => ['type' => 'string'],
            ],
            'required' => ['file', 'title'],
        ], $operation['requestBody']['content']['multipart/form-data']['schema']);
    }

    #[Test]
    public function describesAnUploadOnlyOnTheOperationsThatCarryABody(): void
    {
        $paths = $this->features()['paths']['/api/attachments'];

        self::assertArrayNotHasKey('requestBody', $paths['get']);
        self::assertSame(['q'], array_column($paths['get']['parameters'], 'name'));
        self::assertSame(['file', 'q'], array_keys($paths['post']['requestBody']['content']['multipart/form-data']['schema']['properties']));
    }

    #[Test]
    public function documentsThe413OfAnUploadOperation(): void
    {
        $paths = $this->features()['paths'];

        self::assertSame('Content Too Large', $paths['/api/upload']['post']['responses'][413]['description']);
        self::assertArrayHasKey(413, $paths['/api/attachments']['post']['responses']);
        self::assertArrayNotHasKey(413, $paths['/api/attachments']['put']['responses']);
        self::assertArrayNotHasKey(413, $paths['/api/note']['post']['responses']);
    }

    #[Test]
    public function describesAnUploadOnPostOnly(): void
    {
        $put = $this->features()['paths']['/api/attachments']['put'];

        // PHP fills $_FILES for POST only, so a PUT operation cannot receive the file.
        self::assertSame(['application/json'], array_keys($put['requestBody']['content']));
        self::assertSame(['q'], array_keys($put['requestBody']['content']['application/json']['schema']['properties']));
    }

    #[Test]
    public function buildsOptionalRequestBodyWithoutRequiredList(): void
    {
        $operation = $this->features()['paths']['/api/note']['post'];

        // A route without an upload keeps its JSON body.
        self::assertSame(['application/json'], array_keys($operation['requestBody']['content']));

        $schema = $operation['requestBody']['content']['application/json']['schema'];
        self::assertSame(['type' => 'string'], $schema['properties']['note']);
        self::assertArrayNotHasKey('required', $schema);
        self::assertFalse($operation['requestBody']['required']);
    }

    #[Test]
    public function mapsUnknownAuthenticatorToBearerSchemeNamedAfterClass(): void
    {
        $document = $this->features();
        $operation = $document['paths']['/api/custom']['get'];

        self::assertSame([['apiKeyAuthenticator' => []]], $operation['security']);
        self::assertSame(['type' => 'http', 'scheme' => 'bearer'], $document['components']['securitySchemes']['apiKeyAuthenticator']);
    }

    #[Test]
    public function mentionsTheApplicationContextForEnvBoundRoutes(): void
    {
        $operation = $this->features()['paths']['/api/dev']['get'];

        self::assertStringContainsString('Development', $operation['description']);
    }

    #[Test]
    public function excludesTheSwaggerUiControllersOwnRoutesFromTheDocument(): void
    {
        self::assertArrayNotHasKey('/api/_routing/openapi.json', $this->features()['paths']);
    }

    #[Test]
    public function usesRouteDescriptionAndSplitsOffTheFirstSentenceAsSummary(): void
    {
        $operation = $this->features()['paths']['/api/described']['get'];

        self::assertSame('Fetch a single course by its numeric ID.', $operation['summary']);
        self::assertSame('Fetch a single course by its numeric ID. Includes schedule and availability.', $operation['description']);
    }

    #[Test]
    public function omitsSummaryWhenTheRouteDescriptionIsASingleSentence(): void
    {
        $operation = $this->features()['paths']['/api/single-sentence']['get'];

        self::assertArrayNotHasKey('summary', $operation);
        self::assertSame('A lone sentence with no split point', $operation['description']);
    }

    #[Test]
    public function aDeclaredReturnsProducesAContentSchemaOnTheOperation(): void
    {
        $operation = $this->features()['paths']['/api/course']['get'];

        self::assertSame(
            '#/components/schemas/CourseDto',
            $operation['responses'][200]['content']['application/json']['schema']['$ref'],
        );
    }

    #[Test]
    public function aRepeatedReturnsMergesWithTheGeneratorDerivedStatusInsteadOfDuplicating(): void
    {
        $operation = $this->features()['paths']['/api/course']['get'];

        self::assertSame('Course not found', $operation['responses'][404]['description']);
        // The declared 404 has no schema, so it stays a plain description — no content key at all.
        self::assertArrayNotHasKey('content', $operation['responses'][404]);
        // 404 appears exactly once — no duplicate alongside the declared one; 405 is still added
        // separately since the route declares no #[Returns] for it.
        self::assertSame([200, 404, 405], array_keys($operation['responses']));
    }

    #[Test]
    public function aCollectionReturnsProducesAnArraySchemaOfTheReferencedType(): void
    {
        $operation = $this->features()['paths']['/api/courses']['get'];
        $schema = $operation['responses'][200]['content']['application/json']['schema'];

        self::assertSame('array', $schema['type']);
        self::assertSame('#/components/schemas/CourseDto', $schema['items']['$ref']);
    }

    #[Test]
    public function aNullSchemaReturnsDescribesAResponseWithNoContent(): void
    {
        $operation = $this->features()['paths']['/api/no-body']['get'];

        self::assertSame(['description' => 'No Content'], $operation['responses'][204]);
        self::assertArrayNotHasKey('content', $operation['responses'][204]);
    }

    #[Test]
    public function aRouteWithoutReturnsProducesExactlyTheGenericSuccessResponse(): void
    {
        $operation = $this->features()['paths']['/api/dev']['get'];

        self::assertSame(['description' => 'Successful response'], $operation['responses'][200]);
    }

    #[Test]
    public function sharesOneComponentsSchemaEntryAcrossRoutesDeclaringTheSameDto(): void
    {
        $document = $this->features();

        self::assertArrayHasKey('CourseDto', $document['components']['schemas']);
        self::assertSame('object', $document['components']['schemas']['CourseDto']['type']);
        self::assertSame(
            $document['paths']['/api/course']['get']['responses'][200]['content']['application/json']['schema'],
            $document['paths']['/api/course-again']['get']['responses'][200]['content']['application/json']['schema'],
        );
    }

    #[Test]
    public function exportsNullablePropertiesOfAReturnsDtoWithNullInTheirComponentSchema(): void
    {
        $document = $this->features();
        $properties = $document['components']['schemas']['NullableFieldsDto']['properties'];

        self::assertSame(
            '#/components/schemas/NullableFieldsDto',
            $document['paths']['/api/nullable-fields']['get']['responses'][200]['content']['application/json']['schema']['$ref'],
        );
        self::assertSame(['type' => 'string'], $properties['name']);
        self::assertSame(['type' => ['string', 'null']], $properties['title']);
        self::assertSame(['type' => ['string', 'null'], 'enum' => ['active', 'inactive', null]], $properties['status']);
        self::assertSame(['type' => 'null'], $properties['instructor']['anyOf'][1]);
        self::assertSame(['type' => 'string'], $document['components']['schemas']['CourseDto']['properties']['title']);
    }

    #[Test]
    public function encodesAMixedArgumentAsAnEmptySchemaObject(): void
    {
        $document = $this->features();

        self::assertSame('{}', json_encode($document['paths']['/api/payload']['post']['requestBody']['content']['application/json']['schema']['properties']['payload']));
        self::assertStringNotContainsString('"schema":[]', (string) json_encode($document));
    }

    #[Test]
    public function rejectsTwoDifferentClassesResolvingToTheSameSchemaName(): void
    {
        $routes = [
            'a' => ['path' => '/api/a', 'methods' => ['GET'], 'controller' => 'ctrl::a', 'env' => null, 'requirements' => []],
            'b' => ['path' => '/api/b', 'methods' => ['GET'], 'controller' => 'ctrl::b', 'env' => null, 'requirements' => []],
        ];
        $returns = [
            'a' => [['status' => 200, 'schema' => CourseDto::class, 'collection' => false, 'description' => null]],
            'b' => [['status' => 200, 'schema' => CollidingCourseDto::class, 'collection' => false, 'description' => null]],
        ];
        $registry = new RouteRegistry($routes, new ServiceLocator([]), [], [], ['a' => [], 'b' => []], returns: $returns);

        $this->expectException(LogicException::class);
        $this->expectExceptionCode(1750000038);
        $this->expectExceptionMessageMatches('/both resolve to the OpenAPI schema name "CourseDto"/');

        $this->generator($registry)->generate('My API', '1.0.0', '');
    }

    /**
     * @return array<string, mixed>
     */
    private function generate(): array
    {
        return $this->generator($this->registry())->generate('My API', '2.0.0', '/api/');
    }

    /**
     * @return array<string, mixed>
     */
    private function features(): array
    {
        return $this->generator($this->featureRegistry())->generate('My API', '1.0.0', '/api/');
    }

    private function generator(RouteRegistry $registry): OpenApiGenerator
    {
        $schemas = new JsonSchemaMapper();

        return new OpenApiGenerator($registry, $schemas, new ResponsesBuilder($schemas));
    }

    /**
     * @param list<array{name: string, schema: array<string, mixed>}> $parameters
     *
     * @return array<string, array<string, mixed>>
     */
    private function schemasByName(array $parameters): array
    {
        $schemas = [];
        foreach ($parameters as $parameter) {
            $schemas[$parameter['name']] = $parameter['schema'];
        }

        return $schemas;
    }

    private function featureRegistry(): RouteRegistry
    {
        /** @var array<string, array{path: string, methods: list<string>, controller: string, env: string|null, requirements: array<string, string>, description?: string|null}> $routes */
        $routes = [
            'types' => ['path' => '/api/types', 'methods' => ['GET'], 'controller' => 'ctrl::types', 'env' => null, 'requirements' => ['raw' => '[a-z]+', 'state' => 'active']],
            'note' => ['path' => '/api/note', 'methods' => ['POST'], 'controller' => 'ctrl::note', 'env' => null, 'requirements' => []],
            'custom' => ['path' => '/api/custom', 'methods' => ['GET'], 'controller' => 'ctrl::custom', 'env' => null, 'requirements' => []],
            'dev' => ['path' => '/api/dev', 'methods' => ['GET'], 'controller' => 'ctrl::dev', 'env' => 'Development', 'requirements' => []],
            'routing_swagger_openapi_json' => ['path' => '/api/_routing/openapi.json', 'methods' => ['GET'], 'controller' => SwaggerUiController::class.'::openApiJson', 'env' => 'Development', 'requirements' => []],
            'described' => ['path' => '/api/described', 'methods' => ['GET'], 'controller' => 'ctrl::described', 'env' => null, 'requirements' => [], 'description' => 'Fetch a single course by its numeric ID. Includes schedule and availability.'],
            'singleSentence' => ['path' => '/api/single-sentence', 'methods' => ['GET'], 'controller' => 'ctrl::singleSentence', 'env' => null, 'requirements' => [], 'description' => 'A lone sentence with no split point'],
            'course' => ['path' => '/api/course', 'methods' => ['GET'], 'controller' => 'ctrl::course', 'env' => null, 'requirements' => []],
            'courseAgain' => ['path' => '/api/course-again', 'methods' => ['GET'], 'controller' => 'ctrl::courseAgain', 'env' => null, 'requirements' => []],
            'courses' => ['path' => '/api/courses', 'methods' => ['GET'], 'controller' => 'ctrl::courses', 'env' => null, 'requirements' => []],
            'noBody' => ['path' => '/api/no-body', 'methods' => ['GET'], 'controller' => 'ctrl::noBody', 'env' => null, 'requirements' => []],
            'nullableFields' => ['path' => '/api/nullable-fields', 'methods' => ['GET'], 'controller' => 'ctrl::nullableFields', 'env' => null, 'requirements' => []],
            'constrained' => ['path' => '/api/constrained/{page}', 'methods' => ['POST'], 'controller' => 'ctrl::constrained', 'env' => null, 'requirements' => []],
            'payload' => ['path' => '/api/payload', 'methods' => ['POST'], 'controller' => 'ctrl::payload', 'env' => null, 'requirements' => []],
            'upload' => ['path' => '/api/upload', 'methods' => ['POST'], 'controller' => 'ctrl::upload', 'env' => null, 'requirements' => []],
            'attachments' => ['path' => '/api/attachments', 'methods' => ['GET', 'POST', 'PUT'], 'controller' => 'ctrl::attachments', 'env' => null, 'requirements' => []],
            'spellingUtf8' => ['path' => '/api/spelling-utf8', 'methods' => ['GET'], 'controller' => 'ctrl::spellingUtf8', 'env' => null, 'requirements' => ['name' => '\\p{L}+']],
            'spellingBytes' => ['path' => '/api/spelling-bytes', 'methods' => ['GET'], 'controller' => 'ctrl::spellingBytes', 'env' => null, 'requirements' => ['name' => 'zo..']],
        ];

        $arguments = [
            'types' => [
                ['name' => 'f', 'type' => 'float', 'source' => 'query', 'nullable' => true, 'hasDefault' => false, 'default' => null],
                ['name' => 'b', 'type' => 'bool', 'source' => 'query', 'nullable' => true, 'hasDefault' => false, 'default' => null],
                ['name' => 'arr', 'type' => 'array', 'source' => 'query', 'nullable' => true, 'hasDefault' => false, 'default' => null],
                ['name' => 'm', 'type' => 'mixed', 'source' => 'query', 'nullable' => true, 'hasDefault' => false, 'default' => null],
                ['name' => 'raw', 'type' => null, 'source' => 'input', 'nullable' => true, 'hasDefault' => false, 'default' => null],
                ['name' => 'ids', 'type' => 'int', 'source' => 'variadic', 'nullable' => false, 'hasDefault' => false, 'default' => null],
                ['name' => 'level', 'type' => Priority::class, 'source' => 'query', 'nullable' => true, 'hasDefault' => false, 'default' => null],
                ['name' => 'item', 'type' => Item::class, 'source' => 'query', 'nullable' => true, 'hasDefault' => false, 'default' => null],
                ['name' => 'state', 'type' => Status::class, 'source' => 'query', 'nullable' => true, 'hasDefault' => false, 'default' => null],
            ],
            'note' => [
                // Optional body parameter → not in the required list.
                ['name' => 'note', 'type' => 'string', 'source' => 'body', 'nullable' => true, 'hasDefault' => false, 'default' => null],
            ],
            'custom' => [],
            'dev' => [],
            'routing_swagger_openapi_json' => [],
            'described' => [],
            'singleSentence' => [],
            'course' => [],
            'courseAgain' => [],
            'courses' => [],
            'noBody' => [],
            'nullableFields' => [],
            'constrained' => [
                ['name' => 'page', 'type' => 'float', 'source' => 'path', 'nullable' => false, 'hasDefault' => false, 'default' => null, 'min' => 0, 'max' => 1.5],
                ['name' => 'q', 'type' => 'string', 'source' => 'body', 'nullable' => false, 'hasDefault' => false, 'default' => null, 'minLength' => 2, 'maxLength' => 200],
            ],
            'payload' => [
                ['name' => 'payload', 'type' => 'mixed', 'source' => 'body', 'nullable' => true, 'hasDefault' => false, 'default' => null],
            ],
            'upload' => [
                ['name' => 'file', 'type' => UploadedFileInterface::class, 'source' => 'upload', 'nullable' => false, 'hasDefault' => false, 'default' => null],
                ['name' => 'thumb', 'type' => UploadedFileInterface::class, 'source' => 'upload', 'nullable' => true, 'hasDefault' => true, 'default' => null],
                ['name' => 'title', 'type' => 'string', 'source' => 'body', 'nullable' => false, 'hasDefault' => false, 'default' => null],
                ['name' => 'request', 'type' => null, 'source' => 'request', 'nullable' => false, 'hasDefault' => false, 'default' => null],
            ],
            'attachments' => [
                ['name' => 'file', 'type' => UploadedFileInterface::class, 'source' => 'upload', 'nullable' => true, 'hasDefault' => true, 'default' => null],
                ['name' => 'q', 'type' => 'string', 'source' => 'input', 'nullable' => true, 'hasDefault' => true, 'default' => null],
            ],
            'spellingUtf8' => [
                ['name' => 'name', 'type' => Spelling::class, 'source' => 'query', 'nullable' => true, 'hasDefault' => false, 'default' => null],
            ],
            'spellingBytes' => [
                ['name' => 'name', 'type' => Spelling::class, 'source' => 'query', 'nullable' => true, 'hasDefault' => false, 'default' => null],
            ],
        ];

        $returns = [
            'course' => [
                ['status' => 200, 'schema' => CourseDto::class, 'collection' => false, 'description' => null],
                ['status' => 404, 'schema' => null, 'collection' => false, 'description' => 'Course not found'],
            ],
            'courseAgain' => [
                ['status' => 200, 'schema' => CourseDto::class, 'collection' => false, 'description' => null],
            ],
            'courses' => [
                ['status' => 200, 'schema' => CourseDto::class, 'collection' => true, 'description' => null],
            ],
            'noBody' => [
                ['status' => 204, 'schema' => null, 'collection' => false, 'description' => null],
            ],
            'nullableFields' => [
                ['status' => 200, 'schema' => NullableFieldsDto::class, 'collection' => false, 'description' => null],
            ],
        ];

        return new RouteRegistry(
            $routes,
            new ServiceLocator([]),
            [],
            [],
            $arguments,
            ['custom' => [['service' => 'App\\Security\\ApiKeyAuthenticator', 'options' => []]]],
            returns: $returns,
        );
    }

    private function registry(): RouteRegistry
    {
        /** @var array<string, array{path: string, methods: list<string>, controller: string, env: string|null, requirements: array<string, string>, tags?: list<string>}> $routes */
        $routes = [
            'items_show' => [
                'path' => '/api/v1/items/{id}',
                'methods' => ['GET'],
                'controller' => 'ctrl::show',
                'env' => null,
                'requirements' => ['id' => '\d+'],
            ],
            'items_create' => [
                'path' => '/api/v1/items',
                'methods' => ['POST'],
                'controller' => 'ctrl::create',
                'env' => null,
                'requirements' => [],
            ],
            'items_tagged' => [
                'path' => '/api/v1/items-tagged',
                'methods' => ['GET'],
                'controller' => 'ctrl::tagged',
                'env' => null,
                'requirements' => [],
                'tags' => ['Items', 'Catalog'],
            ],
        ];

        $arguments = [
            'items_show' => [
                ['name' => 'id', 'type' => 'int', 'source' => 'path', 'nullable' => false, 'hasDefault' => false, 'default' => null],
                ['name' => 'status', 'type' => Status::class, 'source' => 'query', 'nullable' => true, 'hasDefault' => false, 'default' => null],
            ],
            'items_create' => [
                ['name' => 'title', 'type' => 'string', 'source' => 'input', 'nullable' => false, 'hasDefault' => false, 'default' => null],
                ['name' => 'request', 'type' => null, 'source' => 'request', 'nullable' => false, 'hasDefault' => false, 'default' => null],
            ],
        ];

        return new RouteRegistry(
            $routes,
            new ServiceLocator([]),
            [],
            ['items_create' => ['limit' => 60, 'interval' => '1 minute', 'policy' => 'sliding_window', 'keyBy' => 'ip']],
            $arguments,
            ['items_create' => [['service' => BearerTokenAuthenticator::class, 'options' => []]]],
            ['items_create' => 'routing/items_create'],
            paramDescriptions: [
                'items_show' => ['status' => 'Filter by publication status.'],
                'items_create' => ['title' => 'Human-readable item title.'],
            ],
        );
    }
}
