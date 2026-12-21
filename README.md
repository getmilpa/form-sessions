<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# Milpa Form Sessions

Collect answers across several screens and call one business function at
confirmation. A draft belongs to one flow and one owner. Earlier answers
stay on the server. An edit discards the following steps. Two PHP workers
sharing a local SQLite file can accept the same final submission **at most
once per draft**.

## Use an explicit route

This is a PHP 8.3+ Composer library. Use `milpa/form-sessions` in the
application's Composer dependencies when available to your repository.
Composer provides autoloading. No plugin or global middleware is installed.

The example expects a PSR-17 response factory `$responses`, a PSR-20 clock
`$clock`, your existing PSR-15 `$fallback` and a private, writable absolute
directory `$privateDir`. The application supplies two `Milpa\Command\Operation`
values. The first has a `name` field and the second has a `seats` field.
The application function `$register` stores a registration under the draft
ID. Authorize the current user before exposing the endpoint.

```php
use Milpa\FormSessions\FormFlow;
use Milpa\FormSessions\FormStep;
use Milpa\WebSecurity\FileCsrfTokenStore;
use Milpa\WebSecurity\PathMatcher;
use Psr\Http\Message\ResponseInterface;

$mount = require __DIR__ . '/vendor/milpa/form-sessions/config/routes.php';
$build = require __DIR__ . '/vendor/milpa/form-sessions/config/endpoint.php';
$define = static fn () => new FormFlow('join', [
    new FormStep('profile', $profile),
    new FormStep('plan', $plan),
]);
$commit = static function (array $values, string $id) use ($responses, $register): ResponseInterface {
    $register($id, $values['profile']['name'], $values['plan']['seats']);
    return $responses->createResponse(201);
};
$endpoint = $build($define, $clock, $responses, $commit, $privateDir . '/drafts.sqlite');

$handler = $mount(
    new PathMatcher(['/join']),
    $fallback,
    $endpoint,
    new FileCsrfTokenStore($privateDir . '/csrf.json', 3600),
    $responses,
);
```

Dispatch with `$handler->handle($request)`. The example uses the defaults of
`milpa/web-security`. Serve over HTTPS and supply PSR-7 cookie parameters,
query parameters and a parsed form body. The matcher also selects descendants
of `/join`. Unmatched requests go directly to the fallback. No form classes,
cookies or SQLite handles are needed for those routes.

`OpaqueSessionMiddleware` establishes `milpa.session_id`.
`SessionHardeningMiddleware` adds the session cookie and private response
headers. `CsrfMiddleware` validates writes before creating the endpoint.
Keep this chain when mounting the handler yourself. A token attribute alone
does not verify CSRF. The handler expects the default token attribute and
`_csrf` field. Ignore client input when setting trusted attributes.

The factory from `config/endpoint.php` keeps one handler per returned
closure. Pass an explicit `null` for the SQLite path only when one process
retains that closure for all steps. Supply callbacks that can be reused
across requests. For a custom store, provide your own lazy factory returning
`new FormSessionHandler($flow, $store, $responses, $commit)` from
`Milpa\FormSessions`.

The default owner is the opaque session ID. For authenticated flows, pass
`ownerScope:` a server-side resolver accepting a request and returning a
stable, nonblank string of at most 256 bytes. Include the tenant when
necessary. Rotate the session on identity changes. A session ID alone
cannot authorize a business operation.

## Navigation

1. `GET /join` opens a draft and renders the first step. Submit the rendered
   form with POST. Keep `_draft`, `_token`, `_step` and `_csrf`. Submit only
   fields of the current step. The browser never has to repeat earlier answers.
2. A successful step rotates the revision and renders the next page.
   `GET /join?_draft=ID` reads the current page. To edit, request
   `GET /join?_draft=ID&_step=profile`. This displays that step's own values.
   Reading an older step preserves progress. Saving it invalidates the entire
   suffix even if its values were unchanged.
3. After the last page the handler renders a separate confirmation form.
   Its POST has `_step=@commit` and the other controls only. The callback
   receives the typed values grouped by step and the draft ID. Returning a
   response records success regardless of its HTTP status. Throw on failure.

| Response | Meaning |
|---|---|
| 200 | Current form or confirmation page |
| 403 | Missing trusted session or CSRF context, invalid CSRF token in the middleware, or unsuitable action path |
| 405 | Only GET and POST are supported |
| 409 | Unknown, expired, foreign, stale or consumed draft, invalid navigation, unexpected fields or exhausted capacity |
| 413 | The encoded draft would exceed its byte budget |
| 422 | A field failed validation. The previous valid revision is unchanged |

Every valid transition rebinds the retained inputs to the current Operation
schemas. The final POST revalidates every page. `milpa/forms` supplies
`OperationFormBinder` and `FormHtmlRenderer`. The first language in
`Accept-Language` selects localized errors. Labels, values, messages and hidden
controls are escaped. The step handlers in the Operation objects never run.

## Limits and responsibilities

- Declare 1–32 distinct steps. Flow and step names match
  `[a-z][a-z0-9_-]{0,47}`. Use a new flow ID for incompatible business
  meanings or schema changes. Field names match `[A-Za-z][A-Za-z0-9_-]{0,63}`.
  Only scalar string, integer, number and boolean properties supported by
  `milpa/forms` are accepted. Its schema subset and coercion rules apply.
  In particular a required checkbox does not mean consent. Enforce explicit
  consent, authorization and cross-field rules in your application.
- The absolute lifetime starts at creation. `ttlSeconds` defaults to 1800
  and accepts 1–86400. The store checks the clock under its lock and purges
  expired rows on use. A submission can never recreate an expired ID.
- `maxBytes` defaults to 65536 and accepts 256–262144. It measures the JSON
  encoding of all retained raw field values, including their keys. Bound
  request size before parsing. Limit traffic on draft creation endpoints.
  Each store accepts a `capacity` of 1–100000 records, default 1024.
  Terminal records occupy a slot until expiry.
- Use one `InMemoryFormSessionStore($clock)` instance across steps for a
  single worker. A fresh instance starts empty. The SQLite adapter needs
  `ext-pdo_sqlite` on first use. Its constructor performs no filesystem I/O.
  Use a shared file on a local filesystem supporting WAL. All workers should
  use the same clock policy and capacity. Set `busyTimeoutMs` from 1 to
  60000 (default 5000). Storage errors propagate. Protect the directory,
  WAL, backups and logs. Avoid storing secrets in drafts or recording links
  containing draft IDs. Logical deletion cannot erase old backup copies.

## What a single-use claim guarantees

SQLite uses `BEGIN IMMEDIATE` and a conditional revision check. The store
persists `open → committing` and removes the answers from the live record
**before** dispatching the callback. The callback runs outside the
transaction. A competing final submission receives a conflict. A normal
return records `committed`. An exception records `failed` and propagates.
Neither outcome permits another invocation.

A crash after reservation or a failed settlement can leave `committing`
with an unknown business outcome. A long-running callback may outlive
the record's TTL. Expiry never cancels an effect or grants a replay.
Reconcile with a durable application record keyed by draft ID. Starting
a new draft is a distinct operation. Use application-level uniqueness
when separate drafts could represent the same order.

See [contributing](CONTRIBUTING.md) for the checks and [the usage guide](skills/form-sessions/SKILL.md)
for integration steps.

[Security](SECURITY.md) · [Apache-2.0](LICENSE)
Copyright 2026 Rodrigo Vicente - TeamX Agency.

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=form-sessions)**.
