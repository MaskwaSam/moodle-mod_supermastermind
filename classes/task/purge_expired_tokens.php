<?php
namespace mod_supermastermind\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Purges expired attempt tokens after their idempotency window closes.
 */
class purge_expired_tokens extends \core\task\scheduled_task {

    public function get_name() {
        return get_string('taskpurgeexpiredtokens', 'mod_supermastermind');
    }

    public function execute() {
        global $DB;
        $expiry = time() - DAYSECS;
        $records = $DB->get_records_select('supermastermind_tokens',
            '((completed = 0 AND used = 0 AND timecreated < :unfinishedexpiry)
              OR ((completed = 1 OR used = 1)
                  AND (CASE WHEN timeused > 0 THEN timeused ELSE timecreated END) < :finishedexpiry))', [
                'unfinishedexpiry' => $expiry,
                'finishedexpiry' => $expiry,
            ], 'id ASC', 'id, tokenhash');
        foreach ($records as $candidate) {
            $lock = \mod_supermastermind\local\token_lock::acquire((string)$candidate->tokenhash);
            try {
                $record = $DB->get_record('supermastermind_tokens', ['id' => $candidate->id]);
                if (!$record) {
                    continue;
                }
                $expiryreference = ((int)$record->completed === 1 || (int)$record->used === 1)
                        && !empty($record->timeused)
                    ? (int)$record->timeused
                    : (int)$record->timecreated;
                if ($expiryreference < $expiry) {
                    $DB->delete_records('supermastermind_tokens', ['id' => $record->id]);
                }
            } finally {
                $lock->release();
            }
        }
    }
}
