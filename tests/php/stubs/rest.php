<?php
/**
 * Just enough of WordPress's REST classes for Rest's tests, with WordPress's semantics for the
 * parts Rest uses: a request's parameters come from several sources (query string before the
 * route's own URL parameters for a GET), and a response carries replaceable headers.
 */

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request implements ArrayAccess {
		private array $url     = array();
		private array $query   = array();
		private array $post    = array();
		private array $headers = array();
		private string $body   = '';

		public function __construct( private string $method = 'GET', private string $route = '' ) {}

		public function get_method(): string { return $this->method; }
		public function get_route(): string { return $this->route; }
		public function set_url_params( array $p ): void { $this->url = $p; }
		public function get_url_params(): array { return $this->url; }
		public function set_query_params( array $p ): void { $this->query = $p; }
		public function get_query_params(): array { return $this->query; }

		public function set_body_params( array $p ): void { $this->post = $p; }
		public function get_body_params(): array { return $this->post; }
		public function set_body( string $body ): void { $this->body = $body; }
		public function get_body(): string { return $this->body; }

		/** WordPress's canonical header names: lowercase, dashes as underscores. */
		public function set_header( string $key, string $value ): void { $this->headers[ str_replace( '-', '_', strtolower( $key ) ) ] = array( $value ); }
		public function get_header( string $key ): ?string {
			$key = str_replace( '-', '_', strtolower( $key ) );
			return isset( $this->headers[ $key ] ) ? implode( ',', $this->headers[ $key ] ) : null;
		}

		/** As WordPress's: the value lowercased, its parameters split off; null without a type/subtype. */
		public function get_content_type(): ?array {
			$value = $this->get_header( 'Content-Type' );
			if ( empty( $value ) ) {
				return null;
			}
			$parameters = '';
			if ( strpos( $value, ';' ) ) {
				list( $value, $parameters ) = explode( ';', $value, 2 );
			}
			$value = strtolower( $value );
			if ( ! str_contains( $value, '/' ) ) {
				return null;
			}
			list( $type, $subtype ) = explode( '/', $value, 2 );
			return array_map( 'trim', compact( 'value', 'type', 'subtype', 'parameters' ) );
		}

		/** As WordPress's wp_is_json_media_type(). */
		public function is_json_content_type(): bool {
			$type = $this->get_content_type();
			return isset( $type['value'] ) && 1 === preg_match( '/(^|\s|,)application\/([\w!#\$&-\^\.\+]+\+)?json(\+oembed)?($|\s|;|,)/i', $type['value'] );
		}

		/** As WordPress's: the body decoded, when the content type is JSON; else null. */
		public function get_json_params(): ?array {
			if ( ! $this->is_json_content_type() ) {
				return null;
			}
			$data = json_decode( $this->body, true );
			return is_array( $data ) ? $data : null;
		}

		/**
		 * WordPress's order (get_parameter_order()): a JSON body, then form fields (for POST, PUT,
		 * PATCH and DELETE), then the query string, then the URL parameters.
		 */
		public function get_param( string $key ): mixed {
			$json = $this->get_json_params() ?? array();
			$post = in_array( $this->method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ? $this->post : array();
			return $json[ $key ] ?? $post[ $key ] ?? $this->query[ $key ] ?? $this->url[ $key ] ?? null;
		}

		public function offsetExists( mixed $offset ): bool { return null !== $this->get_param( $offset ); }
		public function offsetGet( mixed $offset ): mixed { return $this->get_param( $offset ); }
		public function offsetSet( mixed $offset, mixed $value ): void { $this->query[ $offset ] = $value; }
		public function offsetUnset( mixed $offset ): void { unset( $this->query[ $offset ] ); }
	}
}

if ( ! class_exists( 'WP_HTTP_Response' ) ) {
	class WP_HTTP_Response {
		public array $headers = array();

		public function __construct( public mixed $data = null, public int $status = 200, array $headers = array() ) {
			$this->headers = $headers;
		}

		public function header( string $key, string $value, bool $replace = true ): void {
			$this->headers[ $key ] = $replace || ! isset( $this->headers[ $key ] ) ? $value : $this->headers[ $key ] . ', ' . $value;
		}

		public function get_headers(): array { return $this->headers; }
		public function get_status(): int { return $this->status; }
		public function set_status( int $status ): void { $this->status = $status; }
		public function get_data(): mixed { return $this->data; }
		public function set_data( mixed $data ): void { $this->data = $data; }
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response extends WP_HTTP_Response {
		public function is_error(): bool { return $this->status >= 400; }
	}
}
