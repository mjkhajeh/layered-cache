<?php
use MJ\LayeredCache\Cache;
use MJ\LayeredCache\MemoryStore;
use MJ\LayeredCache\RedisStore;
use MJ\LayeredCache\MemcachedStore;

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

class FakeStore implements MemoryStore {
    public array $data = [];
    public bool $offline = false;
    public function get(string $key): ?string {
        if ($this->offline) throw new RuntimeException('offline');
        return $this->data[$key] ?? null;
    }
    public function put(string $key, string $data, int $seconds): bool {
        if ($this->offline) return false;
        $this->data[$key] = $data;
        return true;
    }
    public function delete(string $key): bool {
        if ($this->offline) return false;
        unset($this->data[$key]);
        return true;
    }
}

$dir = sys_get_temp_dir() . '/lc-' . bin2hex(random_bytes(10));
$first = new FakeStore();
$second = new FakeStore();
$cache = new Cache($dir, $first, $second);
try {
    foreach ([false, 0, null, '', [], ['a' => 1]] as $value) {
        check($cache->set('../key', $value, 60), 'write');
        check($cache->get('../key', 'miss') === $value, 'round trip');
    }
    $old = $cache->entries()->current();
    $first->offline = $second->offline = true;
    check($cache->set('../key', 7, 60) && $cache->get('../key') === 7, 'file fallback');
    check(!$cache->delete('../key', $old['revision']), 'concurrent update');
    $first->offline = $second->offline = false;
    check($cache->get('../key') === 7, 'stale server after recovery');
    $first->data = [];
    $file = glob($dir . '/*.json')[0];
    unlink($file);
    check($cache->get('../key') === 7 && count($first->data) === 1, 'second layer and warming');
    $first->offline = true;
    check($cache->delete('../key'), 'deletion');
    $first->offline = false;
    check($cache->get('../key') === null, 'offline deletion');
    check($cache->set('../key', 8, 60) && $cache->get('../key') === 8, 'refill after deletion');
    $cache->set('ttl', 123, 1);
    sleep(1);
    check($cache->get('ttl') === null, 'expiry');
    foreach (['REDIS' => RedisStore::class, 'MEMCACHED' => MemcachedStore::class] as $name => $class) {
        if (!$port = getenv("TEST_{$name}_PORT")) continue;
        $store = new $class(['host' => '127.0.0.1', 'port' => (int) $port]);
        $key = 'test:' . bin2hex(random_bytes(8));
        check($store->put($key, 'live', 3000000) && $store->get($key) === 'live', "$name read/write");
        check($store->delete($key) && $store->get($key) === null, "$name delete");
        echo "$name OK\n";
    }
    echo "Cache tests passed\n";
} finally {
    foreach (glob($dir . '/*') as $file) unlink($file);
    unlink($dir . '/.lock');
    rmdir($dir);
}
