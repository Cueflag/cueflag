<?php
namespace Cueflag\Tests;

/**
 * Just enough of $wpdb for Progress\Store, over an in-memory wp_cueflag_progress: rows keyed
 * "user|media", stored as $wpdb hands them back (strings, NULL as null). It reads the statements
 * Store makes, records them in $log, and keeps a snapshot for ROLLBACK.
 *
 * Hooks for races: $before_update and $before_insert run before the write they name (another tab
 * writing first); $fail makes a statement fail with an error, by a regex on the statement.
 */
final class FakeProgressDb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public string $engine     = 'InnoDB';
	public bool $suppressed   = false;
	/** @var array<string, array<string, ?string>> */
	public array $rows = array();
	/** @var list<string> every statement, in order */
	public array $log = array();
	/** @var null|callable(FakeProgressDb): void */
	public $before_update = null;
	/** @var null|callable(FakeProgressDb): void */
	public $before_insert = null;
	/** @var null|callable(FakeProgressDb): void */
	public $before_delete = null;
	/** @var array<string, string> regex => error for a statement that matches */
	public array $fail = array();
	/** The connection: a mysqli for tests of mysqli_errno() (redefined through patchwork.json), else null. */
	public mixed $dbh = null;
	/** How often send_reads_to_masters() was called (HyperDB's and LudicrousDB's, not core's). */
	public int $masters = 0;
	/** @var array<string, array<string, ?string>>|null */
	private ?array $snapshot = null;

	public function send_reads_to_masters(): void {
		++$this->masters;
	}

	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return (string) preg_replace_callback(
			'/%[ds]/',
			static function ( $m ) use ( $args, &$i ) {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
			},
			$query
		);
	}

	public function suppress_errors( bool $suppress = true ): bool {
		$was              = $this->suppressed;
		$this->suppressed = $suppress;
		return $was;
	}

	public function get_var( string $q ): ?string {
		if ( $this->failed( $q ) ) {
			return null;
		}
		if ( str_contains( $q, 'DATA_LENGTH' ) ) {
			return '16384';
		}
		if ( str_contains( $q, 'information_schema.TABLES' ) ) {
			return '' === $this->engine ? null : $this->engine;
		}
		throw new \LogicException( 'Unexpected get_var: ' . $q );
	}

	public function get_row( string $q, $output = null ): ?array {
		if ( $this->failed( $q ) ) {
			return null;
		}
		if ( str_starts_with( $q, 'SELECT COUNT(*) AS total' ) ) {
			return array(
				'total'   => (string) count( $this->rows ),
				'members' => (string) count( array_unique( array_column( $this->rows, 'user_id' ) ) ),
				'videos'  => (string) count( array_unique( array_column( $this->rows, 'media_key' ) ) ),
			);
		}
		if ( preg_match( "/^SELECT (?:SUM\\(written_at < '[^']+'\\) AS n\\d(?:, )?)+ FROM wp_cueflag_progress$/", $q ) ) {
			preg_match_all( "/written_at < '([^']+)'\\) AS (n\\d)/", $q, $m, PREG_SET_ORDER );
			$out = array();
			foreach ( $m as [ , $date, $name ] ) {
				$out[ $name ] = $this->rows ? (string) count( array_filter( $this->rows, static fn( $r ) => $r['written_at'] < $date ) ) : null;
			}
			return $out;
		}
		if ( preg_match( '/^SELECT COUNT\(\*\) AS videos, COUNT\(completed_at\) AS finished FROM wp_cueflag_progress WHERE user_id = (\d+)$/', $q, $m ) ) {
			$mine = array_filter( $this->rows, static fn( $r ) => $r['user_id'] === $m[1] );
			return array(
				'videos'   => (string) count( $mine ),
				'finished' => (string) count( array_filter( array_column( $mine, 'completed_at' ) ) ),
			);
		}
		if ( ! preg_match( "/^SELECT \\* FROM wp_cueflag_progress WHERE user_id = (\\d+) AND media_key = '([^']*)'( FOR UPDATE)?$/", $q, $m ) ) {
			throw new \LogicException( 'Unexpected get_row: ' . $q );
		}
		return $this->rows[ $m[1] . '|' . $m[2] ] ?? null;
	}

	public function get_results( string $q, $output = null ): ?array {
		if ( $this->failed( $q ) ) {
			return null;
		}
		if ( preg_match( "/^SELECT \\* FROM wp_cueflag_progress WHERE user_id = (\\d+) AND media_key IN \\(((?:'[^']*',?)+)\\)$/", $q, $m ) ) {
			preg_match_all( "/'([^']*)'/", $m[2], $keys );
			$found = array();
			foreach ( $keys[1] as $key ) {
				if ( isset( $this->rows[ $m[1] . '|' . $key ] ) ) {
					$found[] = $this->rows[ $m[1] . '|' . $key ];
				}
			}
			return $found;
		}
		if ( preg_match( "/^SELECT user_id, media_key FROM wp_cueflag_progress WHERE written_at < '([^']+)' LIMIT (\\d+)$/", $q, $m ) ) {
			return array_slice( array_values( array_filter( $this->rows, static fn( $r ) => $r['written_at'] < $m[1] ) ), 0, (int) $m[2] );
		}
		if ( preg_match( '/^SELECT media_key, position_ds, duration_ds, watched_ds, completed_at, written_at FROM wp_cueflag_progress WHERE user_id = (\d+) ORDER BY written_at DESC, media_key LIMIT (\d+)$/', $q, $m ) ) {
			$mine = array_values( array_filter( $this->rows, static fn( $r ) => $r['user_id'] === $m[1] ) );
			usort( $mine, static fn( $a, $b ) => array( $b['written_at'], $a['media_key'] ) <=> array( $a['written_at'], $b['media_key'] ) );
			return array_slice( $mine, 0, (int) $m[2] );
		}
		if ( preg_match( '/^SELECT media_key, COUNT\(\*\) AS members, .* GROUP BY media_key ORDER BY last_at DESC, media_key LIMIT (\d+) OFFSET (\d+)$/', $q, $m ) ) {
			$videos = array();
			foreach ( $this->rows as $row ) {
				$videos[ $row['media_key'] ][] = $row;
			}
			$out = array();
			foreach ( $videos as $key => $rows ) {
				$shares = array();
				foreach ( $rows as $row ) {
					if ( (int) $row['duration_ds'] > 0 ) {
						$shares[] = min( 1, (int) $row['watched_ds'] / (int) $row['duration_ds'] );
					}
				}
				$out[] = array(
					'media_key' => (string) $key,
					'members'   => (string) count( $rows ),
					'finished'  => (string) count( array_filter( array_column( $rows, 'completed_at' ) ) ),
					'watched'   => $shares ? (string) ( array_sum( $shares ) / count( $shares ) ) : null,
					'last_at'   => max( array_column( $rows, 'written_at' ) ),
				);
			}
			usort( $out, static fn( $a, $b ) => array( $b['last_at'], $a['media_key'] ) <=> array( $a['last_at'], $b['media_key'] ) );
			return array_slice( $out, (int) $m[2], (int) $m[1] );
		}
		if ( ! preg_match( '/^SELECT media_key, position_ds, watched_ds, completed_at FROM wp_cueflag_progress WHERE user_id = (\d+) ORDER BY media_key LIMIT (\d+) OFFSET (\d+)$/', $q, $m ) ) {
			throw new \LogicException( 'Unexpected get_results: ' . $q );
		}
		$mine = array_values( array_filter( $this->rows, static fn( $r ) => $r['user_id'] === $m[1] ) );
		usort( $mine, static fn( $a, $b ) => strcmp( $a['media_key'], $b['media_key'] ) );
		return array_map(
			static fn( $r ) => array_intersect_key( $r, array_flip( array( 'media_key', 'position_ds', 'watched_ds', 'completed_at' ) ) ),
			array_slice( $mine, (int) $m[3], (int) $m[2] )
		);
	}

	public function query( string $q ): int|bool {
		if ( $this->failed( $q ) ) {
			return false;
		}
		switch ( $q ) {
			// $wpdb->query() answers 0 (rows affected) for these, as MySQL does: never true.
			case 'START TRANSACTION':
				$this->snapshot = $this->rows;
				return 0;
			case 'COMMIT':
				$this->snapshot = null;
				return 0;
			case 'ROLLBACK':
				if ( null !== $this->snapshot ) {
					$this->rows     = $this->snapshot;
					$this->snapshot = null;
				}
				return 0;
		}
		if ( preg_match( "/^UPDATE wp_cueflag_progress SET ranges = '\\[\\]', watched_ds = 0, completed_at = NULL, credit_at = NULL, version = version \\+ 1 WHERE user_id = (\\d+) AND media_key = '([^']*)'$/", $q, $m ) ) {
			$key = $m[1] . '|' . $m[2];
			if ( ! isset( $this->rows[ $key ] ) ) {
				return 0;
			}
			$this->rows[ $key ] = array(
				'ranges'       => '[]',
				'watched_ds'   => '0',
				'completed_at' => null,
				'credit_at'    => null,
				'version'      => (string) ( (int) $this->rows[ $key ]['version'] + 1 ),
			) + $this->rows[ $key ];
			return 1;
		}
		if ( preg_match( "/^DELETE FROM wp_cueflag_progress WHERE user_id = (\\d+) AND media_key = '([^']*)' AND written_at < '([^']+)'$/", $q, $m ) ) {
			if ( $this->before_delete ) {
				$hook                = $this->before_delete;
				$this->before_delete = null;
				$hook( $this );
			}
			$row = $this->rows[ $m[1] . '|' . $m[2] ] ?? null;
			if ( null === $row || $row['written_at'] >= $m[3] ) {
				return 0;
			}
			unset( $this->rows[ $m[1] . '|' . $m[2] ] );
			return 1;
		}
		if ( preg_match( '/^DELETE FROM wp_cueflag_progress WHERE user_id = (\d+) LIMIT (\d+)$/', $q, $m ) ) {
			$n = 0;
			foreach ( $this->rows as $key => $row ) {
				if ( $row['user_id'] === $m[1] && $n < (int) $m[2] ) {
					unset( $this->rows[ $key ] );
					++$n;
				}
			}
			return $n;
		}
		throw new \LogicException( 'Unexpected query: ' . $q );
	}

	public function insert( string $table, array $data, $format = null ): int|false {
		$this->expect_table( $table );
		self::expect_formats( $data, $format );
		if ( $this->before_insert ) {
			$hook                = $this->before_insert;
			$this->before_insert = null;
			$hook( $this );
		}
		$q = 'INSERT ' . json_encode( $data );
		if ( $this->failed( $q ) ) {
			return false;
		}
		$key = $data['user_id'] . '|' . $data['media_key'];
		if ( isset( $this->rows[ $key ] ) ) {
			$this->last_error = "Duplicate entry '" . $key . "' for key 'PRIMARY'";
			return false;
		}
		$this->rows[ $key ] = self::strings( $data );
		return 1;
	}

	public function update( string $table, array $data, array $where, $format = null, $where_format = null ): int|false {
		$this->expect_table( $table );
		self::expect_formats( $data, $format );
		self::expect_formats( $where, $where_format );
		if ( $this->before_update ) {
			$hook                = $this->before_update;
			$this->before_update = null;
			$hook( $this );
		}
		$q = 'UPDATE ' . json_encode( array( $data, $where ) );
		if ( $this->failed( $q ) ) {
			return false;
		}
		$n = 0;
		foreach ( $this->rows as $key => $row ) {
			foreach ( $where as $col => $value ) {
				if ( $row[ $col ] !== (string) $value ) {
					continue 2;
				}
			}
			$new = self::strings( $data ) + $row;
			if ( $new !== $row ) { // MySQL without CLIENT_FOUND_ROWS counts changed rows, not matched ones
				$this->rows[ $key ] = $new;
				++$n;
			}
		}
		return $n;
	}

	public function delete( string $table, array $where, $format = null ): int|false {
		$this->expect_table( $table );
		$q = 'DELETE ' . json_encode( $where );
		if ( $this->failed( $q ) ) {
			return false;
		}
		$n = 0;
		foreach ( $this->rows as $key => $row ) {
			if ( $row['user_id'] === (string) $where['user_id'] ) {
				unset( $this->rows[ $key ] );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * A stored row, as $wpdb returns it: Policy's shape in (Unix times become UTC datetimes),
	 * strings out. Another connection's committed write, so a ROLLBACK here keeps it.
	 */
	public function put( int $user, string $media, array $row ): void {
		foreach ( array( 'completed_at', 'written_at', 'credit_at' ) as $col ) {
			if ( is_int( $row[ $col ] ?? null ) ) {
				$row[ $col ] = gmdate( 'Y-m-d H:i:s', $row[ $col ] );
			}
		}
		$key                = $user . '|' . $media;
		$this->rows[ $key ] = self::strings( array( 'user_id' => $user, 'media_key' => $media ) + $row );
		if ( null !== $this->snapshot ) {
			$this->snapshot[ $key ] = $this->rows[ $key ];
		}
	}

	public function row( int $user, string $media ): ?array {
		return $this->rows[ $user . '|' . $media ] ?? null;
	}

	/** Statements that wrote or locked, in order (reads and the engine check left out). */
	public function writes(): array {
		return array_values( array_filter( $this->log, static fn( $q ) => ! str_starts_with( $q, 'SELECT' ) || str_ends_with( $q, 'FOR UPDATE' ) ) );
	}

	private function failed( string $q ): bool {
		$this->log[]      = $q;
		$this->last_error = '';
		foreach ( $this->fail as $pattern => $error ) {
			if ( preg_match( $pattern, $q ) ) {
				$this->last_error = $error;
				return true;
			}
		}
		return false;
	}

	/** $wpdb maps formats to columns by position: one each, or the statement is wrong. */
	private static function expect_formats( array $data, mixed $format ): void {
		if ( ! is_array( $format ) || count( $format ) !== count( $data ) ) {
			throw new \LogicException( 'Formats do not match the columns: ' . json_encode( array( array_keys( $data ), $format ) ) );
		}
	}

	private function expect_table( string $table ): void {
		if ( 'wp_cueflag_progress' !== $table ) {
			throw new \LogicException( 'Unexpected table: ' . $table );
		}
	}

	/** @return array<string, ?string> */
	private static function strings( array $data ): array {
		return array_map( static fn( $v ) => null === $v ? null : ( is_array( $v ) ? json_encode( $v ) : (string) $v ), $data );
	}
}
