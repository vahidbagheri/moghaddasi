<?php
/**
 * Podcast queries, scoped assets and media metadata.
 *
 * @package voiceweb-child
 */

defined( 'ABSPATH' ) || exit;

/** Share the four latest public collections between the asset loader and home. */
function mm_voiceweb_home_podcasts(): array {
	static $collections;

	if ( null === $collections ) {
		$query       = new WP_Query(
			array(
				'post_type'           => 'podcast',
				'post_status'         => 'publish',
				'has_password'        => false,
				'posts_per_page'      => 4,
				'orderby'             => array( 'date' => 'DESC', 'ID' => 'DESC' ),
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);
		$collections = $query->posts;
	}

	return $collections;
}

/** Read-only GET filters. Keep the site-wide VoiceWeb search independent. */
function mm_voiceweb_podcast_filters(): array {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public, read-only archive.
	$title    = isset( $_GET['podcast_title'] ) && is_string( $_GET['podcast_title'] )
		? sanitize_text_field( wp_unslash( $_GET['podcast_title'] ) ) : '';
	$category = isset( $_GET['podcast_cat'] ) && is_scalar( $_GET['podcast_cat'] )
		? absint( wp_unslash( $_GET['podcast_cat'] ) ) : 0;
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	return array(
		'title'    => mb_substr( $title, 0, 150 ),
		'category' => $category,
	);
}

/** Use the main WordPress query for pagination, including taxonomy permalinks. */
function mm_voiceweb_podcast_archive_query( WP_Query $query ): void {
	if ( is_admin() || ! $query->is_main_query() || $query->is_feed() || $query->is_search()
		|| ! ( $query->is_post_type_archive( 'podcast' ) || $query->is_tax( 'podcast_category' ) ) ) {
		return;
	}

	$filters = mm_voiceweb_podcast_filters();
	$query->set( 'post_type', 'podcast' );
	$query->set( 'posts_per_page', 12 );
	$query->set( 'orderby', array( 'date' => 'DESC', 'ID' => 'DESC' ) );

	if ( '' !== $filters['title'] ) {
		$query->set( 's', $filters['title'] );
		$query->set( 'search_columns', array( 'post_title' ) );
	}

	if ( $filters['category'] && ! $query->is_tax( 'podcast_category' ) ) {
		$tax_query   = (array) $query->get( 'tax_query', array() );
		$tax_query[] = array(
			'taxonomy' => 'podcast_category',
			'field'    => 'term_id',
			'terms'    => $filters['category'],
		);
		$query->set( 'tax_query', $tax_query );
	}
}
add_action( 'pre_get_posts', 'mm_voiceweb_podcast_archive_query' );

/** Let the parent theme resolve, version and defer its normal page assets. */
function mm_voiceweb_podcast_page_keys( array $keys ): array {
	if ( is_singular( 'podcast' ) ) {
		$keys[]  = 'podcast';
		$keys[]  = 'podcast-page';
		$post_id = get_queried_object_id();
		if ( ! post_password_required( $post_id ) && mm_voiceweb_podcast_summary( $post_id )['playable'] ) {
			$keys[] = 'podcast-player';
		}
	} elseif ( is_post_type_archive( 'podcast' ) || is_tax( 'podcast_category' ) ) {
		$keys[] = 'podcast';
		$keys[] = 'podcast-page';
		$keys[] = 'podcast-cards';
	} elseif ( is_front_page() && mm_voiceweb_home_podcasts() ) {
		$keys[] = 'podcast';
		$keys[] = 'podcast-cards';
	}

	return $keys;
}
add_filter( 'cn/page-keys', 'mm_voiceweb_podcast_page_keys', 40 );

/** Read only the audio IDs from ACF's cached repeater meta on listing pages. */
function mm_voiceweb_podcast_audio_ids( int $post_id ): array {
	$count = absint( get_post_meta( $post_id, 'podcast_episodes', true ) );
	$ids   = array();
	for ( $index = 0; $index < $count; $index++ ) {
		$ids[] = absint( get_post_meta( $post_id, "podcast_episodes_{$index}_audio", true ) );
	}
	return $ids;
}

/** Batch prime media for a grid, including covers, without loading the audio files. */
function mm_voiceweb_prime_podcast_media( array $collections ): void {
	$ids = array();
	foreach ( $collections as $collection ) {
		$ids[] = get_post_thumbnail_id( $collection );
		if ( ! post_password_required( $collection ) ) {
			array_push( $ids, ...mm_voiceweb_podcast_audio_ids( $collection->ID ) );
		}
	}
	_prime_post_caches( array_unique( array_filter( $ids ) ), false, true );
}

/** Never infer duration from file size, or present an incomplete sum as the total. */
function mm_voiceweb_podcast_summary( int $post_id ): array {
	$ids = mm_voiceweb_podcast_audio_ids( $post_id );
	_prime_post_caches( array_unique( array_filter( $ids ) ), false, true );

	$durations = array();
	$playable  = false;
	foreach ( $ids as $id ) {
		if ( isset( $durations[ $id ] ) ) {
			continue;
		}
		$durations[ $id ] = 0;
		if ( ! mm_voiceweb_podcast_is_audio( $id ) ) {
			continue;
		}
		$playable = true;
		$metadata = wp_get_attachment_metadata( $id );
		$length   = $metadata['length'] ?? 0;
		if ( is_numeric( $length ) && is_finite( (float) $length ) && $length > 0 ) {
			$durations[ $id ] = (int) round( (float) $length );
		}
	}

	$total = 0;
	if ( ! in_array( 0, $durations, true ) ) {
		foreach ( $ids as $id ) {
			$total += $durations[ $id ];
		}
	}

	return array(
		'count'     => count( $ids ),
		'duration'  => $total,
		'durations' => $durations,
		'playable'  => $playable,
	);
}

/** A localized media clock with no 24-hour wrap. */
function mm_voiceweb_podcast_clock( int $seconds ): string {
	$hours = intdiv( $seconds, HOUR_IN_SECONDS );
	$clock = sprintf( '%02d:%02d', intdiv( $seconds, MINUTE_IN_SECONDS ) % 60, $seconds % 60 );

	return cn_localize_digits( $hours ? $hours . ':' . $clock : $clock );
}

/** Use formatted ACF rows on the detail page only. Keep saved episodes readable without ACF. */
function mm_voiceweb_podcast_episodes( int $post_id ): array {
	if ( function_exists( 'get_field' ) ) {
		$episodes = get_field( 'podcast_episodes', $post_id );
		if ( is_array( $episodes ) ) {
			return $episodes;
		}
	}

	$episodes = array();
	foreach ( mm_voiceweb_podcast_audio_ids( $post_id ) as $index => $id ) {
		$episodes[] = array(
			'title'       => get_post_meta( $post_id, "podcast_episodes_{$index}_title", true ),
			'audio'       => $id,
			'description' => wpautop( get_post_meta( $post_id, "podcast_episodes_{$index}_description", true ) ),
		);
	}
	return $episodes;
}
