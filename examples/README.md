# Start a project with Layered Cache

You need PHP 8.0+ and Composer. Redis and Memcached are optional. Run the
commands below from the library root (the directory containing `src/`).

## 1. Try the PHP example in this checkout

```sh
composer install
php examples/php/products.php --clear
php examples/php/products.php
```

The first command that runs PHP deletes the example key and loads the sample
products. The second reads the saved list. Expect:

```text
MISS: loading products
[{"id":42,"name":"Notebook"}]
HIT: loaded from cache
[{"id":42,"name":"Notebook"}]
```

The list expires after 300 seconds. Use `--clear` again to simulate a product
change. [products.php](php/products.php) shows where to put your own query.

## 2. Create a separate PHP project

The following uses a Composer path repository so you can develop against a local
checkout. Keep the checkout in place while Composer links to it.

```sh
LIBRARY="$PWD"
mkdir ../product-demo
cp examples/php/products.php ../product-demo/
cd ../product-demo
composer init --name=example/product-demo --no-interaction
composer config repositories.layered-cache path "$LIBRARY"
composer require 'mjkhajeh/layered-cache:@dev'
php products.php --clear
php products.php
```

Once a stable package is on Packagist, replace the `composer config` and
`composer require` lines with `composer require mjkhajeh/layered-cache`.
Keep `var/products` private and out of version control, or set `PRODUCT_CACHE_DIR`
to a dedicated writable directory outside the web root.

For optional memory stores, enable the corresponding PHP extensions and set
the host variables. For example, with both services running locally:

```sh
export REDIS_HOST=127.0.0.1 MEMCACHED_HOST=127.0.0.1
php products.php --clear
php products.php
```

Reads try Redis, Memcached, then files. A hit can come from any layer. The
example also accepts `REDIS_PORT`, `REDIS_PASSWORD` and `MEMCACHED_PORT`.

## 3. Alternative: build a WordPress plugin

Start again in the library root. For a single-site development installation,
replace the WordPress path below. The [plugin](wordpress/recent-posts-cache.php)
uses the optional WPORM adapter and creates a prefixed `example_recent_posts_cache`
table on first use. The database user must be able to create tables.

```sh
LIBRARY="$PWD"
PLUGIN=/path/to/wordpress/wp-content/plugins/recent-posts-cache
mkdir -p "$PLUGIN"
cp examples/wordpress/recent-posts-cache.php "$PLUGIN/"
cd "$PLUGIN"
composer init --name=example/recent-posts-cache --no-interaction
composer config repositories.layered-cache path "$LIBRARY"
composer require 'mjkhajeh/layered-cache:@dev'
```

Before activation, add this to `wp-config.php` above the stop-editing line.
Choose a private directory writable by the PHP process:

```php
define('EXAMPLE_CACHE_DIR', '/var/cache/my-site/recent-posts');
```

1. Activate **Recent Posts Cache Example** in Plugins.
2. Add `[cached_recent_posts]` to a page and view it twice. The first visit
   caches up to five public post IDs. Empty results are cached too.
3. Publish a post and reload the page. The post change invalidates the list.
4. Clear the site cache in LiteSpeed Cache, WP Rocket or another
   [supported plugin](../README.md#page-cache-purges). The next shortcode render
   rebuilds the list. The example opts in with `$manager->registerPurgeHooks()`.
5. WP-Cron syncs pending files to WPORM hourly and removes expired rows daily.
   The WordPress adapter takes a lifetime in **minutes** (120 in this example).
   Deactivation clears the schedules and leaves the table and files in place.
