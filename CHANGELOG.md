# Changelog

This file tracks user-visible changes using [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Release versions follow [Semantic Versioning](https://semver.org/).

## Unreleased

### Added

- `Manager::registerPurgeHooks()` links selected WordPress sections to site,
  post and URL purges from supported page cache plugins. Additional site-wide
  purge actions can be registered by name.

### Fixed

- File entries can be created and repopulated after a purge when no previous
  revision file exists.

## [1.0.0] - 2026-12-27

### Added

- Composer metadata identifies the package author and advertises
  `psr/simple-cache-implementation` 3.0. Run `composer test:psr16` to test the adapter.
- WordPress single-key reads warm files and memory without extending expiry.
  Sync skips clean copies and reports section failures to the admin endpoint.
- Type/expiry index and automatic repair of misordered cache lookup indexes.
- CI verifies archive exclusions and installation by a separate Composer project.
- MIT license and automated PHP, live store, WordPress and release archive checks.
- Automatic database index upgrades, batched upserts and bounded cleanup queries.
- JSON file storage with optional Redis and Memcached stores and revision-based invalidation.
- WordPress sections, WPORM persistence, scheduled sync and cleanup, and admin synchronization.
- PSR-16 v3 adapter with signed serialized values, batch operations and interval TTLs.
- Standalone PHP and WordPress examples, PHP linting and WordPress regression tests.

### Fixed

- The PSR-16 adapter raises `Psr\SimpleCache\InvalidArgumentException` for
  invalid keys and non-iterable batches. Invalid keys no longer cause partial
  batch writes or deletes. Objects that throw during restoration become misses.
- Pending single-entry sync preserves expiry and skips replaced or deleted revisions.
- Database type filters now match the exact spelling used by pending files.
- Failed database invalidation prevents publication of the replacement file.
- WordPress keys preserve numeric spelling, case and zero. New non-integer keys use
  SHA-256 identifiers. The legacy table upgrade adds a unique code index and keeps
  the highest-ID row for each previously duplicated code.
- Explicit zero-valued filters no longer broaden deletion to unrelated object IDs.
- Replacing or expiring a WordPress entry invalidates its previous database copy.
- Coordinated sync and deletion prevent queued stale file revisions from being persisted.
- Composer archives include only listed package files. `composer release` verifies
  the ZIP contents against the source before CI uploads it.
