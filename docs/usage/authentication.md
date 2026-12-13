[Docs](../README.md) › [Usage](../usage.md) › Authentication & CSRF

# Authentication & CSRF

Two optional attributes protect a route: `#[Authenticate]` decides who may call it, and `#[RequireRequestToken]` adds CSRF protection to state-changing endpoints.

> [!IMPORTANT]
> Routes are **public by default**. Nothing is protected until you add one of them.

- [`#[Authenticate]`](#authenticate)
- [Class-level `#[Authenticate]`](#class-level-authenticate)
- [Built-in authenticators](#built-in-authenticators)
  - [`BearerTokenAuthenticator`](#bearertokenauthenticator)
  - [`FrontendUserAuthenticator`](#frontenduserauthenticator)
  - [`BackendUserAuthenticator`](#backenduserauthenticator)
  - [Custom authenticators](#custom-authenticators)
- [Caching authenticated routes](#caching-authenticated-routes)
- [`#[RequireRequestToken]` (CSRF)](#requirerequesttoken-csrf)
  - [Issuing the token](#issuing-the-token)
- [Deployment notes (Bearer)](#deployment-notes-bearer)

## `#[Authenticate]`

`#[Authenticate]` names a [`RouteAuthenticatorInterface`](../../Classes/Authentication/RouteAuthenticatorInterface.php) implementation that decides whether a request may reach the controller. Authentication is *code behind an interface*: the attribute only selects which authenticator applies and passes options through.

```php
use KonradMichalik\Typo3Routing\Attribute\{Authenticate, Route};
use KonradMichalik\Typo3Routing\Authentication\BearerTokenAuthenticator;

#[Route(path: '/api/partner/report', name: 'partner_report')]
#[Authenticate(BearerTokenAuthenticator::class, options: ['envName' => 'PARTNER_A_TOKEN'])]
public function report(): ResponseInterface
{
    // Reached only with a valid "Authorization: Bearer <token>".
}
```

| Parameter       | Type                  | Default | Description                                                          |
|-----------------|-----------------------|---------|----------------------------------------------------------------------|
| `authenticator` | `class-string`        | –       | FQCN of a registered `RouteAuthenticatorInterface` service.          |
| `options`       | `array<string,mixed>` | `[]`    | Passed verbatim to `authenticate()`.                                 |

- The attribute is **repeatable, and multiple attributes are combined with OR**: the route is reachable as soon as *one* authenticator accepts. The real case: "a logged-in FE user **or** a valid token".
- When every authenticator rejects, the dispatcher returns `401 Unauthorized` (RFC 9457 `application/problem+json`).
- A referenced class that is not a registered service, or does not implement the interface, is a **build-time error**.

> [!IMPORTANT]
> A route without `#[Authenticate]` is public. Audit your open endpoints at any time with `vendor/bin/typo3 routing:debug --unprotected`.

## Class-level `#[Authenticate]`

`#[Authenticate]` may also sit on the **controller class**, where it supplies the default for every method route that does not declare its own: the same fallback model as a class-level [`#[Cors]`](cors.md#per-route-overrides-with-cors).

```php
#[Authenticate(FrontendUserAuthenticator::class)]
final class AccountController implements RouteControllerInterface
{
    // No own #[Authenticate]: falls back to the class-level FrontendUserAuthenticator.
    #[Route(path: '/api/account', name: 'account_show')]
    public function show(): ResponseInterface { /* … */ }

    // Own #[Authenticate] wins entirely over the class-level one — not merged.
    #[Route(path: '/api/account/support', name: 'account_support')]
    #[Authenticate(BackendUserAuthenticator::class)]
    public function support(): ResponseInterface { /* … */ }
}
```

A method's own `#[Authenticate]` attribute(s) always replace the class-level list entirely rather than combining with it: the same rule as `#[Cors]`. `routing:debug --unprotected` audits the *resolved* authenticator per route, so it reflects the class-level fallback without any extra configuration.

> [!CAUTION]
> A class-level attribute is **never inherited by a subclass** (PHP reflects only the concrete class's own attributes). If an abstract base declares routes *and* a class-level `#[Authenticate]`, a concrete subclass that inherits those routes without repeating the attribute gets **no fallback at all**: the inherited routes become public. When sharing routes through a [base class](route-groups.md#sharing-route-definitions-through-a-base-class), either keep `#[Authenticate]` on the shared method (which *is* inherited) or repeat the class-level attribute on every concrete subclass.

## Built-in authenticators

### `BearerTokenAuthenticator`

Compares `Authorization: Bearer <token>` against a secret read from a **process environment variable**. Only the variable *name* is ever stored in config: never the value.

- `options['envName']` overrides the variable name; otherwise the `bearerTokenEnvName` extension setting is used, defaulting to `ROUTING_BEARER_TOKEN`.
- **Fails closed**: an unset/empty expected token rejects every request. The comparison is constant-time (`hash_equals`). The token is never logged or echoed.
- Bearer tokens are **CSRF-immune** (a foreign origin cannot set the `Authorization` header), so they need no request token.
- If the `Authorization` header itself never reaches PHP (see the Apache warning below), the authenticator also accepts the token from the `REDIRECT_HTTP_AUTHORIZATION` server param, which some `mod_rewrite` setups populate even without `CGIPassAuth`. This is defense-in-depth, not a substitute for fixing the web server config.

> [!WARNING]
> **Apache + PHP-FPM (`mod_proxy_fcgi`) strips the `Authorization` header by default.** The symptom is a `401 Unauthorized` even though the sent token exactly matches the expected environment variable: the header simply never arrives at PHP, so `getHeaderLine('Authorization')` is always empty.
>
> Fix: add `CGIPassAuth On` to the `.htaccess` or vhost configuration. Note that a vhost configuration can silently override a `.htaccess` directive: if the header is still missing after adding `CGIPassAuth On`, verify with `apachectl -M` (is `mod_proxy_fcgi` even the module in play?) or a debug dump of the incoming request headers before assuming the fix didn't work.

### `FrontendUserAuthenticator`

Passes when a frontend user is logged in (`Context` `frontend.user` aspect). Optionally constrain to groups: `options['groups']` (`list<int>`) passes only when the user is a member of at least one.

### `BackendUserAuthenticator`

Passes when a backend user is logged in (`Context` `backend.user` aspect): useful for admin/diagnostic endpoints on the frontend.

> [!NOTE]
> `FrontendUserAuthenticator` / `BackendUserAuthenticator` only work when the dispatcher runs **after** the corresponding TYPO3 auth middleware. The default middleware placement already guarantees this (see [Middleware placement](../configuration.md#middleware-placement)). A Bearer-only setup needs neither.

### Custom authenticators

Implement the interface and register the class as a service (autoconfiguration is enough), then reference it in `#[Authenticate]`:

```php
final readonly class ApiKeyAuthenticator implements RouteAuthenticatorInterface
{
    public function authenticate(ServerRequestInterface $request, array $options = []): bool
    {
        return hash_equals($this->expectedKey(), $request->getHeaderLine('X-Api-Key'));
    }
}
```

Authenticators run before the request body is validated. One that reads the body, for example to verify a signature over the payload, receives it unchecked and has to handle a malformed one itself.

## Caching authenticated routes

Authenticated routes are **never served from the shared response cache** (the cache key does not vary by identity, so a cached entry would leak one client's response to another). The dispatcher forces `no-store` for any route with an `#[Authenticate]` attribute: combining it with `#[Cache]` raises a build-time **warning** and the cache is ignored.

## `#[RequireRequestToken]` (CSRF)

For **session-based, state-changing** endpoints (FE/BE user, `POST`/`PUT`/`PATCH`/`DELETE`), add `#[RequireRequestToken]`. It verifies TYPO3's CSRF-like [request token](https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/ApiOverview/Authentication/AuthenticationService/CSRFlikeRequestTokenHandling.html); a missing, unverifiable, or wrong-scope token yields `403 Forbidden`.

```php
#[Route(path: '/api/account/update', methods: ['POST'], name: 'account_update')]
#[Authenticate(FrontendUserAuthenticator::class)]
#[RequireRequestToken(scope: 'routing/account-update')]
public function update(ServerRequestInterface $request): ResponseInterface { /* … */ }
```

| Parameter | Type          | Default                | Description                                          |
|-----------|---------------|------------------------|------------------------------------------------------|
| `scope`   | `string\|null`| `routing/<routeName>`  | Token scope; derived from the route name when omitted. |

- Only enforced for `POST`/`PUT`/`PATCH`/`DELETE` (compared case-insensitively, like route matching); safe methods are not CSRF-relevant. On a route accepting any method (`methods: []`, allowed since `1.6.0`, earlier releases rejected it at build time), the token is required for exactly those methods; any other method, such as `PURGE`, passes without one, so the controller must not change state on it. Putting it on a route that lists none of them (e.g. **GET-only**) is a build-time error.
- TYPO3 reads the token from the `__RequestToken` body field only for upper-case `POST`, `PUT` and `PATCH`. A `DELETE` or a lower-case method (`fetch()` leaves `patch` as written) has to send it in the `X-TYPO3-RequestToken` header, otherwise it is rejected.
- It is **redundant for Bearer-protected** routes (harmless, but unnecessary).
- [`routing:lint`](../reference/commands.md#routinglint) reports a `FrontendUserAuthenticator` or `BackendUserAuthenticator` route that accepts a state-changing method without it as `missing-request-token`.

### Issuing the token

Render a token for the scope into the page that hosts the calling JavaScript with the `routing:requestToken` ViewHelper, then send it back in the `X-TYPO3-RequestToken` header (or the `__RequestToken` body parameter):

```html
<script>
  const token = '{routing:requestToken(scope: "routing/account-update")}';
  const url = '{routing:uri(route: \'account_update\')}';
  fetch(url, {
    method: 'POST',
    headers: { 'X-TYPO3-RequestToken': token, 'Content-Type': 'application/json' },
    body: JSON.stringify({ /* … */ }),
  });
</script>
```

Issuing the token also emits the signing nonce cookie that the verification needs: without rendering the token on the page, the client cannot produce a valid one.

## Deployment notes (Bearer)

A static Bearer token is a shared secret read from the process environment. These three things cost hours in the DDEV → production transition:

1. **TYPO3 does not load `.env` itself.** The token must be a real process environment variable.
   - DDEV: `web_environment` in `.ddev/config.yaml` (keep the secret in a gitignored `config.local.yaml`).
   - Production: a hosting/container environment variable.
1. **php-fpm `clear_env`.** fpm clears the pool environment by default (`clear_env = yes`), so `getenv()` returns `false` even though the variable is set in the container. Set `clear_env = no` or add `env[ROUTING_BEARER_TOKEN] = …` to the pool. This is the classic "works locally, breaks in production".
1. **The `Authorization` header.** Apache does not always pass it through CGI/FPM: enable `CGIPassAuth On` or add a rewrite that sets `HTTP_AUTHORIZATION`.

> [!CAUTION]
> Serve Bearer-protected endpoints over **HTTPS only**: a static token is a shared secret sent in clear text on the wire.
