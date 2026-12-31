<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

final class Render {
	/** @var array<string, true> Wrapper ids issued in this request, the authors' included. */
	private static array $ids = array();

	/** Players rendered in this request; numbers the internal uids. */
	private static int $count = 0;

	/** Random per request, so separately rendered fragments (REST, FC) can't share internal ids. */
	private static ?string $salt = null;

	/** Test hook: forget ids handed out in this request. */
	public static function reset(): void {
		self::$ids   = array();
		self::$count = 0;
		self::$salt  = null;
	}

	/** WordPress's route that renders one block from its request, for the editor (Rest::serving()). */
	public const BLOCK_RENDERER = '#^/wp/v2/block-renderer(?:/|$)#i';

	/**
	 * The speeds <video-player>'s menu offers (its `default-playback-rates`), 3x added by the owner
	 * (2026-12-02). Progress\Policy::MAX_RATE must equal the fastest.
	 */
	public const RATES = '0.5 0.75 1 1.25 1.5 1.75 2 3';
	/** YouTube and Vimeo play no faster than 2. */
	private const EMBED_RATES = '0.5 0.75 1 1.25 1.5 1.75 2';

	/**
	 * The public entry point: block, shortcode, the Presto shim and other plugins all call this,
	 * directly or through cueflag_player(). The contract below is stable for 0.x (manual.md,
	 * "Developer API").
	 *
	 * @param array{
	 *   playback_id?: string, src?: string, poster?: string, title?: string, title_display?: string,
	 *   id?: string, chapters?: array<int, array{time?: string|int|float, title?: string}>,
	 *   captions_default?: bool|int|string, back_to_start?: bool|int|string,
	 *   pause_others?: bool|int|string, mux_data?: bool|int|string, mux_data_cookies?: bool|int|string,
	 *   transcript?: string|int, captions?: string|int, search?: bool|int|string,
	 *   transcript_below?: bool|int|string, transcript_load?: string,
	 *   transcript_collapsed?: bool|int|string, post_id?: int|string, gated?: bool, scope?: string,
	 *   signed?: bool|int|string, fields?: array<string, string>, fields_trusted?: bool
	 * } $args
	 *   - `playback_id`: a Mux playback ID; or, there or in `src`, a stream.mux.com URL (its ID is
	 *     used) or the https address of a video that isn't on Mux: a Bunny Stream link, an .mp4, .m4v,
	 *     .mov or .webm file, or an .m3u8 stream (VideoSource). Those have no tokens, Mux Data or Mux
	 *     title (`signed` and the `mux_data` flags are ignored, and a title display of mux shows the
	 *     player's own title, if it has one), and their captions file is in the captions menu too.
	 *   - `poster`: an image URL; '' = the Mux (or Bunny) thumbnail. `title`: the custom title, and Mux
	 *     Data's video title whatever `title_display` is. `title_display`: hide|mux|custom; '' or
	 *     anything else = the site setting. custom with an empty `title` falls back to mux.
	 *   - `id`: the wrapper's id, reduced to [a-z0-9-] and lowercased ("Intro" becomes "intro":
	 *     link to #intro). It isn't made unique: two players given the same id are the author's
	 *     to fix. Without one the wrapper gets "cueflag-<first 8 of the playback ID>", then -2,
	 *     -3…, issued in render order, which isn't always page order (the_content renders blocks
	 *     before shortcodes): an author who needs a stable anchor sets `id`.
	 *   - `chapters`: raw rows, each array{time, title}. `time` is "0:00", "62:41", "1:02:41" or
	 *     seconds (int, float or numeric string). `title` may hold HTML entities, decoded once;
	 *     tags are stripped. Rows without a usable time or title are dropped; the first chapter
	 *     at a given time wins; they are sorted by time. With none, the chapters of the
	 *     `transcript` file, if it has any (design §2.6). The wrapper's data-cueflag-chapters
	 *     says which: explicit, transcript or none.
	 *   - The flags (`captions_default`, `back_to_start`, `pause_others`, `mux_data`,
	 *     `mux_data_cookies`, `search`, `transcript_below`): '' or absent = the site setting;
	 *     otherwise a bool, an int (0 = off), or on/off, yes/no, 1/0, true/false (any case).
	 *     Anything else is ignored, except on `mux_data` and `mux_data_cookies`, which can only
	 *     tighten: an "on" there is ignored when the site has it off, and an unrecognised value
	 *     means off. The cueflag_mux_data_enabled filter runs after that (for a consent tool) and
	 *     decides `mux_data` only: it can turn reporting on where the settings left it off. It
	 *     never changes `mux_data_cookies`.
	 *   - `transcript`: an https URL to a .json (cue points) or .vtt file, a media library ID, or
	 *     "captions". It is what search searches, and what the transcript under the player shows.
	 *     A source that isn't one of those is ignored (editors get a note).
	 *   - `captions`: a captions file (a VTT URL or media ID), tried before the video's own
	 *     captions for search and a captions transcript. Not the captions-on flag: that is
	 *     `captions_default` (the shortcode's `captions="on|off"`).
	 *   - `search`: the Search button. `transcript_below`: a collapsed transcript under the
	 *     player (decision 47): the `transcript`, else the video's own captions when its media
	 *     has a caption provider and the captions cache doesn't already know it has none.
	 *   - `transcript_load`: open|visible|eager, as Render::transcript()'s `load`; '' or anything
	 *     else = the site setting. A captions transcript (no file) is eager only once the
	 *     captions cache holds its cues, and visible until then: render never fetches captions.
	 *     `transcript_collapsed`: its `collapsed` (eager only).
	 *   - `post_id`, `gated`, `scope`: PHP callers only (never from shortcode attributes): the
	 *     post this player belongs to (else the current post), whether a gate the shortcode stack
	 *     can't see encloses it, and the scope an integration owns ("<name>:<id>", e.g.
	 *     acme_session:3; else the cueflag_render_scope filter's, else none). All go into the
	 *     player's reference (Access); a scoped one needs that integration's cueflag_can_view yes.
	 *   - `fields`: where values come from instead: argument => a custom field's name on the post
	 *     this player belongs to, or "post:title" and the like (Fields). For `playback_id`, `title`,
	 *     `poster`, `transcript`, `chapters`, `captions` and `signed`. The value given above stands
	 *     when the field is empty; with no video from either, the result is '' (a note for editors).
	 *   - `fields_trusted`: true when PHP code, not an author, chose `fields` (a theme's template file).
	 *     Without it they are read with the rights of whoever wrote the content being rendered (Origin),
	 *     and outside any content nothing is.
	 *   - `signed`: a Mux playback ID with a signed policy. true, or on/yes/1/true (any case), or
	 *     any word that isn't clearly off (fails closed); '' or absent = unsigned. cueflag_resolve_media
	 *     may sign, never unsign; an ID Mux says is public is never signed (Resolver). A signed player
	 *     plays wherever an unsigned one would (cueflag_can_view starts at true for it, for
	 *     `render` and `playback`; an integration may refuse), and needs the signing key
	 *     (Mux\Signer). Its markup has no stream URL; its tokens are in the
	 *     controller's JSON config only (and the thumbnail's in the placeholder poster's CSS URL);
	 *     the page is never page-cached (DONOTCACHEPAGE). `mode` "live" prints the live player and skin: no chapters, search, transcript or back to start.
	 * @return string Final HTML, already escaped: print it as is. Don't pass it through wpautop
	 *                or kses, which would add <p> tags or strip the player's custom elements and
	 *                JSON config. It is:
	 *                - '' inside wp_head (SEO plugins run shortcodes there for descriptions);
	 *                - for media that doesn't resolve, an error naming the problem for users who
	 *                  can edit_posts, and a "This video is unavailable." box for visitors ('' in
	 *                  a feed);
	 *                - for a viewer cueflag_can_view refuses, a "This video isn’t available to
	 *                  you." box (cueflag_denied_message) over the author's poster when it isn't
	 *                  a Mux image, and no reference or token ('' in a feed). For signed media,
	 *                  never page-cached. Every player rendered for the block renderer REST route
	 *                  (/wp/v2/block-renderer/…) gets this box too, whoever asks;
	 *                - in a feed, the poster linked to the post (for signed media, only an author's
	 *                  poster that isn't a Mux image), or a "Watch the video" link: never a token;
	 *                - for signed media the viewer is allowed but no token can be made (no signing
	 *                  key, signing failed, or a cueflag_signer or cueflag_token_ttl callback
	 *                  threw), the "unavailable" box and, for editors, a note: never the unsigned
	 *                  URL;
	 *                - when the plugin's built files are missing, the "unavailable" box for
	 *                  visitors and, for editors, an error saying to reinstall from the release zip;
	 *                - otherwise the player, then the transcript under it. Users who can edit the
	 *                  post get a note before it for a bad transcript source, or a reference
	 *                  that can't be sealed: then there's no search, and no transcript unless it
	 *                  loads eager (one note: with search off, the transcript's own). A signed
	 *                  player whose reference can't be sealed still plays its embedded tokens
	 *                  until they expire, and editors get a note that it can't refresh them.
	 */
	public static function player( array $args ): string {
		// SEO plugins run do_shortcode() over the content inside wp_head to build descriptions.
		// Printing nothing there keeps player text out of them and the id counter untouched.
		if ( doing_action( 'wp_head' ) ) {
			return '';
		}

		$post_id = Context::post_id( $args );
		$gated   = Context::gated( $args );
		$scope   = Context::scope( $args );
		$viewer  = get_current_user_id();
		// Every render, the ones that print only a note, a box or nothing included: a gated render,
		// or any render to a logged-in viewer, keeps the page out of page caches.
		Access::guard( new Resource( $post_id, '', '', '', $gated, false, $scope ), $viewer );

		$by    = self::signed_by( $args );
		$args  = Fields::fill( $args, $post_id ); // before cueflag_resolve_media, whose callbacks fill what is still empty
		$live  = 'live' === self::mode( $args['mode'] ?? '' );
		$media = Resolver::resolve( $args );
		if ( ! $media && empty( $args['src'] ) && Fields::left_empty( $args, 'playback_id' ) ) {
			// A template on a post with no video: nothing for visitors, not "unavailable".
			return is_feed() ? '' : self::note( __( 'Cueflag: this post has no video in the player’s custom field (or the field can’t be read here), and the player has no default one. Visitors see nothing here.', 'cueflag' ), $post_id );
		}
		if ( ! $media ) {
			if ( is_feed() ) {
				return '';
			}
			if ( current_user_can( 'edit_posts' ) ) {
				return Html::inert( '<p class="cueflag-error">' . esc_html( self::no_media_message( $args ) ) . '</p>' );
			}
			return self::unavailable();
		}

		// YouTube or Vimeo: whether with its own controls and nothing of Cueflag's over them.
		$framed = Embed::own_controls( $media );
		if ( $media->is_embed() ) {
			$live  = false; // the service's own player says it's live; Cueflag can't
			$known = Embed::known( $media->key(), $media->src );
			$media = $media->pictured( Settings::get()['embed_thumbnails'] ? ( '' !== $media->thumbnail ? $media->thumbnail : ( $known['thumbnail'] ?? '' ) ) : '' );
			$media = '' !== $media->title ? $media : $media->titled( $known['title'] ?? '' ); // the player's name, shown or not
			if ( Embed::pending( $media ) ) {
				self::no_store(); // its title, picture and controls aren't known yet: not for a page cache to keep
			}
		}
		if ( $media->pending ) {
			// Unsigned only because Mux hasn't been asked yet: not for a page cache to keep (its
			// reference would carry s = 0 and a public src after the cache learns better).
			self::no_store();
		}
		// Whatever follows (a refusal, a missing signer), editors hear a DRM ID isn't supported.
		$drm_note = $media->drm ? self::note( __( 'Cueflag: DRM playback IDs aren’t supported. This one is treated as signed, and may not play.', 'cueflag' ), $post_id ) : '';

		$transcript = Sources::normalize( $media->transcript );
		$bad_source = null === $transcript;
		$transcript = $transcript ?? '';
		$resource   = new Resource( $post_id, $media->key(), $transcript, self::captions_file( $media->captions ), $gated, $media->signed, $scope, $live );
		$traced     = Access::source_allows( $resource, $by, Access::may_be_signed( $media ) );
		if ( self::block_renderer()
			|| ! $traced
			|| ! Access::can_view( $resource, $viewer, 'render' )
			// Signed: this render prints playback tokens, so it is the token route's question too.
			|| ( $resource->signed && ! Access::can_view( $resource, $viewer, 'playback' ) ) ) {
			if ( is_feed() ) {
				return '';
			}
			if ( $resource->signed ) {
				// The next visitor may be entitled: a cached refusal must not be served to them.
				self::no_store();
			}
			// Mints nothing. The post's author may be able to do something about their role; nobody here
			// about a callback's answer, or WordPress's.
			return $drm_note . self::role_note( $resource ) . ( $traced ? '' : self::source_note( $resource ) ) . self::denied( $resource, $viewer, $media );
		}

		if ( is_feed() ) {
			return Html::inert( self::feed( $media ) );
		}

		if ( ! Assets::built() ) {
			if ( current_user_can( 'edit_posts' ) ) {
				return Html::inert( '<p class="cueflag-error">' . esc_html( Assets::missing_build_message() ) . '</p>' );
			}
			return self::unavailable(); // Not there either, which leaves the box plain text.
		}

		$tokens = null;
		if ( $resource->signed ) {
			self::no_store(); // personal, short-lived tokens go in this page (plan Q4)
			$tokens = Tokens::issue( $resource, $viewer );
			if ( null === $tokens ) {
				// Never the unsigned URL, nor a Mux image without a token (R2). A signer or TTL
				// callback that threw was logged: editors are pointed at the log, not the key.
				return $drm_note . self::note(
					! $media->is_mux()
						? __( 'Cueflag: this Bunny video is in your private library, but its links can’t be signed. Check the token authentication key (Settings → Cueflag → Other sources), and the PHP error log.', 'cueflag' )
						: ( null === Tokens::signer() && ! Tokens::failed()
							? __( 'Cueflag: signed playback isn’t set up: add the signing key (Settings → Cueflag → Mux and uploads).', 'cueflag' )
							: __( 'Cueflag: playback tokens couldn’t be made for this signed video: check its playback ID, and the PHP error log.', 'cueflag' ) ),
					$post_id
				) . self::unavailable();
			}
		}

		$notes    = $drm_note . ( $bad_source ? self::note( self::bad_source_message(), $post_id ) : '' );
		$settings = Settings::effective( $args );
		if ( $live ) { // a live stream has no timeline to search, chapter, resume or go back on
			$settings['search']           = false;
			$settings['transcript_below'] = false;
			$settings['back_to_start']    = false;
		}
		if ( $framed ) { // nothing over the service's player, nor a click after its end that would start it again
			foreach ( array( 'search', 'sticky', 'back_to_start', 'remember', 'captions_default' ) as $off ) {
				$settings[ $off ] = false;
			}
		}
		if ( ! $media->is_mux() && '' === $resource->captions && in_array( $resource->transcript, array( '', 'captions' ), true ) && null === Captions::offer_state( $resource->media, $resource->signed ) ) {
			$settings['search'] = false; // a file or stream with no words to search, and no provider to find any
		}
		[ $chapters, $chapters_from ] = $live ? array( array(), 'none' ) : self::chapters_for( $args, $resource, $viewer, $notes );
		$wrapper  = self::wrapper_id( $args['id'] ?? null, $media );
		$uid      = self::internal_uid();

		Assets::enqueue();

		[ $below, $below_load ] = self::below_source( $resource, $settings, $args['transcript_collapsed'] ?? '' );
		// Resume (plan Q7, never live): every viewer keeps progress in the browser; a member's is
		// also saved on the server when the table is ready, the video is one Store keeps and their
		// watch history is on.
		$resume   = ! $live && $settings['resume'];
		$history  = ! $live && Progress\History::on( $viewer );
		$storable = $history && Progress\Schema::ready() && '' !== Progress\Store::media_key( $resource->media );
		/**
		 * Whether this member's player must record the seconds watched on the server even though
		 * resume is off for it: an integration that completes something from them (FluentCommunity's
		 * seconds mode, for the lesson's required video). Asked only when resume is off, for a
		 * member, an on-demand video progress is kept for, and a ready table. Only true counts. The
		 * player then syncs as with resume on, but never seeks or shows the resume chip.
		 *
		 * @param bool     $required false
		 * @param Resource $resource the player's, as its reference will seal it (scope included)
		 * @param array    $args     the player's arguments
		 */
		$required        = ! $resume && $storable && true === apply_filters( 'cueflag_progress_required', false, $resource, $args );
		$progress        = $resume || $required ? self::progress_local( $viewer, $history ) : null;
		$progress_server = null !== $progress && $storable;
		// Search, a signed player's token refresh and a member's server progress need the player's
		// own reference: the transcript under it mints its own, or, eager, needs none.
		$ref = $settings['search'] || $resource->signed || $progress_server ? Access::mint( $resource ) : null;
		if ( $resource->signed && null === $ref ) { // logged by mint(): the embedded tokens still play
			$notes .= self::note( __( 'Cueflag: this signed video can’t refresh its playback tokens; it plays until they expire. Its transcript or captions source is too long to use, or this server can’t seal references (see the PHP error log).', 'cueflag' ), $post_id );
		}
		if ( $settings['search'] && null === $ref ) { // logged by mint(): the player still plays
			// The transcript's own mint would fail too: drop it here, so editors get one note, not two.
			$drop   = '' !== $below && 'eager' !== $below_load;
			$notes .= self::note(
				$drop
					? __( 'Cueflag: this video’s transcript or captions source is too long to use, or this server can’t seal references (see the PHP error log), so it has no search or transcript.', 'cueflag' )
					: __( 'Cueflag: this video’s transcript or captions source is too long to use, or this server can’t seal references (see the PHP error log), so it has no search.', 'cueflag' ),
				$post_id
			);
			$below = $drop ? '' : $below;
		}

		$config = array(
			'chapters'        => array_map( static fn( $c ) => array( 'startTime' => $c['time'], 'text' => $c['title'] ), $chapters ),
			'captionsDefault' => $settings['captions_default'],
			'backToStart'     => $settings['back_to_start'],
			'pauseOthers'     => $settings['pause_others'],
			// The player's name if a title it shows (the Mux title) turns out empty: the controller
			// then swaps the container's aria-labelledby for this aria-label.
			'label'           => '' !== $media->title ? $media->title : __( 'Video', 'cueflag' ),
		);
		if ( $live ) {
			$config['live'] = true;
		}
		// Per player only: there is no site setting for either, so no video starts by itself unasked.
		// Not YouTube or Vimeo: nothing is asked of them before the viewer plays the video.
		if ( ! $media->is_embed() && true === Settings::override_bool( $args['autoplay'] ?? null ) ) {
			$config['autoplay'] = true; // muted, once in view, and never for a viewer who asks for less motion
		}
		if ( ! $live && true === Settings::override_bool( $args['loop'] ?? null ) ) {
			$config['loop'] = true;
		}
		// The sticky mini player (plan Q9): the config's presence turns it on in the controller, and
		// the wrapper's data-cueflag-sticky is what CSS and an integration (the FluentCommunity
		// portal) can remove to switch it off for one player. The title bar's text, localised here.
		$sticky = (bool) $settings['sticky'];
		if ( $sticky ) {
			$config['sticky'] = array(
				'i18n' => array(
					'back'  => __( 'Back to video', 'cueflag' ),
					'close' => __( 'Close mini player', 'cueflag' ),
				),
			);
		}
		if ( $settings['remember'] && ! $live ) {
			$config['remember'] = true; // the speed and captions this viewer chose, in their browser only
		}
		if ( null !== $tokens ) {
			$config['signed'] = self::signed_config( $media, $tokens, $ref );
		}
		if ( $required && null === $ref ) {
			$progress = null; // tracking alone, with nothing to send it with (logged by mint()): nothing to do
		}
		if ( null !== $progress ) {
			if ( ! $resume ) {
				$progress['resume'] = false; // tracked for an integration only: no seek, no chip
			}
			// Without a reference (none could be sealed: logged by mint()) a member keeps progress
			// locally only, as a visitor does.
			$config['progress'] = $progress_server && null !== $ref
				? array(
					'endpoint' => wp_make_link_relative( rest_url( 'cueflag/v1/progress/' ) ),
					'ref'      => $ref,
					'nonce'    => wp_create_nonce( 'wp_rest' ),
				) + $progress
				: $progress;
		}

		$track = $live ? null : self::captions_track( $media, $resource );
		if ( null !== $track ) {
			$config['captionsTrack'] = $track;
		}

		$media_html = ! $media->is_mux() ? self::media_element( $media, $live, null !== $tokens ) : ( null !== $tokens
			// No src: a src would start a load before the controller assigns the whole source, tokens
			// and the hls.js hook included (plan Q6). The tokens are only in the JSON config.
			? '<mux-video playsinline crossorigin="anonymous" preload="none"' . ( $live ? ' stream-type="live"' : '' ) . ' data-cueflag-signed></mux-video>'
			: sprintf(
				// Nothing up front: the first player in the page switches itself to "metadata" in the
				// browser (design §13 R10). PHP can't tell which that is: the_content renders blocks
				// before shortcodes, so render order isn't page order.
				'<mux-video src="%s" playsinline crossorigin="anonymous" preload="none"%s></mux-video>',
				esc_url( $media->src ),
				$live ? ' stream-type="live"' : ''
			) );
		/**
		 * Whether this player reports to Mux Data, after the settings and any per-player override.
		 * Meant for a consent tool: it can turn Mux Data off server-side, and, unlike a per-player
		 * override, it can also turn it on where the settings have it off. It doesn't change
		 * mux_data_cookies: cookies stay as the settings and overrides left them. Not asked for a
		 * video that isn't on Mux: those are never reported.
		 *
		 * @param bool  $enabled
		 * @param Media $media
		 * @param array $args    the player's arguments
		 */
		if ( $media->is_mux() && apply_filters( 'cueflag_mux_data_enabled', $settings['mux_data'], $media, $args ) ) {
			// Inert: the controller inserts it once the player is near and consent allows (R9, R10).
			// The template carries the consent requirement as well as the config: a config the browser
			// can't parse must not fail open.
			$media_html .= '<template data-cueflag-mux-data' . ( $settings['mux_data_consent'] ? '="consent"' : '' ) . '>'
				. self::mux_data( $media, $settings['mux_data_cookies'], $live ) . '</template>';
			if ( $settings['mux_data_consent'] ) {
				$config['muxDataConsent'] = true;
			}
		}

		// CR-1. hide: no <media-title> at all (content-title="" would also stop the metadata chain,
		// but the element would still take up its slot). mux: the asset's own title. custom: ours,
		// falling back to mux when the player has none.
		$title_mode = $settings['title_display'];
		if ( 'custom' === $title_mode && '' === $media->title ) {
			$title_mode = 'mux';
		}
		if ( 'bunny' === $media->provider && 'mux' === $title_mode && '' === $media->title ) {
			$media = $media->titled( Bunny\Client::known( $media->key() )['title'] ?? '' ); // the library's
			if ( Bunny\Client::pending( $media->key() ) ) {
				self::no_store(); // as for its chapters
			}
		}
		if ( ! $media->is_mux() && 'mux' === $title_mode ) { // no Mux title to show: the player's own, if it has one
			$title_mode = '' !== $media->title ? 'custom' : 'hide';
		}

		$list_mode = $title_mode; // a playlist names the video as its player does

		// Where the search panel goes until the player's markup is inert: its JSON must not pass
		// through Html::inert(). Random per render, so nothing an author writes can name it.
		$search_ref = $settings['search'] ? $ref : null;
		try {
			$slot = null !== $search_ref ? '<!--cueflag:search:' . $uid . ':' . bin2hex( random_bytes( 8 ) ) . '-->' : '';
		} catch ( \Exception ) { // no randomness source: no search rather than a guessable slot
			[ $slot, $search_ref ] = array( '', null );
		}
		$start = '';
		if ( $framed ) { // the title is on the start button, which goes once the service's player is there
			$start      = self::start_button( $media, 'custom' === $title_mode );
			$title_mode = 'hide';
		}
		$skin = Skin::render( $uid, array(
			'media'    => $media_html,
			'start'    => $start,
			'chapters' => self::chapters_menu( $uid, $chapters ),
			'search'   => $slot,
			'title'       => 'hide' === $title_mode ? '' : '<media-title class="media-title" id="' . esc_attr( $uid ) . '_title"></media-title>',
			// The player's accessible name: the visible title when there is one (it tracks the Mux
			// title as it resolves), else the title or "Video", so it isn't just "Media player".
			'player_name' => 'hide' === $title_mode
				? ' aria-label="' . esc_attr( '' !== $media->title ? $media->title : __( 'Video', 'cueflag' ) ) . '"'
				: ' aria-labelledby="' . esc_attr( $uid ) . '_title"',
		), $framed ? 'embed' : ( $live ? 'live' : 'video' ) );

		$player = self::assemble(
			sprintf(
				'<div class="%7$s" id="%1$s" data-cueflag-media="%6$s" data-cueflag-chapters="%2$s"%8$s%10$s%3$s><%9$s%4$s>%5$s',
				esc_attr( $wrapper ),
				esc_attr( $chapters_from ),
				self::accent_style( $settings['accent_color'] ),
				self::player_attrs( $media, $title_mode, $tokens, $live ),
				$skin,
				esc_attr( $media->key() ), // the media key, already public in the src: Phase 3's lesson hooks match players by it
				// Signed: Video.js reflects the tokened URLs into attributes (the stream, poster and
				// storyboard), so session-replay and heatmap tools (rrweb, Hotjar, Clarity) are asked
				// not to record this player. Unsigned markup is unchanged.
				$resource->signed ? 'cueflag rr-block' : 'cueflag',
				$resource->signed ? ' data-hj-suppress data-clarity-mask="true"' : '',
				$live ? 'live-video-player' : 'video-player',
				( $live ? ' data-cueflag-mode="live"' : '' ) . ( $sticky ? ' data-cueflag-sticky' : '' )
			),
			$config,
			$live ? 'live-video-player' : 'video-player',
			$slot,
			null !== $search_ref ? SearchView::render( $uid, $search_ref ) : ''
		);

		// After the wrapper (inside a block's own wrapper), paired with it by id.
		$after = '' === $below ? '' : self::transcript_for(
			array(
				'captions'  => $media->captions,
				'for'       => $wrapper,
				'load'      => $below_load,
				'collapsed' => $args['transcript_collapsed'] ?? '',
			),
			$resource->post_id,
			$resource->gated,
			$viewer,
			$below,
			$resource->media,
			$resource->scope,
			$resource->signed
		);
		$details = VideoDetails::script( $media, $resource, $chapters, $viewer );
		Playlist::playing( $media, $resource, $wrapper, $list_mode );
		return $notes . $player . $after . ( $framed ? self::chapter_list( $wrapper, $chapters ) : '' ) . $details; // the transcript snug under its player
	}

	/** Over the empty frame until the viewer starts a YouTube or Vimeo video that keeps its own controls. */
	private static function start_button( Media $media, bool $titled ): string {
		$title   = $media->title;
		$picture = '' !== $media->poster ? esc_url( $media->poster ) : '';
		$picture = '' !== $picture ? $picture : esc_url( $media->thumbnail );
		return sprintf(
			'<button type="button" class="cueflag-embed-start" aria-label="%s">%s%s<span class="cueflag-embed-play" aria-hidden="true"><svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M8 5v14l11-7z"></path></svg></span></button>',
			/* translators: %s: the video's title */
			esc_attr( '' !== $title ? sprintf( __( 'Play video: %s', 'cueflag' ), $title ) : __( 'Play video', 'cueflag' ) ),
			'' !== $picture ? '<img class="cueflag-embed-picture" src="' . $picture . '" alt="" decoding="async" loading="lazy">' : '',
			$titled && '' !== $title ? '<span class="cueflag-embed-title">' . esc_html( $title ) . '</span>' : ''
		);
	}

	/** The chapters under a player with no menu of Cueflag's to hold them: each plays from its time. */
	private static function chapter_list( string $wrapper, array $chapters ): string {
		if ( ! $chapters ) {
			return '';
		}
		$items = '';
		foreach ( $chapters as $chapter ) {
			$items .= '<li>' . self::time( $chapter['time'], ' <span>' . Html::inert( Html::text( $chapter['title'] ) ) . '</span>', array( 'for' => $wrapper, 'stamp' => 'show' ) ) . '</li>';
		}
		return Html::inert( '<nav class="cueflag-embed-chapters" aria-label="' . esc_attr__( 'Chapters', 'cueflag' ) . '"><ol>' ) . $items . '</ol></nav>';
	}

	/**
	 * What the browser's progress store is keyed by (R5): `account`, an HMAC of the member's ID
	 * ('' for a visitor), separates accounts on a shared browser without putting the user ID in
	 * localStorage keys; `site` separates sites sharing an origin (subdirectory multisite).
	 *
	 * `i18n` is the resume chip's text (plan Q7): "Resumed at %s" takes the time, as "12:34".
	 *
	 * @return array{account: string, site: string, i18n: array{resumed: string, startOver: string}}
	 */
	private static function progress_local( int $viewer, bool $history ): array {
		return array(
			'account' => $viewer > 0 ? substr( hash_hmac( 'sha256', ( $history ? 'progress|' : 'progress-off|' ) . $viewer, wp_salt( 'auth' ) ), 0, 16 ) : '',
			'site'    => substr( md5( home_url( '/' ) ), 0, 8 ),
			'i18n'    => array(
				/* translators: %s: the time the video resumed at, such as 12:34 */
				'resumed'   => __( 'Resumed at %s', 'cueflag' ),
				'startOver' => __( 'Start over', 'cueflag' ),
			),
		);
	}

	/**
	 * The controller's `signed` config: the tokens the page starts with, and, with a reference,
	 * what refreshing them needs. The only place a playback token is printed (the thumbnail's
	 * also rides in the placeholder poster's CSS URL).
	 *
	 * @param array{video: string, thumbnail: string, storyboard: string, exp: int, ttl: int} $tokens Tokens::issue()'s
	 * @param string|null $ref the player's reference, or null when it couldn't be sealed
	 */
	private static function signed_config( Media $media, array $tokens, ?string $ref ): array {
		$signed = array(
			'playbackId' => $media->playback_id,
			'tokens'     => array(
				'video'      => $tokens['video'],
				'thumbnail'  => $tokens['thumbnail'],
				'storyboard' => $tokens['storyboard'],
			),
			'exp'        => $tokens['exp'],
			'ttl'        => $tokens['ttl'],
		);
		if ( ! $media->is_mux() ) {
			$signed['provider'] = $media->provider; // absent: Mux
		}
		if ( null !== $ref ) { // without one there is nothing to refresh with: it plays until exp
			$signed['endpoint'] = wp_make_link_relative( rest_url( 'cueflag/v1/token/' ) );
			$signed['ref']      = $ref;
			if ( is_user_logged_in() ) {
				// Only for members: a visitor's request carrying a stale nonce is refused by WordPress.
				$signed['nonce'] = wp_create_nonce( 'wp_rest' );
			}
		}
		$signed['i18n'] = array(
			'expired' => __( 'Session expired. Reload the page to keep watching.', 'cueflag' ),
			'denied'  => __( 'This video isn’t available to you any more.', 'cueflag' ),
			'login'   => __( 'Log in again to keep watching.', 'cueflag' ),
			'reload'  => __( 'Reload', 'cueflag' ),
		);
		return $signed;
	}

	/**
	 * The wrapper and player around the skin: the markup made inert, the controller's JSON raw
	 * (Html::json(), its own escaping), and the search panel, with its own JSON, put once where
	 * $slot holds its place.
	 *
	 * @param string $open   '<div class="cueflag" …><video-player …>' and the skin, escaped
	 * @param string $tag    'video-player' or 'live-video-player': the element $open opened
	 * @param string $slot   the search placeholder in the skin, or '' for no search
	 * @param string $search SearchView::render()'s HTML, or ''
	 */
	private static function assemble( string $open, array $config, string $tag, string $slot, string $search ): string {
		$head = Html::inert( $open . '<cueflag-controller><script type="application/json">' );
		$at   = '' !== $slot ? strpos( $head, $slot ) : false;
		if ( false !== $at ) {
			$head = substr_replace( $head, $search, $at, strlen( $slot ) );
		}
		return $head . Html::json( $config ) . Html::inert( sprintf(
			'</script></cueflag-controller></%s><noscript><p class="cueflag-noscript">%s</p></noscript></div>',
			$tag,
			esc_html__( 'Enable JavaScript to play this video.', 'cueflag' )
		) );
	}

	/**
	 * <video-player>'s attributes, each with its leading space: poster, custom title, speeds, placeholder,
	 * fallback message. A signed player's placeholder is the thumbnail with its own token, and an
	 * author's Mux image (which has none) is dropped for it.
	 *
	 * @param array{video: string, thumbnail: string}|null $tokens a signed player's tokens; null when unsigned
	 */
	private static function player_attrs( Media $media, string $title_mode, ?array $tokens = null, bool $live = false ): string {
		$attrs  = '';
		$poster = null !== $tokens
			? self::own_poster( $media )
			: esc_url( $media->poster ); // '' for a javascript: or other unsafe URL: no attribute then
		if ( '' === $poster && null !== $tokens && 'bunny' === $media->provider ) {
			$poster = esc_url( Bunny\Signer::url( $media->key(), $tokens['video'], 'thumbnail.jpg' ) ); // its one token opens the thumbnail too
		}
		if ( '' === $poster && '' !== $media->thumbnail ) {
			$poster = esc_url( $media->thumbnail ); // printed: only <mux-video> finds its own
		}
		if ( '' !== $poster ) {
			$attrs .= ' poster="' . $poster . '"';
		}
		if ( 'custom' === $title_mode ) {
			$attrs .= ' content-title="' . esc_attr( $media->title ) . '"';
		}
		if ( ! $live ) { // a live player has no speed menu
			$attrs .= ' default-playback-rates="' . esc_attr( $media->is_embed() ? self::EMBED_RATES : self::RATES ) . '"';
		}
		// The placeholder CSS shows until the elements upgrade (or if they never do). esc_url()
		// leaves no quote, backslash or newline, so the url("") can't be broken out of.
		$thumbnail = 'https://image.mux.com/' . $media->playback_id . '/thumbnail.webp'; // what <mux-video> fetches
		if ( null !== $tokens ) {
			$thumbnail .= '?token=' . $tokens['thumbnail']; // Mux reads only the token: options are its claims
		}
		$placeholder = '' !== $poster ? $poster : ( $media->is_mux() ? esc_url( $thumbnail ) : '' );
		if ( '' !== $placeholder ) {
			$attrs .= ' style="' . esc_attr( '--cueflag-poster:url("' . $placeholder . '")' ) . '"';
		}
		// Shown over the poster by CSS if the player still hasn't upgraded after a while: a browser
		// too old for it (Safari before 16.4), a module that failed to load, or a very slow one.
		return $attrs . ' data-cueflag-fallback="' . esc_attr( __( 'This video is still loading, or this browser can’t play it. Try reloading the page, or use an up-to-date browser.', 'cueflag' ) ) . '"';
	}

	/**
	 * A signed render (the player, or the refusal in its place): out of page caches (DONOTCACHEPAGE),
	 * and, since CDNs and reverse proxies ignore that constant, no-store headers on the response too,
	 * while they can still be sent. In a REST response (a FluentCommunity lesson body comes that
	 * way), the REST server sends them, for visitors too; not in a feed (a signed feed item holds
	 * no token).
	 */
	private static function no_store(): void {
		Access::no_page_cache();
		$rest = function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request();
		if ( $rest ) {
			// The REST server sends no-cache headers after the callback, but for logged-in users
			// only: a visitor's tokens (a free preview lesson) would go out without Cache-Control.
			if ( false === has_filter( 'rest_send_nocache_headers', '__return_true' ) ) {
				add_filter( 'rest_send_nocache_headers', '__return_true' );
			}
			return;
		}
		if ( ! headers_sent() && ! is_feed() ) {
			nocache_headers();
		}
	}

	/**
	 * Whether this render is for WordPress's block renderer route (/wp/v2/block-renderer/<block>,
	 * ServerSideRender's), or a request it dispatched. Every player and transcript renders there
	 * as refused and mints nothing, neither tokens nor a reference: the route lets anyone with
	 * edit_posts render any block with any attributes, with no post, so it would sign any
	 * playback ID in the Mux environment for them (review I2). Not only signed media: an ID the
	 * Mux cache hasn't seen yet renders unsigned (pending), and its reference would be honoured
	 * as signed once the lookup says so. Cueflag's editor never uses the route: it draws its own
	 * preview.
	 */
	private static function block_renderer(): bool {
		return Rest::serving( self::BLOCK_RENDERER );
	}

	/** The wrapper's style attribute (with its leading space) for a site accent, or '' for the skin's own. */
	public static function accent_style( string $accent ): string {
		if ( '' === $accent ) {
			return '';
		}
		return sprintf( ' style="--cueflag-accent:%s;--cueflag-accent-text:%s"', esc_attr( $accent ), esc_attr( Color::text_for( $accent ) ) );
	}

	/**
	 * The transcript under the player (decision 47), and how it loads; '' for none. The file, else
	 * captions: when a provider looks up the video's own and the cache doesn't already know there
	 * are none, or when a captions file is set on the player. Only the cache is read: render never
	 * fetches to decide. A captions transcript loads eager only once the cache holds the video's
	 * own cues, so a cold cache never makes render fetch the video's captions; with no provider or
	 * none to be had, a captions file never loads eager either. Until then it loads as it would
	 * look eager: open (collapsed), or visible when `collapsed` says no (it starts expanded).
	 *
	 * @param mixed $collapsed the player's `transcript_collapsed`
	 * @return array{0: string, 1: string} [ a Sources descriptor or '', open|visible|eager ]
	 */
	private static function below_source( Resource $resource, array $settings, mixed $collapsed ): array {
		$load = $settings['transcript_load'];
		if ( ! $settings['transcript_below'] ) {
			return array( '', $load );
		}
		if ( '' !== $resource->transcript ) {
			return array( $resource->transcript, $load );
		}
		$state = Captions::offer_state( $resource->media, $resource->signed ); // null: no provider
		if ( null === $state || 'none' === $state ) {
			if ( '' === $resource->captions ) {
				return array( '', $load );
			}
			// A captions file set on the player: offered anyway, but never read to render.
			if ( 'eager' === $load ) {
				$load = false === self::flag( $collapsed ) ? 'visible' : 'open';
			}
			return array( 'captions', $load );
		}
		if ( 'eager' === $load && 'cues' !== $state ) {
			$load = false === self::flag( $collapsed ) ? 'visible' : 'open';
		}
		return array( 'captions', $load );
	}

	/** A captions file's descriptor: '' for none, for a source that isn't one, and for "captions", which names no file. */
	private static function captions_file( mixed $raw ): string {
		$captions = Sources::normalize( $raw );
		return null === $captions || 'captions' === $captions ? '' : $captions;
	}

	/** Sources failures that stay the same for every viewer until someone changes the source. */
	private const LASTING_FAILURES = array(
		'bad_source', 'not_found', 'private', 'too_large', 'unreadable', 'encoded', 'not_https', 'bad_url', 'not_public', // Sources, Fetch
		'bad_id', 'no_cues', 'playlist_host', // Captions\MuxHls
		'no_signer', // Captions: a signed video and no signing key, until one is added
	);

	/**
	 * Whether a failed Sources::document() may pass on its own soon: busy, a timeout or other
	 * transport error, a 5xx, a 408 or 429, or anything not known to last (failing closed: a
	 * provider's exception, missing segments or a bad result included). A provider's "step:"
	 * prefix ("master:http_404") is read past. Then
	 * the page mustn't be page-cached, or it would keep the gap for days. A lasting answer (a
	 * missing, private, unreadable or oversized file, a 3xx or other 4xx, no captions, or a signed
	 * video with no signing key) is the same for every viewer until someone changes the source or
	 * the site's setup, and Sources and Captions remember it (Captions rechecks the key on every
	 * call): the page stays cacheable.
	 * guard() keeps gated and member renders out of page caches either way.
	 */
	private static function passing_failure( array $result ): bool {
		$status = $result['status'] ?? '';
		if ( 'none' === $status ) {
			return false;
		}
		if ( 'error' !== $status ) {
			return true; // busy, or anything else
		}
		$code = is_string( $result['error'] ?? null ) ? $result['error'] : '';
		$code = (string) preg_replace( '/^[a-z_]+:/', '', $code ); // "master:http_404" is a 404
		if ( preg_match( '/^http_([0-9]{3})$/D', $code, $m ) ) {
			$http = (int) $m[1];
			return $http >= 500 || 408 === $http || 429 === $http;
		}
		return ! in_array( $code, self::LASTING_FAILURES, true );
	}

	/**
	 * Explicit chapters, else the transcript file's (design §2.6), else those set at Bunny, and which
	 * they were. The file
	 * is read through Sources (cached; cold, the first render waits for the fetch), and only
	 * when the transcript purpose allows it too: its chapter titles go in the page.
	 *
	 * @param string $notes editors' notes so far; a failed read adds its WP_DEBUG comment
	 * @return array{0: list<array{time: float, title: string}>, 1: 'explicit'|'transcript'|'bunny'|'none'}
	 */
	private static function chapters_for( array $args, Resource $resource, int $viewer, string &$notes ): array {
		$found = self::own_chapters( $args, $resource, $viewer, $notes );
		if ( ! $found[0] && str_starts_with( $resource->media, 'bunny:' ) ) {
			if ( Bunny\Client::pending( $resource->media ) ) {
				self::no_store(); // asked for in the background: a cached page would go without for days
			}
			$chapters = Chapters::normalize( Bunny\Client::known( $resource->media )['chapters'] ?? array() );
			return $chapters ? array( $chapters, 'bunny' ) : $found;
		}
		return $found;
	}

	/** chapters_for()'s explicit ones, else the transcript file's. */
	private static function own_chapters( array $args, Resource $resource, int $viewer, string &$notes ): array {
		$explicit = Chapters::normalize( is_array( $args['chapters'] ?? null ) ? $args['chapters'] : array() );
		if ( $explicit ) {
			return array( $explicit, 'explicit' );
		}
		if ( ! str_starts_with( $resource->transcript, 'a:' ) && ! str_starts_with( $resource->transcript, 'u:' ) ) {
			return array( array(), 'none' ); // none, or "captions", which has no chapters
		}
		if ( ! Access::can_view( $resource, $viewer, 'transcript' ) ) {
			return array( array(), 'none' );
		}
		$result = Sources::document( $resource->transcript, $resource->media, $resource->captions, $resource->owner(), $resource->signed );
		if ( 'ok' !== $result['status'] ) {
			if ( self::passing_failure( $result ) ) {
				Access::no_page_cache(); // busy or failing now: a cached page would keep the gap for days
			}
			$notes .= Html::inert( Sources::debug( $resource->transcript, (string) ( $result['error'] ?? $result['status'] ), null, $resource->post_id ) );
			return array( array(), 'none' );
		}
		$chapters = Chapters::normalize( $result['doc']->chapters );
		return array( $chapters, $chapters ? 'transcript' : 'none' );
	}

	/**
	 * In place of a player cueflag_can_view refuses: the poster-sized box, with the author's own
	 * poster when there is one that isn't a Mux image, and nothing minted (design §7; plan Q5). A
	 * Mux thumbnail of signed media would need a token, and a refused viewer gets none.
	 */
	private static function denied( Resource $resource, int $viewer, Media $media ): string {
		/**
		 * What a viewer sees in place of a video cueflag_can_view refused them. Plain text: it is
		 * escaped.
		 *
		 * @param string   $message  "This video isn’t available to you."
		 * @param Resource $resource as resolved at render
		 * @param int      $user_id  0 for a visitor
		 */
		$default = __( 'This video isn’t available to you.', 'cueflag' );
		$message = apply_filters( 'cueflag_denied_message', $default, $resource, $viewer );
		$poster = self::own_poster( $media );
		wp_enqueue_style( 'cueflag' ); // Only the style: the box is plain HTML.
		return Html::inert( sprintf(
			'<div class="cueflag cueflag-unavailable" role="note"%s>%s</div>',
			'' !== $poster ? ' style="' . esc_attr( '--cueflag-poster:url("' . $poster . '")' ) . '"' : '',
			esc_html( is_scalar( $message ) && '' !== (string) $message ? (string) $message : $default )
		) );
	}

	/** For editors: what is wrong with a player whose video can't be read. */
	private static function no_media_message( array $args ): string {
		foreach ( array( 'playback_id', 'src' ) as $key ) {
			if ( is_string( $args[ $key ] ?? null ) && VideoSource::is_bunny_embed( trim( $args[ $key ] ) ) ) {
				return __( 'Cueflag: this Bunny link doesn’t name its pull zone. Add the zone under Settings → Cueflag → Other sources, or paste the video’s HLS playlist URL instead.', 'cueflag' );
			}
		}
		return __( 'Cueflag: no valid video. Use a Mux playback ID, a stream.mux.com URL, a Bunny Stream, YouTube, or Vimeo link, or an https link to an .mp4, .m4v, .mov, .webm, or .m3u8 file.', 'cueflag' );
	}

	/**
	 * The media element of a video that isn't on Mux. HLS from another host needs CORS whatever we
	 * print, so its element asks for it; a file doesn't, and with `crossorigin` one from a host that
	 * sends no CORS headers wouldn't play at all. The data attributes tell lazy-loading plugins to
	 * leave the <video> alone. A signed one has no src, as a signed <mux-video> has none: the
	 * controller gives it its source from the config.
	 */
	private static function media_element( Media $media, bool $live, bool $signed = false ): string {
		if ( $media->is_embed() ) {
			// Nothing is asked of the service until the viewer plays it (preload="none"). YouTube refuses
			// to play for a page that doesn't say who it is, whatever the site's own referrer policy.
			return sprintf( '<%1$s-video src="%2$s" playsinline preload="none" referrerpolicy="strict-origin-when-cross-origin"></%1$s-video>', $media->provider, esc_url( $media->src ) );
		}
		if ( $signed ) {
			return '<hlsjs-video playsinline crossorigin="anonymous" preload="none"' . ( $live ? ' stream-type="live"' : '' ) . ' data-cueflag-signed></hlsjs-video>';
		}
		return $media->hls
			? sprintf( '<hlsjs-video src="%s" playsinline crossorigin="anonymous" preload="none"%s></hlsjs-video>', esc_url( $media->src ), $live ? ' stream-type="live"' : '' )
			: sprintf( '<video src="%s" playsinline preload="none" data-no-lazy="1" data-skip-lazy="1"></video>', esc_url( $media->src ) );
	}

	/**
	 * The controller's `captionsTrack`: where it gets the cues to put in the captions menu, for a
	 * video whose stream doesn't bring its own: the captions file set on the player, else the ones a
	 * provider finds (Bunny's). Null on Mux, whose stream has them, and when there are none. Its
	 * reference is its own, naming no transcript, so the cues route answers with captions and not
	 * with the transcript's paragraphs. Asked for only once the video plays.
	 *
	 * @return array{endpoint: string, ref: string, label: string, own: bool, nonce?: string}|null
	 */
	private static function captions_track( Media $media, Resource $r ): ?array {
		// YouTube and Vimeo draw their own, and take no others.
		if ( $media->is_mux() || $media->is_embed() || ( '' === $r->captions && in_array( Captions::offer_state( $r->media, $r->signed ), array( null, 'none' ), true ) ) ) {
			return null;
		}
		$ref = Access::mint( new Resource( $r->post_id, $r->media, '', $r->captions, $r->gated, $r->signed, $r->scope ) );
		if ( null === $ref ) {
			return null; // logged by mint()
		}
		$track = array(
			'endpoint' => wp_make_link_relative( rest_url( 'cueflag/v1/cues/' ) ),
			'ref'      => $ref,
			'label'    => __( 'Captions', 'cueflag' ), // when the cues don't say their language
			'own'      => '' !== $r->captions, // the author's file; else only if the stream turns out to have none
		);
		if ( is_user_logged_in() ) { // only for members: a visitor's stale nonce would be refused
			$track['nonce'] = wp_create_nonce( 'wp_rest' );
		}
		return $track;
	}

	/** The "This video is unavailable." box visitors get when a player can't be shown. */
	private static function unavailable(): string {
		wp_enqueue_style( 'cueflag' ); // Only the style: the box is plain HTML.
		return Html::inert( '<div class="cueflag cueflag-unavailable" role="note">' . esc_html__( 'This video is unavailable.', 'cueflag' ) . '</div>' );
	}

	/**
	 * The author's poster, escaped, unless it is unsafe ('') or on a Mux host, or the private Bunny
	 * library's: an image there needs a token it can't carry, and is never shown without one (R2).
	 */
	private static function own_poster( Media $media ): string {
		$poster = '' !== $media->poster ? esc_url( $media->poster ) : '';
		if ( '' === $poster ) {
			return '';
		}
		$host = rtrim( strtolower( (string) wp_parse_url( $poster, PHP_URL_HOST ) ), '.' ); // "image.mux.com." too
		if ( 'bunny' === $media->provider && strstr( $media->playback_id, '/', true ) . '.b-cdn.net' === $host ) {
			return '';
		}
		return 'mux.com' === $host || str_ends_with( $host, '.mux.com' ) ? '' : $poster;
	}

	private static function bad_source_message(): string {
		return __( 'Cueflag: a transcript is an https URL to a .json or .vtt file, a media library ID, or “captions”.', 'cueflag' );
	}

	/**
	 * A transcript: `[cueflag_transcript]`, and from Task 11 the one under each player. Stable for
	 * 0.x like player().
	 *
	 * @param array{
	 *   src?: string|int, captions?: string|int, playback_id?: string, post_id?: int|string,
	 *   for?: string, load?: string, collapsed?: bool|int|string, heading?: string, id?: string,
	 *   gated?: bool, scope?: string, signed?: bool|int|string, fields?: array<string, string>
	 * } $args
	 *   - `fields`: as player()'s, for `playback_id`, `transcript` (this one's `src`), `captions` and
	 *     `signed`. With no transcript from either, the result is ''.
	 *   - `src`: the transcript: an https URL to a .json (cue points) or .vtt file, a media library
	 *     ID, or "captions" (the video's own captions, which needs `playback_id`).
	 *   - `captions`: a captions file (VTT URL or media ID), tried before the video's provider when
	 *     `src` is "captions". `playback_id`: the video, for "captions".
	 *   - `post_id`, `gated`, `scope`: PHP callers only (never from shortcode attributes): the
	 *     post this transcript belongs to, whether a gate the shortcode stack can't see encloses
	 *     it, and the scope an integration owns (as Render::player()'s).
	 *   - `signed`: the transcript of a signed video, as Render::player()'s `signed` (it can only
	 *     turn on). Signed too when `playback_id` resolves to a signed video (cueflag_resolve_media).
	 *     A signed transcript gets the same cueflag_can_view answer as its video (R2: refuse one,
	 *     refuse both), and its page is never page-cached, allowed or not (as a signed player's).
	 *   - `for`: the player wrapper's id to pair with; '' pairs by proximity.
	 *   - `load`: open (when first opened), visible (when scrolled into view) or eager (in the page,
	 *     for search engines and find-in-page); '' = the site setting.
	 *   - `collapsed`: eager only; "no" (or false, off, 0) starts it open.
	 *   - `heading`: h2, h3 or h4, for chapter titles; anything else is h3.
	 *   - `id`: the element's id, reduced to [a-z0-9-] and not made unique (like a player's);
	 *     else "{for}-transcript" or "cueflag-transcript", numbered past any id already issued.
	 * @return string Final HTML, already escaped: '' in wp_head, feeds, for a denied viewer or a
	 *                source that fails; editors (edit_post) see a note for a bad source or a
	 *                reference that can't be sealed.
	 */
	public static function transcript( array $args ): string {
		if ( doing_action( 'wp_head' ) || is_feed() ) {
			return '';
		}
		$post_id = Context::post_id( $args );
		$gated   = Context::gated( $args );
		$scope   = Context::scope( $args );
		$uid     = get_current_user_id();
		// Every render, the ones that print only a note or nothing included: a gated render, or
		// any render to a logged-in viewer, keeps the page out of page caches.
		Access::guard( new Resource( $post_id, '', '', '', $gated, false, $scope ), $uid );
		$by          = self::signed_by( $args );
		$args        = Fields::fill( array( 'transcript' => $args['src'] ?? '' ) + $args, $post_id );
		$args['src'] = $args['transcript'];
		if ( Fields::left_empty( $args, 'transcript' )
			|| ( 'captions' === strtolower( trim( is_string( $args['src'] ) ? $args['src'] : '' ) ) && Fields::left_empty( $args, 'playback_id' ) ) ) {
			return ''; // a template on a post with no transcript, or no video to have captions
		}
		$src = Sources::normalize( $args['src'] );
		if ( null === $src || '' === $src ) {
			return self::note( self::bad_source_message(), $post_id );
		}
		$media = Resolver::resolve( array( 'playback_id' => $args['playback_id'] ?? '', 'signed' => $args['signed'] ?? '' ) );
		// A signed video's transcript is as sensitive as the video (R2): signed when its video is
		// (cueflag_resolve_media included), or when `signed` says so with no video to resolve.
		// Off Mux only the private Bunny library is signed, but the mark still holds for a transcript of its own.
		$signed = $media && ( $media->is_mux() || $media->signed || 'captions' === $src ) ? $media->signed : Resolver::signed_flag( $args['signed'] ?? null );
		if ( $signed || $media?->pending ) {
			// As a signed player's, allowed or refused: what this viewer gets (a reference, or
			// nothing) is theirs, and CDNs ignore DONOTCACHEPAGE. Pending: as a player's, unsigned
			// only for want of Mux's answer. The player calls transcript_for() after its own.
			self::no_store();
		}
		$resource = new Resource( $post_id, $media?->key() ?? '', $src, '', $gated, $signed, $scope );
		if ( ! Access::source_allows( $resource, $by, Access::may_be_signed( $media ) ) ) {
			return self::source_note( $resource );
		}
		return self::transcript_for( $args, $post_id, $gated, $uid, $src, $media?->key() ?? '', $scope, $signed );
	}

	/**
	 * transcript() once the post, the gate, the viewer, the source, the media key and the scope
	 * are known: the player passes its own, so the transcript under it names the same resource.
	 *
	 * @param array  $args      transcript()'s, less src, playback_id, post_id, gated, scope and signed
	 * @param string $src       a Sources descriptor, not ''
	 * @param string $media_key Media::key(), or ''
	 * @param string $scope     Context::scope(), or ''
	 * @param bool   $signed    a signed video's transcript: marked so an integration can refuse it (Access)
	 */
	private static function transcript_for( array $args, int $post_id, bool $gated, int $uid, string $src, string $media_key, string $scope, bool $signed = false ): string {
		if ( 'captions' === $src && '' === $media_key ) {
			return self::note( __( 'Cueflag: “captions” needs the player’s video: add playback_id.', 'cueflag' ), $post_id );
		}
		$captions = self::captions_file( $args['captions'] ?? '' );
		$resource = new Resource( $post_id, $media_key, $src, $captions, $gated, $signed, $scope );
		if ( $signed ) {
			// As a signed player: allowed or refused, the answer is this viewer's, not the next one's.
			// (transcript() and the player have sent the no-store headers too.)
			Access::no_page_cache();
		}
		if ( self::block_renderer() || ! Access::can_view( $resource, $uid, 'render' ) ) {
			return self::role_note( $resource );
		}
		if ( ! Assets::built() ) {
			return self::note( Assets::missing_build_message(), $post_id );
		}

		$settings = Settings::get();
		$load     = self::transcript_load( $args['load'] ?? '', $settings );
		$heading  = TranscriptView::heading( $args['heading'] ?? '' );
		$config   = array( 'endpoint' => wp_make_link_relative( rest_url( 'cueflag/v1/transcript/' ) ) );
		$body     = '';
		$source   = 'pending';
		if ( 'eager' === $load ) {
			// The words go in the page, so this is the route's question too: an integration may let
			// the player render and still keep the transcript to members.
			if ( ! Access::can_view( $resource, $uid, 'transcript' ) ) {
				return '';
			}
			// Read now (cached; cold, the first render waits for the fetch), and nothing to fetch later.
			$result = Sources::document( $src, $media_key, $captions, $resource->owner(), $resource->signed );
			if ( 'ok' !== $result['status'] ) {
				if ( self::passing_failure( $result ) ) {
					Access::no_page_cache(); // busy or failing now: a cached page would keep the gap for days
				}
				return Sources::debug( $src, (string) ( $result['error'] ?? $result['status'] ), null, $post_id );
			}
			$body   = TranscriptView::body( $result['doc'], $heading );
			$source = $result['doc']->source;
		} else {
			$ref = Access::mint( $resource );
			if ( null === $ref ) {
				return self::note( __( 'Cueflag: this transcript can’t be offered: its source is too long to use, or this server can’t seal references (see the PHP error log).', 'cueflag' ), $post_id );
			}
			$config['ref'] = $ref;
			if ( is_user_logged_in() ) {
				// Only for members: a visitor's request carrying a stale nonce is refused by WordPress.
				$config['nonce'] = wp_create_nonce( 'wp_rest' );
			}
		}
		$config['heading'] = $heading; // the REST body comes as h3: the client renames headings to match
		$config['i18n']    = array(
			'loaded' => __( 'Transcript loaded.', 'cueflag' ),
			'failed' => __( 'The transcript couldn’t be loaded.', 'cueflag' ),
			'retry'  => __( 'Try again', 'cueflag' ),
			'login'  => __( 'Log in again to load the transcript.', 'cueflag' ),
			'reload' => __( 'This page is out of date. Reload it to load the transcript.', 'cueflag' ),
			'denied' => __( 'You don’t have access to this transcript.', 'cueflag' ),
			'busy'   => __( 'Still preparing the transcript…', 'cueflag' ),
			'none'   => __( 'This video has no transcript.', 'cueflag' ),
			'resize' => __( 'Transcript height', 'cueflag' ),
		);

		Assets::enqueue();
		$for = is_scalar( $args['for'] ?? null ) ? self::clean_id( (string) $args['for'] ) : '';
		$taken = self::$ids;
		$id    = self::transcript_id( $args['id'] ?? null, $for );
		$dup   = isset( $taken[ $id ] ) || isset( $taken[ $id . '-body' ] ) // only an author's id can be taken
			? self::note( sprintf( /* translators: %s: an element id */ __( 'Cueflag: the id “%s” is already used on this page, so links and pairing may pick the wrong element. Give this transcript another id.', 'cueflag' ), $id ), $post_id )
			: '';
		return $dup . TranscriptView::shell( array(
			'id'       => $id,
			'load'     => $load,
			'for'      => $for,
			'source'   => $source,
			// open starts collapsed and visible expanded; eager starts collapsed unless collapsed="no".
			'expanded' => 'visible' === $load || ( 'eager' === $load && false === self::flag( $args['collapsed'] ?? null ) ),
			'accent'   => $settings['accent_color'],
			'body'     => $body,
			'config'   => $config,
		) );
	}

	/**
	 * `[cueflag_time]` and the owner's `[pptime]` shim: a real button ("Play from 0:31") in front
	 * of the content (decision 49). Clicking seeks the paired player and plays; it never links,
	 * so it never scrolls the page.
	 *
	 * @param mixed       $time    "0:31", "62:41", "1:02:41" or seconds (Time::to_seconds())
	 * @param string|null $content the author's HTML, shortcodes already run: printed as is, as post
	 *                             content is. Null (self-closing) or blank: the stamp alone.
	 * @param array{for?: string, stamp?: string} $args `for`: a player wrapper's id; `stamp`: show
	 *                             or hide (any case); anything else = the site setting `time_stamp`.
	 *                             A hidden stamp stays reachable: visually hidden until focused.
	 * @return string The element; $content unchanged for a time that doesn't parse, and in wp_head
	 *                and feeds (the time as text when there's no content).
	 */
	public static function time( mixed $time, ?string $content, array $args ): string {
		$seconds = is_string( $time ) || is_int( $time ) || is_float( $time ) ? Time::to_seconds( is_string( $time ) ? trim( $time ) : $time ) : null;
		$alone   = null === $content || '' === trim( $content );
		if ( null === $seconds ) {
			return (string) $content;
		}
		$stamp = Time::format( $seconds );
		if ( doing_action( 'wp_head' ) || is_feed() || ! Assets::built() ) {
			return $alone ? $stamp : $content; // nothing there can run the button
		}
		$choice = is_string( $args['stamp'] ?? null ) ? strtolower( trim( $args['stamp'] ) ) : '';
		$shown  = match ( $choice ) {
			'show'  => true,
			'hide'  => false,
			default => Settings::get()['time_stamp'],
		};
		$for = is_scalar( $args['for'] ?? null ) ? self::clean_id( (string) $args['for'] ) : '';
		Assets::enqueue();
		return Html::inert( sprintf(
			'<cueflag-time class="cueflag-time" time="%1$s"%2$s><button type="button" class="cueflag-time-stamp%3$s" aria-label="%4$s">%5$s</button>',
			TranscriptView::t( $seconds ),
			'' !== $for ? ' for="' . esc_attr( $for ) . '"' : '',
			$shown || $alone ? '' : ' cueflag-time-stamp-focus', // with no content the stamp always shows
			esc_attr( TranscriptView::play_from( $stamp ) ),
			esc_html( $stamp )
		) ) . ( $alone ? '' : $content ) . '</cueflag-time>';
	}

	/** open | visible | eager (any case); else the site setting, else open. */
	private static function transcript_load( mixed $load, array $settings ): string {
		$load = is_string( $load ) ? strtolower( trim( $load ) ) : '';
		if ( in_array( $load, Settings::TRANSCRIPT_LOADS, true ) ) {
			return $load;
		}
		$site = $settings['transcript_load'] ?? 'open';
		return in_array( $site, Settings::TRANSCRIPT_LOADS, true ) ? $site : 'open';
	}

	/** A bool, an int, or on/off, yes/no, 1/0, true/false (any case); else null, '' included. */
	private static function flag( mixed $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return 0 !== $value;
		}
		$value = is_string( $value ) ? trim( $value ) : '';
		// FILTER_VALIDATE_BOOL reads '' as false: an absent attribute would mean "no".
		return '' === $value ? null : filter_var( $value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE );
	}

	/**
	 * For users who can edit this post (edit_posts when there's no post): a note naming the
	 * problem; nothing for anyone else. A page holding a note is never page-cached.
	 */
	private static function note( string $message, int $post_id ): string {
		$editor = $post_id > 0 ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_posts' );
		if ( ! $editor ) {
			return '';
		}
		Access::no_page_cache();
		// A span: the shortcode often sits inside a paragraph, and <p> can't hold <p>.
		return Html::inert( '<span class="cueflag-error">' . esc_html( $message ) . '</span>' );
	}

	/** Takes Origin::bind()'s `signed_by` out of $args: it is for Access::source_allows() only. */
	private static function signed_by( array &$args ): ?array {
		$by = $args['signed_by'] ?? null;
		unset( $args['signed_by'] );
		return is_array( $by ) ? $by : null;
	}

	/** Why a signed video (or one Mux hasn't been asked about yet) is refused where it is written (Access::source_allows()). */
	private static function source_note( Resource $r ): string {
		return self::block_renderer() || ! Access::role_allows( $r ) ? '' : self::note(
			sprintf(
				/* translators: %s: a role, such as Editor */
				__( 'Cueflag: this signed video doesn’t play here. The player came from text whose author isn’t known, such as a comment, or was written by someone whose role is lower than %s. Put it in the post itself, or in a pattern by an author with that role.', 'cueflag' ),
				Admin::roles()[ Settings::get()['signed_role'] ]
			),
			$r->post_id
		);
	}

	/** Why a signed video or its transcript is refused in this post for everyone, when that is its author's role (Access::role_allows()). */
	private static function role_note( Resource $r ): string {
		if ( self::block_renderer() || Access::role_allows( $r ) ) {
			return '';
		}
		return self::note(
			sprintf(
				/* translators: %s: a role, such as Editor */
				__( 'Cueflag: this signed video doesn’t play here. Signed videos play only in posts whose author’s role is %s or higher. Give the post an author with that role, or ask an administrator about “Minimum role for signed videos” in Settings → Cueflag → Mux and uploads.', 'cueflag' ),
				Admin::roles()[ Settings::get()['signed_role'] ]
			),
			$r->post_id
		);
	}

	/**
	 * An author's id as given (cleaned, not made unique, like a player's), else the first free
	 * "{for}-transcript[-n]" or "cueflag-transcript[-n]". Ids come from the same set as players',
	 * so a default never takes a player's id, and its "-body" is reserved with it.
	 */
	private static function transcript_id( mixed $requested, string $for ): string {
		$id = is_scalar( $requested ) ? self::clean_id( (string) $requested ) : '';
		if ( '' === $id ) {
			$base = '' !== $for ? $for . '-transcript' : 'cueflag-transcript';
			$id   = $base;
			for ( $n = 2; isset( self::$ids[ $id ] ) || isset( self::$ids[ $id . '-body' ] ); $n++ ) {
				$id = $base . '-' . $n;
			}
		}
		self::$ids[ $id ]           = true;
		self::$ids[ $id . '-body' ] = true;
		return $id;
	}

	/** Feeds can't run the player: the poster linking to the post, or a text link. Never a token. */
	private static function feed( Media $media ): string {
		$link   = esc_url( (string) get_permalink() ); // '' when there's no permalink: no link then
		$poster = $media->signed ? self::own_poster( $media ) : esc_url( $media->poster );
		if ( '' !== $poster ) {
			$img = sprintf( '<img src="%s" alt="%s">', $poster, esc_attr( '' !== $media->title ? $media->title : __( 'Watch the video', 'cueflag' ) ) );
			return '' !== $link ? '<p><a href="' . $link . '">' . $img . '</a></p>' : '<p>' . $img . '</p>';
		}
		return '' !== $link ? sprintf( '<p><a href="%s">%s</a></p>', $link, esc_html__( 'Watch the video', 'cueflag' ) ) : '';
	}

	/** An author's id as given (cleaned), else the first free "cueflag-<playback id>[-n]". Both are reserved. */
	private static function wrapper_id( mixed $requested, Media $media ): string {
		$id = is_scalar( $requested ) ? self::clean_id( (string) $requested ) : '';
		if ( '' === $id ) {
			$name = 'bunny' === $media->provider ? (string) strrchr( $media->playback_id, '/' ) : $media->playback_id; // not the pull zone, which every one shares
			$base = self::clean_id( 'cueflag-' . substr( ltrim( $name, '/' ), 0, 8 ) );
			$id   = $base;
			for ( $n = 2; isset( self::$ids[ $id ] ); $n++ ) {
				$id = $base . '-' . $n;
			}
		}
		self::$ids[ $id ] = true;
		return $id;
	}

	private static function clean_id( string $id ): string {
		return trim( (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( $id ) ), '-' );
	}

	/** 'live' for `live` (trimmed, any case); anything else is on demand. Cueflag never detects it. */
	public static function mode( mixed $raw ): string {
		return is_string( $raw ) && 'live' === strtolower( trim( $raw ) ) ? 'live' : 'on-demand';
	}

	/** The template's {{uid}}: "cm<salt>-<n>". Nobody links to it, and no readable default looks like it. */
	private static function internal_uid(): string {
		self::$salt ??= str_pad( base_convert( (string) wp_rand( 0, 2176782335 ), 10, 36 ), 6, '0', STR_PAD_LEFT ); // 36^6 - 1
		return 'cm' . self::$salt . '-' . ( ++self::$count );
	}

	private static function mux_data( Media $media, bool $cookies, bool $live = false ): string {
		$attrs = array(
			'metadata-video-id'       => $media->playback_id,
			'metadata-video-title'    => $media->title, // whatever the title display mode
			'metadata-player-name'    => 'Cueflag',
			'metadata-player-version' => CUEFLAG_VERSION,
		);
		if ( $live ) {
			$attrs['metadata-video-stream-type'] = 'live';
		}
		if ( defined( 'CUEFLAG_MUX_DATA_ENV_KEY' ) && CUEFLAG_MUX_DATA_ENV_KEY ) {
			$attrs['env-key'] = (string) CUEFLAG_MUX_DATA_ENV_KEY;
		}
		$user_id = get_current_user_id();
		// A salted hash: Mux never sees the user id, email or name. None for someone who asked for no
		// watch history: it would let Mux Data put theirs together.
		if ( is_user_logged_in() && 'off' !== Progress\History::own( $user_id ) ) {
			/**
			 * The viewer id sent to Mux Data for a logged-in viewer; '' sends none. Still a stable
			 * identifier, though not personal data (design §13 R9).
			 *
			 * @param string $viewer_id 16 hex characters of an HMAC of the user id
			 * @param int    $user_id
			 */
			$attrs['metadata-viewer-user-id'] = (string) apply_filters(
				'cueflag_mux_viewer_id',
				substr( hash_hmac( 'sha256', (string) $user_id, wp_salt( 'auth' ) ), 0, 16 ),
				$user_id
			);
		}
		$html = '<mux-data';
		foreach ( array_filter( $attrs, 'strlen' ) as $name => $value ) {
			$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		return $html . ( $cookies ? '' : ' disable-cookies' ) . '></mux-data>';
	}

	/**
	 * The chapter menu `<cueflag-chapters>` expects: a radio group whose items' `value`s are start
	 * times in seconds, so the menu opens on (and screen readers announce) the checked chapter.
	 * Trigger, tooltip, item and indicator markup mirror the skin's settings menu and its speed and
	 * captions submenus. The label sits on the menu content only: on the radio group as well,
	 * screen readers announce "Chapters" twice.
	 *
	 * @param array<int, array{time: float, title: string}> $chapters
	 */
	private static function chapters_menu( string $uid, array $chapters ): string {
		if ( ! $chapters ) {
			return '';
		}
		$menu    = $uid . '_chapters';
		$trigger = $uid . '_chapters-trigger';
		$label   = __( 'Chapters', 'cueflag' );
		$hours   = false;
		$items   = '';
		foreach ( $chapters as $c ) {
			$hours  = $hours || $c['time'] >= 3600;
			$items .= sprintf(
				'<media-menu-radio-item class="media-menu-radio-item cueflag-chapter" value="%1$s">'
				. '<span class="cueflag-chapter-time">%2$s</span> <span class="cueflag-chapter-title">%3$s</span>'
				. '<media-menu-item-indicator force-mount class="media-menu-item-indicator">'
				. '<media-icon family="neutral" name="check" class="media-menu-radio-item-icon"></media-icon>'
				. '</media-menu-item-indicator></media-menu-radio-item>',
				esc_attr( (string) ( 0 + $c['time'] ) ),
				esc_html( Time::format( $c['time'] ) ),
				// Double-encoding, unlike esc_html(): the title is decoded text, so a literal "&amp;"
				// must show as "&amp;", as it does in the slider's chapter tooltip.
				Html::text( $c['title'] )
			);
		}
		return sprintf(
			'<cueflag-chapters>'
			. '<button type="button" commandfor="%1$s" class="media-button cueflag-chapters-trigger" id="%2$s" aria-label="%3$s">'
			. '<svg class="media-button-icon" width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M4 6h2v2H4zm4 0h12v2H8zM4 11h2v2H4zm4 0h12v2H8zm-4 5h2v2H4zm4 0h12v2H8z"/></svg>'
			. '</button>'
			. '<media-tooltip trigger="%2$s" side="top" class="media-popup media-popup-safe-area media-popup-transition media-popup-surface media-tooltip">%4$s</media-tooltip>'
			. '<media-menu side="top" align="end" class="media-popup media-popup-surface media-menu-popup cueflag-chapters-menu" id="%1$s"%5$s>'
			. '<media-menu-content class="media-menu-content" aria-label="%3$s">'
			. '<media-menu-radio-group class="media-menu-radio-group">%6$s</media-menu-radio-group>'
			. '</media-menu-content></media-menu></cueflag-chapters>',
			esc_attr( $menu ),
			esc_attr( $trigger ),
			esc_attr( $label ),
			esc_html( $label ),
			$hours ? ' data-hours' : '', // widens the time column for "1:02:06"
			$items
		);
	}
}
