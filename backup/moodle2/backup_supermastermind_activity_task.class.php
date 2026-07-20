<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/supermastermind/backup/moodle2/backup_supermastermind_stepslib.php');

class backup_supermastermind_activity_task extends backup_activity_task {
    protected function define_my_settings() {
    }

    protected function define_my_steps() {
        $this->add_step(new backup_supermastermind_activity_structure_step(
            'supermastermind_structure',
            'supermastermind.xml'
        ));
    }

    public static function encode_content_links($content) {
        global $CFG;

        $base = preg_quote($CFG->wwwroot, '/');

        $search = '/(' . $base . '\/mod\/supermastermind\/view.php\?id\=)([0-9]+)/';
        $content = preg_replace($search, '$@SUPERMASTERMINDVIEWBYID*$2@$', $content);

        $search = '/(' . $base . '\/mod\/supermastermind\/index.php\?id\=)([0-9]+)/';
        $content = preg_replace($search, '$@SUPERMASTERMINDINDEX*$2@$', $content);

        return $content;
    }
}
