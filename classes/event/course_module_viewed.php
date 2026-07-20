<?php
namespace mod_supermastermind\event;

defined('MOODLE_INTERNAL') || die();

/**
 * Standard module-view event.
 */
class course_module_viewed extends \core\event\course_module_viewed {

    protected function init() {
        $this->data['objecttable'] = 'supermastermind';
        parent::init();
    }

    public static function get_objectid_mapping() {
        return ['db' => 'supermastermind', 'restore' => 'supermastermind'];
    }
}
