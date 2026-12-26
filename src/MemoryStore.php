<?php
namespace MJ\LayeredCache;

interface MemoryStore {
    public function get(string $key): ?string;
    public function put(string $key, string $data, int $seconds): bool;
    public function delete(string $key): bool;
}
