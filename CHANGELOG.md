# Changelog

## Unreleased (6.x)

The first tagged release of this branch will be `6.0.0.0`.

- Added: In-process CodeIgniter 4 kernel on CodeIgniter's worker mode: booted once, reset after
  every request, environment kept inside the state guard, platform cookies filtered out, mount
  prefix stripping, one CodeIgniter application per process.
- Added: Kernel factory, add, run (spark) and remove providers registered with the Multi-Kernel Bridge.
- Added: kernel:add steps for in-process (Composer require, application starter, encryption key file)
  and proxy mode (own Composer project, companion filter, PHP-FPM pool, signing key file).
- Added: Companion filter and standalone assertion check for proxy mode; mapped roles become Shield
  groups when Shield is installed.
