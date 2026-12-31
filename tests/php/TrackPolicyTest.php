<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Fetch;
use Cueflag\Mux\TrackPolicy;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may add or delete a Mux video's caption tracks, and which files may go (captions plan
 * Task 2: the owner's answers Q5 and Q6). Files are real, in a temporary uploads folder, as in
 * SourcesTest; WordPress's answers are stubs.
 */
final class TrackPolicyTest extends TestCase {
	private const VTT = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n";
	private const SRT = "1\r\n00:00:01,000 --> 00:00:02,500\r\nHello\r\n\r\n2\r\n00:00:03,000 --> 00:00:04,000\r\nAgain\r\n";
	private const ID  = 20;

	private string $root;
	private string $uploads;
	/** Roles as capabilities: what current_user_can() answers. */
	private array $caps = array();
	private string $mime = 'text/vtt';
	private string $file = '';
	private mixed $url = 'https://site.example.com/wp-content/uploads/2026/12/lesson.en.vtt';
	/** @var list<string> URLs wp_http_validate_url() was asked about */
	private array $validated = array();
	/** @var array<string, list<string>|false> what DNS answers, by host (Fetch's test hook) */
	private array $dns = array();

	protected function setUp(): void {
		parent::setUp();
		$this->root    = sys_get_temp_dir() . '/cueflag-tracks-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
		$this->uploads = $this->root . '/uploads';
		mkdir( $this->uploads . '/2026/12', 0777, true );
		$this->file = $this->put( 'lesson.en.vtt', self::VTT );
		$this->caps = array();
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => $this->uploads, 'baseurl' => 'https://site.example.com/wp-content/uploads' ) );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_post_type' )->alias( static fn( $id ) => self::ID === $id ? 'attachment' : 'page' );
		Functions\when( 'get_post_mime_type' )->alias( fn( $id ) => self::ID === $id ? $this->mime : false );
		Functions\when( 'get_attached_file' )->alias( fn( $id ) => self::ID === $id ? $this->file : false );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'wp_get_post_parent_id' )->justReturn( 0 );
		Functions\when( 'is_post_status_viewable' )->alias( static fn( $status ) => 'publish' === $status );
		Functions\when( 'user_can' )->alias( static fn( $user, $cap, $id ) => 5 === $user && 'read_post' === $cap && self::ID === $id );
		Functions\when( 'wp_get_attachment_url' )->alias( fn( $id ) => self::ID === $id ? $this->url : false );
		$this->validated = array();
		$this->dns       = array();
		Functions\when( 'wp_http_validate_url' )->alias(
			function ( $url ) {
				$this->validated[] = $url;
				return $url;
			}
		);
		// No network: every host is public unless a test says otherwise.
		Fetch::$resolver = fn( string $host ) => $this->dns[ $host ] ?? array( '93.184.215.14' );
		Functions\when( 'wp_basename' )->alias( static fn( $path ) => basename( $path ) );
		Functions\when( 'current_user_can' )->alias( fn( $cap, ...$args ) => in_array( $args ? $cap . ':' . $args[0] : $cap, $this->caps, true ) );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
	}

	protected function tearDown(): void {
		$this->remove( $this->root );
		parent::tearDown();
	}

	private function remove( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		if ( is_dir( $path ) ) {
			foreach ( (array) scandir( $path ) as $f ) {
				if ( '.' !== $f && '..' !== $f ) {
					$this->remove( $path . '/' . $f );
				}
			}
			rmdir( $path );
		}
	}

	/** Writes a file in uploads/2026/12 and makes it the attachment's. */
	private function put( string $name, string $body, string $mime = '' ): string {
		$path = $this->uploads . '/2026/12/' . $name;
		file_put_contents( $path, $body );
		$this->file = $path;
		$this->url  = 'https://site.example.com/wp-content/uploads/2026/12/' . $name;
		if ( '' !== $mime ) {
			$this->mime = $mime;
		}
		return $path;
	}

	private function error(): string {
		$r = TrackPolicy::file( self::ID, 5 );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( array( 'ok', 'error' ), array_keys( $r ), 'a refusal carries its code only' );
		$this->assertContains( $r['error'], TrackPolicy::ERRORS );
		return $r['error'];
	}

	// Who (Q5)

	private const EDITOR      = array( 'edit_posts', 'upload_files', 'edit_post:10', 'edit_others_posts' );
	private const AUTHOR      = array( 'edit_posts', 'upload_files', 'edit_post:10' );
	private const CONTRIBUTOR = array( 'edit_posts', 'edit_post:10' );

	public function test_an_editor_may_edit_tracks_on_a_post_they_can_edit(): void {
		$this->caps = self::EDITOR;
		Filters\expectApplied( 'cueflag_can_edit_mux_captions' )->twice()->with( true, 5, \Mockery::anyOf( 10, 0 ) );
		$this->assertTrue( TrackPolicy::can_edit( 10 ) );
		$this->assertTrue( TrackPolicy::may_edit_at_all() );
	}

	public function test_a_post_they_cant_edit_or_post_0_is_refused(): void {
		$this->caps = self::EDITOR;
		$this->assertFalse( TrackPolicy::can_edit( 11 ) );
		// Post 0 is refused even where `edit_post` on it would be allowed.
		$this->caps = array_merge( self::EDITOR, array( 'edit_post:0', 'edit_post:-10' ) );
		$this->assertFalse( TrackPolicy::can_edit( 0 ) );
		$this->assertFalse( TrackPolicy::can_edit( -10 ) );
	}

	public function test_an_author_is_refused_by_default_and_the_filter_can_allow_them(): void {
		$this->caps = self::AUTHOR;
		$this->assertFalse( TrackPolicy::can_edit( 10 ) );
		$this->assertFalse( TrackPolicy::may_edit_at_all() );
		Filters\expectApplied( 'cueflag_can_edit_mux_captions' )->andReturn( true );
		$this->assertTrue( TrackPolicy::can_edit( 10 ) );
		$this->assertTrue( TrackPolicy::may_edit_at_all() );
	}

	public function test_a_contributor_is_refused_whatever_the_filter_says(): void {
		$this->caps = self::CONTRIBUTOR;
		Filters\expectApplied( 'cueflag_can_edit_mux_captions' )->never();
		$this->assertFalse( TrackPolicy::can_edit( 10 ) );
		$this->assertFalse( TrackPolicy::may_edit_at_all() );
	}

	public function test_only_a_literal_true_from_the_filter_allows(): void {
		$this->caps = self::EDITOR;
		$answer = null;
		Filters\expectApplied( 'cueflag_can_edit_mux_captions' )->andReturnUsing( static function () use ( &$answer ) {
			return $answer;
		} );
		foreach ( array( 1, '1', 'yes', array( true ), null, false ) as $answer ) {
			$this->assertFalse( TrackPolicy::can_edit( 10 ), var_export( $answer, true ) );
			$this->assertFalse( TrackPolicy::may_edit_at_all(), var_export( $answer, true ) );
		}
	}

	public function test_may_edit_at_all_doesnt_ask_about_a_post(): void {
		$this->caps = array( 'upload_files', 'edit_others_posts' );
		$this->assertTrue( TrackPolicy::may_edit_at_all() );
		$this->assertFalse( TrackPolicy::can_edit( 10 ) );
	}

	// Which files (Q6)

	public function test_a_vtt_passes_with_its_url_kind_fingerprint_and_language(): void {
		$this->assertSame(
			array(
				'ok'            => true,
				'url'           => 'https://site.example.com/wp-content/uploads/2026/12/lesson.en.vtt',
				'kind'          => 'vtt',
				'fingerprint'   => substr( sha1( self::VTT ), 0, 12 ),
				'language_hint' => 'en',
			),
			TrackPolicy::file( self::ID, 5 )
		);
		$this->assertSame( 1, preg_match( '/^cueflag:20:' . substr( sha1( self::VTT ), 0, 12 ) . '$/D', 'cueflag:20:' . TrackPolicy::file( self::ID, 5 )['fingerprint'] ) );
	}

	public function test_an_srt_with_windows_line_endings_passes_and_is_fingerprinted_as_it_is(): void {
		$this->put( 'lesson_pt-BR.srt', self::SRT, 'text/plain' );
		$r = TrackPolicy::file( self::ID, 5 );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 'srt', $r['kind'] );
		$this->assertSame( substr( sha1( self::SRT ), 0, 12 ), $r['fingerprint'], 'the bytes Mux downloads' );
		$this->assertSame( 'pt-BR', $r['language_hint'] );
	}

	public function test_a_bom_is_fine_and_no_known_language_gives_no_hint(): void {
		$this->put( 'lesson.vtt', "\xEF\xBB\xBF" . self::VTT );
		$r = TrackPolicy::file( self::ID, 5 );
		$this->assertTrue( $r['ok'] );
		$this->assertArrayNotHasKey( 'language_hint', $r );
		$this->assertSame( array( 'ok', 'url', 'kind', 'fingerprint' ), array_keys( $r ) );
	}

	public function test_not_found(): void {
		$this->assertSame( array( 'ok' => false, 'error' => 'not_found' ), TrackPolicy::file( 42, 5 ) ); // not an attachment
		$this->assertSame( 'not_found', TrackPolicy::file( 0, 5 )['error'] );
		$this->file = '';
		$this->assertSame( 'not_found', $this->error() );
		$this->file = $this->uploads . '/2026/12/gone.vtt';
		$this->assertSame( 'not_found', $this->error() );
		$this->file = $this->root . '/outside.vtt';
		file_put_contents( $this->file, self::VTT );
		$this->assertSame( 'not_found', $this->error(), 'outside uploads' );
	}

	public function test_only_a_vtt_or_srt_of_its_own_type(): void {
		$cases = array(
			array( 'lesson.txt', self::SRT, 'text/plain' ),   // an .srt that's really a .txt
			array( 'lesson.vtt', self::VTT, 'text/plain' ),   // a .vtt WordPress didn't type as one
			array( 'lesson.srt', self::SRT, 'text/vtt' ),
			array( 'lesson.json', '{"cues":[]}', 'application/json' ),
			array( 'lesson.png', self::VTT, 'image/png' ),
			array( 'lesson.vtt.php', self::VTT, 'text/vtt' ),
			array( 'vtt', self::VTT, 'text/vtt' ),
		);
		foreach ( $cases as [ $name, $body, $mime ] ) {
			$this->put( $name, $body, $mime );
			$this->assertSame( 'type', $this->error(), $name );
		}
		$this->put( 'LESSON.SRT', self::SRT, 'text/plain' );
		$this->assertTrue( TrackPolicy::file( self::ID, 5 )['ok'], 'any case of extension' );
	}

	public function test_private_by_sources_rules(): void {
		$this->assertSame( array( 'ok' => false, 'error' => 'private' ), TrackPolicy::file( self::ID, 6 ), 'a user who can\'t read it' );
		Functions\when( 'get_post_status' )->justReturn( 'trash' );
		$this->assertSame( 'private', $this->error() );
		Functions\when( 'get_post_status' )->justReturn( 'private' );
		$this->assertSame( 'private', $this->error() );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		file_put_contents( $this->uploads . '/2026/12/.htaccess', "Require all denied\n" );
		$this->assertSame( 'private', $this->error() );
		unlink( $this->uploads . '/2026/12/.htaccess' );
	}

	public function test_an_attachment_in_woocommerce_uploads_is_private(): void {
		mkdir( $this->uploads . '/woocommerce_uploads/2026', 0777, true );
		$this->file = $this->uploads . '/woocommerce_uploads/2026/lesson.en.vtt';
		file_put_contents( $this->file, self::VTT );
		$this->assertSame( 'private', $this->error() );
	}

	public function test_at_most_2_mib(): void {
		$this->put( 'big.vtt', self::VTT . str_repeat( "\n", TrackPolicy::MAX_BYTES + 1 - strlen( self::VTT ) ) );
		$this->assertSame( 'too_large', $this->error() );
		$this->put( 'big.vtt', self::VTT . str_repeat( "\n", TrackPolicy::MAX_BYTES - strlen( self::VTT ) ) );
		$this->assertTrue( TrackPolicy::file( self::ID, 5 )['ok'] );
	}

	public function test_a_file_that_isnt_utf_8_is_encoding(): void {
		$this->put( 'cp1252.srt', "1\n00:00:01,000 --> 00:00:02,000\nIt\x92s fine\n", 'text/plain' );
		$this->assertSame( 'encoding', $this->error() );
		$this->put( 'utf16.vtt', "\xFF\xFE" . mb_convert_encoding( self::VTT, 'UTF-16LE', 'UTF-8' ), 'text/vtt' );
		$this->assertSame( 'encoding', $this->error() );
		$this->put( 'bom-then-bad.vtt', "\xEF\xBB\xBF" . self::VTT . "\xC3\x28" );
		$this->assertSame( 'encoding', $this->error() );
	}

	public function test_unparsable_and_no_cues(): void {
		$this->put( 'nohead.vtt', "00:00:01.000 --> 00:00:02.000\nHello\n" );
		$this->assertSame( 'unparsable', $this->error() );
		$this->put( 'prose.srt', "Just some notes about the lesson.\nNo timings here.\n", 'text/plain' );
		$this->assertSame( 'unparsable', $this->error() );
		$this->put( 'empty.srt', '', 'text/plain' );
		$this->assertSame( 'unparsable', $this->error() );
		$this->put( 'head.vtt', "WEBVTT\n\nNOTE nothing yet\n", 'text/vtt' );
		$this->assertSame( 'no_cues', $this->error() );
		$this->put( 'backwards.srt', "1\n00:00:05,000 --> 00:00:01,000\nends before it starts\n", 'text/plain' );
		$this->assertSame( 'no_cues', $this->error() );
		$this->put( 'blank.srt', "1\n00:00:01,000 --> 00:00:02,000\n<i></i>\n", 'text/plain' );
		$this->assertSame( 'no_cues', $this->error() );
	}

	// Can Mux download it?

	/** @return array<string, array{0: string}> */
	public static function unreachable_urls(): array {
		$urls = array(
			'http'         => 'http://site.example.com/wp-content/uploads/2026/12/lesson.en.vtt',
			'protocolless' => '//site.example.com/wp-content/uploads/2026/12/lesson.en.vtt',
			'relative'     => '/wp-content/uploads/2026/12/lesson.en.vtt',
			'no host'      => 'https:///lesson.en.vtt',
		);
		foreach ( array( 'lcl', 'local', 'localhost', 'test', 'invalid', 'example', 'internal', 'lan', 'home.arpa' ) as $ending ) {
			$urls[ '.' . $ending ] = 'https://mytestsite.' . $ending . '/wp-content/uploads/2026/12/lesson.en.vtt';
		}
		$urls['.LCL. any case, root dot'] = 'https://MyTestSite.LCL./wp-content/uploads/2026/12/lesson.en.vtt';
		$urls['bare localhost']           = 'https://localhost/wp-content/uploads/2026/12/lesson.en.vtt';
		return array_map( static fn( $u ) => array( $u ), $urls );
	}

	#[DataProvider( 'unreachable_urls' )]
	public function test_a_url_mux_cant_reach_is_unreachable( string $url ): void {
		$this->url = $url;
		$this->assertSame( 'unreachable', $this->error() );
		$this->assertSame( array(), $this->validated, 'refused before WordPress is asked' );
	}

	public function test_wp_http_validate_url_has_its_say(): void {
		Functions\when( 'wp_http_validate_url' )->justReturn( false );
		$this->assertSame( 'unreachable', $this->error() );
		$this->url = false;
		$this->assertSame( 'unreachable', $this->error() );
	}

	public function test_a_lookalike_host_isnt_refused(): void {
		$this->url = 'https://test.example.com/wp-content/uploads/2026/12/lesson.en.vtt';
		$this->assertTrue( TrackPolicy::file( self::ID, 5 )['ok'] );
		$this->url = 'https://site.lclx.com/wp-content/uploads/2026/12/lesson.en.vtt';
		$this->assertTrue( TrackPolicy::file( self::ID, 5 )['ok'] );
	}

	public function test_the_site_s_own_host_must_resolve_to_public_addresses_only(): void {
		// wp_http_validate_url() lets the home host through unchecked: a hosts-file or LAN site would pass it.
		$this->url = 'https://mytestsite.dev/wp-content/uploads/2026/12/lesson.en.vtt';
		foreach ( array( array( '127.0.0.1' ), array( '10.0.0.5' ), array( '192.168.1.20' ), array( '172.16.0.9' ), array( '169.254.1.1' ), array( '93.184.215.14', '10.0.0.5' ), false, array() ) as $ips ) {
			$this->dns['mytestsite.dev'] = $ips;
			$this->assertSame( 'unreachable', $this->error(), (string) json_encode( $ips ) );
		}
		$this->assertSame( array(), $this->validated );
		$this->dns['mytestsite.dev'] = array( '93.184.215.14', '151.101.1.1' );
		$this->assertTrue( TrackPolicy::file( self::ID, 5 )['ok'] );
		$this->assertSame( array( $this->url ), $this->validated, 'then WordPress checks the port and user info' );
		// An address as the host is checked the same way.
		$this->url = 'https://10.0.0.5/wp-content/uploads/2026/12/lesson.en.vtt';
		$this->dns['10.0.0.5'] = array( '10.0.0.5' );
		$this->assertSame( 'unreachable', $this->error() );
	}

	public function test_the_test_hook_can_pass_a_private_address(): void {
		$this->url                    = 'https://mytestsite.dev/wp-content/uploads/2026/12/lesson.en.vtt';
		$this->dns['mytestsite.dev'] = array( '127.0.0.1' );
		Filters\expectApplied( 'cueflag_mux_track_url_reachable' )->with( false, $this->url )->andReturn( true );
		$this->assertSame( $this->url, TrackPolicy::file( self::ID, 5 )['url'] );
	}

	public function test_the_test_hook_passes_only_a_literal_true(): void {
		$this->url = 'https://mytestsite.lcl/wp-content/uploads/2026/12/lesson.en.vtt';
		$seen      = array();
		$answer    = 1;
		Filters\expectApplied( 'cueflag_mux_track_url_reachable' )->andReturnUsing(
			static function ( $reachable, $url ) use ( &$seen, &$answer ) {
				$seen[] = array( $reachable, $url );
				return $answer;
			}
		);
		$this->assertSame( 'unreachable', $this->error() );
		$this->assertSame( array( array( false, $this->url ) ), $seen );
		$answer = true;
		$this->assertSame( $this->url, TrackPolicy::file( self::ID, 5 )['url'] );
		// It can refuse a URL Cueflag would send, too.
		$this->url = 'https://site.example.com/wp-content/uploads/2026/12/lesson.en.vtt';
		$answer    = false;
		$this->assertSame( 'unreachable', $this->error() );
		$this->assertSame( array( true, $this->url ), end( $seen ) );
	}

	public function test_a_url_is_sent_percent_encoded(): void {
		$this->put( "le\u{00E7}on 1.en.vtt", self::VTT );
		$this->assertSame( 'https://site.example.com/wp-content/uploads/2026/12/le%C3%A7on%201.en.vtt', TrackPolicy::file( self::ID, 5 )['url'] );
	}

	public function test_refusals_come_in_order(): void {
		// A private file on an unreachable site, too big: private first.
		$this->put( 'big.srt', str_repeat( 'x', TrackPolicy::MAX_BYTES + 1 ), 'text/plain' );
		$this->url = 'https://mytestsite.lcl/big.srt';
		$this->assertSame( 'private', TrackPolicy::file( self::ID, 6 )['error'] );
		$this->assertSame( 'unreachable', TrackPolicy::file( self::ID, 5 )['error'], 'before the file is read' );
		$this->url = 'https://site.example.com/wp-content/uploads/2026/12/big.srt';
		$this->assertSame( 'too_large', TrackPolicy::file( self::ID, 5 )['error'] );
	}

	public function test_the_url_must_name_the_file_vetted(): void {
		foreach ( array(
			'another file'    => 'https://site.example.com/wp-content/uploads/2026/12/other.en.vtt',
			'another folder'  => 'https://site.example.com/wp-content/uploads/2026/11/lesson.en.vtt',
			'a longer name'   => 'https://site.example.com/wp-content/uploads/2026/12/xlesson.en.vtt',
			'no path'         => 'https://site.example.com',
		) as $why => $url ) {
			$this->url = $url;
			$this->assertSame( 'bad_name', $this->error(), $why );
		}
		// Encoded as a URL is fine: its decoded path is the file's.
		$this->url = 'https://cdn.example.com/site/wp-content/uploads/2026/12/%6Cesson.en.vtt?ver=2';
		$this->assertTrue( TrackPolicy::file( self::ID, 5 )['ok'] );
	}

	public function test_a_file_name_a_url_would_misread_is_bad_name(): void {
		foreach ( array( 'lesson%41.en.vtt', 'lesson?.en.vtt', 'lesson#1.en.vtt' ) as $name ) {
			$this->put( $name, self::VTT );
			$this->url = 'https://site.example.com/wp-content/uploads/2026/12/' . rawurlencode( $name );
			$this->assertSame( 'bad_name', $this->error(), $name );
		}
	}

	public function test_errors_come_in_check_order_with_fixed_messages(): void {
		$this->assertSame( array( 'not_found', 'type', 'private', 'unreachable', 'bad_name', 'too_large', 'encoding', 'unparsable', 'no_cues' ), TrackPolicy::ERRORS );
		$messages = array_map( array( TrackPolicy::class, 'message' ), TrackPolicy::ERRORS );
		$this->assertSame( $messages, array_unique( $messages ), 'each its own' );
		$this->assertSame( 'Mux can’t download files from this site.', TrackPolicy::message( 'unreachable' ) );
		$this->assertStringContainsString( 'UTF-8', TrackPolicy::message( 'encoding' ) );
		$this->assertSame( TrackPolicy::message( 'not_found' ), TrackPolicy::message( 'Mux says <b>no</b>' ) );
	}

	// Language hints

	/** @return array<string, array{0: string, 1: ?string}> */
	public static function names(): array {
		return array(
			'dot'               => array( 'lesson.en.vtt', 'en' ),
			'underscore'        => array( 'lesson_es.vtt', 'es' ),
			'hyphen: a word'    => array( 'lesson-es.vtt', null ),
			'underscore region' => array( 'lesson_pt-BR.srt', 'pt-BR' ),
			'dot region'        => array( 'lesson.pt-BR.vtt', 'pt-BR' ),
			'underscore joiner' => array( 'lesson.pt_br.vtt', 'pt-BR' ),
			'how-to'            => array( 'how-to.vtt', null ),
			'say-hi'            => array( 'say-hi.srt', null ),
			'part-ii'           => array( 'part-ii.vtt', null ),
			'learn_to-go'       => array( 'learn_to-go.vtt', null ),
			'intro-to-it'       => array( 'intro-to-it.vtt', null ),
			'unknown script'    => array( 'lesson.zh-abcd.vtt', null ),
			'unknown area'      => array( 'lesson.es-999.vtt', null ),
			'lower region'      => array( 'lesson.en-us.vtt', 'en-US' ),
			'area'              => array( 'lesson.es-419.vtt', 'es-419' ),
			'script'            => array( 'lesson.zh-hant.srt', 'zh-Hant' ),
			'upper'             => array( 'Lesson.FR.SRT', 'fr' ),
			'just the tag'      => array( 'de.vtt', 'de' ),
			'wordpress rename'  => array( 'lesson.es_.vtt', 'es' ),
			'wordpress region'  => array( 'lesson.pt-BR_.srt', 'pt-BR' ),
			'only underscore'   => array( '_.vtt', null ),
			'word, underscore'  => array( 'how-to_.vtt', null ),
			'none'              => array( 'lesson.vtt', null ),
			'not a language'    => array( 'lesson-xx.vtt', null ),
			'part of a word'    => array( 'lessonen.vtt', null ),
			'a word'            => array( 'my-lesson.vtt', null ),
			'a number'          => array( 'lesson-2.vtt', null ),
			'three letters'     => array( 'lesson-eng.vtt', null ),
			'not a region'      => array( 'lesson.en-x.vtt', null ),
		);
	}

	#[DataProvider( 'names' )]
	public function test_language_hints( string $name, ?string $hint ): void {
		$this->assertSame( $hint, TrackPolicy::language_hint( $name ) );
		if ( null !== $hint ) {
			$this->assertSame( 1, preg_match( \Cueflag\Mux\Client::LANGUAGE, $hint ), 'a language Client sends' );
		}
	}
}
