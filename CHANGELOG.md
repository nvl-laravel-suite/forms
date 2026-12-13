# Changelog

All notable changes to `nvl/forms` are documented here.

## [Unreleased]

## [8.1.0] - 2026-12-13

<!-- NVL GENERATED CHANGES START -->
### Changed

- align nvl/activity and all remaining packages with PostgreSQL morph safety, --json doctors, and extendable factories
<!-- NVL GENERATED CHANGES END -->

## [8.0.1] - 2026-12-10

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden all 26 packages, sync v8 docs and Boost skills for production
<!-- NVL GENERATED CHANGES END -->

## [8.0.0] - 2026-12-09

### Breaking Changes

- Advance to NVL Light family 8.0.0 and remove multi-tenant `nvl/ownership` isolation, adoption adapters, and `HasOwnership` model coupling.

## [7.4.1] - 2026-12-07

### Added

- `FormReader::getPublic($form)` resolves a form only when it is active and inside its availability window, and otherwise throws `FormSubmissionRejectionException` with status 403. `FormSubmissions::submit` uses it.
- `PublicFormTokenService::issue()` accepts an omitted expiry and then uses `nvl-forms.public.token_ttl_minutes`.

### Changed

- `FormReader::schema()` and `PublicFormTokenService::issue()` require a publicly available form. Draft, paused, archived and out-of-window forms throw `FormSubmissionRejectionException` with status 403 instead of returning their schema or a signed token. `FormReader::get()` still resolves any status for host flows that apply their own availability decision.
- Public token lifetimes are capped by `nvl-forms.public.token_ttl_minutes`. A later explicit expiry is shortened to that lifetime, and validation rejects tokens signed with a longer lifetime.
- Registration fingerprints are stored as an HMAC derived from `app.key` instead of an unkeyed SHA-256 of the email or session. Duplicate checks still match fingerprints stored by earlier releases and those derived from `app.previous_keys`.
- Spam-scored entries are still stored with `is_spam=true` and returned, but no longer deliver `EntryCallbackRegistry` callbacks. The custom-handler path keeps rejecting the same score with 422.
- Removed the unread `security.rate_limit.max_attempts` and `security.rate_limit.decay_minutes` defaults. Per-form submission limits use `rate_limit_per_hour`; HTTP throttling stays consumer-owned.

### Fixed

- `FormEntries::anonymize()` also clears the registration fingerprint and payload digest, the fingerprint of a custom receipt for the same registrant on the form, and the IP address, user agent and session of the linked submission or spam analytics event.
- `FormEntries::redact()` clears the copies derived from redacted fields: the payload digest for content fields, the raw user agent in `security_flags.suspicious_user_agent`, and request metadata on the linked analytics event. An email or session redaction rewrites a legacy unkeyed fingerprint in keyed form.
- `FormEntries::update()` rejects anonymized entries with `FormException`, and an email change recomputes the registration fingerprint and rejects an email already registered on the form with `ValidationException`.
- The rate limiter no longer blocks an IP address and records a violation on its last allowed submission. `rate_limit_per_hour` submissions per window are allowed; only the next attempt is denied and blocked.
- Rate-limit statistics count only live blocks, and `cleanupExpiredRecords()` and `cleanup_needed` include old rows whose block has expired, matching `FormRetention`.
- The allowed-origin validation message is translated in English and Bulgarian instead of showing its translation key.

<!-- NVL GENERATED CHANGES START -->
### Changed

- Waves 1-3 correctness, security, curl reuse, and skill fixes across 15 packages
<!-- NVL GENERATED CHANGES END -->

## [7.4.0] - 2026-11-17

### Changed

- Requires `nvl/core` ^7.4.0. Public submission counters are incremented with the ownership scope removed, after the locked and asserted read of the canonical form, because Core 7.4.0 refuses owned bulk writes to resources a public site may only read.
- **Breaking:** `FormReader::options($filters, $actor)` and `FormReader::suggestions($query, $limit, $actor)` now require an authorized management actor, like `details`, `paginate` and `search`. A missing or denied actor, or a call inside a public owner-site context, throws `AuthorizationException` instead of listing draft, paused, archived and restricted forms.

### Fixed

- `FormLifecycle` resolves `availableFrom`/`availableUntil` offsets to the application timezone before storing them, so `2026-01-01T10:00:00+02:00` is stored as 08:00 UTC instead of 10:00, and checks the window order on those instants.
- `rateLimitPerHour` is limited to 2147483647, the stored integer range, so oversized limits fail validation instead of raising a PostgreSQL range error.
- `FormEntries::update()` applies the public submission text guard: text fields that are not valid UTF-8 or contain a NUL byte are rejected with `ValidationException` instead of being silently truncated by PostgreSQL.
- `FormLifecycle::delete()` reloads and locks the stored form inside its transaction, so the entry dependency check, the deletion and the `deleted` event always target the same form. Service identifiers reject a persisted model whose key was changed in memory with `ModelNotFoundException`.
- A submission origin whose host and port exceed the 255-character `submitted_from` column fails origin validation before any write instead of raising a PostgreSQL length error.

<!-- NVL GENERATED CHANGES START -->
### Changed

- consumer-audit fixes across the suite, UTC timestamps, core/forms release ordering
<!-- NVL GENERATED CHANGES END -->

## [7.3.0] - 2026-11-17

### Changed

- Require `nvl/core` 7.3.0, whose `TestServiceHosts` the package test fixtures use for disposable database and Redis hosts.

<!-- NVL GENERATED CHANGES START -->
### Changed

- native-only fixtures, storage-aware PostgreSQL filters, core 7.3 floors
<!-- NVL GENERATED CHANGES END -->

## [7.2.0] - 2026-11-16

### Fixed

- Search supports host text matchers that return a new builder.

<!-- NVL GENERATED CHANGES START -->
### Changed

- adoption flow, PostgreSQL proof, release health and 7.2 floors
<!-- NVL GENERATED CHANGES END -->

## [7.1.0] - 2026-11-16

### Highlights

- Use Core text matching for literal form search on PostgreSQL and SQLite.

<!-- NVL GENERATED CHANGES START -->
### Changed

- close NVL consumer adoption and portability gaps
- require Core 7.1 for packages using the text matcher
- Merge pull request #21 from nicolasvlachos/codex/consumer-postgresql-validation
<!-- NVL GENERATED CHANGES END -->

## [7.0.6] - 2026-11-13

### Fixed

- Reject custom submissions, including receipt replay, inside an open transaction on the actual Forms connection before consuming rate limits or invoking the handler. This keeps caller rollback from erasing a receipt after external work succeeds; ordinary entry submissions still support caller transactions.

<!-- NVL GENERATED CHANGES START -->
### Changed

- close package transaction, event and query parity gaps
<!-- NVL GENERATED CHANGES END -->

## [7.0.5] - 2026-11-13

### Fixed

- Match Unicode form searches case-insensitively across SQLite (`nvl_utf8_lower`) and PostgreSQL (`COLLATE pg_c_utf8`), retain entry flag attributes on paginated projections, and route submission, receipt, rate-limit, and lifecycle side effects through configured database connections.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden package runtime safety, PostgreSQL portability and test performance
<!-- NVL GENERATED CHANGES END -->

## [7.0.4] - 2026-11-11

### Fixed

- Keep builder-level `forceDelete()`, `updateOrInsert()` and `updateFrom()` on form entries and analytics inside the ownership boundary by adopting Core's owned write trait on both builders. Require Core 7.0.6.
- Match a submission's origin with its explicit port, so an allowed origin such as `embed.example.test:8443` admits that origin instead of refusing every submission. `submitted_from` and the analytics origin now carry a non-default port.
- Write the collection CSV formatter (`FormEntryExportService::generateCsvContent`) without an escape character, so a value containing `\"` can no longer break out of its cell and start a formula in the next one.
- Treat a malformed form or entry identifier as not found on every driver instead of raising a PostgreSQL type error; entry lists treat a malformed form or IP filter as matching nothing.
- Keep the handle of a soft-deleted form reserved: creating, renaming or duplicating onto it reports the handle conflict (or picks the next free suffix) instead of failing on the unique index.
- Give a form created without a handle a unique generated one (`contact`, `contact-1`, …; `form` when the name has no sluggable characters) instead of failing on the second form with the same name.
- Accept a numeric-string `expected_revision`, and keep the stored handle and hourly rate limit when an update or create passes them as explicit null instead of failing on a required column.
- Resolve a `CustomFormHandler` instance registered directly in `FormHandlerRegistry`; it was ignored unless it was also invokable.
- Move an entry between `submissions_count` and `spam_count` when it is marked as spam or legitimate, so a later delete no longer decrements a counter the entry never incremented.
- Make `nvl:forms:doctor` inspect the configured package connection (`nvl-forms.connection`) instead of the default one.
- Canonicalise the submission IP address, so text variants of one IPv6 address share a rate limit, reputation and stored value on every driver.
- Check a single-registration duplicate after origin and rate limiting, and keep the consumed attempt, so repeated registration probes are rate limited like any other submission.
- Search forms by the literal term: `%` and `_` in `search`, `options` and `suggestions` are no longer wildcards.
- Refuse public submission text that is not valid UTF-8 or contains NUL bytes, and an origin host longer than 253 characters, with a validation error instead of a database or JSON failure; a malformed user agent is stored with its invalid bytes replaced.
- Fail the CSRF check, and fall back to the signed public token, when the supplied session holds no token instead of raising a type error.
- Publish `connection` (default null) and the `suspicious_user_agent` spam weight in the configuration file; both were already read. Correct the README's `idempotency_key` protection key.

<!-- NVL GENERATED CHANGES START -->
### Changed

- scope builder writes and harden entries, handlers and identifiers
<!-- NVL GENERATED CHANGES END -->

## [7.0.3] - 2026-11-10

### Changed

- Remove the obsolete Spatie Laravel Data development dependency. Form test adapters now use native validation and projections with explicit omission, null and loaded-relation behavior.

<!-- NVL GENERATED CHANGES START -->
### Changed

- retire Spatie Data test dependency
<!-- NVL GENERATED CHANGES END -->

## [7.0.2] - 2026-11-09

### Changed

- Refresh the inherited Ownership deletion API reference for ordinary models and native pivots.

<!-- NVL GENERATED CHANGES START -->
### Changed

- refresh inherited ownership deletion contracts
<!-- NVL GENERATED CHANGES END -->

## [7.0.1] - 2026-11-05

### Fixed

- Enforce submission payload depth and item limits on the serialized JSON shape, including nested objects and `JsonSerializable` values, before submissions or entry updates can write data.
- Validate partial availability-date updates against retained boundaries on the current form, and reject enabling a reversed stored window without advancing its revision.

<!-- NVL GENERATED CHANGES START -->
### Changed

- enforce payload budgets and partial date windows
<!-- NVL GENERATED CHANGES END -->

## [7.0.0] - 2026-11-03

- Adopt the reviewed NVL 7 family for PHP 8.4+ and Laravel 13, with compatible required and optional NVL peers. Review the package upgrade guide before deployment.

### Changed

- Align NVL peers and consumer contracts on the coordinated 7.x line. Review [UPGRADING.md](UPGRADING.md) for adoption and application-owned integration requirements.
- Stream native entry exports from bounded private cell snapshots with current authority/source checks and explicit local-filesystem budgets.
- Add disabled-by-default, explicitly authorized per-Form retention with no inferred deletion ages; preserve entry legal holds and isolate verified export files.

## [6.0.1] - 2026-10-21

### Changed

- Share configured Form registration, queue capture and native backfill. Delegate legacy model stamping through the compatibility boundary while preserving inherited children and submission receipts.
- Require optional Ownership >=6.0.1 when installed so new shared backfill callers cannot resolve an older runtime. Require Core >=6.0.1 for the shared model, queue or compatibility implementation.

## [6.0.0] - 2026-10-20

### Changed

- Integrate configured Form roots, inherited entry records and verified public owner-site admission. Preserve origin, token, spam, idempotency and captured analytics/worker boundaries.
- Align required/development NVL peers on `^6.0`, optional peer conflicts on major 6, and `dev-main` on `6.x-dev`. Review [UPGRADING.md](UPGRADING.md) before rollout.

## [5.0.1] - 2026-10-08

### Changed

- Correct published-family verification and adoption guidance for local Dagger CI; runtime contracts are unchanged.


## [5.0.0] - 2026-10-08

### Added

- Added focused injectable contracts for all 23 selected public workflows, with native signatures and conditional defaults preserving host bindings.


### Changed

- Classify the supported consumer PHP surface with explicit source annotations and restrict package model handles to declared identity and in-memory read fields; preserve existing workflow behavior and concrete signatures.
- Isolate owned cache and lock keys under `nvl:forms:`; preserve generic host entries and explicit store choices.

- Adopt lockstep major 5 with required and development NVL peer floors of `^5.0`.
- Use a plain gated route provider so host withRouting composition and cached routes are preserved.
- Namespace middleware, limiter, route, translation and publish registrations.
- Review [UPGRADING.md](UPGRADING.md) before adopting the new names and infrastructure boundaries.

## [2.2.1] - 2026-09-26

### Documentation

- Clarify public support, contribution, and private security reporting paths.

## [2.2.0] - 2026-09-25

### Changed

- Prepare `nvl/forms` for independent Composer and Git publication; require `nvl/core` for shared Support and Data services.

## [2.0.1] - 2026-09-22

### Added

- Added canonical Form tenant ownership across public submissions, origins,
  throttling, spam, receipts, analytics, callbacks, and adoption.

### Fixed

- Delay entry callbacks until the outermost transaction commits and discard them on rollback.
- Reload and lock entry lifecycle state so stale moderation, flag, and deletion requests preserve counters, flags, and current deletion-policy decisions.
- Apply configured `FormSpamDetector` implementations throughout entry and custom submission guards without adding required interface methods.
- Give every export its own file path and reject failed storage writes before reporting completion.
- Reject missing or malformed public-token signing keys and apply the same readiness check in the doctor.

## [2.0.0] - 2026-08-29

### Changed

- Established bounded Form and FormEntry Actions and contracts as the 2.0
  consumer boundary; direct consumer Forms-model queries now fail Suite audit.

## [1.0.7] - 2026-08-22

### Changed

- Aligned the documented runtime requirement with the PHP 8.4+ package
  baseline.

## [1.0.5] - 2026-08-12

### Changed

- Released unchanged under the suite's shared version.

## [1.0.2] - 2026-08-12

- Serializes atomic submission-counter timestamps through Eloquent's
  connection-aware date format for the database drivers.
- Consolidated every pre-release form schema addition into the clean-install create migrations.
- Standardized the localized-content table as `forms_i18n`.
- Made form mutation DTO validation independent from requests, route bindings, and database reads.
- Injected application environment state and added the documented `forms-migrations` publish tag.
- Enforced management authorization before DTO validation on every management route.
- Applied public availability and locale middleware consistently and allowed UUID-or-handle public URLs.
- Replaced ad-hoc render and schema arrays with public-safe generated DTO contracts.
- Removed client-controlled submission origin and derive origin only from trusted request context.
- Implemented durable repeat-registration fingerprints and custom-handler idempotency receipts.
- Replaced hard-coded CORS headers with validated form and allowed-origin policy resolution and real preflight handling.
- Isolated post-entry callbacks and removed duplicate events that serialized full entry models.
- Removed unused form secrets, handler-token middleware, presentation/lookup services, and inert configuration.
- Stored spam score numerically and expanded the doctor to inspect indexes, foreign keys, bindings, route security, gates, and signing readiness.

## [1.0.0] - 2026-08-08

- Added headless localized form definitions and secure public submissions.
- Added revision checks, idempotency, payload bounds, trusted timing, origins, throttling, and spam contracts.
- Added entry export, redaction, anonymization, and deletion policies.
- Removed consumer defaults, frontend scaffolding, legacy JSON localization, and the hard Activity dependency.
