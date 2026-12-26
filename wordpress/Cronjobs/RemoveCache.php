<?php
namespace MJ\LayeredCache\WordPress\Cronjobs;

use MJ\LayeredCache\WordPress\Manager;

final class RemoveCache {
	public static function register( Manager $manager, string $hook, string $schedule = 'hourly' ): bool {
		add_action( $hook, [ $manager, 'delete_expired_caches' ] );
		return wp_next_scheduled( $hook ) !== false || wp_schedule_event( time(), $schedule, $hook );
	}
}
