# Laravel 13 中后台审查检查清单 v1

Use these as starting points, not permanent requirements. Check the current code and the intended change. Paths are repository-relative; unqualified test class names refer to `tests/Feature/`.

## JWT isolation

Compare `routes/admin.php` and `routes/api.php` with `config/auth.php`. Domains and prefixes select routes, not identities. Can a `User` and a `Member` with the same numeric ID access or refresh across guards? Check `guard`, provider claim `prv`, `auth_version` and account status on **both** paths. Refresh sits outside normal auth middleware; compare `app/Http/Middleware/EnsureJwtAuthenticationVersion.php` with `app/Support/Auth/RefreshJwtToken.php` (`GuardIsolationTest`, `JwtRefreshTest`).

For Member session changes, distinguish legacy tokens without `sid` from invalid or revoked sessions. Check replacement recovery and logout against `MemberAuthSessionTest` and `MemberRefreshRecoveryTest`; do not assume Admin shares Member recovery semantics.

## Admin permissions

Trace the route's `permission:...,admin` through `bootstrap/app.php`, `Gate::before` in `app/Providers/AppServiceProvider.php` and `app/Models/User.php`. Compare menu or action checks in `app/Support/Admin/AdminPermissionChecker.php` where relevant. Menu visibility does not establish endpoint access.

- Distinguish a missing assignment from a missing, inactive or wrong-guard permission. For an active Admin permission, check role and direct grants. `super-admin` can bypass assignment, not a disabled definition or business validation. A missing definition returns `null` from the Gate hook; check the final decision (`AdminPermissionMiddlewareTest`, `tests/Unit/AdminPermissionCheckerTest.php`).
- For deletion, check menu, role **and direct user** references in `app/Http/Controllers/Api/Admin/PermissionController.php` (`AdminPermissionManagementTest`). For account or role changes, check reserved-role protections and the last active super-admin across disable, delete and role removal (`AdminUserSafetyTest`, `AdminRoleSafetyTest`).

## Mitoop responses and queries

- Compare the actual resource or exception response with `ResourceResponseContractTest` and `ApiErrorContractTest`. Check HTTP status separately from payload `code` and domain `error_code`, object versus array shape for empty `data` or `errors`, and `request_id` against `X-Request-Id`. `AdminPaginationMetadataTest` distinguishes paginated `meta` from deliberately complete bounded catalogs.
- Trace validated input into `app/Http/Filters/`. For example, follow `ListMembersRequest` through `MemberController::index` to `MemberFilter`. Check early validation failures before business checks, literal `%`, `_` and backslash searches with `Like`/`LikeAny`, and whether OR searches stay grouped with other filters (`NativePackageIntegrationTest`, `AdminListInputValidationTest`, `AdminMemberManagementTest`, `DictionaryManagementTest`). For suspected N+1s, compare growth with distinct relations as in `AdminQueryGrowthTest`.

## OpenAPI contracts

Compare affected methods, destinations, security, inputs, response schemas and stable `operationId` values against `docs/client-api.json` and `docs/admin-api.json`. Check route selection in `app/Providers/AppServiceProvider.php` and resolve `$ref` within each document (`OpenApiPartitionTest`). Two intentional exceptions matter:

- `system-settings.public` appears in both documents, uses the client origin even in Admin and has no authentication requirement (`app/Support/OpenApi/ApiDocumentRouting.php`, `OpenApiRoutingTest`).
- Selected PUT operations have PATCH aliases without a new `operationId`. Compare `addPatchAliases` in `app/Support/AdminApiOpenApiContract.php` with `OpenApiDocsTest` before reporting a missing ID.

Read-only: inspect existing JSON, diffs, transformers and assertions. Freshness remains `Unknown` without matching export evidence. In `composer.json`, `docs:api:check` runs `docs:api` **before** `git diff --exit-code` against the index. Only regenerate with authorized writes to both files and a suitable already-migrated database (`README.md`); preserve existing edits. A nonzero diff alone does not identify who changed the contract.

## Concurrency

Check each competing operation's expected outcome and the final stored state. For example, concurrent attempts to disable the last two active super-admins should leave one active and reject one request (`tests/Integration/MySql/AdminSuperAdminConcurrencyTest.php`). Check lock scope, transaction order and rechecks against the matching case in `tests/Integration/MySql/`. Even `JwtRefreshConcurrencyTest` uses SQLite workers; it cannot establish MySQL locking behavior.

Look for local or CI results covering the relevant case, revision and database environment. Without matching run evidence, report MySQL concurrency as `Unknown`, not passed or failed.

**Destructive:** `composer test:mysql-concurrency` clears config and uses `phpunit.mysql.xml`; the suite runs `migrate:fresh`. Require explicit authorization to reset a dedicated disposable database and confirm its host and identity. Never use a shared, development or production database. Respect `tests/Support/MySqlConcurrencyDatabaseGuard.php`: testing environment, MySQL 8.0+ (not MariaDB), explicit `MYSQL_CONCURRENCY_DATABASE` with a `_test` segment matching both the configured and connected database. A name alone does not prove isolation.

## Broad coverage

Sample representative reads, writes and failure paths across both API boundaries. Follow relevant constraints through migrations, validation, authorization, serialization and tests. Check sensitive data in responses and audit logs, file deletion recovery, queue retries, cache invalidation and scheduled work where applicable. Compare `routes/console.php` and operational guidance in `README.md` with available runtime evidence; a schedule declaration does not show a running worker. Identify what was sampled, inapplicable or unverified.

For schema or data changes, check forward migrations against an existing installation, not just a fresh schema. Check that custom grants and menu bindings survive and that legacy Member tokens can still establish sessions on refresh where relevant (`IntegratedFeatureMigrationsTest`). Distinguish schema rollback from data recovery: recreating the historical media table does not restore its rows. Check backup and restore evidence against `README.md` before claiming reversibility.
