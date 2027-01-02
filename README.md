# Admin9 API Laravel

Admin9 API Laravel is a lightweight starting point for Laravel 13 projects that need a member API and an administration API. It includes JWT sessions, roles and permissions, menus, file management, dictionaries, settings and audit logs. Add application features with Laravel routes, Form Requests, Eloquent and API Resources.

**Latest tag `v1.0.1`** · [Changelog](CHANGELOG.md) · [Release notes](docs/release-v1.0.1.md) · [Client OpenAPI](docs/client-api.json) · [Admin OpenAPI](docs/admin-api.json) · [MIT license](LICENSE)

**Use a fresh database.** This branch consolidates the migrations after `v1.0.1` into a fresh-install schema. Projects based on earlier internal builds should keep their own migration history. Do not run `composer setup` against an existing installation.

## Requirements

| Component | Project requirements | Verified for 1.0 |
| --- | --- | --- |
| PHP and Laravel | Composer specifies PHP `^8.3`, Laravel `^13.8` and `ext-zip` | PHP 8.3.14 and 8.4.29 with Laravel 13.50.0 |
| Database | Enable PDO and the driver for your database | SQLite (`pdo_sqlite`) and MySQL 8.4.13 (`pdo_mysql`) |
| Tooling | Composer 2 for PHP dependencies, Node.js and npm for local setup and Vite builds | Node.js 22.23.2 as pinned in [`.node-version`](.node-version) |

Run `composer check-platform-reqs --lock` to check the PHP extensions required by the locked packages. Composer may accept additional PHP versions. The test results apply only to the versions and database engines listed above.

## Local development

For the tagged source, check out `v1.0.1`. For the changes listed under Unreleased, use the current branch. Open the project directory containing `composer.json`. If you extracted an archive, keep hidden files and directories, including `.env.example` and `.github`.

The sample environment uses SQLite. Check that the environment points to a disposable development database and isolated cache and storage. Make `storage/` and `bootstrap/cache/` writable. In a fresh local copy, run these commands in order.

```bash
composer setup
php artisan db:seed
composer dev
```

`composer setup` installs locked dependencies, copies `.env.example` if needed, creates the local SQLite file, runs migrations, links storage and builds assets. It fills missing `APP_KEY` and `JWT_SECRET` values with `setup:key` and `setup:key --jwt`, preserving existing or externally supplied keys. The separate seeding step creates roles, permissions, menus and [local sample accounts](#local-sample-accounts). For a first production installation, use the [production run checklist](#production-run-checklist).

With the development server running, check `GET /up` for HTTP 200 and open `/docs/client-api` or `/docs/admin-api` to explore the available operations.

Public file URLs default to `APP_URL` followed by `/storage`. Set `FILES_URL` only for a separate file origin or path. If you change `APP_URL`, check for an existing `FILES_URL` override.

`composer dev` runs the HTTP server at `http://localhost:8000`, queue listener, scheduler worker, log tailing, and Vite dev server together for local feedback. When using Herd or Valet, you may override `APP_URL` in your local `.env`, for example with `http://admin9-api-laravel.test`.

## Local sample accounts

The `db:seed` step provisions the built-in roles, permissions and menus. It adds sample accounts only in local and testing environments.

The local-only administrator credentials are `admin@admin9.dev` / `password`. The local-only member credentials are `member@admin9.dev` / `Member-password-123`. Re-running the seeder preserves existing records for both identities. Member accounts in non-local environments must be created through the application workflow.

## Test and formatting

Use an isolated testing environment with a migrated development database for the documentation check. The default PHPUnit suite uses in-memory SQLite and requires `pdo_sqlite`. Image upload tests also require GD (`ext-gd`). A successful `composer check-platform-reqs --lock` does not guarantee that GD is installed. Install `php-cgi` on the command path or set `PHP_CGI_BINARY` to its executable to include the multipart upload test.

The separate `composer test:mysql-concurrency` suite requires `pdo_mysql` and GD. It rebuilds its database. Use a dedicated disposable MySQL instance and set `DB_DATABASE` and `MYSQL_CONCURRENCY_DATABASE` to the same test database name containing a `_test` segment.

```bash
composer check
```

Use the narrower commands below while debugging a specific failure.

```bash
composer test
composer docs:api
composer docs:api:check
vendor/bin/pint --dirty --format agent
php artisan route:list --except-vendor
```

`composer docs:api` generates [client](docs/client-api.json) and [administrator](docs/admin-api.json) OpenAPI documents. `composer docs:api:check` compares temporary exports with both files and fails on missing or stale output without overwriting either file. Both commands use fixed routing defaults and isolated config and route caches. Provide a migrated development database for schema inference. Export never runs migrations. Browse `/docs/client-api` and `/docs/admin-api` locally, or append `.json` for the specifications.

## 1.x compatibility

Build clients against the documented HTTP contracts. For the same routing configuration, 1.x preserves the following public behavior.

- **API contracts** cover paths, methods, accepted parameters, required fields, field types and nullability, response envelopes, pagination, HTTP status meanings, documented machine error codes and OpenAPI `operationId` values.
- **Identity and access** cover the separation of member and administrator credentials, session validity, refresh and revocation rules, authorization checks, public permission names and built-in menu codes.
- **Data upgrades** cover the documented forward migration paths and the data, grants and customizations they explicitly preserve. Keep a tested backup for recovery. Review project-specific migrations and overrides separately.

Patch releases address defects and security issues. Minor releases may add compatible operations, optional inputs and response fields. Clients should tolerate additional response fields and use machine codes for decisions. Breaking changes belong in a new major version. We will describe deprecations, replacements and security fixes in the [changelog](CHANGELOG.md) and release notes, including any action operators need to take. No fixed maintenance period is promised.

Internal PHP classes, directories, helper signatures, generated client code, schema ordering and exact message wording may change. Projects that customize the scaffold should review upstream diffs and resolve merge conflicts locally.

Report reproducible bugs in the repository issue tracker with the version, environment, steps and expected result. Remove credentials and personal data. For security concerns, use private reporting if available or ask the maintainers for a private channel before sharing details.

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

Member login creates the session, prepares the response and records the successful login in one transaction. If response construction or recording the login fails, the new session rolls back and earlier sessions remain valid. A connection lost after the server commits can still leave a valid session. Retrying login starts a new session. Only member token refresh has the recovery window described below.

Member refresh supports a fixed 30-second recovery window from the first committed result. A retry returns the same replacement JWT, with `expires_in` calculated from its actual remaining lifetime. Retrying does not extend the recovery window, JWT expiry, or session expiry. Logout, password/admin invalidation, revoked/expired sessions, and successor rotation stop recovery. Admin refresh remains single-use. Admin refresh and logout return 503 with `Retry-After` if revocation cannot be confirmed. If the write succeeded but confirmation failed, the original token is no longer valid and the administrator must sign in again. For members, a cache revocation failure returns a retryable `503` response. A prepared result remains recoverable within the window.

If a revocation outage outlasts that window, an expired, incomplete result can be replaced only after verifying that its source JWT remains unrevoked and its account and session are still valid. Successfully consumed sources cannot restart their recovery window.

Anyone holding the old bearer can retrieve the same successor during the recovery window. Protected endpoints still reject the revoked source JWT. Recovery tokens are encrypted at rest and omitted from model serialization. The scheduler prunes expired recovery rows and inactive sessions every five minutes. Keep the shared persistent blacklist cache and revocation checks enabled, including after pruning.

## Dictionary metadata

Send `meta` in a JSON request as an object, a list or `null`. For example, `{"0":"zero","1":"one"}` is a mapping and `["zero","one"]` is a list. Create and PATCH preserve that distinction, including nested objects, empty `{}` and `[]`, and sparse numeric keys. In PHP, the model normally returns `stdClass` for objects and arrays for lists. Audit snapshots redact sensitive keys, URL credentials and signed query parameters. Use the item detail as the source for edits.

The API rejects keys beginning with U+0000, unencodable numbers and excessive nesting with a 422 error on `meta`. With the default audit connection, the maximum nesting depth is 98 levels on MySQL and 507 on SQLite. A historical value too deep for a particular response can appear as `null` there. Check the item detail before replacing it. Reading a record leaves the stored JSON unchanged.

## API conventions

- Use `PATCH` for partial updates and `PUT` for replacements. Read a single entity from `data`. Authentication and grouped settings return composite objects.
- Paginated lists accept `page` and `page_size` (1–100, default 15). Unknown query keys fail validation. Use `keyword` and `sorts=-sort,name` where supported. Searches match percent signs, underscores and backslashes literally.
- Log filters take two ordered UTC calendar dates, e.g. `created_at[]=2026-01-01&created_at[]=2026-01-31`. Both days are included.
- Send `role_ids` and `permission_ids` as arrays of unique positive JSON integers. On PATCH, omitting the field preserves assignments. An empty array clears them and removes the corresponding permission restriction on a menu.
- Use `GET /menus` for management, `GET /menus/tree` for navigation and `auth/me`'s `permission_names` for action visibility. These paths are relative to the administrator API.
- Keep file IDs for writes. Filter with `types[]` and repeat the multipart field `allowed_types[]` for each permitted upload type.
- Handle conflicts (409), field errors (422) and temporary failures (503) separately. Use `request_id` for diagnostics and honor `Retry-After` on 429 and 503 responses when present.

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

Use separate store and update requests extending `ApiRequest`. Laravel stops rule validation after the first failing field for these requests. Business checks may add further errors. Check related records inside the write transaction and return a single resource for the saved entity. Test denied access, row visibility, validation and response shapes, then review both generated API documents.

- For business dropdowns, filter **both** dictionary levels via `DictionaryType::active()->where('code', $code)->firstOrFail()->items()->active()->get()`.
- For settings, fetch the active `SystemConfig` row first. Apply a default only if the row is missing. Otherwise call `$config->resolvedValue()` to preserve explicit `null`, `false` and `0`.

Keep the module's migrations, seeder and tests with the application. The [dictionary management tests](tests/Feature/DictionaryManagementTest.php) show how to exercise CRUD through the API. When removing a module, stop registering its routes and seeder, review data retention, then remove only its own menu entries, permissions and grants after checking for shared references. Rolling back the business table leaves seeded roles, menus and assignments in place. Regenerate the contracts and test access again.

## Production run checklist

This checklist is intentionally command/process oriented and does not contain secrets. Inject production secrets through the hosting platform or encrypted environment workflow, not through committed files.

1. **Prepare dependencies and assets**
   - Install PHP dependencies with optimized autoloading.
   - Build frontend assets if the deployment serves Vite assets. An API-only runtime does not require Node.js.
2. **Configure environment**
   - Set `APP_ENV=production` and `APP_DEBUG=false`; do not deploy the local sample environment values.
   - Inject `APP_KEY`, `JWT_SECRET` and database credentials before serving traffic. Generate keys only for a new installation. Preserve them during upgrades so encrypted data and signed tokens remain usable.
   - Keep `JWT_BLACKLIST_ENABLED=true` and `JWT_SHOW_BLACKLIST_EXCEPTION=true`. Disabling either bypasses token revocation checks; the latter is not merely a logging option. Use a shared persistent cache supporting atomic locks for revocation and refresh coordination across processes. Keep `JWT_BLACKLIST_GRACE_PERIOD=0` for immediate source-token revocation.
3. **Initialize a fresh database**
   - For a first installation, run `php artisan migrate --force`, then `php artisan db:seed --force` to create roles, permissions and menus. Production seeding creates no sample accounts. Run `php artisan admin:create` from a trusted interactive terminal to create the first super administrator and display the temporary password once.
   - Reseeding fills missing definitions and preserves existing permission metadata, disabled states, reserved role grants and recorded menu deletions. It never resynchronizes an existing `system-admin` role to the full built-in set.
   - The file API stores public assets on the `public` disk. Run `php artisan storage:link --force`. The public URL defaults to `APP_URL` plus `/storage` unless `FILES_URL` is set. Changing `FILESYSTEM_DISK` does not change the file API's disk.
4. **Cache framework metadata**
   - Run `php artisan config:cache` after production environment variables are present.
   - Run `php artisan route:cache` during deployment and refresh it whenever routes change.
   - Optional for rendered views: `php artisan view:cache`.
5. **Queue worker (only for projects using asynchronous jobs)**
   - Run a supervised queue worker such as `php artisan queue:work --queue=default --tries=3 --timeout=60`.
   - Run `php artisan queue:restart` during each deployment so long-lived workers reload code safely.
   - Ensure the configured cache store is available before relying on `queue:restart` signals.
6. **Scheduler**
   - Run the scheduler continuously with one of Laravel's supported production patterns, for example a cron entry that runs `php artisan schedule:run` every minute or a supervised `php artisan schedule:work` process.
   - File deletion recovery and member authentication pruning run every five minutes, even in projects without asynchronous jobs. The scheduler also prunes queue records and checks the backlog.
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
