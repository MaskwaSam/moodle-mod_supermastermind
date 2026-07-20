<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/supermastermind/backup/moodle2/restore_supermastermind_stepslib.php');

class restore_supermastermind_activity_task extends restore_activity_task {
    protected function define_my_settings() {
    }

    protected function define_my_steps() {
        $this->add_step(new restore_supermastermind_activity_structure_step(
            'supermastermind_structure',
            'supermastermind.xml'
        ));
    }

    public static function define_decode_contents() {
        return [
            new restore_decode_content('supermastermind', ['intro'], 'supermastermind'),
        ];
    }

    public static function define_decode_rules() {
        return [
            new restore_decode_rule(
                'SUPERMASTERMINDVIEWBYID',
                '/mod/supermastermind/view.php?id=$1',
                'course_module'
            ),
            new restore_decode_rule('SUPERMASTERMINDINDEX', '/mod/supermastermind/index.php?id=$1', 'course'),
        ];
    }

    public static function define_restore_log_rules() {
        return [
            new restore_log_rule('supermastermind', 'add', 'view.php?id={course_module}', '{supermastermind}'),
            new restore_log_rule('supermastermind', 'update', 'view.php?id={course_module}', '{supermastermind}'),
            new restore_log_rule('supermastermind', 'view', 'view.php?id={course_module}', '{supermastermind}'),
        ];
    }

    public static function define_restore_log_rules_for_course() {
        return [
            new restore_log_rule('supermastermind', 'view all', 'index.php?id={course}', null),
        ];
    }
}
