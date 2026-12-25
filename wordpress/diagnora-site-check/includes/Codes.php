<?php
/**
 * Short-lived access codes. Only SHA-256 hashes are stored.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector;

defined( 'ABSPATH' ) || exit;

class Codes {

	const OPTION        = 'wpsdc_codes';
	const FAILED_OPTION = 'wpsdc_failed_tries';
	const CLAUDE_TTL    = 3600;
	const RUN_TTL       = 120;
	const MAX_CLAUDE    = 3;
	const MAX_FAILURES  = 100;

	/**
	 * Clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * @param callable|null $now Returns the current Unix time.
	 */
	public function __construct( ?callable $now = null ) {
		$this->now = $now ? $now : 'time';
	}

	private function now(): int {
		return (int) call_user_func( $this->now );
	}

	/**
	 * Make a code. The plain code is returned here and never stored.
	 *
	 * @param string $kind "claude" (1 hour) or "run" (120 seconds, single use).
	 */
	public function create( string $kind ): string {
		$kind = 'run' === $kind ? 'run' : 'claude';
		$code = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );

		$list = $this->prune( $this->load() );
		if ( 'claude' === $kind ) {
			$count = 0;
			foreach ( $list as $row ) {
				if ( 'claude' === $row['kind'] ) {
					++$count;
				}
			}
			foreach ( $list as $i => $row ) {
				if ( $count < self::MAX_CLAUDE ) {
					break;
				}
				if ( 'claude' === $row['kind'] ) {
					unset( $list[ $i ] );
					--$count;
				}
			}
		}
		$list[] = array(
			'hash'    => hash( 'sha256', $code ),
			'kind'    => $kind,
			'expires' => $this->now() + ( 'run' === $kind ? self::RUN_TTL : self::CLAUDE_TTL ),
		);
		$this->save( $list );
		return $code;
	}

	/**
	 * Check a code. Returns "ok", "invalid" or "expired".
	 */
	public function verify( string $code ): string {
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]{43}\z/', $code ) ) {
			return 'invalid';
		}
		$hash  = hash( 'sha256', $code );
		$list  = $this->load();
		$found = null;
		foreach ( $list as $i => $row ) {
			// Check every entry so timing does not show which one matched.
			if ( hash_equals( $row['hash'], $hash ) && null === $found ) {
				$found = $i;
			}
		}
		if ( null === $found ) {
			return 'invalid';
		}
		$row = $list[ $found ];
		if ( $row['expires'] <= $this->now() ) {
			return 'expired';
		}
		if ( 'run' === $row['kind'] ) {
			unset( $list[ $found ] );
			$this->save( $list );
		}
		return 'ok';
	}

	public function cancelAll(): void {
		$this->save( array() );
	}

	/**
	 * Active codes, without hashes.
	 *
	 * @return array<int, array{kind:string, expires:int}>
	 */
	public function active(): array {
		$out = array();
		foreach ( $this->prune( $this->load() ) as $row ) {
			$out[] = array(
				'kind'    => $row['kind'],
				'expires' => $row['expires'],
			);
		}
		return $out;
	}

	public function recordFailure(): void {
		$now  = $this->now();
		$list = $this->failures( $now );
		// Anyone can send a wrong code. Once the last hour holds MAX_FAILURES tries,
		// stop writing, so failed tries cannot make the site write to the database at will.
		if ( count( $list ) >= self::MAX_FAILURES ) {
			return;
		}
		$list[] = $now;
		update_option( self::FAILED_OPTION, array_slice( $list, -self::MAX_FAILURES ), false );
	}

	public function failuresLastHour(): int {
		return count( $this->failures( $this->now() ) );
	}

	/**
	 * Failure timestamps from the last hour.
	 *
	 * @return int[]
	 */
	private function failures( int $now ): array {
		$raw = get_option( self::FAILED_OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $t ) {
			if ( is_int( $t ) && $t > $now - 3600 ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * Stored rows, with bad rows dropped.
	 *
	 * @return array<int, array{hash:string, kind:string, expires:int}>
	 */
	private function load(): array {
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $row ) {
			if ( is_array( $row ) && isset( $row['hash'], $row['kind'], $row['expires'] )
				&& is_string( $row['hash'] ) && is_string( $row['kind'] ) && is_int( $row['expires'] ) ) {
				$out[] = array(
					'hash'    => $row['hash'],
					'kind'    => $row['kind'],
					'expires' => $row['expires'],
				);
			}
		}
		return $out;
	}

	private function prune( array $list ): array {
		$now = $this->now();
		return array_values(
			array_filter(
				$list,
				function ( $row ) use ( $now ) {
					return $row['expires'] > $now;
				}
			)
		);
	}

	private function save( array $list ): void {
		update_option( self::OPTION, $this->prune( $list ), false );
	}
}
