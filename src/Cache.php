<?php
namespace MJ\LayeredCache;

final class Cache {
    private array $stores;

    public function __construct(private string $directory, MemoryStore ...$stores) {
        $this->directory = rtrim($directory, '/\\');
        if ($this->directory === '') throw new \InvalidArgumentException('A cache directory is required');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create cache directory');
        }
        $this->stores = $stores;
    }

    private function path(string $key): string {
        return $this->directory . '/' . hash('sha256', $key) . '.json';
    }

    // A small, shared revision file per key keeps unreachable servers from
    // serving old data after a write or deletion. Never reuse a revision.
    private function remoteKey(string $key, ?string $revision = null): ?string {
        $revision = $revision ?? @file_get_contents($this->path($key) . '.rev');
        return $revision ? 'lc:' . hash('sha256', $key . ':' . $revision) : null;
    }

    private function write(string $path, string $data): bool {
        $tmp = $path . '.' . bin2hex(random_bytes(8));
        if (@file_put_contents($tmp, $data) === strlen($data) && @rename($tmp, $path)) {
            return true;
        }
        @unlink($tmp);
        return false;
    }

    private function decode($raw, ?string $key = null): ?array {
        if (!is_string($raw)) return null;
        $entry = json_decode($raw, true);
        if (!is_string($entry['key'] ?? null) || !is_int($entry['expires'] ?? null) || !is_string($entry['revision'] ?? null)
            || !array_key_exists('value', $entry) || ($key !== null && $entry['key'] !== $key)) {
            return null;
        }
        return $entry;
    }

    private function publish(array $stores, string $remote, string $data, int $expires): void {
        foreach ($stores as $store) {
            try {
                $store->put($remote, $data, max(1, $expires - time()));
            } catch (\Throwable $e) {
                // Optional services must never prevent a file write or read.
            }
        }
    }

    /** Coordinate persistence and invalidation across processes sharing this directory. */
    public function synchronized(callable $operation): bool {
        return $this->withLock('.persistence.lock', $operation);
    }

    public function isCurrent(string $key, string $revision): bool {
        $entry = $this->decode(@file_get_contents($this->path($key)), $key);
        return ($entry['revision'] ?? null) === $revision;
    }

    private function withLock(string $name, callable $operation): bool {
        $lock = @fopen($this->directory . '/' . $name, 'c');
        if (!$lock) return false;
        try {
            return flock($lock, LOCK_EX) && $operation();
        } finally {
            fclose($lock);
        }
    }

    public function set(string $key, $value, int $seconds): bool {
        if ($seconds <= 0) return $this->delete($key);
        return $this->setWithRevision($key, $value, $seconds) !== null;
    }

    /** Return the written revision and deadline without a second cache read. */
    public function setWithRevision(string $key, $value, int $seconds): ?array {
        if ($seconds <= 0) throw new \InvalidArgumentException('A positive lifetime is required');
        return $this->setUntil($key, $value, time() + $seconds);
    }

    /** Publish a copy without extending its original absolute deadline. */
    public function setUntil(string $key, $value, int $expires): ?array {
        if ($expires <= time()) return null;
        $revision = bin2hex(random_bytes(16));
        $data = json_encode(compact('key', 'expires', 'value', 'revision'), JSON_THROW_ON_ERROR);
        $path = $this->path($key);
        $saved = $this->withLock('.lock', function () use ($path, $data, $revision) {
            if( !file_exists( $path . '.rev' ) || !is_file( $path . '.rev' ) ) return false;
            if (!@unlink($path . '.rev')) return false;
            if (!$this->write($path, $data)) return false;
            $this->write($path . '.rev', $revision);
            return true;
        });
        if (!$saved) return null;
        $this->publish($this->stores, $this->remoteKey($key, $revision), $data, $expires);
        return compact('key', 'revision', 'expires');
    }

    public function get(string $key, $default = null) {
        $entry = $this->getEntry($key);
        return $entry === null ? $default : $entry['value'];
    }

    /** Return the value and revision from the same read for conditional persistence. */
    public function getEntry(string $key): ?array {
        $remote = $this->stores ? $this->remoteKey($key) : null;
        $missed = [];
        if ($remote) {
            foreach ($this->stores as $store) {
                try {
                    $data = $store->get($remote);
                    $entry = $this->decode($data, $key);
                    if ($entry && $entry['expires'] > time() && $remote === $this->remoteKey($key, $entry['revision'])) {
                        $this->publish($missed, $remote, $data, $entry['expires']);
                        return $entry;
                    }
                    $missed[] = $store;
                } catch (\Throwable $e) {
                    // Try the next store.
                }
            }
        }
        $data = @file_get_contents($this->path($key));
        $entry = $this->decode($data, $key);
        if (!$entry || $entry['expires'] <= time()) return null;
        if ($remote && $remote === $this->remoteKey($key, $entry['revision'])) {
            $this->publish($missed, $remote, $data, $entry['expires']);
        }
        return $entry;
    }

    public function delete(string $key, ?string $revision = null): bool {
        $path = $this->path($key);
        $removed = $this->withLock('.lock', function () use ($key, $path, $revision, &$remote) {
            if ($revision !== null && !$this->isCurrent($key, $revision)) return false;
            $remote = $this->remoteKey($key);
            foreach ([$path . '.rev', $path] as $file) {
                if (!@unlink($file) && is_file($file)) return false;
            }
            return true;
        });
        if (!$removed) return false;
        if ($remote) {
            foreach ($this->stores as $store) {
                try {
                    $store->delete($remote);
                } catch (\Throwable $e) {
                    // The removed revision makes this key unreachable.
                }
            }
        }
        return true;
    }

    /** Enumerate durable entries, including expired ones, for maintenance. */
    public function entries(): \Generator {
        foreach (new \DirectoryIterator($this->directory) as $file) {
            if ($file->getExtension() !== 'json') continue;
            $entry = $this->decode(@file_get_contents($file->getPathname()));
            if ($entry && $file->getPathname() === $this->path($entry['key'])) yield $entry;
        }
    }
}
