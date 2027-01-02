# Admin9 API Laravel v1.0.0

Admin9 gives Laravel 13 projects a member API and an administration API. You can add business features with familiar Laravel routes, Form Requests, Eloquent models and API Resources.

## What's included

- Members can sign in, refresh tokens and manage their sessions.
- Administrators can manage accounts, roles, permissions and menus, and review login history and audit logs.
- Applications can organize uploads in directories, use dictionaries for shared values and read public settings for names and branding.

## Quick start

Use PHP `^8.3` with the required extensions, Composer 2 and a fresh SQLite or MySQL database. The standard local setup also uses Node.js and npm. Check the [requirements](../README.md#requirements) before you begin.

From the project directory, run these commands in a fresh local environment.

```bash
composer setup
php artisan db:seed
composer dev
```

Check `GET /up` for HTTP 200. Use the [local sample accounts](../README.md#local-sample-accounts) to try the APIs. For production, follow the [deployment checklist](../README.md#production-run-checklist).

## API documentation and compatibility

Both OpenAPI documents use contract version `1.0.0`.

| API | OpenAPI document | Local documentation |
| --- | --- | --- |
| Member and public endpoints | [client-api.json](client-api.json) | `/docs/client-api` |
| Administration | [admin-api.json](admin-api.json) | `/docs/admin-api` |

The migrations create the initial schema and managed settings. Existing projects should retain their own migrations. The [1.x compatibility policy](../README.md#1x-compatibility) covers documented HTTP behavior, permissions, menu codes and supported data upgrades.

## Download and verification

For a source archive, choose `admin9-api-laravel-1.0.0.zip` or `admin9-api-laravel-1.0.0.tar.gz` from the GitHub release. Download `SHA256SUMS` from the same release. If you already have a copy labeled `v1.0.0`, verify it before use.

For example, to check the ZIP file, run the following command and compare the result with the matching entry in `SHA256SUMS`.

```bash
shasum -a 256 admin9-api-laravel-1.0.0.zip
```

The checksums apply only to the two named attachments. GitHub generates its own source archives separately. Preserve hidden files and directories when extracting the archive.
