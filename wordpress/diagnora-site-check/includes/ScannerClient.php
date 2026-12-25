<?php
/**
 * The one outside call this plugin makes: Run check, sent to the WP Site Doctor scanner.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector;

defined( 'ABSPATH' ) || exit;

class ScannerClient {

	const ENDPOINT = 'https://plugins.vecto.digital/site-doctor/mcp';

	/**
	 * Shown when the scanner cannot be reached.
	 */
	public static function network_message(): string {
		return __( 'Could not reach the WP Site Doctor scanner. Please try again in a few minutes.', 'diagnora-site-check' );
	}

	/**
	 * Shown when the scanner answers in a way we cannot use.
	 */
	public static function generic_message(): string {
		return __( 'The scanner gave an answer we could not read. Please try again in a few minutes.', 'diagnora-site-check' );
	}

	/**
	 * Same shape as wp_remote_post( $url, $args ).
	 *
	 * @var callable
	 */
	private $post;

	/**
	 * @param callable|null $post Test hook. Defaults to wp_remote_post.
	 */
	public function __construct( ?callable $post = null ) {
		$this->post = $post ? $post : 'wp_remote_post';
	}

	/**
	 * Ask the scanner for a deep check of this site.
	 *
	 * @param string $homeUrl This site's address.
	 * @param string $code    One-time run code. Sent once, never stored or logged here.
	 * @return array{ok: bool, report: ?array, message: string}
	 */
	public function run( string $homeUrl, string $code ): array {
		$payload = array(
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'tools/call',
			'params'  => array(
				'name'      => 'deep_scan',
				'arguments' => array(
					'url'  => $homeUrl,
					'code' => $code,
				),
			),
		);

		$response = call_user_func(
			$this->post,
			self::ENDPOINT,
			array(
				'timeout'             => 60,
				'limit_response_size' => 1048576,
				'headers'             => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json, text/event-stream',
				),
				'body'                => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::fail( self::network_message() );
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return self::fail( self::generic_message() );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return self::fail( self::generic_message() );
		}
		if ( isset( $data['error'] ) || ! isset( $data['result'] ) || ! is_array( $data['result'] ) ) {
			return self::fail( self::generic_message() );
		}

		$result = $data['result'];
		if ( ! empty( $result['isError'] ) ) {
			return self::fail( self::tool_error_text( $result ) );
		}
		$report = $result['structuredContent'] ?? null;
		if ( ! is_array( $report ) ) {
			return self::fail( self::generic_message() );
		}
		if ( ! empty( $report['error'] ) ) {
			return self::fail( self::message_for( (string) $report['error'] ) );
		}

		return array(
			'ok'      => true,
			'report'  => $report,
			'message' => '',
		);
	}

	/**
	 * Plain sentence for a scanner failure code. Same words as the Claude skill,
	 * except the code ones, which fit Run check (the plugin makes its own code).
	 */
	public static function message_for( string $code ): string {
		$map = array(
			'unreachable'          => __( 'We could not reach your site. Run check needs your site to be open to the public internet, because the scanner calls your site back. A site on localhost, behind a password or on a private network cannot be checked.', 'diagnora-site-check' ),
			'redirect_loop'        => __( 'Your home page sends visitors from one address to another in a loop, so it never loads.', 'diagnora-site-check' ),
			'blocked'              => __( 'Your site has a firewall or security tool that stopped our check, so we could not look. This is not a sign that something is wrong.', 'diagnora-site-check' ),
			'dns_failed'           => __( 'We could not find that address. Please check your site address in Settings, General.', 'diagnora-site-check' ),
			'invalid_url'          => __( 'That does not look like a website address. Please check your site address in Settings, General.', 'diagnora-site-check' ),
			'private_address'      => __( 'That address is not a public website, so we cannot check it. Run check needs your site to be open to the public internet.', 'diagnora-site-check' ),
			'internal_error'       => __( 'Something went wrong on our side. Please try again in a few minutes.', 'diagnora-site-check' ),
			'connector_missing'    => __( 'We could not find the Diagnora Site Check plugin on your site. Run check needs your site to be open to the public internet. If it is, please make sure the plugin is active, then try again.', 'diagnora-site-check' ),
			'code_invalid'         => __( 'The one-time code did not work. Please try Run check again.', 'diagnora-site-check' ),
			'code_expired'         => __( 'The one-time code ran out before the scanner used it. Please try Run check again.', 'diagnora-site-check' ),
			'rest_blocked'         => __( 'Something on your site, like a security plugin, blocked the plugin from answering. Please allow the site-doctor/v1 route in your security plugin, then try again.', 'diagnora-site-check' ),
			'site_password'        => __( 'Your site asks for a password before anyone can see it (this is common on staging sites). The check cannot get past that password. Turn the password off while you run the check, or run it on a site without one.', 'diagnora-site-check' ),
			'connector_redirected' => __( 'Your site moved to another address, for example the one with www. Please set the final address in Settings, General, then try again.', 'diagnora-site-check' ),
			'connector_error'      => __( 'The plugin on your site did not answer in the right way. Please try again in a few minutes.', 'diagnora-site-check' ),
		);
		return $map[ $code ] ?? __( 'Something went wrong. Please try again in a few minutes.', 'diagnora-site-check' );
	}

	/**
	 * Text of a tool-level error (busy, rate limit). Plain text only, short.
	 */
	private static function tool_error_text( array $result ): string {
		$text = '';
		if ( isset( $result['content'][0]['text'] ) && is_string( $result['content'][0]['text'] ) ) {
			$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $result['content'][0]['text'] ) ) );
		}
		if ( '' === $text ) {
			return self::generic_message();
		}
		return mb_substr( $text, 0, 300 );
	}

	/**
	 * @return array{ok: bool, report: ?array, message: string}
	 */
	private static function fail( string $message ): array {
		return array(
			'ok'      => false,
			'report'  => null,
			'message' => $message,
		);
	}
}
