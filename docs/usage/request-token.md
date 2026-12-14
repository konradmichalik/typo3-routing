[Docs](../README.md) › [Usage](../usage.md) › [Authentication & CSRF](authentication.md) › CSRF request token

# `#[RequireRequestToken]` (CSRF)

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

## Issuing the token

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
