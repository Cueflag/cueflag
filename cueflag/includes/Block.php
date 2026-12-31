<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/** The cueflag/player block: registration, and its attributes as Render::player() arguments. */
final class Block {
	/** block.json's attributes, in order; all strings, '' = empty or "site default". */
	public const ATTRIBUTES = array(
		'playbackId', 'poster', 'title', 'titleDisplay', 'chapters',
		'captions', 'backToStart', 'pauseOthers', 'muxData', 'muxDataCookies', 'muxDataConsent', 'playerId',
		'transcript', 'captionsFile', 'transcriptBelow', 'transcriptLoad', 'search',
		'completion', 'resume', 'sticky', 'completionMode', 'completionThreshold', 'signed', 'mode', 'autoplay', 'loop', 'fields',
	);

	/** The attributes a custom field can fill (`fields` maps one to a source), and the argument each is. */
	public const FIELD_ATTRIBUTES = array(
		'playbackId'   => 'playback_id',
		'title'        => 'title',
		'poster'       => 'poster',
		'transcript'   => 'transcript',
		'chapters'     => 'chapters',
		'captionsFile' => 'captions',
		'signed'       => 'signed',
		'autoplay'     => 'autoplay',
		'loop'         => 'loop',
	);

	/**
	 * helpers.js's script handle. WordPress names block.json's editorScript files
	 * "<namespace>-<name>-editor-script" and, after the first, "…-2", "…-3"; helpers.js is first,
	 * so editor.asset.php can depend on it by this name. A literal because editor.asset.php is a
	 * static file; PHP asks WordPress instead (editor_handle()).
	 */
	public const HELPERS_HANDLE = 'cueflag-player-editor-script';

	/** editor.js's script handle, as WordPress generates it: block.json's second editorScript file. */
	public static function editor_handle(): string {
		return generate_block_asset_handle( 'cueflag/player', 'editorScript', 1 );
	}

	/** The playlist block's editor script. */
	public static function playlist_handle(): string {
		return generate_block_asset_handle( 'cueflag/playlist', 'editorScript' );
	}

	/** The watch history block's editor script. */
	public static function history_handle(): string {
		return generate_block_asset_handle( 'cueflag/history', 'editorScript' );
	}

	/** The settings a block may leave to the site, and those that decide whether one of its controls can do anything. */
	private const SITE_DEFAULTS = array(
		'title_display', 'captions_default', 'back_to_start', 'pause_others', 'resume', 'sticky', 'search', 'transcript_below', 'transcript_load',
		'mux_data', 'mux_data_cookies', 'mux_data_consent', 'fc_require_end', 'fc_completion', 'fc_threshold', 'bunny_zone',
	);

	/**
	 * init. editor.js says what "Site default" is and hides controls that can't do anything, so it
	 * gets those settings as window.cueflagEditor.site (and the Bunny pull zone, to read a Bunny embed
	 * link as the server does). Booleans, a number, allow-listed words and a host name's part
	 * (Settings::sanitize()), so the JSON can't close its script.
	 */
	public static function register(): void {
		register_block_type( CUEFLAG_DIR . 'blocks/player' );
		register_block_type( CUEFLAG_DIR . 'blocks/playlist', array( 'skip_inner_blocks' => true ) ); // Playlist::block() renders its players
		register_block_type( CUEFLAG_DIR . 'blocks/history' ); // a member's own watch history choice
		wp_add_inline_script(
			self::editor_handle(),
			'window.cueflagEditor = ' . wp_json_encode( array( 'site' => array_intersect_key( Settings::get(), array_flip( self::SITE_DEFAULTS ) ) ) ) . ';',
			'before'
		);
	}

	/**
	 * enqueue_block_editor_assets, and FluentCommunity's editor (Integrations\FluentCommunity::
	 * editor_assets()): the Mux picker's and Captions panel's data, window.cueflagEditor.mux =
	 * { configured, browse, lookup, tracks, editTracks, readOnly, captionsLanguage, userLocale }. Per user (browse is Mux\PickerRoutes::can_browse(), lookup the lookup route's
	 * edit_posts), so it's added only where the editor
	 * loads, for the user loading it, and never at init into anything shared: block editor pages
	 * are logged-in pages no page cache serves to someone else. Nothing about the token (no hint,
	 * no environment). Booleans and the language tag (Settings' sanitized `captions_language`), so
	 * the JSON can't close its script.
	 *
	 * The upload button's data (upload plan Task 5): `upload` (the API is set up, the token's known
	 * write access isn't `no`, and the user may upload at all: UploadPolicy::may_upload_at_all()),
	 * `uploadDefaults` { policy, quality, mp4, captions, captionsLanguage, maxBytes } from the
	 * site's settings (signed only when a signing key is set; the language is the default captions
	 * language's primary subtag when Mux lists it, else auto), `signing`, `uploadLanguages`, and,
	 * only when `upload`: `uploadModule` (the URL of cueflag-upload.js), `restRoot` and `restNonce`.
	 *
	 * @param mixed $lesson null (or anything but an int, as the action's empty argument) in core's editor. In FluentCommunity's lesson editor
	 *                     (Integrations\FluentCommunity::editor_assets()), the lesson's ID, or 0 when
	 *                     the request names none: `upload` then follows UploadPolicy::can_upload()
	 *                     for that lesson (false for 0, as there's no post or lesson to upload to),
	 *                     and `fcLesson` is added beside `mux`.
	 */
	public static function editor_data( mixed $lesson = null ): void {
		// Hooked on enqueue_block_editor_assets, where do_action() hands the callback '' for "no arguments": only an int is a lesson.
		$lesson = is_int( $lesson ) ? $lesson : null;
		$configured = null !== Mux\Credentials::from_config();
		// What the token's write probe last learned, from the cache alone: this is a page render, and
		// the probe is a POST to Mux. Unknown counts as not yet; the Captions panel's first list asks.
		$access   = $configured ? Mux\Client::known_write_access() : 'unknown';
		$settings = Settings::get();
		$upload   = $configured && 'no' !== $access
			&& ( null === $lesson ? Mux\UploadPolicy::may_upload_at_all() : ( $lesson > 0 && Mux\UploadPolicy::can_upload( array( 'lesson' => $lesson ) ) ) );
		$signing  = null !== Mux\Signer::from_config();
		$language = strtolower( explode( '-', $settings['captions_language'], 2 )[0] );
		$mux      = array(
			'configured'       => $configured,
			'browse'           => Mux\PickerRoutes::can_browse(),
			'lookup'           => current_user_can( 'edit_posts' ),
			'tracks'           => $configured,
			'editTracks'       => 'yes' === $access && Mux\TrackPolicy::may_edit_at_all(),
			'readOnly'         => 'no' === $access,
			'captionsLanguage' => $settings['captions_language'],
			// The user's language as a BCP 47 tag (de-DE), for naming languages in the Captions panel's labels.
			'userLocale'       => str_replace( '_', '-', preg_replace( '/[^A-Za-z0-9_]/', '', (string) get_user_locale() ) ),
			'upload'           => $upload,
			'uploadDefaults'   => array(
				// '': the site's uploads are signed, but there is no key that works now. The dialog then asks, rather than make a public video.
				'policy'           => 'signed' !== $settings['upload_policy'] ? 'public' : ( $signing ? 'signed' : '' ),
				'quality'          => $settings['upload_quality'],
				'mp4'              => $settings['upload_mp4'],
				'captions'         => $settings['upload_captions'],
				'captionsLanguage' => in_array( $language, Mux\Client::UPLOAD_CAPTION_LANGUAGES, true ) && 'auto' !== $language ? $language : 'auto',
				'maxBytes'         => Mux\Uploads::max_bytes(),
			),
			'signing'          => $signing,
			'uploadLanguages'  => Mux\Client::UPLOAD_CAPTION_LANGUAGES,
		);
		if ( $upload ) {
			// The cancel sent while the page unloads can't go through apiFetch, and FC's lesson editor may not set up its nonce middleware.
			$mux['uploadModule'] = Assets::url( 'cueflag-upload.js' );
			$mux['restRoot']     = rest_url();
			$mux['restNonce']    = wp_create_nonce( 'wp_rest' );
		}
		$data = array( 'mux' => $mux );
		if ( null !== Bunny\Credentials::from_config() ) {
			$data['bunny'] = self::bunny_data( $settings, $lesson );
		}
		if ( Integrations\Acf::active() && $settings['acf_post_types'] ) {
			$data['postFields'] = Integrations\Acf::BLOCK_FIELDS; // "Use the post's Cueflag fields"
		}
		if ( null !== $lesson ) {
			$data['fcLesson'] = $lesson;
		}
		wp_add_inline_script(
			self::editor_handle(),
			'window.cueflagEditor = Object.assign( window.cueflagEditor || {}, ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ' );',
			'before'
		);
	}

	/** What this user may do with the Bunny library in the editor. Never the key, nor anything about it. */
	private static function bunny_data( array $settings, ?int $lesson ): array {
		$language = strtolower( explode( '-', $settings['captions_language'], 2 )[0] );
		$data     = array(
			'first'  => 'bunny' === $settings['upload_service'], // the library's first tab, and the upload dialog's first choice
			'browse' => Bunny\Routes::can_browse(),
			'lookup' => current_user_can( 'edit_posts' ),
			'upload' => ! Bunny\Client::read_only()
				&& ( null === $lesson ? Mux\UploadPolicy::may_upload_at_all() : ( $lesson > 0 && Mux\UploadPolicy::can_upload( array( 'lesson' => $lesson ) ) ) ),
		);
		return ! $data['upload'] ? $data : $data + array(
			// What is set up here, not what Bunny does: only Settings → Check knows that.
			'private'      => Bunny\Signer::problem() ? 'broken' : ( Bunny\Signer::from_config() ? 'yes' : 'no' ),
			'language'     => 1 === preg_match( Bunny\Client::LANGUAGE, $language ) ? $language : 'en',
			'maxBytes'     => Mux\Uploads::max_bytes(),
			'uploadModule' => Assets::url( 'cueflag-upload-tus.js' ),
			'restRoot'     => rest_url(),
			'restNonce'    => wp_create_nonce( 'wp_rest' ),
		);
	}

	/**
	 * Where a block player renders in the shortcode pass. Its id is a random token for one slot,
	 * good once, in this request only: an author who types the tag gets nothing.
	 */
	public const SLOT = 'cueflag_block_slot';

	/** Content filters that run do_blocks (9) before do_shortcode (11). An integration adds its own: add_pass(). */
	private const PASSES = array( 'the_content', 'widget_block_content' );

	/** @var array<string, \Closure> token => ( bool $direct ): string, what prints it; $direct: outside the shortcode pass */
	private static array $slots = array();
	/** held() calls running: every player gets a slot. */
	private static int $held = 0;

	/**
	 * Running passes, innermost last: [ hook, block renders may defer, the posts whose content it holds,
	 * Origin::marks() as it began ].
	 * The post is read when the pass opens, before a query block in the content moves the loop on;
	 * none for a pass that isn't a post's content (a widget, an element).
	 *
	 * @var list<array{0: string, 1: bool, 2: list<int>, 3: array{0: int, 1: int, 2: int}}>
	 */
	private static array $passes = array();
	/** @var list<string> the content filters: the_content, marked or not, and each one add_pass() marked */
	private static array $hooks = self::PASSES;

	/** Test hook: replaces Render::player(). */
	public static ?\Closure $render = null;

	/** Test hook: a new request. */
	public static function reset(): void {
		self::$slots  = array();
		self::$held   = 0;
		self::$passes = array();
		self::$hooks  = self::PASSES;
		self::$render = null;
	}

	/**
	 * init. The slot shortcode, and three markers on each content filter: before do_blocks, between
	 * it and do_shortcode, and after do_shortcode.
	 */
	public static function register_slots(): void {
		add_shortcode( self::SLOT, array( self::class, 'slot' ) );
		foreach ( self::PASSES as $hook ) {
			self::add_pass( $hook );
		}
		Origin::register();
	}

	/**
	 * Marks $hook as a content filter that runs do_blocks at or before 10 and do_shortcode at 11
	 * (Integrations\Kadence's elements). blocks_done() must come after do_blocks: at 10 both, so
	 * call this after do_blocks was added there.
	 */
	public static function add_pass( string $hook ): void {
		self::$hooks = array_values( array_unique( array_merge( self::$hooks, array( $hook ) ) ) );
		add_filter( $hook, array( self::class, 'open_pass' ), 8 );
		add_filter( $hook, array( self::class, 'blocks_done' ), 10 );
		add_filter( $hook, array( self::class, 'close_pass' ), 12 );
	}

	/** Before do_blocks: block renders in this pass may defer if do_shortcode runs after it. */
	public static function open_pass( mixed $content ): mixed {
		$hook           = (string) current_filter();
		$at             = has_filter( $hook, 'do_shortcode' ); // its priority, or false
		self::$passes[] = array( $hook, false !== $at && ( ! is_int( $at ) || $at > 10 ), 'the_content' === $hook ? self::content_of( $content ) : array(), Origin::marks(), false );
		return is_string( $content ) ? Stamp::add( $content, Origin::posts( '[cueflag' ) ) : $content;
	}

	/**
	 * The current post; and an unknown one, when a shortcode or a block (but WordPress's own, for a post's
	 * content) runs the_content on something else, such as another post's content with this post still set.
	 */
	private static function content_of( mixed $content ): array {
		$id = (int) get_the_ID();
		return Origin::inside_another() && ( ! is_string( $content ) || ! str_contains( (string) get_post_field( 'post_content', $id ), trim( $content ) ) ) ? array( $id, 0 ) : array( $id );
	}

	/**
	 * Origin's: the posts whose content the innermost running content filter holds; empty for a widget
	 * or an element, which only people who manage the site write; array( 0 ) when that filter has no
	 * open pass (before our marker, or after the last one). With it, Origin::marks() as that pass began.
	 * null when no content filter is running.
	 *
	 * @return array{0: list<int>, 1: array{0: int, 1: int, 2: int}}|null
	 */
	public static function sources(): ?array {
		$running = array_values( (array) ( $GLOBALS['wp_current_filter'] ?? array() ) );
		for ( $i = count( $running ) - 1; $i >= 0; $i-- ) {
			$hook = $running[ $i ];
			if ( ! in_array( $hook, self::$hooks, true ) ) {
				continue;
			}
			// The nth run of a filter inside itself has the nth pass on it: one a caught throw left open is later.
			$nth  = count( array_keys( array_slice( $running, 0, $i + 1 ), $hook, true ) );
			$open = array_values( array_filter( self::$passes, static fn( $p ) => $p[0] === $hook ) );
			return isset( $open[ $nth - 1 ] ) ? array_slice( $open[ $nth - 1 ], 2, 2 ) : array( array( 0 ), array( 0, 0, 0 ) );
		}
		return null;
	}

	/** After do_blocks: a block rendered from here on (inside a shortcode) renders where it is. */
	public static function blocks_done( mixed $content ): mixed {
		$at = self::find( (string) current_filter() );
		if ( null !== $at ) {
			self::$passes[ $at ][1] = false;
			self::$passes[ $at ][4] = true;
			array_splice( self::$passes, $at + 1 ); // passes opened since and never closed (a throw)
		}
		return $content;
	}

	/** Whether any content is being filtered now. */
	public static function in_pass(): bool {
		return array() !== self::$passes;
	}

	/** Whether content is being filtered whose blocks aren't done: its own shortcodes are still to run. */
	public static function before_blocks(): bool {
		return self::$passes && ! self::$passes[ count( self::$passes ) - 1 ][4];
	}

	/**
	 * After do_shortcode: closes this hook's pass, and any opened inside it that a caught throw
	 * left open, so none is left deferring. A slot still in the content sat inside something
	 * that didn't run shortcodes, so it renders here, directly, wherever it sits: inside an HTML
	 * comment or an attribute too, just as the block's own output would have before slots.
	 * Unknown or used tokens render nothing.
	 */
	public static function close_pass( mixed $content ): mixed {
		$at = self::find( (string) current_filter() );
		if ( null !== $at ) {
			array_splice( self::$passes, $at );
		}
		return is_string( $content ) ? self::fill( Stamp::remove( $content ), true ) : $content;
	}

	/** $content with what waits in each of its slots. $direct: this isn't the shortcode pass, so no gate's shortcode is running. */
	public static function fill( string $content, bool $direct ): string {
		if ( ! str_contains( $content, '[' . self::SLOT . ' ' ) ) {
			return $content;
		}
		return (string) preg_replace_callback(
			'#\[' . self::SLOT . ' id="([0-9a-f]{32})"\]#',
			static fn( array $m ): string => self::take( $m[1], $direct ),
			$content
		);
	}

	/**
	 * render.php. A block renders in do_blocks, before do_shortcode, so a gate opened and closed
	 * in Shortcode blocks around it hasn't run yet and Context can't see it (decision 34). So
	 * while a content filter's shortcode pass is still to come, the block prints a slot instead,
	 * and the player renders when do_shortcode reaches it: inside the gate, or not at all if the
	 * gate hides its content. Anywhere else it renders now, gated if the post's raw content holds
	 * a gate anywhere (Context::content_gated()).
	 *
	 * @param array<string, mixed> $attributes
	 * @param string               $wrapper    get_block_wrapper_attributes(), read while the block renders
	 */
	public static function render( array $attributes, string $wrapper ): string {
		$args = Origin::bind( self::args( $attributes ), array( 'transcript', 'captions' ), Origin::posts( 'wp:cueflag/player' ) );
		return self::later( static fn( bool $direct ): string => self::shown( $args, $wrapper, $direct ) );
	}

	/** Whether a block rendering now waits for the shortcode pass. */
	private static function waits(): bool {
		$pass = self::$passes ? self::$passes[ count( self::$passes ) - 1 ] : null;
		return $pass && $pass[1] && doing_filter( $pass[0] );
	}

	/**
	 * What $render prints: now, or when the shortcode pass comes, a slot until then.
	 *
	 * @param \Closure $render ( bool $direct ): string; $direct: outside the shortcode pass
	 */
	public static function later( \Closure $render ): string {
		$direct = ! self::waits();
		if ( $direct && 0 === self::$held ) {
			return $render( true );
		}
		try {
			$token = bin2hex( random_bytes( 16 ) );
		} catch ( \Exception ) {
			return $render( true );
		}
		self::$slots[ $token ] = $direct ? static fn( bool $ignored ): string => $render( true ) : $render;
		return '[' . self::SLOT . ' id="' . $token . '"]'; // one line: wpautop and close_unclosed leave it be
	}

	/**
	 * What $inner prints, with a slot for every player in it, wherever it runs: a playlist's blocks. run()
	 * prints them.
	 *
	 * @param \Closure $inner (): string
	 */
	public static function held( \Closure $inner ): string {
		++self::$held;
		try {
			return $inner();
		} finally {
			--self::$held;
		}
	}

	/** held()'s content, its shortcodes run here as the content's own pass would: a gate among the blocks has the players in it, or drops them. */
	public static function run( string $content ): string {
		return self::fill( Stamp::remove( do_shortcode( Shortcodes::close_unclosed( $content ) ) ), true );
	}

	/** The innermost open pass on $hook, by index. */
	private static function find( string $hook ): ?int {
		for ( $i = count( self::$passes ) - 1; $i >= 0; $i-- ) {
			if ( self::$passes[ $i ][0] === $hook ) {
				return $i;
			}
		}
		return null;
	}

	/** [cueflag_block_slot id="…"]: the deferred player, once. */
	public static function slot( $atts ): string {
		return self::take( is_array( $atts ) && is_string( $atts['id'] ?? null ) ? $atts['id'] : '', false );
	}

	/** What waits in the slot, printed, and the slot removed so it can't be used again. */
	private static function take( string $token, bool $direct ): string {
		$render = self::$slots[ $token ] ?? null;
		unset( self::$slots[ $token ] );
		return $render ? $render( $direct ) : '';
	}

	private static function shown( array $args, string $wrapper, bool $direct ): string {
		if ( $direct && Context::content_gated() ) {
			$args['gated'] = true;
		}
		return Playlist::item( $args, static fn( array $a ): string => self::wrap( self::player( $a ), $wrapper ) );
	}

	private static function player( array $args ): string {
		return self::$render ? (string) ( self::$render )( $args ) : Render::player( $args );
	}

	/** Render escapes every value it prints; the wrapper carries the block's align class. */
	private static function wrap( string $html, string $wrapper ): string {
		return '' === $html ? '' : '<div ' . $wrapper . '>' . $html . '</div>';
	}

	/**
	 * A playback ID or a stream.mux.com URL both go in `playback_id`: the Resolver reads a URL
	 * there. The chapters stay raw rows, which Render::player() normalizes (and decodes) once.
	 * Every value is a plain string that Render::player() validates as it does a shortcode's
	 * (Settings::effective(), Sources::normalize()). There is no `post_id` or `gated` here: a block
	 * attribute is author input, and neither may come from an author.
	 *
	 * @param array<string, mixed> $attributes
	 */
	public static function args( array $attributes ): array {
		$a = static fn( string $key ): string => is_scalar( $attributes[ $key ] ?? null ) ? (string) $attributes[ $key ] : '';
		return array(
			'playback_id'      => $a( 'playbackId' ),
			'poster'           => $a( 'poster' ),
			'title'            => $a( 'title' ), // the custom title, and Mux Data's video title
			'title_display'    => $a( 'titleDisplay' ),
			'chapters'         => Chapters::rows_from_lines( $a( 'chapters' ) ),
			'captions_default' => $a( 'captions' ),
			'back_to_start'    => $a( 'backToStart' ),
			'pause_others'     => $a( 'pauseOthers' ),
			'mux_data'         => $a( 'muxData' ),         // only an "off" counts (Settings::effective)
			'mux_data_cookies' => $a( 'muxDataCookies' ),  // likewise
			'mux_data_consent' => $a( 'muxDataConsent' ),  // only an "on" counts (Settings::effective)
			'id'               => $a( 'playerId' ),        // '' = a default id, which follows render order
			'transcript'       => $a( 'transcript' ),      // a URL, a media ID or "captions"; Render validates it
			'captions'         => $a( 'captionsFile' ),    // the captions file; the block's `captions` is the on-at-start flag above
			'transcript_below' => $a( 'transcriptBelow' ), // '', on or off
			'transcript_load'  => $a( 'transcriptLoad' ),  // '', or one of Settings::TRANSCRIPT_LOADS; else the site's
			'search'           => $a( 'search' ),          // '', on or off
			'completion'       => $a( 'completion' ),      // '', on or off: read by the FluentCommunity integration; Render ignores it
			'resume'           => $a( 'resume' ),           // '', on or off: Settings::effective
			'sticky'           => $a( 'sticky' ),          // '', on or off: Settings::effective
			'completion_mode'  => $a( 'completionMode' ),  // '', playhead or seconds: read by the FluentCommunity integration; Render ignores it
			'completion_threshold' => $a( 'completionThreshold' ), // '' or 1-100, likewise
			// '' or on; Resolver reads it, and it can only turn on. A hand-typed true is "on"; false is none.
			'signed'           => true === ( $attributes['signed'] ?? null ) ? 'on' : $a( 'signed' ),
			'mode'             => $a( 'mode' ),            // '' (on demand) or live
			'autoplay'         => $a( 'autoplay' ),        // '' or on: starts by itself, muted
			'loop'             => $a( 'loop' ),            // '' or on
			'fields'           => self::fields( $attributes['fields'] ?? null ), // custom fields to read instead
		);
	}

	/** The block's `fields`, by argument; Fields::clean() drops what isn't a source. */
	private static function fields( mixed $fields ): array {
		$out = array();
		foreach ( is_array( $fields ) ? $fields : array() as $attribute => $source ) {
			if ( isset( self::FIELD_ATTRIBUTES[ $attribute ] ) ) {
				$out[ self::FIELD_ATTRIBUTES[ $attribute ] ] = $source;
			}
		}
		return Fields::clean( $out );
	}
}
