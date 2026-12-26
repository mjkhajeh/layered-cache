<?php
use MJ\LayeredCache\Cache;
use MJ\LayeredCache\SimpleCache;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

require dirname(__DIR__) . '/vendor/autoload.php';

function expect(bool $ok, string $case): void {
    if (!$ok) throw new RuntimeException($case);
}

function expectInvalid(callable $operation): void {
    try {
        $operation();
    } catch (InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException('Expected a PSR-16 invalid argument exception');
}

final class UnreadableValue {
    public function __wakeup(): void {
        throw new RuntimeException('Incompatible cached object');
    }
}

$dir = sys_get_temp_dir() . '/simple-cache-' . bin2hex(random_bytes(8));
$storage = new Cache($dir);
$cache = new SimpleCache($storage, random_bytes(32));
try {
    expect($cache instanceof CacheInterface, 'PSR-16 interface');
    $portable = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.';
    expect($cache->set($portable, 'ok') && $cache->get($portable) === 'ok', '64-character portable key');
    expect($cache->set('broken', new UnreadableValue()) && $cache->get('broken', 'miss') === 'miss', 'failed object restoration');
    expect(!$cache->has('broken'), 'unreadable value is a miss');
    $values = ['nil' => null, 'float' => 1.0, 'binary' => "\xff", 'flag' => false];
    expect($cache->setMultiple($values, new DateInterval('PT1M')), 'multiple write');
    expect($cache->getMultiple(array_keys($values)) === $values && $cache->has('nil'), 'types');
    expect($cache->set('item', (object) ['id' => 4]) && $cache->get('item')->id === 4, 'object');
    expect(!(new SimpleCache($storage, random_bytes(32)))->has('item'), 'wrong signature');
    expect($cache->set('item', 1, 0) && !$cache->has('item'), 'zero TTL');
    expect($cache->deleteMultiple(['nil', 'binary']) && !$cache->has('nil'), 'multiple delete');
    $past = new DateInterval('PT1S');
    $past->invert = 1;
    expect($cache->set('float', 2, $past) && !$cache->has('float'), 'inverted interval deletes');
    $pairs = (static function () { yield '0' => 0; yield '001' => 'padded'; })();
    expect($cache->setMultiple($pairs), 'generator write');
    $keys = new ArrayIterator(['0', '001', 'missing']);
    expect($cache->getMultiple($keys, 'miss') === ['0' => 0, '001' => 'padded', 'missing' => 'miss'], 'iterable defaults');
    foreach (array_merge(['', 1, null, [], false, "\xff"], str_split('{}()/\\@:')) as $key) {
        expectInvalid(fn() => $cache->get($key));
        expectInvalid(fn() => $cache->set($key, 1));
        expectInvalid(fn() => $cache->has($key));
        expectInvalid(fn() => $cache->delete($key));
        expectInvalid(fn() => $cache->getMultiple([$key]));
    }
    expectInvalid(fn() => $cache->getMultiple('key'));
    expectInvalid(fn() => $cache->setMultiple(null));
    expectInvalid(fn() => $cache->deleteMultiple(1));
    expectInvalid(fn() => $cache->setMultiple(['flag' => true, 'bad:key' => 1]));
    expectInvalid(fn() => $cache->deleteMultiple(['flag', 'bad/key']));
    expect($cache->get('flag', 'miss') === false, 'invalid batch leaves earlier keys unchanged');
    expect($cache->deleteMultiple($keys) && !$cache->has('001'), 'iterable delete');
    expect($cache->clear() && !$cache->has('flag') && !$cache->has('float'), 'clear');
    echo "Simple cache tests passed\n";
} finally {
    foreach (new DirectoryIterator($dir) as $file) {
        if ($file->isFile()) unlink($file->getPathname());
    }
    rmdir($dir);
}
