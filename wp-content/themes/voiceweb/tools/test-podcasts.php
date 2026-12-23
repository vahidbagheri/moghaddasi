<?php
/**
 * CLI integration checks on the local academy installation.
 *
 * php -d mysqli.default_port=10119 wp-content/themes/voiceweb/tools/test-podcasts.php
 *
 * Define MM_PODCAST_FIXTURE before including this file to render the same
 * disposable data in a CLI browser fixture. No media files are written.
 */
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'VOICEWEB_CACHE_DISABLED', true );
$_SERVER['HTTP_HOST']      = 'moghaddasi-main.local';
$_SERVER['SERVER_NAME']    = $_SERVER['HTTP_HOST'];
$_SERVER['HTTPS']          = 'on';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI']    = '/podcasts/';
$_COOKIE = $_GET = $_POST = $_REQUEST = array();

// Block writes throughout bootstrap and shutdown except to session-only tables.
$fixture_prefix = 'podcast_' . bin2hex( random_bytes( 6 ) ) . '_';
$fixture_tables = array();
$GLOBALS['wp_filter']['query'][PHP_INT_MAX][] = array(
	'function'      => static function ( $sql ) use ( $fixture_prefix, &$fixture_tables ) {
		if ( preg_match( '/^\s*(SELECT|SHOW|DESCRIBE)\b/i', $sql ) ||
			preg_match( '/^CREATE TEMPORARY TABLE `' . $fixture_prefix . '[a-z_]+` LIKE /', $sql ) ) {
			return $sql;
		}
		if ( preg_match( '/^(?:INSERT INTO|UPDATE|DELETE FROM) `?([a-z0-9_]+)`? /', $sql, $match ) && isset( $fixture_tables[ $match[1] ] ) ) {
			return $sql;
		}
		return '';
	},
	'accepted_args' => 1,
);
foreach ( array(
	'pre_option_active_plugins'          => array( 'advanced-custom-fields-pro/acf.php' ),
	'enable_loading_object_cache_dropin' => false,
	'pre_option_show_on_front'           => 'page',
	'pre_option_page_on_front'           => 900100,
	'pre_wp_mail'                        => true,
) as $hook => $value ) {
	$GLOBALS['wp_filter'][ $hook ][10][] = array( 'function' => static fn() => $value, 'accepted_args' => 0 );
}
$GLOBALS['wp_filter']['pre_http_request'][10][] = array(
	'function'      => static fn() => new WP_Error( 'offline', 'HTTP disabled in podcast tests.' ),
	'accepted_args' => 0,
);
require dirname( __DIR__, 4 ) . '/wp-load.php';

if ( ! in_array( DB_HOST, array( 'localhost', '127.0.0.1' ), true )
	|| 'moghaddasi-main.local' !== wp_parse_url( home_url(), PHP_URL_HOST )
	|| 'voiceweb-child' !== get_stylesheet() || wp_using_ext_object_cache() || ! function_exists( 'acf_get_local_field_group' ) ) {
	throw new RuntimeException( 'Requires local VoiceWeb Child, ACF Pro and a process-local object cache.' );
}

global $wpdb;
foreach ( array( 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta' ) as $table ) {
	$temp = $fixture_prefix . $table;
	if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $wpdb->$table ) ||
		false === $wpdb->query( "CREATE TEMPORARY TABLE `$temp` LIKE `{$wpdb->$table}`" ) ) {
		throw new RuntimeException( 'Cannot create temporary table for ' . $table );
	}
	$fixture_tables[ $temp ] = true;
	$wpdb->$table            = $temp;
}

function mm_podcast_test_insert( string $table, array $data ): void {
	global $wpdb;
	if ( 'posts' === $table ) {
		$date  = '2026-01-01 10:00:00';
		$data += array(
			'post_status'           => 'publish',
			'post_content'          => '',
			'post_excerpt'          => '',
			'post_content_filtered' => '',
			'to_ping'               => '',
			'pinged'                => '',
			'post_date'             => $date,
			'post_date_gmt'         => $date,
			'post_modified'         => $date,
			'post_modified_gmt'     => $date,
		);
	}
	if ( 1 !== $wpdb->insert( $wpdb->$table, $data ) ) {
		throw new RuntimeException( 'Failed to seed temporary ' . $table );
	}
}

/** Run real main-query hooks using an isolated request and no external HTTP. */
function mm_podcast_test_query( array $query, array $filters = array() ): WP_Query {
	global $wp_query, $wp_the_query;
	$_GET = $_REQUEST = wp_slash( $filters );
	$wp_query = $wp_the_query = new WP_Query();
	$wp_query->query( $query );
	return $wp_query;
}

mm_podcast_test_insert( 'posts', array( 'ID' => 900100, 'post_type' => 'page', 'post_title' => 'خانه', 'post_name' => 'home' ) );
mm_podcast_test_insert( 'terms', array( 'term_id' => 910001, 'slug' => 'philosophy', 'name' => 'فلسفه' ) );
mm_podcast_test_insert( 'term_taxonomy', array( 'term_taxonomy_id' => 910001, 'term_id' => 910001, 'taxonomy' => 'podcast_category', 'description' => '', 'count' => 2 ) );
foreach ( array( 900001, 900003 ) as $id ) {
	mm_podcast_test_insert( 'term_relationships', array( 'object_id' => $id, 'term_taxonomy_id' => 910001 ) );
}

$titles = array(
	'آفرینش در فلسفه', 'معنای زندگی', 'پرسش‌های فلسفی', 'آفرینش و هنر', 'تجربهٔ زیسته',
	'تمرین توجه', 'روایت و هویت', 'زندگی با تردید', 'هنر رابطه', 'آزادی و مسئولیت',
	'دانستن و فهمیدن', 'جهان درون', 'نگاهی به فردا',
);
foreach ( $titles as $index => $title ) {
	$date = sprintf( '2026-01-%02d 10:00:00', 20 - $index );
	mm_podcast_test_insert( 'posts', array(
		'ID'            => 900001 + $index,
		'post_type'     => 'podcast',
		'post_title'    => $title,
		'post_name'     => 'series-' . ( $index + 1 ),
		'post_date'     => $date,
		'post_date_gmt' => $date,
		'post_content'  => 0 === $index ? 'در این مجموعه از نسبت میان آفرینش، اختیار و تجربه‌های روزمرهٔ انسان می‌پرسیم.' : '',
		'post_excerpt'  => 1 === $index ? 'جست‌وجویی در معنای زندگی و آفرینش از نگاه متفکران معاصر.' : '',
	) );
}

foreach ( array( 1 => 90, 2 => 600, 3 => 0 ) as $index => $seconds ) {
	$id = 920000 + $index;
	mm_podcast_test_insert( 'posts', array(
		'ID'             => $id,
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_parent'    => 900001,
		'post_mime_type' => 'audio/mpeg',
		'post_title'     => "Audio $index",
	) );
	update_post_meta( $id, '_wp_attached_file', "fixture-$index.mp3" );
	if ( $seconds ) {
		update_post_meta( $id, '_wp_attachment_metadata', array( 'length' => $seconds ) );
	}
}
$episodes = array();
for ( $index = 1; $index <= 12; ++$index ) {
	$episodes[] = array(
		'title'       => 1 === $index ? 'نقطهٔ آغاز یک پرسش' : 'گفتار ' . $index,
		'audio'       => $index % 2 ? 920001 : 920002,
		'description' => 1 === $index ? '<p>آیا هر آغازی به <strong>علت</strong> نیاز دارد؟</p>' : '',
	);
}
update_field( 'field_vw_podcast_episodes', $episodes, 900001 );
update_field( 'field_vw_podcast_episodes', array( $episodes[0], array( 'title' => 'بخش دوم', 'audio' => 920003 ) ), 900002 );
update_field( 'field_vw_podcast_episodes', array( array( 'title' => 'پرسش نخست', 'audio' => '' ) ), 900003 );

// Reuse bundled child artwork instead of copying media into the uploads directory.
$covers = array( 930001 => 'philosophy', 930002 => 'meaning', 930004 => 'atlas' );
add_filter( 'wp_get_attachment_url', static function ( $url, $id ) use ( $covers ) {
	return isset( $covers[ $id ] ) ? get_stylesheet_directory_uri() . "/assets/images/card-{$covers[$id]}.jpg" : $url;
}, 10, 2 );
foreach ( $covers as $id => $name ) {
	mm_podcast_test_insert( 'posts', array(
		'ID'             => $id,
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_mime_type' => 'image/jpeg',
		'post_title'     => $name,
	) );
	$file = "card-$name.jpg";
	list( $width, $height ) = getimagesize( get_stylesheet_directory() . "/assets/images/$file" );
	update_post_meta( $id, '_wp_attached_file', $file );
	update_post_meta( $id, '_wp_attachment_metadata', compact( 'width', 'height', 'file' ) );
	update_post_meta( $id - 30000, '_thumbnail_id', $id );
}
if ( defined( 'MM_PODCAST_FIXTURE' ) && MM_PODCAST_FIXTURE ) {
	return;
}

$checks = 0;
$check  = static function ( bool $passed, string $label ) use ( &$checks ): void {
	if ( ! $passed ) {
		throw new RuntimeException( $label );
	}
	++$checks;
};
$type = get_post_type_object( 'podcast' );
$check( $type && $type->public && $type->has_archive && 'podcasts' === $type->rewrite['slug'], 'Podcast archive' );
foreach ( array( 'title', 'editor', 'excerpt', 'thumbnail' ) as $feature ) {
	$check( post_type_supports( 'podcast', $feature ), "Post support for $feature" );
}
$check( is_object_in_taxonomy( 'podcast', 'podcast_category' ) && is_taxonomy_hierarchical( 'podcast_category' ), 'Podcast taxonomy' );
$group = acf_get_local_field_group( 'group_voiceweb_podcast' );
$check( 'php' === ( $group['local'] ?? '' ), 'Local PHP group' );
$group = acf_get_field_group( 'group_voiceweb_podcast' );
$check( acf_get_field_group_visibility( $group, array( 'post_type' => 'podcast' ) ) &&
	! acf_get_field_group_visibility( $group, array( 'post_type' => 'product' ) ), 'Field group scope' );
$field = acf_get_field( 'field_vw_podcast_episodes' );
$check( 'podcast_episodes' === $field['name'] && 'repeater' === $field['type'] && ! $field['max'], 'Unlimited repeater' );
$fields = array_column( $field['sub_fields'], null, 'name' );
$check( 'text' === $fields['title']['type'] && 'wysiwyg' === $fields['description']['type'], 'Episode text fields' );
if ( 'fa_IR' === determine_locale() ) {
	$check( 'قسمت‌های پادکست' === $group['title'] && 'فهرست قسمت‌ها' === $field['label'] && 'افزودن قسمت' === $field['button_label'], 'Persian editor labels' );
	$check( array( 'عنوان قسمت', 'فایل صوتی قسمت', 'توضیحات قسمت' ) === array_column( $fields, 'label' ), 'Persian subfields' );
}
$audio = $fields['audio'];
$check( 'file' === $audio['type'] && 'id' === $audio['return_format'] && ! empty( $audio['mime_types'] ), 'Audio file settings' );
$check( acf_validate_value( '920001', $audio, 'audio' ) && ! acf_validate_value( '930001', $audio, 'audio' ), 'Accept MP3, reject image' );
$check( ! mm_voiceweb_podcast_is_audio( 900001 ) && ! mm_voiceweb_podcast_is_audio( 999999 ), 'Reject non-attachment and missing ID' );
$rows = get_field( 'podcast_episodes', 900001 );
$check( count( $rows ) === 12 && array_column( $rows, 'title' ) === array_column( $episodes, 'title' ), 'ACF order' );
$check( 920001 === (int) $rows[0]['audio'] && str_contains( $rows[0]['description'], '<strong>' ), 'ACF attachment and rich text' );
$summary = mm_voiceweb_podcast_summary( 900001 );
$check( 12 === $summary['count'] && 4140 === $summary['duration'], 'Complete duration includes repeated tracks' );
$check( cn_localize_digits( '1:09:00' ) === mm_voiceweb_podcast_clock( $summary['duration'] ), 'Long duration formatting' );
$check( 0 === mm_voiceweb_podcast_summary( 900002 )['duration'], 'No partial duration with missing metadata' );
$check( 0 === mm_voiceweb_podcast_summary( 900003 )['duration'], 'Missing audio' );
$check( 0 === mm_voiceweb_podcast_summary( 900004 )['count'], 'Empty collection' );

$archive = array( 'post_type' => 'podcast' );
$first   = mm_podcast_test_query( $archive );
$check( in_array( 'podcast-cards', cn_page_keys(), true ) && ! in_array( 'podcast-player', cn_page_keys(), true ), 'No player on archive' );
$second  = mm_podcast_test_query( $archive + array( 'paged' => 2 ) );
$check( $first->is_post_type_archive( 'podcast' ) && 12 === $first->post_count && 2 === (int) $first->max_num_pages, 'Archive pagination' );
$check( 1 === $second->post_count && 900013 === $second->posts[0]->ID, 'Second page' );
$search   = array( 'podcast_title' => 'آفرینش' );
$category = array( 'podcast_cat' => '910001' );
$query    = mm_podcast_test_query( $archive, $search );
$check( array( 900001, 900004 ) === wp_list_pluck( $query->posts, 'ID' ), 'Title search excludes excerpt-only matches' );
$query = mm_podcast_test_query( $archive, $category );
$check( array( 900001, 900003 ) === wp_list_pluck( $query->posts, 'ID' ), 'Category filter' );
$query = mm_podcast_test_query( $archive, $category + $search );
$check( array( 900001 ) === wp_list_pluck( $query->posts, 'ID' ), 'Combined filters' );
$check( 0 === mm_podcast_test_query( $archive, array( 'podcast_title' => 'بدون‌نتیجه' ) )->post_count, 'Empty result' );
$query = new WP_Query( $archive + array( 'posts_per_page' => 3 ) );
$check( 3 === $query->post_count, 'Leave secondary loops alone' );
$query = mm_podcast_test_query( $archive, array( 'podcast_title' => array( 'x' ), 'podcast_cat' => array( 1 ) ) );
$check( 13 === (int) $query->found_posts, 'Ignore array parameters' );
$query = mm_podcast_test_query( array( 'podcast_category' => 'philosophy' ) );
$check( $query->is_tax( 'podcast_category' ) && 2 === $query->post_count, 'Native term archive' );
mm_podcast_test_query( array( 'page_id' => 900100 ) );
$check( array( 900001, 900002, 900003, 900004 ) === wp_list_pluck( mm_voiceweb_home_podcasts(), 'ID' ), 'Newest collections on homepage' );
$check( is_front_page() && in_array( 'podcast-cards', cn_page_keys(), true ) && ! in_array( 'podcast-player', cn_page_keys(), true ), 'Home assets' );
mm_podcast_test_query( $archive + array( 'p' => 900001 ) );
$check( is_singular( 'podcast' ) && in_array( 'podcast-player', cn_page_keys(), true ), 'Playable collection assets' );
mm_podcast_test_query( $archive + array( 'p' => 900003 ) );
$check( is_singular( 'podcast' ) && ! in_array( 'podcast-player', cn_page_keys(), true ), 'No player for missing audio' );
mm_podcast_test_query( array( 'page_id' => 900101 ) );
$check( ! array_intersect( array( 'podcast', 'podcast-player', 'podcast-page', 'podcast-cards' ), cn_page_keys() ), 'No podcast assets on unrelated pages' );

if ( get_option( 'permalink_structure' ) ) {
	global $wp;
	$_SERVER['PHP_SELF'] = '/index.php';
	foreach ( array(
		'/podcasts/'                    => array( 'archive-podcast.php', 12 ),
		'/podcasts/series-1/'           => array( 'single.php', 1 ),
		'/podcast-category/philosophy/' => array( 'taxonomy-podcast_category.php', 2 ),
		'/podcasts/page/2/'             => array( 'archive-podcast.php', 1 ),
	) as $path => $expected ) {
		$_SERVER['REQUEST_URI'] = $path;
		$request                = clone $wp;
		$request->parse_request();
		$query    = mm_podcast_test_query( $request->query_vars );
		$template = is_tax() ? get_taxonomy_template() : ( is_singular() ? get_single_template() : get_post_type_archive_template() );
		$check( array( basename( $template ), $query->post_count ) === $expected, "Resolve $path" );
	}
}

$long_list = array_merge( $episodes, $episodes, array( array( 'title' => 'پایان', 'audio' => 920001 ) ) );
update_field( 'field_vw_podcast_episodes', $long_list, 900001 );
$rows = mm_voiceweb_podcast_episodes( 900001 );
$check( count( $rows ) === 25 && 'پایان' === $rows[24]['title'], 'ACF admin pagination does not truncate the front end' );
$check( 8370 === mm_voiceweb_podcast_summary( 900001 )['duration'], 'Duration includes all 25 rows' );
update_field( 'field_vw_podcast_episodes', array( $episodes[1], $episodes[0] ), 900001 );
$rows = get_field( 'podcast_episodes', 900001 );
$check( 2 === count( $rows ) && 920002 === (int) $rows[0]['audio'] && 920001 === (int) $rows[1]['audio'], 'Reorder and delete ACF rows' );

// Confirm that the real ACF form exposes the controls used by an editor.
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen( 'podcast' );
ob_start();
acf_render_fields( acf_get_fields( $group ), 900001 );
$editor = ob_get_clean();
$check( str_contains( $editor, 'data-name="podcast_episodes"' ) && str_contains( $editor, 'data-total_rows="2"' ), 'Editor renders the saved repeater' );
$check( str_contains( $editor, 'data-event="add-row"' ) && str_contains( $editor, 'data-event="remove-row"' ), 'Add and remove controls' );
$check( str_contains( $editor, 'acf-row-handle order' ) && str_contains( $editor, 'acf-order-input' ), 'Reorder controls' );
$check( str_contains( $editor, 'data-name="audio"' ) && str_contains( $editor, 'data-name="description"' ), 'File and description inputs' );
echo "OK $checks podcast integration checks\n";
