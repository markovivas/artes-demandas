<?php
/**
 * Uninstall script for Sistema Arte plugin.
 *
 * This file is called when the plugin is deleted through the WordPress admin.
 * It cleans up all data created by the plugin.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Remove all demands and their attachments.
$post_ids = get_posts(
	array(
		'post_type'      => 'arte_demanda',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
);

foreach ( $post_ids as $post_id ) {
	$final_art_ids      = get_post_meta( $post_id, '_arte_final_art_ids', true );
	$req_attachment_ids = get_post_meta( $post_id, '_arte_attachment_ids', true );
	$attachment_ids     = array_merge(
		array( (int) get_post_meta( $post_id, '_arte_attachment_id', true ) ),
		is_array( $req_attachment_ids ) ? array_map( 'intval', $req_attachment_ids ) : array(),
		is_array( $final_art_ids ) ? array_map( 'intval', $final_art_ids ) : array()
	);

	foreach ( array_unique( array_filter( $attachment_ids ) ) as $attachment_id ) {
		if ( get_post( $attachment_id ) ) {
			wp_delete_attachment( $attachment_id, true );
		}
	}

	wp_delete_post( $post_id, true );
}

// Remove options.
delete_option( 'arte_last_sequence_id' );
delete_option( 'arte_locations' );

// Remove taxonomy terms.
$terms = get_terms(
	array(
		'taxonomy'   => 'arte_status',
		'hide_empty' => false,
		'fields'     => 'ids',
	)
);

if ( ! is_wp_error( $terms ) ) {
	foreach ( $terms as $term_id ) {
		wp_delete_term( $term_id, 'arte_status' );
	}
}
