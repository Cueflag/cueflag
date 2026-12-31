<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * GET /cueflag/v1/fields: the custom fields the block editor offers as sources (Fields). Names,
 * labels and types only, never a value, and none Fields would refuse to read: ACF's fields for posts,
 * and post meta registered for the REST API. Meta nobody registered isn't listed; the editor takes
 * a typed name.
 *
 * Registered by Rest::register(), so its handling (no-store, JSONP refused, …) applies. For anyone
 * who can `edit_posts`: the element or template being edited isn't the post the fields are on, so
 * there is no one post to ask about.
 */
final class FieldList {
	public const ROUTE = '/fields';
	private const MAX  = 500;

	/** ACF types that hold no value of their own a player could use. */
	private const NOT_VALUES = array( 'tab', 'message', 'accordion', 'group', 'flexible_content', 'clone', 'separator' );
	/** ACF location rules that put a group on a post; others are for users, terms, options pages. */
	private const ON_POSTS = array( 'post_type', 'post_template', 'post_status', 'post_format', 'post_category', 'post_taxonomy', 'post', 'page_template', 'page_type', 'page_parent', 'page' );

	/** rest_api_init, from Rest::register(). */
	public static function register(): void {
		register_rest_route(
			Rest::NS,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'answer' ),
				'permission_callback' => array( self::class, 'permit' ),
			)
		);
	}

	public static function permit( \WP_REST_Request $request ): true|\WP_Error {
		if ( array_key_exists( '_jsonp', $request->get_query_params() ) ) {
			return new \WP_Error( 'cueflag_bad_request', __( 'This request isn’t supported.', 'cueflag' ), array( 'status' => 400 ) );
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'cueflag_login', __( 'Log in to list custom fields.', 'cueflag' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error( 'cueflag_forbidden', __( 'You can’t list custom fields.', 'cueflag' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public static function answer(): \WP_REST_Response {
		$fields = self::acf() + self::registered(); // by name: ACF's label wins
		return Rest::respond( array( 'fields' => array_slice( array_values( $fields ), 0, self::MAX ) ) );
	}

	/** @return array<string, array{name: string, label: string, type: string, group: string}> */
	private static function acf(): array {
		$out = array();
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return $out;
		}
		foreach ( (array) acf_get_field_groups() as $group ) {
			if ( ! is_array( $group ) || ! self::on_posts( $group['location'] ?? array() ) ) {
				continue;
			}
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				$name = is_array( $field ) ? (string) ( $field['name'] ?? '' ) : '';
				$type = (string) ( $field['type'] ?? '' );
				if ( '' !== $name && ! isset( $out[ $name ] ) && ! in_array( $type, self::NOT_VALUES, true ) && Fields::readable( $name, $field ) ) {
					$out[ $name ] = self::row( $name, (string) ( $field['label'] ?? '' ), $type, (string) ( $group['title'] ?? '' ) );
				}
			}
		}
		return $out;
	}

	/** Whether any of a field group's location rules is about posts. */
	private static function on_posts( mixed $location ): bool {
		foreach ( is_array( $location ) ? $location : array() as $rules ) {
			foreach ( is_array( $rules ) ? $rules : array() as $rule ) {
				if ( in_array( $rule['param'] ?? '', self::ON_POSTS, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** @return array<string, array{name: string, label: string, type: string, group: string}> */
	private static function registered(): array {
		$out = array();
		foreach ( array_merge( array( '' ), array_values( get_post_types() ) ) as $type ) {
			foreach ( get_registered_meta_keys( 'post', $type ) as $name => $meta ) {
				$name = (string) $name;
				if ( ! empty( $meta['show_in_rest'] ) && ! isset( $out[ $name ] ) && Fields::readable( $name, null ) ) {
					$out[ $name ] = self::row( $name, (string) ( $meta['label'] ?? '' ), '', '' );
				}
			}
		}
		return $out;
	}

	private static function row( string $name, string $label, string $type, string $group ): array {
		$label = Chapters::clean_title( $label ); // plain text
		return array( 'name' => $name, 'label' => '' !== $label ? $label : $name, 'type' => $type, 'group' => Chapters::clean_title( $group ) );
	}
}
