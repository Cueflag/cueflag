<?php
namespace Cueflag\Integrations;

use Cueflag\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Advanced Custom Fields: the "Cueflag video" field type (AcfVideoField), and a field group of
 * Cueflag's own on the post types ticked in Settings → Cueflag. A player in a page template reads
 * them (Fields); ticking a type shows visitors nothing by itself, and unticking one keeps its
 * posts' values. ACF's hooks run only when ACF does, so nothing here needs a check for it.
 */
final class Acf {
	public const VIDEO  = 'cueflag_video';
	public const CUES   = 'cueflag_cues';
	public const TITLE  = 'cueflag_title';
	public const POSTER = 'cueflag_poster';
	public const LINES  = 'cueflag_chapters';
	public const PLAYS  = 'cueflag_autoplay';
	public const LOOPS  = 'cueflag_loop';

	/** The block's `fields` for a player that shows the post's Cueflag fields: attribute => field. */
	public const BLOCK_FIELDS = array(
		'playbackId' => self::VIDEO,
		'title'      => self::TITLE,
		'poster'     => self::POSTER,
		'transcript' => self::CUES,
		'chapters'   => self::LINES,
		'autoplay'   => self::PLAYS,
		'loop'       => self::LOOPS,
	);

	/** Test hook: replaces active()'s answer. */
	public static ?bool $active = null;

	/** Whether ACF is active (its fields can be registered). */
	public static function active(): bool {
		return self::$active ?? function_exists( 'acf_add_local_field_group' );
	}

	/** acf/include_field_types */
	public static function field_type(): void {
		acf_register_field_type( new AcfVideoField() );
	}

	/** acf/include_fields: the group, on the ticked post types. */
	public static function field_group(): void {
		$types = Settings::get()['acf_post_types'];
		if ( ! $types || ! self::active() ) {
			return;
		}
		acf_add_local_field_group(
			array(
				'key'      => 'group_cueflag_video',
				'title'    => __( 'Cueflag video', 'cueflag' ),
				'fields'   => self::fields(),
				'location' => array_map( static fn( string $type ): array => array( array( 'param' => 'post_type', 'operator' => '==', 'value' => $type ) ), $types ),
				'position' => 'normal',
			)
		);
	}

	/** @return list<array<string, mixed>> */
	private static function fields(): array {
		return array(
			array(
				'key'          => 'field_cueflag_video',
				'name'         => self::VIDEO,
				'label'        => __( 'Video', 'cueflag' ),
				'type'         => AcfVideoField::TYPE,
				'instructions' => __( 'Leave it empty to show the page template’s own video.', 'cueflag' ),
			),
			array(
				'key'           => 'field_cueflag_cues',
				'name'          => self::CUES,
				'label'         => __( 'Cue points or transcript file', 'cueflag' ),
				'type'          => 'file',
				'instructions'  => __( 'A cue points .json or a .vtt file, for the transcript and search. Chapters come from a cue points file.', 'cueflag' ),
				'return_format' => 'id',
				'mime_types'    => 'json,vtt',
			),
			array(
				'key'          => 'field_cueflag_title',
				'name'         => self::TITLE,
				'label'        => __( 'Title', 'cueflag' ),
				'type'         => 'text',
				'instructions' => __( 'Blank = the post’s title.', 'cueflag' ),
			),
			array(
				'key'           => 'field_cueflag_poster',
				'name'          => self::POSTER,
				'label'         => __( 'Poster', 'cueflag' ),
				'type'          => 'image',
				'instructions'  => __( 'Blank = the post’s featured image.', 'cueflag' ),
				'return_format' => 'id',
				'preview_size'  => 'medium',
			),
			array(
				'key'          => 'field_cueflag_chapters',
				'name'         => self::LINES,
				'label'        => __( 'Chapters', 'cueflag' ),
				'type'         => 'textarea',
				'instructions' => __( 'Blank = the cue points file’s chapters. Or one per line: 0:00 Introduction', 'cueflag' ),
				'rows'         => 6,
				'new_lines'    => '',
			),
			array(
				'key'           => 'field_cueflag_autoplay',
				'name'          => self::PLAYS,
				'label'         => __( 'Autoplay', 'cueflag' ),
				'type'          => 'true_false',
				'message'       => __( 'Start this post’s video by itself, muted', 'cueflag' ),
				'default_value' => 0,
			),
			array(
				'key'           => 'field_cueflag_loop',
				'name'          => self::LOOPS,
				'label'         => __( 'Loop', 'cueflag' ),
				'type'          => 'true_false',
				'message'       => __( 'Start this post’s video again when it ends', 'cueflag' ),
				'default_value' => 0,
			),
		);
	}
}
