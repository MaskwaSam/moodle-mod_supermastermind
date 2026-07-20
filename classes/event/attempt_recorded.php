<?php
namespace mod_supermastermind\event;

defined('MOODLE_INTERNAL') || die();

class attempt_recorded extends \core\event\base {

    protected function init() {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
        $this->data['objecttable'] = 'supermastermind_attempts';
    }

    public static function get_name() {
        return get_string('eventattemptrecorded', 'mod_supermastermind');
    }

    public function get_description() {
        $length = isset($this->other['codelength']) ? $this->other['codelength'] : '?';
        $guesses = isset($this->other['guesses']) ? $this->other['guesses'] : '?';
        $won = !empty($this->other['won']) ? 'won' : 'lost';
        return "User {$this->userid} recorded a {$won} Super Master Mind game of length {$length} in {$guesses} guesses.";
    }

    public function get_url() {
        return new \moodle_url('/mod/supermastermind/view.php', ['id' => $this->contextinstanceid]);
    }

    public static function get_objectid_mapping() {
        return ['db' => 'supermastermind_attempts', 'restore' => 'supermastermind_attempt'];
    }

    public static function get_other_mapping() {
        return [
            'supermastermindid' => ['db' => 'supermastermind', 'restore' => 'supermastermind'],
        ];
    }
}
