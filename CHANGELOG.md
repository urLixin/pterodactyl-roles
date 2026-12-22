# Changelog

## Unreleased

- Uninstall removes only the add-on's lines from `config/app.php` and `AdminFormRequest.php`. Before, it put
  back the copies from install time, which undid panel updates and other add-ons' changes.
- Uninstall stops before removing anything if the provider is still registered some other way.

## 1.0.0 (2026-12-06)

- Staff roles for stock Pterodactyl 1.12+: 47 permissions over the admin area, customer server view and control.
- Roles page with Roles and Members tabs, one page per role with grouped permissions, select-all per group and a filter.
- Root admins rename roles, set their permissions and give them out.
- Staff only manage users ranked below them and cannot grant root admin.
- Installer patches two lines, uninstaller restores them and drops the tables.
