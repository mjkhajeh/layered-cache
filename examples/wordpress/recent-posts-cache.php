<?php
/**
 * Plugin Name: Recent Posts Cache Example
 * Description: Use [cached_recent_posts] to display five recent public posts.
 * Requires PHP: 8.0
 */
namespace Example\RecentPosts;

use MJ\LayeredCache\Cache as Storage;
use MJ\LayeredCache\WordPress\Cache;
use MJ\LayeredCache\WordPress\Cronjobs\RemoveCache;
use MJ\LayeredCache\WordPress\Cronjobs\SyncCache;
use MJ\LayeredCache\WordPress\Manager;
use MJ\LayeredCache\WordPress\Models\CacheModel;

defined('ABSPATH') || exit;
require_once __DIR__ . '/vendor/autoload.php';

final class PostListRow extends CacheModel {
    protected $table = 'example_recent_posts_cache';
}

const SYNC = 'example_recent_posts_sync';
const CLEANUP = 'example_recent_posts_cleanup';
const KEY = 'latest-public-posts';

$manager = new Manager([
    'posts' => static fn() => new Cache(
        new Storage(EXAMPLE_CACHE_DIR . '/' . get_current_blog_id() . '/posts'),
        new PostListRow(),
        120 // minutes
    ),
]);
$manager->registerPurgeHooks();

add_action('init', static function () use ($manager) {
    SyncCache::register($manager, SYNC, 'hourly');
    RemoveCache::register($manager, CLEANUP, 'daily');
});

register_deactivation_hook(__FILE__, static function () {
    wp_clear_scheduled_hook(SYNC);
    wp_clear_scheduled_hook(CLEANUP);
});

add_action('clean_post_cache', static function ($id, $post) use ($manager) {
    if ($post->post_type === 'post') {
        $manager->section('posts')->delete_by(['code' => KEY]);
    }
}, 10, 2);

add_shortcode('cached_recent_posts', static function () use ($manager) {
    $cache = $manager->section('posts');
    $ids = $cache->get(KEY);
    if (!is_array($ids)) {
        $ids = get_posts([
            'post_type' => 'post', 'post_status' => 'publish',
            'numberposts' => 5, 'fields' => 'ids', 'has_password' => false,
        ]);
        $cache->fill(['code' => KEY, 'type' => 'lists', 'value' => $ids]);
        $cache->update();
    }

    $items = '';
    foreach ($ids as $id) {
        $post = get_post($id);
        if (!$post || $post->post_status !== 'publish' || $post->post_password !== '') continue;
        $items .= sprintf('<li><a href="%s">%s</a></li>',
            esc_url(get_permalink($post)), esc_html(get_the_title($post)));
    }
    return $items === '' ? '' : '<ul>' . $items . '</ul>';
});
