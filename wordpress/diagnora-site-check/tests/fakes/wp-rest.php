<?php
/**
 * Minimal fakes of WP_REST_Request, WP_REST_Response and WP_Error. Not a test file.
 *
 * @package WPSiteDoctor\Connector
 */

// phpcs:disable

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $code;
		private $message;
		private $data;
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = array();
		public function __construct( $data = null, $status = 200, $headers = array() ) {
			$this->data    = $data;
			$this->status  = $status;
			$this->headers = $headers;
		}
		public function get_data() {
			return $this->data;
		}
		public function get_status() {
			return $this->status;
		}
		public function header( $key, $value, $replace = true ) {
			$this->headers[ $key ] = $value;
		}
		public function get_headers() {
			return $this->headers;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private $headers = array();
		private $params  = array();
		private $route;
		public function __construct( $method = 'GET', $route = '', $attributes = array() ) {
			$this->route = $route;
		}
		public function set_header( $key, $value ) {
			$this->headers[ strtolower( str_replace( '-', '_', $key ) ) ] = $value;
		}
		public function get_header( $key ) {
			$k = strtolower( str_replace( '-', '_', $key ) );
			return isset( $this->headers[ $k ] ) ? $this->headers[ $k ] : null;
		}
		public function set_param( $key, $value ) {
			$this->params[ $key ] = $value;
		}
		public function get_param( $key ) {
			return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
		}
		public function get_route() {
			return $this->route;
		}
	}
}
