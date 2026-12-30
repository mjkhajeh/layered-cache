<?php
namespace MJ\LayeredCache\WordPress\Models;

use MJ\LayeredCache\Cache as Storage;
use MJ\WPORM\Blueprint;
use MJ\WPORM\DB;
use MJ\WPORM\Model;
use MJ\WPORM\SchemaBuilder;

abstract class CacheModel extends Model {
	private const INDEXES = [
		'lc_expire' => [ 'expire' ],
		'lc_type_expire' => [ 'type', 'expire' ],
		'lc_type_object_expire' => [ 'type', 'object_id', 'expire' ],
		'lc_object_expire' => [ 'object_id', 'expire' ],
	];
	protected $fillable = ['id', 'code', 'type', 'object_id', 'val', 'expire'];
	protected $guarded = ['id'];
	protected $timestamps = false;
	protected $casts = [
		'expire'	=> 'datetime',
	];

	public function up( Blueprint $table ) {
		$table->id();
		$table->string( 'code', 65 );
		$table->unique( [ 'code' ], 'lc_unique_code' );
		$table->string( 'type' );
		$table->integer( 'object_id' );
		$table->longText( 'val' );
		$table->datetime( 'expire' );
		foreach ( self::INDEXES as $name => $columns ) $table->index( $columns, $name );
	}

	/** Upgrade the original BIGINT schema once per table, before allowing string keys. */
	public function ensureKeySchema( Storage $store ): void {
		static $checked = [];
		$table = $this->getTable();
		if ( isset( $checked[$table] ) ) return;
		$ready = $store->synchronized( static fn() => self::upgradeKeySchema( $table ) );
		if ( !$ready ) throw new \RuntimeException( 'Cannot initialize cache schema for ' . $table );
		$checked[$table] = true;
	}

	private static function upgradeKeySchema( string $table ): bool {
		$schema = new SchemaBuilder();
		$code = array_column( $schema->getColumns( $table ), null, 'name' )['code'] ?? null;
		if ( !$code ) return false;
		$legacy = $code['type_name'] === 'bigint';
		if ( !$legacy && $code['type'] !== 'varchar(65)' ) return false;

		$indexes = $schema->getIndexes( $table );
		if ( !$indexes ) return false;
		$missing = self::INDEXES;
		$drop = [];
		$unique = false;
		foreach ( $indexes as $index ) {
			$name = $index['name'];
			if ( isset( self::INDEXES[$name] ) ) {
				if ( $index['columns'] === self::INDEXES[$name] ) unset( $missing[$name] );
				else $drop[] = $name;
			} elseif ( $index['unique'] && $index['columns'] === [ 'code' ] ) {
				$unique = true;
			} elseif ( $name === 'lc_unique_code' ) {
				$drop[] = $name;
			}
		}

		if ( !$unique ) {
			// Materialize the highest ID per code so MySQL can delete from the same table.
			$latest = DB::table( $table )->select( 'MAX(id) AS keep_id' )->groupBy( 'code' );
			$ids = DB::table( $latest, 'latest' )->select( 'keep_id' );
			if ( DB::table( $table )->whereNotInSub( 'id', $ids )->delete() === false ) return false;
		}

		CacheBlueprint::dropIndexesFrom( $schema, $table, $drop );
		$schema->table( $table, static function ( Blueprint $blueprint ) use ( $legacy, $unique, $missing ) {
			if ( $legacy ) $blueprint->string( 'code', 65 )->change();
			if ( !$unique ) $blueprint->unique( [ 'code' ], 'lc_unique_code' );
			foreach ( $missing as $name => $columns ) $blueprint->index( $columns, $name );
		} );
		return true;
	}

	private function active() {
		return $this->newQuery()->where( 'expire', '>', date( 'Y-m-d H:i:s' ) );
	}

	/** Keep the indexed predicate, then enforce the same byte comparison as PHP. */
	public function filterTypes( $query, array $types ): void {
		$query->whereIn( 'type', $types )->whereIn( 'CONVERT(`type`, BINARY)', $types );
	}

	public function first_by_code( $code, $object_id = null, $type = '' ) {
		$query = $this->active()->where('code', $code);
		if ( $type !== '' && $type !== null ) $this->filterTypes( $query, [ $type ] );
		if ($object_id !== null) {
			$query = $query->where('object_id', $object_id);
		}
		return $query->first();
	}

	public function get_by_type( $type, $object_id = null ) {
		$query = $this->active();
		$this->filterTypes( $query, [ $type ] );
		if ($object_id !== null) {
			$query = $query->where('object_id', $object_id);
		}
		return $query->get();
	}

	public function get_by_object_id( $object_id ) {
		$query = $this->active()->where('object_id', $object_id);
		return $query->get();
	}

	/** Query-builder upserts skip model events. Apply the section's normal sanitizer once. */
	public function persistenceRow( array $data, int $expires ): array {
		$row = clone $this;
		$row->code = $data['code'];
		$row->type = $data['type'];
		$row->object_id = $data['object_id'];
		$row->val = $data['value'];
		$row->sanitize_update();
		return [
			'code' => $row->code, 'type' => $row->type, 'object_id' => $row->object_id,
			'val' => $row->val, 'expire' => date( 'Y-m-d H:i:s', $expires ),
		];
	}

	public function sanitize_update() {
		$this->code = (string) $this->code;
		$this->type = (string) $this->type;
		$this->object_id = (int) $this->object_id;
		$this->val = json_encode( $this->val, JSON_THROW_ON_ERROR );
	}

	public function retrieved() {
		if ( is_string( $this->val ) ) {
			$value = json_decode( $this->val, true );
			if ( json_last_error() === JSON_ERROR_NONE ) $this->val = $value;
		}
	}

	public function creating() {
		$this->sanitize_update();
	}

	public function updating() {
		$this->sanitize_update();
	}
}
