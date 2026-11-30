<?php
/**
 * Restoring roles from a snapshot.
 *
 * @package UbacRoleBackup
 */

defined( 'ABSPATH' ) || exit;

/* -------------------------------------------------------------------------
 * Restoring
 * ---------------------------------------------------------------------- */

/**
 * Says what a snapshot would take away from the administrator role.
 *
 * A FULL replacement writes the roles option exactly as the snapshot holds
 * it. If that snapshot has no `administrator` role, or an administrator
 * without `manage_options`, the write succeeds and nobody can open an admin
 * screen again — including this one, which is the only place the restore
 * could be undone from. The site is then reachable only through WP-CLI or the
 * database, which is precisely the situation this plugin exists to prevent.
 *
 * The confirmation checkbox on the screen does not cover this: the person
 * ticking it is told the roles will be replaced, not that they are about to
 * lock themselves out.
 *
 * There is deliberately NO override. A caller who really wants that state can
 * write the option themselves; a rescue tool should not hand out the one
 * action it cannot rescue anyone from.
 *
 * Checking the `administrator` role is not enough on its own: a full
 * replacement also DELETES every role the snapshot does not carry. A site
 * whose real administrators hold a custom role would pass a check that only
 * looks at `administrator`, and lose that role in the same write. So the
 * accounts are looked at too: at least one existing user must hold a role
 * that the snapshot keeps AND that can manage options.
 *
 * @param array $roles Roles as the snapshot holds them.
 * @return string Empty when the snapshot is safe, otherwise what is missing:
 *                'administrator', 'manage_options' or 'personne'.
 */
function ubac_role_backup_lockout_risk( $roles ) {
    if ( ! is_array( $roles ) || ! isset( $roles['administrator'] ) || ! is_array( $roles['administrator'] ) ) {
        return 'administrator';
    }

    $caps = isset( $roles['administrator']['capabilities'] ) && is_array( $roles['administrator']['capabilities'] )
        ? $roles['administrator']['capabilities']
        : array();

    // WordPress stores a capability as a boolean, and an explicit false means
    // the capability is DENIED. `empty()` covers both the missing key and the
    // denial; a `isset()` test would let `'manage_options' => false` through.
    if ( empty( $caps['manage_options'] ) ) {
        return 'manage_options';
    }

    /*
     * On a network, a super admin keeps every capability whatever the roles
     * option says, so there is always someone left to put things right.
     */
    /*
     * `get_super_admins()` rend la liste du réglage `site_admins`, qui tient
     * des IDENTIFIANTS DE CONNEXION, pas des comptes : elle vaut `['admin']`
     * par défaut, et peut nommer quelqu'un qui n'existe plus. Un seul compte
     * réel suffit, et il faut qu'il en reste un.
     */
    if ( is_multisite() ) {
        foreach ( (array) get_super_admins() as $login ) {
            if ( get_user_by( 'login', $login ) ) {
                return '';
            }
        }
    }

    // Every role the snapshot keeps that could still administer the site.
    $gardiens = array();

    foreach ( $roles as $slug => $definition ) {
        $capacites = ( is_array( $definition ) && isset( $definition['capabilities'] ) && is_array( $definition['capabilities'] ) )
            ? $definition['capabilities']
            : array();

        if ( ! empty( $capacites['manage_options'] ) ) {
            $gardiens[] = $slug;
        }
    }

    /*
     * One account is enough, so the query stops at the first. `get_users()`
     * with `role__in` reads the usermeta, which is exactly what WordPress
     * itself reads when deciding what someone may do.
     */
    /*
     * `role__in` VIDE ne filtre rien : WP_User_Query rendrait alors tous les
     * comptes du site, et le garde conclurait que quelqu'un peut encore
     * administrer. Le cas est aujourd'hui inatteignable — le contrôle
     * précédent garantit `administrator` — mais il le deviendrait au premier
     * déplacement de ces deux blocs, et il ne rougirait nulle part.
     */
    if ( empty( $gardiens ) ) {
        return 'personne';
    }

    $porteurs = get_users( array(
        'role__in' => $gardiens,
        'number'   => 1,
        'orderby'  => 'ID',
        'fields'   => 'ID',
    ) );

    if ( empty( $porteurs ) ) {
        return 'personne';
    }

    return '';
}

/**
 * Restores roles from a snapshot.
 *
 * ADDITIVE mode (the default): only the roles present in the snapshot and
 * ABSENT from the database are recreated. Nothing is deleted, and a role that
 * is already present is left untouched, even if its capabilities have changed
 * since.
 *
 * That default is not decorative caution. A naive restore that simply put back
 * the array as it stood on a given date would delete every role created since:
 * the rescue tool would reproduce exactly the bug it is meant to repair. Full
 * replacement remains available, but it has to be asked for explicitly.
 *
 * @param string $filename Bare snapshot file name, no path.
 * @param bool   $full     True to replace the whole option instead of adding.
 * @return array|WP_Error Result array, or WP_Error when the snapshot is unusable.
 */
function ubac_role_backup_restore( $filename, $full = false ) {
    $snapshot = ubac_role_backup_load( $filename );

    if ( is_wp_error( $snapshot ) ) {
        return $snapshot;
    }

    $origin = ubac_role_backup_check_origin( $snapshot );

    if ( is_wp_error( $origin ) ) {
        return $origin;
    }

    // A FULL REPLACEMENT IS REFUSED WHEN IT WOULD LOCK EVERYONE OUT, and it
    // is refused HERE, before the safety snapshot is written: a restore that
    // will not happen should not leave a snapshot behind suggesting it did.
    if ( $full ) {
        $risk = ubac_role_backup_lockout_risk( $snapshot['roles'] );

        if ( 'administrator' === $risk ) {
            return new WP_Error(
                'ubac_role_backup_lockout',
                sprintf(
                    /* translators: %s: snapshot file name. */
                    __( 'Refused: %s has no administrator role, and replacing every role with it would leave nobody able to open an admin screen. Restore in additive mode instead, or pick another snapshot.', 'dahuconcept-role-backup' ),
                    $snapshot['file']
                )
            );
        }

        if ( 'personne' === $risk ) {
            return new WP_Error(
                'ubac_role_backup_lockout',
                sprintf(
                    /* translators: %s: snapshot file name. */
                    __( 'Refused: no account holds a role that %s keeps and that can manage options. A full replacement deletes every role the snapshot does not carry, so this one would leave nobody able to open an admin screen. Give an account a role the snapshot keeps first, or pick another snapshot.', 'dahuconcept-role-backup' ),
                    $snapshot['file']
                )
            );
        }

        if ( 'manage_options' === $risk ) {
            return new WP_Error(
                'ubac_role_backup_lockout',
                sprintf(
                    /* translators: %s: snapshot file name. */
                    __( 'Refused: in %s the administrator role cannot manage options, and replacing every role with it would leave nobody able to open an admin screen. Additive mode will not repair this either, since it leaves an existing role alone: pick a snapshot taken before the capability was lost.', 'dahuconcept-role-backup' ),
                    $snapshot['file']
                )
            );
        }
    }

    // THE IN-MEMORY ROLES ARE REFILLED FROM THE TABLE BEFORE ANYTHING IS
    // WRITTEN. WordPress keeps every role in one option and rewrites the
    // WHOLE option from its in-memory copy, so a stale copy does not merely
    // fail to see a role: it erases it. Both branches below write that
    // option — add_role() through the core API, update_option() directly —
    // so both would restore from, and write back, whatever the copy had not
    // heard about. See ubac_role_backup_reload_roles().
    ubac_role_backup_reload_roles();

    /*
     * A safety net for the safety net: the current state is frozen before any
     * change is made, so a restore that goes wrong stays reversible.
     *
     * THE RETURN IS CHECKED, and a FULL replacement is refused when the net
     * could not be hung. An unwritable directory is not a detail here: the
     * additive mode only ever adds, but a full replacement overwrites the
     * whole option, and without that copy there is nothing to come back to.
     */
    $current = ubac_role_backup_read_current();
    $filet   = null;

    if ( ! empty( $current ) ) {
        $filet = ubac_role_backup_write( 'manual', $current, array(
            'evenement' => 'avant_restauration',
            'source'    => $snapshot['file'],
        ) );
    }

    /*
     * `! empty( $current )` : quand l'option des rôles est vide ou absente, il
     * n'y a RIEN à mettre de côté, et le filet n'a pas échoué — il n'avait pas
     * lieu d'être. C'est aussi le cas où un remplacement complet est le remède
     * et ne détruit rien. Sans cette condition, le refus tombait sur ce
     * cas-là en accusant un dossier parfaitement sain.
     */
    if ( $full && ! empty( $current ) && ( is_wp_error( $filet ) || ! is_array( $filet ) || empty( $filet['file'] ) ) ) {
        return new WP_Error(
            'ubac_role_backup_no_safety_net',
            // Le chemin du dossier n'est PAS imprimé : ce message s'affiche
            // sur un écran d'administration dont les captures partent sur
            // wordpress.org, et un chemin absolu y donne le nom d'un serveur
            // et parfois celui d'un client. L'écran dit déjà où le dossier se
            // trouve, dans sa ligne d'état.
            __( 'Refused: the current roles could not be saved to the snapshot directory, so a full replacement would not be reversible. Make that directory writable and try again.', 'dahuconcept-role-backup' )
        );
    }

    $diff = ubac_role_backup_diff( $snapshot );

    if ( $full ) {
        $ok = update_option( ubac_role_backup_option_name(), $snapshot['roles'] );

        // Writing the option directly leaves WP_Roles holding the state from
        // before the restore. The next write of that option in this request —
        // one add_cap() is enough — would rewrite the table from that copy and
        // undo everything just restored.
        ubac_role_backup_reload_roles();

        ubac_role_backup_log( sprintf(
            'FULL RESTORE from %1$s | roles restored: %2$s | roles overwritten: %3$s | %4$s',
            $snapshot['file'],
            implode( ', ', ubac_role_backup_slugs( $snapshot['roles'] ) ),
            empty( $diff['nouveaux'] ) ? '(none)' : implode( ', ', $diff['nouveaux'] ),
            ubac_role_backup_context()
        ) );

        return array(
            'mode'      => 'full',
            'restaures' => ubac_role_backup_slugs( $snapshot['roles'] ),
            'supprimes' => $diff['nouveaux'],
            'ecrit'     => (bool) $ok,
        );
    }

    if ( empty( $diff['manquants'] ) ) {
        return array(
            'mode'      => 'additif',
            'restaures' => array(),
            'echecs'    => array(),
            'message'   => __( 'No role missing: nothing to restore.', 'dahuconcept-role-backup' ),
        );
    }

    $restored = array();
    $failed   = array();

    foreach ( $diff['manquants'] as $slug ) {
        $definition = $snapshot['roles'][ $slug ];

        $name = isset( $definition['name'] ) ? $definition['name'] : $slug;
        $caps = ( isset( $definition['capabilities'] ) && is_array( $definition['capabilities'] ) )
            ? $definition['capabilities']
            : array();

        // add_role() is used rather than writing the option directly: the core
        // API updates the in-memory WP_Roles object at the same time as the
        // database, which avoids an inconsistency for the rest of the current
        // request.
        $result = add_role( $slug, $name, $caps );

        if ( null === $result ) {
            $failed[] = $slug;
        } else {
            $restored[] = $slug;
        }
    }

    ubac_role_backup_log( sprintf(
        'ADDITIVE RESTORE from %1$s | restored: %2$s | failures: %3$s | %4$s',
        $snapshot['file'],
        empty( $restored ) ? '(none)' : implode( ', ', $restored ),
        empty( $failed ) ? '(none)' : implode( ', ', $failed ),
        ubac_role_backup_context()
    ) );

    return array(
        'mode'      => 'additif',
        'restaures' => $restored,
        'echecs'    => $failed,
    );
}

