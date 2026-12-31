<?php
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

define( 'ABSPATH', '/tmp/wp/' );
define( 'CUEFLAG_VERSION', '1.0.0-rc.1' );
define( 'CUEFLAG_FILE', dirname( __DIR__, 2 ) . '/cueflag/cueflag.php' );
define( 'CUEFLAG_DIR', dirname( __DIR__, 2 ) . '/cueflag/' );
define( 'CUEFLAG_URL', 'https://example.test/wp-content/plugins/cueflag/' );

// Just enough of WP_Post for `instanceof` checks and post_content.
if ( ! class_exists( 'WP_Post' ) ) {
	final class WP_Post {
		public function __construct( public string $post_content = '' ) {}
	}
}

foreach ( array( 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'WEEK_IN_SECONDS' => 604800 ) as $name => $value ) {
	defined( $name ) || define( $name, $value );
}
defined( 'WPINC' ) || define( 'WPINC', 'wp-includes' );
defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' ); // $wpdb's output type

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}
}

// The parts of WordPress's bundled Requests library, and WP_HTTP_Proxy, that Fetch::many() uses.
require __DIR__ . '/stubs/requests.php';

// WP_REST_Request and WP_REST_Response, for Rest.
require __DIR__ . '/stubs/rest.php';
require __DIR__ . '/stubs/blocks.php';
require __DIR__ . '/stubs/acf.php';
\Cueflag\Integrations\Acf::$active = false; // no ACF, unless a test says
