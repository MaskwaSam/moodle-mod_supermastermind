<?php
namespace mod_supermastermind\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Cross-database application locks for one-use attempt tokens.
 */
final class token_lock {

    /**
     * Acquire a named plugin lock.
     *
     * @param string $key Stable lock key.
     * @return \core\lock\lock
     */
    private static function acquire_named(string $key) {
        $factory = \core\lock\lock_config::get_lock_factory('mod_supermastermind');
        $lock = $factory->get_lock($key, 10);
        if (!$lock) {
            throw new \moodle_exception('errorlocktimeout', 'mod_supermastermind');
        }
        return $lock;
    }

    /**
     * Acquire the lock for a token hash.
     *
     * @param string $tokenhash SHA-256 token hash.
     * @return \core\lock\lock
     */
    public static function acquire(string $tokenhash) {
        return self::acquire_named('token:' . $tokenhash);
    }

    /**
     * Serialize token replacement for one user's activity session.
     *
     * @param int $supermastermindid Activity id.
     * @param int $userid User id.
     * @return \core\lock\lock
     */
    public static function acquire_start(int $supermastermindid, int $userid) {
        return self::acquire_named("start:{$supermastermindid}:{$userid}");
    }

    /** Serialize grade calculation and gradebook writes for one activity. */
    public static function acquire_grade(int $supermastermindid) {
        return self::acquire_named("grade:{$supermastermindid}");
    }
}
