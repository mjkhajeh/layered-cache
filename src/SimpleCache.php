<?php
namespace MJ\LayeredCache;

use DateInterval;
use DateTimeImmutable;
use Psr\SimpleCache\CacheInterface;

/** PSR-16 adapter for a dedicated storage directory. */
final class SimpleCache implements CacheInterface {
    public function __construct(
        private Cache $storage,
        private string $signingKey,
        private int $defaultTtl = 3600
    ) {
        if (strlen($signingKey) < 32) throw new \InvalidArgumentException('Use a private signing key of at least 32 bytes.');
    }

    private function validate(mixed $key): void {
        if (!is_string($key) || $key === '' || strpbrk($key, '{}()/\\@:') !== false || !preg_match('//u', $key)) {
            throw new InvalidKey('Expected a nonempty UTF-8 string without PSR-16 reserved characters.');
        }
    }

    private function seconds(int|DateInterval|null $ttl): int {
        if (!$ttl instanceof DateInterval) return $ttl ?? $this->defaultTtl;
        $now = new DateTimeImmutable();
        return $now->add($ttl)->getTimestamp() - $now->getTimestamp();
    }

    // Widen key and batch parameters so invalid inputs consistently raise the PSR exception,
    // even when PHP would otherwise coerce a scalar key or reject a non-iterable argument.
    public function get(mixed $key, mixed $default = null): mixed {
        $this->validate($key);
        $item = $this->storage->get($key);
        if (!is_string($item['data'] ?? null) || !is_string($item['mac'] ?? null)) return $default;
        $mac = hash_hmac('sha256', $key . "\0" . $item['data'], $this->signingKey);
        if (!hash_equals($mac, $item['mac'])) return $default;
        $payload = base64_decode($item['data'], true);
        if ($payload === false) return $default;
        try {
            $value = unserialize($payload);
        } catch (\Throwable $e) {
            return $default;
        }
        return $value instanceof \__PHP_Incomplete_Class ? $default : $value;
    }

    public function set(mixed $key, mixed $value, int|DateInterval|null $ttl = null): bool {
        $this->validate($key);
        $seconds = $this->seconds($ttl);
        if ($seconds <= 0) return $this->delete($key);
        if (is_resource($value)) return false;
        try {
            $data = base64_encode(serialize($value));
        } catch (\Throwable $e) {
            return false;
        }
        $mac = hash_hmac('sha256', $key . "\0" . $data, $this->signingKey);
        return $this->storage->set($key, compact('data', 'mac'), $seconds);
    }

    public function delete(mixed $key): bool {
        $this->validate($key);
        return $this->storage->delete($key);
    }

    public function clear(): bool {
        $success = true;
        foreach ($this->storage->entries() as $entry) {
            if (!$this->storage->delete($entry['key'], $entry['revision'])) $success = false;
        }
        return $success;
    }

    public function has(mixed $key): bool {
        $miss = new \stdClass();
        return $this->get($key, $miss) !== $miss;
    }

    public function getMultiple(mixed $keys, mixed $default = null): iterable {
        if (!is_iterable($keys)) throw new InvalidKey('Expected an iterable of keys.');
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }
        return $result;
    }

    public function setMultiple(mixed $values, int|DateInterval|null $ttl = null): bool {
        if (!is_iterable($values)) throw new InvalidKey('Expected an iterable of key-value pairs.');
        $batch = [];
        foreach ($values as $key => $value) {
            // PHP converts integer-like array keys to integers.
            if (is_int($key)) $key = (string) $key;
            $this->validate($key);
            $batch[] = [$key, $value];
        }
        $seconds = $this->seconds($ttl);
        $success = true;
        foreach ($batch as [$key, $value]) {
            if (!$this->set($key, $value, $seconds)) $success = false;
        }
        return $success;
    }

    public function deleteMultiple(mixed $keys): bool {
        if (!is_iterable($keys)) throw new InvalidKey('Expected an iterable of keys.');
        $batch = [];
        foreach ($keys as $key) {
            $this->validate($key);
            $batch[] = $key;
        }
        $success = true;
        foreach ($batch as $key) {
            if (!$this->delete($key)) $success = false;
        }
        return $success;
    }
}
