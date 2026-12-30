<?php
namespace MJ\LayeredCache\WordPress;

final class Manager {
	private ?PurgeHooks $purgeHooks = null;

	/** @param array<string, callable(): Cache> $factories */
	public function __construct( private array $factories ) {}

	public function sections(): array {
		return array_keys( $this->factories );
	}

	private function checkSection( string $name ): void {
		if ( !isset( $this->factories[$name] ) ) {
			throw new \InvalidArgumentException( 'Unknown cache section: ' . $name );
		}
	}

	public function section( string $name ): Cache {
		$this->checkSection( $name );
		return $this->factories[$name]();
	}

	public function sync_all_sections(): bool {
		$success = true;
		foreach ( $this->sections() as $name ) {
			if ( !$this->section( $name )->sync_all() ) $success = false;
		}
		return $success;
	}

	public function delete_expired_caches(): void {
		foreach ( $this->sections() as $name ) $this->section( $name )->delete_by( [ 'expired' => true ] );
	}

	/**
	 * Follow page cache purges on this site. Register on every request.
	 * @param string[]|null $sections Section names, or null for all sections.
	 * @param string[] $additionalHooks Other site-wide cache purge actions.
	 */
	public function registerPurgeHooks( ?array $sections = null, array $additionalHooks = [] ): void {
		$sections ??= $this->sections();
		foreach ( $sections as $name ) $this->checkSection( $name );
		$this->purgeHooks ??= new PurgeHooks( $this );
		$this->purgeHooks->register( $sections, $additionalHooks );
	}

	/** Optional dashboard sync. Register before admin_enqueue_scripts and AJAX dispatch. */
	public function registerAdminSync( string $id, string $scriptUrl, string $capability = 'manage_options' ): void {
		if ( !preg_match( '/^[a-z0-9_-]+$/D', $id ) ) {
			throw new \InvalidArgumentException( 'Expected a unique lowercase cache ID.' );
		}
		$action = 'mj_layered_cache_sync_' . $id;
		add_action( 'wp_ajax_' . $action, function () use ( $action, $capability ) {
			check_ajax_referer( $action, 'nonce' );
			if ( !current_user_can( $capability ) ) wp_send_json_error( null, 403 );
			if ( !$this->sync_all_sections() ) wp_send_json_error( null, 500 );
			wp_send_json_success();
		} );
		add_action( 'admin_enqueue_scripts', static function () use ( $action, $scriptUrl, $capability ) {
			if ( !current_user_can( $capability ) ) return;
			$handle = 'mj-layered-cache-sync';
			wp_enqueue_script( $handle, $scriptUrl, [], '1.0.0', true );
			$config = [
				'url' => admin_url( 'admin-ajax.php' ),
				'action' => $action,
				'nonce' => wp_create_nonce( $action ),
			];
			wp_add_inline_script( $handle, 'window.mjLayeredCacheQueue = window.mjLayeredCacheQueue || [];'
				. 'window.mjLayeredCacheQueue.push(' . wp_json_encode( $config, JSON_HEX_TAG ) . ');', 'before' );
		} );
	}
}
