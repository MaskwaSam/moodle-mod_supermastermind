<?php
namespace mod_supermastermind\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/supermastermind/lib.php');

use context_module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

class start_attempt extends external_api {

    /** Maximum unfinished tokens retained for one user/activity/code-length slot. */
    private const MAX_UNFINISHED_TOKENS = 8;

    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'codelength' => new external_value(PARAM_INT, 'Code length'),
            'clienttoken' => new external_value(PARAM_ALPHANUMEXT,
                'Client-generated token retained across retries', VALUE_DEFAULT, ''),
            'requestid' => new external_value(PARAM_ALPHANUMEXT,
                'Unique id for this logical start operation', VALUE_DEFAULT, ''),
            'tabsessionid' => new external_value(PARAM_ALPHANUMEXT,
                'Stable browser-tab session identity', VALUE_DEFAULT, ''),
            'replacetoken' => new external_value(PARAM_ALPHANUMEXT,
                'Unused token explicitly abandoned by this browser, possibly at another code length', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute_returns() {
        return new external_single_structure([
            'token' => new external_value(PARAM_ALPHANUMEXT, 'One-use attempt token'),
            'codelength' => new external_value(PARAM_INT, 'Code length'),
            'colors' => new external_value(PARAM_INT, 'Color count used by the game'),
            'expires' => new external_value(PARAM_INT, 'Unix expiry timestamp'),
            'requestid' => new external_value(PARAM_ALPHANUMEXT, 'Echoed logical operation id'),
        ]);
    }

    public static function execute($cmid, $codelength, $clienttoken = '', $requestid = '',
            $tabsessionid = '', $replacetoken = '') {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'codelength' => $codelength,
            'clienttoken' => $clienttoken,
            'requestid' => $requestid,
            'tabsessionid' => $tabsessionid,
            'replacetoken' => $replacetoken,
        ]);

        $cm = get_coursemodule_from_id('supermastermind', $params['cmid'], 0, false, MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
        require_login($course, false, $cm);
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/supermastermind:submit', $context);

        $supermastermind = $DB->get_record('supermastermind', ['id' => $cm->instance], '*', MUST_EXIST);
        $length = (int)$params['codelength'];
        if (!in_array($length, supermastermind_all_code_lengths(), true)) {
            throw new \invalid_parameter_exception('code length out of range');
        }
        if (!in_array($length, supermastermind_effective_lengths($supermastermind), true)) {
            throw new \invalid_parameter_exception('code length is not enabled');
        }
        if (!supermastermind_length_is_unlocked($supermastermind, $USER->id, $length)) {
            throw new \invalid_parameter_exception('code length is locked');
        }

        $token = strtolower(trim((string)$params['clienttoken']));
        if ($token === '') {
            // Retain compatibility with callers from the previous release.
            $token = bin2hex(random_bytes(32));
        } else if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            throw new \invalid_parameter_exception('valid client attempt token is required');
        }
        $requestid = strtolower(trim((string)$params['requestid']));
        if ($requestid === '') {
            $requestid = bin2hex(random_bytes(16));
        } else if (!preg_match('/^[a-f0-9]{32}$/', $requestid)) {
            throw new \invalid_parameter_exception('valid start request id is required');
        }
        $tabsessionid = strtolower(trim((string)$params['tabsessionid']));
        if ($tabsessionid !== '' && !preg_match('/^[a-f0-9]{32}$/', $tabsessionid)) {
            throw new \invalid_parameter_exception('valid tab session id is required');
        }
        $replacetoken = strtolower(trim((string)$params['replacetoken']));
        if ($replacetoken !== '' && !preg_match('/^[a-f0-9]{64}$/', $replacetoken)) {
            throw new \invalid_parameter_exception('valid replacement attempt token is required');
        }
        if ($replacetoken !== '' && hash_equals($token, $replacetoken)) {
            throw new \invalid_parameter_exception('replacement token must differ from the new token');
        }

        $colors = supermastermind_colors_for_length($length);
        $tokenhash = hash('sha256', $token);
        $replacehash = $replacetoken === '' ? '' : hash('sha256', $replacetoken);
        $now = time();
        $lock = \mod_supermastermind\local\token_lock::acquire_start(
            (int)$supermastermind->id,
            (int)$USER->id
        );
        try {
            self::purge_expired_slot_tokens((int)$supermastermind->id, (int)$USER->id, $length, $now);

            $slotrecords = $DB->get_records('supermastermind_tokens', [
                'supermastermindid' => $supermastermind->id,
                'userid' => $USER->id,
                'codelength' => $length,
                'used' => 0,
                'completed' => 0,
            ], 'timecreated ASC, id ASC', 'id, tokenhash, tabsessionid, timestarted');
            $hashes = array_values(array_unique(array_filter([$replacehash, $tokenhash])));
            $sametabrecords = [];
            if ($tabsessionid !== '') {
                $sametabrecords = $DB->get_records('supermastermind_tokens', [
                    'supermastermindid' => $supermastermind->id,
                    'userid' => $USER->id,
                    'tabsessionid' => $tabsessionid,
                    'used' => 0,
                    'completed' => 0,
                    'timestarted' => 0,
                ], 'timecreated ASC, id ASC', 'id, tokenhash');
                foreach ($sametabrecords as $sametabrecord) {
                    $hashes[] = (string)$sametabrecord->tokenhash;
                }
            }
            foreach ($slotrecords as $slotrecord) {
                $samebrowser = $tabsessionid !== ''
                    && hash_equals($tabsessionid, (string)($slotrecord->tabsessionid ?? ''));
                if ($samebrowser || (int)$slotrecord->timestarted === 0) {
                    $hashes[] = (string)$slotrecord->tokenhash;
                }
            }
            $hashes = array_values(array_unique($hashes));
            sort($hashes, SORT_STRING);
            $tokenlocks = [];
            foreach ($hashes as $hash) {
                $tokenlocks[] = \mod_supermastermind\local\token_lock::acquire($hash);
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $existing = $DB->get_record('supermastermind_tokens', ['tokenhash' => $tokenhash]);
                if ($existing) {
                    if ((int)$existing->supermastermindid !== (int)$supermastermind->id
                            || (int)$existing->userid !== (int)$USER->id
                            || (int)$existing->codelength !== $length) {
                        throw new \invalid_parameter_exception('client attempt token is already in use');
                    }
                    if ($tabsessionid !== '' && !empty($existing->tabsessionid)
                            && !hash_equals($tabsessionid, (string)$existing->tabsessionid)) {
                        throw new \invalid_parameter_exception('client attempt token belongs to another browser tab');
                    }
                    $expiryreference = ((int)$existing->completed === 1 || (int)$existing->used === 1)
                            && !empty($existing->timeused)
                        ? (int)$existing->timeused
                        : (int)$existing->timecreated;
                    if ($expiryreference < $now - DAYSECS) {
                        throw new \invalid_parameter_exception('client attempt token has expired');
                    }
                    if ($tabsessionid !== '' && empty($existing->tabsessionid)) {
                        $DB->set_field('supermastermind_tokens', 'tabsessionid', $tabsessionid,
                            ['id' => $existing->id]);
                    }
                    // A lost Ajax response can safely retry the same logical start.
                    $transaction->allow_commit();
                    return [
                        'token' => $token,
                        'codelength' => $length,
                        'colors' => (int)$existing->colors,
                        'expires' => $expiryreference + DAYSECS,
                        'requestid' => $requestid,
                    ];
                }

                if ($replacehash !== '') {
                    $replacement = $DB->get_record('supermastermind_tokens', ['tokenhash' => $replacehash]);
                    if ($replacement && ((int)$replacement->supermastermindid !== (int)$supermastermind->id
                            || (int)$replacement->userid !== (int)$USER->id
                            || ($tabsessionid !== '' && !empty($replacement->tabsessionid)
                                && !hash_equals($tabsessionid, (string)$replacement->tabsessionid)))) {
                        throw new \invalid_parameter_exception('replacement token does not match this game');
                    }
                    // A pre-guess length change legitimately replaces the tab's old game
                    // with a game in a different slot. Ownership and tab identity, rather
                    // than code length, define whether that abandoned token is replaceable.
                    // The old no-progress row may already have been reclaimed at the
                    // unfinished-token cap. Missing therefore means already abandoned,
                    // and the tab can safely continue its recovery operation.
                    if ($replacement && ((int)$replacement->used !== 0 || (int)$replacement->completed !== 0
                            || (int)$replacement->timestarted !== 0)) {
                        throw new \invalid_parameter_exception('replacement token has already started');
                    }
                    if ($replacement) {
                        $DB->delete_records('supermastermind_tokens', ['id' => $replacement->id]);
                    }
                }

                // A page reload keeps its sessionStorage identity but generates a fresh
                // attempt token. Replace that tab's unreachable, zero-progress token at
                // any code length without affecting started games or other browser tabs.
                foreach ($sametabrecords as $sametabrecord) {
                    $current = $DB->get_record('supermastermind_tokens', ['id' => $sametabrecord->id]);
                    if ($current && (int)$current->used === 0 && (int)$current->completed === 0
                            && (int)$current->timestarted === 0
                            && hash_equals($tabsessionid, (string)($current->tabsessionid ?? ''))) {
                        $DB->delete_records('supermastermind_tokens', ['id' => $current->id]);
                    }
                }

                $unfinished = $DB->count_records('supermastermind_tokens', [
                    'supermastermindid' => $supermastermind->id,
                    'userid' => $USER->id,
                    'codelength' => $length,
                    'used' => 0,
                    'completed' => 0,
                ]);

                // Browser tabs do not provide a reliable close signal. If abandoned pages
                // have filled the safety cap, reclaim only games with no accepted guesses.
                // Per-token locks and a fresh row check keep a concurrently starting game.
                if ($unfinished >= self::MAX_UNFINISHED_TOKENS) {
                    foreach ($slotrecords as $candidate) {
                        $current = $DB->get_record('supermastermind_tokens', ['id' => $candidate->id]);
                        if (!$current || (int)$current->used !== 0 || (int)$current->completed !== 0
                                || (int)$current->timestarted !== 0) {
                            continue;
                        }
                        $DB->delete_records('supermastermind_tokens', ['id' => $current->id]);
                        $unfinished--;
                        if ($unfinished < self::MAX_UNFINISHED_TOKENS) {
                            break;
                        }
                    }
                }
                if ($unfinished >= self::MAX_UNFINISHED_TOKENS) {
                    throw new \moodle_exception('toomanyunfinished', 'mod_supermastermind');
                }

                $secret = [];
                for ($i = 0; $i < $length; $i++) {
                    $secret[] = random_int(1, $colors);
                }
                $DB->insert_record('supermastermind_tokens', (object)[
                    'supermastermindid' => $supermastermind->id,
                    'userid' => $USER->id,
                    'codelength' => $length,
                    'colors' => $colors,
                    'secret' => implode(',', $secret),
                    'tokenhash' => $tokenhash,
                    'tabsessionid' => $tabsessionid === '' ? null : $tabsessionid,
                    'used' => 0,
                    'completed' => 0,
                    'guesscount' => 0,
                    'history' => '[]',
                    'revealed' => '',
                    'attemptid' => null,
                    'timestarted' => 0,
                    'lastrevealrequestid' => null,
                    'lastrevealposition' => null,
                    'revealhistory' => '[]',
                    'timecreated' => $now,
                    'timeused' => 0,
                ]);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            } finally {
                foreach (array_reverse($tokenlocks) as $tokenlock) {
                    $tokenlock->release();
                }
            }
        } finally {
            $lock->release();
        }

        return [
            'token' => $token,
            'codelength' => $length,
            'colors' => $colors,
            'expires' => $now + DAYSECS,
            'requestid' => $requestid,
        ];
    }

    /**
     * Delete only rows which remain expired after their per-token lock is acquired.
     */
    private static function purge_expired_slot_tokens(int $supermastermindid, int $userid,
            int $length, int $now): void {
        global $DB;

        $records = $DB->get_records_select('supermastermind_tokens',
            'supermastermindid = :supermastermindid AND userid = :userid AND codelength = :codelength
             AND used = 0 AND completed = 0 AND timecreated < :expiry', [
                'supermastermindid' => $supermastermindid,
                'userid' => $userid,
                'codelength' => $length,
                'expiry' => $now - DAYSECS,
            ], '', 'id, tokenhash');
        foreach ($records as $candidate) {
            $tokenlock = \mod_supermastermind\local\token_lock::acquire((string)$candidate->tokenhash);
            try {
                $current = $DB->get_record('supermastermind_tokens', ['id' => $candidate->id]);
                if ($current && (int)$current->used === 0 && (int)$current->completed === 0
                        && (int)$current->timecreated < $now - DAYSECS) {
                    $DB->delete_records('supermastermind_tokens', ['id' => $current->id]);
                }
            } finally {
                $tokenlock->release();
            }
        }
    }
}
