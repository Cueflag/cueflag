<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class UninstallTest extends TestCase {
	private const FILE = CUEFLAG_DIR . 'uninstall.php';

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_uninstall_deletes_the_settings_the_rotation_and_the_lesson_records(): void {
		define( 'WP_UNINSTALL_PLUGIN', 'cueflag/cueflag.php' );
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_sites' )->justReturn( array( 1, 4 ) );
		Functions\expect( 'delete_blog_option' )->once()->with( 1, 'cueflag_keys' );
		Functions\expect( 'delete_blog_option' )->once()->with( 4, 'cueflag_keys' );
		Functions\expect( 'delete_option' )->once()->with( 'cueflag_settings' );
		Functions\expect( 'delete_option' )->once()->with( 'cueflag_keys' ); // any keys saved from the settings page
		Functions\expect( 'delete_option' )->once()->with( 'cueflag_ref_rotation' );
		Functions\expect( 'delete_option' )->once()->with( 'cueflag_db_version' );
		Functions\expect( 'delete_transient' )->once()->with( 'cueflag_progress_engine' );
		Functions\expect( 'delete_metadata' )->once()->with( 'user', 0, 'cueflag_history', '', true ); // everyone's own choice
		Functions\expect( 'wp_unschedule_hook' )->once()->with( 'cueflag_mux_lookup' ); // every pending Mux lookup, whatever its ID
		Functions\expect( 'wp_unschedule_hook' )->once()->with( 'cueflag_embed_lookup' );
		Functions\expect( 'wp_unschedule_hook' )->once()->with( 'cueflag_bunny_lookup' );
		Functions\expect( 'wp_unschedule_hook' )->once()->with( 'cueflag_bunny_captions' );
		Functions\expect( 'wp_unschedule_hook' )->once()->with( 'cueflag_bunny_tidy' );
		Functions\expect( 'wp_unschedule_hook' )->once()->with( 'cueflag_progress_cleanup' );
		Functions\expect( 'wp_unschedule_hook' )->once()->with( 'cueflag_mux_track_check' ); // every captions track check, whatever its asset and try
		// WordPress's own esc_like() and a prepare() that quotes %s: enough to read the query.
		$GLOBALS['wpdb'] = new class() {
			public string $usermeta = 'wp_usermeta';
			public string $options  = 'wp_options';
			public string $prefix   = 'wp_';
			/** @var list<string> */
			public array $queries = array();

			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}

			public function prepare( string $query, ...$args ): string {
				return vsprintf( str_replace( '%s', "'%s'", $query ), array_map( 'addslashes', $args ) );
			}

			public function query( string $query ): int {
				$this->queries[] = $query;
				return 3;
			}
		};
		require self::FILE;
		// FluentCommunity lessons' records (Phase 3) and manual flags (Phase 2): every user's, one query each; then the table;
		// then Mux\Client's cache, values and their expiry rows (Phase 2), and Mux\Tracks' edit locks.
		$this->assertSame(
			array(
				"DELETE FROM wp_usermeta WHERE meta_key LIKE 'cueflag\\\\_fc\\\\_ended\\\\_%'",
				"DELETE FROM wp_usermeta WHERE meta_key LIKE 'cueflag\\\\_fc\\\\_manual\\\\_%'",
				'DROP TABLE IF EXISTS wp_cueflag_progress',
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_cueflag\\\\_mux\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_timeout\\\\_cueflag\\\\_mux\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE 'cueflag\\\\_mux\\\\_lock\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_cueflag\\\\_bunny\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_timeout\\\\_cueflag\\\\_bunny\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_cueflag\\\\_embed\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_timeout\\\\_cueflag\\\\_embed\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_cueflag\\\\_cg\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_timeout\\\\_cueflag\\\\_cg\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_cueflag\\\\_cc\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_timeout\\\\_cueflag\\\\_cc\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_cueflag\\\\_doc\\\\_%'",
				"DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_timeout\\\\_cueflag\\\\_doc\\\\_%'",
			),
			$GLOBALS['wpdb']->queries
		);
	}

	public function test_uninstall_runs_only_from_wordpress(): void {
		// Loaded any other way it exits before touching anything.
		$this->assertMatchesRegularExpression( "/^<\\?php\\s+(?:\\/\\*.*?\\*\\/\\s*)?defined\\( 'WP_UNINSTALL_PLUGIN' \\) \\|\\| exit;/s", (string) file_get_contents( self::FILE ) );
	}
}
