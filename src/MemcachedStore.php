<?php
namespace MJ\LayeredCache;

final class MemcachedStore implements MemoryStore {
    private ?\Memcached $client = null;

    public function __construct(private array $config) {}

    private function client(): \Memcached {
        if (!$this->client) {
            $client = new \Memcached();
            $ms = (int) (1000 * ($this->config['timeout'] ?? 0.2));
            if (!$client->setOptions([
                \Memcached::OPT_CONNECT_TIMEOUT => $ms,
                \Memcached::OPT_POLL_TIMEOUT => $ms,
                \Memcached::OPT_SEND_TIMEOUT => $ms * 1000,
                \Memcached::OPT_RECV_TIMEOUT => $ms * 1000,
            ]) || !$client->addServer($this->config['host'], $this->config['port'] ?? 11211)) {
                throw new \RuntimeException('Memcached configuration failed');
            }
            $this->client = $client;
        }
        return $this->client;
    }

    public function get(string $key): ?string {
        $data = $this->client()->get($key);
        return is_string($data) ? $data : null;
    }

    public function put(string $key, string $data, int $seconds): bool {
        // Memcached interprets lifetimes over 30 days as Unix timestamps.
        return $this->client()->set($key, $data, $seconds > 2592000 ? time() + $seconds : $seconds);
    }

    public function delete(string $key): bool {
        return $this->client()->delete($key) || $this->client()->getResultCode() === \Memcached::RES_NOTFOUND;
    }
}
