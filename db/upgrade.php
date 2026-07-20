<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_supermastermind_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026050807) {
        $DB->set_field('supermastermind', 'grademode', 'selectedlengths', ['grademode' => 'bestpoints']);
        upgrade_mod_savepoint(true, 2026050807, 'supermastermind');
    }

    if ($oldversion < 2026050808) {
        $table = new xmldb_table('supermastermind_tokens');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('supermastermindid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('codelength', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, null);
        $table->add_field('colors', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, null);
        $table->add_field('secret', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, null);
        $table->add_field('tokenhash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('used', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeused', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_supermastermind', XMLDB_KEY_FOREIGN, ['supermastermindid'], 'supermastermind', ['id']);
        $table->add_key('fk_user', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);

        $table->add_index('ix_smm_tokenhash', XMLDB_INDEX_UNIQUE, ['tokenhash']);
        $table->add_index('ix_smm_token_user', XMLDB_INDEX_NOTUNIQUE, ['supermastermindid', 'userid', 'codelength', 'used']);
        $table->add_index('ix_smm_token_time', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026050808, 'supermastermind');
    }

    if ($oldversion < 2026050809) {
        $table = new xmldb_table('supermastermind_tokens');

        $field = new xmldb_field('completed', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'used');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('guesscount', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'completed');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('history', XMLDB_TYPE_TEXT, null, null, null, null, null, 'guesscount');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026050809, 'supermastermind');
    }

    if ($oldversion < 2026050810) {
        upgrade_mod_savepoint(true, 2026050810, 'supermastermind');
    }

    if ($oldversion < 2026050811) {
        upgrade_mod_savepoint(true, 2026050811, 'supermastermind');
    }

    if ($oldversion < 2026050812) {
        upgrade_mod_savepoint(true, 2026050812, 'supermastermind');
    }

    if ($oldversion < 2026050813) {
        upgrade_mod_savepoint(true, 2026050813, 'supermastermind');
    }

    if ($oldversion < 2026050814) {
        upgrade_mod_savepoint(true, 2026050814, 'supermastermind');
    }

    if ($oldversion < 2026050815) {
        upgrade_mod_savepoint(true, 2026050815, 'supermastermind');
    }

    if ($oldversion < 2026050816) {
        upgrade_mod_savepoint(true, 2026050816, 'supermastermind');
    }

    if ($oldversion < 2026050817) {
        upgrade_mod_savepoint(true, 2026050817, 'supermastermind');
    }

    if ($oldversion < 2026050818) {
        upgrade_mod_savepoint(true, 2026050818, 'supermastermind');
    }

    if ($oldversion < 2026050819) {
        upgrade_mod_savepoint(true, 2026050819, 'supermastermind');
    }

    if ($oldversion < 2026050820) {
        $table = new xmldb_table('supermastermind_tokens');
        $field = new xmldb_field('revealed', XMLDB_TYPE_CHAR, '32', null, null, null, null, 'history');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026050820, 'supermastermind');
    }

    if ($oldversion < 2026060601) {
        upgrade_mod_savepoint(true, 2026060601, 'supermastermind');
    }

    if ($oldversion < 2026060602) {
        upgrade_mod_savepoint(true, 2026060602, 'supermastermind');
    }

    if ($oldversion < 2026071501) {
        $table = new xmldb_table('supermastermind_tokens');
        $field = new xmldb_field('attemptid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'revealed');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $key = new xmldb_key('fk_attempt', XMLDB_KEY_FOREIGN, ['attemptid'], 'supermastermind_attempts', ['id']);
        if (!$dbman->key_exists($table, $key)) {
            $dbman->add_key($table, $key);
        }

        upgrade_mod_savepoint(true, 2026071501, 'supermastermind');
    }

    if ($oldversion < 2026071502) {
        $table = new xmldb_table('supermastermind_tokens');

        $field = new xmldb_field('timestarted', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0',
            'attemptid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('lastrevealrequestid', XMLDB_TYPE_CHAR, '32', null, null, null, null,
            'timestarted');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('lastrevealposition', XMLDB_TYPE_INTEGER, '2', null, null, null, null,
            'lastrevealrequestid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026071502, 'supermastermind');
    }

    if ($oldversion < 2026071503) {
        // Reliability and privacy hardening release; no schema changes.
        upgrade_mod_savepoint(true, 2026071503, 'supermastermind');
    }

    if ($oldversion < 2026071504) {
        // Browser recovery, responsive controls, and testability hardening; no schema changes.
        upgrade_mod_savepoint(true, 2026071504, 'supermastermind');
    }

    if ($oldversion < 2026071505) {
        // Moodle 5.2 external API and PHPUnit 11 compatibility; no schema changes.
        upgrade_mod_savepoint(true, 2026071505, 'supermastermind');
    }

    if ($oldversion < 2026071506) {
        $table = new xmldb_table('supermastermind_tokens');
        $field = new xmldb_field('revealhistory', XMLDB_TYPE_TEXT, null, null, null, null, null,
            'lastrevealposition');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026071506, 'supermastermind');
    }

    if ($oldversion < 2026071507) {
        $table = new xmldb_table('supermastermind_tokens');
        $field = new xmldb_field('tabsessionid', XMLDB_TYPE_CHAR, '32', null, null, null, null,
            'tokenhash');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $index = new xmldb_index('ix_smm_token_tab', XMLDB_INDEX_NOTUNIQUE,
            ['supermastermindid', 'userid', 'codelength', 'tabsessionid', 'used']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, 2026071507, 'supermastermind');
    }

    if ($oldversion < 2026071701) {
        // Cross-length attempt replacement fix; no schema changes.
        upgrade_mod_savepoint(true, 2026071701, 'supermastermind');
    }

    if ($oldversion < 2026071702) {
        // Capability UX, global start serialization, and packaged-game privacy hardening.
        upgrade_mod_savepoint(true, 2026071702, 'supermastermind');
    }

    if ($oldversion < 2026071703) {
        // New installs receive these archetype defaults from db/access.php. Existing
        // sites need the equivalent system-context grants without replacing any
        // explicit permission already configured by an administrator.
        $systemcontext = \context_system::instance();
        foreach (['teacher', 'editingteacher', 'manager'] as $archetype) {
            foreach (get_archetype_roles($archetype) as $role) {
                if (!$DB->record_exists('role_capabilities', [
                        'roleid' => $role->id,
                        'contextid' => $systemcontext->id,
                        'capability' => 'mod/supermastermind:submit',
                    ])) {
                    assign_capability('mod/supermastermind:submit', CAP_ALLOW, $role->id, $systemcontext->id);
                }
            }
        }
        upgrade_mod_savepoint(true, 2026071703, 'supermastermind');
    }

    return true;
}
