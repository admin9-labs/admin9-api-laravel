# Admin9 API Laravel 1.0.0

Admin9 gives Laravel teams a starting point for an application with member accounts and an administration API. It provides session management, role-based access, menus, uploads, dictionaries, settings and audit logs. New features use standard Laravel routes, requests, models, policies and resources.

## Starting a project

Use the Git tag `v1.0.0` or its source archive. Keep hidden files when extracting. The README covers PHP extensions and setup with Composer 2, Node.js 22.23.2 and npm. The verified stack includes Laravel 13, PHP 8.3 and 8.4, SQLite and MySQL 8.4.

For a fresh local database, run `composer setup`, then `php artisan db:seed` for sample data and `composer dev` to start development. Setup runs migrations. Production seeding creates no sample accounts. Follow the README production checklist to create the first administrator interactively.

## Moving from v0.6.4

This upgrade requires client changes. Regenerate clients from `docs/client-api.json` and `docs/admin-api.json`, both at contract version `1.0.0`. The README includes the full identifier mapping and preflight queries.

- Use `PATCH` for partial edits and `PUT` for replacements. Read single resources from `data`. Replace `per_page` and `search` with `page_size` and `keyword`. Use `page` and supported `sorts`.
- Send `permission_ids` or `role_ids` for assignments. Replace `PUT /roles/{id}/permissions` with `PATCH /roles/{id}` under the admin API. Use the flat menu response for management and the tree for navigation.
- Retain file IDs for writes. URL-based writes are removed. Filter with `types[]` and repeat the multipart field `allowed_types[]` for each allowed type. Existing file URLs and contents stay intact.
- Require a new login for member tokens without `sid`. Member refresh can recover the same replacement token within a fixed 30-second window. Administrator refresh is single-use. Retrying login can create another session if a network failure occurred after commit.
- Handle conflicts (409), validation failures (422) and temporary revocation failures (503) separately. Respect `Retry-After` and keep `request_id` for support.

## Before changing existing data

1. Restore a backup into an isolated environment. Include uploads, configuration and encryption keys. Rehearse the upgrade and recovery. Resolve identifier collisions before proceeding.
2. Check the renamed member permissions and seeded menu codes. Review assignments of `system.user.update`. Custom roles and direct user grants do not automatically receive `system.user.reset-password`. Explicitly approve each additional grant.
3. Pause writes, queue workers and the scheduler. Take a final backup. Preserve `APP_KEY` and `JWT_SECRET`. Run `php artisan migrate --force` before `php artisan db:seed --force`.
4. Check any `API_VERSION` override. Remove it to use the new default or set it to `1.0.0`. Rebuild configuration and route caches. On development installations with Scramble, clear or rebuild previously cached API documentation using the updated environment. Skip this documentation step on production installations built with `--no-dev`.
5. Verify grants, denied operations, menu visibility and file access. Restart workers and the scheduler, then switch clients with the API. Check `/up`, login and refresh before reopening traffic.

The two permission migrations **commit separately**. If the second stops, the first may already have changed identifiers. Their `down()` methods leave those changes in place. Restore the tested backup with matching code, files and keys if you need to go back.

## Compatibility and limits

The 1.x policy covers documented HTTP behavior, operation IDs, public permissions and menu codes, authentication and authorization semantics, and documented data upgrade paths. Internal PHP implementation details and generated code may change.

Dictionary metadata preserves JSON objects and lists. Existing lists cannot be reconstructed as former objects. New keys starting with U+0000 and values beyond the supported depth return 422. Default limits are 98 levels on MySQL and 507 on SQLite.

For a reproducible issue, include the version, environment and redacted steps in the repository issue tracker. Ask the maintainers for a private channel before sharing sensitive details.
