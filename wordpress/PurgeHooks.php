<?php
namespace MJ\LayeredCache\WordPress;

/** @internal Translates page cache notifications into section invalidations. */
final class PurgeHooks {
	private const SITE = [
		'litespeed_purged_all', 'litespeed_purged_all_lscache',
		'after_rocket_clean_domain', 'rocket_after_clean_domain', 'after_rocket_clean_cache_dir',
		'w3tc_flush_all', 'w3tc_flush_posts', 'wp_cache_cleared', 'wpfc_delete_cache',
		'cache_enabler_site_cache_cleared', 'cache_enabler_complete_cache_cleared',
	];
	private const POST = [ 'litespeed_purged_post', 'after_rocket_clean_post', 'w3tc_flush_post' ];
	private const URL = [
		'litespeed_purged_link', 'litespeed_purged_frontpage',
		'after_rocket_clean_files', 'after_rocket_clean_home',
		'w3tc_flush_url', 'cache_enabler_page_cache_cleared',
	];

	private array $sections = [];
	private bool $purging = false;

	public function __construct( private Manager $manager ) {}

	public function register( array $sections, array $additionalHooks ): void {
		if ( !$sections ) return;
		foreach ( $additionalHooks as $hook ) {
			if ( !is_string( $hook ) || trim( $hook ) === '' || $hook === 'all' ) {
				throw new \InvalidArgumentException( 'Expected a site-wide cache purge action.' );
			}
		}
		foreach ( array_merge( self::SITE, self::POST, self::URL, $additionalHooks ) as $hook ) {
			foreach ( $sections as $name ) $this->sections[$hook][$name] = true;
			// Reuse the same callback on repeated registrations. W3TC purges pages at priority 1100.
			add_action( $hook, [ $this, 'purge' ], PHP_INT_MAX, 2 );
		}
	}

	public function purge( $value = null, $context = null ): void {
		$hook = current_action();
		if ( $this->purging || !isset( $this->sections[$hook] ) ) return;
		// LiteSpeed's purge-all action sends intermediate LSCache notices before purged_all.
		if ( $hook === 'litespeed_purged_all_lscache' && doing_action( 'litespeed_purge_all' ) ) return;
		// Since 3.15.5 WP Rocket sends one final notification after looping over domains.
		if ( $hook === 'after_rocket_clean_domain' && defined( 'WP_ROCKET_VERSION' )
			&& version_compare( WP_ROCKET_VERSION, '3.15.5', '>=' ) ) return;

		$this->purging = true;
		try {
			$filters = $this->filters( $hook, $value, $context );
			if ( $filters === [] ) return;
			foreach ( $this->sections[$hook] as $name => $_ ) {
				$cache = $this->manager->section( $name );
				if ( $filters === null ) $cache->delete_all();
				else $cache->delete_by( $filters );
			}
		} finally {
			$this->purging = false;
		}
	}

	/** Only a site-wide event may return null. Empty filters mean no matching target. */
	private function filters( string $hook, $value, $context ): ?array {
		if ( in_array( $hook, self::POST, true ) ) {
			$id = $this->postId( is_object( $value ) ? ( $value->ID ?? null ) : $value );
			return $id ? [ 'object_id' => $id ] : [];
		}
		if ( !in_array( $hook, self::URL, true ) ) return null;

		$id = $hook === 'cache_enabler_page_cache_cleared' ? $this->postId( $context ) : 0;
		$filters = $id ? [ 'object_id' => [ $id ] ] : [];
		// Home purges provide no public URL. WP Rocket passes the language as its second argument.
		if ( $hook === 'litespeed_purged_frontpage' || $hook === 'after_rocket_clean_home' ) {
			$home = $hook === 'after_rocket_clean_home' && function_exists( 'get_rocket_i18n_home_url' )
				? get_rocket_i18n_home_url( $context ?? '' ) : home_url();
			$filters['code'][] = untrailingslashit( $home );
			$value = trailingslashit( $home );
		}
		// Batch WP Rocket's URL list into one deletion per section.
		foreach ( is_array( $value ) ? $value : [ $value ] as $url ) {
			if ( !is_string( $url ) || !preg_match( '~^(?:https?://|/)~i', $url ) ) continue;
			$filters['code'][] = $url;
			if ( !$id && isset( $GLOBALS['wp_rewrite'] ) ) {
				$postId = url_to_postid( $url );
				if ( $postId > 0 ) $filters['object_id'][] = $postId;
			}
		}
		return $filters;
	}

	private function postId( $value ): int {
		if ( !is_int( $value ) && !is_string( $value ) ) return 0;
		return (int) filter_var( $value, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
	}
}
