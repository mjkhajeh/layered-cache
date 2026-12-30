<?php
namespace MJ\LayeredCache\WordPress\Models;

use MJ\WPORM\Blueprint;
use MJ\WPORM\Helpers;
use MJ\WPORM\SchemaBuilder;

/** @internal WPORM 4.8 has no dropIndex() command. */
final class CacheBlueprint extends Blueprint {
	/** Run drops separately because Blueprint emits new keys before its commands. */
	public static function dropIndexesFrom( SchemaBuilder $schema, string $table, array $names ): void {
		if ( !$names ) return;
		$schema->table( $table, static function ( Blueprint $blueprint ) use ( $names ) {
			foreach ( $names as $name ) {
				$blueprint->commands[] = 'DROP INDEX ' . Helpers::quoteIdentifier( $name );
			}
		} );
	}
}
