# Upgrading Forms to NVL Light

Replace one-operation Actions and their Contracts with `FormLifecycle`, `FormReader`, `FormSubmissions`, `FormEntries` and `FormAnalytics`. Pass native arrays and an explicit management actor. Package DTOs, HTTP controllers/routes/middleware, TypeScript registration, legacy event aliases and deprecated Tenancy integration are removed without compatibility aliases.

Public consumers call `FormSubmissions::submit($form, $fields, $protection)`. Its complete security and persistence workflow returns `FormEntry|FormSubmissionReceipt`. For a receipt, project `result_id`; do not expect a form entry for an external handler. Reuse the consumer fixtures for request/session extraction and response projection. Existing handler and callback ports now take explicit array context, never Request.

Keep revision checks and locale maps when adapting mutation DTOs. Use `translation_mode` patch/replace and pass `expected_revision` on update. Retain the supplied native Session when using CSRF, and the verified public site context when using native Ownership.

Default models load without Ownership installed. Native owned subclasses and canonical child inheritance remain supported. The deprecated bridge and automatic old-schema conversion are retired; released migration files and consumer records are retained. Existing storage adoption remains an explicit native Ownership operation with reviewed mappings.

Management gates remain default-deny. No ambient Auth/Request user is substituted for a missing actor. Drain legacy queued model-bearing event payloads before upgrading and restart workers. Listen to canonical `FormChanged` / `FormEntryChanged` events; publication remains local source-after-commit, not an outbox.

Use the coordinated 7.x peer dependency line. Bounded native exports retain the absolute-local-path API and reject unsupported remote disks or configured row/column/byte overflow. Export files now live beneath a Form-specific private directory. Exporting no longer deletes older files implicitly: configure the separate disabled-by-default `FormRetention` capability, explicit host Gate and positive ages before scheduling cleanup. Run both previews and destructive retention outside host transactions. Existing legacy flat exports require reviewed host cleanup. Entry legal holds and privacy policies still apply; no retention age is inferred from an existing installation.

`availableFrom` and `availableUntil` offsets are now converted to the application timezone before storage. Rows written earlier from offset input kept the input wall clock; review them if you supplied non-UTC offsets. `rateLimitPerHour` now rejects values above 2147483647.

`FormReader::options()` and `FormReader::suggestions()` now authorize the management actor through `nvl-forms.authorization.gate`. Pass the actor you already pass to `search()`: `$reader->options($filters)` becomes `$reader->options($filters, $actor)`, and `$reader->suggestions($query, $limit)` becomes `$reader->suggestions($query, $limit, $actor)`. Without an authorized actor, or inside a public owner-site context, both throw `AuthorizationException`; use `FormReader::get()` for public form resolution.

`FormEntries::update()` now rejects text fields that are not valid UTF-8 or contain NUL bytes, as public submission already did. Entries previously updated on PostgreSQL with NUL bytes were stored truncated at the first NUL. Submission origins whose host and port exceed 255 characters now fail origin validation. Pass forms and entries to services with their stored keys: a persisted model whose key was changed in memory now throws `ModelNotFoundException` instead of acting on a different record.

Forms 7.4.0 requires `nvl/core` ^7.4.0, and Core 7.4.0 conflicts with earlier Forms releases: upgrade both packages in the same `composer update`.

Public render, schema and token flows must use publicly available forms. `FormReader::schema()` and `PublicFormTokenService::issue()` now throw `FormSubmissionRejectionException` (403) for draft, paused, archived or out-of-window forms. Resolve anonymous render data with `FormReader::getPublic()` instead of `get()`, and map the 403 like an unavailable submission. Keep `get()` for host flows that apply their own availability decision. `issue($form, site: $site)` now uses `nvl-forms.public.token_ttl_minutes`; a later explicit expiry is capped, and outstanding tokens signed with a longer lifetime stop validating.

New registration fingerprints are an HMAC keyed from `app.key`. Existing rows keep their unkeyed fingerprints, and duplicate checks still match them, so no migration is required. They are rewritten in keyed form when their email or session is redacted, or cleared when the entry is anonymized. When you rotate `APP_KEY`, list the old key in `app.previous_keys` for as long as registrations made under it must stay unique; a key removed from that list stops matching. Custom receipt payload digests remain unkeyed SHA-256 values of the handler payload.

Anonymization now also clears request metadata on analytics events. New submission and spam events store `metadata.entry_id`. Events written by earlier releases have no link and are matched by the entry's exact IP address, user agent and session on the same form. An earlier event whose entry was anonymized before this release keeps its metadata. Clear such events with `FormRetention` analytics ages or a reviewed host cleanup.

The package no longer ships the `security.rate_limit.max_attempts` and `security.rate_limit.decay_minutes` defaults, which it never read. A host HTTP throttle that reads them from `nvl-forms` must set them in its own configuration or fall back to its own defaults. The consumer fixture now reads `nvl-forms.routes.public.throttle.max_attempts` and `decay_minutes`, falling back to 10 and 1.

With a limit of N, an IP address previously could make N submissions and was then blocked with a recorded violation. It is now blocked only by attempt N + 1. Existing `violation_count` values recorded by the earlier behavior are kept and still raise the spam reputation score for that address on that form; reset them with `whitelistIpAddress()` where needed.

Spam-scored entries no longer deliver entry callbacks. If a host relied on callbacks to review spam, list entries with `is_spam=true` instead.
