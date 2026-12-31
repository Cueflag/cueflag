<?php
/** WP_Block_Type_Registry, as far as Origin::wrap_embeds() uses it. */
final class WP_Block_Type_Registry {
	/** @var array<string, object> */
	public static array $types = array();

	public static function get_instance(): self {
		return new self();
	}

	public function get_registered( string $name ): ?object {
		return self::$types[ $name ] ?? null;
	}
}

// A block whose inner blocks print what a test says (PlaylistTest).
if ( ! class_exists( 'WP_Block' ) ) {
	class WP_Block {
		/** @var \Closure|null (): string */
		public static ?\Closure $inner = null;
		public array $context = array();
		public function __construct( public array $parsed_block, array $context = array() ) {}
		public function render( array $options = array() ): string { return (string) ( self::$inner )(); }
	}
}
