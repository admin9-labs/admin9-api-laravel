# Admin9 API Laravel 1.0.0

Admin9 gives Laravel teams a starting point for an application with member accounts and an administration API. It provides session management, role-based access, menus, uploads, dictionaries, settings and audit logs. New features use standard Laravel routes, requests, models, policies and resources.

## Starting a project

Use the [README](../README.md) for a new installation. The 1.0 schema targets a fresh SQLite or MySQL database. Migrations create the managed settings. The seeder provisions roles, permissions and menus, preserving custom grants and intentional menu deletions on subsequent runs.

## Projects based on internal builds

On the development branch after `v1.0.1`, the consolidated migrations create the final menu permission pivot, file directories, files and URL-based branding settings directly. They do not convert older databases. Keep the original migrations with each existing project. Before adapting an existing installation, back up its database, files and keys and rehearse any project-specific changes on a restored copy.

Review the [API conventions](../README.md#api-conventions) and both OpenAPI documents before changing an existing client. Editing administrator profiles and resetting passwords use separate permissions. Review grants for `system.user.reset-password` explicitly.

### Identifier reference

| Identifier | v0.6.4 | 1.0.0 |
| --- | --- | --- |
| Permission | `system.member.reset_password` | `system.member.reset-password` |
| Permission | `system.member.invalidate_sessions` | `system.member.invalidate-sessions` |
| Menu and its `.create`, `.update`, `.status` buttons | `SystemMember` | `system.members` |
| Button | `SystemMember.reset_password` | `system.members.reset-password` |
| Button | `SystemMember.invalidate_sessions` | `system.members.invalidate-sessions` |
| Menu and its `.create`, `.update`, `.delete` buttons | `system.file` | `system.files` |
| Menu and its `.update` button | `system.configs` | `system.settings` |

## Compatibility and limits

The 1.x policy covers documented HTTP behavior, operation IDs, public permissions and menu codes, authentication and authorization semantics, and documented migrations after this baseline. Internal PHP implementation details and generated code may change.

Dictionary metadata preserves JSON objects and lists. Existing lists cannot be reconstructed as former objects. New keys starting with U+0000 and values beyond the supported depth return 422. Default limits are 98 levels on MySQL and 507 on SQLite.

For a reproducible issue, include the version, environment and redacted steps in the repository issue tracker. Ask the maintainers for a private channel before sharing sensitive details.
