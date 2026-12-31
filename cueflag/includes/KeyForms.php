<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Saving, replacing and removing a key on Settings → Cueflag (Keys stores it), and testing it. Each
 * service has its own form, outside the page's settings form, so a key is never among the settings.
 *
 * A key goes one way: what is typed is never printed again, not even after a mistake, and the page
 * shows at most four characters. The answers are fixed sentences, never a service's own words. Only
 * someone who may open the page (manage_options), with the form's nonce, by POST.
 */
final class KeyForms {
	/** admin-post.php's actions. Each form's nonce also names its service. */
	public const SAVE   = 'cueflag_save_key';
	public const REMOVE = 'cueflag_remove_key';
	public const TEST   = 'cueflag_test_key';

	private const CAPABILITY = 'manage_options';
	private const MAX        = 16384; // a 4096-bit key's base64 PEM is about 4.4 KB

	/** The settings tab each service is on. */
	private const TABS = array(
		Keys::MUX_TOKEN   => 'mux',
		Keys::MUX_SIGNING => 'mux',
		Keys::BUNNY_API   => 'sources',
		Keys::BUNNY_TOKEN => 'sources',
	);

	/** The constants that beat a saved key. */
	private const CONSTANTS = array(
		Keys::MUX_TOKEN   => array( Mux\Credentials::TOKEN_ID, Mux\Credentials::TOKEN_SECRET ),
		Keys::MUX_SIGNING => array( Mux\Signer::KEY_ID, Mux\Signer::KEY ),
		Keys::BUNNY_API   => array( Bunny\Credentials::KEY ),
		Keys::BUNNY_TOKEN => array( Bunny\Signer::KEY ),
	);

	/** Test hook: replaces the exit after a redirect. */
	public static ?\Closure $stop = null;

	/** Whether wp-config.php has any part of the service's key: then a saved one isn't used. */
	public static function in_config( string $service ): bool {
		return array() !== array_filter( self::CONSTANTS[ $service ], 'defined' );
	}

	/** Whether a plugin supplies the service's key through its filter: then neither wp-config.php's nor a saved one is used. */
	private static function in_filter( string $service ): bool {
		return match ( $service ) { // a callback that threw was meant to be the one
			Keys::MUX_TOKEN   => Mux\Credentials::failed() || 'filter' === Mux\Credentials::origin(),
			Keys::MUX_SIGNING => Mux\Signer::failed() || 'filter' === Mux\Signer::origin(),
			Keys::BUNNY_API   => Bunny\Credentials::from_filter() || 'filter' === Bunny\Credentials::problem(),
			Keys::BUNNY_TOKEN => Bunny\Signer::failed() || 'filter' === Bunny\Signer::origin(),
		};
	}

	/** What a service's row ends with: the answer to what was just done, and the forms that make sense now. */
	public static function show( string $service, mixed $notice ): void {
		self::answer( $service, $notice );
		$saved = Keys::saved( $service );
		$filter = self::in_filter( $service );
		if ( $filter || self::in_config( $service ) ) {
			if ( $filter ) {
				echo '<p>' . esc_html__( 'A plugin on this site supplies this key, so it can’t be saved here.', 'cueflag' ) . '</p>';
			}
			if ( $saved ) {
				echo '<p>' . esc_html( $filter
					? __( 'A key is saved on this page too. It isn’t used, because the plugin’s comes first.', 'cueflag' )
					: __( 'A key is saved on this page too. It isn’t used, because wp-config.php comes first.', 'cueflag' ) ) . '</p>';
				self::remove_form( $service );
			}
			return;
		}
		Keys::read( $service, $locked );
		if ( $locked ) {
			echo '<p><strong>' . esc_html__( 'The key saved here can’t be read any more, because this site’s security keys in wp-config.php changed (or the site was copied). Save it again.', 'cueflag' ) . '</strong></p>';
		} elseif ( $saved ) {
			/* translators: %s: the last four characters of a saved key, or of its ID */
			echo '<p>' . esc_html( sprintf( __( 'Saved on this page, ending in %s.', 'cueflag' ), Keys::hint( $service ) ) ) . '</p>';
		}
		$why = Keys::unavailable();
		if ( '' !== $why ) {
			echo '<p>' . esc_html( 'salts' === $why
				? __( 'A key can’t be saved on this page, because wp-config.php has no security keys of its own (AUTH_KEY and AUTH_SALT) to encrypt it with. Add those, or add the key to wp-config.php.', 'cueflag' )
				: __( 'A key can’t be saved on this page, because this server has no encryption for it (PHP’s sodium). Add it to wp-config.php.', 'cueflag' ) ) . '</p>';
		} else {
			self::save_form( $service, $saved, $locked );
		}
		if ( $saved ) {
			self::remove_form( $service );
		}
	}

	private static function save_form( string $service, bool $saved, bool $open ): void {
		echo '<details' . ( $open ? ' open' : '' ) . '><summary>' . esc_html( $saved ? __( 'Replace the saved key', 'cueflag' ) : __( 'Save it on this page instead', 'cueflag' ) ) . '</summary>';
		echo '<ol>';
		foreach ( self::guide( $service ) as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol>';
		self::open_form( self::SAVE, $service );
		foreach ( self::fields( $service ) as $part => $label ) {
			$id = "cueflag-key-$service-$part";
			echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><br>';
			if ( Keys::MUX_SIGNING === $service && 'secret' === $part ) {
				printf( '<textarea class="large-text code" rows="4" id="%s" name="cueflag_key[%s]" required autocomplete="off" autocapitalize="off" spellcheck="false"></textarea></p>', esc_attr( $id ), esc_attr( $part ) );
			} else {
				printf( '<input type="%s" class="regular-text" id="%s" name="cueflag_key[%s]" required autocomplete="%s" autocapitalize="off" spellcheck="false"></p>', 'id' === $part ? 'text' : 'password', esc_attr( $id ), esc_attr( $part ), 'id' === $part ? 'off' : 'new-password' );
			}
		}
		if ( ! is_ssl() ) {
			echo '<p><strong>' . esc_html__( 'This page isn’t on https, so a key sent from it could be read on the way.', 'cueflag' ) . '</strong></p>';
		}
		echo '<p class="description">' . esc_html__( 'It is encrypted in the database with this site’s security keys, and never shown again. That protects it if only a copy of the database gets out. It doesn’t protect it from someone who can also read this site’s files, so wp-config.php stays the safer place. Keep your own copy too: if this site’s security keys ever change, you will be asked for it again.', 'cueflag' ) . '</p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save key', 'cueflag' ) . '</button></p></form></details>';
	}

	private static function remove_form( string $service ): void {
		echo '<details><summary>' . esc_html__( 'Remove the saved key', 'cueflag' ) . '</summary>';
		if ( ! self::in_config( $service ) && ! self::in_filter( $service ) ) {
			echo '<p>' . esc_html( array(
				Keys::MUX_TOKEN   => __( 'Without it, Mux videos can’t be browsed, uploaded, or captioned from WordPress, and Cueflag can’t look up which ones are signed: a signed video whose block doesn’t have “Signed playback” ticked stops playing. Others go on.', 'cueflag' ),
				Keys::MUX_SIGNING => __( 'Without it, signed Mux videos stop playing on this site.', 'cueflag' ),
				Keys::BUNNY_API   => __( 'Without it, Bunny videos can’t be browsed or uploaded from WordPress. Players go on working.', 'cueflag' ),
				Keys::BUNNY_TOKEN => __( 'Without it, videos in a private Bunny library stop playing on this site.', 'cueflag' ),
			)[ $service ] ) . '</p>';
		}
		self::open_form( self::REMOVE, $service );
		echo '<p><button type="submit" class="button">' . esc_html__( 'Remove key', 'cueflag' ) . '</button> <span class="description">' . esc_html__( 'The key itself stays valid at the service until you delete it there.', 'cueflag' ) . '</span></p></form></details>';
	}

	/** "Test", for a signing key: wherever it comes from. */
	public static function test_form( string $service ): void {
		self::open_form( self::TEST, $service );
		echo '<p><button type="submit" class="button">' . esc_html__( 'Test', 'cueflag' ) . '</button></p></form>';
	}

	private static function open_form( string $action, string $service ): void {
		printf(
			'<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="service" value="%s"><input type="hidden" name="_wpnonce" value="%s">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $action ),
			esc_attr( $service ),
			esc_attr( wp_create_nonce( $action . '_' . $service ) )
		);
	}

	/** @return array<string, string> part => label */
	private static function fields( string $service ): array {
		return match ( $service ) {
			Keys::MUX_TOKEN   => array( 'id' => __( 'Access token ID', 'cueflag' ), 'secret' => __( 'Secret key', 'cueflag' ) ),
			Keys::MUX_SIGNING => array( 'id' => __( 'Signing key ID', 'cueflag' ), 'secret' => __( 'Private key (base64, or the .pem file’s text)', 'cueflag' ) ),
			Keys::BUNNY_API   => array( 'secret' => __( 'Library API key', 'cueflag' ) ),
			Keys::BUNNY_TOKEN => array( 'secret' => __( 'URL Token Authentication Key', 'cueflag' ) ),
		};
	}

	/** @return list<string> where to find the key, and the least it needs to be allowed */
	private static function guide( string $service ): array {
		return match ( $service ) {
			Keys::MUX_TOKEN   => array(
				__( 'In Mux’s dashboard, open Settings, then Access Tokens, and generate a new token for the environment that holds your videos.', 'cueflag' ),
				__( 'Under Mux Video, choose Read. Add Write only to upload videos or change captions from WordPress. It needs nothing else.', 'cueflag' ),
				__( 'Copy the ID and the secret here. Mux shows the secret only once.', 'cueflag' ),
			),
			Keys::MUX_SIGNING => array(
				__( 'In Mux’s dashboard, open Settings, then Signing Keys, and generate a new key for Video, in the environment that holds your videos.', 'cueflag' ),
				__( 'Copy its ID and the private key here. Mux shows the private key only once.', 'cueflag' ),
			),
			Keys::BUNNY_API   => array(
				__( 'In Bunny’s dashboard, open Stream, then your library, then API.', 'cueflag' ),
				__( 'Copy the library’s Read-Only API key, or its full API key to upload from WordPress. Not your account’s API key.', 'cueflag' ),
				__( 'Save the library ID and the pull zone above too.', 'cueflag' ),
			),
			Keys::BUNNY_TOKEN => array(
				__( 'In Bunny’s dashboard, open CDN, then the library’s pull zone, then Security, then Token Authentication, and turn it on.', 'cueflag' ),
				__( 'Copy the URL Token Authentication Key here.', 'cueflag' ),
				__( 'Save the pull zone above too, then use Check below.', 'cueflag' ),
			),
		};
	}

	/** The fixed answers: nothing else from the query string is printed. */
	private static function answer( string $service, mixed $notice ): void {
		$prefix = 'key_' . $service . '_';
		if ( ! is_string( $notice ) || ! str_starts_with( $notice, $prefix ) ) {
			return;
		}
		$text = array(
			'saved'       => array( 'success', Keys::BUNNY_TOKEN === $service ? __( 'Saved. Use Check below to try it.', 'cueflag' ) : __( 'Saved.', 'cueflag' ) ),
			'removed'     => array( 'success', __( 'Removed.', 'cueflag' ) ),
			'bad_id'      => array( 'error', __( 'Nothing was saved: that isn’t the key’s ID. Check that the ID and the secret aren’t swapped, and paste them again.', 'cueflag' ) ),
			'bad_secret'  => array( 'error', Keys::MUX_SIGNING === $service
				? __( 'Nothing was saved: that isn’t a private RSA key. Paste the base64 private key exactly as Mux gave it.', 'cueflag' )
				: __( 'Nothing was saved: that doesn’t look like the key. Paste it exactly as the service shows it, without spaces.', 'cueflag' ) ),
			'failed'      => array( 'error', __( 'Nothing was saved: the key couldn’t be encrypted and stored.', 'cueflag' ) ),
			'read_write'  => array( 'success', __( 'Connected, with Read and Write.', 'cueflag' ) ),
			'read_only'   => array( 'success', __( 'Connected, read only: enough to play and browse.', 'cueflag' ) ),
			'refused'     => array( 'error', Keys::MUX_TOKEN === $service
				? __( 'Nothing was saved: Mux refuses this token. Check the ID and the secret, and that the token hasn’t been deleted at Mux.', 'cueflag' )
				: __( 'Nothing was saved: Bunny refuses this key for the library ID above.', 'cueflag' ) ),
			'kept'        => array( 'error', __( 'Nothing was changed: Mux refuses links signed with the new key, so the one saved before is still in use. Check that the ID belongs to this private key, and that both are from the environment that holds your videos. To save it anyway, remove the saved key first.', 'cueflag' ) ),
			'kept_unsure' => array( 'warning', __( 'Nothing was changed: the service didn’t give a clear answer about the new key, so the one saved before is still in use. Try again in a few minutes, or remove the saved key first to save this one untried.', 'cueflag' ) ),
			'saved_unsure' => array( 'warning', __( 'Saved, but not tried: the service didn’t give a clear answer.', 'cueflag' ) ),
			'untried'     => array( 'info', __( 'Saved, but not tried: that needs the Mux API above, and a signed video among your newest ones.', 'cueflag' ) ),
			'saved_wrong' => array( 'warning', __( 'Saved, but Mux refuses links signed with this key. Check that the ID belongs to this private key, and that both are from the environment that holds your videos.', 'cueflag' ) ),
			'plays'       => array( 'success', __( 'It works: Mux plays one of your signed videos with it.', 'cueflag' ) ),
			'wrong'       => array( 'error', __( 'Mux refuses links signed with this key. Check that the ID belongs to this private key, and that both are from the environment that holds your videos.', 'cueflag' ) ),
			'no_token'    => array( 'info', __( 'To test it, set up the Mux API above too: Cueflag then finds a signed video to try.', 'cueflag' ) ),
			'no_video'    => array( 'info', __( 'There is no signed video to test it with among your newest Mux videos.', 'cueflag' ) ),
			'browses'     => array( 'success', __( 'Connected to the library.', 'cueflag' ) ),
			'incomplete'  => array( 'info', __( 'Saved. Add the library ID and the pull zone above to use it.', 'cueflag' ) ),
			'no_answer'   => array( 'warning', __( 'The service didn’t give a clear answer. Try again in a few minutes.', 'cueflag' ) ),
		)[ substr( $notice, strlen( $prefix ) ) ] ?? null;
		if ( $text ) {
			Admin::result( "cueflag-key-$service-result", $text[0], $text[1] );
		}
	}

	/** admin_post_cueflag_save_key */
	public static function save(): void {
		$posted = $_POST['cueflag_key'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- allowed() checks the nonce before it is used; parts() takes only what the service's own rules accept
		unset( $_POST['cueflag_key'], $_REQUEST['cueflag_key'] ); // out of reach of whatever logs a request later in it, a refused one too
		$service = self::allowed( self::SAVE );
		if ( null === $service ) {
			return;
		}
		if ( self::in_config( $service ) || self::in_filter( $service ) ) {
			self::back( $service, 'failed' ); // the page offers no form for this
			return;
		}
		$parts = self::parts( $service, $posted );
		unset( $posted );
		if ( is_string( $parts ) ) {
			self::back( $service, $parts );
			return;
		}
		// Tried before it is saved: a key the service refuses never takes the place of one that works.
		$word = self::try_out( $service, $parts );
		// Refused links are less certain than a refused token (Mux may limit where that video plays), and no clear answer says
		// nothing either way: then it is still saved, but only where there is no key to lose.
		$there = null !== Keys::read( $service );
		$word  = match ( $word ) {
			'wrong'     => $there ? 'kept' : 'saved_wrong',
			'no_answer' => $there ? 'kept_unsure' : 'saved_unsure',
			default     => $word,
		};
		if ( ! in_array( $word, array( 'refused', 'kept', 'kept_unsure' ), true ) && ! Keys::save( $service, $parts ) ) {
			$word = 'failed';
		}
		unset( $parts );
		self::forget();
		self::back( $service, $word );
	}

	/**
	 * test_word() for a key that isn't saved: the classes get it from their own filters, for as long as this takes.
	 *
	 * @param array<string, string> $parts
	 */
	private static function try_out( string $service, #[\SensitiveParameter] array $parts ): string {
		$library = Settings::get()['bunny_library'];
		if ( Keys::BUNNY_API === $service && '' === $library ) {
			return 'incomplete';
		}
		[ $filter, $candidate ] = match ( $service ) {
			Keys::MUX_TOKEN   => array( 'cueflag_mux_credentials', static fn() => new Mux\Credentials( $parts['id'], $parts['secret'] ) ),
			Keys::MUX_SIGNING => array( 'cueflag_signer', static fn() => new Mux\Signer( $parts['id'], Mux\Signer::parse_key( $parts['secret'] ) ) ),
			Keys::BUNNY_API   => array( 'cueflag_bunny_credentials', static fn() => new Bunny\Credentials( $library, $parts['secret'] ) ),
			Keys::BUNNY_TOKEN => array( 'cueflag_bunny_signer', static fn() => new Bunny\Signer( $parts['secret'] ) ),
		};
		self::forget();
		add_filter( $filter, $candidate, PHP_INT_MAX );
		try {
			return self::test_word( $service, true );
		} finally {
			remove_filter( $filter, $candidate, PHP_INT_MAX );
			self::forget();
		}
	}

	/** Forgets what was read of the keys in this request. */
	private static function forget(): void {
		Mux\Credentials::reset();
		Mux\Signer::reset();
		Bunny\Credentials::reset();
		Bunny\Signer::reset();
	}

	/** admin_post_cueflag_remove_key */
	public static function remove(): void {
		$service = self::allowed( self::REMOVE );
		if ( null !== $service ) {
			Keys::remove( $service );
			self::back( $service, 'removed' );
		}
	}

	/** admin_post_cueflag_test_key */
	public static function test(): void {
		$service = self::allowed( self::TEST );
		if ( null !== $service ) {
			self::back( $service, self::test_word( $service, false ) );
		}
	}

	/** The service the form is for, once the request is one this person may make; null after refusing it. */
	private static function allowed( string $action ): ?string {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with one word
			wp_die( esc_html__( 'This request isn’t supported.', 'cueflag' ), '', array( 'response' => 405 ) );
			return null;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'cueflag' ), '', array( 'response' => 403 ) );
			return null;
		}
		$service = $_POST['service'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- compared with the list; the nonce, checked next, names it
		if ( ! is_string( $service ) || ! isset( Keys::PARTS[ $service ] ) ) {
			wp_die( esc_html__( 'This request isn’t supported.', 'cueflag' ), '', array( 'response' => 400 ) );
			return null;
		}
		check_admin_referer( $action . '_' . $service );
		return $service;
	}

	/**
	 * What was posted, as the service's parts, or the word for what is wrong with it.
	 *
	 * @return array<string, string>|string
	 */
	private static function parts( string $service, #[\SensitiveParameter] mixed $posted ): array|string {
		$parts = array();
		foreach ( Keys::PARTS[ $service ] as $part ) {
			$value = is_array( $posted ) ? $posted[ $part ] ?? null : null;
			$value = is_string( $value ) && strlen( $value ) <= self::MAX ? trim( wp_unslash( $value ) ) : '';
			if ( '' === $value ) {
				return 'bad_' . $part;
			}
			$parts[ $part ] = $value;
		}
		$fine = match ( $service ) {
			Keys::MUX_TOKEN   => Mux\Credentials::check( $parts['id'], $parts['secret'] ),
			Keys::MUX_SIGNING => Mux\Signer::check( $parts['id'], $parts['secret'] ),
			Keys::BUNNY_API   => Bunny\Credentials::check( $parts['secret'] ),
			Keys::BUNNY_TOKEN => Bunny\Signer::check( $parts['secret'] ),
		};
		return '' === $fine ? $parts : 'bad_' . $fine;
	}

	/** Tries the key, and says how it went in one of answer()'s words. */
	private static function test_word( string $service, bool $new ): string {
		switch ( $service ) {
			case Keys::MUX_TOKEN:
				return Admin::ask_access();
			case Keys::MUX_SIGNING:
				$word = self::signing_word();
				return $new && in_array( $word, array( 'no_token', 'no_video' ), true ) ? 'untried' : $word;
			case Keys::BUNNY_API:
				if ( ! Bunny\Credentials::from_config() ) {
					return 'incomplete';
				}
				Bunny\Client::forget_page(); // what the key before could see says nothing about this one
				$list = Bunny\Client::videos( 1, '' );
				return $list instanceof \WP_Error ? ( 'unauthorized' === $list->get_error_code() ? 'refused' : 'no_answer' ) : 'browses';
		}
		return 'saved'; // Bunny's token key: Check, beside it, asks about a video
	}

	/** Signs a link to one of the site's own signed videos, and asks Mux for it. */
	private static function signing_word(): string {
		$signer = Tokens::signer();
		if ( ! $signer ) {
			return 'no_answer';
		}
		if ( ! Mux\Credentials::from_config() ) {
			return 'no_token';
		}
		$list = Mux\Client::assets();
		if ( $list instanceof \WP_Error ) {
			return 'no_answer';
		}
		foreach ( $list['items'] as $asset ) {
			foreach ( 'ready' === $asset['status'] ? $asset['playback_ids'] : array() as $playback ) {
				if ( 'signed' !== $playback['policy'] ) {
					continue;
				}
				try {
					$token = $signer->token( $playback['id'], 'v', time() + 5 * MINUTE_IN_SECONDS );
				} catch ( \Throwable $e ) {
					unset( $e );
					return 'wrong';
				}
				// As a visitor's browser asks: with this site as the referrer, for a video limited to some domains.
				return match ( Fetch::get( 'https://stream.mux.com/' . $playback['id'] . '.m3u8?token=' . $token, 1048576, home_url( '/' ) )['status'] ) {
					200      => 'plays',
					401, 403 => 'wrong',
					default  => 'no_answer',
				};
			}
		}
		return 'no_video';
	}

	private static function back( string $service, string $word ): void {
		$url = add_query_arg( 'cueflag_notice', 'key_' . $service . '_' . $word, admin_url( 'options-general.php?page=cueflag&tab=' . self::TABS[ $service ] ) );
		wp_safe_redirect( $url . '#cueflag-key-' . $service . '-result' );
		( self::$stop ?? static function (): never {
			exit;
		} )();
	}
}
