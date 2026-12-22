# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.1.0] - 2026-12-22

Run `php artisan migrate`: there is a new `maintenance_tenants` table. Nothing changes for an
application that doesn't use it.

### Added

- Maintenance mode for one tenant of a multi-tenant application: `Maintenance::forTenant()`,
  `Maintenance::resolveTenantUsing()`, the `maintenance.tenant` middleware, and `--tenant` for
  `maintenance:down` and `maintenance:up`. See "One tenant at a time" in the README.
- `MaintenanceModeEnabled` and `MaintenanceModeDisabled` have `$tenant`, null for the whole application.
- `maintenance:status` and `getStatus()` list the tenants that are down.

### Changed

- The bypass URL also works while only a tenant is down.

## [2.0.2] - 2026-12-22

### Fixed

- Maintenance mode stays on in Laravel 13 applications whose `config/cache.php` has
  `'serializable_classes' => false`, the default of a new one. The state was cached as a model,
  which such an application can't read back, so only the first request got the 503 page and the
  next ones passed. The cache now holds plain values.

## [2.0.1] - 2026-12-02

### Fixed

- The middleware fails open: when it can't read the maintenance state, such as before the
  package's migrations ran or while the database is down, it lets requests through and logs a
  warning (at most once a minute), instead of failing every request of the site with a 500.
- While the application is down, a bypass check that fails counts as no bypass and the request
  gets the 503 page instead of a 500. A failing `MaintenanceBypassGranted` listener or a failure
  to record a token's use no longer stops a request that may pass.
- The 503 response reads the cached settings row instead of querying the database again.
- Rolling back the token-hashing migration no longer fails when the tokens table is gone.

### Added

- `MaintenanceManager::setting()`: the cached settings row.

## [2.0.0] - 2026-12-02

See "Upgrading from 1.x" in the README.

### Changed

- Bypass tokens are stored as SHA-256 hashes in a `token_hash` column. A new migration renames
  `token` and hashes the tokens 1.x stored; run `php artisan migrate`.
- The bypass cookie holds the token's hash, encrypted with the application key, instead of the
  token. Cookies issued by 1.x stop working.
- `maintenance:token add` prints a new token's value once; `maintenance:token list`,
  `maintenance:status` and `getStatus()` no longer show values.
- `MaintenanceBypassGranted::$value` is the token's name for cookie, header and URL bypasses.
- The bypass URL works only while the application is down.

### Added

- `MaintenanceToken::hash()` and `MaintenanceManager::tokenNameForHash()`.

## [1.2.0] - 2026-12-02

### Added

- Bypass tokens are cached like the IP whitelist, so a request with a token doesn't query the
  database. Adding or revoking a token forgets the cache at once.
- `MaintenanceManager::tokenName()` and `MaintenanceManager::markTokenUsed()`.

### Changed

- A token's `last_used_at` is written at most once a minute while the cache is on, instead of on
  every request.

### Fixed

- A cached IP or token stayed valid until the cache expired, even after its `expires_at` had
  passed. Expiry is now checked on every request.

## [1.1.1] - 2026-12-02

### Fixed

- The bypass cookie lived 30 days instead of the documented 12 hours: `cookie_lifetime` is in
  minutes, and its default was `43200`. The default is now `720`. If you published the config,
  change the value there too.

## [1.1.0] - 2026-11-16

### Added

- Laravel 13 support.

### Removed

- Laravel 10 and 11 support, and PHP 8.1. Composer refuses to install those Laravel
  versions because of security advisories; version 1.0.x still covers them.

## [1.0.2] - 2026-09-08

### Fixed

- Bypass cookie is now issued with `SameSite=Lax` instead of `Strict`, so it survives
  the redirect back from an external identity provider (Azure AD, Google, OAuth). With
  `Strict` the browser withheld the cookie on that cross-site navigation and users were
  served the 503 page in the middle of signing in.

### Added

- `middleware.cookie_same_site` config option for the bypass cookie's SameSite policy

## [1.0.0] - 2026-03-05

### Added

- Database-driven maintenance mode (replaces Laravel's file-based approach)
- IP whitelisting with optional labels and expiration
- Named bypass tokens with cookie, header, and URL support
- Scheduled maintenance windows with auto-disable (`ends_at`)
- Configurable bypass route prefix (`/maintenance/{token}` by default)
- Configurable database connection for multi-DB setups
- Configurable table names via `maintenance.tables`
- Built-in cache layer for maintenance state and IP whitelist (`maintenance.cache`)
- Exclude paths from maintenance mode via `maintenance.except` (supports wildcards)
- Beautiful 503 page with animated countdown timer
- Laravel 10, 11, and 12 compatibility
- JSON responses for API requests (`Accept: application/json`)
- Artisan commands: `maintenance:down`, `maintenance:up`, `maintenance:status`, `maintenance:ip`, `maintenance:token`
- Events: `MaintenanceModeEnabled`, `MaintenanceModeDisabled`, `MaintenanceBypassGranted`
- `Maintenance` facade for programmatic access
- Auto-loading migrations (no publish required)
- Publishable config, migrations, and views