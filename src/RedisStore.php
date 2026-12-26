<?php
namespace MJ\LayeredCache;

final class RedisStore implements MemoryStore {
    private ?\Redis $client = null;

    public function __construct(private array $config) {}

    private function client(): \Redis {
        if (!$this->client) {
            $redis = new \Redis();
            $timeout = $this->config['timeout'] ?? 0.2;
            if (!@$redis->connect($this->config['host'], $this->config['port'] ?? 6379, $timeout, null, 0, $timeout)
                || (!empty($this->config['auth']) && !@$redis->auth($this->config['auth']))
                || (!empty($this->config['database']) && !@$redis->select($this->config['database']))) {
                throw new \RuntimeException('Redis connection failed');
            }
            $this->client = $redis;
        }
        return $this->client;
    }

    public function get(string $key): ?string {
        $data = $this->client()->get($key);
        return is_string($data) ? $data : null;
    }

    public function put(string $key, string $data, int $seconds): bool {
        return $this->client()->setex($key, $seconds, $data);
    }

    public function delete(string $key): bool {
        return $this->client()->del($key) !== false;
    }
}
