<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Dynamic content: a player's values from the current post's custom fields (ACF or plain post meta)
 * and from the post itself. `$args['fields']` maps an argument to a source: a field's name, or
 * "post:title", "post:author", "post:date" (for `title`) and "post:featured_image" (for `poster`).
 *
 * A field's value replaces the typed one; the typed one stands when the field is empty, refused or
 * holds something that can't be one. It is no more trusted than a typed value, and goes through the
 * same validation after this (Resolver, Sources, Chapters).
 *
 * What may be read. The names are an author's input, and post meta holds secrets (a stream key, say)
 * that a title would print. So:
 * - only the post the render belongs to (Context::post_id()): content can't name another;
 * - only when this viewer may see that post (Access::post_visible());
 * - in a post's own content, only when the content's author may edit the post read (a query block
 *   there can show other people's posts), and the author of a synced pattern in it too. A Kadence
 *   element, a block widget or a block theme's template is written by someone who manages the site, and
 *   may read any post it is shown on. Content of unknown origin reads nothing (Origin);
 * - never in WordPress's block renderer route, where anyone who writes posts supplies the block;
 * - never a protected key ("_…"), an ACF password field, or an ACF field whose "Allow Access to Value in
 *   Editor UI" is off (`allow_in_bindings`, which ACF's own shortcode and bindings follow). A
 *   "Cueflag video" field has no such switch: a player is all it is for.
 *   `cueflag_field_allowed` can refuse more, and can't allow these.
 */
final class Fields {
	/** The arguments a source can fill. */
	public const ARGUMENTS = array( 'playback_id', 'title', 'poster', 'transcript', 'chapters', 'captions', 'signed', 'autoplay', 'loop' );

	/** What describes the post's own video, and so goes when the default video plays instead. */
	private const OF_THE_VIDEO = array( 'transcript', 'chapters', 'captions', 'signed', 'autoplay', 'loop' );

	/** The other way round: the player's own choices for its default video, never carried to a post's. */
	private const OF_THE_DEFAULT = array( 'autoplay', 'loop' );

	/** The post's own data, by the argument it can fill. */
	public const POST_DATA = array(
		'title'  => array( 'post:title', 'post:author', 'post:date' ),
		'poster' => array( 'post:featured_image' ),
	);

	/** Cueflag's own optional fields (Integrations\Acf), and the post data that stands in when one is empty. */
	private const ELSE_POST_DATA = array(
		Integrations\Acf::TITLE  => 'post:title',
		Integrations\Acf::POSTER => 'post:featured_image',
	);

	/** What follows a signed video's playback ID in a "Cueflag video" field (Integrations\AcfVideoField). */
	public const SIGNED = ' signed';

	private const NAME = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,190}$/D';

	/** A repeater row's columns, tried in order. */
	private const TIME_COLUMNS  = array( 'time', 'start', 'start_time', 'timestamp' );
	private const TITLE_COLUMNS = array( 'title', 'name', 'label', 'chapter' );

	/**
	 * $args with its fields read.
	 *
	 * @param array $args    a player's (a transcript's source is its `transcript` here too)
	 * @param int   $post_id Context::post_id( $args )
	 */
	public static function fill( array $args, int $post_id ): array {
		$fields = self::clean( $args['fields'] ?? null );
		if ( ! $fields ) {
			return $args;
		}
		$readable = $post_id > 0 && ! Rest::serving( Render::BLOCK_RENDERER ) && Access::post_visible( $post_id, get_current_user_id() )
			&& Origin::may_read_fields( true === ( $args['fields_trusted'] ?? null ) ? array() : $args['origin'] ?? Origin::posts(), $post_id );
		if ( isset( $fields['playback_id'] ) ) {
			$video = $readable ? self::read( 'playback_id', $fields['playback_id'], $post_id ) : '';
			if ( '' === $video ) {
				// The default video, or none: the post's transcript and chapters aren't its.
				$fields = array_diff_key( $fields, array_flip( self::OF_THE_VIDEO ) );
			} else {
				[ $args['playback_id'], $signed ] = self::split_signed( $video );
				$args = array_diff_key( $args, array_flip( self::OF_THE_DEFAULT ) );
				if ( $signed ) {
					$args['signed'] = 'on';
				}
			}
		}
		unset( $fields['playback_id'] );
		foreach ( $readable ? $fields : array() as $argument => $source ) {
			$value = self::read( $argument, $source, $post_id );
			$else  = self::ELSE_POST_DATA[ $source ] ?? '';
			if ( '' === $value && in_array( $else, self::POST_DATA[ $argument ] ?? array(), true ) ) {
				$value = self::read( $argument, $else, $post_id );
			}
			if ( '' !== $value && array() !== $value ) {
				$args[ $argument ] = $value;
			}
		}
		return $args;
	}

	/**
	 * A video field's value as [ the video, whether it says it is signed ]: "abc signed" is abc, signed.
	 *
	 * @return array{0: string, 1: bool}
	 */
	public static function split_signed( string $video ): array {
		return str_ends_with( $video, self::SIGNED ) ? array( rtrim( substr( $video, 0, -strlen( self::SIGNED ) ) ), true ) : array( $video, false );
	}

	/** Whether $args, filled, names a source for $argument and still has no value for it: nothing to show, not a mistake. */
	public static function left_empty( array $args, string $argument ): bool {
		$value = $args[ $argument ] ?? '';
		return isset( self::clean( $args['fields'] ?? null )[ $argument ] ) && ( ! is_scalar( $value ) || '' === trim( (string) $value ) );
	}

	/**
	 * The usable part of a `fields` map: known arguments, and sources that are a field name or post
	 * data that argument can hold.
	 *
	 * @return array<string, string>
	 */
	public static function clean( mixed $fields ): array {
		$out = array();
		foreach ( is_array( $fields ) ? $fields : array() as $argument => $source ) {
			$source = is_string( $source ) ? trim( $source ) : '';
			if ( in_array( $argument, self::ARGUMENTS, true )
				&& ( 1 === preg_match( self::NAME, $source ) || in_array( $source, self::POST_DATA[ $argument ] ?? array(), true ) ) ) {
				$out[ $argument ] = $source;
			}
		}
		return $out;
	}

	/** One source's value for one argument, as a typed value would be; '' (or no rows) for none. */
	private static function read( string $argument, string $source, int $post_id ): string|array {
		$value = str_starts_with( $source, 'post:' ) ? self::post_data( $source, $post_id ) : self::field( $argument, $source, $post_id );
		return match ( $argument ) {
			'playback_id'            => self::video( $value ),
			'title'                  => is_scalar( $value ) ? Chapters::clean_title( (string) $value ) : '', // plain text, as a typed one
			'poster'                 => self::image( $value ),
			'transcript', 'captions' => self::file( $value ),
			'chapters'               => self::chapters( $value ),
			'signed'                 => is_scalar( $value ) && Resolver::signed_flag( is_string( $value ) ? trim( $value ) : $value ) ? 'on' : '',
			'autoplay', 'loop'       => true === Settings::override_bool( is_string( $value ) ? trim( $value ) : $value ) ? 'on' : '',
			default                  => '',
		};
	}

	private static function post_data( string $source, int $post_id ): mixed {
		return match ( $source ) {
			'post:title'          => get_post_field( 'post_title', $post_id ),
			'post:author'         => get_the_author_meta( 'display_name', (int) get_post_field( 'post_author', $post_id ) ),
			'post:date'           => get_the_date( '', $post_id ),
			'post:featured_image' => (int) get_post_thumbnail_id( $post_id ),
			default               => '',
		};
	}

	/** Whether a field of this name, with these ACF settings (null: not ACF's), is one a player may ever read. */
	public static function readable( string $name, ?array $acf ): bool {
		return 1 === preg_match( self::NAME, $name ) && ! is_protected_meta( $name, 'post' )
			&& 'password' !== ( $acf['type'] ?? '' )
			&& ( ! isset( $acf['allow_in_bindings'] ) || $acf['allow_in_bindings'] || Integrations\Acf::VIDEO === ( $acf['type'] ?? '' ) );
	}

	/** A custom field's raw value, or null when it may not be read. */
	private static function field( string $argument, string $name, int $post_id ): mixed {
		$own = null; // the field as ACF has it on this post
		$acf = null; // or anywhere: a value saved from code has no link to its field, but the field's settings still count
		if ( function_exists( 'get_field_object' ) && function_exists( 'acf_get_field' ) ) {
			$own = get_field_object( $name, $post_id, false, false ) ?: null;
			$acf = $own ?? ( acf_get_field( $name ) ?: null );
			// ACF also finds a field by its key or ID. Only its name may be used: the rules are about names.
			if ( acf_is_field_key( $name ) || ( null !== $acf && ( $acf['name'] ?? '' ) !== $name ) ) {
				return null;
			}
		}
		if ( ! self::readable( $name, is_array( $acf ) ? $acf : null ) ) {
			return null;
		}
		/**
		 * Whether a player may read this custom field. It can only refuse: a protected key, an ACF
		 * password field and an ACF field kept out of bindings are refused before it is asked.
		 *
		 * @param bool   $allowed  true
		 * @param string $name     the field's name
		 * @param int    $post_id  the post it would be read from
		 * @param string $argument the player's argument it would fill
		 */
		if ( true !== apply_filters( 'cueflag_field_allowed', true, $name, $post_id, $argument ) ) {
			return null;
		}
		$value = is_array( $own )
			// Raw: a File or Image field's attachment ID, whatever format it returns. A repeater's raw
			// rows are keyed by field key, so that one is read formatted, by column name.
			? get_field( $name, $post_id, 'repeater' === ( $own['type'] ?? '' ) )
			: get_post_meta( $post_id, $name, true );
		/**
		 * A custom field's value for a player, for a field plugin that doesn't keep it as plain post
		 * meta. Return what a typed value would be (an ID, a URL, text), or rows of time and title for
		 * `chapters`. Not asked for a field that may not be read.
		 *
		 * @param mixed  $value    ACF's raw value, else the post meta ('' when there is none)
		 * @param string $name     the field's name
		 * @param int    $post_id  the post it is read from
		 * @param string $argument the player's argument it fills
		 */
		return apply_filters( 'cueflag_field_value', $value, $name, $post_id, $argument );
	}

	/** A video: link()'s, or the address of the media library video a file field names. Any other number stays what it is. */
	private static function video( mixed $value ): string {
		$id = self::attachment_id( $value );
		if ( $id > 0 && wp_attachment_is( 'video', $id ) ) {
			return in_array( get_post_status( $id ), array( 'private', 'trash' ), true ) ? '' : (string) wp_get_attachment_url( $id );
		}
		return self::link( $value );
	}

	/** A playback ID or a video's URL; a link field's array gives its URL. */
	private static function link( mixed $value ): string {
		$value = is_array( $value ) ? ( $value['url'] ?? '' ) : $value;
		$value = is_string( $value ) || is_int( $value ) ? trim( (string) $value ) : '';
		return '0' === $value ? '' : $value; // an empty file or image field, or no featured image
	}

	/** An attachment ID or a URL, from either or from a file array (its ID first). Sources vets it. */
	private static function file( mixed $value ): string {
		$id = self::attachment_id( $value );
		return $id > 0 ? (string) $id : self::link( $value );
	}

	/** An image's URL, from an attachment ID, an image array or a URL. */
	private static function image( mixed $value ): string {
		$id = self::attachment_id( $value );
		if ( $id > 0 ) {
			return in_array( get_post_status( $id ), array( 'private', 'trash' ), true ) ? '' : (string) wp_get_attachment_image_url( $id, 'full' );
		}
		$url = self::link( $value );
		return preg_match( '#^(?:https?://|/(?!/))[^\s]+$#iD', $url ) ? $url : ''; // not any text: a poster is printed in the page
	}

	private static function attachment_id( mixed $value ): int {
		if ( is_array( $value ) ) {
			$value = $value['ID'] ?? $value['id'] ?? '';
		}
		return ( is_int( $value ) || is_string( $value ) ) && preg_match( '/^[1-9][0-9]{0,17}$/D', trim( (string) $value ) ) ? (int) $value : 0;
	}

	/** Raw chapter rows from text lines or a repeater's rows; none when no row is a usable chapter. */
	private static function chapters( mixed $value ): array {
		$rows = array();
		if ( is_string( $value ) ) {
			$rows = Chapters::rows_from_lines( $value );
		} elseif ( is_array( $value ) ) {
			foreach ( $value as $row ) {
				if ( is_array( $row ) ) {
					$rows[] = array(
						'time'  => self::column( $row, self::TIME_COLUMNS ),
						'title' => (string) self::column( $row, self::TITLE_COLUMNS ),
					);
				}
			}
		}
		return Chapters::normalize( $rows ) ? $rows : array(); // raw: Render::player() normalizes them, once
	}

	private static function column( array $row, array $names ): string|int|float {
		foreach ( $names as $name ) {
			$value = $row[ $name ] ?? '';
			if ( ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) && '' !== $value ) {
				return $value;
			}
		}
		return '';
	}
}
