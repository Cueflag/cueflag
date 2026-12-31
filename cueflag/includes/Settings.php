<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Global defaults with per-player overrides. Named presets (later) become a layer
 * between defaults() and the per-player overrides, so keep every key flat.
 */
final class Settings {
	public const OPTION = 'cueflag_settings';
	private const BOOLS = array( 'captions_default', 'back_to_start', 'pause_others', 'mux_data', 'mux_data_cookies', 'time_stamp', 'search', 'transcript_below', 'fc_require_end', 'fc_auto_complete', 'resume', 'sticky', 'mux_data_consent', 'upload_mp4', 'upload_captions', 'remember', 'embed_thumbnails', 'history', 'video_details' );
	/** Site-only: effective() never reads an override for these, so no block or shortcode can change them. fc_completion and fc_threshold aren't in BOOLS; the block's own attributes override them for FluentCommunity only. */
	private const SITE_ONLY = array( 'fc_require_end', 'fc_auto_complete', 'fc_completion', 'fc_threshold', 'upload_mp4', 'upload_captions', 'remember', 'embed_thumbnails', 'progress_keep', 'signed_role', 'history', 'video_details' );
	/**
	 * Analytics a per-player override may only tighten: it can turn these off, but an "on" is
	 * ignored when the site has them off, so a contributor can't undo the site owner's
	 * consent-safe choice (design §13 R9). An override that isn't recognised turns them off
	 * (fail closed). The cueflag_mux_data_enabled filter runs afterwards, for a consent tool: it
	 * decides mux_data alone, and may turn it on per viewer where this left it off. It never
	 * touches mux_data_cookies.
	 */
	private const TIGHTEN_ONLY = array( 'mux_data', 'mux_data_cookies' );
	/**
	 * Settings where "stricter" means on: an override can only turn them on, and one that isn't
	 * recognised turns them on too (fail closed). A contributor may make a player wait for consent,
	 * never stop it waiting.
	 */
	private const STRICT_WHEN_ON = array( 'mux_data_consent' );
	/** How a FluentCommunity lesson is completed: the playhead reached the end, or enough seconds were watched. */
	public const FC_COMPLETIONS = array( 'playhead', 'seconds' );
	/** The playback policy an uploaded video starts with (the Uploading video to Mux section; the dialog may change it). */
	public const UPLOAD_POLICIES = Mux\Client::UPLOAD_POLICIES;
	/** The video quality an uploaded video starts with (Mux's basic or plus; premium isn't offered). */
	public const UPLOAD_QUALITIES = Mux\Client::UPLOAD_QUALITIES;
	/**
	 * The lowest role a post's author may have for signed videos to play in it, highest first, and the
	 * capability that stands for it: a role a plugin made counts by what it can do, not by its name.
	 */
	public const SIGNED_ROLES = array(
		'administrator' => 'manage_options',
		'editor'        => 'edit_others_posts',
		'author'        => 'publish_posts',
		'contributor'   => 'edit_posts',
	);
	/** Months without watching after which saved progress is deleted; 0 keeps it. */
	public const PROGRESS_KEEPS = array( 0, 6, 12, 24, 36 );
	/** hide: no title; mux: the title the Mux asset carries; custom: the player's own title. */
	public const TITLE_DISPLAYS = array( 'hide', 'mux', 'custom' );
	/** When a transcript loads: when first opened, when scrolled into view, or with the page. */
	public const TRANSCRIPT_LOADS = array( 'open', 'visible', 'eager' );

	public static function defaults(): array {
		return array(
			'accent_color'      => '',   // '' = the skin's own accent
			'captions_default'  => true,
			'back_to_start'     => true,
			'pause_others'      => true,
			'mux_data'          => true,
			'mux_data_cookies'  => false, // off: <mux-data disable-cookies> (design §13 R9)
			'time_stamp'        => true, // [cueflag_time] shows its time in front of the content (decision 49)
			'search'            => true, // a Search button on every player
			'transcript_below'  => true, // a collapsed transcript under every player (decision 47)
			'fc_require_end'    => true, // FluentCommunity lessons: complete only after the video ends (Phase 3)
			'fc_auto_complete'  => true, // FluentCommunity lessons: complete automatically when it ends
			'resume'            => true,  // resume where the viewer left off (Phase 2)
			'sticky'            => true,  // a mini player when the playing video scrolls out of view
			'mux_data_consent'  => false, // on: <mux-data> waits for the site's consent tool
			'upload_mp4'        => false, // Uploading video to Mux: ask for an MP4 copy
			'upload_captions'   => false, // ask for auto-generated captions
			'remember'          => true,  // each viewer's speed and captions choice carries over to their next video
			'embed_thumbnails'  => true,  // a YouTube or Vimeo video with no poster shows the service's picture before it plays
			'history'           => true,  // members' watch history is kept on the server; a person's own choice comes first (Progress\History)
			'video_details'     => true,  // search engines are told about public videos (VideoDetails)
			'fc_completion'     => 'playhead', // FluentCommunity lessons: playhead (plays to the end) or seconds (watched)
			'fc_threshold'      => 70,    // seconds mode: the share of the video, in percent, 1-100
			'title_display'     => 'hide',
			'transcript_load'   => 'open',
			'captions_language' => self::locale_language(), // the Captions panel's default for a new file (Mux captions upload)
			'upload_policy'     => 'public', // Uploading video to Mux: the dialog's playback, public or signed
			'upload_quality'    => 'basic',  // basic or plus
			'upload_max_gb'     => 10,       // the largest video upload, in gigabytes, 1-1000
			'bunny_zone'        => '',       // the Bunny Stream pull zone (vz-…), for Bunny embed links, the library and private playback
			'bunny_library'     => '',       // its library's ID, digits, for Bunny's API
			'upload_service'    => 'mux',    // where the upload dialog sends a video first: mux or bunny
			'acf_post_types'    => array(),  // the post types whose posts get Cueflag's video fields (Integrations\Acf)
			'progress_keep'     => 0,     // saved progress is kept until a site chooses otherwise
			'signed_role'       => 'editor', // signed videos play only in posts by an author with this role or a higher one
		);
	}

	/**
	 * The site's language, as a captions language: get_locale()'s part before the first _ or -
	 * (en_US is en), lower case; en when that isn't one Client::LANGUAGE accepts.
	 */
	private static function locale_language(): string {
		$language = strtolower( (string) preg_split( '/[_-]/', (string) get_locale(), 2 )[0] );
		return 1 === preg_match( Mux\Client::LANGUAGE, $language ) ? $language : 'en';
	}

	/**
	 * A site that has never had Cueflag (Progress\Schema::install()): Mux Data starts off (owner,
	 * 2026-12-24), until someone turns it on. Written rather than changed in defaults(), so that a
	 * site that has relied on the default keeps what it has (since 0.5.0, which brought the table:
	 * an older one that never saved its settings can't be told from a new one). add_option() never replaces a saved one.
	 */
	public static function first_install(): void {
		add_option( self::OPTION, array( 'mux_data' => false ) );
	}

	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? array_intersect_key( $saved, self::defaults() ) : array();
		// Re-sanitized on read: update_option() from WP-CLI or a migration skips sanitize().
		return self::sanitize( array_merge( self::defaults(), $saved ) );
	}

	/**
	 * Analytics keys (TIGHTEN_ONLY) only take an override that turns them off. mux_data_consent
	 * (STRICT_WHEN_ON) is the reverse: an override can only turn it on, and an unrecognised word
	 * turns it on too (fail closed).
	 *
	 * @param array<string, mixed> $overrides null, missing or '' = use the global value. An
	 *                                        unrecognised word (e.g. "disabled") also keeps the
	 *                                        global value, except for mux_data and
	 *                                        mux_data_cookies, where it means off.
	 */
	public static function effective( array $overrides ): array {
		$settings = self::get();
		foreach ( array_diff( self::BOOLS, self::SITE_ONLY ) as $key ) {
			if ( ! isset( $overrides[ $key ] ) || '' === $overrides[ $key ] ) {
				continue;
			}
			$value = self::override_bool( $overrides[ $key ] );
			if ( in_array( $key, self::STRICT_WHEN_ON, true ) ) {
				if ( false === $value ) {
					continue; // may only turn on: an "off" is ignored
				}
				$value = true; // fail closed: "wait" and other unrecognised words mean on
			} elseif ( in_array( $key, self::TIGHTEN_ONLY, true ) ) {
				if ( true === $value ) {
					continue; // may only tighten
				}
				$value = false; // fail closed: "disabled", "none" and other unrecognised values mean off
			}
			if ( null !== $value ) {
				$settings[ $key ] = $value;
			}
		}
		$title = self::title_display( $overrides['title_display'] ?? null );
		if ( null !== $title ) {
			$settings['title_display'] = $title;
		}
		$load = self::choice( $overrides['transcript_load'] ?? null, self::TRANSCRIPT_LOADS );
		if ( null !== $load ) {
			$settings['transcript_load'] = $load;
		}
		return $settings;
	}

	/** One of TITLE_DISPLAYS (any case, trimmed); else null. */
	private static function title_display( mixed $value ): ?string {
		return self::choice( $value, self::TITLE_DISPLAYS );
	}

	/**
	 * One of $choices (any case, trimmed); else null.
	 *
	 * @param list<string> $choices
	 */
	private static function choice( mixed $value, array $choices ): ?string {
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		return in_array( $value, $choices, true ) ? $value : null;
	}

	/**
	 * A bool, an int, or 1/0/true/false/yes/no/on/off (any case, trimmed); else null. Note '' reads
	 * as false: a caller that means "use the default" for '' must check for it first, as effective()
	 * does. Public for the FluentCommunity integration's per-block `completion` attribute.
	 */
	public static function override_bool( mixed $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return 0 !== $value;
		}
		return is_string( $value ) ? filter_var( $value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE ) : null;
	}

	public static function to_bool( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return ! in_array( strtolower( trim( (string) $value ) ), array( '0', 'false', 'no', 'off', '' ), true );
	}

	/**
	 * register_setting() sanitize_callback, and get()'s read-time check. Only defaults()' keys come
	 * back. `accent_clear` is the settings page's "use the skin's accent" box: a colour input can't
	 * submit an empty value, so a ticked box empties the colour instead.
	 *
	 * A key that is absent from $input wasn't on the posted form (a stale tab from an older
	 * version, a partial update_option()): it keeps its stored value, and the default when none is
	 * stored or the stored one is garbage (an array, an unknown word for a choice). A garbage
	 * value that is posted, rather than absent, reads as off; an unrecognised word for
	 * mux_data or mux_data_cookies, posted or stored, is off too; for mux_data_consent (STRICT_WHEN_ON) anything but a recognised "no" reads as on, garbage included. The settings page prints a hidden "0" before each
	 * checkbox, so an unticked box is present, as '0'. The stored option is read raw and only when
	 * a key is absent; get() always passes every key, so it never reaches it (no recursion).
	 */
	public static function sanitize( mixed $input ): array {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$stored   = null;
		// The raw stored value of $key, or null when there is none or it isn't a scalar.
		$stored_value = static function ( string $key ) use ( &$stored ): mixed {
			if ( null === $stored ) {
				$option = get_option( self::OPTION, array() );
				$stored = is_array( $option ) ? $option : array();
			}
			return is_scalar( $stored[ $key ] ?? null ) ? $stored[ $key ] : null;
		};
		// The posted value when the key is present (as it is, scalar or not), else the stored one.
		$value = static fn( string $key ): mixed => array_key_exists( $key, $input ) ? $input[ $key ] : $stored_value( $key );

		$clear = is_scalar( $input['accent_clear'] ?? null ) && self::to_bool( $input['accent_clear'] );
		$color = $value( 'accent_color' );
		$color = ! $clear && is_string( $color ) ? $color : '';
		$clean = array( 'accent_color' => (string) ( sanitize_hex_color( $color ) ?? '' ) );
		foreach ( self::BOOLS as $key ) {
			$raw = $value( $key );
			if ( is_scalar( $raw ) ) {
				// Analytics fail closed: only a recognised "yes" turns them on, so a raw "disabled" is off.
				if ( in_array( $key, self::TIGHTEN_ONLY, true ) ) {
					$clean[ $key ] = true === self::override_bool( $raw );
				} elseif ( in_array( $key, self::STRICT_WHEN_ON, true ) ) {
					$clean[ $key ] = false !== self::override_bool( $raw ); // only a recognised "no" is off
				} else {
					$clean[ $key ] = self::to_bool( $raw );
				}
			} else {
				// Garbage that is posted reads as off, except where off is the lax side (consent). For the
				// analytics keys stored garbage does too: saving another tab mustn't turn analytics on.
				$strict        = in_array( $key, self::STRICT_WHEN_ON, true );
				$garbage       = array_key_exists( $key, $input ) || ( ( $strict || in_array( $key, self::TIGHTEN_ONLY, true ) ) && array_key_exists( $key, $stored ?? array() ) );
				$clean[ $key ] = $garbage ? $strict : $defaults[ $key ];
			}
		}
		$clean['fc_completion']   = self::choice( $value( 'fc_completion' ), self::FC_COMPLETIONS ) ?? $defaults['fc_completion'];
		$threshold                = $value( 'fc_threshold' );
		// An int clamped to 1-100 (a negative one is 1); anything that isn't a number is the default.
		$clean['fc_threshold']    = is_scalar( $threshold ) && is_numeric( $threshold ) ? max( 1, min( 100, (int) $threshold ) ) : $defaults['fc_threshold'];
		$clean['title_display']   = self::title_display( $value( 'title_display' ) ) ?? $defaults['title_display'];
		$clean['transcript_load'] = self::choice( $value( 'transcript_load' ), self::TRANSCRIPT_LOADS ) ?? $defaults['transcript_load'];
		// A language tag Mux takes (Client::LANGUAGE), trimmed; anything else is the site's language.
		$language                   = $value( 'captions_language' );
		$language                   = is_string( $language ) ? trim( $language ) : '';
		$clean['captions_language'] = 1 === preg_match( Mux\Client::LANGUAGE, $language ) ? $language : $defaults['captions_language'];
		$clean['upload_policy']  = self::choice( $value( 'upload_policy' ), self::UPLOAD_POLICIES ) ?? $defaults['upload_policy'];
		$clean['upload_quality'] = self::choice( $value( 'upload_quality' ), self::UPLOAD_QUALITIES ) ?? $defaults['upload_quality'];
		// An int clamped to 1-1000 gigabytes; anything that isn't a number is the default.
		$max                     = $value( 'upload_max_gb' );
		$clean['upload_max_gb']  = is_scalar( $max ) && is_numeric( $max ) ? max( 1, min( 1000, (int) $max ) ) : $defaults['upload_max_gb'];
		$zone                    = $value( 'bunny_zone' );
		$clean['bunny_zone']     = is_string( $zone ) ? VideoSource::zone( $zone ) : '';
		$library                 = $value( 'bunny_library' );
		$library                 = is_int( $library ) ? (string) $library : $library;
		$clean['bunny_library']  = is_string( $library ) && 1 === preg_match( Bunny\Credentials::LIBRARY, trim( $library ) ) ? trim( $library ) : '';
		$clean['upload_service'] = self::choice( $value( 'upload_service' ), array( 'mux', 'bunny' ) ) ?? $defaults['upload_service'];
		$types                   = array_key_exists( 'acf_post_types', $input ) ? $input['acf_post_types'] : null;
		if ( null === $types ) {
			$option = get_option( self::OPTION, array() );
			$types  = is_array( $option ) ? $option['acf_post_types'] ?? array() : array();
		}
		$clean['acf_post_types'] = self::post_types( $types );
		$keep                    = $value( 'progress_keep' );
		$keep                    = is_scalar( $keep ) && is_numeric( $keep ) ? (int) $keep : 0;
		$clean['progress_keep']  = in_array( $keep, self::PROGRESS_KEEPS, true ) ? $keep : 0; // anything unknown deletes nothing
		// Posted or stored, an unknown word is the default.
		$clean['signed_role']    = self::choice( $value( 'signed_role' ), array_keys( self::SIGNED_ROLES ) ) ?? $defaults['signed_role'];
		return $clean;
	}

	/**
	 * The post type names in $value. Not whether they are registered: a plugin's type is missing while
	 * that plugin is off, and its box should come back with it.
	 *
	 * @return list<string>
	 */
	private static function post_types( mixed $value ): array {
		$names = array_filter( is_array( $value ) ? $value : array(), static fn( $name ): bool => is_string( $name ) && 1 === preg_match( '/^[a-z0-9_-]{1,20}$/D', $name ) );
		return array_slice( array_values( array_unique( $names ) ), 0, 100 );
	}
}
