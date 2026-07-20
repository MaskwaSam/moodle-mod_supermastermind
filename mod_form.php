<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');
require_once(__DIR__ . '/lib.php');

class mod_supermastermind_mod_form extends moodleform_mod {

    public function definition() {
        $mform = $this->_form;

        $mform->addElement('header', 'general', get_string('general', 'form'));
        $mform->addElement('text', 'name', get_string('supermastermindname', 'mod_supermastermind'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');

        $this->standard_intro_elements();

        $mform->addElement('header', 'gamesettings', get_string('gamesettings', 'mod_supermastermind'));
        $mform->addElement('select', 'progressionmode', get_string('progressionmode', 'mod_supermastermind'), [
            'defaultonly' => get_string('progression_defaultonly', 'mod_supermastermind'),
            'sequential' => get_string('progression_sequential', 'mod_supermastermind'),
            'locked' => get_string('progression_locked', 'mod_supermastermind'),
        ]);
        $mform->setDefault('progressionmode', 'sequential');
        $mform->addHelpButton('progressionmode', 'progressionmode', 'mod_supermastermind');

        $lengths = [];
        foreach (supermastermind_all_code_lengths() as $length) {
            $lengths[] = $mform->createElement('advcheckbox', 'codelength' . $length, '', (string)$length);
        }
        $mform->addGroup($lengths, 'codelengthgroup', get_string('availablecodelengths', 'mod_supermastermind'), [' '], false);
        foreach (supermastermind_all_code_lengths() as $length) {
            $mform->setDefault('codelength' . $length, 1);
        }
        $mform->addHelpButton('codelengthgroup', 'availablecodelengths', 'mod_supermastermind');

        $mform->addElement('header', 'gradingsection', get_string('gradingsection', 'mod_supermastermind'));
        $mform->addElement('select', 'grademode', get_string('grademode', 'mod_supermastermind'), [
            'none' => get_string('grademode_none', 'mod_supermastermind'),
            'selectedlengths' => get_string('grademode_selectedlengths', 'mod_supermastermind'),
        ]);
        $mform->setDefault('grademode', 'none');
        $mform->addHelpButton('grademode', 'grademode', 'mod_supermastermind');

        $mform->addElement('text', 'grademax', get_string('grademax', 'grades'), ['size' => 5]);
        $mform->setType('grademax', PARAM_INT);
        $mform->setDefault('grademax', 100);
        $mform->hideIf('grademax', 'grademode', 'eq', 'none');
        $mform->disabledIf('grademax', 'grademode', 'eq', 'none');

        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    public function data_preprocessing(&$defaultvalues) {
        if (!empty($defaultvalues['codelengths'])) {
            $enabled = supermastermind_parse_code_lengths($defaultvalues['codelengths']);
            foreach (supermastermind_all_code_lengths() as $length) {
                $defaultvalues['codelength' . $length] = in_array($length, $enabled, true) ? 1 : 0;
            }
        }
        if (isset($defaultvalues['grademode']) && $defaultvalues['grademode'] === 'bestpoints') {
            $defaultvalues['grademode'] = 'selectedlengths';
        }
    }
}
