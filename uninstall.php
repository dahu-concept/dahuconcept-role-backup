<?php
/**
 * Uninstall routine.
 *
 * The snapshots are NOT deleted. They are the whole point of the plugin: a
 * safety net kept precisely for the day something goes wrong with the roles,
 * and uninstalling is often a step in reinstalling or in switching tools. A
 * routine that wiped them would be most destructive exactly when the site had
 * a role problem to fix.
 *
 * The directory is left in place and reported, so the site owner removes it
 * knowingly. Only the plugin's own options and its scheduled event go.
 *
 * @package UbacRoleBackup
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Clean one site.
 *
 * @return void
 */
function ubac_role_backup_uninstall_site() {

	// The welcome screen's own three flags.
	//
	// They are interface state, not the shop's data, which is why they sit
	// BEFORE any “remove data on uninstall” guard: whatever a shop chose to
	// keep, a reinstall has to greet it again. `includes/ubac-welcome.php`
	// writes them with update_option(), so they outlive the plugin unless
	// they are deleted here — and the welcome screen and the guided tour
	// would then stay silent for good, with nothing on screen to explain why.
	delete_option( 'ubac_welcome_seen_ubac-role-backup' );
	// The same keys under the new slug: the key is built at runtime from the
	// slug, so it changed when the slug did. Without these three lines, an
	// update from the Ubac-named version leaves orphans that nothing names
	// any more.
	delete_option( 'ubac_welcome_seen_dahuconcept-role-backup' );
	delete_option( 'ubac_welcome_pending_ubac-role-backup' );
	delete_option( 'ubac_welcome_pending_dahuconcept-role-backup' );
	delete_option( 'ubac_welcome_tour_ubac-role-backup' );
	delete_option( 'ubac_welcome_tour_dahuconcept-role-backup' );

	$timestamp = wp_next_scheduled( 'ubac_role_backup_daily' );

	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'ubac_role_backup_daily' );
	}

	wp_clear_scheduled_hook( 'ubac_role_backup_daily' );

	delete_option( 'ubac_role_backup_last' );

	// The snapshots stay, and so does their directory: a later installation
	// finds it again by looking inside uploads/dahuconcept-role-backup/.
	delete_option( 'ubac_role_backup_token' );
}

if ( is_multisite() ) {
	$ubac_role_backup_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $ubac_role_backup_site_ids as $ubac_role_backup_site_id ) {
		switch_to_blog( $ubac_role_backup_site_id );
		ubac_role_backup_uninstall_site();
		restore_current_blog();
	}
} else {
	ubac_role_backup_uninstall_site();
}
