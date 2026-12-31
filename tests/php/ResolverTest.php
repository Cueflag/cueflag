<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Resolver;

final class ResolverTest extends TestCase {
	use FakeMuxCache;

	public function test_playback_id(): void {
		$m = Resolver::resolve( array( 'playback_id' => 'MadeUp00Playback02Id00ForTestsOnly01AbCdEfGh02Xyz' ) );
		$this->assertSame( 'https://stream.mux.com/MadeUp00Playback02Id00ForTestsOnly01AbCdEfGh02Xyz.m3u8', $m->src );
	}

	public function test_media_key(): void {
		$this->assertSame( 'mux:abc123', Resolver::media_key( array( 'playback_id' => 'abc123' ) ) );
		$this->assertSame( 'mux:abc123', Resolver::media_key( array( 'playback_id' => 'https://stream.mux.com/abc123.m3u8' ) ) );
		$this->assertSame( '', Resolver::media_key( array( 'playback_id' => '' ) ) );
		$this->assertSame( '', Resolver::media_key( array( 'playback_id' => 'not an id' ) ) );
	}

	public function test_stream_url_forms(): void {
		foreach ( array(
			'https://stream.mux.com/abc123.m3u8',
			'https://stream.mux.com/abc123',
			'https://stream.mux.com/abc123/highest.mp4',
			'https://stream.mux.com/abc123.m3u8?redundant_streams=true',
		) as $url ) {
			$this->assertSame( 'abc123', Resolver::resolve( array( 'src' => $url ) )?->playback_id, $url );
		}
	}

	public function test_rejects_non_mux_and_garbage(): void {
		$this->assertNull( Resolver::resolve( array( 'src' => 'https://www.youtube.com/watch?v=abc' ) ) );
		$this->assertNull( Resolver::resolve( array( 'playback_id' => 'abc"><script>' ) ) );
		$this->assertNull( Resolver::resolve( array() ) );
	}

	public function test_poster_and_title_pass_through(): void {
		$m = Resolver::resolve( array( 'playback_id' => 'abc', 'poster' => 'https://x.test/p.jpg', 'title' => 'T' ) );
		$this->assertSame( array( 'https://x.test/p.jpg', 'T' ), array( $m->poster, $m->title ) );
	}

	public function test_filter_can_supply_fields(): void {
		Filters\expectApplied( 'cueflag_resolve_media' )->once()->andReturn( array( 'playback_id' => 'fromFilter' ) );
		$this->assertSame( 'fromFilter', Resolver::resolve( array( 'post_id' => 5 ) )->playback_id );
	}

	public function test_signed_is_off_unless_something_says_so(): void {
		$this->assertFalse( Resolver::resolve( array( 'playback_id' => 'abc' ) )->signed );
		$this->assertTrue( Resolver::resolve( array( 'playback_id' => 'abc', 'signed' => true ) )->signed );
		foreach ( array( true, 'yes', 'on', '1', 'true', 1, 'sure', 'ON ' ) as $on ) { // 'sure': unrecognised fails closed
			$this->assertTrue( Resolver::resolve( array( 'playback_id' => 'abc', 'signed' => $on ) )->signed, var_export( $on, true ) );
		}
		foreach ( array( false, 'no', 'off', '0', '', 0, null ) as $off ) {
			$this->assertFalse( Resolver::resolve( array( 'playback_id' => 'abc', 'signed' => $off ) )->signed, var_export( $off, true ) );
		}
	}

	public function test_the_filter_can_turn_signed_on(): void {
		Filters\expectApplied( 'cueflag_resolve_media' )->once()->andReturn( array( 'playback_id' => 'abc', 'signed' => true ) );
		$this->assertTrue( Resolver::resolve( array( 'playback_id' => 'abc' ) )->signed );
	}

	public function test_the_filter_can_never_turn_signed_off(): void {
		foreach ( array( false, '', 'no', null ) as $answer ) {
			Filters\expectApplied( 'cueflag_resolve_media' )->once()->andReturn( array( 'playback_id' => 'abc', 'signed' => $answer ) );
			$this->assertTrue( Resolver::resolve( array( 'playback_id' => 'abc', 'signed' => true ) )->signed, var_export( $answer, true ) );
		}
		Filters\expectApplied( 'cueflag_resolve_media' )->once()->andReturn( array( 'playback_id' => 'abc' ) ); // dropped
		$this->assertTrue( Resolver::resolve( array( 'playback_id' => 'abc', 'signed' => 'yes' ) )->signed );
	}

	public function test_a_cached_signed_policy_turns_signed_on(): void {
		$this->fake_mux_cache();
		$this->put_mux( 'abc', array( 'policy' => 'signed' ) );
		$m = Resolver::resolve( array( 'playback_id' => 'abc' ) );
		$this->assertTrue( $m->signed );
		$this->assertFalse( $m->drm );
		$this->assertSame( array(), $this->mux_scheduled );
	}

	public function test_a_cached_signed_live_stream_turns_signed_on_too(): void {
		$this->fake_mux_cache();
		$this->put_mux( 'abc', array( 'policy' => 'signed', 'type' => 'live_stream', 'asset_id' => null, 'duration_ds' => null ) );
		$this->assertTrue( Resolver::resolve( array( 'playback_id' => 'abc' ) )->signed );
	}

	/** Mux answers 400 to a token on a public ID: a player whose video was changed from a signed one must still play. */
	public function test_a_cached_public_policy_is_never_signed(): void {
		$this->fake_mux_cache();
		$this->put_mux( 'abc', array( 'policy' => 'public' ) );
		foreach ( array( '', 'on', true, 'sure' ) as $signed ) {
			$this->assertFalse( Resolver::resolve( array( 'playback_id' => 'abc', 'signed' => $signed ) )->signed, var_export( $signed, true ) );
		}
		$this->put_mux_error( 'xyz', 'not_found' ); // not an answer about its policy: the mark stands
		$this->assertTrue( Resolver::resolve( array( 'playback_id' => 'xyz', 'signed' => 'on' ) )->signed );
	}

	public function test_a_cached_drm_policy_is_signed_and_flagged(): void {
		$this->fake_mux_cache();
		$this->put_mux( 'abc', array( 'policy' => 'drm' ) );
		$m = Resolver::resolve( array( 'playback_id' => 'abc' ) );
		$this->assertTrue( $m->signed );
		$this->assertTrue( $m->drm );
	}

	public function test_a_cache_miss_renders_as_the_attribute_says_and_schedules_one_lookup(): void {
		$this->fake_mux_cache();
		$this->assertFalse( Resolver::resolve( array( 'playback_id' => 'abc' ) )->signed );
		$this->assertTrue( Resolver::resolve( array( 'playback_id' => 'abc', 'signed' => true ) )->signed );
		$this->assertSame( array( array( 'cueflag_mux_lookup', array( 'abc' ) ) ), $this->mux_scheduled );
	}

	public function test_no_credentials_means_no_lookup_and_the_attribute_decides(): void {
		$this->assertFalse( Resolver::resolve( array( 'playback_id' => 'abc' ) )->signed );
	}

	public function test_media_key_never_asks_the_cache(): void {
		$this->fake_mux_cache();
		$this->assertSame( 'mux:abc', Resolver::media_key( array( 'playback_id' => 'abc' ) ) );
		$this->assertSame( array(), $this->mux_scheduled );
	}

	public function test_an_invalid_id_never_reaches_the_cache(): void {
		$this->fake_mux_cache();
		$this->assertNull( Resolver::resolve( array( 'playback_id' => 'a b' ) ) );
		$this->assertSame( array(), $this->mux_scheduled );
	}

	public function test_host_must_be_exactly_mux_but_case_insensitive(): void {
		$this->assertNull( Resolver::resolve( array( 'src' => 'https://stream.mux.com.evil.com/abc' ) ) );
		$this->assertSame( 'abc', Resolver::resolve( array( 'src' => 'https://STREAM.MUX.COM/abc' ) )?->playback_id );
	}

	public function test_scheme_is_case_insensitive_but_https_only(): void {
		$this->assertSame( 'abc123', Resolver::resolve( array( 'playback_id' => 'HTTPS://stream.mux.com/abc123' ) )?->playback_id );
		$this->assertSame( 'abc123', Resolver::resolve( array( 'src' => 'Https://Stream.Mux.Com/abc123.m3u8' ) )?->playback_id );
		foreach ( array( 'http://stream.mux.com/abc123.m3u8', 'HTTP://stream.mux.com/abc123', 'stream.mux.com/abc123', 'https://stream.mux.com/abc123.mp4', 'https://evil.test/?u=stream.mux.com/abc123' ) as $url ) {
			$this->assertNull( Resolver::resolve( array( 'playback_id' => $url ) ), $url );
		}
	}

	public function test_playback_id_is_trimmed(): void {
		$this->assertSame( 'abc', Resolver::resolve( array( 'playback_id' => "  abc\n" ) )?->playback_id );
	}

	public function test_playback_id_wins_over_src(): void {
		$m = Resolver::resolve( array( 'playback_id' => 'fromId', 'src' => 'https://stream.mux.com/fromSrc.m3u8' ) );
		$this->assertSame( 'fromId', $m?->playback_id );
	}

	public function test_playback_id_given_as_url_is_parsed(): void {
		$this->assertSame( 'abc123', Resolver::resolve( array( 'playback_id' => 'https://stream.mux.com/abc123.m3u8' ) )?->playback_id );
	}

	public function test_non_scalar_filter_values_are_ignored(): void {
		Filters\expectApplied( 'cueflag_resolve_media' )->once()->andReturn( array( 'playback_id' => 'abc', 'poster' => array( 'x' ), 'title' => new \stdClass() ) );
		$m = Resolver::resolve( array() );
		$this->assertSame( array( 'abc', '', '' ), array( $m?->playback_id, $m?->poster, $m?->title ) );
	}

	public function test_playback_id_starting_with_http_is_not_a_url(): void {
		$this->assertSame( 'httpAbc123', Resolver::resolve( array( 'playback_id' => 'httpAbc123' ) )?->playback_id );
		$this->assertSame( 'abc123', Resolver::resolve( array( 'playback_id' => 'https://stream.mux.com/abc123.m3u8' ) )?->playback_id );
	}

	public function test_media_key_is_provider_and_id(): void {
		$this->assertSame( 'mux:abc123', Resolver::resolve( array( 'playback_id' => 'abc123' ) )->key() );
		$this->assertSame( 'mux', Resolver::resolve( array( 'playback_id' => 'abc123' ) )->provider );
		$this->assertSame( 'vimeo:42', ( new \Cueflag\Media( '42', 'https://x.test/42', provider: 'vimeo' ) )->key() );
	}

	public function test_transcript_and_captions_pass_through_as_typed(): void {
		$m = Resolver::resolve( array( 'playback_id' => 'abc', 'transcript' => ' https://x.test/t.json ', 'captions' => '12' ) );
		$this->assertSame( array( 'https://x.test/t.json', '12' ), array( $m->transcript, $m->captions ) );
		$m = Resolver::resolve( array( 'playback_id' => 'abc', 'transcript' => array( 'x' ), 'captions' => null ) );
		$this->assertSame( array( '', '' ), array( $m->transcript, $m->captions ) );
	}

	public function test_filter_can_supply_the_transcript_and_captions(): void {
		Filters\expectApplied( 'cueflag_resolve_media' )->once()->andReturn( array( 'playback_id' => 'abc', 'transcript' => '11994', 'captions' => 'https://x.test/c.vtt' ) );
		$m = Resolver::resolve( array( 'post_id' => 5 ) );
		$this->assertSame( array( '11994', 'https://x.test/c.vtt' ), array( $m->transcript, $m->captions ) );
	}

	public function test_signed_flag_reads_a_value_with_no_video_and_fails_closed(): void {
		foreach ( array( true, 1, 'yes', 'ON', '1', 'true', 'sure', 'signed' ) as $on ) {
			$this->assertTrue( Resolver::signed_flag( $on ), var_export( $on, true ) );
		}
		foreach ( array( null, '', false, 0, 'no', 'Off', '0', 'false' ) as $off ) {
			$this->assertFalse( Resolver::signed_flag( $off ), var_export( $off, true ) );
		}
	}

	private const BUNNY = 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';

	public function test_a_file_and_a_stream_elsewhere(): void {
		$m = Resolver::resolve( array( 'playback_id' => ' https://media.example.com/a/talk.mp4?v=2 ', 'title' => 'T', 'captions' => '12', 'signed' => true ) );
		$this->assertSame( array( 'file', 'https://media.example.com/a/talk.mp4?v=2', false, 'T', '12', false, false ), array( $m->provider, $m->src, $m->hls, $m->title, $m->captions, $m->signed, $m->is_mux() ) );
		$this->assertMatchesRegularExpression( '/^file:[0-9a-f]{32}$/D', $m->key() );
		$this->assertTrue( Resolver::resolve( array( 'src' => 'https://media.example.com/talk.m3u8' ) )->hls );
	}

	public function test_a_file_s_key_is_its_address_without_the_query(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$key = Resolver::url_key( 'https://media.example.com/talk.mp4' );
		foreach ( array( 'https://media.example.com/talk.mp4?token=x', 'https://MEDIA.example.com/talk.mp4#t=9', 'https://media.example.com:443/talk.mp4' ) as $same ) {
			$this->assertSame( $key, Resolver::url_key( $same ), $same );
		}
		foreach ( array( 'https://media.example.com/Talk.mp4', 'https://media.example.com:8443/talk.mp4', 'https://media.example.com/talk.m4v', 'https://www.example.com/talk.mp4' ) as $other ) {
			$this->assertNotSame( $key, Resolver::url_key( $other ), $other );
		}
	}

	public function test_every_bunny_link_is_one_video(): void {
		Functions\when( 'get_option' )->justReturn( array( 'bunny_zone' => 'vz-1' ) );
		$key = 'bunny:vz-1/' . self::BUNNY;
		foreach ( array( 'https://vz-1.b-cdn.net/' . self::BUNNY . '/playlist.m3u8', 'https://vz-1.b-cdn.net/' . self::BUNNY . '/play_720p.mp4', 'https://iframe.mediadelivery.net/embed/7/' . self::BUNNY, 'https://player.mediadelivery.net/play/7/' . strtoupper( self::BUNNY ) ) as $url ) {
			$this->assertSame( $key, Resolver::url_key( $url ), $url );
			$this->assertSame( $key, Resolver::media_key( array( 'playback_id' => $url ) ), $url );
		}
		$this->assertSame( 1, preg_match( \Cueflag\Progress\Store::KEY, $key ) );
	}

	public function test_a_filter_s_video_elsewhere_can_t_be_signed(): void {
		\Brain\Monkey\Filters\expectApplied( 'cueflag_resolve_media' )->andReturn( array( 'src' => 'https://media.example.com/talk.mp4', 'signed' => true ) );
		$this->assertFalse( Resolver::resolve( array( 'playback_id' => 'abc' ) )->signed );
	}

	public function test_a_mux_address_that_is_not_a_stream_is_nothing(): void {
		foreach ( array( 'https://image.mux.com/abc/a.mp4', 'https://stream.mux.com/a-b/high.mp4', 'https://mux.com/a.mp4' ) as $url ) {
			$this->assertNull( Resolver::resolve( array( 'playback_id' => $url ) ), $url );
		}
	}
}
