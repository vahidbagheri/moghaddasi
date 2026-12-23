<?php
/**
 * Podcast collections and their ordered, PHP-registered ACF episodes.
 *
 * @package voiceweb-child
 */

defined( 'ABSPATH' ) || exit;

const MM_VOICEWEB_PODCAST_AUDIO_EXTENSIONS = array( 'mp3', 'm4a', 'aac', 'ogg', 'oga', 'wav', 'flac' );

/** Keep public podcast collections independent of the WooCommerce catalogue. */
function mm_voiceweb_register_podcasts(): void {
	register_post_type(
		'podcast',
		array(
			'labels'       => array(
				'name'                  => 'پادکست‌ها',
				'singular_name'         => 'پادکست',
				'add_new'               => 'افزودن پادکست',
				'add_new_item'          => 'افزودن مجموعه پادکست',
				'edit_item'             => 'ویرایش پادکست',
				'new_item'              => 'پادکست جدید',
				'view_item'             => 'مشاهده پادکست',
				'view_items'            => 'مشاهده پادکست‌ها',
				'all_items'             => 'همه پادکست‌ها',
				'search_items'          => 'جستجوی پادکست‌ها',
				'not_found'             => 'پادکستی پیدا نشد.',
				'not_found_in_trash'    => 'پادکستی در زباله‌دان نیست.',
				'archives'              => 'آرشیو پادکست‌ها',
				'featured_image'        => 'کاور پادکست',
				'set_featured_image'    => 'انتخاب کاور پادکست',
				'remove_featured_image' => 'حذف کاور پادکست',
				'use_featured_image'    => 'استفاده به عنوان کاور پادکست',
			),
			'public'       => true,
			'show_in_rest' => true,
			'menu_icon'    => 'dashicons-microphone',
			'has_archive'  => true,
			'rewrite'      => array(
				'slug'       => 'podcasts',
				'with_front' => false,
			),
			'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions' ),
			'taxonomies'   => array( 'podcast_category' ),
		)
	);

	register_taxonomy(
		'podcast_category',
		'podcast',
		array(
			'labels'            => array(
				'name'              => 'دسته‌های پادکست',
				'singular_name'     => 'دسته پادکست',
				'search_items'      => 'جستجوی دسته‌های پادکست',
				'all_items'         => 'همه دسته‌های پادکست',
				'parent_item'       => 'دسته مادر',
				'parent_item_colon' => 'دسته مادر',
				'edit_item'         => 'ویرایش دسته پادکست',
				'update_item'       => 'به‌روزرسانی دسته پادکست',
				'add_new_item'      => 'افزودن دسته پادکست',
				'new_item_name'     => 'نام دسته جدید',
				'not_found'         => 'دسته‌ای پیدا نشد.',
			),
			'public'            => true,
			'hierarchical'      => true,
			'show_in_rest'      => true,
			'show_admin_column' => true,
			'rewrite'           => array(
				'slug'       => 'podcast-category',
				'with_front' => false,
			),
		)
	);
}
add_action( 'init', 'mm_voiceweb_register_podcasts' );

/** Refresh existing installations once, after all rewrite rules are registered. */
function mm_voiceweb_refresh_podcast_rules(): void {
	if ( '1' === get_option( 'mm_voiceweb_podcast_rewrite_version' ) || wp_installing() || is_customize_preview() ) {
		return;
	}

	flush_rewrite_rules( false );
	update_option( 'mm_voiceweb_podcast_rewrite_version', '1', true );
}
add_action( 'wp_loaded', 'mm_voiceweb_refresh_podcast_rules', 20 );

/** Register the collection editor with the same local PHP hook as VoiceWeb. */
function mm_voiceweb_register_podcast_fields(): void {
	if ( ! function_exists( 'acf_add_local_field_group' ) || ! acf_is_field_type( 'repeater' ) ) {
		return;
	}

	acf_add_local_field_group(
		array(
			'key'          => 'group_voiceweb_podcast',
			'title'        => 'Podcast episodes',
			'show_in_rest' => 0,
			'location'     => array(
				array(
					array(
						'param'    => 'post_type',
						'operator' => '==',
						'value'    => 'podcast',
					),
				),
			),
			'fields'       => array(
				array(
					'key'           => 'field_vw_podcast_episodes',
					'name'          => 'podcast_episodes',
					'label'         => 'Episode list',
					'instructions'  => 'Drag rows to reorder episodes. Episodes without an audio file appear as unavailable.',
					'type'          => 'repeater',
					'layout'        => 'block',
					'min'           => 0,
					'max'           => 0,
					'pagination'    => 1,
					'rows_per_page' => 20,
					'collapsed'     => 'field_vw_podcast_episode_title',
					'button_label'  => 'Add episode',
					'sub_fields'    => array(
						array(
							'key'      => 'field_vw_podcast_episode_title',
							'name'     => 'title',
							'label'    => 'Episode title',
							'type'     => 'text',
							'required' => 1,
						),
						array(
							'key'           => 'field_vw_podcast_episode_audio',
							'name'          => 'audio',
							'label'         => 'Episode audio file',
							'type'          => 'file',
							'return_format' => 'id',
							'library'       => 'all',
							'mime_types'    => implode( ',', MM_VOICEWEB_PODCAST_AUDIO_EXTENSIONS ),
							'instructions'  => 'Use MP3 for the widest browser support.',
						),
						array(
							'key'          => 'field_vw_podcast_episode_description',
							'name'         => 'description',
							'label'        => 'Episode description',
							'type'         => 'wysiwyg',
							'tabs'         => 'all',
							'toolbar'      => 'basic',
							'media_upload' => 0,
							'delay'        => 1,
						),
					),
				),
			),
		)
	);
}
add_action( 'acf/include_fields', 'mm_voiceweb_register_podcast_fields', 5 );

/** Check both the attachment MIME and file extension without fetching the media. */
function mm_voiceweb_podcast_is_audio( int $id ): bool {
	$attachment = $id > 0 ? get_post( $id ) : null;
	if ( ! $attachment || 'attachment' !== $attachment->post_type
		|| ! in_array( $attachment->post_status, array( 'inherit', 'publish' ), true )
		|| 0 !== strpos( $attachment->post_mime_type, 'audio/' ) ) {
		return false;
	}

	$file = get_attached_file( $id, true );
	return $file && in_array( strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ), MM_VOICEWEB_PODCAST_AUDIO_EXTENSIONS, true );
}

/** ACF's file field skips its upload checks for existing numeric attachment IDs. */
function mm_voiceweb_validate_podcast_audio( $valid, $value ) {
	if ( true !== $valid || '' === $value || null === $value || false === $value ) {
		return $valid;
	}

	$id = filter_var( $value, FILTER_VALIDATE_INT );
	if ( ! $id || ! mm_voiceweb_podcast_is_audio( $id ) ) {
		return cn_translate_admin( 'Select a supported audio file from the media library.' );
	}

	return true;
}
add_filter( 'acf/validate_value/key=field_vw_podcast_episode_audio', 'mm_voiceweb_validate_podcast_audio', 10, 2 );

/** Explain a missing repeater on the collection editor only. */
function mm_voiceweb_podcast_editor_notice(): void {
	$screen = get_current_screen();
	if ( ! $screen || 'post' !== $screen->base || 'podcast' !== $screen->post_type ) {
		return;
	}

	if ( ! function_exists( 'acf_is_field_type' ) || ! acf_is_field_type( 'repeater' ) ) {
		echo '<div class="notice notice-warning"><p>' . esc_html( cn_translate_admin( 'Activate ACF PRO to edit podcast episodes.' ) ) . '</p></div>';
	}
}
add_action( 'admin_notices', 'mm_voiceweb_podcast_editor_notice' );
