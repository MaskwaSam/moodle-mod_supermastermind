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

class reveal_color extends external_api {

    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'attempttoken' => new external_value(PARAM_ALPHANUMEXT, 'Server-issued one-use attempt token'),
            'codelength' => new external_value(PARAM_INT, 'Code length'),
            'requestid' => new external_value(PARAM_ALPHANUMEXT, 'Unique id for this logical reveal operation'),
        ]);
    }

    public static function execute_returns() {
        return new external_single_structure([
            'position' => new external_value(PARAM_INT, 'One-based secret-code position revealed'),
            'color' => new external_value(PARAM_INT, 'Color at the revealed position'),
            'revealedcount' => new external_value(PARAM_INT, 'Number of revealed colors on this token'),
            'requestid' => new external_value(PARAM_ALPHANUMEXT, 'Echoed logical operation id'),
        ]);
    }

    public static function execute($cmid, $attempttoken, $codelength, $requestid) {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'attempttoken' => $attempttoken,
            'codelength' => $codelength,
            'requestid' => $requestid,
        ]);

        $cm = get_coursemodule_from_id('supermastermind', $params['cmid'], 0, false, MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
        require_login($course, false, $cm);
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/supermastermind:submit', $context);

        $supermastermind = $DB->get_record('supermastermind', ['id' => $cm->instance], '*', MUST_EXIST);
        $length = (int)$params['codelength'];
        $token = trim((string)$params['attempttoken']);
        if ($token === '' || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
            throw new \invalid_parameter_exception('valid attempt token is required');
        }
        $requestid = strtolower(trim((string)$params['requestid']));
        if (!preg_match('/^[a-f0-9]{32}$/', $requestid)) {
            throw new \invalid_parameter_exception('valid reveal request id is required');
        }

        $tokenhash = hash('sha256', $token);
        $lock = \mod_supermastermind\local\token_lock::acquire($tokenhash);
        $transaction = $DB->start_delegated_transaction();
        try {
            $record = $DB->get_record('supermastermind_tokens', ['tokenhash' => $tokenhash]);
            if (!$record || (int)$record->supermastermindid !== (int)$supermastermind->id
                    || (int)$record->userid !== (int)$USER->id
                    || (int)$record->codelength !== $length) {
                throw new \invalid_parameter_exception('attempt token does not match this game');
            }
            $expiryreference = ((int)$record->completed === 1 || (int)$record->used === 1)
                    && !empty($record->timeused)
                ? (int)$record->timeused
                : (int)$record->timecreated;
            if ($expiryreference < time() - DAYSECS) {
                throw new \invalid_parameter_exception('attempt token has expired');
            }
            if (!supermastermind_length_is_unlocked($supermastermind, $USER->id, $length)) {
                throw new \invalid_parameter_exception('code length is locked');
            }

            $colors = (int)$record->colors;
            $secret = self::parse_code($record->secret, $length, $colors);
            $revealed = self::parse_revealed_positions(isset($record->revealed) ? $record->revealed : '', $length);
            try {
                $revealhistory = empty($record->revealhistory)
                    ? []
                    : json_decode((string)$record->revealhistory, false, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \invalid_parameter_exception('saved reveal history is invalid');
            }
            if (!is_array($revealhistory)) {
                throw new \invalid_parameter_exception('saved reveal history is invalid');
            }
            if (!$revealhistory && !empty($record->lastrevealrequestid)) {
                $revealhistory[] = (object)[
                    'requestid' => (string)$record->lastrevealrequestid,
                    'position' => (int)$record->lastrevealposition,
                    'revealedcount' => count($revealed),
                ];
            }
            $retryentry = null;
            foreach ($revealhistory as $entry) {
                if (is_object($entry) && isset($entry->requestid)
                        && hash_equals((string)$entry->requestid, $requestid)) {
                    $retryentry = $entry;
                    break;
                }
            }
            $isretry = $retryentry !== null;
            if ($isretry) {
                $position = isset($retryentry->position) ? (int)$retryentry->position : 0;
                if ($position < 1 || $position > $length || !in_array($position, $revealed, true)) {
                    throw new \invalid_parameter_exception('saved reveal retry state is invalid');
                }
                $revealedcount = isset($retryentry->revealedcount)
                    ? (int)$retryentry->revealedcount
                    : count($revealed);
                $transaction->allow_commit();
            } else {
                if ((int)$record->used !== 0 || (int)$record->completed !== 0) {
                    throw new \invalid_parameter_exception('attempt token is invalid or already complete');
                }
                $maxreveals = ($length <= 4) ? 1 : 2;
                if (count($revealed) >= $maxreveals) {
                    throw new \invalid_parameter_exception('too many revealed colors for this token');
                }

                $available = [];
                for ($position = 1; $position <= $length; $position++) {
                    if (!in_array($position, $revealed, true)) {
                        $available[] = $position;
                    }
                }
                if (!$available) {
                    throw new \invalid_parameter_exception('no unrevealed colors remain');
                }

                $position = $available[random_int(0, count($available) - 1)];
                $revealed[] = $position;
                sort($revealed, SORT_NUMERIC);
                $record->revealed = implode(',', $revealed);
                $record->lastrevealrequestid = $requestid;
                $record->lastrevealposition = $position;
                $revealedcount = count($revealed);
                $revealhistory[] = [
                    'requestid' => $requestid,
                    'position' => $position,
                    'revealedcount' => $revealedcount,
                ];
                $record->revealhistory = json_encode($revealhistory, JSON_UNESCAPED_SLASHES);
                if (!$DB->update_record('supermastermind_tokens', $record)
                        || !$DB->record_exists('supermastermind_tokens', ['id' => $record->id])) {
                    throw new \dml_write_exception('supermastermind_tokens');
                }
                $transaction->allow_commit();
            }
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        } finally {
            $lock->release();
        }

        return [
            'position' => $position,
            'color' => $secret[$position - 1],
            'revealedcount' => $revealedcount,
            'requestid' => $requestid,
        ];
    }

    private static function parse_code($value, $length, $colors) {
        $value = trim((string)$value);
        if (strlen($value) > 64 || !preg_match('/^(?:\[\s*)?(\d+(?:[\s,]+\d+)*)(?:\s*\])?$/', $value, $match)) {
            throw new \invalid_parameter_exception('invalid code format');
        }
        $matches = preg_split('/[\s,]+/', trim($match[1]));
        if (count($matches) !== (int)$length) {
            throw new \invalid_parameter_exception('invalid code length');
        }

        $code = [];
        foreach ($matches as $part) {
            $color = (int)$part;
            if ($color < 1 || $color > (int)$colors) {
                throw new \invalid_parameter_exception('invalid color');
            }
            $code[] = $color;
        }
        return $code;
    }

    private static function parse_revealed_positions($value, $length) {
        preg_match_all('/\d+/', (string)$value, $matches);
        $positions = [];
        foreach ($matches[0] as $part) {
            $position = (int)$part;
            if ($position >= 1 && $position <= (int)$length) {
                $positions[$position] = $position;
            }
        }
        return array_values($positions);
    }
}
