# Layered Cache

PHP 8.0+ cache for JSON-compatible values. The core has no WordPress dependency.

## Installation

For a stable release from Packagist, run:

```sh
composer require mjkhajeh/layered-cache
```

**[Start from scratch](examples/README.md)** with a runnable PHP project or a
WordPress plugin. Both work from a local checkout, including before the first release.

## Usage

```php
use MJ\LayeredCache\Cache;
use MJ\LayeredCache\RedisStore;
use MJ\LayeredCache\MemcachedStore;

require 'vendor/autoload.php';
$cache = new Cache(
    '/var/cache/my-app/products',
    new RedisStore(['host' => '127.0.0.1', 'port' => 6379]),
    new MemcachedStore(['host' => '127.0.0.1', 'port' => 11211])
);
$cache->set('featured', [12, 34], 300); // seconds
$ids = $cache->get('featured', []);
$cache->delete('featured');
```

Omit either or both stores for single-service or file-only use. Install `ext-redis`
and/or `ext-memcached` for the corresponding adapters. Both accept `timeout`
in seconds (default 0.2); Redis also accepts `auth` and `database`.

Use a dedicated, writable, private directory per application and namespace.
Instances sharing the cache need the same filesystem with locking and atomic rename.
Every write saves a file first. Reads check a small local revision file, then try
memory stores in order, then the JSON file. A hit warms missed stores with the
remaining TTL. Revisions prevent stale reads after a server outage. Superseded
remote keys expire automatically. Connection errors are treated as misses.

`set` returns false on file write failure and throws `JsonException` for invalid
JSON data. Objects decode as associative arrays. A nonpositive TTL deletes the key.
`get` returns the supplied default (null if omitted) on a miss. Use `entries()`
for scheduled disk cleanup; pass the revision to avoid deleting a newer write:

```php
foreach ($cache->entries() as $entry) {
    if ($entry['expires'] <= time()) {
        $cache->delete($entry['key'], $entry['revision']);
    }
}
```

## PSR-16 adapter

`SimpleCache` implements [PSR-16](https://www.php-fig.org/psr/psr-16/) via
`Psr\SimpleCache\CacheInterface` v3. Composer advertises this package as a
provider of `psr/simple-cache-implementation` 3.0. Inject the `SimpleCache`
instance wherever an application requires `CacheInterface`. Use a dedicated
private directory and a stable random signing key of at least 32 bytes shared
by the application's workers. Keep it outside the cache and source control.

```php
$pool = new MJ\LayeredCache\SimpleCache(
    new MJ\LayeredCache\Cache('/var/cache/my-app/simple'),
    (string) getenv('CACHE_SIGNING_KEY'),
    3600 // default lifetime in seconds
);
$pool->setMultiple(['price' => 9.95, 'available' => false], new DateInterval('PT5M'));
$values = $pool->getMultiple(['price', 'available']);
$pool->deleteMultiple(['price', 'available']);
```

The adapter signs serialized PHP values to preserve types and verifies the
signature before deserializing. Cache only trusted application data. Rotating
the key makes previous entries misses. `clear()` applies to the dedicated
directory. The base JSON cache and WordPress adapter do not use serialization.

Use nonempty UTF-8 string keys without the reserved characters `{}()/\@:`.
Invalid keys and non-iterable batch arguments raise
`Psr\SimpleCache\InvalidArgumentException`. Batch writes and deletes validate
all keys before changing storage. They buffer the input, so split large batches
into smaller calls. Storage failures can still leave a partially applied batch.

An omitted or `null` TTL uses the configured default (3,600 seconds by default).
Zero, negative durations and expired intervals delete the entry. `get()` returns
the supplied default on a miss, including when a stored object cannot be restored.
A stored `null` returns `null` even if the default is different.

## Optional WordPress integration

Composer installs `mjkhajeh/wporm` and `mjkhajeh/whitebox` automatically. Load the
autoloader and define one model and a dedicated storage directory per section. WPORM
adds the WordPress table prefix. Example from a plugin:

```php
use MJ\LayeredCache\Cache as Storage;
use MJ\LayeredCache\WordPress\Cache;
use MJ\LayeredCache\WordPress\Cronjobs\RemoveCache;
use MJ\LayeredCache\WordPress\Cronjobs\SyncCache;
use MJ\LayeredCache\WordPress\Manager;
use MJ\LayeredCache\WordPress\Models\CacheModel;

class ProductCacheRow extends CacheModel {
    protected $table = 'my_product_cache';
}

$manager = new Manager([
    'products' => static fn() => new Cache(
        new Storage('/var/cache/my-plugin/' . get_current_blog_id() . '/products'),
        new ProductCacheRow(),
        60 // minutes
    ),
]);
$manager->registerPurgeHooks();
$cache = $manager->section('products');
$cache->fill(['code' => 'featured', 'type' => 'lists', 'value' => [12, 34]]);
$cache->update();
$ids = $cache->get('featured');

// Register on every request, including WP-Cron requests.
SyncCache::register($manager, 'my_plugin_sync', 'hourly');
RemoveCache::register($manager, 'my_plugin_cleanup', 'daily');
```

Each job reuses an existing event or schedules one with the supplied WordPress
recurrence (default `hourly`). Use distinct hook names per manager. Clear both
hooks with `wp_clear_scheduled_hook()` when deactivating your plugin.

Sync moves pending entries into WPORM and removes the corresponding storage
copies. Use unique codes per section. A new pending write invalidates
the prior row for that code, even when type or object ID changes. A nonpositive
lifetime removes the code from all layers. Updates and invalidation share a
per-directory lock with sync, so workers must share the same cache directory.
If database invalidation fails, `update()` returns false without publishing a
replacement. If the subsequent file write fails, the old database entry is
already gone and the next read can miss. Check the return value before relying
on a write. For a pending file, `sync()` preserves its original expiry and skips
revisions that another worker replaced or deleted. Use `update(true)` for an
explicit new database write.

On a database hit, `get($code)` warms the file and configured memory stores
until the row's original expiry. `sync_all()` skips these copies. Values that
cannot round-trip through JSON (such as hydrated WPORM collections) stay in
the database. Use the adapter for all writes and invalidation. If another
application edits the table directly, disable promotion for the entire section
with `new Cache($storage, $model, 60, warmOnRead: false)` and clear existing
copies when changing configuration. `Manager::sync_all_sections()` returns
false if a section reports a failure; the admin endpoint then returns HTTP 500.

### Page cache purges

Call `$manager->registerPurgeHooks()` when your plugin loads on each request.
Site-wide purges in LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache,
WP Fastest Cache and Cache Enabler then clear the manager's sections for the
current site, including pending files, memory entries and database rows.
Registration is optional and opens no sections until a purge arrives. Purges
outside WordPress must trigger a registered action to reach Layered Cache.

Registrations are additive. To limit purges to certain sections or follow
another plugin's site-wide cache-cleared action, replace the call above:

```php
$manager->registerPurgeHooks(['products'], ['acme_page_cache_cleared']);
```

LiteSpeed Cache, WP Rocket and W3 Total Cache also send post and URL purges.
Set `object_id` to the WordPress post ID when caching post-specific data.
A post purge removes entries with that ID. A URL purge matches the exact URL
used as `code` and any positive post ID WordPress resolves for it. LiteSpeed
and WP Rocket home page purges match the home URL with or without a trailing
slash. Cache Enabler page purges also supply a post ID. Unresolved URLs never
target ID `0`.
Keep application-specific invalidation for lists and other derived data.

### WordPress key identity and upgrades

Pass the original key to `fill()`, `get()` and `delete_by()`. Integer `1` and
string `"1"` refer to the same entry. `"001"`, `"1.0"` and `"1e0"` are distinct.
Zero is valid. `null` and the empty string mean no code. Case, whitespace and
Unicode spelling are significant. Use stable scalar keys where possible. Array
keys are order-sensitive; wrap an array key in a list for `delete_by(['code' =>
[$arrayKey]])`. The `code` property holds the original key; `hash_code()` returns
the internal storage identifier. Type and object ID are filters, not key components.

On first use of a legacy `BIGINT` cache table, the adapter retains the row with
the highest ID per code, changes `code` to `VARCHAR(65)` and adds a unique index.
Allow `ALTER` and `DELETE`, stop old workers before upgrading, and plan for table
locking on large caches. Numeric IDs retain their old representation. Original
strings cannot be recovered from legacy CRC32 codes, so those lookups start cold.
Old numeric entries remain accessible by their stored numbers until expiry.
Clear the section before upgrading if legacy CRC32 codes and numeric IDs overlapped.

```php
$cache->delete_by(['code' => 'featured']);
// Explicit zero matches only object ID 0. Omit object_id to match all IDs.
$cache->delete_by(['type' => 'lists', 'object_id' => 0, 'condition' => 'AND']);
```

Type filters match exact case and whitespace in both files and database rows.
The type `"0"` and object ID `0` are valid. An invalid object ID aborts deletion.
`delete_by()` defaults to `OR`. Empty filters cannot clear the section; use
`delete_all()` explicitly. For optional admin-page sync, register
the following on every request before AJAX dispatch. Supply a unique ID and the
public URL of `wordpress/assets/js/cache.js` (copy it to your plugin assets if
the Composer directory is private):

```php
$manager->registerAdminSync('my_plugin', plugins_url('assets/cache.js', __FILE__));
```

The script uses native `fetch`. WordPress provides the URL, action and nonce.
The endpoint requires `manage_options` by default. Pass a different capability
as the third argument if needed.

### Database maintenance

The adapter adds indexes for expiry, type/expiry, type/object/expiry and object/expiry on
first use, including tables that already have unique codes. Allow `ALTER` and
schedule this upgrade during low traffic for large tables. Sync checks revisions
under the directory lock and upserts up to 100 rows or roughly 512 KiB of data
per statement. Larger individual values are sent alone and must fit the server's
packet limit. Failed writes retain pending files for retry. Bulk deletes use
at most 100 rows per statement. A full cleanup still processes all matching rows.

## License

[MIT](LICENSE) © 2026 MohammadJafar Khajeh.

## Development

Run `composer install`, `composer validate --strict` and `composer test`.
Set `TEST_REDIS_PORT` and/or `TEST_MEMCACHED_PORT` to test against local services.
See [contribution instructions](CONTRIBUTING.md) and the [changelog](CHANGELOG.md).
