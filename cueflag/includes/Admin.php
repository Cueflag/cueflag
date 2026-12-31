<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/** Settings → Cueflag. options.php saves the form through Settings::sanitize(). */
final class Admin {
	private const CAPABILITY = 'manage_options';
	/** The admin-post.php action (and nonce action) of the Mux API row's "Check again". */
	private const CHECK_ACCESS = 'cueflag_check_write_access';
	private const CHECK_BUNNY  = 'cueflag_check_bunny';
	/** Videos per page of the Progress tab's list. */
	private const VIDEOS = 25;

	/** Test hook: replaces the exit after a redirect. */
	public static ?\Closure $stop = null;

	/** admin_init: options.php saves only registered settings. */
	public static function register_setting(): void {
		register_setting( 'cueflag', Settings::OPTION, array(
			'type'              => 'array',
			'sanitize_callback' => array( Settings::class, 'sanitize' ),
			'default'           => Settings::defaults(),
		) );
	}

	/** admin_menu */
	public static function register(): void {
		add_options_page( __( 'Cueflag', 'cueflag' ), __( 'Cueflag', 'cueflag' ), self::CAPABILITY, 'cueflag', array( self::class, 'page' ) );
	}

	/**
	 * The page's tabs, in order: slug => name. Lessons only with FluentCommunity. Each is its own page
	 * load (?page=cueflag&tab=…) and, but Help, its own form: Settings::sanitize() keeps the stored value
	 * of every setting that isn't on the posted form.
	 *
	 * @return array<string, string>
	 */
	private static function tabs(): array {
		$tabs = array(
			'player'    => __( 'Player', 'cueflag' ),
			'search'    => __( 'Search and transcripts', 'cueflag' ),
			'mux'       => __( 'Mux and uploads', 'cueflag' ),
			'sources'   => __( 'Other sources', 'cueflag' ),
			'lessons'   => __( 'Lessons', 'cueflag' ),
			'progress'  => __( 'Progress', 'cueflag' ),
			'analytics' => __( 'Analytics', 'cueflag' ),
			'help'      => __( 'Help', 'cueflag' ),
		);
		if ( ! defined( 'FLUENT_COMMUNITY_PLUGIN_VERSION' ) ) {
			unset( $tabs['lessons'] );
		}
		return $tabs;
	}

	public static function page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$tabs = self::tabs();
		$tab  = self::query( 'tab' );
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'player';

		echo '<div class="wrap"><h1>' . esc_html__( 'Cueflag', 'cueflag' ) . '</h1>';
		// Only the one fixed word the redirect adds: nothing from the query string is printed. Not after a
		// save, which comes back to the address it was made from.
		$notice = '' !== self::query( 'settings-updated' ) ? '' : self::query( 'cueflag_notice' );

		echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Cueflag settings', 'cueflag' ) . '">';
		foreach ( $tabs as $slug => $name ) {
			printf(
				'<a href="%s" class="nav-tab%s"%s>%s</a>',
				esc_url( self::url( $slug ) ),
				$slug === $tab ? ' nav-tab-active' : '',
				$slug === $tab ? ' aria-current="page"' : '',
				esc_html( $name )
			);
		}
		echo '</nav>';

		if ( 'help' === $tab ) {
			self::help_tab();
			echo '</div>';
			return;
		}

		$s         = Settings::get();
		$can_check = 'mux' === $tab && self::mux_keys( $notice ); // its forms stay out of the settings form: forms can't nest
		echo '<form method="post" action="options.php">';
		settings_fields( 'cueflag' );
		switch ( $tab ) {
			case 'player':
				self::player_tab( $s );
				break;
			case 'search':
				self::search_tab( $s );
				break;
			case 'mux':
				self::mux_tab( $s );
				break;
			case 'sources':
				self::sources_tab( $s );
				break;
			case 'lessons':
				self::lessons_tab( $s );
				break;
			case 'progress':
				self::progress_tab( $s );
				break;
			case 'analytics':
				self::analytics_tab( $s );
				break;
		}
		submit_button();
		echo '</form>';
		if ( $can_check ) {
			// The Mux API row's button belongs to this form (its form attribute).
			printf( '<form id="cueflag-check-access" method="post" action="%s"><input type="hidden" name="action" value="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( self::CHECK_ACCESS ) );
			wp_nonce_field( self::CHECK_ACCESS );
			echo '</form>';
		}
		if ( 'sources' === $tab ) {
			self::bunny_keys( $s, $notice );
			// The Check row's field and button belong to this form, likewise.
			printf( '<form id="cueflag-check-bunny" method="post" action="%s"><input type="hidden" name="action" value="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( self::CHECK_BUNNY ) );
			wp_nonce_field( self::CHECK_BUNNY );
			echo '</form>';
		}
		echo '</div>';
		if ( 'progress' === $tab ) {
			self::viewing();
		}
		if ( 'player' === $tab ) {
			// Picking a colour means "use it". Without JavaScript, untick the box by hand.
			wp_print_inline_script_tag( 'document.getElementById("cueflag-accent").addEventListener("input",function(){document.getElementById("cueflag-accent-clear").checked=false;});' );
		}
	}

	/** One of the page's own words from its address (a tab, a notice, a page number), or ''. Nothing is changed by it. */
	private static function query( string $name ): string {
		$value = $_GET[ $name ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- sanitized on the next line
		return is_string( $value ) ? sanitize_key( wp_unslash( $value ) ) : '';
	}

	/** A tab's address; the first tab's is the page's own. */
	private static function url( string $tab = 'player' ): string {
		return admin_url( 'options-general.php?page=cueflag' . ( 'player' === $tab ? '' : '&tab=' . $tab ) );
	}

	/** @param array<string, mixed> $s */
	private static function player_tab( array $s ): void {
		self::intro( __( 'How every player looks and behaves. Each block or shortcode can change these for its own player, except the accent color and the viewer’s own speed and captions.', 'cueflag' ) );
		self::open_section( __( 'Appearance', 'cueflag' ) );
		// A colour input can't hold an empty value (it shows and submits #000000), so the
		// "skin default" choice is a box of its own; Settings::sanitize() reads it.
		echo '<tr><th scope="row"><label for="cueflag-accent">' . esc_html__( 'Accent color', 'cueflag' ) . '</label></th><td>';
		printf(
			'<input type="color" id="cueflag-accent" name="%1$s[accent_color]" value="%2$s"> '
			. '<label><input type="checkbox" id="cueflag-accent-clear" name="%1$s[accent_clear]" value="1"%3$s> %4$s</label>',
			esc_attr( Settings::OPTION ),
			esc_attr( self::color_input_value( $s['accent_color'] ) ),
			checked( '' === $s['accent_color'], true, false ),
			esc_html__( 'Use the skin’s default color', 'cueflag' )
		);
		self::help( __( 'The play button, progress bar, and highlighted menu items. Picking a color unticks the box.', 'cueflag' ) );
		echo '</td></tr>';

		self::select_row( $s, 'title_display', 'cueflag-title-display', __( 'Title', 'cueflag' ), array(
			'hide'   => __( 'Hide', 'cueflag' ),
			'mux'    => __( 'Mux title', 'cueflag' ),
			'custom' => __( 'Custom', 'cueflag' ),
		), __( 'Custom shows each player’s own title, and falls back to the Mux title when a player has none.', 'cueflag' ) );
		self::close_section();

		self::open_section( __( 'Playback', 'cueflag' ) );
		self::open_group( __( 'When a video starts', 'cueflag' ) );
		self::checkbox( $s, 'captions_default', __( 'Captions on at start', 'cueflag' ) );
		self::checkbox( $s, 'pause_others', __( 'Pause other players when one starts', 'cueflag' ) );
		self::checkbox( $s, 'resume', __( 'Resume where the viewer left off', 'cueflag' ) );
		self::checkbox( $s, 'remember', __( 'Use the speed and captions the viewer chose in their last video', 'cueflag' ) );
		self::close_group();
		self::open_group( __( 'While it plays', 'cueflag' ) );
		self::checkbox( $s, 'sticky', __( 'Sticky mini player when the playing video scrolls out of view', 'cueflag' ) );
		self::help( __( 'The mini player shows on screens 640 px wide and up.', 'cueflag' ) );
		self::close_group();
		self::open_group( __( 'When it ends', 'cueflag' ) );
		self::checkbox( $s, 'back_to_start', __( 'Return to the start when a video ends', 'cueflag' ) );
		self::close_group();
		self::close_section();
	}

	/** @param array<string, mixed> $s */
	private static function search_tab( array $s ): void {
		self::intro( __( 'Each block or shortcode can change these for its own player, except the timestamps and search engines.', 'cueflag' ) );
		self::open_section();
		self::open_group( __( 'Search', 'cueflag' ) );
		self::checkbox( $s, 'search', __( 'Show a Search button on players', 'cueflag' ) );
		self::close_group();
		self::open_group( __( 'Transcript', 'cueflag' ) );
		self::checkbox( $s, 'transcript_below', __( 'Offer a transcript under each player', 'cueflag' ) );
		self::help( __( 'Uses the video’s captions when no transcript file is set.', 'cueflag' ) );
		self::close_group();
		self::select_row( $s, 'transcript_load', 'cueflag-transcript-load', __( 'Load transcripts', 'cueflag' ), array(
			'open'    => __( 'When opened', 'cueflag' ),
			'visible' => __( 'When scrolled into view', 'cueflag' ),
			'eager'   => __( 'With the page', 'cueflag' ),
		), __( 'With the page puts the words in the page for search engines, and costs page weight: 33 KB gzipped for a 9,000-word training.', 'cueflag' ) );
		self::open_group( __( 'Timestamps', 'cueflag' ) );
		self::checkbox( $s, 'time_stamp', __( 'Show the time in front of [cueflag_time] timestamps', 'cueflag' ) );
		self::help( __( 'Each [cueflag_time] can choose with stamp="show" or stamp="hide".', 'cueflag' ) );
		self::close_group();
		self::open_group( __( 'Search engines', 'cueflag' ) );
		self::checkbox( $s, 'video_details', __( 'Tell Google and other search engines about public videos', 'cueflag' ) );
		self::help( __( 'Adds a public video’s title, picture, length, and chapters to its player on its own page or post, so they show only to those who get the player. Never for signed videos, or videos inside a membership shortcode. Turn it off if your SEO plugin already does this.', 'cueflag' ) );
		self::close_group();
		self::close_section();
	}

	/**
	 * The Mux keys: what is set up, and the forms that save one (KeyForms).
	 *
	 * @return bool whether the page needs the "Check again" form
	 */
	private static function mux_keys( mixed $notice ): bool {
		self::open_section( __( 'Connection', 'cueflag' ) );
		$can_check = self::mux_api_row( $notice );
		self::signing_row( $notice );
		self::close_section();
		return $can_check;
	}

	/** @param array<string, mixed> $s */
	private static function mux_tab( array $s ): void {
		$option = esc_attr( Settings::OPTION );
		self::open_section( __( 'Signed videos', 'cueflag' ) );
		self::select_row(
			$s,
			'signed_role',
			'cueflag-signed-role',
			__( 'Minimum role for signed videos', 'cueflag' ),
			self::roles(),
			__( 'Signed Mux videos, and videos in your private Bunny library, play only in posts whose author has this role or a higher one. It’s the post’s author that counts, not who is watching. A lower role lets more people use any signed video whose ID they know.', 'cueflag' )
				. ( defined( 'FLUENT_COMMUNITY_PLUGIN_VERSION' ) ? ' ' . __( 'FluentCommunity lessons follow FluentCommunity’s own rules.', 'cueflag' ) : '' )
		);
		self::close_section();

		echo '<h2>' . esc_html__( 'Uploads and captions', 'cueflag' ) . '</h2>';
		self::intro( __( 'The block editor can send a video file to Mux. It needs a Read and Write token, which the Mux API row above reports. These are what the upload dialog starts with; whoever uploads can change them for that video.', 'cueflag' ) );
		self::open_section();
		self::upload_rows( $s, $option );
		self::close_section();

		self::open_section( __( 'Cueflag video box', 'cueflag' ) );
		self::fields_row( $s, $option );
		self::close_section();
	}

	/** Saved progress: how much there is, and how long it is kept. @param array<string, mixed> $s */
	private static function progress_tab( array $s ): void {
		self::intro( __( 'For each signed-in viewer and video, Cueflag saves where they left off and which parts they watched. Viewers who aren’t signed in have theirs in their own browser only.', 'cueflag' ) );
		self::open_section();
		self::open_group( __( 'Watch history', 'cueflag' ) );
		self::checkbox( $s, 'history', __( 'Save what signed-in members watch', 'cueflag' ) );
		self::help( __( 'Which videos, how much of each, and where they left off. It can be set differently for one person, by you or by them, under “Watch history” on their WordPress profile. For members who can’t open their profile, put the Cueflag Watch History block, or [cueflag_history], on a page they can. With it off, nothing new is saved, and what is watched from then on resumes only in the browser it is watched in.', 'cueflag' )
			. ( defined( 'FLUENT_COMMUNITY_PLUGIN_VERSION' ) ? ' ' . __( 'A lesson that counts the time watched then asks for its video to be played to the end instead (skipping there counts).', 'cueflag' ) : '' ) );
		self::close_group();
		echo '<tr><th scope="row">' . esc_html__( 'Saved now', 'cueflag' ) . '</th><td>';
		$totals = Progress\Schema::ready() ? Progress\Store::totals() : null;
		if ( null === $totals ) {
			echo '<p>' . esc_html__( 'The progress table can’t be read.', 'cueflag' ) . '</p>';
		} else {
			$text = sprintf(
				/* translators: 1: number of saved positions, 2: number of viewers, 3: number of videos */
				__( 'Saved positions: %1$s. Viewers: %2$s. Videos: %3$s.', 'cueflag' ),
				number_format_i18n( $totals['rows'] ),
				number_format_i18n( $totals['members'] ),
				number_format_i18n( $totals['videos'] )
			);
			if ( null !== $totals['bytes'] ) {
				/* translators: %s: a size, such as 2 MB */
				$text .= ' ' . sprintf( __( 'Size in the database: about %s.', 'cueflag' ), size_format( $totals['bytes'] ) );
			}
			echo '<p>' . esc_html( $text ) . '</p>';
		}
		echo '</td></tr>';
		$choices = array(
			0  => __( 'Never', 'cueflag' ),
			6  => __( 'After 6 months without watching', 'cueflag' ),
			12 => __( 'After 12 months without watching', 'cueflag' ),
			24 => __( 'After 24 months without watching', 'cueflag' ),
			36 => __( 'After 36 months without watching', 'cueflag' ),
		);
		foreach ( null === $totals ? array() : ( Progress\Cleanup::would_delete() ?? array() ) as $months => $rows ) {
			/* translators: 1: a choice, such as "After 6 months without watching", 2: how many saved positions it would delete now */
			$choices[ $months ] = sprintf( __( '%1$s (%2$s now)', 'cueflag' ), $choices[ $months ], number_format_i18n( $rows ) );
		}
		self::select_row( $s, 'progress_keep', 'cueflag-progress-keep', __( 'Delete saved progress', 'cueflag' ), $choices, __( 'The number beside each choice is how many saved positions it would delete today, starting within a day of saving. Checked once a day, for each viewer and video. A viewer who comes back later starts that video from the beginning, and time they had watched toward an unfinished lesson no longer counts. Completed lessons stay completed. Deleted progress can’t be brought back.', 'cueflag' ) );
		self::close_section();
	}

	/** Under the Progress tab's form: what viewers watched, a page of videos at a time. */
	private static function viewing(): void {
		if ( ! Progress\Schema::ready() ) {
			return;
		}
		$page = max( 1, min( 10000, (int) self::query( 'videos' ) ) );
		$rows = Progress\Store::by_video( self::VIDEOS + 1, ( $page - 1 ) * self::VIDEOS );
		echo '<h2 id="cueflag-videos">' . esc_html__( 'What viewers watched', 'cueflag' ) . '</h2>';
		if ( null === $rows || array() === $rows ) {
			self::intro( null === $rows ? __( 'The progress table can’t be read.', 'cueflag' ) : __( 'Nothing yet. A video is listed once a signed-in viewer has watched some of it.', 'cueflag' ) );
			return;
		}
		self::intro( __( 'Signed-in viewers only, and only where resuming is on or a lesson counts seconds watched. “Finished” is at least 95% watched. The most recently watched video is first.', 'cueflag' )
			. ( defined( 'FLUENTCRM' ) ? ' ' . __( 'To see one person’s videos, open their contact in FluentCRM: its Videos tab lists them.', 'cueflag' ) : '' ) );
		echo '<table class="widefat striped" style="max-width:960px"><thead><tr>';
		foreach ( array( __( 'Video', 'cueflag' ), __( 'Viewers', 'cueflag' ), __( 'Finished', 'cueflag' ), __( 'Watched on average', 'cueflag' ), __( 'Last watched', 'cueflag' ) ) as $name ) {
			echo '<th scope="col">' . esc_html( $name ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, self::VIDEOS ) as $row ) {
			echo '<tr><td>' . Progress\Name::html( $row['media'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped there
			echo '<td>' . esc_html( number_format_i18n( $row['members'] ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $row['finished'] ) ) . '</td>';
			/* translators: %s: a percentage of the video, as a whole number */
			echo '<td>' . esc_html( null === $row['watched'] ? '–' : sprintf( __( '%s%%', 'cueflag' ), number_format_i18n( round( 100 * $row['watched'] ) ) ) ) . '</td>';
			echo '<td>' . esc_html( null === $row['last'] ? '–' : (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $row['last'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$links = array();
		if ( $page > 1 ) {
			$links[] = '<a class="button" href="' . esc_url( add_query_arg( 'videos', $page - 1, self::url( 'progress' ) ) . '#cueflag-videos' ) . '">' . esc_html__( 'Newer', 'cueflag' ) . '</a>';
		}
		if ( count( $rows ) > self::VIDEOS ) {
			$links[] = '<a class="button" href="' . esc_url( add_query_arg( 'videos', $page + 1, self::url( 'progress' ) ) . '#cueflag-videos' ) . '">' . esc_html__( 'Older', 'cueflag' ) . '</a>';
		}
		if ( $links ) {
			echo '<p>' . implode( ' ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above
		}
	}

	/** Videos that aren't on Mux (VideoSource). @param array<string, mixed> $s */
	private static function sources_tab( array $s ): void {
		self::intro( __( 'A player also takes a link to a video that isn’t on Mux: an .mp4, .m4v, .mov, or .webm file, an .m3u8 stream, or a Bunny Stream, YouTube, or Vimeo video. Paste it where the playback ID goes. No key is needed for a video anyone may watch.', 'cueflag' ) );
		self::intro( __( 'Anyone who can see the page can find and share such a link. Keep videos that must stay private on Mux, with signed playback, or in a private Bunny library, set up below.', 'cueflag' ) );
		self::open_section( __( 'YouTube and Vimeo', 'cueflag' ) );
		self::open_group( __( 'Before it plays', 'cueflag' ) );
		self::checkbox( $s, 'embed_thumbnails', __( 'Show the service’s thumbnail when a player has no poster', 'cueflag' ) );
		self::help( __( 'The picture comes from YouTube’s or Vimeo’s image server, which sees the visitor’s IP address. Nothing else is loaded from either until the visitor presses play. Turn this off to load nothing at all before then.', 'cueflag' ) );
		self::close_group();
		echo '<tr><th scope="row">' . esc_html__( 'Good to know', 'cueflag' ) . '</th><td>';
		self::help( __( 'A YouTube video keeps YouTube’s own controls: its rules allow nothing over the player, no charge for watching the video, and no reward or requirement for having watched it. So it never counts toward completing a lesson.', 'cueflag' ) );
		self::help( __( 'A Vimeo video gets Cueflag’s controls when its owner has a paid Vimeo plan, and Vimeo’s own otherwise.', 'cueflag' ) );
		echo '</td></tr>';
		self::close_section();
		self::open_section( __( 'Bunny Stream (experimental)', 'cueflag' ) );
		echo '<tr><th scope="row"><label for="cueflag-bunny-zone">' . esc_html__( 'Pull zone', 'cueflag' ) . '</label></th><td>';
		printf(
			'<input type="text" class="regular-text" id="cueflag-bunny-zone" name="%s[bunny_zone]" value="%s" placeholder="vz-1a2b3c4d-567" spellcheck="false" autocapitalize="off" autocomplete="off" aria-describedby="cueflag-bunny-zone-help">',
			esc_attr( Settings::OPTION ),
			esc_attr( $s['bunny_zone'] )
		);
		echo '<p class="description" id="cueflag-bunny-zone-help">' . esc_html__( 'The first part of the CDN hostname, in your Bunny library under API. Needed for private playback, for the library, and to paste Bunny’s embed links, which don’t say which zone the video is in. A public video’s HLS playlist URL works without it.', 'cueflag' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="cueflag-bunny-library">' . esc_html__( 'Library ID', 'cueflag' ) . '</label></th><td>';
		printf(
			'<input type="text" class="regular-text" id="cueflag-bunny-library" name="%s[bunny_library]" value="%s" placeholder="123456" inputmode="numeric" autocomplete="off">',
			esc_attr( Settings::OPTION ),
			esc_attr( $s['bunny_library'] )
		);
		self::help( __( 'Also under API. Needed to browse the library and upload from the block editor.', 'cueflag' ) );
		echo '</td></tr>';
		self::select_row( $s, 'upload_service', 'cueflag-upload-service', __( 'Send uploads to', 'cueflag' ), array(
			'mux'   => __( 'Mux', 'cueflag' ),
			'bunny' => __( 'Bunny Stream', 'cueflag' ),
		), __( 'What the upload dialog starts with when both are set up. Whoever uploads can change it.', 'cueflag' ) );
		self::close_section();
	}

	/** Bunny's keys and the check that tries them, after the settings form: it has the pull zone and the library ID they need. @param array<string, mixed> $s */
	private static function bunny_keys( array $s, mixed $notice ): void {
		self::open_section( __( 'Bunny Stream keys', 'cueflag' ) );
		self::bunny_library_row( $notice );
		self::bunny_private_row( $s, $notice );
		echo '<tr><th scope="row"><label for="cueflag-bunny-check">' . esc_html__( 'Check', 'cueflag' ) . '</label></th><td>';
		echo '<input type="text" class="regular-text" id="cueflag-bunny-check" name="video" form="cueflag-check-bunny" spellcheck="false" autocomplete="off" aria-describedby="cueflag-bunny-check-help"> ';
		echo '<button type="submit" form="cueflag-check-bunny" class="button">' . esc_html__( 'Check', 'cueflag' ) . '</button>';
		echo '<p class="description" id="cueflag-bunny-check-help">' . esc_html__( 'Paste a link to one of the library’s videos to see whether it is private and plays. With the API key set up, leave this empty to check the newest video. Save your changes first.', 'cueflag' ) . '</p>';
		self::bunny_result( $notice );
		echo '</td></tr>';
		self::close_section();
	}

	/** The API key's status, and the forms that save one. */
	private static function bunny_library_row( mixed $notice ): void {
		echo '<tr><th scope="row">' . esc_html__( 'Library access', 'cueflag' ) . '</th><td>';
		if ( Bunny\Credentials::from_config() ) {
			echo '<p>' . esc_html( Bunny\Client::read_only()
				? __( 'Ready to browse. The key can only read: to upload, replace it with the library’s full API key.', 'cueflag' )
				: __( 'Ready.', 'cueflag' ) ) . '</p>';
		} else {
			$problem = Bunny\Credentials::problem();
			echo '<p>' . esc_html( match ( $problem ) {
				'key'     => __( 'The key in CUEFLAG_BUNNY_API_KEY can’t be used. Paste the library’s API key exactly as Bunny shows it.', 'cueflag' ),
				Keys::LOCKED => __( 'Not working: see below.', 'cueflag' ),
				'library' => __( 'The API key is there. Add the library ID above.', 'cueflag' ),
				'zone'    => __( 'The API key is there. Add the pull zone above.', 'cueflag' ),
				'filter'  => __( 'A cueflag_bunny_credentials callback failed: see the PHP error log.', 'cueflag' ),
				default   => __( 'Not set up (optional). To choose Bunny videos from a list and upload to Bunny in the block editor, add the library’s API key to wp-config.php (recommended). The Read-Only key is enough without uploads.', 'cueflag' ),
			} ) . '</p>';
			if ( '' === $problem ) {
				echo '<pre>' . esc_html( "define( 'CUEFLAG_BUNNY_API_KEY', '…' );" ) . '</pre>';
			}
		}
		KeyForms::show( Keys::BUNNY_API, $notice );
		echo '</td></tr>';
	}

	/** @param array<string, mixed> $s */
	private static function bunny_private_row( array $s, mixed $notice ): void {
		echo '<tr><th scope="row">' . esc_html__( 'Private playback', 'cueflag' ) . '</th><td>';
		if ( Bunny\Signer::problem() ) {
			echo '<p>' . esc_html( match ( true ) {
				defined( Bunny\Signer::KEY )    => __( 'The key in CUEFLAG_BUNNY_TOKEN_KEY can’t be used, so this library’s videos don’t play. Paste the URL Token Authentication Key exactly as Bunny shows it.', 'cueflag' ),
				Bunny\Signer::failed()         => __( 'A cueflag_bunny_signer callback failed, so this library’s videos don’t play: see the PHP error log.', 'cueflag' ),
				default                        => __( 'Not working, so this library’s videos don’t play: see below.', 'cueflag' ),
			} ) . '</p>';
		} elseif ( ! Bunny\Signer::from_config() ) {
			echo '<p>' . esc_html__( 'Not set up. To play videos from a private Bunny library, turn on token authentication for its pull zone at Bunny, and add the zone’s URL Token Authentication Key to wp-config.php (recommended):', 'cueflag' ) . '</p>';
			echo '<pre>' . esc_html( "define( 'CUEFLAG_BUNNY_TOKEN_KEY', '…' );" ) . '</pre>';
		} elseif ( '' === $s['bunny_zone'] ) {
			echo '<p>' . esc_html__( 'The token key is there. Add the pull zone above.', 'cueflag' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Ready. Every video in this pull zone plays with links that expire, only for people who may see the page, in posts by authors with the “Minimum role for signed videos” (under Mux and uploads). The key alone doesn’t make the library private: token authentication must be on at Bunny. Use Check below.', 'cueflag' ) . '</p>';
		}
		KeyForms::show( Keys::BUNNY_TOKEN, $notice );
		self::help( __( 'At Bunny, turn off Keep Original Files, MP4 Fallback, and Early-Play for a private library: someone who may watch a video could download those files. MediaCage DRM must be off, or the videos play only in Bunny’s own player.', 'cueflag' ) );
		echo '</td></tr>';
	}

	/** @return array<string, string> Settings::SIGNED_ROLES' names, highest first */
	public static function roles(): array {
		return array(
			'administrator' => __( 'Administrator', 'cueflag' ),
			'editor'        => __( 'Editor', 'cueflag' ),
			'author'        => __( 'Author', 'cueflag' ),
			'contributor'   => __( 'Contributor', 'cueflag' ),
		);
	}

	/** The fixed notices check_bunny() may ask for: nothing else from the query string is printed. */
	private static function bunny_result( mixed $notice ): void {
		$text = array(
			'bunny_private'    => array( 'success', __( 'Private, and it plays: Bunny refuses the video’s plain address, and accepts Cueflag’s link.', 'cueflag' ) ),
			'bunny_bad_key'    => array( 'error', __( 'Bunny refuses Cueflag’s link, so this library’s videos don’t play. Check that the token key is this pull zone’s URL Token Authentication Key.', 'cueflag' ) ),
			'bunny_broken_key' => array( 'error', __( 'The token key can’t be used, so this library’s videos don’t play here. See Private playback above.', 'cueflag' ) ),
			'bunny_open'       => array( 'error', __( 'Anyone can watch this library: Bunny sends the video without a token. Turn on token authentication for the pull zone at Bunny. Until then its videos may not play here, because Cueflag’s links are for a private library.', 'cueflag' ) ),
			'bunny_public'     => array( 'success', __( 'The video plays. It is public: anyone with its address can watch it.', 'cueflag' ) ),
			'bunny_needs_key'  => array( 'warning', __( 'Bunny refuses the video. If the library is private, add its token key under Private playback above. If not, look at the library’s allowed domains.', 'cueflag' ) ),
			'bunny_missing'    => array( 'warning', __( 'Bunny has no such video, or it is still encoding.', 'cueflag' ) ),
			'bunny_no_answer'  => array( 'warning', __( 'Bunny didn’t give a clear answer. Try again in a few minutes.', 'cueflag' ) ),
			'bunny_not_ours'   => array( 'warning', __( 'That isn’t a link to a video in the pull zone above.', 'cueflag' ) ),
			'bunny_no_video'   => array( 'warning', __( 'Paste a link to one of the library’s videos to check playback.', 'cueflag' ) ),
			'bunny_empty'      => array( 'info', __( 'The API key works. The library has no finished video to check playback with.', 'cueflag' ) ),
			'bunny_api_failed' => array( 'error', __( 'Bunny didn’t accept the API key for this library ID, or didn’t answer.', 'cueflag' ) ),
		)[ is_string( $notice ) ? $notice : '' ] ?? null;
		if ( $text ) {
			self::result( 'cueflag-bunny-result', $text[0], $text[1] );
		}
	}

	/** The answer of a check, beside its button. @param string $kind success, error, warning or info */
	public static function result( string $id, string $kind, string $text ): void {
		$colors = array( 'success' => '#00a32a', 'error' => '#d63638', 'warning' => '#dba617', 'info' => '#72aee6' );
		printf( '<p id="%s" role="status" style="border-inline-start:4px solid %s;background:#fff;padding:8px 12px">%s</p>', esc_attr( $id ), esc_attr( $colors[ $kind ] ), esc_html( $text ) );
	}

	/** admin_post_cueflag_check_bunny: asks Bunny about one video, then goes back with a fixed answer beside the button. */
	public static function check_bunny(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with one word
			wp_die( esc_html__( 'This request isn’t supported.', 'cueflag' ), '', array( 'response' => 405 ) );
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'cueflag' ), '', array( 'response' => 403 ) );
			return;
		}
		check_admin_referer( self::CHECK_BUNNY );
		$link = $_POST['video'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- unslashed below, and read by VideoSource, which takes only the links it knows
		$link = is_string( $link ) ? trim( wp_unslash( $link ) ) : '';
		wp_safe_redirect( add_query_arg( 'cueflag_notice', 'bunny_' . self::bunny_verdict( $link ), self::url( 'sources' ) ) . '#cueflag-bunny-check' );
		( self::$stop ?? static function (): never {
			exit;
		} )();
	}

	/** One of bunny_result()'s words, without its "bunny_". */
	private static function bunny_verdict( string $link ): string {
		$zone = Settings::get()['bunny_zone'];
		if ( '' === $link ) {
			if ( ! Bunny\Credentials::from_config() ) {
				return 'no_video';
			}
			$list = Bunny\Client::videos( 1, '' );
			if ( $list instanceof \WP_Error ) {
				return 'api_failed';
			}
			$ready = array_filter( $list['items'], static fn( $video ) => 'ready' === $video['status'] );
			if ( ! $ready ) {
				return 'empty';
			}
			$key = 'bunny:' . $zone . '/' . reset( $ready )['id'];
		} else {
			$key = (string) Resolver::url_key( $link );
			if ( '' === $zone || ! str_starts_with( $key, 'bunny:' . $zone . '/' ) ) {
				return 'not_ours';
			}
		}
		if ( Bunny\Signer::problem() ) {
			return 'broken_key'; // whatever Bunny says of the video, no player here shows it
		}
		// As a visitor's browser asks: with this site as the referrer, for a library limited to some domains.
		$ask   = static fn( string $url ): int => Fetch::get( $url, 1048576, home_url( '/' ) )['status'];
		$plain = $ask( 'https://' . $zone . '.b-cdn.net/' . substr( $key, strlen( 'bunny:' . $zone . '/' ) ) . '/playlist.m3u8' );
		if ( 404 === $plain ) {
			return 'missing';
		}
		if ( ! in_array( $plain, array( 200, 401, 403 ), true ) ) {
			return 'no_answer';
		}
		if ( ! Bunny\Signer::from_config() ) {
			return 200 === $plain ? 'public' : 'needs_key';
		}
		if ( 200 === $plain ) {
			return 'open';
		}
		try {
			$signed = $ask( Bunny\Signer::url( $key, Bunny\Signer::from_config()->token( $key, time() + 5 * MINUTE_IN_SECONDS ), 'playlist.m3u8' ) );
		} catch ( \Throwable ) {
			return 'no_answer';
		}
		return match ( $signed ) {
			200      => 'private',
			401, 403 => 'bad_key',
			404      => 'missing',
			default  => 'no_answer',
		};
	}

	/** Only with FluentCommunity: its settings are absent from every other form, and keep their stored values. */
	private static function lessons_tab( array $s ): void {
		self::intro( __( 'For FluentCommunity lessons that hold a Cueflag video. Each block can choose whether it counts, its measure, and its threshold.', 'cueflag' ) );
		self::open_section();
		self::open_group( __( 'Completion', 'cueflag' ) );
		self::checkbox( $s, 'fc_require_end', __( 'Lessons with a Cueflag video can be completed only after the video plays to its end', 'cueflag' ) );
		self::checkbox( $s, 'fc_auto_complete', __( 'Complete the lesson automatically when its last video ends', 'cueflag' ) );
		self::close_group();

		echo '<tr><th scope="row"><label for="cueflag-fc-completion">' . esc_html__( 'Completion measure', 'cueflag' ) . '</label></th><td>';
		self::select( $s, 'fc_completion', 'cueflag-fc-completion', array(
			'playhead' => __( 'Plays to the end', 'cueflag' ),
			'seconds'  => __( 'Seconds watched', 'cueflag' ),
		) );
		printf(
			' <label for="cueflag-fc-threshold">%s</label> <input type="number" id="cueflag-fc-threshold" name="%s[fc_threshold]" value="%s" min="1" max="100" step="1" class="small-text">',
			esc_html__( 'Threshold (%)', 'cueflag' ),
			esc_attr( Settings::OPTION ),
			esc_attr( (string) $s['fc_threshold'] )
		);
		self::help( __( 'Plays to the end: a student can skip ahead to the end. This is a convenience, not proof that they watched.', 'cueflag' ) );
		self::help( __( 'Seconds watched: a lesson can be completed once the server has credited this share of the video, and skipping ahead doesn’t count. Without Mux API access, the video’s length comes from the viewer’s browser, so this is weaker.', 'cueflag' ) );
		if ( ! Progress\Schema::ready() ) {
			echo '<p class="notice notice-warning inline">' . esc_html__( 'The progress table is missing, so lessons in seconds mode can’t be completed.', 'cueflag' ) . '</p>';
		}
		echo '</td></tr>';
		self::close_section();
	}

	/** @param array<string, mixed> $s */
	private static function analytics_tab( array $s ): void {
		self::intro( __( 'A player can turn Mux Data or its cookies off, but not on. It can ask to wait for consent, never to stop waiting.', 'cueflag' ) );
		self::open_section();
		self::open_group( __( 'Mux Data', 'cueflag' ) );
		self::checkbox( $s, 'mux_data', __( 'Send playback analytics to Mux Data', 'cueflag' ) );
		self::close_group();
		self::open_group( __( 'Cookies', 'cueflag' ) );
		self::checkbox( $s, 'mux_data_cookies', __( 'Allow Mux Data cookies', 'cueflag' ) );
		self::help( __( 'Off by default for privacy: without cookies Mux Data counts each page view as a new viewer.', 'cueflag' ) );
		self::close_group();
		self::open_group( __( 'Consent', 'cueflag' ) );
		self::checkbox( $s, 'mux_data_consent', __( 'Mux Data waits for consent', 'cueflag' ) );
		self::help( __( 'Mux Data then starts only after your consent tool says yes.', 'cueflag' ) );
		self::close_group();
		self::close_section();
	}

	/** Reference text: nothing to save, so no form. */
	private static function help_tab(): void {
		echo '<h2>' . esc_html__( 'Shortcode', 'cueflag' ) . '</h2>';
		echo '<pre>' . esc_html( "[cueflag playback_id=\"…\"]\n[cueflag_chapter time=\"0:00\" title=\"" . __( 'Introduction', 'cueflag' ) . "\"]\n[/cueflag]" ) . '</pre><p>';
		printf(
			/* translators: 1: a shortcode with chapters, 2: its closing tag, 3: a self-closing shortcode */
			esc_html__( 'Chapters go between %1$s and %2$s. Always close it: with %2$s, or as %3$s when there are no chapters.', 'cueflag' ),
			'<code>[cueflag playback_id="…"]</code>',
			'<code>[/cueflag]</code>',
			'<code>[cueflag playback_id="…" /]</code>'
		);
		echo '</p><p>';
		printf(
			/* translators: %s: the shortcode's closing tag */
			esc_html__( 'A player holds only chapters: in posts and widgets, anything else before its %s (another shortcode, a membership gate, or the rest of the page after an unclosed one) shows after the player instead, with gates working as written. An unclosed one followed by another player is a single line: it takes no chapters.', 'cueflag' ),
			'<code>[/cueflag]</code>'
		);
		echo '</p>';

		echo '<h2>' . esc_html__( 'Links to a player', 'cueflag' ) . '</h2><p>';
		printf(
			/* translators: 1: a shortcode attribute, 2: a block setting, 3: the block editor panel it is in */
			esc_html__( 'To link to a player (#id), give it an id: %1$s on the shortcode, or the block’s %2$s, under %3$s. Ids are lowercased: link to #intro. Without one the id is made up, and can change when players on the page are added or moved.', 'cueflag' ),
			'<code>[cueflag id="intro"]</code>',
			'<em>' . esc_html__( 'Player id', 'cueflag' ) . '</em>',
			'<em>' . esc_html__( 'Advanced', 'cueflag' ) . '</em>'
		);
		echo '</p><p>';
		printf(
			/* translators: 1: a link's end for the page's first video, 2: a link's end for a video with an id */
			esc_html__( 'To link to a moment, end the page’s address with %1$s for its first video, or %2$s for the video with that id. The video waits there until the viewer plays it; a link on the same page plays it right away.', 'cueflag' ),
			'<code>#t=12:30</code>',
			'<code>#intro&amp;t=12:30</code>'
		);
		echo '</p>';

		echo '<h2>' . esc_html__( 'For developers', 'cueflag' ) . '</h2>';
		self::reference( __( 'In wp-config.php', 'cueflag' ), array(
			'CUEFLAG_MUX_DATA_ENV_KEY' => __( 'Sends Mux Data to a particular environment.', 'cueflag' ),
		) );
		self::reference( __( 'Filter', 'cueflag' ), array(
			'cueflag_resolve_media'          => __( 'Fills in media fields.', 'cueflag' ),
			'cueflag_can_view'               => __( 'Decides who may view a player or transcript.', 'cueflag' ),
			'cueflag_transparent_shortcodes' => __( 'Lists shortcodes that lay content out and never gate it.', 'cueflag' ),
			'cueflag_caption_providers'      => __( 'Adds sources of captions.', 'cueflag' ),
			'cueflag_fetch_parallel'         => __( 'Return false to fetch captions one at a time.', 'cueflag' ),
			'cueflag_ref_ttl'                => __( 'Shortens how long a reference to a video is good for.', 'cueflag' ),
			'cueflag_mux_data_enabled'       => __( 'Turns Mux Data off for a player (a consent integration, say).', 'cueflag' ),
			'cueflag_mux_viewer_id'          => __( 'Changes or removes the hashed viewer id.', 'cueflag' ),
			'cueflag_signer'                 => __( 'Signed playback: supplies the Mux signer from somewhere other than wp-config.php.', 'cueflag' ),
			'cueflag_token_ttl'              => __( 'Signed playback: changes how long a signed video’s tokens last (5 minutes to 24 hours).', 'cueflag' ),
			'cueflag_render_scope'           => __( 'Signed playback: names the scope an integration owns, such as a lesson.', 'cueflag' ),
		) );
		self::reference( __( 'Option', 'cueflag' ), array(
			'cueflag_ref_rotation' => __( 'A number, 1 by default. Raising it invalidates every reference at once.', 'cueflag' ),
		) );
		echo '<p>' . esc_html__( 'The plugin’s manual (docs/manual.md in its folder) has the full list, with examples.', 'cueflag' ) . '</p>';
	}

	/** @param array<string, string> $rows name => what it does */
	private static function reference( string $kind, array $rows ): void {
		echo '<table class="widefat striped" style="max-width:60em;margin-bottom:1.5em"><thead><tr><th scope="col" style="width:20em">' . esc_html( $kind ) . '</th><th scope="col">' . esc_html__( 'What it does', 'cueflag' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $name => $text ) {
			echo '<tr><th scope="row"><code>' . esc_html( $name ) . '</code></th><td>' . esc_html( $text ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function intro( string $text ): void {
		echo '<p>' . esc_html( $text ) . '</p>';
	}

	private static function help( string $text ): void {
		echo '<p class="description">' . esc_html( $text ) . '</p>';
	}

	/** A table of settings, under its heading when it has one. */
	private static function open_section( string $title = '' ): void {
		echo '' === $title ? '' : '<h2>' . esc_html( $title ) . '</h2>';
		echo '<table class="form-table" role="presentation">';
	}

	private static function close_section(): void {
		echo '</table>';
	}

	/** A row of checkboxes, named as a group for screen readers. */
	private static function open_group( string $title ): void {
		echo '<tr><th scope="row">' . esc_html( $title ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html( $title ) . '</legend>';
	}

	private static function close_group(): void {
		echo '</fieldset></td></tr>';
	}

	/**
	 * @param array<string, mixed>  $s
	 * @param array<string, string> $choices value => name
	 */
	private static function select( array $s, string $key, string $id, array $choices ): void {
		printf( '<select id="%s" name="%s[%s]">', esc_attr( $id ), esc_attr( Settings::OPTION ), esc_attr( $key ) );
		foreach ( $choices as $value => $name ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $s[ $key ], $value, false ), esc_html( $name ) );
		}
		echo '</select>';
	}

	/**
	 * @param array<string, mixed>  $s
	 * @param array<string, string> $choices value => name
	 */
	private static function select_row( array $s, string $key, string $id, string $label, array $choices, string $help = '' ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		self::select( $s, $key, $id, $choices );
		if ( '' !== $help ) {
			self::help( $help );
		}
		echo '</td></tr>';
	}

	/** admin_notices: a missing build, on the Plugins screen and Cueflag's settings page only. */
	public static function missing_build_notice(): void {
		if ( Assets::built() || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'settings_page_cueflag' ), true ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html( Assets::missing_build_message() ) . '</p></div>';
	}

	/**
	 * plugin_action_links_cueflag/cueflag.php: a Settings link on the Plugins screen, for those
	 * who can open the page.
	 *
	 * @param array<string|int, string> $links
	 */
	public static function action_links( array $links ): array {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return $links;
		}
		$settings = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'cueflag' ) . '</a>';
		return array_merge( array( $settings ), $links );
	}

	/**
	 * Signed playback's status, and the forms that save a key and test it (KeyForms). It shows at
	 * most the key ID's last four characters, never the key (R7).
	 */
	private static function signing_row( mixed $notice ): void {
		echo '<tr><th scope="row">' . esc_html__( 'Signed playback', 'cueflag' ) . '</th><td>';
		$signer = Tokens::signer(); // a cueflag_signer callback that throws is logged, not fatal
		if ( ! $signer && Tokens::failed() ) {
			// Signer::origin() and problem() describe the constants only: say what failed instead.
			echo '<p>' . esc_html__( 'A cueflag_signer callback failed: see the PHP error log.', 'cueflag' ) . '</p>';
		} elseif ( $signer ) {
			$from = match ( Mux\Signer::origin() ) {
				/* translators: %s: the last four characters of the Mux signing key's ID */
				'filter' => __( 'Ready. Signing key ID ending …%s, from a plugin', 'cueflag' ),
				/* translators: %s: the last four characters of the Mux signing key's ID */
				'saved'  => __( 'Ready. Signing key ID ending …%s, saved on this page', 'cueflag' ),
				/* translators: %s: the last four characters of the Mux signing key's ID */
				default  => __( 'Ready. Signing key ID ending …%s, from wp-config.php', 'cueflag' ),
			};
			echo '<p>' . esc_html( sprintf( $from, substr( $signer->kid(), -4 ) ) ) . '</p>';
			KeyForms::test_form( Keys::MUX_SIGNING );
		} elseif ( Keys::LOCKED === Mux\Signer::problem() ) {
			echo '<p>' . esc_html__( 'Not working: see below.', 'cueflag' ) . '</p>';
		} elseif ( Mux\Signer::KEY_ID === Mux\Signer::problem() && ! defined( Mux\Signer::KEY_ID ) ) {
			echo '<p>' . esc_html__( 'CUEFLAG_MUX_SIGNING_KEY_ID is missing from wp-config.php. Add the signing key’s ID from Mux, letters and digits.', 'cueflag' ) . '</p>';
		} elseif ( Mux\Signer::KEY === Mux\Signer::problem() && ! defined( Mux\Signer::KEY ) ) {
			echo '<p>' . esc_html__( 'CUEFLAG_MUX_SIGNING_KEY is missing from wp-config.php. Add the base64 private key exactly as Mux gave it.', 'cueflag' ) . '</p>';
		} elseif ( Mux\Signer::KEY_ID === Mux\Signer::problem() ) {
			echo '<p>' . esc_html__( 'The key ID in CUEFLAG_MUX_SIGNING_KEY_ID can’t be used. It’s the signing key’s ID from Mux, letters and digits.', 'cueflag' ) . '</p>';
		} elseif ( Mux\Signer::KEY === Mux\Signer::problem() ) {
			echo '<p>' . esc_html__( 'The key in CUEFLAG_MUX_SIGNING_KEY can’t be used. Paste the base64 private key exactly as Mux gave it.', 'cueflag' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Not set up. To play signed Mux videos, add your Mux signing key to wp-config.php (recommended):', 'cueflag' ) . '</p>';
			echo '<pre>' . esc_html( "define( 'CUEFLAG_MUX_SIGNING_KEY_ID', '…' );\ndefine( 'CUEFLAG_MUX_SIGNING_KEY', '…' );" ) . '</pre>';
		}
		KeyForms::show( Keys::MUX_SIGNING, $notice );
		echo '</td></tr>';
	}

	/**
	 * The Mux API's status, and the forms that save a token (KeyForms). It shows at most the token
	 * ID's last four characters, never the secret (R7), and never what Mux said.
	 * With a token it also says what the token may do, from the cache alone (a page load never asks
	 * Mux), and offers "Check again" (check_write_access()).
	 *
	 * @return bool whether the row's "Check again" button was printed, so the page adds its form
	 */
	private static function mux_api_row( mixed $notice ): bool {
		$button = false;
		echo '<tr><th scope="row">' . esc_html__( 'Mux API', 'cueflag' ) . '</th><td>';
		$credentials = Mux\Credentials::from_config(); // a callback that throws is logged, not fatal
		$problem     = Mux\Credentials::problem();
		if ( ! $credentials && Mux\Credentials::failed() ) {
			echo '<p>' . esc_html__( 'A cueflag_mux_credentials callback failed: see the PHP error log.', 'cueflag' ) . '</p>';
		} elseif ( $credentials ) {
			$text = match ( Mux\Credentials::origin() ) {
				/* translators: %s: the last four characters of the Mux access token's ID */
				'filter' => __( 'Configured (token …%s, from a filter).', 'cueflag' ),
				/* translators: %s: the last four characters of the Mux access token's ID */
				'saved'  => __( 'Configured (token …%s, saved on this page).', 'cueflag' ),
				/* translators: %s: the last four characters of the Mux access token's ID */
				default  => __( 'Configured (token …%s).', 'cueflag' ),
			};
			echo '<p>' . esc_html( sprintf( $text, $credentials->hint() ) ) . '</p>';
			echo '<p>' . esc_html( match ( Mux\Client::known_write_access() ) {
				'yes'   => __( 'Read and Write: captions can be added and videos uploaded from the block editor.', 'cueflag' ),
				'no'    => __( 'Read only: replace the token with a Read and Write one to add captions or upload video from WordPress.', 'cueflag' ),
				default => __( 'Couldn’t tell yet.', 'cueflag' ),
			} ) . ' <button type="submit" form="cueflag-check-access" class="button">' . esc_html__( 'Check again', 'cueflag' ) . '</button></p>';
			// Beside the button, not a .notice: some admin plugins move those out of sight.
			if ( 'access_checked' === $notice ) {
				self::result( 'cueflag-access-result', 'info', __( 'Checked with Mux. The answer is kept for 12 hours.', 'cueflag' ) );
			} elseif ( 'access_unknown' === $notice ) {
				self::result( 'cueflag-access-result', 'warning', __( 'Mux didn’t give a clear answer. Try again in a few minutes.', 'cueflag' ) );
			} elseif ( 'access_refused' === $notice ) {
				self::result( 'cueflag-access-result', 'error', __( 'Mux refuses this token. Check the ID and the secret, and that the token hasn’t been deleted at Mux.', 'cueflag' ) );
			}
			$button = true;
		} elseif ( Keys::LOCKED === $problem ) {
			echo '<p>' . esc_html__( 'Not working: see below.', 'cueflag' ) . '</p>';
		} elseif ( Mux\Credentials::TOKEN_ID === $problem && ! defined( Mux\Credentials::TOKEN_ID ) ) {
			echo '<p>' . esc_html__( 'CUEFLAG_MUX_TOKEN_ID is missing from wp-config.php. Add the access token’s ID from Mux.', 'cueflag' ) . '</p>';
		} elseif ( Mux\Credentials::TOKEN_SECRET === $problem && ! defined( Mux\Credentials::TOKEN_SECRET ) ) {
			echo '<p>' . esc_html__( 'CUEFLAG_MUX_TOKEN_SECRET is missing from wp-config.php. Add the secret key Mux showed when the access token was made.', 'cueflag' ) . '</p>';
		} elseif ( Mux\Credentials::TOKEN_ID === $problem ) {
			echo '<p>' . esc_html__( 'The ID in CUEFLAG_MUX_TOKEN_ID can’t be used. It’s the access token’s ID from Mux.', 'cueflag' ) . '</p>';
		} elseif ( Mux\Credentials::TOKEN_SECRET === $problem ) {
			echo '<p>' . esc_html__( 'The secret in CUEFLAG_MUX_TOKEN_SECRET can’t be used. Paste the secret key exactly as Mux showed it.', 'cueflag' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Not configured (optional: the picker, signed detection, and durations for seconds-watched completion need it).', 'cueflag' ) . '</p>';
			echo '<p>' . esc_html__( 'In Mux, create an access token for the environment that holds your videos. Mux Video: Read is enough to play and browse; choose Read and Write to add or delete captions or upload video from WordPress. Add it to wp-config.php:', 'cueflag' ) . '</p>';
			echo '<pre>' . esc_html( "define( 'CUEFLAG_MUX_TOKEN_ID', '…' );\ndefine( 'CUEFLAG_MUX_TOKEN_SECRET', '…' );" ) . '</pre>';
		}
		KeyForms::show( Keys::MUX_TOKEN, $notice );
		echo '</td></tr>';
		return $button;
	}

	/**
	 * What the upload dialog in the block editor starts with, the largest file, and the captions language
	 * both the upload and the Captions panel suggest. Site-wide only: no block or shortcode changes them.
	 *
	 * @param array  $s      the settings
	 * @param string $option the form's option name, already escaped
	 */
	private static function upload_rows( array $s, string $option ): void {
		$signing = null !== Mux\Signer::from_config();
		echo '<tr><th scope="row"><label for="cueflag-upload-policy">' . esc_html__( 'Playback for uploaded videos', 'cueflag' ) . '</label></th><td>';
		printf( '<select id="cueflag-upload-policy" name="%s[upload_policy]">', $option ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above
		printf( '<option value="public"%s>%s</option>', selected( $s['upload_policy'], 'public', false ), esc_html__( 'Public', 'cueflag' ) );
		printf(
			'<option value="signed"%s%s>%s</option>',
			selected( $s['upload_policy'], 'signed', false ),
			$signing ? '' : ' disabled', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a literal
			esc_html__( 'Signed', 'cueflag' )
		);
		echo '</select>';
		if ( ! $signing ) {
			echo '<p class="description">' . esc_html__( 'Needs a signing key (see Signed playback).', 'cueflag' ) . '</p>';
		}
		echo '</td></tr>';

		self::select_row( $s, 'upload_quality', 'cueflag-upload-quality', __( 'Quality for uploaded videos', 'cueflag' ), array(
			'basic' => __( 'Basic', 'cueflag' ),
			'plus'  => __( 'Plus', 'cueflag' ),
		) );

		self::open_group( __( 'Upload options', 'cueflag' ) );
		self::checkbox( $s, 'upload_mp4', __( 'Ask Mux for an MP4 copy of each uploaded video', 'cueflag' ) );
		self::checkbox( $s, 'upload_captions', __( 'Ask Mux to generate captions for each uploaded video', 'cueflag' ) );
		self::help( __( 'Generated captions start in the default captions language below.', 'cueflag' ) );
		self::close_group();

		echo '<tr><th scope="row"><label for="cueflag-upload-max-gb">' . esc_html__( 'Largest video upload', 'cueflag' ) . '</label></th><td>';
		printf(
			'<input type="number" id="cueflag-upload-max-gb" name="%s[upload_max_gb]" value="%s" min="1" max="1000" step="1" class="small-text"> %s',
			$option, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above
			esc_attr( (string) $s['upload_max_gb'] ),
			esc_html__( 'GB', 'cueflag' )
		);
		echo '<p class="description">' . esc_html__( 'From 1 to 1000. The browser checks the file’s size before sending anything. The file goes straight to Mux, so Cueflag can’t check its bytes.', 'cueflag' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="cueflag-captions-language">' . esc_html__( 'Default captions language', 'cueflag' ) . '</label></th><td>';
		printf(
			'<input type="text" id="cueflag-captions-language" name="%s[captions_language]" value="%s" maxlength="12" class="small-text" spellcheck="false" autocapitalize="off">',
			$option, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above
			esc_attr( $s['captions_language'] )
		);
		self::help( __( 'The language the Captions panel suggests for a captions file it can’t tell the language of: a language code, for example en or pt-BR. It starts as the site’s language.', 'cueflag' ) );
		echo '</td></tr>';
	}

	/**
	 * The post types whose posts get Cueflag's video fields (Integrations\Acf). Only with ACF: without
	 * it nothing is posted, so the stored choice is kept.
	 *
	 * @param array  $s      the settings
	 * @param string $option the form's option name, already escaped
	 */
	private static function fields_row( array $s, string $option ): void {
		echo '<tr><th scope="row">' . esc_html__( 'Post types', 'cueflag' ) . '</th><td>';
		if ( ! Integrations\Acf::active() ) {
			echo '<p>' . esc_html__( 'With Advanced Custom Fields active, Cueflag can add a video box to the post types you choose, for a player in a page template.', 'cueflag' ) . '</p></td></tr>';
			return;
		}
		echo '<fieldset><legend>' . esc_html__( 'Add a “Cueflag video” box to:', 'cueflag' ) . '</legend>';
		printf( '<input type="hidden" name="%s[acf_post_types][]" value="">', $option ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. So that none ticked arrives as none, not as "not on this form"
		foreach ( self::field_post_types( $s['acf_post_types'] ) as $type => $label ) {
			printf(
				'<label><input type="checkbox" name="%s[acf_post_types][]" value="%s"%s> %s <code>%s</code></label><br>',
				$option, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above
				esc_attr( $type ),
				checked( in_array( $type, $s['acf_post_types'], true ), true, false ),
				esc_html( $label ),
				esc_html( $type )
			);
		}
		echo '<p class="description">' . esc_html__( 'Each post of these types gets a box in the block editor to upload or pick its Mux video, and to add its cue points file. Nothing changes for visitors until a player reads the fields: in the type’s page template (a Kadence element, say), add a Cueflag Player, and under “Custom fields” choose “Use the post’s Cueflag fields”. Unticking a type hides the box and keeps what was filled in.', 'cueflag' ) . '</p></fieldset></td></tr>';
	}

	/**
	 * Post types a visitor can open and the block editor can edit, but Kadence's elements (templates), by
	 * name; and any chosen one that isn't registered now, so that saving the page doesn't drop it.
	 *
	 * @param list<string> $chosen
	 * @return array<string, string> name => label
	 */
	private static function field_post_types( array $chosen ): array {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true, 'show_in_rest' => true ), 'objects' ) as $type ) {
			if ( 'kadence_element' !== $type->name && is_post_type_viewable( $type ) && post_type_supports( $type->name, 'editor' ) ) {
				$out[ $type->name ] = (string) $type->labels->name;
			}
		}
		foreach ( array_diff( $chosen, array_keys( $out ) ) as $name ) {
			$out[ $name ] = __( '(not available now)', 'cueflag' );
		}
		return $out;
	}

	/**
	 * admin_post_cueflag_check_write_access: the Mux API row's "Check again". POST only, with its
	 * nonce, for someone who can open the page. It forgets what Client::write_access() learned and
	 * asks Mux once (the probe is a POST to Mux, so this is the only place outside the captions
	 * panel's list that may), then goes back to the page with a fixed notice: nothing Mux said.
	 */
	public static function check_write_access(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with one word
			wp_die( esc_html__( 'This request isn’t supported.', 'cueflag' ), '', array( 'response' => 405 ) );
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'cueflag' ), '', array( 'response' => 403 ) );
			return;
		}
		check_admin_referer( self::CHECK_ACCESS );
		$notice = array( 'refused' => 'access_refused', 'no_answer' => 'access_unknown' )[ self::ask_access() ] ?? 'access_checked';
		wp_safe_redirect( add_query_arg( 'cueflag_notice', $notice, self::url( 'mux' ) ) );
		( self::$stop ?? static function (): never {
			exit;
		} )();
	}

	/**
	 * Forgets what is known of the Mux token and asks Mux: 'read_write', 'read_only', 'refused' or
	 * 'no_answer'. For a request made to find out, never a page load (Client::write_access()).
	 */
	public static function ask_access(): string {
		Mux\Client::forget_write_access();
		return match ( Mux\Client::write_access() ) {
			'yes'   => 'read_write',
			'no'    => 'read_only',
			default => Mux\Client::refused() ? 'refused' : 'no_answer',
		};
	}

	/**
	 * A colour input takes only #rrggbb, in lower case; anything else shows (and saves) as black.
	 * So a saved #rgb (set from WP-CLI, say) is spelled out, and '' shows as black, with the
	 * "skin default" box ticked.
	 */
	private static function color_input_value( string $hex ): string {
		$hex = strtolower( $hex );
		if ( preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/D', $hex, $m ) ) {
			return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		return preg_match( '/^#[0-9a-f]{6}$/D', $hex ) ? $hex : '#000000';
	}

	/** @param array<string, mixed> $s */
	private static function checkbox( array $s, string $key, string $label ): void {
		printf(
			// The hidden 0 makes an unticked box arrive as '0': Settings::sanitize() reads an absent key as "not on this form".
			'<input type="hidden" name="%1$s[%2$s]" value="0"><label><input type="checkbox" name="%1$s[%2$s]" value="1"%3$s> %4$s</label><br>',
			esc_attr( Settings::OPTION ),
			esc_attr( $key ),
			checked( $s[ $key ], true, false ),
			esc_html( $label )
		);
	}
}
