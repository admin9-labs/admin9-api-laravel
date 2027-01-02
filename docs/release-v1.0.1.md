# Admin9 API Laravel v1.0.1

This maintenance release updates [Laravel Framework](https://github.com/laravel/framework/releases/tag/v13.50.0) from 13.46.0 to 13.50.0 and [Symfony HttpFoundation and HttpKernel](https://symfony.com/changelog/7.4.28) from 7.4.27 to 7.4.28.

## Upgrading from v1.0.0

Check out `v1.0.1` and run `composer install` using your usual deployment flags. Restart long-running workers so they load the updated dependencies. No database migration, client regeneration or PHP version change is required.

The [client](client-api.json) and [admin](admin-api.json) OpenAPI documents are unchanged. Keep `API_VERSION` at its default of `1.0.0`.

These instructions apply to the two tags. For the consolidated migrations after `v1.0.1`, see the [fresh installation guidance](../README.md#local-development). Existing projects should keep their own migrations.
