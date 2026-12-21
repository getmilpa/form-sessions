---
name: form-sessions
description: Build a multi-step PSR-15 form with server-side answers and a single-use final submission.
---

# Using milpa/form-sessions

Composer autoloads the library. Omit it from plugin requirements.

1. Create a `Milpa\Command\Operation` for each page. Declare scalar form properties. Keep the business effect in a separate callback.
2. Match an explicit route with `Milpa\WebSecurity\PathMatcher`. Use the factory in `config/routes.php` to compose `OpaqueSessionMiddleware`, `SessionHardeningMiddleware` and `CsrfMiddleware`. Supply a shared CSRF token store and a PSR-17 response factory.
3. In the lazy endpoint factory, use `Milpa\FormSessions\FormFlow` with an ordered list such as `[new FormStep('first', $first), new FormStep('last', $last)]`. Use `new SqliteFormSessionStore($absolutePath, $clock)` for workers on one host or a shared `InMemoryFormSessionStore` instance for a single process.
4. Return `new FormSessionHandler($flow, $store, $responses, $onCommit)` or use the builder in `config/endpoint.php` with a flow factory, clock, response factory, business callback and shared SQLite path. The default scope reads `milpa.session_id`. Resolve a custom scope from trusted application identity only. Submit the rendered fields as a parsed POST body. Preserve the hidden controls. Read an earlier page with `?_draft=ID&_step=first`. Saving a step removes every later answer.
5. Display a 422 field error. On 409, read the current draft again if available. The final confirmation calls `$onCommit($valuesByStep, $draftId)` once at most and expects a PSR-7 response. A failure consumes the claim. Reconcile the effect using the draft ID before starting a new application.

Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency.
