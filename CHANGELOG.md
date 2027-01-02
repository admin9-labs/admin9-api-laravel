# Changelog

## Unreleased

### Changed

- Initial migrations create the current schema and managed settings directly. Existing projects keep their own migration history.
- API requests use Laravel's native validation through `ApiRequest`. Projects using Mitoop scene requests must keep their own dependency.
- Public file URLs follow `APP_URL` unless `FILES_URL` is set.
- Cross-origin clients can read `Retry-After` on throttled and temporarily unavailable responses.

## 1.0.1

### Changed

- Updated Laravel Framework from 13.46.0 to 13.50.0 and Symfony HttpFoundation and HttpKernel from 7.4.27 to 7.4.28. Install the locked dependencies with `composer install`. Both OpenAPI documents remain at 1.0.0. No database migration or client changes are required when upgrading from 1.0.0. See the [release notes](docs/release-v1.0.1.md).

## 1.0.0

See the [release notes](docs/release-v1.0.0.md) for projects based on internal builds.

### Added

- A dedicated `system.user.reset-password` permission and a corresponding administrator menu action.
- A [1.x compatibility policy](README.md#1x-compatibility) and an [application module example](README.md#adding-a-business-module) based on dictionary CRUD.

### Breaking changes

- Use `PATCH` for partial edits. Keep `PUT` for replacements. Read a single resource directly from `data`. Authentication and grouped settings retain their composite responses.
- Use `page`, `page_size`, `keyword` and supported `sorts`. Unknown pagination parameters fail validation. Log date ranges cover both UTC calendar days.
- Send `permission_ids` and `role_ids` as arrays of unique positive integers. Menu management returns flat records with `permissions`. Navigation returns a tree without grant details.
- Filter files with `types[]`, submit each permitted upload type as `allowed_types[]`, and keep file IDs for editing and deletion.
- Members with tokens lacking `sid` must sign in again. Missing member names return `null` in both APIs.
- Update [permission names and menu codes](docs/release-v1.0.0.md#identifier-reference). Editing an administrator profile no longer grants password reset access.

### Changed

- Clients can distinguish state conflicts (409), field errors (422) and temporary revocation failures (503). Use `request_id` for diagnostics and honor `Retry-After` when present.
- Dictionary `meta` preserves objects, lists and numeric keys. PHP callers receive ordinary JSON objects as `stdClass`. Existing records keep their stored shape.
- Setup preserves existing keys. Reseeding preserves configured grants, disabled permissions and intentional menu deletions.

### Removed

- Replace `PUT /roles/{id}/permissions` with `PATCH /roles/{id}` and replace writes to `/files/by-url` with operations on `/files/{id}`. These paths are relative to the admin API. Old parameter names have no aliases.

### Fixed

- Login response failures roll back the new member session. Member refresh records success only after constructing the response.
- Interrupted file deletions remain eligible for recovery when storage cannot confirm the outcome. Concurrent writes that claim the same administrator email, role name, permission name or menu code return 422 for the losing request.
- `composer docs:api:check` detects missing or stale documents without overwriting them. Source archives include the workflow used by the test suite.

### Security

- Login rechecks current account credentials under lock. Protected administrator changes recheck privileges in the write transaction.
- Admin logout and refresh report unconfirmed revocation. Audit redaction covers nested metadata and signed URLs. SQL diagnostics exclude sensitive tables.
- Updated the locked versions of `egulias/email-validator`, `league/commonmark`, `nesbot/carbon` and `nette/utils`.
