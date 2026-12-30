# Layered Cache

## Verification

- Use `composer install` (Composer 2) in a source checkout; release ZIPs omit `tests/`. Keep `composer.lock` tracked.
- `composer test` runs `php tests/run.php` (storage) then `composer test:psr16`. Run either directly for a focused check.
- Storage tests use fakes. `TEST_REDIS_PORT=6379 TEST_MEMCACHED_PORT=11211 composer test` adds live checks on `127.0.0.1`. Each service needs its PHP extension and can run independently.
- `WP_LOAD_PATH=/absolute/path/to/wp-load.php composer test:wordpress` is separate. Use a disposable site without another copy of the library loaded; tests create, alter and drop tables.
- `composer lint` checks PHP syntax only. Check the admin script with `node --check wordpress/assets/js/cache.js`.
- After adding or moving classes: `composer dump-autoload --optimize --strict-psr --strict-ambiguous`.

## WordPress database access

- Use WPORM (`mjkhajeh/wporm`) for all SQL, including migrations and integration tests. Use `CacheModel` or `DB::table()` for data and `SchemaBuilder` with `Blueprint` for schema inspection and changes. Do not execute queries through `$wpdb` directly.
- Let WPORM resolve table prefixes and bind values. WPORM 4.8 lacks `dropIndex()`; use `CacheBlueprint::dropIndexesFrom()` before adding a replacement index.

## Cache invariants

- Preserve PHP 8.0 compatibility throughout. Keep `src/` WordPress-free. `Cache::set()` takes seconds; the `WordPress\Cache` constructor takes minutes.
- Write JSON to disk before publishing to memory. A fresh `.rev` per write prevents stale hits after outages. Pass the observed revision to `delete()` when cleaning up `entries()`.
- `SimpleCache` uses `mixed` so invalid keys and batches raise PSR-16 exceptions. Validate all keys before batch writes or deletes. Verify signatures before `unserialize()`.
- In `wordpress/Cache.php`, keep the caller's `code` and apply `hash_code()` once at the storage boundary. `type` and `object_id` are filters; explicit `0` differs from omission.
- `update()` invalidates the old database row before publishing a pending file. `sync_all()` skips copies marked `persisted`, rechecks revisions under `synchronized()` and preserves the original expiry.

## Distribution

- CI runs `tests/archive.php` on both the `composer release` ZIP (requires `ext-zip`) and `git archive`, checking exact file lists and contents.
- Add each runtime file as a `!/path` exception to `archive.exclude` in `composer.json`. The verifier auto-discovers only PHP and JS under `src/` and `wordpress/`. Mark checkout-only files `export-ignore` in `.gitattributes`.
- For public API changes, update the examples and `CHANGELOG.md` under `Unreleased` (see `CONTRIBUTING.md`).
