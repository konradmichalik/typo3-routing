[Docs](../README.md) › [Usage](../usage.md) › Typed controller arguments

# Typed controller arguments

Instead of reading values off the request by hand, declare them as **typed method parameters**. The extension reflects each routed method's signature at container-compile time and resolves the arguments at dispatch:

| Parameter shape                   | Resolved from                          |
|-----------------------------------|----------------------------------------|
| `ServerRequestInterface $request` | The PSR-7 request itself.              |
| A name matching a path `{placeholder}` | The matched path segment.         |
| A name matching a [`host`](host-and-scope.md#wildcards-and-multiple-hosts) `{placeholder}` | The matched host label. |
| `UploadedFileInterface $file`     | The [uploaded file](#uploaded-files) of that name. |
| Any other scalar name             | Query string, then request body.       |

Values are coerced to the declared type (`int`, `float`, `bool`, `string`, `array`, `mixed`; untyped = raw string), including **backed enums**. A value that cannot be coerced, or a missing parameter without a default, yields a **400** before the controller runs. Optional parameters use their PHP default; nullable parameters become `null` when absent. An empty value (`?page=`, typically an empty form field) counts as absent for a parameter with a PHP default, except for `bool`, where it stays `false`.

> [!NOTE]
> The request **body** is read as form fields for `application/x-www-form-urlencoded`/`multipart` POSTs, and decoded from the raw stream for `application/json` requests: so JSON payloads (and any `PUT`/`PATCH` body) bind to parameters the same way. The body stream stays rewound, so a controller that injects `ServerRequestInterface` can still read it.

```php
#[Route(path: '/api/courses/{id}', name: 'course_show', requirements: ['id' => '\d+'])]
public function show(int $id, int $page = 1, ?string $sort = null, ServerRequestInterface $request): ResponseInterface
{
    // $id   ← path placeholder, cast to int
    // $page ← ?page=… query param, defaults to 1
    // $sort ← ?sort=… query param, null when omitted
    // $request ← the full request, still available when you need headers/body
    // …
}
```

> [!NOTE]
> [`requirements`](../reference/route-requirements.md) validates the *format* (regex) of inputs and runs first; typed parameters handle the *type* mapping. Use them together: a placeholder constrained by `requirements: ['id' => '\d+']` plus an `int $id` parameter gives you a guaranteed, type-safe value.
>
> Unsupported parameter shapes (union/intersection types, non-request objects, pure non-backed enums) are rejected at compile time with a clear `LogicException`, so misuse surfaces during container build, not at runtime.

- [Backed enums](#backed-enums)
- [Entity resolution](#entity-resolution)
- [Variadics](#variadics)
- [Uploaded files](#uploaded-files)
- [Overriding the source with `#[Param]`](param-attribute.md): another lookup key, a pinned source, a requirement, a description and value constraints

## Backed enums

A **backed enum** parameter is resolved from its backing value (string-compared, so `?priority=5` resolves an `int`-backed case). An unknown value yields a **400**.

```php
enum Status: string { case Active = 'active'; case Inactive = 'inactive'; }

#[Route(path: '/api/users/{status}', name: 'users_by_status')]
public function byStatus(Status $status): ResponseInterface
{
    // /api/users/active → Status::Active
}
```

## Entity resolution

A parameter typed as an **Extbase domain object** (any class implementing `TYPO3\CMS\Extbase\DomainObject\DomainObjectInterface`) resolves to the hydrated record. The raw identifier is read using the same source rules as any other parameter (path placeholder, query, or body), then looked up via TYPO3's `PersistenceManagerInterface::getObjectByIdentifier()`; no repository wiring needed.

```php
use MyVendor\MyExtension\Domain\Model\News;

#[Route(path: '/api/news/{news}', name: 'news_show')]
public function show(News $news): ResponseInterface
{
    // /api/news/42 → the News record with uid 42, already hydrated
}
```

A malformed identifier (not an integer) yields a **400**, same as an invalid `int` parameter. A well-formed identifier with no matching record yields a **404**, regardless of whether the parameter is nullable; nullability only governs a *missing* input, not one that fails to resolve. Variadic entity parameters (`News ...$items`) are rejected at compile time.

A deleted, hidden, not yet started or expired record resolves as **404**, and so does a record whose `fe_group` excludes the current frontend user. This covers the bound record only: relations Extbase loads on it are not filtered by `fe_group` (see [Records](records.md#pitfalls)). Entity binding does not restrict by storage page or apply a workspace overlay: a record on any page/pid is resolvable by uid.

> [!WARNING]
> Apart from `fe_group`, entity binding resolves **any** valid identifier: it is a lookup, not an ownership check. A client can request `/api/news/{news}` for any uid, so a route exposing user- or tenant-scoped records must enforce access itself: guard it with [`#[Authenticate]`](authentication.md) and verify ownership in the controller. Treat the resolved object like any untrusted `id` parameter (an IDOR risk if left unchecked).

Building a list *and* detail endpoint over the same table is common enough to have its own recipe: see [Records](records.md).

## Variadics

A **variadic** parameter collects zero or more values from a single input array (`?ids[]=1&ids[]=2`), each coerced to the element type. An absent input yields no arguments.

```php
#[Route(path: '/api/courses', name: 'courses_filter')]
public function filter(int ...$ids): ResponseInterface
{
    // /api/courses?ids[]=3&ids[]=7 → filter(3, 7)
}
```

## Uploaded files

A parameter typed `Psr\Http\Message\UploadedFileInterface` resolves from the request's `getUploadedFiles()`, looked up by the parameter name or its [`#[Param(name:)]`](param-attribute.md). Form fields of the same `multipart/form-data` request bind to the other parameters as usual.

```php
use Psr\Http\Message\UploadedFileInterface;

#[Route(path: '/api/documents', name: 'document_upload', methods: ['POST'])]
public function upload(UploadedFileInterface $file, string $title, ?UploadedFileInterface $thumbnail = null): ResponseInterface
{
    // $file      ← the "file" part of the multipart body, 400 when missing
    // $title     ← the "title" form field
    // $thumbnail ← null when the field is absent or left empty
}
```

- A **missing** required file yields the same **400** as any missing parameter. A nullable parameter or one with a default becomes `null`. An empty file field (`UPLOAD_ERR_NO_FILE`) counts as missing.
- A file whose upload **failed** yields an error naming the parameter, optional or not: **413** for a size limit (`UPLOAD_ERR_INI_SIZE`, `UPLOAD_ERR_FORM_SIZE`), **400** for a partial upload. A server-side failure (`UPLOAD_ERR_NO_TMP_DIR`, `UPLOAD_ERR_CANT_WRITE`, `UPLOAD_ERR_EXTENSION`) throws a `RuntimeException` with the PHP error code, which reaches TYPO3's error handling and its log like any unexpected exception.
- A `POST` whose `Content-Length` exceeds `post_max_size` yields a **413**, even for an optional file: PHP discards such a body entirely, files and form fields alike.
- PHP parses uploads for **`POST`** only, so on `PUT`, `PATCH` or `DELETE` the file is always missing. A route with an upload argument triggers a warning at container build when it does not allow `POST`, or when it also allows `PUT` or `PATCH`.
- **One file per parameter.** Several files under one name (`file[]`) yield a **400**, and a variadic `UploadedFileInterface ...$files` is rejected at compile time. Inject `ServerRequestInterface` and read `getUploadedFiles()` for multi-file fields.
- Only the interface itself is resolvable, not a concrete implementation class.
- A `#[Param(source:)]`, a `{placeholder}` of the same name and a requirement (on `#[Route]` or `#[Param]`) are rejected at compile time.
- An `array` parameter bound from a form field of the same request needs a bracketed field name (`tags[]`). PHP parses a multipart body like a form, so a repeated plain `tags` field keeps only its last value.

The extension validates neither size nor media type. Check `getSize()` in the controller. `getClientMediaType()` and `getClientFilename()` are whatever the client sent, so treat both as untrusted input: verify the type from the file content on the server (for example with `finfo`) before relying on it. The [OpenAPI export](openapi.md) describes such a route with a `multipart/form-data` request body in which the file is `{"type": "string", "format": "binary"}`.
