<?php
defined('MOODLE_INTERNAL') || die();

class backup_supermastermind_activity_structure_step extends backup_activity_structure_step {
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');

        $supermastermind = new backup_nested_element('supermastermind', ['id'], [
            'name', 'intro', 'introformat', 'progressionmode', 'codelengths',
            'grademode', 'grademax', 'timecreated', 'timemodified',
        ]);

        $attempts = new backup_nested_element('attempts');
        $attempt = new backup_nested_element('attempt', ['id'], [
            'userid', 'codelength', 'colors', 'won', 'guesses', 'points',
            'timems', 'timetext', 'helped', 'performancesummary', 'gamesummary',
            'timecompleted',
        ]);

        $supermastermind->add_child($attempts);
        $attempts->add_child($attempt);

        $supermastermind->set_source_table('supermastermind', ['id' => backup::VAR_ACTIVITYID]);

        if ($userinfo) {
            $attempt->set_source_table('supermastermind_attempts', [
                'supermastermindid' => backup::VAR_PARENTID,
            ]);
        }

        $attempt->annotate_ids('user', 'userid');
        $supermastermind->annotate_files('mod_supermastermind', 'intro', null);

        return $this->prepare_activity_structure($supermastermind);
    }
}
