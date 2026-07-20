<?php
namespace mod_supermastermind\privacy;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/supermastermind/lib.php');

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {

    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('supermastermind_attempts', [
            'supermastermindid' => 'privacy:metadata:attempts:supermastermindid',
            'userid' => 'privacy:metadata:attempts:userid',
            'codelength' => 'privacy:metadata:attempts:codelength',
            'colors' => 'privacy:metadata:attempts:colors',
            'won' => 'privacy:metadata:attempts:won',
            'guesses' => 'privacy:metadata:attempts:guesses',
            'points' => 'privacy:metadata:attempts:points',
            'timems' => 'privacy:metadata:attempts:timems',
            'timetext' => 'privacy:metadata:attempts:timetext',
            'helped' => 'privacy:metadata:attempts:helped',
            'performancesummary' => 'privacy:metadata:attempts:performancesummary',
            'gamesummary' => 'privacy:metadata:attempts:gamesummary',
            'timecompleted' => 'privacy:metadata:attempts:timecompleted',
        ], 'privacy:metadata:attempts');
        $collection->add_database_table('supermastermind_tokens', [
            'supermastermindid' => 'privacy:metadata:tokens:supermastermindid',
            'userid' => 'privacy:metadata:tokens:userid',
            'codelength' => 'privacy:metadata:tokens:codelength',
            'colors' => 'privacy:metadata:tokens:colors',
            'secret' => 'privacy:metadata:tokens:secret',
            'tokenhash' => 'privacy:metadata:tokens:tokenhash',
            'tabsessionid' => 'privacy:metadata:tokens:tabsessionid',
            'used' => 'privacy:metadata:tokens:used',
            'completed' => 'privacy:metadata:tokens:completed',
            'guesscount' => 'privacy:metadata:tokens:guesscount',
            'history' => 'privacy:metadata:tokens:history',
            'revealed' => 'privacy:metadata:tokens:revealed',
            'attemptid' => 'privacy:metadata:tokens:attemptid',
            'timestarted' => 'privacy:metadata:tokens:timestarted',
            'lastrevealrequestid' => 'privacy:metadata:tokens:lastrevealrequestid',
            'lastrevealposition' => 'privacy:metadata:tokens:lastrevealposition',
            'revealhistory' => 'privacy:metadata:tokens:revealhistory',
            'timecreated' => 'privacy:metadata:tokens:timecreated',
            'timeused' => 'privacy:metadata:tokens:timeused',
        ], 'privacy:metadata:tokens');
        return $collection;
    }

    public static function get_contexts_for_userid(int $userid): contextlist {
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :clevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'supermastermind'
                  JOIN {supermastermind_attempts} sa ON sa.supermastermindid = cm.instance
                 WHERE sa.userid = :userid";
        $contextlist = new contextlist();
        $contextlist->add_from_sql($sql, ['clevel' => CONTEXT_MODULE, 'userid' => $userid]);
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :clevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'supermastermind'
                  JOIN {supermastermind_tokens} st ON st.supermastermindid = cm.instance
                 WHERE st.userid = :userid";
        $contextlist->add_from_sql($sql, ['clevel' => CONTEXT_MODULE, 'userid' => $userid]);
        return $contextlist;
    }

    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }
        $sql = "SELECT sa.userid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'supermastermind'
                  JOIN {supermastermind_attempts} sa ON sa.supermastermindid = cm.instance
                 WHERE cm.id = :cmid";
        $userlist->add_from_sql('userid', $sql, ['cmid' => $context->instanceid]);
        $sql = "SELECT st.userid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'supermastermind'
                  JOIN {supermastermind_tokens} st ON st.supermastermindid = cm.instance
                 WHERE cm.id = :cmid";
        $userlist->add_from_sql('userid', $sql, ['cmid' => $context->instanceid]);
    }

    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_module) {
                continue;
            }
            $cm = get_coursemodule_from_id('supermastermind', $context->instanceid);
            if (!$cm) {
                continue;
            }
            $rows = $DB->get_records('supermastermind_attempts', [
                'supermastermindid' => $cm->instance,
                'userid' => $userid,
            ], 'timecompleted ASC');
            $attempts = [];
            foreach ($rows as $row) {
                $attempts[] = [
                    'codelength' => (int)$row->codelength,
                    'colors' => (int)$row->colors,
                    'won' => (bool)$row->won,
                    'guesses' => (int)$row->guesses,
                    'points' => (float)$row->points,
                    'timems' => (int)$row->timems,
                    'timetext' => $row->timetext,
                    'helped' => (bool)$row->helped,
                    'performancesummary' => $row->performancesummary,
                    'gamesummary' => $row->gamesummary,
                    'timecompleted' => userdate($row->timecompleted),
                ];
            }
            writer::with_context($context)->export_data(
                [get_string('pluginname', 'mod_supermastermind')],
                (object)[
                    'attempts' => $attempts,
                    'transienttokens' => self::exportable_tokens($cm->instance, $userid),
                ]
            );
        }
    }

    private static function exportable_tokens($supermastermindid, $userid): array {
        global $DB;
        $rows = $DB->get_records('supermastermind_tokens', [
            'supermastermindid' => $supermastermindid,
            'userid' => $userid,
        ], 'timecreated ASC');

        $tokens = [];
        $expiry = time() - DAYSECS;
        foreach ($rows as $row) {
            $isplayable = empty($row->used) && empty($row->completed) && (int)$row->timecreated >= $expiry;
            $tokens[] = [
                'codelength' => (int)$row->codelength,
                'colors' => (int)$row->colors,
                // Operational credentials are redacted while the game can still be played.
                'secret' => $isplayable ? null : $row->secret,
                'tokenhash' => $isplayable ? null : $row->tokenhash,
                'tabsessionid' => $row->tabsessionid,
                'playablecredentialsredacted' => $isplayable,
                'used' => (bool)$row->used,
                'completed' => (bool)$row->completed,
                'guesscount' => (int)$row->guesscount,
                'history' => $row->history,
                'revealed' => $row->revealed,
                'attemptid' => !empty($row->attemptid) ? (int)$row->attemptid : null,
                'timestarted' => !empty($row->timestarted) ? userdate($row->timestarted) : '',
                'lastrevealrequestid' => $row->lastrevealrequestid,
                'lastrevealposition' => !empty($row->lastrevealposition) ? (int)$row->lastrevealposition : null,
                'revealhistory' => $row->revealhistory,
                'timecreated' => userdate($row->timecreated),
                'timeused' => !empty($row->timeused) ? userdate($row->timeused) : '',
            ];
        }
        return $tokens;
    }

    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if (!$context instanceof \context_module) {
            return;
        }
        $cm = get_coursemodule_from_id('supermastermind', $context->instanceid);
        if (!$cm) {
            return;
        }
        $DB->delete_records('supermastermind_tokens', ['supermastermindid' => $cm->instance]);
        $DB->delete_records('supermastermind_attempts', ['supermastermindid' => $cm->instance]);
        $activity = $DB->get_record('supermastermind', ['id' => $cm->instance]);
        if ($activity) {
            $lock = \mod_supermastermind\local\token_lock::acquire_grade((int)$activity->id);
            try {
                supermastermind_grade_item_update($activity, 'reset');
            } finally {
                $lock->release();
            }
        }
    }

    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_module) {
                continue;
            }
            $cm = get_coursemodule_from_id('supermastermind', $context->instanceid);
            if (!$cm) {
                continue;
            }
            $DB->delete_records('supermastermind_tokens', [
                'supermastermindid' => $cm->instance,
                'userid' => $userid,
            ]);
            $DB->delete_records('supermastermind_attempts', [
                'supermastermindid' => $cm->instance,
                'userid' => $userid,
            ]);
            $activity = $DB->get_record('supermastermind', ['id' => $cm->instance]);
            if ($activity) {
                supermastermind_update_grades($activity, $userid);
            }
        }
    }

    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }
        $cm = get_coursemodule_from_id('supermastermind', $context->instanceid);
        if (!$cm) {
            return;
        }
        list($insql, $params) = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);
        $params['supermastermindid'] = $cm->instance;
        $DB->delete_records_select('supermastermind_tokens',
            "supermastermindid = :supermastermindid AND userid {$insql}", $params);
        $DB->delete_records_select('supermastermind_attempts',
            "supermastermindid = :supermastermindid AND userid {$insql}", $params);
        $activity = $DB->get_record('supermastermind', ['id' => $cm->instance]);
        if ($activity) {
            foreach ($userlist->get_userids() as $userid) {
                supermastermind_update_grades($activity, (int)$userid);
            }
        }
    }
}
