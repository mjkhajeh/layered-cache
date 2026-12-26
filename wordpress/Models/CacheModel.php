<?php
namespace MJ\LayeredCache\WordPress\Models;

use MJ\LayeredCache\Cache as Storage;
use MJ\WPORM\Model;
use MJ\WPORM\Blueprint;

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
		global $wpdb;
		static $checked = [];
		$table = $this->getTable();
		if ( isset( $checked[$table] ) ) return;
		$quoted = '`' . str_replace( '`', '``', $table ) . '`';
		$ready = $store->synchronized( static function () use ( $wpdb, $quoted ) {
			$column = $wpdb->get_row( "SHOW COLUMNS FROM $quoted LIKE 'code'" );
			if ( !$column ) return false;
			$changes = [];
			if ( preg_match( '/^bigint\b/i', $column->Type ) ) {
				$changes[] = 'MODIFY code VARCHAR(65) NOT NULL';
			} elseif ( strtolower( $column->Type ) !== 'varchar(65)' ) return false;
			$indexes = [];
			$definitions = $wpdb->get_results( "SHOW INDEX FROM $quoted" );
			if ( $wpdb->last_error || !$definitions ) return false;
			foreach ( $definitions as $index ) {
				$indexes[$index->Key_name][(int) $index->Seq_in_index] = $index->Column_name;
			}
			if ( $column->Key !== 'UNI' ) {
				// Earlier schemas allowed multiple rows per code. Keep the newest row.
				if ( $wpdb->query( "DELETE older FROM $quoted older INNER JOIN
					(SELECT code, MAX(id) AS keep_id FROM $quoted GROUP BY code HAVING COUNT(*) > 1) duplicates
					ON older.code = duplicates.code AND older.id <> duplicates.keep_id" ) === false ) return false;
				$changes[] = 'ADD UNIQUE KEY lc_unique_code (code)';
			}
			foreach ( self::INDEXES as $name => $columns ) {
				if ( isset( $indexes[$name] ) ) {
					ksort( $indexes[$name] );
					if ( array_values( $indexes[$name] ) === $columns ) continue;
					$changes[] = "DROP INDEX `$name`";
				}
				$changes[] = "ADD KEY $name (`" . implode( '`,`', $columns ) . '`)';
			}
			return !$changes || $wpdb->query( "ALTER TABLE $quoted " . implode( ', ', $changes ) ) !== false;
		} );
		if ( !$ready ) throw new \RuntimeException( 'Cannot initialize cache schema for ' . $table );
		$checked[$table] = true;
	}

	private function active() {
		return $this->newQuery()->where( 'expire', '>', date( 'Y-m-d H:i:s' ) );
	}

	/** Keep the indexed predicate, then enforce the same byte comparison as PHP. */
	public function filterTypes( $query, array $types ): void {
		$slots = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$query->whereIn( 'type', $types )->whereRaw( "CAST(`type` AS BINARY) IN ($slots)", $types );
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
