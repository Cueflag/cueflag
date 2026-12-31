<?php
namespace Cueflag\Tests;

/**
 * Text a person reads goes through WordPress's translations. This reads every PHP file of the plugin
 * and lists English that doesn't (tests/js/translations.test.ts does the same for the scripts).
 */
final class TranslationsTest extends TestCase {
	private const TRANSLATES = array( '__', '_e', '_x', '_ex', '_n', '_nx', '_n_noop', '_nx_noop', 'esc_html__', 'esc_html_e', 'esc_html_x', 'esc_attr__', 'esc_attr_e', 'esc_attr_x' );

	/** Read by developers and site administrators in a log, not on a screen. */
	private const LOGS = array( 'log', 'error_log', 'refuse', '\InvalidArgumentException', '\LogicException' );

	/** Header names, the plugin's own name, and nothing else. */
	private const NAMES = array( 'Clip', 'Accept', 'Authorization', 'Referer', 'Cueflag' );

	/** @return iterable<string> */
	private static function files(): iterable {
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( rtrim( CUEFLAG_DIR, '/' ), \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' === $file->getExtension() ) {
				yield $file->getPathname();
			}
		}
	}

	/** @return list<string> */
	private static function untranslated( string $code ): array {
		$found = array();
		$calls = array();
		$last  = '';
		foreach ( token_get_all( $code ) as $token ) {
			list( $id, $text ) = is_array( $token ) ? $token : array( 0, $token );
			if ( '(' === $text ) {
				$calls[] = $last;
			} elseif ( ')' === $text ) {
				array_pop( $calls );
			} elseif ( in_array( $id, array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML ), true ) ) {
				$words = strip_tags( stripslashes( trim( $text, '\'"' ) ) );
				if ( preg_match( '/(?:^|[^\w])[A-Z][a-z’]+ [a-z]{2,}|^[A-Z][a-z]{2,}[.…:]?$/', $words )
					&& ! array_intersect( $calls, self::TRANSLATES ) && ! array_intersect( $calls, self::LOGS ) && ! in_array( $words, self::NAMES, true ) ) {
					$found[] = trim( $words );
				}
			}
			if ( T_WHITESPACE !== $id ) {
				$last = $text;
			}
		}
		return $found;
	}

	public function test_no_text_skips_translation(): void {
		$found = array();
		foreach ( self::files() as $file ) {
			foreach ( self::untranslated( (string) file_get_contents( $file ) ) as $text ) {
				$found[] = basename( $file ) . ': ' . $text;
			}
		}
		$this->assertSame( array(), $found );
	}

	public function test_the_check_itself_finds_such_text(): void {
		$this->assertSame( array( 'Save this now', 'Saved.' ), self::untranslated( '<?php echo "<p>Save this now</p>"; f( \'Saved.\' ); echo __( \'Fine as it is\', \'cueflag\' );' ) );
	}

	/** Every text names Cueflag's domain: without it WordPress looks in its own translations. */
	public function test_every_text_names_the_domain(): void {
		$found = array();
		foreach ( self::files() as $file ) {
			$depth = array();
			$last  = '';
			foreach ( token_get_all( (string) file_get_contents( $file ) ) as $token ) {
				list( $id, $text ) = is_array( $token ) ? $token : array( 0, $token );
				if ( T_ENCAPSED_AND_WHITESPACE === $id ) {
					continue; // the words of a "…$x…"
				}
				if ( '(' === $text ) {
					$depth[] = array( $last, false, is_array( $token ) ? $token[2] : 0 );
				} elseif ( ')' === $text ) {
					$call = array_pop( $depth );
					if ( in_array( $call[0], self::TRANSLATES, true ) && ! $call[1] ) {
						$found[] = basename( $file ) . ": a $call[0]() without 'cueflag'";
					}
				} elseif ( "'cueflag'" === $text && $depth ) {
					$depth[ array_key_last( $depth ) ][1] = true;
				}
				if ( T_WHITESPACE !== $id ) {
					$last = $text;
				}
			}
		}
		$this->assertSame( array(), $found );
	}
}
