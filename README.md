# Admin9 API Laravel

Laravel 13 / PHP 8.3 backend for the Admin9 middle/back-office API.

## Local development

For a fresh local installation, check that the environment points to a disposable development database. Setup runs migrations, links storage and builds assets. It fills missing `APP_KEY` and `JWT_SECRET` values with `setup:key` and `setup:key --jwt`, preserving existing or externally supplied keys. For an existing installation, follow the [upgrade steps](#upgrading-from-v064-to-100-rc1).

```bash
composer setup
composer dev
```

The application uses the native `mitoop` response, form-request, query-filter, and SQL-logging APIs. Form requests stop validating after the first failing field; business validation may add further field errors. Response envelopes and pagination come from the response package. The responder configuration adds request correlation from the current API context while preserving native `extra` values, lazy callbacks, and resource overrides.

Search filters use the query package's native `Like` and `LikeAny` resolvers to match `%`, `_`, and backslashes literally, including on SQLite. Member, file, and related dictionary filters have executable regression coverage for these characters.

`composer dev` runs the HTTP server at `http://localhost:8000`, queue listener, scheduler worker, log tailing, and Vite dev server together for local feedback. When using Herd or Valet, you may override `APP_URL` in your local `.env`, for example with `http://admin9-api-laravel.test`.

## Local sample accounts

`composer setup` creates the schema but does not seed application data. In a local or testing environment, create the initial RBAC data and local sample accounts with:

```bash
php artisan db:seed
```

The local-only administrator credentials are `admin@admin9.dev` / `password`. The local-only member credentials are `member@admin9.dev` / `Member-password-123`. Re-running the seeder preserves existing records for both identities. These sample identities are deliberately never created in staging, production, or any other non-local environment. Member accounts in non-local environments must be created through the application workflow.

## Test and formatting

```bash
composer check
```

Use the narrower commands below while debugging a specific failure:

```bash
composer test
composer docs:api
composer docs:api:check
vendor/bin/pint --dirty --format agent
php artisan route:list --except-vendor
```

`composer docs:api` generates [client](docs/client-api.json) and [administrator](docs/admin-api.json) OpenAPI documents. `composer docs:api:check` compares temporary exports with both files and fails on missing or stale output without overwriting either file. Both commands use fixed routing defaults and isolated config and route caches. Provide a migrated development database for schema inference. Export never runs migrations. Browse `/docs/client-api` and `/docs/admin-api` locally, or append `.json` for the specifications.

## API domains and paths

The ordinary API and administrator API each configure their own complete prefix and optional hostname:

```dotenv
API_DOMAIN=
API_ROUTE_PREFIX=api
ADMIN_API_DOMAIN=
ADMIN_API_ROUTE_PREFIX=api/admin
```

These defaults expose ordinary login at `/api/auth/login` and administrator login at `/api/admin/auth/login`. Neither prefix inherits from the other. For separate domains with both APIs at their host roots, set `API_DOMAIN=api.example.com`, `ADMIN_API_DOMAIN=admin-api.example.com`, and leave both prefixes empty. Domains contain a fixed hostname only, without a scheme, port, or path. Prefixes are static paths; leading and trailing slashes are removed.

An empty domain accepts any Host. A route bound to a hostname takes precedence over an unbound route at the same method and path, so a single bound domain does not isolate both APIs. For mutually exclusive API hosts, bind both domains to different hostnames. An empty prefix classifies every path on its matching hosts as API context, including JSON exception formatting and CORS coverage; existing homepage and health-check handlers continue to run. Domains select routes; guards, JWT checks, and permissions enforce access.

The application rejects overlapping ordinary and administrator routes when both use the same domain constraint, including two unbound domains. The check covers current static ordinary endpoints against administrator route patterns and reports the conflicting method, path, and route names; it does not claim to detect every possible intersection between future dynamic route patterns. Rebuild both configuration and route caches after changing routing settings. If documentation was cached with `scramble:cache`, also run `php artisan scramble:clear --no-interaction` or regenerate both document caches with `php artisan scramble:cache --no-interaction` so the documentation uses the new origins and paths.

Each client must use its own API base URL. Documentation paths include the complete configured prefix, while OpenAPI servers contain only the origin. Unbound API documentation uses the origin from `APP_URL`; choose an origin that reaches that API rather than an overlapping route on the other API's bound hostname. Public system settings remain an ordinary API operation: both documents include it, and the administrator document points that operation to the ordinary API origin. Administrator clients should request it using the ordinary API base URL.

To export documentation for the current environment instead of the repository defaults, use separate output paths:

```bash
php artisan scramble:export --api=default --path=/tmp/client-api.json --no-interaction
php artisan scramble:export --api=admin --path=/tmp/admin-api.json --no-interaction
```

The Scramble `default` configuration represents the ordinary API. Both documentation pages retain their existing local-only access restriction.

## Member sessions

Member JWTs require a UUID `sid` matching an active session and the account's current `auth_version`. Protected requests and refresh reject missing, malformed, expired, revoked or foreign sessions with HTTP 401. Members with older tokens lacking `sid` must sign in again. Session refresh follows `JWT_REFRESH_IAT`. Logout revokes the current session and its successors. `DELETE /api/auth/sessions` invalidates all sessions for that member and records a security audit event. Administrator JWTs remain independent of member sessions.

Member refresh supports a fixed 30-second recovery window from the first committed result. A retry returns the same replacement JWT, with `expires_in` calculated from its actual remaining lifetime. Retrying does not extend the recovery window, JWT expiry, or session expiry. Logout, password/admin invalidation, revoked/expired sessions, and successor rotation stop recovery. Admin refresh remains single-use. Admin refresh and logout return 503 with `Retry-After` if revocation cannot be confirmed. If the write succeeded but confirmation failed, the original token is no longer valid and the administrator must sign in again. Cache revocation failures return retryable `503` responses; a prepared result survives for recovery within the window.

If a revocation outage outlasts that window, an expired, incomplete result can be replaced only after verifying that its source JWT remains unrevoked and its account and session are still valid. Successfully consumed sources cannot restart their recovery window.

Anyone holding the old bearer can retrieve the same successor during the recovery window. Protected endpoints still reject the revoked source JWT. Recovery tokens are encrypted at rest and omitted from model serialization. The scheduler prunes expired recovery rows and inactive sessions every five minutes. Keep the shared persistent blacklist cache and revocation checks enabled, including after pruning.

## Upgrading from v0.6.4 to 1.0.0-rc.1

### Breaking changes for clients

Regenerate both API clients and update calls, fixtures and authorization checks together. Paths below are relative to the administrator API. The old contracts have no aliases.

| Area | Required changes |
| --- | --- |
| Resources | Use `PATCH /{resource}/{id}` for partial edits. Keep `PUT` for replacements such as passwords, member status, user roles and settings sections. Read returned entities directly from `data` (e.g. `data.id`). Login, refresh, `auth/me` and grouped settings keep their composite payloads. |
| Lists | Use `page` (1–2147483647) and `page_size` (1–100, default 15). Members and files replace `per_page` and `search` with `page_size` and `keyword`. Paginated lists reject unknown query keys. Where supported, use `sorts=-sort,name` for descending sort order then ascending name. Roles, permissions, menus and file directories are unpaginated catalogs. |
| Dates | Log filters take two ordered `Y-m-d` values covering both UTC calendar days in full, e.g. `created_at[]=2026-01-01&created_at[]=2026-01-31`. Resource timestamps use `Y-m-d H:i:s` or `null`. |
| Errors | Handle HTTP 409 for state conflicts such as reserved role edits or deleting referenced permissions, and 422 with `errors` for field validation. Use `error_code` where documented and `request_id` for diagnostics. |
| Assignments | Send arrays of unique positive JSON integers. Role writes replace `permissions` with `permission_ids`. Menus also use `permission_ids`. On `PUT /users/{id}/roles`, replace `roles` with `role_ids`. Omit an assignment field on PATCH to preserve it. An explicit `[]` clears it, which removes a menu's permission restriction. |
| Role permissions | Replace `PUT /roles/{id}/permissions` with `PATCH /roles/{id}`. Permission changes through this route now record `updated` in the audit log. |
| Menus | Management responses are flat and expose `parent_id` and `permissions`. Derive IDs and names from those objects. `GET /menus/tree` returns visible navigation with `children`, excluding buttons and grant details. Use `auth/me`'s `permission_names` for action visibility. |
| Files | Replace the `type` filter with `types[]=document` even for one category. Send one multipart field named `allowed_types[]` per permitted upload type. The response includes the detected `type`. Retain the numeric file ID for `PATCH /files/{id}` and `DELETE /files/{id}`. The `/files/by-url` writes are removed. Existing URLs, paths and bytes stay intact. |
| Members | Require a fresh login for tokens lacking `sid`. Both APIs return `null` for missing or empty names without rewriting old records. New members still require a name. |

### Identifiers and grants

The first RBAC migration renames built-in permissions in place, preserving IDs, bindings, grants and disabled states. It only renames seeded menus still using their original codes. Customized codes, paths and components are preserved.

| Identifier | v0.6.4 | 1.0.0-rc.1 |
| --- | --- | --- |
| Permission | `system.member.reset_password` | `system.member.reset-password` |
| Permission | `system.member.invalidate_sessions` | `system.member.invalidate-sessions` |
| Menu and its `.create`, `.update`, `.status` buttons | `SystemMember` | `system.members` |
| Button | `SystemMember.reset_password` | `system.members.reset-password` |
| Button | `SystemMember.invalidate_sessions` | `system.members.invalidate-sessions` |
| Menu and its `.create`, `.update`, `.delete` buttons | `system.file` | `system.files` |
| Menu and its `.update` button | `system.configs` | `system.settings` |

The second migration separates `PUT /users/{id}/password` from profile editing. It creates `system.user.reset-password` with the active state of `system.user.update` and provisions the `system.users.reset-password` button unless the page or button was deliberately deleted. Only an existing `system-admin` role with an active update grant receives the new grant automatically. `super-admin` can use active permissions only. Custom roles and direct user grants retain update access as configured and receive no automatic reset grant.

### Preflight and rollout

1. Back up the database, uploaded files and key material securely. Restore to an isolated environment with a separate cache and storage. Before migration, run these read-only queries to identify the custom `role_ids` and `direct_user_ids` to review. They match the migration warning, including assignments on a disabled permission.

   ```sql
   SELECT r.id AS role_id, r.name, p.is_active
   FROM permissions p
   JOIN role_has_permissions rp ON rp.permission_id = p.id
   JOIN roles r ON r.id = rp.role_id
   WHERE p.guard_name = 'admin' AND p.name = 'system.user.update'
     AND r.guard_name = 'admin' AND r.name NOT IN ('super-admin', 'system-admin')
   ORDER BY r.id;

   SELECT mp.model_id AS direct_user_id, p.is_active
   FROM permissions p
   JOIN model_has_permissions mp ON mp.permission_id = p.id
   WHERE p.guard_name = 'admin' AND p.name = 'system.user.update'
     AND mp.model_type = REPLACE('App.Models.User', '.', CHAR(92))
   ORDER BY mp.model_id;
   ```

2. Rehearse the full upgrade on that copy. Check the old and new names, menu codes, seed keys and deletion records. If a migration or seeder reports a collision or ambiguous ownership, stop and resolve it explicitly. Preserve custom records and grants. The two RBAC migrations are forward-only. Each migration commits separately. If the second stops, the renamed identifiers may already be in place. Their `down()` methods leave changes in place. Recovery requires a tested restore with the matching application version.
3. For the actual upgrade, pause writes, workers and the scheduler, take a final backup, then install the new code with existing keys. Run `php artisan migrate --force` before `php artisan db:seed --force`. Review migration warnings and explicitly grant reset access only to approved roles or users. Verify preserved grants, disabled permissions, menu bindings and file access.
4. Rebuild configuration and route caches, restart workers and the scheduler, and switch clients with the API. Refresh cached menus and permissions. Test both allowed and denied password resets on the isolated copy. Check login, refresh, list filters and file selection before reopening traffic.

## Adding a business module

For an orders module, load a project route file inside the authenticated group in `routes/admin.php`. Give each operation its own permission, such as `permission:orders.view,admin`. Register those permissions and menu definitions in a dedicated project seeder after `AdminRbacSeeder`. Use project-owned seed keys and explicit grants to project roles. Keep member routes in `routes/api.php`.

Follow [DictionaryItemController](app/Http/Controllers/Api/Admin/DictionaryItemController.php) for CRUD. Extend `ListPaginatedRequest` as in `ListDictionaryItemsRequest`, allow only supported fields and sorts in the filter, and pass validated values and explicit pagination to Eloquent. Use a query scope for row visibility and a Laravel policy for individual records. The example assumes a project-defined `visibleTo` scope.

```php
return new OrderResourceCollection(
    Order::query()
        ->visibleTo($request->user('admin'))
        ->filter(OrderFilter::class, $request->validated())
        ->orderBy('id')
        ->paginate(...$request->pagination())
);
```

Use separate store and update requests. Check related records inside the write transaction and return a single resource for the saved entity. Test denied access, row visibility, validation and response shapes, then review both generated API documents.

- For business dropdowns, filter **both** dictionary levels via `DictionaryType::active()->where('code', $code)->firstOrFail()->items()->active()->get()`.
- For settings, fetch the active `SystemConfig` row first. Apply a default only if the row is missing. Otherwise call `$config->resolvedValue()` to preserve explicit `null`, `false` and `0`.

## Production run checklist

This checklist is intentionally command/process oriented and does not contain secrets. Inject production secrets through the hosting platform or encrypted environment workflow, not through committed files.

1. **Prepare dependencies and assets**
   - Install PHP dependencies with optimized autoloading.
   - Build frontend assets if the deployment serves the bundled Vite assets.
2. **Configure environment**
   - Set `APP_ENV=production` and `APP_DEBUG=false`; do not deploy the local sample environment values.
   - Inject `APP_KEY`, `JWT_SECRET` and database credentials before serving traffic. Generate keys only for a new installation. Preserve them during upgrades so encrypted data and signed tokens remain usable.
   - Keep `JWT_BLACKLIST_ENABLED=true` and `JWT_SHOW_BLACKLIST_EXCEPTION=true`. Disabling either bypasses token revocation checks; the latter is not merely a logging option. Use a shared persistent cache supporting atomic locks for revocation and refresh coordination across processes. Keep `JWT_BLACKLIST_GRACE_PERIOD=0` for immediate source-token revocation.
3. **Initialize a fresh database or upgrade existing data**
   - For a first installation, run `php artisan migrate --force`, then `php artisan db:seed --force` to create roles, permissions and menus. Production seeding creates no sample accounts. Run `php artisan admin:create` from a trusted interactive terminal to create the first super administrator and display the temporary password once.
   - For upgrades, follow the preflight and rollout steps above. Reseeding fills missing definitions and preserves existing permission metadata, disabled states, reserved role grants and recorded menu deletions. It never resynchronizes an existing `system-admin` role to the full built-in set.
   - The file API stores public assets on the `public` disk. Run `php artisan storage:link --force` and configure `FILES_URL` for the served storage URL. Changing `FILESYSTEM_DISK` does not change the file API's disk.
   - Use forward migrations for schema changes. Historical media migrations remove the old table. Rolling back its schema cannot restore its records.
4. **Cache framework metadata**
   - Run `php artisan config:cache` after production environment variables are present.
   - Run `php artisan route:cache` during deployment and refresh it whenever routes change.
   - Optional for rendered views: `php artisan view:cache`.
5. **Queue worker**
   - Run a supervised queue worker such as `php artisan queue:work --queue=default --tries=3 --timeout=60`.
   - Run `php artisan queue:restart` during each deployment so long-lived workers reload code safely.
   - Ensure the configured cache store is available before relying on `queue:restart` signals.
6. **Scheduler**
   - Run the scheduler continuously with one of Laravel's supported production patterns, for example a cron entry that runs `php artisan schedule:run` every minute or a supervised `php artisan schedule:work` process.
   - The project schedules failed-job pruning, queue-batch pruning, queue backlog monitoring, interrupted file-deletion recovery, and member authentication pruning. Deletion recovery and authentication pruning run every five minutes; review scheduler failure logs if either stops succeeding.
7. **Health check**
   - Point load balancers and uptime checks at `GET /up`.
   - A non-200 response from `/up` means the Laravel application did not boot cleanly.
8. **Logging and operations visibility**
   - Keep `LOG_CHANNEL` routed to the production log sink.
   - Preserve context fields emitted by the API middleware, including request IDs, for incident correlation.
   - Monitor scheduler and queue operation warnings from the channels configured under `logging.operations`.
9. **Post-deploy smoke checks**
   - `php artisan route:list --except-vendor`
   - `php artisan schedule:list`
   - `curl --fail https://<host>/up`

## Migration index convention

New project migrations that add application indexes should use explicit index names so rollback and cross-database diagnostics stay stable. Do not rename historical deployed indexes in place; add a forward migration when a production index needs to change.
