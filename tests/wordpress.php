<?php
use MJ\LayeredCache\Cache as Storage;
use MJ\LayeredCache\WordPress\Cache;
use MJ\LayeredCache\WordPress\Manager;
use MJ\LayeredCache\WordPress\Models\CacheModel;

if (PHP_SAPI !== 'cli') exit;
$loader = getenv('WP_LOAD_PATH');
if (!$loader || !is_file($loader)) throw new RuntimeException('Set WP_LOAD_PATH to a test WordPress wp-load.php');
require $loader;
require dirname(__DIR__) . '/vendor/autoload.php';

final class InvalidationTestRow extends CacheModel {
    public $onPrepared;

    public function persistenceRow(array $data, int $expires): array {
        $row = parent::persistenceRow($data, $expires);
        if ($this->onPrepared) {
            $callback = $this->onPrepared;
            $this->onPrepared = null;
            $callback();
        }
        return $row;
    }

    public function __construct(array $attributes = []) {
        $this->table = TEST_CACHE_TABLE;
        parent::__construct($attributes);
    }
}

final class LegacyKeyTestRow extends CacheModel {
    public function __construct(array $attributes = []) {
        $this->table = TEST_CACHE_TABLE . '_legacy';
        parent::__construct($attributes);
    }
}

function verifyCache(bool $passed, string $case): void {
    if (!$passed) throw new RuntimeException($case);
}

$suffix = bin2hex(random_bytes(10));
define('TEST_CACHE_TABLE', 'lc_test_' . $suffix);
$dir = sys_get_temp_dir() . '/lc-' . $suffix;
$storage = new Storage($dir);
$model = new InvalidationTestRow();
$table = $model->getTable();
$legacyTable = $wpdb->prefix . TEST_CACHE_TABLE . '_legacy';
try {
    $indexes = ['lc_expire', 'lc_type_expire', 'lc_type_object_expire', 'lc_object_expire'];
    $checkIndexes = static function ($name) use ($wpdb, $indexes) {
        verifyCache(!array_diff($indexes, $wpdb->get_col("SHOW INDEX FROM `$name`", 2)), 'indexes on ' . $name);
        verifyCache($wpdb->get_col("SHOW INDEX FROM `$name` WHERE Key_name = 'lc_type_expire'", 4) === ['type', 'expire'], 'type lookup index order');
    };
    $checkIndexes($table);
    $drop = 'DROP INDEX ' . implode(', DROP INDEX ', $indexes);
    verifyCache($wpdb->query("ALTER TABLE `$table` $drop, ADD INDEX lc_type_expire (expire, type)") !== false, 'simulate partial migration');
    $cache = new Cache($storage, $model);
    $checkIndexes($table);
    $keys = ['001', '1', '1.0', '1e0', '0', '00', 'Case', 'case', 'case ', 'a/b',
        '123456789012345678901234567890', '123456789012345678901234567891',
        ['id' => 1], '{"id":1}', ['id' => '1'], 'پزشک', '۱۲', '12'];
    $keys[] = $cache->hash_code('case'); // A literal key resembling a digest remains distinct.
    foreach ($keys as $index => $key) {
        $cache->fill(['code' => $key, 'value' => $index]);
        verifyCache($cache->update(), 'key write');
    }
    foreach ($keys as $index => $key) {
        verifyCache($cache->get($key) === $index && $cache->code === $key, 'file key ' . $index);
    }
    verifyCache($cache->sync_all(), 'sync distinct keys');
    foreach ($keys as $index => $key) {
        verifyCache($cache->get($key) === $index, 'database key ' . $index);
    }
    verifyCache($cache->get(0) === 4 && $cache->get(1) === 1, 'integer aliases');
    verifyCache($cache->delete_by(['code' => ['001', '0']]), 'delete selected keys');
    verifyCache($cache->get('001') === '' && $cache->get(0) === '' && $cache->get(1) === 1, 'isolated delete');
    verifyCache($cache->delete_all(), 'clear key tests');

    verifyCache($wpdb->query("CREATE TABLE `$legacyTable` LIKE `{$model->getTable()}`") !== false, 'copy schema');
    verifyCache($wpdb->query("ALTER TABLE `$legacyTable` $drop, DROP INDEX lc_unique_code, MODIFY code BIGINT NOT NULL") !== false, 'legacy schema');
    foreach (['old', 'latest'] as $value) {
        $wpdb->insert($legacyTable, ['code' => 17, 'type' => 'legacy', 'object_id' => 0,
            'val' => json_encode($value), 'expire' => date('Y-m-d H:i:s', time() + 600)]);
    }
    $legacy = new Cache($storage, new LegacyKeyTestRow());
    $checkIndexes($legacyTable);
    verifyCache($legacy->get(17) === 'latest' && $legacy->get('017') === '', 'legacy numeric key');
    verifyCache((int) $wpdb->get_var("SELECT COUNT(*) FROM `$legacyTable`") === 1, 'deduplicate');
    verifyCache($wpdb->get_row("SHOW COLUMNS FROM `$legacyTable` LIKE 'code'")->Key === 'UNI', 'unique index');
    echo "WordPress key and migration tests passed\n";
    foreach ([false, true] as $database) {
        foreach (['List', 'list', 'list ', '0'] as $type) {
            $cache->fill(['code' => $type, 'object_id' => 0, 'type' => $type, 'value' => $type]);
            verifyCache($cache->update($database), 'seed exact types');
        }
        verifyCache($cache->get('List', 'list') === '' && $cache->get('List', '0') === '', 'exact type lookup');
        verifyCache(!$cache->delete_by(['object_id' => 'invalid']), 'invalid ID cannot match zero');
        verifyCache(!$cache->delete_by(['condition' => 'AND', 'type' => 'list', 'object_id' => null]), 'null AND');
        verifyCache($cache->delete_by(['type' => ['list', '0']]), 'exact type deletion');
        verifyCache($cache->get('List') === 'List' && $cache->get('list ') === 'list ', 'similar types retained');
        verifyCache($cache->get('list') === '' && $cache->get('0') === '', 'matching types removed');
        verifyCache($cache->delete_all(), 'clear type fixtures');
        foreach (['base' => 0, 'other' => 42] as $key => $id) {
            $cache->fill(['code' => $key, 'object_id' => $id, 'type' => 'group', 'value' => $key]);
            verifyCache($cache->update($database), 'seed');
        }
        verifyCache(!$cache->delete_by([]), 'empty filters');
        verifyCache($cache->get('other', 'group', 0) === '', 'explicit zero lookup');
        verifyCache($cache->delete() && $cache->get('other') === 'other', 'explicit zero instance delete');
        verifyCache(!$cache->delete_by(['type' => 'group', 'object_id' => [], 'condition' => 'AND']), 'empty AND');
        verifyCache($cache->delete_by(['type' => 'group', 'object_id' => '0', 'condition' => 'AND']), 'filter');
        verifyCache($cache->get('base') === '' && $cache->get('other') === 'other', 'zero filter');
        verifyCache($cache->delete_by(['type' => 'absent', 'object_id' => [42]]), 'OR');
        verifyCache($cache->get('other') === '', 'OR invalidation');
    }
    foreach ([0, -1] as $minutes) {
        $cache->fill(['code' => 'replace', 'value' => 'old']);
        verifyCache($cache->update(true), 'persist');
        $expired = new Cache($storage, $model, $minutes);
        $expired->fill(['code' => 'replace', 'value' => 'new']);
        verifyCache($expired->update() && $cache->get('replace') === '', 'nonpositive lifetime');
    }
    $cache->fill(['code' => 'replace', 'value' => 'old']);
    verifyCache($cache->update(true), 'persist original');
    $cache->value = 'pending';
    $rejectDelete = static fn($sql) => str_starts_with($sql, 'DELETE') && str_contains($sql, $table) ? '' : $sql;
    add_filter('query', $rejectDelete);
    try {
        verifyCache(!$cache->update(), 'failed invalidation reported');
    } finally {
        remove_filter('query', $rejectDelete);
    }
    verifyCache($storage->get($cache->hash_code('replace')) === null, 'no publication before invalidation');
    verifyCache($cache->update() && $cache->delete_file() && $cache->get('replace') === '', 'no stale fallback');
    $cache->value = 'new';
    verifyCache($cache->update() && $cache->sync_all() && $cache->get('replace') === 'new', 'sync');
    verifyCache($cache->delete_by(['code' => 'replace']) && $cache->get('replace') === '', 'exact delete');
    echo "WordPress invalidation tests passed\n";

    $worker = new Cache(new Storage($dir), new InvalidationTestRow());
    $cache->fill(['code' => 'race', 'type' => 'first', 'value' => 'old']);
    verifyCache($cache->update() && $worker->get('race') === 'old', 'worker snapshot');
    $cache->fill(['type' => 'second', 'value' => 'new']);
    verifyCache($cache->update() && $worker->sync(), 'skip superseded revision');
    verifyCache($cache->get('race') === 'new' && !$model->first_by_code($cache->hash_code('race')), 'replacement retained');
    $worker->set_data_from_file('race');
    verifyCache($cache->delete_by(['code' => 'race']) && $worker->sync(), 'skip invalidated snapshot');
    verifyCache($cache->get('race') === '', 'deleted snapshot not restored');
    $cache->value = 'queued';
    verifyCache($cache->update(), 'queue race');
    $model->onPrepared = static function () use ($worker) {
        verifyCache($worker->delete_file('race'), 'delete between enumeration and lock');
    };
    verifyCache($cache->sync_all() && $cache->get('race') === '', 'batch rechecks revisions');
    $key = $cache->hash_code('canonical');
    $metadata = $storage->setWithRevision($key, ['code' => '99', 'type' => 'group', 'object_id' => 0, 'value' => 'canonical'], 600);
    verifyCache($metadata && $cache->sync_all(), 'sync by storage identity');
    verifyCache($cache->get('canonical') === 'canonical' && $cache->get(99) === '', 'payload cannot redirect a key');
    $short = new Cache($storage, $model, 5);
    $short->fill(['code' => 'deadline', 'value' => 'short']);
    verifyCache($short->update() && $worker->get('deadline') === 'short', 'load short lifetime');
    $deadline = $storage->getEntry($cache->hash_code('deadline'))['expires'];
    verifyCache($worker->sync(), 'sync with different worker lifetime');
    $saved = $wpdb->get_var($wpdb->prepare("SELECT expire FROM `$table` WHERE code = %s", $cache->hash_code('deadline')));
    verifyCache($saved === date('Y-m-d H:i:s', $deadline), 'preserve original deadline');
    $cold = new Cache($storage, $model, 60, false);
    $key = $cache->hash_code('deadline');
    verifyCache($cold->get('deadline') === 'short' && !$storage->getEntry($key), 'warming opt-out');
    $memory = new class implements MJ\LayeredCache\MemoryStore {
        public array $items = [];
        public function get(string $key): ?string { return $this->items[$key] ?? null; }
        public function put(string $key, string $data, int $seconds): bool {
            $this->items[$key] = $data;
            return true;
        }
        public function delete(string $key): bool { unset($this->items[$key]); return true; }
    };
    $reader = new Cache(new Storage($dir, $memory), $model);
    verifyCache($reader->get('deadline', 'wrong') === '' && !$memory->items, 'filter miss stays cold');
    verifyCache($reader->get('deadline') === 'short' && count($memory->items) === 1, 'database hit warms memory');
    verifyCache($storage->getEntry($key)['expires'] === $deadline, 'warm file retains deadline');
    $before = $wpdb->num_queries;
    verifyCache($reader->get('deadline') === 'short' && $worker->get('deadline') === 'short', 'warm memory and file');
    verifyCache($reader->sync() && $reader->sync_all(), 'skip clean copies');
    verifyCache($wpdb->num_queries === $before, 'no queries for warm reads or clean sync');
    verifyCache($reader->delete_by(['code' => 'deadline']) && !$memory->items, 'invalidate warmed layers');
    verifyCache($worker->sync() && $worker->get('deadline') === '', 'stale warm copy cannot restore row');
    verifyCache($cache->delete_all(), 'clear sync fixtures');
    echo "WordPress synchronization tests passed\n";

    $values = [false, 0, null, 'false', ['nested' => true]];
    foreach (range(1, 205) as $id) {
        $cache->fill(['code' => $id, 'type' => 'batch', 'object_id' => $id, 'value' => $values[$id % 5]]);
        verifyCache($cache->update(), 'queue batch');
    }
    $before = $wpdb->num_queries;
    verifyCache($cache->sync_all(), 'batch sync');
    verifyCache($wpdb->num_queries - $before === 3, '205 entries in three queries');
    verifyCache((int) $wpdb->get_var("SELECT COUNT(*) FROM `$table`") === 205, 'all rows synced');
    foreach (range(1, 5) as $id) verifyCache($cache->get($id) === $values[$id % 5], 'JSON type');
    $cache->value = 'replaced';
    verifyCache($cache->sync() && $cache->get(5) === 'replaced', 'duplicate-key update');
    $wpdb->query("UPDATE `$table` SET expire='2000-01-01' WHERE object_id <= 201");
    $before = $wpdb->num_queries;
    verifyCache($cache->delete_by(['expired' => true]), 'expired cleanup');
    verifyCache($wpdb->num_queries - $before === 3, 'bounded cleanup');
    verifyCache((int) $wpdb->get_var("SELECT COUNT(*) FROM `$table`") === 4, 'live rows retained');
    verifyCache($cache->delete_by(['condition' => 'AND', 'object_id' => range(1, 203), 'type' => 'batch']), 'chunked AND');
    verifyCache($cache->get(203) === '' && $cache->get(204) === $values[4], 'chunk boundaries');
    verifyCache($cache->delete_by(['code' => range(1, 205)]), 'chunked codes');
    verifyCache((int) $wpdb->get_var("SELECT COUNT(*) FROM `$table`") === 0, 'all chunks deleted');
    $cache->fill(['code' => 'retry', 'value' => 'pending']);
    verifyCache($cache->update(), 'queue retry');
    $fail = static fn($sql) => str_starts_with($sql, "INSERT INTO `$table`") ? '' : $sql;
    add_filter('query', $fail);
    try {
        $manager = new Manager(['test' => static fn() => $cache]);
        verifyCache(!$manager->sync_all_sections(), 'manager reports failed write');
    } finally {
        remove_filter('query', $fail);
    }
    verifyCache($cache->get('retry') === 'pending' && $cache->sync_all() && $cache->get('retry') === 'pending', 'retry retained file');
    echo "WordPress scalability tests passed\n";

    verifyCache($cache->delete_all(), 'clear batch fixtures');
    $unrelated = new Cache(new Storage($dir . '-other'), new LegacyKeyTestRow());
    $opened = 0;
    $manager = new Manager([
        'posts' => static function () use ($reader, &$opened) {
            if (++$opened === 1) do_action('wp_cache_cleared'); // Nested purge must not widen a post purge.
            return $reader;
        },
        'unrelated' => static fn() => $unrelated,
    ]);
    $seed = static function ($code, $id, $persist = false) use ($reader) {
        $reader->fill(['code' => $code, 'object_id' => $id, 'type' => 'page', 'value' => 'cached']);
        verifyCache($reader->update($persist) && $reader->get($code) === 'cached', 'seed purge fixture');
    };
    $seed('list', 0);
    $seed('other', 41, true);
    $manager->registerPurgeHooks([]);
    do_action('litespeed_purged_all');
    $manager->registerPurgeHooks(['posts'], ['example_site_cache_cleared']);
    $manager->registerPurgeHooks(['posts']);
    foreach ([null, 0, -1, false, true, '42abc', [], (object) []] as $invalid) {
        do_action('litespeed_purged_post', $invalid);
    }
    do_action('after_rocket_clean_files', []);
    do_action('litespeed_purged_all_cssjs');
    verifyCache(!$opened && count($memory->items) === 2, 'registration is lazy; unrelated or invalid events ignored');
    foreach (['litespeed_purged_post' => 42, 'after_rocket_clean_post' => new WP_Post((object) ['ID' => 42]),
        'w3tc_flush_post' => '42'] as $hook => $post) {
        $seed('pending', 42);
        $seed('saved', 42, true);
        verifyCache($worker->get('pending') === 'cached', 'snapshot before purge');
        $before = $opened;
        do_action($hook, $post, [], 'en');
        verifyCache($opened === $before + 1 && count($memory->items) === 2, $hook . ' runs once and clears matching memory');
        verifyCache($worker->sync() && $reader->get('pending') === '' && $reader->get('saved') === '', $hook . ' clears files and rows');
        verifyCache($reader->get('list') === 'cached' && $reader->get('other') === 'cached', $hook . ' preserves other IDs');
    }
    $archive = home_url('/archive/');
    $seed($archive, 0);
    do_action('after_rocket_clean_files', [$archive, home_url('/?p=41')]);
    verifyCache($reader->get($archive) === '' && $reader->get('other') === '', 'URL batch matches codes and resolved posts');
    $seed('page', 43, true);
    do_action('cache_enabler_page_cache_cleared', $archive, 43);
    verifyCache($reader->get('page') === '' && $reader->get('list') === 'cached', 'use supplied page ID, never zero');
    $seed('/news/', 0);
    do_action('litespeed_purged_link', '/news/');
    verifyCache($reader->get('/news/') === '' && $reader->get('list') === 'cached', 'relative URL purge');
    $seed('page', 42);
    do_action('w3tc_flush_url', home_url('/?page_id=42'), ['extra']);
    verifyCache($reader->get('page') === '' && $reader->get('list') === 'cached', 'W3TC URL purge');
    foreach (['litespeed_purged_frontpage', 'after_rocket_clean_home'] as $hook) {
        $seed(home_url('/'), 0, true);
        do_action($hook);
        verifyCache($reader->get(home_url('/')) === '' && $reader->get('list') === 'cached', $hook . ' only clears home');
    }

    foreach (['litespeed_purged_all', 'litespeed_purged_all_lscache', 'after_rocket_clean_domain',
        'rocket_after_clean_domain', 'after_rocket_clean_cache_dir', 'w3tc_flush_all', 'w3tc_flush_posts', 'wp_cache_cleared',
        'wpfc_delete_cache', 'cache_enabler_site_cache_cleared', 'cache_enabler_complete_cache_cleared',
        'example_site_cache_cleared'] as $hook) {
        $seed('pending', 0);
        $seed('saved', 42, true);
        do_action($hook);
        verifyCache(!$memory->items && !$storage->entries()->valid(), $hook . ' clears memory and files');
        verifyCache((int) $wpdb->get_var("SELECT COUNT(*) FROM `$table`") === 0, $hook . ' clears database');
    }
    verifyCache($unrelated->get(17) === 'latest', 'unregistered section preserved');
    $manager->registerPurgeHooks();
    $seed('refilled', 17);
    $before = $opened;
    $purgeAll = static function () {
        do_action('litespeed_purged_all_lscache');
        do_action('litespeed_purged_all_lscache');
        do_action('litespeed_purged_all');
    };
    add_action('litespeed_purge_all', $purgeAll);
    try {
        do_action('litespeed_purge_all');
    } finally {
        remove_action('litespeed_purge_all', $purgeAll);
    }
    verifyCache($opened === $before + 1 && $reader->get('refilled') === '' && $unrelated->get(17) === '', 'one purge across all sections');
    echo "WordPress page cache purge tests passed\n";
} finally {
    $wpdb->query("DROP TABLE IF EXISTS `$legacyTable`");
    $wpdb->query('DROP TABLE IF EXISTS `' . $model->getTable() . '`');
    foreach ([$dir, $dir . '-other'] as $directory) {
        if (!is_dir($directory)) continue;
        foreach (new DirectoryIterator($directory) as $file) {
            if ($file->isFile()) unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
