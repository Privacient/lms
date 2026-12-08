<?php
/**
 * Upgrade steps.
 *
 * `db/install.xml` is only read when a plugin is installed for the first time.
 * Anything added later has to be applied here too, or existing installations
 * silently miss it.
 */
defined('MOODLE_INTERNAL') || die();

function xmldb_local_privacient_upgrade($oldversion) {
    global $CFG, $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026091004) {
        $table = new xmldb_table('local_privacient_content');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('kind', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, 'other');
        $table->add_field('title', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('description', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('tags', XMLDB_TYPE_CHAR, '500', null, null, null, null);
        $table->add_field('filename', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('mimetype', XMLDB_TYPE_CHAR, '128', null, null, null, null);
        $table->add_field('filesize', XMLDB_TYPE_INTEGER, '20', null, null, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('createdby', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('kind', XMLDB_INDEX_NOTUNIQUE, ['kind']);
        $table->add_index('timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026091004, 'local', 'privacient');
    }

    if ($oldversion < 2026091006) {
        // Content is either global (tenantid 0, shared with every tenant) or
        // owned by exactly one console tenant and invisible to the others.
        $table = new xmldb_table('local_privacient_content');
        $field = new xmldb_field('tenantid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'id');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $index = new xmldb_index('tenantid', XMLDB_INDEX_NOTUNIQUE, ['tenantid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026091006, 'local', 'privacient');
    }

    if ($oldversion < 2026091007) {
        // Optional cover image per item. The file lives in the `poster`
        // filearea keyed by the same itemid; this only records its name.
        $table = new xmldb_table('local_privacient_content');
        $field = new xmldb_field('posterfilename', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'filename');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026091007, 'local', 'privacient');
    }

    if ($oldversion < 2026091008) {
        $table = new xmldb_table('local_privacient_content');
        $field = new xmldb_field('cmid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'courseid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026091008, 'local', 'privacient');
    }

    if ($oldversion < 2026091028) {
        $service = $DB->get_record('external_services', ['shortname' => 'iomadservice']);
        if ($service && !$DB->record_exists('external_services_functions', [
            'externalserviceid' => $service->id,
            'functionname' => 'local_privacient_ensure_learner',
        ])) {
            $DB->insert_record('external_services_functions', (object) [
                'externalserviceid' => $service->id,
                'functionname' => 'local_privacient_ensure_learner',
            ]);
        }
        upgrade_plugin_savepoint(true, 2026091028, 'local', 'privacient');
    }

    if ($oldversion < 2026091029) {
        // Give every existing company its own SP entity ID. Until this, the
        // console handed out the site-wide metadata URL to every tenant.
        $companies = $DB->get_records('local_iomad_companies', null, '', 'id');
        foreach ($companies as $company) {
            \local_privacient\saml_sp::ensure_entity_id((int) $company->id);
        }
        upgrade_plugin_savepoint(true, 2026091029, 'local', 'privacient');
    }

    if ($oldversion < 2026091030) {
        // Pre-provisioned roster users are auth=manual. SAML was configured
        // with anyauth off, so Azure accepted them and Moodle then showed
        // "not authorized to access Moodle".
        $companies = $DB->get_records('local_iomad_companies', null, '', 'id');
        foreach ($companies as $company) {
            if ((string) get_config('auth_iomadsaml2', "idpmetadata_{$company->id}") !== '') {
                \local_privacient\saml_sp::allow_roster_sso((int) $company->id);
            }
        }
        upgrade_plugin_savepoint(true, 2026091030, 'local', 'privacient');
    }

    if ($oldversion < 2026091031) {
        $companies = $DB->get_records('local_iomad_companies', null, '', 'id');
        foreach ($companies as $company) {
            if ((string) get_config('auth_iomadsaml2', "idpmetadata_{$company->id}") !== '') {
                \local_privacient\saml_sp::allow_roster_sso((int) $company->id);
            }
        }
        upgrade_plugin_savepoint(true, 2026091031, 'local', 'privacient');
    }

    if ($oldversion < 2026091032) {
        // SP endpoints used to carry the company id, so anyone could walk /1,
        // /2, /3 and read every customer's metadata. Mint a token per company
        // and re-point the entity IDs at it.
        $companies = $DB->get_records('local_iomad_companies', null, '', 'id');
        foreach ($companies as $company) {
            \local_privacient\saml_sp::ensure_entity_id((int) $company->id);
        }
        upgrade_plugin_savepoint(true, 2026091032, 'local', 'privacient');
    }

    if ($oldversion < 2026091033) {
        // Ask for an email NameID. The plugin's default asks for a transient
        // one, which Entra ID answers with an opaque per-session value that
        // matches no account: "logged in successfully as '7zr9jup9...=' but do
        // not have an account in Moodle".
        $companies = $DB->get_records('local_iomad_companies', null, '', 'id');
        foreach ($companies as $company) {
            if ((string) get_config('auth_iomadsaml2', "idpmetadata_{$company->id}") !== '') {
                \local_privacient\saml_sp::allow_roster_sso((int) $company->id);
            }
        }
        upgrade_plugin_savepoint(true, 2026091033, 'local', 'privacient');
    }

    if ($oldversion < 2026092201) {
        // The console's team-member delete now removes the learner here too.
        // Registered on the console's own service (privacient-ws-setup.php
        // creates it) and on iomadservice where an older install used that.
        foreach (['privacient_training', 'iomadservice'] as $shortname) {
            $service = $DB->get_record('external_services', ['shortname' => $shortname]);
            if ($service && !$DB->record_exists('external_services_functions', [
                'externalserviceid' => $service->id,
                'functionname' => 'local_privacient_delete_learner',
            ])) {
                $DB->insert_record('external_services_functions', (object) [
                    'externalserviceid' => $service->id,
                    'functionname' => 'local_privacient_delete_learner',
                ]);
            }
        }
        upgrade_plugin_savepoint(true, 2026092201, 'local', 'privacient');
    }

    if ($oldversion < 2026120801) {
        $syscontext = context_system::instance();

        // Content Hub files: every logged-in learner of every company could
        // fetch any item through pluginfile.php, because the authenticated-user
        // role held viewcontent. Learners never use this file area (they play
        // material through course activities); only the console's web-service
        // account does.
        //
        // First make sure every role that manages content can still view it,
        // whatever an older setup gave it, so the console keeps listing and
        // serving items. Then take the capability away from the user roles.
        $keep = [];
        $managers = $DB->get_records('role_capabilities', [
            'capability' => 'local/privacient:managecontent',
            'contextid' => $syscontext->id,
            'permission' => CAP_ALLOW,
        ]);
        foreach ($managers as $rc) {
            $keep[(int) $rc->roleid] = true;
            assign_capability('local/privacient:viewcontent', CAP_ALLOW, $rc->roleid, $syscontext->id, true);
        }
        $userroles = get_archetype_roles('user');
        if (!empty($CFG->defaultuserroleid)) {
            $userroles[$CFG->defaultuserroleid] = (object) ['id' => $CFG->defaultuserroleid];
        }
        foreach ($userroles as $role) {
            if (empty($keep[(int) $role->id])) {
                unassign_capability('local/privacient:viewcontent', $role->id, $syscontext->id);
            }
        }

        // Launch links: the one-day lifetime never took effect, because the
        // setting's old one-week default had already been written to config
        // and the code's fallback only applies when nothing is stored. Lower a
        // stored value that is still that old default; leave anything an
        // administrator chose on purpose.
        if ((int) get_config('local_privacient', 'launchttl') === 604800) {
            set_config('launchttl', 86400, 'local_privacient');
        }

        upgrade_plugin_savepoint(true, 2026120801, 'local', 'privacient');
    }

    return true;
}
