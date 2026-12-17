<?php
/**
 * Uninstall cleanup for Local Registered Avatars.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'lra_guest_mode' );
delete_option( 'lra_unassigned_mode' );
delete_metadata( 'user', 0, '_lra_avatar', '', true );

$uploads   = wp_upload_dir();
$avatar_dir = rtrim( (string) $uploads['basedir'], '/\\' ) . '/local-avatars';
if ( is_dir( $avatar_dir ) ) {
	$files = glob( $avatar_dir . '/*' );
	if ( is_array( $files ) ) {
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}
	@rmdir( $avatar_dir );
}
