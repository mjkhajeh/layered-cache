<?php

namespace MJ\LayeredCache\WordPress\Cronjobs;

use MJ\LayeredCache\WordPress\Manager;

final class SyncCache {
	public static function register( Manager $manager, string $hook, string $schedule = 'hourly' ): bool {
		add_action( $hook, [ $manager, 'sync_all_sections' ] );
		return wp_next_scheduled( $hook ) !== false || wp_schedule_event( time(), $schedule, $hook );
	}
}
