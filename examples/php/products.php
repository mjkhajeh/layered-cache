<?php
use MJ\LayeredCache\Cache;
use MJ\LayeredCache\MemcachedStore;
use MJ\LayeredCache\RedisStore;

if (PHP_SAPI !== 'cli') exit;

// Use the project's autoloader, or the library's when running from a checkout.
$autoload = __DIR__ . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 2) . '/vendor/autoload.php';

$stores = [];
if (extension_loaded('redis') && getenv('REDIS_HOST')) {
    $stores[] = new RedisStore([
        'host' => getenv('REDIS_HOST'),
        'port' => (int) (getenv('REDIS_PORT') ?: 6379),
        'auth' => getenv('REDIS_PASSWORD') ?: null,
    ]);
}
if (extension_loaded('memcached') && getenv('MEMCACHED_HOST')) {
    $stores[] = new MemcachedStore([
        'host' => getenv('MEMCACHED_HOST'),
        'port' => (int) (getenv('MEMCACHED_PORT') ?: 11211),
    ]);
}
$cache = new Cache(getenv('PRODUCT_CACHE_DIR') ?: __DIR__ . '/var/products', ...$stores);

function featuredProducts(Cache $cache): array {
    $products = $cache->get('featured');
    if ($products !== null) {
        echo "HIT: loaded from cache\n";
        return $products;
    }

    echo "MISS: loading products\n";
    // Replace this sample data with a database query or API call.
    $products = [['id' => 42, 'name' => 'Notebook']];
    if (!$cache->set('featured', $products, 300)) {
        throw new RuntimeException('Cannot write to the cache directory.');
    }
    return $products;
}

if (in_array('--clear', $argv, true) && !$cache->delete('featured')) {
    throw new RuntimeException('Cannot invalidate the featured list.');
}
echo json_encode(featuredProducts($cache), JSON_THROW_ON_ERROR) . "\n";
