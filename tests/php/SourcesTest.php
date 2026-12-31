<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Fetch;
use Cueflag\Sources;

final class SourcesTest extends TestCase {
	private string $root;
	private string $uploads;
	/** @var array<string, mixed> */
	private array $store = array();
	/** @var array<string, int> */
	private array $ttls = array();
	/** @var array<string, mixed> */
	private array $cache = array();
	private string $env = 'local';
	private ?string $site = null;

	protected function setUp(): void {
		parent::setUp();
		$this->store   = array();
		$this->ttls    = array();
		$this->cache   = array();
		$this->env     = 'local';
		$this->root    = sys_get_temp_dir() . '/cueflag-sources-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
		$this->uploads = $this->root . '/uploads';
		mkdir( $this->uploads . '/2026/09', 0777, true );
		copy( dirname( __DIR__ ) . '/fixtures/transcript/training.json', $this->uploads . '/2026/09/t.json' );
		copy( dirname( __DIR__ ) . '/fixtures/transcript/notes.vtt', $this->uploads . '/2026/09/n.vtt' );
		file_put_contents( $this->root . '/outside.json', '{"paragraphs":[{"text":"secret"}]}' );
		$this->uploads_at( $this->uploads, 'http://site.test/wp-content/uploads' );
		Functions\when( 'wp_get_environment_type' )->alias( fn() => $this->env );
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->store[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl = 0 ) {
				$this->store[ $k ] = $v;
				$this->ttls[ $k ]  = $ttl;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->store[ $k ] );
				return true;
			}
		);
		Functions\when( 'wp_cache_get' )->alias( fn( $k, $g = '' ) => $this->cache[ $g . ':' . $k ] ?? false );
		Functions\when( 'wp_cache_set' )->alias(
			function ( $k, $v, $g = '' ) {
				$this->cache[ $g . ':' . $k ] = $v;
				return true;
			}
		);
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_post_status' )->justReturn( 'publish' ); // what WordPress reports for an attachment of a published post
		Functions\when( 'wp_get_post_parent_id' )->justReturn( 0 );
		Functions\when( 'is_post_status_viewable' )->alias( static fn( $status ) => 'publish' === $status );
		Functions\when( 'home_url' )->justReturn( 'http://site.test' );
		Functions\when( 'site_url' )->justReturn( 'http://site.test' );
		Functions\when( 'content_url' )->justReturn( 'http://site.test/wp-content' );
		Functions\when( 'get_post_type' )->alias( static fn( $id ) => in_array( $id, array( 7, 8, 9, 10, 11 ), true ) ? 'attachment' : 'page' );
		Functions\when( 'get_post_mime_type' )->alias( static fn( $id ) => array( 7 => 'application/json', 8 => 'text/vtt', 9 => 'image/png', 10 => 'application/json', 11 => 'application/json' )[ $id ] ?? false );
		Functions\when( 'get_attached_file' )->alias(
			fn( $id ) => array(
				7  => $this->uploads . '/2026/09/t.json',
				8  => $this->uploads . '/2026/09/n.vtt',
				9  => $this->uploads . '/2026/09/t.json',
				10 => $this->root . '/outside.json',
				11 => $this->uploads . '/2026/09/../../../outside.json',
			)[ $id ] ?? false
		);
	}

	protected function tearDown(): void {
		$this->remove( $this->root );
		if ( isset( $this->site ) ) {
			$this->remove( $this->site );
		}
		parent::tearDown();
	}

	private function uploads_at( string $basedir, string $baseurl ): void {
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => $basedir, 'baseurl' => $baseurl ) );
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

	private function offline(): void {
		Fetch::$fake = function () {
			$this->fail( 'The network was touched.' );
		};
	}

	private function serve( string $body ): void {
		Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => $body, 'error' => '' );
	}

	public function test_normalize(): void {
		$this->assertSame( '', Sources::normalize( '  ' ) );
		$this->assertSame( '', Sources::normalize( null ) );
		$this->assertSame( 'captions', Sources::normalize( 'Captions' ) );
		$this->assertSame( 'captions', Sources::normalize( 'mux' ) );
		$this->assertSame( 'a:11994', Sources::normalize( '11994' ) );
		$this->assertSame( 'a:11994', Sources::normalize( 11994 ) );
		$this->assertSame( 'u:https://media.example.com/647.json', Sources::normalize( 'https://media.example.com/647.json' ) );
		$this->assertSame( 'u:http://site.test/wp-content/uploads/2026/09/t.json', Sources::normalize( 'http://site.test/wp-content/uploads/2026/09/t.json' ) );
		$this->assertNull( Sources::normalize( 'http://media.example.com/647.json' ) ); // remote must be https
		$this->assertNull( Sources::normalize( '0' ) );
		$this->assertNull( Sources::normalize( '007' ) );
		$this->assertNull( Sources::normalize( '1234567890123456789' ) ); // past an int
		$this->assertNull( Sources::normalize( 'javascript:alert(1)' ) );
		$this->assertNull( Sources::normalize( '//media.example.com/647.json' ) );
		$this->assertNull( Sources::normalize( 'ftp://media.example.com/647.json' ) );
		$this->assertNull( Sources::normalize( array( 'x' ) ) );
	}

	public function test_normalize_holds_remote_urls_to_fetch_rules(): void {
		$this->assertNull( Sources::normalize( 'https://user:pw@media.example.com/a.json' ) );
		$this->assertNull( Sources::normalize( 'https://media.example.com:8443/a.json' ) );
		$this->assertNull( Sources::normalize( 'https://[::1]/a.json' ) );
		$this->assertNull( Sources::normalize( "https://media.example.com/a b.json" ) );
		$this->assertNull( Sources::normalize( "https://media.example.com/a\\b.json" ) );
		$this->assertNull( Sources::normalize( 'https://media.example.com/' . str_repeat( 'a', 2001 ) ) );
		$this->assertSame( 'u:HTTPS://media.example.com/a.json', Sources::normalize( 'HTTPS://media.example.com/a.json' ) );
	}

	public function test_normalize_decodes_an_html_encoded_ampersand(): void {
		// The classic editor saves "&" in an attribute as "&amp;" (or wptexturize's "&#038;").
		$this->assertSame( 'u:https://b.example.com/a.json?x=1&y=2', Sources::normalize( 'https://b.example.com/a.json?x=1&amp;y=2' ) );
		$this->assertSame( 'u:https://b.example.com/a.json?x=1&y=2', Sources::normalize( 'https://b.example.com/a.json?x=1&#038;y=2' ) );
	}

	public function test_normalize_refuses_uploads_urls_that_are_not_plain_transcript_paths(): void {
		$base = 'http://site.test/wp-content/uploads/';
		foreach ( array(
			'../outside.json',
			'2026/09/../../../outside.json',
			'2026/09/%2e%2e/%2e%2e/../outside.json',
			'2026/%2E%2E/09/t.json',
			'2026/09/.%2e/t.json',
			'2026%2f09%2ft.json',
			'2026%2F09/t.json',
			'2026%5c09/t.json',
			'2026/09/t.json%00.php',
			'2026/09/%252e%252e/t.json',
			'2026/09/./t.json',
			'2026//09/t.json',
			'2026/09/t.php',
			'2026/09/t.json.php',
			'2026/09/t.phar',
			'2026/09/t',
			'.hidden/t.json',
			'2026/09/C:t.json',
			'2026/09/%ff.json',
		) as $rel ) {
			$this->assertNull( Sources::normalize( $base . $rel ), $rel );
		}
		$this->assertNull( Sources::normalize( "http://site.test/wp-content/uploads/2026/09/t\x01.json" ) );
	}

	public function test_uploads_url_reads_from_disk_in_any_scheme_and_case(): void {
		Functions\expect( 'wp_safe_remote_get' )->never();
		$this->offline();
		foreach ( array(
			'u:https://site.test/wp-content/uploads/2026/09/t.json',
			'u:http://site.test/wp-content/uploads/2026/09/t.json',
			'u:HTTP://SITE.TEST/wp-content/uploads/2026/09/t.json',
			'u:http://site.test:80/wp-content/uploads/2026/09/t.json',
			'u:https://site.test:443/wp-content/uploads/2026/09/t.json',
			'u:http://site.test/wp-content/uploads/2026/09/t.json?ver=2#top',
			'u:http://site.test/wp-content/uploads/2026/09/t.json?/../../../outside.json',
			'u:http://site.test/wp-content/uploads/2026/09/t.json#/../../outside.json',
		) as $source ) {
			$r = Sources::document( $source );
			$this->assertSame( 'ok', $r['status'], $source );
			$this->assertSame( 'json', $r['doc']->source, $source );
		}
		$this->assertSame( 'vtt', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/n.vtt' )['doc']->source );
	}

	public function test_an_encoded_but_plain_name_is_read(): void {
		copy( $this->uploads . '/2026/09/t.json', $this->uploads . '/2026/09/my notes é.json' );
		$this->offline();
		$this->assertSame( 'ok', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/my%20notes%20%C3%A9.json' )['status'] );
	}

	public function test_uploads_url_never_escapes_uploads(): void {
		$this->offline();
		foreach ( array(
			'u:http://site.test/wp-content/uploads/../outside.json',
			'u:http://site.test/wp-content/uploads/2026/09/%2e%2e/%2e%2e/../outside.json',
			'u:http://site.test/wp-content/uploads/2026/09/t.json%00',
			"u:http://site.test/wp-content/uploads/2026/09/t.json\0",
		) as $source ) {
			$this->assertSame( 'error', Sources::document( $source )['status'], $source );
		}
	}

	public function test_a_missing_uploads_file_is_never_fetched(): void {
		Functions\expect( 'wp_safe_remote_get' )->never();
		$this->offline();
		$r = Sources::document( 'u:https://site.test/wp-content/uploads/2026/09/missing.json' );
		$this->assertSame( array( 'error', 'not_found' ), array( $r['status'], $r['error'] ) );
	}

	public function test_a_prefix_lookalike_is_not_uploads(): void {
		$this->assertNull( Sources::normalize( 'http://site.test/wp-content/uploads-old/2026/09/t.json' ) );
		$this->assertNull( Sources::normalize( 'http://site.test.evil.example/wp-content/uploads/2026/09/t.json' ) );
		$this->assertNull( Sources::normalize( 'http://evil.example/wp-content/uploads/2026/09/t.json' ) );
	}

	public function test_symlinks_out_of_uploads_are_refused(): void {
		symlink( $this->root . '/outside.json', $this->uploads . '/2026/09/link.json' );
		symlink( $this->root, $this->uploads . '/2026/escape' );
		file_put_contents( $this->uploads . '/2026/09/code.php', '{"paragraphs":[{"text":"<?php echo 1;"}]}' );
		symlink( $this->uploads . '/2026/09/code.php', $this->uploads . '/2026/09/code.json' );
		$this->offline();
		$this->assertSame( 'not_found', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/link.json' )['error'] );
		$this->assertSame( 'not_found', Sources::document( 'u:http://site.test/wp-content/uploads/2026/escape/outside.json' )['error'] );
		$this->assertSame( 'not_found', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/code.json' )['error'] ); // a .json name for a .php file
	}

	public function test_a_symlinked_uploads_folder_still_works(): void {
		symlink( $this->uploads, $this->root . '/linked-uploads' );
		$this->uploads_at( $this->root . '/linked-uploads', 'http://site.test/wp-content/uploads' );
		$this->offline();
		$this->assertSame( 'ok', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/t.json' )['status'] );
		$this->assertSame( 'ok', Sources::document( 'a:7' )['status'] );
	}

	public function test_a_sibling_folder_sharing_the_prefix_is_outside(): void {
		mkdir( $this->root . '/uploads-evil' );
		copy( $this->uploads . '/2026/09/t.json', $this->root . '/uploads-evil/t.json' );
		symlink( $this->root . '/uploads-evil/t.json', $this->uploads . '/2026/09/sib.json' );
		$this->offline();
		$this->assertSame( 'not_found', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/sib.json' )['error'] );
	}

	public function test_a_transcript_extension_with_another_body_is_unreadable(): void {
		file_put_contents( $this->uploads . '/2026/09/page.json', '<html><?php phpinfo(); ?>' );
		file_put_contents( $this->uploads . '/2026/09/empty.vtt', '' );
		file_put_contents( $this->uploads . '/2026/09/array.json', '[{"paragraphs":[]}]' );
		file_put_contents( $this->uploads . '/2026/09/other.json', '{"name":"not a transcript"}' );
		file_put_contents( $this->uploads . '/2026/09/near.vtt', "WEBVTTX\n\n00:00:01.000 --> 00:00:02.000\nNo." );
		$this->offline();
		foreach ( array( 'page.json', 'empty.vtt', 'array.json', 'other.json', 'near.vtt' ) as $name ) {
			$this->assertSame( 'unreadable', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/' . $name )['error'], $name );
		}
	}

	public function test_an_oversized_file_is_refused_before_it_is_read(): void {
		$h = fopen( $this->uploads . '/2026/09/big.vtt', 'wb' );
		fwrite( $h, "WEBVTT\n\n" );
		ftruncate( $h, Sources::MAX_BYTES + 1 );
		fclose( $h );
		$this->offline();
		$this->assertSame( 'too_large', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/big.vtt' )['error'] );
	}

	public function test_json_past_the_transcript_cap_is_too_large(): void {
		file_put_contents( $this->uploads . '/2026/09/long.json', '{"paragraphs":[{"text":"' . str_repeat( 'a', \Cueflag\Transcript::MAX_BYTES ) . '"}]}' );
		$this->offline();
		$this->assertSame( 'too_large', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/long.json' )['error'] );
	}

	public function test_the_body_is_sniffed_whatever_the_extension(): void {
		copy( $this->uploads . '/2026/09/n.vtt', $this->uploads . '/2026/09/actually-vtt.json' );
		copy( $this->uploads . '/2026/09/t.json', $this->uploads . '/2026/09/actually-json.vtt' );
		$this->offline();
		$this->assertSame( 'vtt', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/actually-vtt.json' )['doc']->source );
		$this->assertSame( 'json', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/actually-json.vtt' )['doc']->source );
	}

	public function test_attachments(): void {
		$this->offline();
		$this->assertSame( array( 'ok', 'json' ), array( Sources::document( 'a:7' )['status'], Sources::document( 'a:7' )['doc']->source ) );
		$this->assertSame( 'vtt', Sources::document( 'a:8' )['doc']->source );
		$this->assertSame( 'error', Sources::document( 'a:9' )['status'] );  // image/png
		$this->assertSame( 'error', Sources::document( 'a:42' )['status'] ); // not an attachment
		$this->assertSame( 'error', Sources::document( 'a:10' )['status'] ); // its file is outside uploads
		$this->assertSame( 'error', Sources::document( 'a:11' )['status'] ); // … by way of ".."
		$this->assertSame( 'error', Sources::document( 'a:0' )['status'] );
		$this->assertSame( 'error', Sources::document( 'a:x' )['status'] );
	}

	public function test_an_attachment_with_a_transcript_mime_but_another_extension_is_refused(): void {
		file_put_contents( $this->uploads . '/2026/09/x.php', '{"paragraphs":[{"text":"x"}]}' );
		Functions\when( 'get_attached_file' )->justReturn( $this->uploads . '/2026/09/x.php' );
		$this->assertSame( 'error', Sources::document( 'a:7' )['status'] );
		Functions\when( 'get_attached_file' )->justReturn( 'phar://' . $this->uploads . '/2026/09/t.json' );
		$this->assertSame( 'error', Sources::document( 'a:7' )['status'] );
	}

	// vet_attachment(): a captions file for Mux (captions plan Task 2) passes the same privacy rules,
	// as a .vtt or .srt only; every existing path still refuses .srt.

	private function with_srt(): string {
		$srt = $this->uploads . '/2026/09/s.srt';
		file_put_contents( $srt, "1\n00:00:01,000 --> 00:00:02,000\nHello\n" );
		Functions\when( 'get_post_type' )->alias( static fn( $id ) => in_array( $id, array( 7, 8, 12 ), true ) ? 'attachment' : 'page' );
		Functions\when( 'get_post_mime_type' )->alias( static fn( $id ) => array( 7 => 'application/json', 8 => 'text/vtt', 12 => 'text/plain' )[ $id ] ?? false );
		Functions\when( 'get_attached_file' )->alias( fn( $id ) => array( 7 => $this->uploads . '/2026/09/t.json', 8 => $this->uploads . '/2026/09/n.vtt', 12 => $srt )[ $id ] ?? false );
		Functions\when( 'user_can' )->alias( static fn( $user, $cap, $id ) => 5 === $user && 'read_post' === $cap );
		return (string) realpath( $srt );
	}

	public function test_vet_attachment_passes_a_vtt_or_srt_and_refuses_json(): void {
		$srt = $this->with_srt();
		$this->assertSame( array( realpath( $this->uploads . '/2026/09/n.vtt' ), '' ), Sources::vet_attachment( 8, 5 ) );
		$this->assertSame( array( $srt, '' ), Sources::vet_attachment( 12, 5 ) );
		$this->assertSame( array( null, 'not_found' ), Sources::vet_attachment( 7, 5 ), 'a .json is a transcript, never a track' );
		$this->assertSame( array( null, 'not_found' ), Sources::vet_attachment( 42, 5 ) );
		$asked = 0;
		Functions\when( 'get_post_type' )->alias(
			static function () use ( &$asked ) {
				++$asked;
				return 'attachment';
			}
		);
		$this->assertSame( array( null, 'not_found' ), Sources::vet_attachment( 0, 5 ) );
		$this->assertSame( array( null, 'not_found' ), Sources::vet_attachment( -12, 5 ) );
		$this->assertSame( 0, $asked, 'nothing is looked up for an ID that can\'t be one' );
		$this->with_srt();
		$this->assertSame( array( null, 'private' ), Sources::vet_attachment( 12, 6 ), 'the owner must be able to read it' );
		$this->assertSame( array( $srt, '' ), Sources::vet_attachment( 12, null ), 'no owner: a published one' );
	}

	public function test_existing_paths_still_refuse_an_srt(): void {
		$this->with_srt();
		$this->offline();
		$this->assertSame( array( 'status' => 'error', 'error' => 'not_found' ), Sources::document( 'a:12', '', '', 5 ) );
		$this->assertSame( array( 'status' => 'error', 'error' => 'not_found' ), Sources::cues( 'a:12', 5 ) );
		$this->assertNull( Sources::normalize( 'http://site.test/wp-content/uploads/2026/09/s.srt' ) );
		$this->assertSame( 'error', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/s.srt' )['status'] );
		$this->assertSame( 'ok', Sources::document( 'a:7', '', '', 5 )['status'], 'and still read a .json' );
	}

	public function test_vet_attachment_holds_an_srt_to_the_privacy_rules(): void {
		$this->with_srt();
		Functions\when( 'get_post_status' )->alias( static fn( $id ) => 12 === $id ? 'trash' : 'publish' );
		$this->assertSame( array( null, 'private' ), Sources::vet_attachment( 12, 5 ) );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		file_put_contents( $this->uploads . '/2026/09/.htaccess', "<Files \"s.srt\">\nRequire all denied\n</Files>\n" );
		$this->assertSame( array( null, 'private' ), Sources::vet_attachment( 12, 5 ) );
		unlink( $this->uploads . '/2026/09/.htaccess' );
		mkdir( $this->uploads . '/woocommerce_uploads' );
		copy( $this->uploads . '/2026/09/s.srt', $this->uploads . '/woocommerce_uploads/s.srt' );
		Functions\when( 'get_attached_file' )->justReturn( $this->uploads . '/woocommerce_uploads/s.srt' );
		$this->assertSame( array( null, 'private' ), Sources::vet_attachment( 12, 5 ) );
		// A name that's neither, as typed or behind a symlink, and a file outside uploads.
		file_put_contents( $this->uploads . '/2026/09/s.txt', "1\n00:00:01,000 --> 00:00:02,000\nHello\n" );
		Functions\when( 'get_attached_file' )->justReturn( $this->uploads . '/2026/09/s.txt' );
		$this->assertSame( array( null, 'not_found' ), Sources::vet_attachment( 12, 5 ) );
		symlink( $this->uploads . '/2026/09/s.txt', $this->uploads . '/2026/09/link.srt' );
		Functions\when( 'get_attached_file' )->justReturn( $this->uploads . '/2026/09/link.srt' );
		$this->assertSame( array( null, 'not_found' ), Sources::vet_attachment( 12, 5 ) );
		file_put_contents( $this->root . '/outside.srt', "1\n00:00:01,000 --> 00:00:02,000\nsecret\n" );
		Functions\when( 'get_attached_file' )->justReturn( $this->uploads . '/2026/09/../../../outside.srt' );
		$this->assertSame( array( null, 'not_found' ), Sources::vet_attachment( 12, 5 ) );
	}

	public function test_multisite_main_site_cannot_read_another_sites_uploads(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		mkdir( $this->uploads . '/sites/2/2026', 0777, true );
		copy( $this->uploads . '/2026/09/t.json', $this->uploads . '/sites/2/2026/t.json' );
		$this->offline();
		$this->assertSame( 'ok', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/t.json' )['status'] );
		$this->assertSame( 'error', Sources::document( 'u:http://site.test/wp-content/uploads/sites/2/2026/t.json' )['status'] );
		// A subsite's own uploads folder is uploads/sites/2.
		$this->uploads_at( $this->uploads . '/sites/2', 'http://site.test/wp-content/uploads/sites/2' );
		$this->assertSame( 'ok', Sources::document( 'u:http://site.test/wp-content/uploads/sites/2/2026/t.json' )['status'] );
		$this->assertSame( 'error', Sources::document( 'u:http://site.test/wp-content/uploads/sites/2/../../2026/09/t.json' )['status'] );
	}

	public function test_a_file_is_parsed_once_per_version(): void {
		$this->offline();
		Sources::document( 'a:7' );
		$this->assertCount( 1, $this->cache );
		$key = array_key_first( $this->cache );
		$this->assertStringStartsWith( 'cueflag:', $key );
		$this->assertIsArray( $this->cache[ $key ]['paragraphs'] );
		$this->cache[ $key ]['paragraphs'][0]['text'] = 'From the cache.';
		$this->assertSame( 'From the cache.', Sources::document( 'a:7' )['doc']->paragraphs[0]['text'] );
		file_put_contents( $this->uploads . '/2026/09/t.json', str_replace( 'Welcome', 'Hello', (string) file_get_contents( $this->uploads . '/2026/09/t.json' ) ) . ' ' );
		clearstatcache();
		$this->assertStringStartsWith( 'Hello', Sources::document( 'a:7' )['doc']->paragraphs[0]['text'] );
	}

	public function test_remote_is_fetched_once_and_cached_parsed(): void {
		$calls       = 0;
		Fetch::$fake = function ( $url, $max ) use ( &$calls ) {
			++$calls;
			$this->assertSame( Sources::MAX_BYTES, $max );
			return array( 'ok' => true, 'status' => 200, 'body' => (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcript/training.json' ), 'error' => '' );
		};
		Sources::document( 'u:https://media.example.com/647.json' );
		$this->assertSame( 'ok', Sources::document( 'u:https://media.example.com/647.json' )['status'] );
		$this->assertSame( 1, $calls );
		$docs = array_filter( $this->store, 'is_array' );
		$this->assertCount( 1, $docs );
		$key = array_key_first( $docs );
		$this->assertMatchesRegularExpression( '/^cueflag_doc_[0-9a-f]{24}$/', $key );
		$this->assertIsArray( $docs[ $key ]['paragraphs'] ); // the parsed shape, not the body
		$this->assertSame( 12 * HOUR_IN_SECONDS, $this->ttls[ $key ] );
		$this->assertStringNotContainsString( 'media.example.com', serialize( $this->store ) );
	}

	public function test_the_cache_is_namespaced_by_environment(): void {
		$calls = 0;
		Fetch::$fake = function () use ( &$calls ) {
			++$calls;
			return array( 'ok' => true, 'status' => 200, 'body' => (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcript/training.json' ), 'error' => '' );
		};
		Sources::document( 'u:https://media.example.com/647.json' );
		$this->env = 'production';
		Sources::document( 'u:https://media.example.com/647.json' );
		$this->assertSame( 2, $calls );
	}

	public function test_remote_failure_is_cached_briefly(): void {
		$calls       = 0;
		Fetch::$fake = function () use ( &$calls ) {
			++$calls;
			return array( 'ok' => false, 'status' => 404, 'body' => '', 'error' => 'http_404' );
		};
		$this->assertSame( 'http_404', Sources::document( 'u:https://media.example.com/gone.json' )['error'] );
		$this->assertSame( 'http_404', Sources::document( 'u:https://media.example.com/gone.json' )['error'] );
		$this->assertSame( 1, $calls );
		$this->assertContains( 5 * MINUTE_IN_SECONDS, $this->ttls );
		Sources::flush( 'u:https://media.example.com/gone.json' );
		Sources::document( 'u:https://media.example.com/gone.json' );
		$this->assertSame( 2, $calls );
	}

	public function test_an_odd_error_code_is_not_passed_on(): void {
		Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 0, 'body' => '', 'error' => 'Failed https://media.example.com/a.json?sig=1' );
		$this->assertSame( 'fetch_failed', Sources::document( 'u:https://media.example.com/a.json' )['error'] );
	}

	public function test_a_second_request_waits_out_a_fetch_in_progress(): void {
		$this->store[ Sources::cache_key( 'u:https://media.example.com/a.json' ) . '_lock' ] = 1;
		$this->offline();
		$this->assertSame( 'busy', Sources::document( 'u:https://media.example.com/a.json' )['status'] );
	}

	public function test_the_lock_is_released(): void {
		$key         = Sources::cache_key( 'u:https://media.example.com/a.json' );
		$held        = false;
		Fetch::$fake = function () use ( &$held, $key ) {
			$held = isset( $this->store[ $key . '_lock' ] );
			return array( 'ok' => false, 'status' => 500, 'body' => '', 'error' => 'http_500' );
		};
		Sources::document( 'u:https://media.example.com/a.json' );
		$this->assertTrue( $held );
		$this->assertArrayNotHasKey( $key . '_lock', $this->store );
	}

	public function test_a_document_too_large_to_cache_is_served_but_not_cached(): void {
		$vtt = "WEBVTT\n\n";
		for ( $i = 0; $i < 19000; $i++ ) {
			$vtt .= sprintf( "%02d:%02d:%02d.000 --> %02d:%02d:%02d.900\n%s\n\n", intdiv( $i, 3600 ), intdiv( $i, 60 ) % 60, $i % 60, intdiv( $i, 3600 ), intdiv( $i, 60 ) % 60, $i % 60, str_repeat( 'word ', 18 ) . $i . '.' );
		}
		$this->serve( $vtt );
		$this->assertSame( 'ok', Sources::document( 'u:https://media.example.com/huge.vtt' )['status'] );
		$this->assertSame( array(), array_filter( $this->store, 'is_array' ) );
	}

	public function test_garbage_body(): void {
		$this->serve( '<html>' );
		$this->assertSame( 'unreadable', Sources::document( 'u:https://media.example.com/x' )['error'] );
	}

	public function test_parse_sniffs_robustly(): void {
		$json = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcript/training.json' );
		$this->assertSame( 'json', Sources::parse( "\xEF\xBB\xBF \n\t" . $json )?->source );
		$this->assertSame( 'vtt', Sources::parse( "\xEF\xBB\xBF\r\nWEBVTT\r\n\r\n00:00:01.000 --> 00:00:02.000\r\nHi." )?->source );
		$this->assertSame( 'vtt', Sources::parse( "WEBVTT\tKind: captions\n\n00:00:01.000 --> 00:00:02.000\nHi." )?->source );
		$this->assertNull( Sources::parse( "WEBVTTX\n\n00:00:01.000 --> 00:00:02.000\nHi." ) );
		$this->assertNull( Sources::parse( "\xFF\xFE{\x00" ) ); // UTF-16
		$this->assertNull( Sources::parse( '["paragraphs"]' ) );
		$this->assertNull( Sources::parse( '' ) );
		$this->assertNull( Sources::parse( '{"paragraphs": [' ) );
		$this->assertNull( Sources::parse( str_repeat( ' ', 5000 ) . 'WEBVTT' ) ); // a transcript starts near the start
	}

	public function test_cues_for_a_captions_file(): void {
		$r = Sources::cues( 'a:8' );
		$this->assertSame( 'ok', $r['status'] );
		$this->assertSame( 'Thanks, Blaine.', $r['cues'][2][2] );
		$this->assertSame( array( 9.0, 11.0 ), array( $r['cues'][2][0], $r['cues'][2][1] ) );
		$this->assertSame( array( 'error', 'bad_source' ), array( Sources::cues( 'captions' )['status'], Sources::cues( 'captions' )['error'] ) );
		$this->assertSame( 'none', Sources::cues( '' )['status'] );
	}

	public function test_a_captions_transcript_from_a_captions_file(): void {
		$r = Sources::document( 'captions', '', 'a:8' );
		$this->assertSame( array( 'ok', 'captions' ), array( $r['status'], $r['doc']->source ) );
		$this->assertSame( 'none', Sources::document( 'captions', '', '' )['status'] ); // no media, no file
	}

	public function test_an_unknown_descriptor_is_an_error(): void {
		$this->assertSame( array( 'error', 'bad_source' ), array( Sources::document( 'x:1' )['status'], Sources::document( 'x:1' )['error'] ) );
		$this->assertSame( 'none', Sources::document( '' )['status'] );
	}

	public function test_debug_comment_redacts_and_only_for_editors(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$c = Sources::debug( 'u:https://bucket.example.com/a.json?X-Amz-Signature=abc', 'http_403', true );
		$this->assertSame( '<!-- Cueflag: transcript https://bucket.example.com/a.json failed (http_403) -->', $c );
		$this->assertSame( '<!-- Cueflag: transcript https://bucket.example.com/a- -b.json failed (x) -->', Sources::debug( 'u:https://u:p@bucket.example.com/a--b.json#t', 'x', true ) );
		$this->assertSame( '<!-- Cueflag: transcript a:1 failed (unknown) -->', Sources::debug( 'a:1', '--> <b>', true ) );
		$this->assertSame( '', Sources::debug( 'a:1', 'x', false ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( '', Sources::debug( 'a:1', 'x', true ) );
	}

	public function test_multisite_guard_ignores_case(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		foreach ( array( 'sites', 'Sites', 'SITES' ) as $dir ) {
			@mkdir( $this->uploads . '/' . $dir . '/2', 0777, true );
			copy( $this->uploads . '/2026/09/t.json', $this->uploads . '/' . $dir . '/2/t.json' );
		}
		$this->offline();
		foreach ( array( 'sites/2/t.json', 'Sites/2/t.json', 'SITES/2/t.json', '%53ites/2/t.json', '%73ITES/2/t.json' ) as $rel ) {
			$this->assertSame( 'error', Sources::document( 'u:http://site.test/wp-content/uploads/' . $rel )['status'], $rel );
		}
	}

	public function test_the_lock_is_released_when_fetch_throws(): void {
		$key         = Sources::cache_key( 'u:https://media.example.com/a.json' );
		Fetch::$fake = static function () {
			throw new \RuntimeException( 'boom' );
		};
		try {
			Sources::document( 'u:https://media.example.com/a.json' );
			$this->fail( 'No exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		$this->assertArrayNotHasKey( $key . '_lock', $this->store );
	}

	public function test_a_fetch_finished_by_another_request_is_used(): void {
		$key = Sources::cache_key( 'u:https://media.example.com/647.json' );
		$doc = Sources::parse( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcript/training.json' ) );
		$this->assertNotNull( $doc );
		// The first read misses; by the time the lock is taken, another request has stored the document.
		$reads = 0;
		Functions\when( 'get_transient' )->alias(
			function ( $k ) use ( &$reads, $key, $doc ) {
				if ( $k === $key && 1 === ++$reads ) {
					return false;
				}
				return $k === $key ? $doc->to_array() : ( $this->store[ $k ] ?? false );
			}
		);
		$this->offline();
		$this->assertSame( 'ok', Sources::document( 'u:https://media.example.com/647.json' )['status'] );
	}

	public function test_lookalike_uploads_urls_on_this_site_are_refused_not_fetched(): void {
		Functions\expect( 'wp_safe_remote_get' )->never();
		$this->offline();
		foreach ( array(
			'https://site.test/wp-content/Uploads/2026/09/t.json',
			'https://site.test/wp-content/%75ploads/2026/09/t.json',
			'https://site.test//wp-content/uploads/2026/09/t.json',
			'https://site.test/wp-content/./uploads/2026/09/t.json',
			'https://site.test/wp-content/uploads%2F2026/09/t.json',
			'https://SITE.TEST/wp-json/wp/v2/posts',
			'https://site.test:443/wp-content/uploads/../wp-config.json',
			'https://site.test./wp-content/Uploads/2026/09/t.json',
		) as $url ) {
			$this->assertNull( Sources::normalize( $url ), $url );
			$this->assertSame( 'error', Sources::document( 'u:' . $url )['status'], $url );
		}
		$this->assertSame( 'ok', Sources::document( 'u:https://site.test./wp-content/uploads/2026/09/t.json' )['status'] ); // a root-dot host is this site, read from disk
	}

	public function test_a_deny_all_htaccess_makes_a_folder_private(): void {
		$this->offline();
		foreach ( array(
			'own'    => array( 'p1/t.json', 'p1', "Order Deny,Allow\nDeny from all\n" ),
			'parent' => array( 'p2/deep/er/t.json', 'p2', "deny   FROM\tall" ),
			'apache' => array( 'p3/t.vtt', 'p3', "Require all denied\n" ),
		) as $case => [ $rel, $dir, $rule ] ) {
			mkdir( $this->uploads . '/' . dirname( $rel ), 0777, true );
			copy( $this->uploads . '/2026/09/' . ( str_ends_with( $rel, '.vtt' ) ? 'n.vtt' : 't.json' ), $this->uploads . '/' . $rel );
			$this->assertSame( 'ok', Sources::document( 'u:http://site.test/wp-content/uploads/' . $rel )['status'], $case );
			file_put_contents( $this->uploads . '/' . $dir . '/.htaccess', $rule );
			$this->assertSame( 'private', Sources::document( 'u:http://site.test/wp-content/uploads/' . $rel )['error'], $case );
		}
	}

	public function test_a_deny_rule_for_other_files_only_is_not_private(): void {
		// Security plugins block PHP in uploads with a <Files> or <FilesMatch> block in the root .htaccess.
		file_put_contents( $this->uploads . '/.htaccess', "# BEGIN Hardening\n<Files *.php>\nDeny from all\n</Files>\n<FilesMatch \"\\.(?:php|phtml|phar)$\">\n  Require all denied\n</FilesMatch>\n<Files ~ \"\\.sh$\">\ndeny from all\n</Files>\n# deny from all, in a comment\n" );
		$this->offline();
		$this->assertSame( 'ok', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/t.json' )['status'] );
		// … but a block that matches the transcript does deny it.
		file_put_contents( $this->uploads . '/2026/.htaccess', "<FilesMatch \"\\.(json|vtt)$\">\nDeny from all\n</FilesMatch>\n" );
		$this->assertSame( 'private', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/t.json' )['error'] );
		file_put_contents( $this->uploads . '/2026/.htaccess', "<Files \"t.json\">\nRequire all denied\n</Files>\n" );
		$this->assertSame( 'private', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/t.json' )['error'] );
		file_put_contents( $this->uploads . '/2026/.htaccess', "<FilesMatch \"[\">\nDeny from all\n</FilesMatch>\n" ); // a pattern PHP can't read: deny
		$this->assertSame( 'private', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/t.json' )['error'] );
	}

	public function test_an_attachment_in_a_private_folder_is_private(): void {
		mkdir( $this->uploads . '/presto-player-private' );
		copy( $this->uploads . '/2026/09/t.json', $this->uploads . '/presto-player-private/t.json' );
		file_put_contents( $this->uploads . '/presto-player-private/.htaccess', 'deny from all' );
		Functions\when( 'get_attached_file' )->justReturn( $this->uploads . '/presto-player-private/t.json' );
		$this->assertSame( 'private', Sources::document( 'a:7' )['error'] );
	}

	public function test_private_upload_dirs_are_always_refused(): void {
		foreach ( array( 'woocommerce_uploads/2026', 'edd/2026', 'Woocommerce_Uploads/x', 'members/only' ) as $dir ) {
			mkdir( $this->uploads . '/' . $dir, 0777, true );
			copy( $this->uploads . '/2026/09/t.json', $this->uploads . '/' . $dir . '/t.json' );
		}
		$this->offline();
		$this->assertSame( 'private', Sources::document( 'u:http://site.test/wp-content/uploads/woocommerce_uploads/2026/t.json' )['error'] );
		$this->assertSame( 'private', Sources::document( 'u:http://site.test/wp-content/uploads/edd/2026/t.json' )['error'] );
		$this->assertSame( 'private', Sources::document( 'u:http://site.test/wp-content/uploads/Woocommerce_Uploads/x/t.json' )['error'] );
		$this->assertSame( 'ok', Sources::document( 'u:http://site.test/wp-content/uploads/members/only/t.json' )['status'] );
		Filters\expectApplied( 'cueflag_private_upload_dirs' )->andReturn( array( '/members/', 7, '' ) );
		$this->assertSame( 'private', Sources::document( 'u:http://site.test/wp-content/uploads/members/only/t.json' )['error'] );
		$this->assertSame( 'ok', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/t.json' )['status'] ); // '' is not "everything"
	}

	public function test_a_private_dir_name_is_a_whole_folder(): void {
		mkdir( $this->uploads . '/edd-public' );
		copy( $this->uploads . '/2026/09/t.json', $this->uploads . '/edd-public/t.json' );
		$this->offline();
		$this->assertSame( 'ok', Sources::document( 'u:http://site.test/wp-content/uploads/edd-public/t.json' )['status'] );
	}

	public function test_trashed_and_private_attachments_are_refused(): void {
		Functions\when( 'get_post_status' )->alias( static fn( $id ) => array( 7 => 'trash', 8 => 'private' )[ $id ] ?? 'publish' );
		$this->assertSame( 'private', Sources::document( 'a:7' )['error'] );
		$this->assertSame( 'private', Sources::document( 'a:8' )['error'] );
		$this->assertSame( 'private', Sources::cues( 'a:8' )['error'] );
	}

	public function test_an_owner_must_be_able_to_read_the_attachment(): void {
		$asked = array();
		Functions\when( 'user_can' )->alias(
			static function ( $user, $cap, $id ) use ( &$asked ) {
				$asked[] = array( $user, $cap, $id );
				return 5 === $user;
			}
		);
		$this->offline();
		$this->assertSame( 'ok', Sources::document( 'a:7', '', '', 5 )['status'] );
		$this->assertSame( array( 5, 'read_post', 7 ), $asked[0] );
		$this->assertSame( 'private', Sources::document( 'a:7', '', '', 6 )['error'] );
		$this->assertSame( 'private', Sources::cues( 'a:8', 6 )['error'] );
		$this->assertSame( 'ok', Sources::cues( 'a:8', 5 )['status'] );
		$this->assertSame( 'ok', Sources::document( 'a:7' )['status'] ); // no owner: no capability check
		$this->assertCount( 4, $asked );
		// The owner rides through a captions transcript to its captions file.
		$this->assertSame( 'none', Sources::document( 'captions', '', 'a:8', 6 )['status'] ); // refused, so on to the providers: none for no media
		$this->assertSame( 'ok', Sources::document( 'captions', '', 'a:8', 5 )['status'] );
	}

	public function test_too_large_and_unreadable_remote_bodies_are_remembered_for_the_full_ttl(): void {
		$key = Sources::cache_key( 'u:https://media.example.com/x' );
		$this->serve( '<html>' );
		Sources::document( 'u:https://media.example.com/x' );
		$this->assertSame( array( 'unreadable', 12 * HOUR_IN_SECONDS ), array( $this->store[ $key . '_miss' ], $this->ttls[ $key . '_miss' ] ) );
		Sources::flush( 'u:https://media.example.com/x' );
		Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 200, 'body' => '', 'error' => 'too_large' );
		Sources::document( 'u:https://media.example.com/x' );
		$this->assertSame( array( 'too_large', 12 * HOUR_IN_SECONDS ), array( $this->store[ $key . '_miss' ], $this->ttls[ $key . '_miss' ] ) );
		Sources::flush( 'u:https://media.example.com/x' );
		Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 503, 'body' => '', 'error' => 'http_503' );
		Sources::document( 'u:https://media.example.com/x' );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $this->ttls[ $key . '_miss' ] );
	}

	public function test_large_json_on_disk_is_refused_before_its_body_is_read(): void {
		$path = $this->uploads . '/2026/09/long.json';
		$h    = fopen( $path, 'wb' );
		fwrite( $h, '{"paragraphs":' );
		ftruncate( $h, \Cueflag\Transcript::MAX_BYTES + 1 ); // sparse: reading it would take time, not disk
		fclose( $h );
		$this->offline();
		$this->assertSame( 'too_large', Sources::document( 'u:http://site.test/wp-content/uploads/2026/09/long.json' )['error'] );
	}

	/** Puts $rules in uploads/p/.htaccess beside a transcript, and says what reading it gives. */
	private function behind( string $rules ): string {
		@mkdir( $this->uploads . '/p' );
		copy( $this->uploads . '/2026/09/t.json', $this->uploads . '/p/t.json' );
		file_put_contents( $this->uploads . '/p/.htaccess', $rules );
		$r = Sources::document( 'u:http://site.test/wp-content/uploads/p/t.json' );
		return $r['error'] ?? $r['status'];
	}

	public function test_any_access_rule_apache_would_enforce_makes_a_folder_private(): void {
		$this->offline();
		foreach ( array(
			'ip'            => "Require ip 10.0.0.1\n",
			'local'         => "Require local\n",
			'basic auth'    => "AuthType Basic\nAuthName \"Members\"\nAuthUserFile /etc/htpasswd\nRequire valid-user\n",
			'auth alone'    => "AuthType Basic\n",
			'2.2 allow'     => "Order Allow,Deny\nAllow from 10.0.0.1\n",
			'allow alone'   => "ALLOW from 10.0.0.1\n",
			'order alone'   => "order deny,allow\n",
			'satisfy'       => "Satisfy any\n",
			'require all'   => "<RequireAll>\nRequire all granted\nRequire not ip 0.0.0.0/0\n</RequireAll>\n",
			'forbidden'     => "RewriteEngine On\nRewriteRule .* - [F,L]\n",
			'php gate'      => "RewriteEngine On\nRewriteRule ^(.*)$ /gate.php?file=$1 [L,QSA]\n",
			'continued'     => "Deny \\\n from all\n",
			'continued sp'  => "Options -Indexes \\  \n",
			'comment cont'  => "# a comment that Apache continues \\\nRequire ip 10.0.0.1\n",
			'padded'        => str_repeat( "# padding padding padding padding padding padding padding\n", 1200 ) . "Deny from all\n",
			'indented'      => "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n",
			'unclosed'      => "<Files *.php>\nRequire all denied\n",
			'matching'      => "<FilesMatch \"\\.json$\">\nRequire ip 10.0.0.1\n</FilesMatch>\n",
		) as $case => $rules ) {
			$this->assertSame( 'private', $this->behind( $rules ), $case );
		}
	}

	public function test_rules_that_let_everyone_in_are_not_private(): void {
		$this->offline();
		foreach ( array(
			'granted'    => "Require all granted\n",
			'allow all'  => "Allow from all\n",
			'options'    => "Options -Indexes\n",
			'php only'   => "<Files *.php>\nOrder allow,deny\nDeny from all\nRequire all denied\n</Files>\n<FilesMatch \"\\.(?:php|phtml)$\">\nRewriteRule .* - [F]\n</FilesMatch>\n",
			'wordfence'  => "# BEGIN Wordfence code execution protection\n<IfModule mod_php7.c>\nphp_flag engine 0\n</IfModule>\n\nAddHandler cgi-script .php .phtml .php3 .pl .py .jsp .asp .htm .shtml .sh .cgi\nOptions -ExecCGI\n# END Wordfence code execution protection\n",
			// FluentCommunity writes literal "\n"s, so its whole file is one comment line.
			'fluent'     => '# END FluentCommunity\n# Disable parsing of PHP for some server configurations.\n<Files *>\nSetHandler none\nSetHandler default-handler\nOptions -ExecCGI\nRemoveHandler .cgi .php\n</Files>\n# END FluentCommunity',
			'comment'    => "# Deny from all\n# Require ip 10.0.0.1\n",
		) as $case => $rules ) {
			$this->assertSame( 'ok', $this->behind( $rules ), $case );
		}
	}

	/** A site whose uploads sit under ABSPATH, as WordPress's do; the source for uploads/2026/t.json. */
	private function wp_site(): string {
		$this->site = rtrim( ABSPATH, '/' ) . '/cueflag-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->site . '/wp-content/uploads/2026', 0777, true );
		copy( $this->uploads . '/2026/09/t.json', $this->site . '/wp-content/uploads/2026/t.json' );
		$this->uploads_at( $this->site . '/wp-content/uploads', 'http://site.test/wp-content/uploads' );
		$this->offline();
		return 'u:http://site.test/wp-content/uploads/2026/t.json';
	}

	public function test_htaccess_files_up_to_the_wordpress_root_count(): void {
		$url = $this->wp_site();
		// WordPress's own permalink rules (and a security plugin's) sit in the root: not a denial.
		file_put_contents( $this->site . '/.htaccess', "# BEGIN WordPress\nRewriteEngine On\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule . /index.php [L]\n<Files wp-config.php>\nRequire all denied\n</Files>\n# END WordPress\n" );
		$this->assertSame( 'ok', Sources::document( $url )['status'] );
		// A staging site behind Basic auth: the rule gates the page too, so the transcript is no more private than it.
		file_put_contents( $this->site . '/.htaccess', "AuthType Basic\nAuthName \"Staging\"\nAuthUserFile /etc/htpasswd\nRequire valid-user\nOrder deny,allow\nDeny from all\nSatisfy any\n", FILE_APPEND );
		file_put_contents( $this->site . '/wp-content/.htaccess', "Require ip 10.0.0.1\nOptions -Indexes \\\n" );
		$this->assertSame( 'ok', Sources::document( $url )['status'] );
		// A deny scoped to transcripts, above uploads, does count.
		file_put_contents( $this->site . '/.htaccess', "<FilesMatch \"\\.json$\">\nRequire all denied\n</FilesMatch>\n", FILE_APPEND );
		$this->assertSame( 'private', Sources::document( $url )['error'] );
		file_put_contents( $this->site . '/.htaccess', '' );
		file_put_contents( $this->site . '/wp-content/.htaccess', "<Files \"*.json\">\nAuthType Basic\nRequire valid-user\n</Files>\n" );
		$this->assertSame( 'private', Sources::document( $url )['error'] );
		file_put_contents( $this->site . '/wp-content/.htaccess', "<Files \"*.vtt\">\nDeny from all\n</Files>\n" ); // scoped to other files
		$this->assertSame( 'ok', Sources::document( $url )['status'] );
	}

	public function test_a_filter_has_the_last_word(): void {
		$this->offline();
		$seen = array();
		Filters\expectApplied( 'cueflag_upload_is_private' )->andReturnUsing(
			static function ( $private, $path ) use ( &$seen ) {
				$seen[] = array( $private, basename( $path ) );
				return ! $private;
			}
		);
		$this->assertSame( 'private', $this->behind( "Options -Indexes\n" ) );
		$this->assertSame( 'ok', $this->behind( "Deny from all\n" ) );
		$this->assertSame( array( array( false, 't.json' ), array( true, 't.json' ) ), $seen );
	}

	public function test_an_attachment_whose_parent_is_trashed_is_refused(): void {
		// get_post_status() gives such an attachment its parent's status from before the trash.
		Functions\when( 'wp_get_post_parent_id' )->alias( static fn( $id ) => 7 === $id ? 70 : 0 );
		Functions\when( 'get_post_status' )->alias( static fn( $id ) => 70 === $id ? 'trash' : 'publish' );
		Functions\when( 'user_can' )->justReturn( true );
		$this->assertSame( 'private', Sources::document( 'a:7' )['error'] );
		$this->assertSame( 'private', Sources::document( 'a:7', '', '', 5 )['error'] );
		$this->assertSame( 'ok', Sources::document( 'a:8' )['status'] );
	}

	public function test_without_an_owner_only_a_viewable_attachment_is_read(): void {
		Functions\when( 'get_post_status' )->alias( static fn( $id ) => array( 7 => 'draft', 8 => 'pending', 10 => 'future' )[ $id ] ?? 'publish' );
		Functions\when( 'get_attached_file' )->justReturn( $this->uploads . '/2026/09/t.json' );
		Functions\when( 'user_can' )->justReturn( true );
		$this->offline();
		foreach ( array( 7, 8, 10 ) as $id ) {
			$this->assertSame( 'private', Sources::document( 'a:' . $id )['error'], (string) $id );
			$this->assertSame( 'ok', Sources::document( 'a:' . $id, '', '', 5 )['status'], (string) $id ); // its author may
		}
	}

	public function test_home_and_site_hosts_are_this_site(): void {
		Functions\when( 'home_url' )->justReturn( 'https://www.site.test/blog' );
		Functions\when( 'site_url' )->justReturn( 'https://wp.site.test:8443' );
		Functions\expect( 'wp_safe_remote_get' )->never();
		$this->offline();
		$this->assertSame( 'ok', Sources::document( 'u:https://www.site.test/wp-content/uploads/2026/09/t.json' )['status'] );
		$this->assertSame( 'ok', Sources::document( 'u:http://wp.site.test:8443/wp-content/uploads/2026/09/t.json' )['status'] );
		$this->assertNull( Sources::normalize( 'https://www.site.test/wp-json/wp/v2/media' ) );
		$this->assertNull( Sources::normalize( 'https://WWW.site.test/blog/feed.json' ) );
		$this->assertSame( 'error', Sources::document( 'u:https://www.site.test/wp-content/Uploads/2026/09/t.json' )['status'] );
		$this->assertSame( 'u:https://media.example.com/a.json', Sources::normalize( 'https://media.example.com/a.json' ) );
	}

	public function test_path_scoped_rules_above_uploads_count(): void {
		$url = $this->wp_site();
		foreach ( array(
			'if'          => "<If \"%{REQUEST_URI} =~ m#/wp-content/uploads/2026/#\">\nRequire all denied\n</If>\n",
			'forbid'      => "RewriteEngine On\nRewriteRule ^wp-content/uploads/2026/ - [F]\n",
			'gate'        => "RewriteEngine On\nRewriteCond %{REQUEST_URI} ^/wp-content/uploads/ [NC]\nRewriteRule ^(.*)$ /index.php?member_file=$1 [L,QSA]\n",
			'gate rule'   => "RewriteEngine On\nRewriteRule ^wp-content/uploads/(.*)$ /index.php?member_file=$1 [L,QSA]\n",
			'nc'          => "RewriteRule ^WP-CONTENT/UPLOADS/ - [F,NC]\n",
			'negated'     => "RewriteRule !^wp-content/uploads/2026/x - [F]\n",
			'redirect m'  => "RedirectMatch 403 ^/wp-content/uploads/2026/\n",
			'redirect m2' => "RedirectMatch gone (?i)/WP-CONTENT/uploads/.*\\.json$\n",
			'redirect'    => "Redirect gone /wp-content/uploads/2026/t.json\n",
			'redirect p'  => "RedirectPermanent /wp-content/uploads/ https://elsewhere.example/\n",
			'setenvif'    => "SetEnvIf Request_URI \"^/wp-content/uploads/2026/\" members\n<RequireAll>\nRequire all granted\nRequire not env members\n</RequireAll>\n",
			'setenvifnc'  => "SetEnvIfNoCase Request_URI uploads gated\n",
			'in wp-content' => "RewriteRule ^uploads/2026/ - [F]\n",
		) as $case => $rules ) {
			$file = 'in wp-content' === $case ? '/wp-content/.htaccess' : '/.htaccess';
			file_put_contents( $this->site . $file, $rules );
			$this->assertSame( 'private', Sources::document( $url )['error'] ?? 'ok', $case );
			unlink( $this->site . $file );
		}
	}

	public function test_rules_above_uploads_that_cannot_reach_the_file_pass(): void {
		$url = $this->wp_site();
		foreach ( array(
			'staging'   => "AuthType Basic\nAuthName \"Staging\"\nAuthUserFile /etc/htpasswd\nRequire valid-user\n",
			'wordpress' => "# BEGIN WordPress\nRewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n# END WordPress\n",
			// This site's own security plugin: PHP in uploads, never a transcript.
			'webarx'    => "RewriteRule ^wp-content/uploads/(.*).php$ index.php?webarx_fpage=202 [NC,L]\nRewriteRule ^wp-content/uploads/.*\\.(?:php|phtml)$ - [F]\nRedirectMatch 403 ^/wp-content/uploads/.*\\.php$\n",
			'php files' => "<FilesMatch \"\\.php$\">\nRewriteRule ^wp-content/uploads/ - [F]\n</FilesMatch>\n",
		) as $case => $rules ) {
			file_put_contents( $this->site . '/.htaccess', $rules );
			$this->assertSame( 'ok', Sources::document( $url )['status'], $case );
		}
	}

	public function test_redirects_in_uploads_are_private(): void {
		$this->offline();
		foreach ( array(
			'match'     => "RedirectMatch 403 .*\n",
			'gone'      => "Redirect gone /wp-content/uploads/p/t.json\n",
			'permanent' => "redirectpermanent /wp-content/uploads/p/ https://elsewhere.example/\n",
			'temp'      => "RedirectTemp /x /y\n",
		) as $case => $rules ) {
			$this->assertSame( 'private', $this->behind( $rules ), $case );
		}
	}

	public function test_every_rewrite_rule_above_uploads_is_tested_against_the_file(): void {
		$url = $this->wp_site();
		foreach ( array(
			'extension'    => "RewriteRule \\.json$ - [F]\n",
			'class'        => "RewriteRule ^wp-content/u[p]loads/2026/ - [F]\n",
			'quoted space' => "RewriteRule ^WP-CONTENT/UPLOADS/2026/ \"/gate.php?a=b c\" [NC,L]\n",
			'env'          => "RewriteRule ^wp-content/uploads/ - [E=gated:1]\n",
			'or chain'     => "RewriteCond %{REQUEST_FILENAME} !-f [OR]\nRewriteCond %{HTTP_COOKIE} !member\nRewriteRule \\.json$ - [F]\n",
			'negated'      => "RewriteRule !\\.php$ /gate.php [L]\n",
			'broken'       => "RewriteRule ( - [F]\n",
		) as $case => $rules ) {
			file_put_contents( $this->site . '/.htaccess', $rules );
			$this->assertSame( 'private', Sources::document( $url )['error'] ?? 'ok', $case );
		}
		foreach ( array(
			'not a file'  => "RewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule \\.json$ /index.php [L]\n",
			'webp'        => "RewriteCond %{HTTP_ACCEPT} image/webp\nRewriteCond %{REQUEST_URI} ^/wp-content/uploads/\nRewriteCond %{DOCUMENT_ROOT}/$1.$2.webp -f\nRewriteRule ^(.+)\\.(jpe?g|png)$ $1.$2.webp [T=image/webp,NC,L]\n",
			'env for all' => "RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n",
			'pass'        => "RewriteRule ^wp-content/uploads/.*\\.php$ - [F]\nRewriteCond %{REQUEST_URI} uploads\n",
		) as $case => $rules ) {
			file_put_contents( $this->site . '/.htaccess', $rules );
			$this->assertSame( 'ok', Sources::document( $url )['status'], $case );
		}
	}

	/** A site's root .htaccess, as those plugins write it: xSpeed Cache's static-file block, then a security plugin's, then WordPress's. */
	private function site_htaccess(): string {
		return (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/htaccess/site-root.htaccess' );
	}

	/** Only xSpeed Cache's block (BEGIN to END) from the site's .htaccess. */
	private function xspeed_block(): string {
		$text = $this->site_htaccess();
		$end  = strpos( $text, "# END xSpeed Static Cache\n" );
		$this->assertNotFalse( $end );
		return substr( $text, 0, $end + strlen( "# END xSpeed Static Cache\n" ) );
	}

	public function test_a_page_caches_static_file_rewrite_does_not_make_uploads_private(): void {
		$url = $this->wp_site();
		foreach ( array(
			'xspeed'        => $this->xspeed_block(),
			'whole site'    => $this->site_htaccess(),
			'without it'    => substr( $this->site_htaccess(), strlen( $this->xspeed_block() ) ), // the security plugin's and WordPress's blocks, as before
			'literal root'  => str_replace( '%{DOCUMENT_ROOT}/wp-content/cache/', '%{DOCUMENT_ROOT}//wp-content/cache/', $this->xspeed_block() ),
			'quoted'        => "RewriteCond %{REQUEST_URI} ^(.*?)/?$\nRewriteCond \"%{DOCUMENT_ROOT}/wp-content/cache/s/%{HTTP_HOST}%1/index.html\" -f\nRewriteRule ^ \"/wp-content/cache/s/%{HTTP_HOST}%1/index.html\" [L]\n",
		) as $case => $rules ) {
			file_put_contents( $this->site . '/.htaccess', $rules );
			$this->assertSame( 'ok', Sources::document( $url )['status'] ?? '', $case );
		}
	}

	public function test_a_static_file_rewrite_in_a_moved_content_folder_does_not_make_uploads_private(): void {
		$url = $this->wp_site();
		Functions\when( 'content_url' )->justReturn( 'http://site.test/blog/app' );
		file_put_contents( $this->site . '/.htaccess', str_replace( '/wp-content/cache/', '/blog/app/cache/', $this->xspeed_block() ) );
		$this->assertSame( 'ok', Sources::document( $url )['status'] ?? '', 'content folder' );
		file_put_contents( $this->site . '/.htaccess', str_replace( '/wp-content/cache/', '/blog/app/', $this->xspeed_block() ) );
		$this->assertSame( 'private', Sources::document( $url )['error'] ?? 'ok', 'content folder, not its cache' );
		file_put_contents( $this->site . '/.htaccess', str_replace( '/wp-content/cache/', '/blog/cache/', $this->xspeed_block() ) );
		$this->assertSame( 'private', Sources::document( $url )['error'] ?? 'ok', 'another folder' );
	}

	public function test_near_misses_of_a_static_file_rewrite_still_make_uploads_private(): void {
		$url   = $this->wp_site();
		$block = $this->xspeed_block();
		$cond  = 'RewriteCond %{DOCUMENT_ROOT}/wp-content/cache/xspeed-static/%{HTTP_HOST}%1/index.html -f';
		$rule  = 'RewriteRule ^ /wp-content/cache/xspeed-static/%{HTTP_HOST}%1/index.html [E=XSPEED_STATIC_HIT:1,L]';
		$this->assertStringContainsString( $cond, $block );
		$this->assertStringContainsString( $rule, $block );
		foreach ( array(
			'outside cache'    => str_replace( '/wp-content/cache/xspeed-static/', '/wp-content/xspeed-static/', $block ),
			'outside content'  => str_replace( '/wp-content/cache/xspeed-static/', '/static-cache/', $block ),
			'other file'       => str_replace( $cond, str_replace( 'index.html -f', 'index-https.html -f', $cond ), $block ),
			'other variable'   => str_replace( $cond, str_replace( '%{HTTP_HOST}%1', '%{SERVER_NAME}%1', $cond ), $block ),
			'no file test'     => str_replace( $cond . "\n", '', $block ),
			'file test -F'     => str_replace( $cond, substr( $cond, 0, -2 ) . '-F', $block ),
			'or'               => str_replace( 'RewriteCond %{QUERY_STRING} ^$', 'RewriteCond %{QUERY_STRING} ^$ [OR]', $block ),
			'not file or'      => str_replace( $cond, "RewriteCond %{REQUEST_FILENAME} !-f [OR]\n" . $cond, $block ),
			'ornext'           => str_replace( $cond, $cond . ' [NC,ORNext]', $block ),
			'redirect'         => str_replace( '[E=XSPEED_STATIC_HIT:1,L]', '[R=302,L]', $block ),
			'forbidden'        => str_replace( '[E=XSPEED_STATIC_HIT:1,L]', '[F]', $block ),
			'gone'             => str_replace( '[E=XSPEED_STATIC_HIT:1,L]', '[gone]', $block ),
			'proxy'            => str_replace( '[E=XSPEED_STATIC_HIT:1,L]', '[P,L]', $block ),
			'handler'          => str_replace( '[E=XSPEED_STATIC_HIT:1,L]', '[H=application/x-httpd-php,L]', $block ),
			'chained'          => str_replace( '[E=XSPEED_STATIC_HIT:1,L]', '[C]', $block ),
			'dash'             => str_replace( $rule, 'RewriteRule ^(wp-content/uploads/.*)$ - [E=XSPEED_STATIC_HIT:1,L]', $block ),
			'cond in uploads'  => str_replace( $cond, 'RewriteCond %{DOCUMENT_ROOT}/wp-content/uploads/xspeed-static/%{HTTP_HOST}%1/index.html -f', $block ),
			'cond ends alike'  => str_replace( $cond, 'RewriteCond %{DOCUMENT_ROOT}/wp-content/uploads/wp-content/cache/xspeed-static/%{HTTP_HOST}%1/index.html -f', $block ),
			'dot dot'          => str_replace( '/wp-content/cache/xspeed-static/', '/wp-content/cache/../uploads/', $block ),
			'static page'      => str_replace( '/xspeed-static/%{HTTP_HOST}%1/index.html', '/maintenance.html', $block ),
			'php gate'         => "RewriteEngine On\nRewriteCond %{DOCUMENT_ROOT}/wp-content/cache/gate.php -f\nRewriteRule ^wp-content/uploads/(.*)$ /wp-content/cache/gate.php [L]\n",
			'php gate query'   => "RewriteEngine On\nRewriteCond %{DOCUMENT_ROOT}/wp-content/cache/gate.php -f\nRewriteRule ^wp-content/uploads/(.*)$ /wp-content/cache/gate.php?file=$1 [L,QSA]\n",
			'php gate per uri' => "RewriteEngine On\nRewriteCond %{DOCUMENT_ROOT}/wp-content/cache/gate/$1/index.php -f\nRewriteRule ^wp-content/uploads/(.*)$ /wp-content/cache/gate/$1/index.php [L]\n",
			'html gate'        => "RewriteEngine On\nRewriteCond %{DOCUMENT_ROOT}/wp-content/cache/gate/$1.html -f\nRewriteRule ^wp-content/uploads/(.*)$ /wp-content/cache/gate/$1.html [L]\n",
		) as $case => $rules ) {
			$this->assertNotSame( $block, $rules, $case );
			file_put_contents( $this->site . '/.htaccess', $rules );
			$this->assertSame( 'private', Sources::document( $url )['error'] ?? 'ok', $case );
		}
	}

	/** WebP Express's on-demand rule: a "!-f" on a derived .webp path, not on the requested file. */
	private function webp_express( string $prefix ): string {
		return "RewriteEngine On\nRewriteCond %{HTTP_ACCEPT} image/webp\nRewriteCond %{DOCUMENT_ROOT}/wp-content/webp-express/webp-images/doc-root/wp-content/uploads/$1.$2.webp !-f\nRewriteRule ^{$prefix}(.*)\\.(jpe?g|png)$ /wp-content/plugins/webp-express/wod/webp-on-demand.php [NC,L]\n";
	}

	public function test_a_not_a_file_test_skips_a_rule_only_for_the_requested_file(): void {
		$url = $this->wp_site();
		foreach ( array(
			'unlocked copy' => "RewriteCond %{HTTP_COOKIE} !member\nRewriteCond %{DOCUMENT_ROOT}/wp-content/unlocked%{REQUEST_URI} !-f\nRewriteRule ^wp-content/uploads/ /gate.php [L]\n",
			'other file F'  => "RewriteCond %{DOCUMENT_ROOT}/members/%{REQUEST_URI} !-F\nRewriteRule \\.json$ - [F]\n",
			'filename plus' => "RewriteCond %{REQUEST_FILENAME}.unlocked !-f\nRewriteRule \\.json$ - [F]\n",
			'other var'     => "RewriteCond %{THE_REQUEST} !-f\nRewriteRule \\.json$ - [F]\n",
			'lowercase'     => "RewriteCond %{request_filename} !-f\nRewriteRule \\.json$ - [F]\n",
			'uri alone'     => "RewriteCond %{REQUEST_URI} !-f\nRewriteRule \\.json$ - [F]\n",
		) as $case => $rules ) {
			file_put_contents( $this->site . '/.htaccess', $rules );
			$this->assertSame( 'private', Sources::document( $url )['error'] ?? 'ok', $case );
		}
		foreach ( array(
			'filename'      => "RewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule \\.json$ /index.php [L]\n",
			'script file'   => "RewriteCond %{SCRIPT_FILENAME} !-f\nRewriteRule \\.json$ /index.php [L]\n",
			'filename F'    => "RewriteCond %{REQUEST_FILENAME} !-F\nRewriteRule \\.json$ /index.php [L]\n",
			'root and uri'  => "RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f\nRewriteRule \\.json$ /index.php [L]\n",
			'root / uri'    => "RewriteCond %{DOCUMENT_ROOT}/%{REQUEST_URI} !-f\nRewriteRule \\.json$ /index.php [L]\n",
			'quoted'        => "RewriteCond \"%{DOCUMENT_ROOT}/%{REQUEST_URI}\" !-f\nRewriteCond %{HTTP_COOKIE} !member\nRewriteRule \\.json$ /index.php [L]\n",
			// Judged by its pattern, which a transcript doesn't match.
			'webp express'  => $this->webp_express( 'wp-content/uploads/' ),
		) as $case => $rules ) {
			file_put_contents( $this->site . '/.htaccess', $rules );
			$this->assertSame( 'ok', Sources::document( $url )['status'] ?? '', $case );
		}
	}

	public function test_a_not_a_file_test_in_uploads_skips_a_rule_only_for_the_requested_file(): void {
		$this->offline();
		$this->assertSame( 'ok', $this->behind( $this->webp_express( '' ) ), 'webp express' );
		$this->assertSame( 'ok', $this->behind( "RewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule \\.json$ /index.php [L]\n" ), 'filename' );
		$this->assertSame( 'private', $this->behind( "RewriteCond %{DOCUMENT_ROOT}/unlocked%{REQUEST_URI} !-f\nRewriteRule \\.json$ /gate.php [L]\n" ), 'unlocked copy' );
	}

	public function test_a_cached_copy_rule_is_skipped_only_when_it_matches_every_request(): void {
		$url = $this->wp_site();
		$deny = "RewriteCond %{DOCUMENT_ROOT}/wp-content/cache/deny-$1.html -f\nRewriteRule \\.(json|vtt)$ /wp-content/cache/deny-$1.html [L]\n";
		file_put_contents( $this->site . '/.htaccess', $deny );
		$this->assertSame( 'private', Sources::document( $url )['error'] ?? 'ok', 'by extension' );
		foreach ( array( '^', '.*', '^.*', '^(.*)', '^(.*)$' ) as $pattern ) {
			file_put_contents( $this->site . '/.htaccess', "RewriteCond %{DOCUMENT_ROOT}/wp-content/cache/all/%{REQUEST_URI}/index.html -f\nRewriteRule {$pattern} /wp-content/cache/all/%{REQUEST_URI}/index.html [L]\n" );
			$this->assertSame( 'ok', Sources::document( $url )['status'] ?? '', $pattern );
		}
		// WP Super Cache's rule shape.
		file_put_contents( $this->site . '/.htaccess', "RewriteCond %{REQUEST_URI} !^.*[^/]$\nRewriteCond %{DOCUMENT_ROOT}/wp-content/cache/supercache/%{SERVER_NAME}/$1/index.html -f\nRewriteRule ^(.*) \"/wp-content/cache/supercache/%{SERVER_NAME}/$1/index.html\" [L]\n" );
		$this->assertSame( 'ok', Sources::document( $url )['status'] ?? '', 'wp super cache' );
	}

	public function test_a_cached_copy_rule_needs_its_file_test_last(): void {
		$url   = $this->wp_site();
		$block = $this->xspeed_block();
		$cond  = "  RewriteCond %{DOCUMENT_ROOT}/wp-content/cache/xspeed-static/%{HTTP_HOST}%1/index.html -f\n";
		$this->assertStringContainsString( $cond, $block );
		$query = "  RewriteCond %{QUERY_STRING} ^$\n";
		$this->assertStringContainsString( $query, $block );
		$moved = str_replace( $cond, $cond . $query, str_replace( $query, '', $block ) );
		$this->assertSame( 1, substr_count( $moved, $query ) );
		$this->assertNotSame( $block, $moved );
		file_put_contents( $this->site . '/.htaccess', $moved );
		$this->assertSame( 'private', Sources::document( $url )['error'] ?? 'ok' );
	}

	public function test_a_cached_copy_rule_in_uploads_counts(): void {
		$this->offline();
		$this->assertSame( 'private', $this->behind( $this->xspeed_block() ), 'xspeed' );
		$this->assertSame( 'private', $this->behind( "RewriteCond %{DOCUMENT_ROOT}/wp-content/cache/all/%{REQUEST_URI}/index.html -f\nRewriteRule ^ /wp-content/cache/all/%{REQUEST_URI}/index.html [L]\n" ), 'plain' );
	}

	public function test_rewrite_rules_in_uploads_are_tested_against_the_file(): void {
		$this->offline();
		foreach ( array(
			'webp'        => "RewriteEngine On\nRewriteCond %{HTTP_ACCEPT} image/webp\nRewriteCond %{REQUEST_FILENAME}.webp -f\nRewriteRule ^(.+)\\.(jpe?g|png)$ $1.$2.webp [T=image/webp,L]\n",
			'engine only' => "RewriteEngine On\nRewriteBase /\n",
			'php'         => "RewriteRule \\.php$ - [F]\n",
		) as $case => $rules ) {
			$this->assertSame( 'ok', $this->behind( $rules ), $case );
		}
		foreach ( array(
			'json'     => "RewriteRule \\.json$ - [F]\n",
			'here'     => "RewriteRule ^t\\.json$ /gate.php [L]\n",
			'negated'  => "RewriteRule !\\.jpe?g$ - [F]\n",
			'broken'   => "RewriteRule ( - [F]\n",
			'cond'     => "RewriteCond %{HTTP_COOKIE} !member\nRewriteRule ^ /login [R,L]\n",
		) as $case => $rules ) {
			$this->assertSame( 'private', $this->behind( $rules ), $case );
		}
	}

	/** A fixture from tests/fixtures/htaccess/, without its "# Source:" header (comments are ignored anyway). */
	private function htaccess( string $name ): string {
		$text = file_get_contents( dirname( __DIR__ ) . '/fixtures/htaccess/' . $name . '.htaccess' );
		$this->assertIsString( $text, $name );
		return $text;
	}

	/** Writes $rules to the WordPress root's .htaccess (or $file under it) and says what reading $url gives. */
	private function above( string $url, string $rules, string $file = '/.htaccess' ): string {
		file_put_contents( $this->site . $file, $rules );
		$r = Sources::document( $url );
		if ( '/.htaccess' !== $file ) {
			unlink( $this->site . $file );
		}
		return $r['error'] ?? $r['status'];
	}

	public function test_page_cache_redirect_refusal_and_multisite_rules_do_not_make_uploads_private(): void {
		$url = $this->wp_site();
		foreach ( array( 'wp-rocket', 'w3tc', 'really-simple-ssl', 'solid', 'multisite-subdirectory', 'multisite-subdomain' ) as $name ) {
			$rules = $this->htaccess( $name );
			$this->assertSame( 'ok', $this->above( $url, $rules ), $name );
			$this->assertSame( 'ok', $this->above( $url, $this->site_htaccess() . "\n" . $rules ), $name . ' after the site\'s rules' );
			$this->assertSame( 'ok', $this->above( $url, $rules . "\n" . $this->site_htaccess() ), $name . ' before the site\'s rules' );
		}
		// W3 Total Cache before 2.10 named the path with %{REQUEST_URI} itself.
		$w3tc = str_replace( '%{ENV:W3TC_URI_PATH_SLASH}', '%{REQUEST_URI}/', $this->htaccess( 'w3tc' ) );
		$this->assertSame( 'ok', $this->above( $url, $w3tc ), 'w3tc 2.9' );
		// Solid Security up to 7.9: its request-method and non-English filters refuse requests alike.
		$legacy = $this->htaccess( 'solid-legacy' );
		$qs     = strpos( $legacy, "\t\t# Filter Suspicious Query Strings" );
		$end    = strpos( $legacy, "\t\t# Filter Non-English Characters" );
		$this->assertNotFalse( $qs );
		$this->assertNotFalse( $end );
		$this->assertSame( 'ok', $this->above( $url, substr( $legacy, 0, $qs ) . substr( $legacy, $end ) ), 'solid 7.9 without the query-string filter' );
		// Its query-string filter also tests HTTP_COOKIE and HTTP_REFERER, which a file's request needn't share with the page's (Q14).
		$this->assertSame( 'private', $this->above( $url, $legacy ), 'solid 7.9' );
	}

	public function test_near_misses_of_a_page_cache_rule_still_make_uploads_private(): void {
		$url    = $this->wp_site();
		$rocket = $this->htaccess( 'wp-rocket' );
		$path   = '/wp-content/cache/wp-rocket/%{HTTP_HOST}%{REQUEST_URI}/index%{ENV:WPR_SSL}%{ENV:WPR_WEBP}.html%{ENV:WPR_ENC}';
		$cond   = 'RewriteCond "%{DOCUMENT_ROOT}' . $path . '" -f';
		$ua     = 'RewriteCond %{HTTP_USER_AGENT} !^(facebookexternalhit|WhatsApp).* [NC]';
		$this->assertSame( 2, substr_count( $rocket, $path ) );
		$this->assertStringContainsString( $cond . "\n", $rocket );
		$this->assertStringContainsString( $ua . "\n", $rocket );
		$w3tc   = $this->htaccess( 'w3tc' );
		$setter = 'RewriteRule ^ - [E=W3TC_URI_PATH_SLASH:%1/]';
		$ruri   = "RewriteCond %{REQUEST_URI} ^([^?]*)(\\?.*)?$\n    RewriteRule ^ - [E=W3TC_REQUEST_URI:%1]";
		$this->assertStringContainsString( $setter, $w3tc );
		$this->assertStringContainsString( $ruri . "\n", $w3tc );
		$conds = "RewriteCond %{ENV:W3TC_REQUEST_URI} !^/+$\n    RewriteCond %{ENV:W3TC_REQUEST_URI} ^/+(.+?)/?$\n    " . $setter;
		$this->assertStringContainsString( $conds, $w3tc );
		foreach ( array(
			'env segment'      => str_replace( $path, '/wp-content/cache/wp-rocket/%{ENV:X}/%{HTTP_HOST}%{REQUEST_URI}/index.html', $rocket ),
			'env folder'       => "RewriteCond %{DOCUMENT_ROOT}/wp-content/cache/%{ENV:X}/index.html -f\nRewriteRule .* /wp-content/cache/%{ENV:X}/index.html [L]\n",
			'env last segment' => str_replace( $path, '/wp-content/cache/wp-rocket/%{HTTP_HOST}%{REQUEST_URI}/%{ENV:X}', $rocket ),
			'outside cache'    => str_replace( '/wp-content/cache/wp-rocket/', '/wp-content/wp-rocket/', $rocket ),
			'php'              => str_replace( '.html%{ENV:WPR_ENC}', '.php%{ENV:WPR_ENC}', $rocket ),
			'two encodings'    => str_replace( '.html%{ENV:WPR_ENC}', '.html.gz%{ENV:WPR_ENC}.br', $rocket ),
			'file test early'  => str_replace( $ua . "\n" . $cond . "\n", $cond . "\n" . $ua . "\n", $rocket ),
			'or'               => str_replace( 'RewriteCond %{REQUEST_METHOD} GET', 'RewriteCond %{REQUEST_METHOD} GET [OR]', $rocket ),
			'redirect'         => str_replace( '.html%{ENV:WPR_ENC}" [L]', '.html%{ENV:WPR_ENC}" [R,L]', $rocket ),
			'forbidden'        => str_replace( '.html%{ENV:WPR_ENC}" [L]', '.html%{ENV:WPR_ENC}" [F]', $rocket ),
			// W3TC's path variable must be the request's path, set only from it.
			'w3tc constant'    => str_replace( $setter, 'RewriteRule ^ - [E=W3TC_URI_PATH_SLASH:members/]', $w3tc ),
			'w3tc other group' => str_replace( $setter, 'RewriteRule ^ - [E=W3TC_URI_PATH_SLASH:%2/]', $w3tc ),
			'w3tc unset'       => str_replace( $setter, 'RewriteRule ^ - [E=W3TC_OTHER:%1/]', $w3tc ),
			'w3tc cookie'      => str_replace( $setter, "RewriteCond %{HTTP_COOKIE} !member\n    " . $setter, $w3tc ),
			'w3tc or'          => str_replace( '%{ENV:W3TC_REQUEST_URI} !^/+$', '%{ENV:W3TC_REQUEST_URI} !^/+$ [OR]', $w3tc ),
			'w3tc overwritten' => str_replace( $setter, $setter . "\n    RewriteCond %{REQUEST_URI} \\.json$\n    RewriteRule ^ - [E=W3TC_URI_PATH_SLASH:gate/]", $w3tc ),
			'w3tc setenvif'    => "SetEnvIf Request_URI \\.json$ W3TC_URI_PATH_SLASH=gate/\n" . $w3tc,
			'w3tc no setter'   => str_replace( $setter, '', $w3tc ),
			// Apache's environment names ignore case.
			'w3tc lower case'  => str_replace( $setter, $setter . "\n    RewriteCond %{HTTP_COOKIE} member\n    RewriteRule ^ - [E=w3tc_uri_path_slash:]", $w3tc ),
			'w3tc unset mixed' => str_replace( $setter, $setter . "\n    RewriteRule ^ - [E=!W3tc_Uri_Path_Slash]", $w3tc ),
			'w3tc skipped'     => str_replace( $conds, "RewriteRule ^ - [S=1]\n    " . $conds, $w3tc ),
			'w3tc skipped far' => str_replace( $ruri, "RewriteRule ^nothing - [S=40]\n    " . $ruri, $w3tc ),
			'w3tc chained'     => str_replace( $conds, "RewriteRule ^nothing$ - [C]\n    " . $conds, $w3tc ),
			// The path setter reads W3TC_REQUEST_URI before it's set.
			'w3tc order'       => str_replace( $setter, $setter . "\n    " . $ruri, str_replace( $ruri . "\n", '', $w3tc ) ),
		) as $case => $rules ) {
			$this->assertNotSame( $rocket, $rules, $case );
			$this->assertNotSame( $w3tc, $rules, $case );
			$this->assertSame( 'private', $this->above( $url, $rules ), $case );
		}
	}

	public function test_a_redirect_to_the_same_path_over_https_does_not_make_uploads_private(): void {
		$url = $this->wp_site();
		foreach ( array(
			'hand-written'   => "RewriteEngine On\nRewriteCond %{HTTPS} off\nRewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,L]\n",
			'request uri'    => "RewriteCond %{HTTPS} !=on\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]\n",
			'server name'    => "RewriteRule .* https://%{SERVER_NAME}%{REQUEST_URI} [R=permanent,L,NE,QSA]\n",
			'literal host'   => "RewriteRule (.*) HTTPS://SITE.TEST/$1 [R,L]\n",
			'root dot'       => "RewriteRule ^.* https://site.test.%{REQUEST_URI} [R=308,END,NC,QSD]\n",
			'any condition'  => "RewriteCond %{HTTP_COOKIE} !member\nRewriteCond %{REQUEST_URI} ^/wp-content/uploads/\nRewriteRule ^(.*) https://%{HTTP_HOST}/$1 [R=302,L]\n",
			'cloudflare'     => "RewriteCond %{HTTP:CF-Visitor} '\"scheme\":\"http\"'\nRewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,L]\n",
		) as $case => $rules ) {
			$this->assertSame( 'ok', $this->above( $url, $rules ), $case );
		}
		Functions\when( 'home_url' )->justReturn( 'https://www.site.test' );
		$this->assertSame( 'ok', $this->above( $url, "RewriteRule ^(.*)$ https://www.site.test/$1 [R=301,L]\n" ), 'home host' );
		$this->assertSame( 'ok', $this->above( $url, "RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]\n", '/wp-content/.htaccess' ), 'request uri in wp-content' );
		// In wp-content/.htaccess, $1 is the path below wp-content: "/$1" drops "/wp-content".
		$this->assertSame( 'private', $this->above( $url, "RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,L]\n", '/wp-content/.htaccess' ), '$1 in wp-content' );
	}

	public function test_near_misses_of_a_same_path_redirect_still_make_uploads_private(): void {
		$url = $this->wp_site();
		foreach ( array(
			'http'          => "RewriteRule ^(.*)$ http://%{HTTP_HOST}/$1 [R=301,L]\n",
			'other host'    => "RewriteRule ^(.*)$ https://elsewhere.example/$1 [R=301,L]\n",
			'port'          => "RewriteRule ^(.*)$ https://site.test:8443/$1 [R=301,L]\n",
			'lookalike'     => "RewriteRule ^(.*)$ https://site.test.example/$1 [R=301,L]\n",
			'other var'     => "RewriteRule ^(.*)$ https://%{HTTP_REFERER}/$1 [R=301,L]\n",
			'changed path'  => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/members/$1 [R=301,L]\n",
			'root'          => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/ [R=301,L]\n",
			'uri suffix'    => "RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI}.html [R=301,L]\n",
			'part captured' => "RewriteRule ^wp-content/(.*)$ https://%{HTTP_HOST}/$1 [R=301,L]\n",
			'no capture'    => "RewriteRule ^.* https://%{HTTP_HOST}/$1 [R=301,L]\n",
			'other flag'    => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,L,CO=gate:1:site.test]\n",
			'env flag'      => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,L,E=gate:1]\n",
			'proxy'         => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [P]\n",
			'proxy and r'   => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,P]\n",
			'no r'          => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [L]\n",
			'forbidden'     => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=403,L]\n",
			'gone'          => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=410,L]\n",
			'odd status'    => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=300,L]\n",
			// Without L or END Apache goes on to the next rules with the redirect pending.
			'no l'          => "RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301]\n",
			'no l, guard'   => "RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,NE]\nRewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\nRewriteRule \\.json$ /gate.php [L]\n",
		) as $case => $rules ) {
			$this->assertSame( 'private', $this->above( $url, $rules ), $case );
		}
	}

	public function test_a_request_wide_refusal_does_not_make_uploads_private(): void {
		$url = $this->wp_site();
		foreach ( array(
			'method'        => "RewriteCond %{REQUEST_METHOD} ^(TRACE|TRACK) [NC]\nRewriteRule ^.* - [F]\n",
			'query'         => "RewriteCond %{QUERY_STRING} %[A-F][0-9A-F] [NC]\nRewriteRule ^.* - [F]\n",
			'agents'        => "RewriteCond %{HTTP_USER_AGENT} \"^Mozilla.*Indy\" [NC,OR]\nRewriteCond %{HTTP_USER_AGENT} ^BadBot [NC]\nRewriteRule ^.* - [F,L]\n",
			'addresses'     => "RewriteCond %{REMOTE_ADDR} ^203\\.0\\.113\\. [OR]\nRewriteCond %{REMOTE_HOST} \\.example$ [OR]\nRewriteCond %{HTTP:X-Forwarded-For} ^203\\.0\\.113\\.\nRewriteRule ^ - [FORBIDDEN,NC]\n",
			'other uri'     => "RewriteCond %{REQUEST_URI} ^/xmlrpc\\.php [NC,OR]\nRewriteCond %{QUERY_STRING} author=\\d\nRewriteRule (.*) - [F]\n",
			'allowlist'     => "RewriteCond %{REMOTE_ADDR} !^203\\.0\\.113\\.\nRewriteRule ^ - [F]\n",
		) as $case => $rules ) {
			$this->assertSame( 'ok', $this->above( $url, $rules ), $case );
		}
		// Pages under a subdirectory home are still under the root's folder.
		Functions\when( 'home_url' )->justReturn( 'http://site.test/blog' );
		$this->assertSame( 'ok', $this->above( $url, "RewriteCond %{REQUEST_METHOD} ^TRACE\nRewriteRule ^.* - [F]\n" ), 'home in a subdirectory' );
	}

	public function test_a_refusal_in_a_folder_the_pages_are_not_under_counts(): void {
		$url = $this->wp_site();
		// In wp-content/.htaccess an address allowlist gates wp-content, not the pages.
		$this->assertSame( 'private', $this->above( $url, "RewriteCond %{REMOTE_ADDR} !^203\\.0\\.113\\.\nRewriteRule ^ - [F]\n", '/wp-content/.htaccess' ), 'allowlist' );
		$this->assertSame( 'private', $this->above( $url, "RewriteCond %{HTTP_USER_AGENT} ^BadBot [NC]\nRewriteRule ^.* - [F]\n", '/wp-content/.htaccess' ), 'agents' );
		// Nor in the root when the pages live elsewhere on the host.
		Functions\when( 'home_url' )->justReturn( 'http://site.test' );
		$this->uploads_at( $this->site . '/wp-content/uploads', 'http://site.test/wp/wp-content/uploads' );
		$this->assertSame( 'private', $this->above( 'u:http://site.test/wp/wp-content/uploads/2026/t.json', "RewriteCond %{REMOTE_ADDR} !^203\\.0\\.113\\.\nRewriteRule ^ - [F]\n" ), 'site in a subdirectory' );
	}

	public function test_near_misses_of_a_request_wide_refusal_still_make_uploads_private(): void {
		$url = $this->wp_site();
		foreach ( array(
			'cookie'        => "RewriteCond %{HTTP_COOKIE} !member\nRewriteRule ^.* - [F]\n",
			'referer'       => "RewriteCond %{HTTP_REFERER} \"^https?://(?:[^/]+\\.)?semalt\\.com\" [NC]\nRewriteRule ^.* - [F,L]\n",
			'the request'   => "RewriteCond %{THE_REQUEST} \\.json\nRewriteRule ^.* - [F]\n",
			'filename'      => "RewriteCond %{REQUEST_FILENAME} \\.json$\nRewriteRule ^.* - [F]\n",
			'query and cookie' => "RewriteCond %{QUERY_STRING} !^key=\nRewriteCond %{HTTP_COOKIE} !member\nRewriteRule ^.* - [F]\n",
			'lowercase var' => "RewriteCond %{query_string} !^key=\nRewriteRule ^.* - [F]\n",
			'uri uploads'   => "RewriteCond %{QUERY_STRING} ^$\nRewriteCond %{REQUEST_URI} uploads\nRewriteRule ^.* - [F]\n",
			'uri json'      => "RewriteCond %{REQUEST_URI} \\.json$\nRewriteRule ^.* - [F]\n",
			'uri json nc'   => "RewriteCond %{REQUEST_URI} \\.JSON$ [NC]\nRewriteRule ^.* - [F]\n",
			'uri negated'   => "RewriteCond %{REQUEST_URI} !^/wp-admin\nRewriteRule ^.* - [F]\n",
			'no condition'  => "RewriteRule ^.* - [F]\n",
			'not match-all' => "RewriteCond %{QUERY_STRING} . \nRewriteRule \\.json$ - [F]\n",
			'dot'           => "RewriteCond %{QUERY_STRING} !^key=\nRewriteRule . - [F]\n",
			'target'        => "RewriteCond %{QUERY_STRING} !^key=\nRewriteRule ^.* /gate.php [F]\n",
			'gate'          => "RewriteCond %{QUERY_STRING} !^key=\nRewriteRule ^.* /gate.php [L]\n",
			'other flag'    => "RewriteCond %{QUERY_STRING} !^key=\nRewriteRule ^.* - [F,E=gate:1]\n",
			'gone'          => "RewriteCond %{QUERY_STRING} !^key=\nRewriteRule ^.* - [G]\n",
			'cond flag'     => "RewriteCond %{QUERY_STRING} !^key= [NC,XX]\nRewriteRule ^.* - [F]\n",
			// Solid's HackRepair blocklist ends in referrer tests.
			'hackrepair'    => "RewriteCond %{HTTP_USER_AGENT} \"^Mozilla.*Indy\" [NC,OR]\nRewriteCond %{HTTP_REFERER} \"^https?://(?:[^/]+\\.)?kambasoft\\.com\" [NC]\nRewriteRule ^.* - [F,L]\n",
		) as $case => $rules ) {
			$this->assertSame( 'private', $this->above( $url, $rules ), $case );
		}
	}

	public function test_near_misses_of_the_multisite_real_file_guard_still_make_uploads_private(): void {
		$url   = $this->wp_site();
		$ms    = $this->htaccess( 'multisite-subdirectory' );
		$guard = "RewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\n";
		$this->assertStringContainsString( $guard, $ms );
		$gate = "RewriteRule \\.json$ /gate.php [L]\n";
		// After the guard, no rule reaches a real file.
		$this->assertSame( 'ok', $this->above( $url, $guard . $gate ), 'gate after the guard' );
		foreach ( array(
			'end'        => "RewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [END]\n",
			'swapped'    => "RewriteCond %{REQUEST_FILENAME} -d [OR]\nRewriteCond %{SCRIPT_FILENAME} -f\nRewriteRule .* - [NC,L]\n",
			'file only'  => "RewriteCond %{SCRIPT_FILENAME} -f\nRewriteRule ^.* - [L]\n",
			'in mod_rewrite.c' => "<IfModule mod_rewrite.c>\n<ifmodule MOD_REWRITE.C>\n" . $guard . "</IfModule>\n</IfModule>\n",
			'other file block' => $guard . "<FilesMatch \"\\.php$\">\nRewriteRule .* - [F]\n</FilesMatch>\n",
		) as $case => $other ) {
			$this->assertSame( 'ok', $this->above( $url, $other . $gate ), $case );
		}
		foreach ( array(
			'and cookie'    => str_replace( $guard, "RewriteCond %{REQUEST_FILENAME} -f\nRewriteCond %{HTTP_COOKIE} !member\nRewriteRule ^ - [L]\n", $ms ),
			'or cookie'     => str_replace( $guard, "RewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{HTTP_COOKIE} !member\nRewriteRule ^ - [L]\n", $ms ),
			'no or'         => str_replace( $guard, str_replace( ' [OR]', '', $guard ), $ms ),
			'dirs only'     => str_replace( $guard, "RewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\n", $ms ),
			'three'         => str_replace( $guard, "RewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d [OR]\nRewriteCond %{REQUEST_FILENAME} -l\nRewriteRule ^ - [L]\n", $ms ),
			'negated'       => str_replace( $guard, "RewriteCond %{REQUEST_FILENAME} !-f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\n", $ms ),
			'other file'    => str_replace( $guard, "RewriteCond %{DOCUMENT_ROOT}/unlocked%{REQUEST_URI} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\n", $ms ),
			'target'        => str_replace( $guard, str_replace( '^ - [L]', '^ index.php [L]', $guard ), $ms ),
			'flags'         => str_replace( $guard, str_replace( '^ - [L]', '^ - [L,E=gate:1]', $guard ), $ms ),
			'no flags'      => str_replace( $guard, str_replace( '^ - [L]', '^ -', $guard ), $ms ),
			'pattern'       => str_replace( $guard, str_replace( '^ - [L]', '^wp-admin/ - [L]', $guard ), $ms ),
			'gate before'   => str_replace( $guard, $gate . $guard, $ms ),
			'skip over'     => str_replace( $guard, "RewriteRule ^ - [S=1]\n" . $guard, $ms ),
			'skip over 3'   => str_replace( $guard, "RewriteRule !^wp-includes/ - [S=3]\nRewriteRule ^wp-includes/x - [F]\n" . $guard, $ms ),
			'chained'       => str_replace( $guard, "RewriteRule ^nothing$ - [C]\n" . $guard, $ms ),
			'document root' => str_replace( $guard, str_replace( '%{REQUEST_FILENAME} -f', '%{DOCUMENT_ROOT}%{REQUEST_URI} -f', $guard ), $ms ),
			// Apache may not load a section, so a guard inside one may not exist.
			'other module'  => str_replace( $guard, "<IfModule mod_never.c>\n" . $guard . "</IfModule>\n", $ms ),
			'not rewrite'   => str_replace( $guard, "<IfModule !mod_rewrite.c>\n" . $guard . "</IfModule>\n", $ms ),
			'ifdefine'      => str_replace( $guard, "<IfDefine GUARD>\n" . $guard . "</IfDefine>\n", $ms ),
			'ifversion'     => str_replace( $guard, "<IfVersion >= 9>\n" . $guard . "</IfVersion>\n", $ms ),
			'if'            => str_replace( $guard, "<If \"%{HTTP_HOST} == 'x'\">\n" . $guard . "</If>\n", $ms ),
			'nested'        => str_replace( $guard, "<IfModule mod_rewrite.c>\n<IfDefine GUARD>\n" . $guard . "</IfDefine>\n</IfModule>\n", $ms ),
			'cond outside'  => str_replace( $guard, "<IfModule mod_never.c>\nRewriteCond %{REQUEST_FILENAME} -f [OR]\n</IfModule>\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\n", $ms ),
			// Apache merges these sections after the folder's rules, and their rewrite rules replace the folder's.
			'files gate'    => $ms . "<FilesMatch \"\\.(json|vtt)$\">\nRewriteCond %{HTTP_COOKIE} !member\nRewriteRule .* - [F]\n</FilesMatch>\n",
			'if gate'       => $ms . "<If \"! %{HTTP_COOKIE} =~ /wordpress_logged_in_/\">\nRewriteRule \\.json$ - [F]\n</If>\n",
			'else gate'     => $ms . "<If \"true\">\n</If>\n<Else>\nRewriteRule \\.json$ - [F]\n</Else>\n",
			// Apache joins a comment ending in "\\" with the next line, the guard's rule here.
			'continued'     => str_replace( "RewriteRule ^ - [L]\n", "# stop for real files \\\nRewriteRule ^ - [L]\n", $ms ),
			'continued sp'  => str_replace( "RewriteRule ^ - [L]\n", "# stop for real files \\  \nRewriteRule ^ - [L]\n", $ms ),
		) as $case => $rules ) {
			$this->assertNotSame( $ms, $rules, $case );
			$this->assertSame( 'private', $this->above( $url, $rules ), $case );
		}
	}

	public function test_the_multisite_guard_in_uploads_skips_nothing(): void {
		$this->offline();
		$this->assertSame( 'private', $this->behind( "RewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\nRewriteRule \\.json$ /gate.php [L]\n" ) );
	}

	public function test_plugin_rules_in_uploads_still_count(): void {
		$this->offline();
		foreach ( array( 'wp-rocket', 'w3tc', 'really-simple-ssl', 'solid', 'multisite-subdirectory', 'multisite-subdomain' ) as $name ) {
			$this->assertSame( 'private', $this->behind( $this->htaccess( $name ) ), $name );
		}
	}
}
