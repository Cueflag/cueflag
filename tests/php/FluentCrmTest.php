<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Integrations\FluentCrm;
use Cueflag\Progress\Store;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** The Videos tab on a FluentCRM contact (Integrations\FluentCrm) and the rows behind it (Store::of_user()). */
final class FluentCrmTest extends TestCase {
	private FakeProgressDb $db;
	/** @var array<string, mixed> */
	private array $settings  = array();
	private string $version  = '2';
	/** @var array<string, mixed> */
	private array $cache     = array();
	private string $was_log  = '';

	protected function setUp(): void {
		parent::setUp();
		$this->stub_player_context();
		Store::reset_cache();
		$this->db        = new FakeProgressDb();
		$GLOBALS['wpdb'] = $this->db;
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => match ( $name ) {
			'cueflag_settings'   => $this->settings,
			'cueflag_db_version' => $this->version,
			default              => $default,
		} );
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->cache[ $key ] ?? false );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		Functions\when( 'wp_date' )->alias( static fn( $f, $t ) => gmdate( 'Y-m-d', $t ) );
		$this->was_log = (string) ini_set( 'error_log', '/dev/null' );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->was_log );
		unset( $GLOBALS['wpdb'] );
		Store::reset_cache();
		parent::tearDown();
	}

	private function row( int $user, string $media, string $written, array $more = array() ): void {
		$this->db->put( $user, $media, $more + array(
			'position_ds' => 1230, 'duration_ds' => 7500, 'duration_from' => 'mux', 'ranges' => array( array( 0, 2850 ) ), 'watched_ds' => 2850,
			'completed_at' => null, 'version' => 1, 'written_at' => strtotime( $written . ' 12:00:00 UTC' ), 'credit_at' => null,
		) );
	}

	private function contact( ?int $user ): object {
		return new class( $user ) {
			public function __construct( private ?int $user ) {}
			public function getWpUserId(): ?int {
				return $this->user;
			}
		};
	}

	private function html( ?int $user = 5 ): string {
		$section = FluentCrm::section( array( 'heading' => '', 'content_html' => '' ), $this->contact( $user ) );
		$this->assertSame( 'Videos', $section['heading'] );
		return $section['content_html'];
	}

	/** @return list<list<string>> the table's rows, as text */
	private function cells( string $html ): array {
		preg_match_all( '~<tr>((?:<td>.*?</td>)+)</tr>~s', $html, $rows );
		return array_map( static function ( $row ) {
			preg_match_all( '~<td>(.*?)</td>~s', $row, $cells );
			return array_map( 'strip_tags', $cells[1] );
		}, $rows[1] );
	}

	public function test_lists_this_persons_videos_the_last_watched_first(): void {
		$this->row( 5, 'mux:abc', '2026-12-01' );
		$this->row( 5, 'file:' . str_repeat( 'a', 32 ), '2026-12-03', array( 'position_ds' => 0, 'watched_ds' => 7400, 'completed_at' => strtotime( '2026-12-02 08:00:00 UTC' ) ) );
		$this->row( 6, 'mux:somebodyelse', '2026-12-04' );
		$html = $this->html();
		$this->assertSame( array(
			array( 'A video file or stream link', '98% of 12:30', '–', '2026-12-02', '2026-12-03' ),
			array( 'abc', '38% of 12:30', '2:03', '–', '2026-12-01' ),
		), $this->cells( $html ) );
		$this->assertStringContainsString( 'Videos: 2. Finished: 1.', $html );
		$this->assertStringNotContainsString( 'somebodyelse', $html );
		$this->assertStringNotContainsString( 'Progress is deleted after', $html );
	}

	public function test_a_title_stands_for_the_id_and_is_escaped(): void {
		$this->cache['cueflag_embed_vimeo_123'] = array( 'data' => array( 'title' => 'Q&A <img src=x onerror=alert(1)>', 'thumbnail' => '', 'length' => 750, 'controls' => true ) );
		$this->row( 5, 'vimeo:123', '2026-12-01' );
		$html = $this->html();
		$this->assertStringContainsString( '<td><strong>Q&amp;A &lt;img src=x onerror=alert(1)&gt;</strong></td>', $html );
		$this->assertStringNotContainsString( 'vimeo:123', $html );
	}

	public function test_small_shares_unknown_lengths_and_too_much(): void {
		$this->row( 5, 'mux:a', '2026-12-04', array( 'watched_ds' => 20 ) );
		$this->row( 5, 'mux:b', '2026-12-03', array( 'watched_ds' => 0 ) );
		$this->row( 5, 'mux:c', '2026-12-02', array( 'duration_ds' => 0, 'watched_ds' => 650 ) );
		$this->row( 5, 'mux:d', '2026-12-01', array( 'watched_ds' => 9000 ) );
		$this->assertSame( array( 'Under 1% of 12:30', '0% of 12:30', '1:05', '100% of 12:30' ), array_column( $this->cells( $this->html() ), 1 ) );
	}

	public function test_says_how_many_are_listed_and_when_progress_is_deleted(): void {
		$this->settings = array( 'progress_keep' => 12 );
		for ( $i = 0; $i < 101; $i++ ) {
			$this->row( 5, 'mux:v' . $i, '2026-12-01' );
		}
		$html = $this->html();
		$this->assertCount( 100, $this->cells( $html ) );
		$this->assertStringContainsString( 'Videos: 101.', $html );
		$this->assertStringContainsString( 'The 100 most recently watched are listed.', $html );
		$this->assertStringContainsString( 'Progress is deleted after 12 months', $html );
	}

	public function test_a_reset_leaves_the_day_they_last_watched(): void {
		$this->row( 5, 'mux:abc', '2026-03-01', array( 'completed_at' => strtotime( '2026-03-01 08:00:00 UTC' ) ) );
		Store::reset( 5, 'mux:abc' );
		$this->assertSame( array( array( 'abc', '0% of 12:30', '2:03', '–', '2026-03-01' ) ), $this->cells( $this->html() ) );
	}

	public function test_says_why_there_is_nothing(): void {
		$this->assertStringContainsString( 'Nothing yet.', $this->html() );
		$this->assertStringContainsString( 'no user account', $this->html( null ) );
		$this->assertStringContainsString( 'no user account', FluentCrm::section( null )['content_html'] );
		$this->assertStringContainsString( 'can’t be shown', FluentCrm::section( array(), new \stdClass() )['content_html'] );
		$this->db->fail = array( '/^SELECT/' => 'secret table name' );
		$this->assertStringContainsString( 'can’t be read', $this->html() );
		$this->assertStringNotContainsString( 'secret', $this->html() );
		$this->db->fail = array();
		$this->version  = '0';
		$this->db->log  = array();
		$this->assertStringContainsString( 'can’t be read', $this->html() );
		$this->assertSame( array(), $this->db->log ); // no table: not asked
	}

	#[RunInSeparateProcess]
	public function test_adds_the_tab_only_with_fluentcrm(): void {
		$added = array();
		$api   = new class( $added ) {
			public function __construct( private array &$added ) {}
			public function addProfileSection( ...$args ): void {
				$this->added[] = $args;
			}
		};
		Functions\when( 'FluentCrmApi' )->alias( static fn( $key ) => 'extender' === $key ? $api : null );
		FluentCrm::boot();
		$this->assertSame( array(), $added );
		define( 'FLUENTCRM', 'fluentcrm' );
		FluentCrm::boot();
		$this->assertSame( array( array( 'cueflag_videos', 'Videos', array( FluentCrm::class, 'section' ) ) ), $added );
		Functions\when( 'FluentCrmApi' )->alias( static fn() => throw new \Exception( 'no such API' ) );
		FluentCrm::boot(); // no error
		$this->assertCount( 1, $added );
	}

	public function test_a_person_whose_history_is_off_is_said_to_be(): void {
		Functions\when( 'get_user_meta' )->alias( static fn( $u, $k ) => 'cueflag_history' === $k ? 'off' : '' );
		$this->assertStringContainsString( 'Watch history is off for this person', $this->html() );
		$this->assertStringNotContainsString( 'Nothing yet', $this->html() );
		$this->row( 5, 'mux:aaa', '2026-12-01' ); // saved before
		$html = $this->html();
		$this->assertStringContainsString( 'Watch history is off for this person', $html );
		$this->assertStringContainsString( 'aaa', $html );
	}
}
