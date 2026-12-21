# Exponential Platform CodeIgniter bridge

CodeIgniter inside Exponential Platform: CodeIgniter 4 in-process through its own worker mode, reset after every request, or proxied with its own PHP-FPM pool. Signed identity filter with mapped roles (Shield groups), spark through exponential:kernel:run, cache tags shared with the platform, conformance tested.

`se7enxweb/exponential-platform-codeigniter-bridge` adds CodeIgniter 4 to the Exponential Platform
Multi-Kernel Bridge (MKB, `se7enxweb/exponential-platform-multi-kernel-bundle`).

> **Status:** released as `1.1.0.0` (2026-12-21; later fixes count the last position, `1.1.0.1`); the
> branch head is on Packagist as `3.x-dev`. Branch `3.x` targets
> Exponential Platform DXP 3.3 (Synergy 5.4, PHP 8.0+); CodeIgniter is proxied on this line
> (4.4.8 is the newest release next to Synergy 5.4; in-process needs worker mode, 4.7).

This package never requires CodeIgniter (it is a dev dependency for the tests only).

## Modes

**In-process** (`Kernel\CodeIgniterKernel`): CodeIgniter's own worker mode (`Boot::bootWorker()`,
CodeIgniter 4.7 and later). The framework boots once; after every request its services, factories,
events and database connections are reset the way CodeIgniter's FrankenPHP worker does it. Every
request runs inside the bundle's `StateGuard`; the application's environment (CI_ENVIRONMENT,
encryption.key ...) exists only inside it, and platform session and login cookies never reach the
application.

CodeIgniter keeps its paths in constants (APPPATH, FCPATH ...), so one process holds one
CodeIgniter application: a second instance with another root is refused and runs proxied. Not next
to an in-process WordPress either: both declare `site_url()` (found in WP0), so the collision
scanner moves the newer instance to proxy. Releases before 4.7 have no worker mode and run proxied.

**Proxy**: CodeIgniter in its own Composer project and PHP-FPM pool. The companion filter
(`companion/VerifyExponentialIdentity.php`, standalone, copied into `app/Filters` and registered as a
global before filter) verifies the platform's signed identity and refuses replays across the pool
through the application's cache. `VerifyExponentialIdentity::claims()` gives the application the
login and the instance's mapped roles (MKB-R14); with CodeIgniter Shield the user's groups are set
to the asserted roles that are Shield groups. `EXP_MKB_APPLY_ROLES=0` turns the roles off;
`EXP_MKB_USERS=separate` keeps the application's users apart.

## kernel:add

`exponential:kernel:add codeigniter` plans and applies (`Add\CodeIgniterAddSteps`):

- in-process: `composer require codeigniter4/framework --no-scripts` (restored if it fails), the
  framework's application starter under `codeigniter/<name>` with its paths pointing at the
  platform's copy, an encryption key file;
- proxy: `composer create-project codeigniter4/appstarter --no-scripts` into `codeigniter/<name>`,
  the companion filter, the PHP-FPM pool under `var/multi-kernel/system/<name>/`, the signing key
  file.

Secrets are files under `var/multi-kernel/secrets/` (0640), referenced through environment
variables the command names; never values in configuration.

`exponential:kernel:run <name> -- <args>` runs the application's `spark` (a spark shim for an
in-process application); `spark serve` and the worker commands are refused, the platform serves.

## Tests

```bash
vendor/bin/phpunit
```

CI checks out the bundle and the profile from their public GitHub repositories.

## Code quality

PHPStan level 8 (`phpstan.neon.dist`) and the Symfony coding standard
(`.php-cs-fixer.dist.php`), both in CI next to the tests.

## License

GPL-2.0-or-later. See `LICENSE`.
