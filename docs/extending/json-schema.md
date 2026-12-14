[Docs](../README.md) › [Extending](../extending.md) › JSON Schema

# Describing an argument as JSON Schema

`getArguments()` reports each argument's `type` as a string: a scalar name, a backed enum's class name, an Extbase domain object's FQCN, `Psr\Http\Message\UploadedFileInterface` for an uploaded file (source `upload`), or `null` when the parameter is untyped. Turning that into a JSON Schema fragment is what both the OpenAPI export and any consumer describing routes to a schema-driven client (an MCP server's `inputSchema`, a client generator) needs to do, identically. [`JsonSchemaMapper`](../../Classes/OpenApi/JsonSchemaMapper.php) is the `@api` seam for it, so the mapping rules cannot drift between consumers:

```php
public function __construct(
    private readonly \KonradMichalik\Typo3Routing\OpenApi\JsonSchemaMapper $schemas,
) {}

// …
$argument = $this->routes->getArguments('example_item')[0];
$pattern = $this->routes->getRoutes()['example_item']['requirements'][$argument['name']] ?? null;
// A requirement of '' means "presence only" (see #[Route]), not a regex — normalise it away.
$constraints = array_intersect_key($argument, ['min' => 0, 'max' => 0, 'minLength' => 0, 'maxLength' => 0]);
$schema = $this->schemas->schemaForType($argument['type'], '' === $pattern ? null : $pattern, $constraints, $this->routes->routeNeedsUtf8('example_item'));
```

`schemaForType(?string $type, ?string $pattern = null, array{min?: int|float, max?: int|float, minLength?: int, maxLength?: int} $constraints = [], bool $utf8 = false): array`

| `$type` | Resulting schema |
|---|---|
| `int` | `{"type": "integer"}` |
| `float` | `{"type": "number"}` |
| `bool` | `{"type": "boolean"}` |
| `array` | `{"type": "array", "items": {}}` |
| `mixed` | `{}`: constrains nothing |
| `string`, `null` (untyped), or any unrecognised type | `{"type": "string"}` |
| A **backed** enum's class name | `{"type": …, "enum": [<backing values accepted by $pattern>]}`, `integer` for an `int` backing type, `string` otherwise |
| An Extbase domain object's class name | `{"type": "integer"}` (the record UID) |
| `Psr\Http\Message\UploadedFileInterface` | `{"type": "string", "format": "binary"}` |

Five details are part of the contract rather than incidental:

- **`$pattern` becomes a `pattern` keyword only on a `{"type": "string"}` schema.** It is the route's `requirements` regex for that argument. It is applied as `pattern` *only* when the mapping above produced a plain string schema: never to an `integer`/`number`/`boolean`/`array` schema, never to `mixed`, and never to a domain object. Pass `null` when there is no pattern: the mapper treats **only** `null` that way. A requirement of `''` means "presence only" rather than a regex (see [`#[Route]`](../../Classes/Attribute/Route.php)), so normalise it to `null` yourself before calling; `''` would otherwise land in the schema as `"pattern": ""`.
- **On an enum, `$pattern` narrows the `enum` list instead of becoming a `pattern`.** A requirement applies to the raw wire value regardless of the argument's PHP type, so a route may accept fewer cases than the enum declares: `requirements: ['status' => 'active']` on a `Status{active,inactive}` argument matches only `active`, and a document listing both would advertise a value the router answers with a 404. The cases are therefore filtered and `enum` alone states the result; no `pattern` is added, since it would restate the same constraint. Matching mirrors enforcement: anchored and grouped (`^(?:…)$` with the `sD` modifiers), the form [`ControllerInvoker`](../../Classes/Routing/ControllerInvoker.php) and Symfony's matcher both use, so a case merely *containing* the requirement is dropped. Pass `RouteRegistry::routeNeedsUtf8()` as `$utf8`: a route matches in UTF-8 mode when its path, host or a requirement contains a non-ASCII character or a Unicode regex construct (`\p{…}`, `\P{…}`, `\pL`-style shorthands, `\X`, `\x{…}`). The requirement is then applied with the `u` modifier as well, so `\p{L}+` keeps a case such as `zoë`. The `$utf8` parameter arrived in **`1.6.0`**. The OpenAPI export passes the route's own mode; the default `false` matches in byte mode, as earlier releases always did. Two edge cases: a requirement no case satisfies yields `"enum": []`, which honestly describes a route that can never match; a requirement that is not a usable regex cannot be evaluated, so the list stays unnarrowed rather than claiming nothing is acceptable. Note this narrowing arrived in **`0.5.0`**: earlier releases ignored the requirement on enum-typed arguments entirely.
- **An Extbase domain object describes its UID, not the object.** Such an argument is resolved by looking the record up by UID, and `ControllerArgumentResolver::toEntity()` accepts nothing but an integer, so `integer` is what a client has to send. Note this is a **change from earlier `0.x` releases**, which described these arguments as `{"type": "string"}`; an OpenAPI document regenerated after upgrading will differ for every entity-typed argument.
- **`$constraints` adds the argument's value constraints.** The `min`, `max`, `minLength` and `maxLength` keys of a `getArguments()` entry become `minimum`, `maximum`, `minLength` and `maxLength`, after the type keywords. An argument without constraints yields exactly the schema it did before.
- **Only backed enums are expected.** The extension's own compile step rejects a pure enum outright, so one cannot reach this mapper through a registered route. An external caller passing one gets `{"type": "string", "enum": []}` rather than an exception.

`JsonSchemaMapper` gained a second `@api` method in **`1.1.0`**: `objectSchemaForClass(string $class, array &$referenced = []): array`. Where `schemaForType()` maps a single argument's type, `objectSchemaForClass()` maps a whole DTO class: its public properties (plain or promoted constructor properties alike) become an object schema's `properties`, used by [`#[Returns]`](../usage/openapi.md#declaring-a-response-schema) to describe a route's response body:

```php
$schema = $this->schemas->objectSchemaForClass(CourseDto::class);
// {"type": "object", "properties": {"id": {"type": "integer"}, "title": {"type": "string"}, …}, "required": ["id", "title"]}
```

- **Scalar, backed enum and Extbase domain object properties follow `schemaForType()`**, so the two methods never disagree about them: a backed enum or domain object property is never treated as a nested DTO. Any other class-typed property is a nested DTO and is inlined by mapping it recursively, unless it causes a cycle (see `$ref` below).
- **Some property types map differently than the same type as an argument**, because a response value is serialized PHP data rather than a raw query string:

  | Property type | Resulting schema |
  |---|---|
  | Untyped, `iterable`, an interface (`BackedEnum` and `UnitEnum` included), or an intersection type (`A&B`) | `{}` (constrains nothing) |
  | A union (`int\|string\|null`) | `{"anyOf": [<one schema per member>]}`, each member mapped like a property of that type; a `null` member becomes `{"type": "null"}`, a `false` member `{"const": false}` and a `true` member `{"const": true}` |
  | `object` | `{"type": "object"}` |
  | `self`, `parent` | the declaring class, or its parent class, mapped as that DTO (a `$ref` when it is still being mapped) |

- **`required` lists every non-nullable property without a default.** A nullable property, or one with a default value (including a promoted constructor parameter's default), is omitted from `required`; the key itself is left out of the schema entirely when nothing qualifies, rather than emitted as `"required": []`. Untyped properties count as nullable.
- **A nullable typed property accepts `null` in its schema**, because a missing key and an explicit `null` are different things. A scalar, array or entity property widens its `type` (`?string` becomes `{"type": ["string", "null"]}`), a backed enum also gains `null` in its `enum` list, and a nested DTO or a `$ref` becomes `{"anyOf": [{…}, {"type": "null"}]}`. A nullable union already contains its `null` member, and `{}` (`mixed`, interfaces) accepts `null` anyway, while `?false` and `?true` become `anyOf` with their `const` and `{"type": "null"}`, so neither is wrapped.
- **A DTO that reaches itself again becomes a `$ref`.** A property typed as a class that is still being mapped further up (`public ?NodeDto $parent` inside `NodeDto`, or `A` to `B` to `A`) is emitted as `{"$ref": "#/components/schemas/<ShortName>"}` instead of being inlined forever. Pass a second, by-reference argument to learn which classes were referenced that way: `objectSchemaForClass(NodeDto::class, $referenced)` sets `$referenced` to `[NodeDto::class]`. Your document has to define each of them under its short name.
- **Empty schemas are `stdClass` objects** inside the returned array, so `json_encode()` writes `{}` rather than `[]`: an unconstrained property, the `items` of an `array`, and the `properties` of a DTO without public properties. Compare such values as JSON rather than with `===`. `schemaForType('mixed')` itself still returns the empty array `[]`; convert it with `(object) []` before you embed it in a document.
- **The one-argument call still works, but its output changed** in the release that added `$referenced`: untyped, interface, union and pseudo-typed properties now yield `{}`, `anyOf` or `const` instead of `{"type": "string"}`, empty schemas and empty `properties` are `stdClass` instead of `[]`, and a cycle yields a `$ref` that the caller has to resolve through `$referenced` instead of overflowing the stack.
