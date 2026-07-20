<?php
defined('MOODLE_INTERNAL') || die();

class restore_supermastermind_activity_structure_step extends restore_activity_structure_step {
    protected function define_structure() {
        $paths = [
            new restore_path_element('supermastermind', '/activity/supermastermind'),
        ];

        if ($this->get_setting_value('userinfo')) {
            $paths[] = new restore_path_element(
                'supermastermind_attempt',
                '/activity/supermastermind/attempts/attempt'
            );
        }

        return $this->prepare_activity_structure($paths);
    }

    protected function process_supermastermind($data) {
        global $DB;

        $data = (object)$data;
        $data->course = $this->get_courseid();

        if (!isset($data->progressionmode) || $data->progressionmode === '') {
            $data->progressionmode = 'sequential';
        }
        if (!isset($data->codelengths) || $data->codelengths === '') {
            $data->codelengths = '3,4,5,6,7';
        }
        if (!isset($data->grademode) || $data->grademode === '') {
            $data->grademode = 'none';
        }
        if (!isset($data->grademax) || (int)$data->grademax <= 0) {
            $data->grademax = 100;
        }

        $newitemid = $DB->insert_record('supermastermind', $data);
        $this->apply_activity_instance($newitemid);
    }

    protected function process_supermastermind_attempt($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->supermastermindid = $this->get_new_parentid('supermastermind');
        $data->userid = $this->get_mappingid('user', $data->userid);

        if ($data->userid) {
            $newid = $DB->insert_record('supermastermind_attempts', $data);
            $this->set_mapping('supermastermind_attempt', $oldid, $newid);
        }
    }

    protected function after_execute() {
        $this->add_related_files('mod_supermastermind', 'intro', null);
    }
}
