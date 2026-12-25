<?php
/**
 * REST route: GET site-doctor/v1/report.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector;

defined( 'ABSPATH' ) || exit;

class RestRoute {

	const NAMESPACE_NAME = 'site-doctor/v1';
	const PATH           = '/report';
	const HEADER         = 'x-site-doctor-code';

	/**
	 * @var Codes
	 */
	private $codes;

	/**
	 * @var DataCollector
	 */
	private $collector;

	public function __construct( Codes $codes, DataCollector $collector ) {
		$this->codes     = $codes;
		$this->collector = $collector;
	}

	public function register(): void {
		// The code check happens in handle(), not in the permission callback, so
		// we can return our own error codes and count failed tries.
		register_rest_route(
			self::NAMESPACE_NAME,
			self::PATH,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
		// WP_Error cannot carry headers, so we add them to every response of this
		// route (success and error) after dispatch.
		add_filter( 'rest_post_dispatch', array( $this, 'addHeaders' ), 10, 3 );
	}

	/**
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle( $req ) {
		self::prevent_caching();

		// Only the header counts. A code in the query string or body is ignored,
		// so it never lands in server logs or caches.
		$code = (string) $req->get_header( self::HEADER );

		// No lockout on failed tries. Codes are 256 bits of random data, so
		// guessing is not practical, and a lockout would let anyone block the
		// owner. Failures are only counted, for the owner to see on the admin screen.
		$state = $this->codes->verify( $code );

		if ( 'ok' === $state ) {
			$response = new \WP_REST_Response( $this->collector->collect(), 200 );
			$this->privateHeaders( $response );
			return $response;
		}

		$this->codes->recordFailure();

		if ( 'expired' === $state ) {
			return new \WP_Error( 'wpsdc_code_expired', 'Code expired.', array( 'status' => 401 ) );
		}
		return new \WP_Error( 'wpsdc_code_invalid', 'Code not valid.', array( 'status' => 401 ) );
	}

	/**
	 * Tell page cache plugins never to store this answer. Some of them also cache
	 * REST answers and ignore the Cache-Control header, and a stored report would
	 * be shown to people without a code.
	 */
	private static function prevent_caching(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared constant that cache plugins read.
		}
		do_action( 'litespeed_control_set_nocache', 'Diagnora private report' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of the LiteSpeed Cache plugin.
	}

	/**
	 * Remove a copy of the report that LiteSpeed Cache stored while an older
	 * version of this plugin was active.
	 */
	public static function clear_cached_copy(): void {
		do_action( 'litespeed_purge_url', rest_url( self::NAMESPACE_NAME . self::PATH ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of the LiteSpeed Cache plugin.
	}

	/**
	 * Add no-store and noindex headers to responses of this route.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param mixed             $server   REST server.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_REST_Response
	 */
	public function addHeaders( $response, $server, $request ) {
		if ( '/' . self::NAMESPACE_NAME . self::PATH === $request->get_route() ) {
			$this->privateHeaders( $response );
		}
		return $response;
	}

	private function privateHeaders( $response ): void {
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		$response->header( 'X-Robots-Tag', 'noindex' );
	}
}
