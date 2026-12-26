<?php
namespace MJ\LayeredCache\WordPress;

use MJ\LayeredCache\Cache as Storage;
use MJ\LayeredCache\WordPress\Models\CacheModel;

class Cache {
	private const BATCH_SIZE = 100;
	private const BATCH_BYTES = 524288;
	public $code = null;
	public $type = '';
	public $object_id = 0;
	public $value = '';
	public $items = [];
	private bool $objectIdSpecified = false;
	private ?array $pending = null;

	/** Lifetime is in minutes. Use a dedicated storage directory per model. */
	public function __construct(
		protected Storage $store,
		protected CacheModel $model,
		protected int $lifetime = 10080,
		protected bool $warmOnRead = true
	) {
		$this->model->ensureKeySchema( $store );
	}

	public function fill( array $attributes ) {
		foreach ( $attributes as $key => $value ) {
			if ( $key === 'code' ) $this->code = $value;
			if ( $key === 'type' ) $this->type = (string) $value;
			if ( $key === 'object_id' ) {
				$this->objectIdSpecified = $value !== null && $value !== '';
				$this->object_id = (int) $value;
			}
			if ( $key === 'value' || $key === 'items' ) $this->$key = $value;
		}
	}

	/** Convert a caller's key to its storage identity exactly once, at the storage boundary. */
	public function hash_code( $code ): string {
		if ( $code === null || $code === '' ) throw new \InvalidArgumentException( 'A cache code is required.' );
		// Preserve existing integer IDs, including zero, without parsing numeric strings.
		if ( is_int( $code ) || ( is_string( $code ) && preg_match( '/^(?:0|-?[1-9][0-9]{0,18})$/D', $code ) ) ) {
			return (string) $code;
		}
		if ( is_resource( $code ) ) throw new \InvalidArgumentException( 'Resources cannot be cache keys.' );
		return 'k' . hash( 'sha256', serialize( $code ) );
	}

	protected function hasCode(): bool {
		return $this->code !== null && $this->code !== '';
	}

	private function loadEntry( array $entry ): void {
		$data = $entry['value'];
		unset( $entry['value'] );
		if ( !empty( $data['persisted'] ) ) $entry['persisted'] = true;
		$this->pending = isset( $entry['revision'] ) ? $entry : null;
		// The entry contains the storage identity. Keep the caller's original code.
		unset( $data['code'] );
		$this->fill( $data );
	}
	/** Recheck the file under the writer lock before reading and warming a missing key. */
	private function readEntry( string $key ): ?array {
		$entry = $this->store->getEntry( $key );
		if ( $entry ) return $entry;
		$read = function ( bool $warm ) use ( $key, &$entry ) {
			if ( $warm ) {
				$entry = $this->store->getEntry( $key );
				if ( $entry ) return true;
			}
			$row = $this->model->first_by_code( $key, $this->objectFilter(), $this->type );
			if ( !$row ) return true;
			$data = [
				'code' => $key, 'type' => (string) $row->type, 'object_id' => (int) $row->object_id,
				'value' => $row->val, 'persisted' => true,
			];
			// Custom models can hydrate collections or other non-JSON values. Keep their types intact.
			$metadata = null;
			if ( $warm && !is_object( $data['value'] ) && $row->expire instanceof \DateTimeInterface ) {
				try {
					if ( json_decode( json_encode( $data, JSON_THROW_ON_ERROR ), true ) === $data ) {
						$metadata = $this->store->setUntil( $key, $data, $row->expire->getTimestamp() );
					}
				} catch ( \JsonException $e ) {
					// The database hit is still usable when promotion is unavailable.
				}
			}
			$entry = [ 'value' => $data ] + ( $metadata ?? [] );
			return true;
		};
		if ( !$this->warmOnRead || !$this->store->synchronized( fn() => $read( true ) ) ) $read( false );
		return $entry;
	}

	public function set_data_from_file( $code = '' ) {
		$this->pending = null;
		if ( $code !== '' ) $this->code = $code;
		$this->value = '';
		if ( !$this->hasCode() ) return;
		$entry = $this->store->getEntry( $this->hash_code( $this->code ) );
		if ( $entry ) $this->loadEntry( $entry );
	}

	public function get( $code = null, $type = null, $object_id = null ) {
		$this->pending = null;
		if ( $code !== null ) {
			$this->fill( compact( 'code', 'type', 'object_id' ) );
		} else {
			$this->type = (string) ( $type ?? $this->type );
			if ( $object_id !== null ) $this->fill( [ 'object_id' => $object_id ] );
		}
		$this->value = '';
		$this->items = [];
		if ( $this->hasCode() ) {
			$key = $this->hash_code( $this->code );
			$entry = $this->readEntry( $key );
			if ( $entry ) {
				$data = $entry['value'];
				if ( $this->type !== '' && $this->type !== $data['type'] ) return '';
				if ( $this->objectFilter() !== null && $this->objectFilter() !== (int) $data['object_id'] ) return '';
				$this->loadEntry( $entry );
			}
			return $this->value;
		}
		if ( $this->type !== '' ) return $this->items = $this->model->get_by_type( $this->type, $this->objectFilter() );
		if ( $this->objectFilter() !== null ) return $this->items = $this->model->get_by_object_id( $this->object_id );
		return $this->value;
	}

	public function update( bool $save_to_db = false ) {
		if ( !$this->hasCode() ) return false;
		$data = [
			'code' => $this->hash_code( $this->code ), 'type' => (string) $this->type,
			'object_id' => (int) $this->object_id, 'value' => $this->value,
		];
		if ( $this->lifetime <= 0 ) return $this->delete_by( [ 'code' => [ $this->code ] ] );
		return $this->store->synchronized( function () use ( $save_to_db, $data ) {
			if ( $save_to_db ) {
				$row = $this->model->persistenceRow( $data, time() + $this->lifetime * 60 );
				if ( !$this->persist( [ $row ] ) ) return false;
				return $this->store->delete( $data['code'] );
			}
			// Never publish a replacement while an older DB fallback can outlive it.
			if ( $this->model->newQuery()->where( 'code', $data['code'] )->delete() === false ) return false;
			$pending = $this->store->setWithRevision( $data['code'], $data, $this->lifetime * 60 );
			if ( !$pending ) return false;
			$this->pending = $pending;
			return true;
		} );
	}

	private function persist( array $rows ): bool {
		return !$rows || $this->model->newQuery()->upsert( $rows, 'code' ) !== false;
	}

	public function sync() {
		if ( $this->pending && $this->hasCode() && $this->pending['key'] === $this->hash_code( $this->code ) ) {
			$entry = $this->pending;
			if ( !empty( $entry['persisted'] ) ) {
				$copy = $this->store->getEntry( $entry['key'] );
				if ( !$copy || $copy['revision'] !== $entry['revision'] ) return true;
				$data = $copy['value'];
				if ( $data['value'] === $this->value && $data['type'] === $this->type && $data['object_id'] === $this->object_id ) return true;
			}
			$entry['row'] = $this->model->persistenceRow( [
				'code' => $entry['key'], 'type' => $this->type, 'object_id' => $this->object_id, 'value' => $this->value,
			], $entry['expires'] );
			return $this->flushBatch( [ $entry ] );
		}
		return $this->update( true );
	}

	public function sync_all() {
		$success = true;
		$batch = [];
		$bytes = 0;
		foreach ( $this->store->entries() as $entry ) {
			if ( !empty( $entry['value']['persisted'] ) ) continue;
			$entry['value']['code'] = $entry['key'];
			$row = $this->model->persistenceRow( $entry['value'], $entry['expires'] );
			$size = strlen( $row['val'] ) + strlen( $row['type'] ) + 128;
			if ( $batch && ( count( $batch ) >= self::BATCH_SIZE || $bytes + $size > self::BATCH_BYTES ) ) {
				if ( !$this->flushBatch( $batch ) ) $success = false;
				$batch = [];
				$bytes = 0;
			}
			unset( $entry['value'] );
			$batch[] = $entry + [ 'row' => $row ];
			$bytes += $size;
		}
		return ( !$batch || $this->flushBatch( $batch ) ) && $success;
	}

	private function flushBatch( array $batch ): bool {
		return $this->store->synchronized( function () use ( $batch ) {
			$rows = $expired = $current = [];
			foreach ( $batch as $entry ) {
				if ( !$this->store->isCurrent( $entry['key'], $entry['revision'] ) ) continue;
				if ( $entry['expires'] <= time() ) $expired[] = $entry['key'];
				else $rows[] = $entry['row'];
				$current[] = $entry;
			}
			if ( $expired && $this->model->newQuery()->whereIn( 'code', $expired )->delete() === false ) return false;
			if ( !$this->persist( $rows ) ) return false;
			$success = true;
			foreach ( $current as $entry ) {
				if ( !$this->store->delete( $entry['key'], $entry['revision'] ) ) $success = false;
			}
			return $success;
		} );
	}

	public function delete_file( $file = null ) {
		if ( $file === null && !$this->hasCode() ) return false;
		$key = $this->hash_code( $file ?? $this->code );
		return $this->store->synchronized( fn() => $this->store->delete( $key ) );
	}

	private function objectFilter(): ?int {
		return $this->objectIdSpecified || $this->object_id ? (int) $this->object_id : null;
	}

	public function delete() {
		$filters = [ 'condition' => 'AND' ];
		if ( $this->hasCode() ) $filters['code'] = [ $this->code ];
		if ( $this->type !== '' ) $filters['type'] = $this->type;
		if ( $this->objectFilter() !== null ) $filters['object_id'] = $this->object_id;
		return $this->delete_by( $filters );
	}

	public function delete_all() {
		return $this->store->synchronized( function () {
			if ( !$this->deleteRows( [], null ) ) return false;
			$success = true;
			foreach ( $this->store->entries() as $entry ) {
				if ( !$this->store->delete( $entry['key'], $entry['revision'] ) ) $success = false;
			}
			return $success;
		} );
	}

	private function removeCodes( array $codes ): bool {
		if ( !$this->deleteRows( [ 'code' => $codes ], null ) ) return false;
		$success = true;
		foreach ( $codes as $code ) {
			if ( !$this->store->delete( (string) $code ) ) $success = false;
		}
		return $success;
	}

	/** Split each oversized AND operand without dropping the other predicates. */
	private function deleteRows( array $filters, ?int $cutoff ): bool {
		$query = $this->model->newQuery();
		foreach ( $filters as $column => $values ) {
			if ( count( $values ) > self::BATCH_SIZE ) {
				foreach ( array_chunk( $values, self::BATCH_SIZE ) as $chunk ) {
					$filters[$column] = $chunk;
					if ( !$this->deleteRows( $filters, $cutoff ) ) return false;
				}
				return true;
			}
			if ( $column === 'type' ) $this->model->filterTypes( $query, $values );
			else $query->whereIn( $column, $values );
		}
		if ( $cutoff !== null ) $query->where( 'expire', '<=', date( 'Y-m-d H:i:s', $cutoff ) );
		do {
			$count = $query->limit( self::BATCH_SIZE )->delete();
			if ( $count === false ) return false;
		} while ( $count === self::BATCH_SIZE && !isset( $filters['code'] ) );
		return true;
	}

	/** Match the same filters in pending files, memory and persisted rows. */
	public function delete_by( $args = [] ) {
		return $this->store->synchronized( fn() => $this->deleteMatching( $args ) );
	}

	private function deleteMatching( array $args ): bool {
		$condition = strtoupper( $args['condition'] ?? 'OR' );
		if ( !in_array( $condition, [ 'AND', 'OR' ], true ) ) return false;
		$or = $condition === 'OR';
		$filters = [];
		foreach ( [ 'code', 'type', 'object_id' ] as $column ) {
			if ( !array_key_exists( $column, $args ) ) continue;
			$input = is_array( $args[$column] ) ? $args[$column] : [ $args[$column] ];
			$values = array_values( array_filter( $input, static fn( $v ) => $v !== null && $v !== '' && ( $column === 'code' || $v !== false ) ) );
			if ( !$values ) {
				if ( !$or ) return false;
				continue;
			}
			if ( $column === 'code' ) $values = array_map( [ $this, 'hash_code' ], $values );
			if ( $column === 'type' ) $values = array_map( 'strval', $values );
			if ( $column === 'object_id' ) {
				foreach ( $values as $value ) {
					if ( !is_int( $value ) && !( is_string( $value ) && preg_match( '/^-?[0-9]+$/D', $value ) ) ) return false;
				}
				$values = array_map( 'intval', $values );
			}
			$filters[$column] = array_unique( $values );
		}
		$expired = !empty( $args['expired'] );
		if ( !$filters && !$expired ) return false;
		if ( !$expired && array_keys( $filters ) === [ 'code' ] ) return $this->removeCodes( $filters['code'] );
		$now = time();
		if ( $or ) {
			foreach ( $filters as $column => $values ) {
				if ( !$this->deleteRows( [ $column => $values ], null ) ) return false;
			}
			if ( $expired && !$this->deleteRows( [], $now ) ) return false;
		} elseif ( !$this->deleteRows( $filters, $expired ? $now : null ) ) return false;
		$filters = array_map( 'array_flip', $filters );
		$success = true;
		foreach ( $this->store->entries() as $entry ) {
			$matches = [];
			foreach ( $filters as $column => $values ) {
				$value = $column === 'code' ? $entry['key'] : $entry['value'][$column];
				$matches[] = isset( $values[$value] );
			}
			if ( $expired ) $matches[] = $entry['expires'] <= $now;
			$match = $or ? in_array( true, $matches, true ) : !in_array( false, $matches, true );
			if ( $match && !$this->store->delete( $entry['key'], $entry['revision'] ) ) $success = false;
		}
		return $success;
	}
}
