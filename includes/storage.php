<?php
/**
 * Storage: where snapshots live, the dedicated log, and retention.
 *
 * @package UbacRoleBackup
 */

defined( 'ABSPATH' ) || exit;

/* -------------------------------------------------------------------------
 * Option location and name
 * ---------------------------------------------------------------------- */

/**
 * Real name of the roles option for THIS installation.
 *
 * Derived from the table prefix rather than hard-coded: the same file then
 * works unchanged on installations that share one database under several
 * distinct table prefixes, as a production site and its staging copy often do.
 *
 * @return string Option name, for example wp_user_roles.
 */
function ubac_role_backup_option_name() {
    global $wpdb;
    return $wpdb->get_blog_prefix() . 'user_roles';
}

/**
 * Snapshot directory.
 *
 * A directory of the plugin's own inside uploads, resolved at runtime, and in
 * it one directory whose name cannot be guessed. The access rules dropped
 * beside the snapshots only bind servers that read .htaccess; on nginx the
 * unguessable name is what keeps a snapshot from being fetched by its URL.
 *
 * @return string Absolute path, no trailing slash.
 */
function ubac_role_backup_dir() {

    $default = ubac_role_backup_base_dir() . '/' . ubac_role_backup_token();

    /**
     * Filters the directory holding the snapshots.
     *
     * For a site that would rather keep them elsewhere, outside the web root
     * for instance. The directory returned here is used as it is: nothing
     * unguessable is added to it.
     *
     * @since 2.0.0
     *
     * @param string $dir Absolute path, no trailing slash.
     */
    return untrailingslashit( (string) apply_filters( 'ubac_role_backup_directory', $default ) );
}

/**
 * The plugin's own directory inside uploads.
 *
 * @return string Absolute path, no trailing slash.
 */
function ubac_role_backup_base_dir() {
    $uploads = wp_get_upload_dir();

    return untrailingslashit( $uploads['basedir'] ) . '/dahuconcept-role-backup';
}

/**
 * Name of the unguessable directory, drawn once and then kept.
 *
 * Uninstalling removes the option and keeps the snapshots, so a missing option
 * does not mean there is nothing on the disk: a directory left by an earlier
 * installation is taken up again rather than orphaned next to a new one.
 *
 * @return string 32 letters and digits.
 */
function ubac_role_backup_token() {
    $token = get_option( 'ubac_role_backup_token' );

    if ( is_string( $token ) && preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
        return $token;
    }

    $token = ubac_role_backup_find_token();

    if ( '' === $token ) {
        $token = wp_generate_password( 32, false, false );
    }

    update_option( 'ubac_role_backup_token', $token );

    return $token;
}

/**
 * Looks for a snapshot directory left by an earlier installation.
 *
 * @return string Its name, the most recently written one, or an empty string.
 */
function ubac_role_backup_find_token() {
    $base   = ubac_role_backup_base_dir();
    $found  = '';
    $newest = -1;

    if ( ! is_dir( $base ) ) {
        return $found;
    }

    foreach ( (array) scandir( $base ) as $entry ) {
        if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', (string) $entry ) || ! is_dir( $base . '/' . $entry ) ) {
            continue;
        }

        $written = (int) filemtime( $base . '/' . $entry );

        if ( $written > $newest ) {
            $newest = $written;
            $found  = $entry;
        }
    }

    return $found;
}

/**
 * Creates the directory when needed and drops the access guards.
 *
 * .htaccess covers Apache. index.php prevents a directory listing on a server
 * that ignores .htaccess, and it goes into the parent as well: a listing there
 * would print the one name that must not be known.
 *
 * @return bool True when the directory exists and is writable.
 */
function ubac_role_backup_ensure_dir() {
    $dir  = ubac_role_backup_dir();
    $base = ubac_role_backup_base_dir();

    if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
        return false;
    }

    ubac_role_backup_guard_dir( $dir );

    if ( dirname( $dir ) === $base ) {
        ubac_role_backup_guard_dir( $base );
    }

    return is_dir( $dir ) && is_writable( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- checks the plugin's own directory before writing, from cron, where WP_Filesystem is not initialised.
}

/**
 * Drops an .htaccess and an index.php into a directory that has none.
 *
 * @param string $dir Absolute path, no trailing slash.
 * @return void
 */
function ubac_role_backup_guard_dir( $dir ) {
    $htaccess = $dir . '/.htaccess';
    if ( ! file_exists( $htaccess ) ) {
        @file_put_contents( $htaccess, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n" );
    }

    $index = $dir . '/index.php';
    if ( ! file_exists( $index ) ) {
        @file_put_contents( $index, "<?php\n// Silence.\n" );
    }
}

/* -------------------------------------------------------------------------
 * Reading and reloading the roles past every cache
 * ---------------------------------------------------------------------- */

/**
 * Reads the roles option straight from the options table.
 *
 * get_option() is served from the object cache, so on a site with Redis or
 * Memcached it can answer with a copy minutes old. Everything this plugin
 * does — freezing a state, diffing a snapshot, deciding what to restore —
 * is worthless if it is reasoning about a copy rather than about the table.
 *
 * @return array Roles as stored, or an empty array when the row is missing.
 */
function ubac_role_backup_read_db_roles() {
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading past the object cache is the entire point.
    $raw = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            ubac_role_backup_option_name()
        )
    );

    if ( null === $raw ) {
        return array();
    }

    $value = maybe_unserialize( $raw );

    return is_array( $value ) ? $value : array();
}

/**
 * Refills the in-memory roles object from the table.
 *
 * WordPress keeps every role in ONE option, and WP_Roles holds a copy of it
 * in memory. Every write of that option — add_role(), remove_role(),
 * WP_Role::add_cap() — rewrites the WHOLE option from that copy. A copy that
 * is out of date therefore does not merely fail to see a role: it ERASES it,
 * because the role is absent from the array being written back.
 *
 * Which makes this call mandatory on a restore path, in both directions. A
 * restore that adds a role through add_role() while the in-memory copy is
 * stale writes the stale array plus one role, deleting whatever the copy had
 * not heard about. And a restore that writes the option directly leaves that
 * copy stale behind it, so the next add_cap() of the same request undoes the
 * restore. A rescue tool that loses roles while restoring them is worse than
 * no rescue tool.
 *
 * The site is named before reading as well as after: for_site() with no
 * argument recalibrates role_key on the CURRENT site, so a network plugin
 * that switched blogs without restoring would otherwise have this reading
 * site A while the write went to site B.
 *
 * @return void
 */
function ubac_role_backup_reload_roles() {
    $roles   = function_exists( 'wp_roles' ) ? wp_roles() : null;
    $site_id = get_current_blog_id();

    if ( is_object( $roles ) && method_exists( $roles, 'for_site' ) ) {
        $roles->for_site( $site_id );
    }

    wp_cache_delete( 'alloptions', 'options' );
    wp_cache_delete( 'notoptions', 'options' );
    wp_cache_delete( ubac_role_backup_option_name(), 'options' );

    // And again, to load back what the table really holds now that the cache
    // no longer stands in the way.
    if ( is_object( $roles ) && method_exists( $roles, 'for_site' ) ) {
        $roles->for_site( $site_id );
    }
}

/* -------------------------------------------------------------------------
 * Logging
 * ---------------------------------------------------------------------- */

/**
 * Write to this plugin's own log file.
 *
 * Deliberately not the general PHP error log: on a busy site that log is
 * drowned in other plugins' noise, and a role quietly disappearing is exactly
 * the kind of event that would be lost in it. A dedicated file keeps the
 * history readable, which is the whole point of having one.
 *
 * Rotated once past 2 MB, so the file cannot grow without bound.
 *
 * Log lines are written in English and are deliberately NOT translatable: a
 * technical journal is read while diagnosing an incident, often by someone
 * other than the site's own administrator, and it is more useful when its
 * wording does not depend on the locale that happened to be active.
 *
 * @param string $message The line to record.
 * @return void
 */
function ubac_role_backup_log( $message ) {
    $file = ubac_role_backup_dir() . '/backup.log';

    if ( file_exists( $file ) && filesize( $file ) > 2 * 1024 * 1024 ) {
        @rename( $file, $file . '.1' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- rotates the plugin's own log inside its private directory, from cron, where WP_Filesystem is not initialised.
    }

    $line = '[' . gmdate( 'Y-m-d H:i:s' ) . ' UTC] ' . $message . "\n";

    // Falling back to the PHP log is better than losing the line entirely.
    //
    // The reason sits ON THE ANNOTATION'S OWN LINE, not under it: PHPCS
    // honours a phpcs:ignore only when it immediately precedes the code.
    // With the justification wrapped onto a second line, the line really
    // preceding the call was the comment's continuation, the annotation
    // suppressed nothing, and the error_log warning reached the reviewer.
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- writes to the plugin's own protected log file, and falls back to the PHP log rather than losing the line; both paths deliberate.
    if ( ! @error_log( $line, 3, $file ) ) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- See above.
        error_log( '[DahuConcept Role Backup] ' . $message );
    }
}

/**
 * A short description of what triggered the current request.
 *
 * Recorded with every snapshot so a cron run can be told apart from something
 * a person did, which is the first question asked when reading the log back.
 *
 * @return string
 */
function ubac_role_backup_context() {
    $bits = array();

    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        $bits[] = 'WP-CLI';
    }
    if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
        $bits[] = 'CRON';
    }
    if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
        $bits[] = 'AJAX';
    }
    if ( is_admin() ) {
        $bits[] = 'ADMIN';
    }
    if ( empty( $bits ) ) {
        $bits[] = 'FRONT';
    }

    $user = 'not-logged-in';
    if ( function_exists( 'wp_get_current_user' ) ) {
        $u = wp_get_current_user();
        if ( $u && ! empty( $u->user_login ) ) {
            $user = $u->user_login . '#' . $u->ID;
        }
    }

    return 'context=' . implode( '+', $bits ) . ' | user=' . $user;
}


/* -------------------------------------------------------------------------
 * Retention
 * ---------------------------------------------------------------------- */

/**
 * Prunes the surplus snapshots.
 *
 * Base rule: the N most recent of each kind are kept.
 *
 * IMPORTANT EXCEPTION: the snapshot holding the MOST roles over the recent
 * window is never deleted. Without it, a run of repeated disappearances would
 * rotate the retention until no kept copy held the lost roles any more: the
 * safety net would empty itself, silently, in precisely the scenario it exists
 * to cover. On a tie in role count the oldest wins: that is the one reaching
 * furthest back before the incident.
 *
 * @return array<int, string> File names actually deleted.
 */
function ubac_role_backup_prune() {
    $all = ubac_role_backup_list();

    if ( empty( $all ) ) {
        return array();
    }

    $limits = array(
        'daily'  => UBAC_ROLE_BACKUP_KEEP_DAILY,
        'change' => UBAC_ROLE_BACKUP_KEEP_CHANGE,
        'manual' => UBAC_ROLE_BACKUP_KEEP_CHANGE,
    );

    // Protected snapshot: the richest in roles over the window.
    $protected = ubac_role_backup_best_recent( $all );

    $seen    = array();
    $deleted = array();

    foreach ( $all as $meta ) {
        $type = $meta['type'];

        if ( ! isset( $seen[ $type ] ) ) {
            $seen[ $type ] = 0;
        }
        $seen[ $type ]++;

        $limit = isset( $limits[ $type ] ) ? $limits[ $type ] : UBAC_ROLE_BACKUP_KEEP_CHANGE;

        if ( $seen[ $type ] <= $limit ) {
            continue;
        }

        if ( $protected && $meta['file'] === $protected['file'] ) {
            ubac_role_backup_log( sprintf(
                'PURGE: %1$s kept despite the limit (best recent snapshot, %2$d roles).',
                $meta['file'],
                $meta['count']
            ) );
            continue;
        }

        /* wp_delete_file() RATHER THAN unlink(), AND THE RESULT IS MEASURED.
         * It returns NOTHING, so testing its return value would count every
         * deletion as a failure. The absence of the file is the proof, and
         * clearstatcache() is what makes file_exists() answer about the disk
         * rather than about what PHP remembers from a moment ago. */
        wp_delete_file( $meta['path'] );
        clearstatcache( true, $meta['path'] );

        if ( ! file_exists( $meta['path'] ) ) {
            $deleted[] = $meta['file'];
        }
    }

    if ( ! empty( $deleted ) ) {
        ubac_role_backup_log( sprintf(
            'PURGE: snapshots deleted (%1$d): %2$s',
            count( $deleted ),
            implode( ', ', $deleted )
        ) );
    }

    return $deleted;
}

/**
 * The snapshot richest in roles over the protection window.
 *
 * On a tie the oldest is kept, because it reaches furthest back.
 *
 * @param array<int, array>|null $all Inventory to search, or null to read it.
 * @return array|null Snapshot metadata, or null when the window is empty.
 */
function ubac_role_backup_best_recent( $all = null ) {
    if ( null === $all ) {
        $all = ubac_role_backup_list();
    }

    $floor = time() - ( UBAC_ROLE_BACKUP_BEST_WINDOW_DAYS * DAY_IN_SECONDS );
    $best  = null;

    foreach ( $all as $meta ) {
        if ( $meta['timestamp'] < $floor ) {
            continue;
        }
        if ( null === $best
            || $meta['count'] > $best['count']
            || ( $meta['count'] === $best['count'] && $meta['timestamp'] < $best['timestamp'] ) ) {
            $best = $meta;
        }
    }

    return $best;
}
