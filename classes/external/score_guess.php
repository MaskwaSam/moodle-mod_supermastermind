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

class score_guess extends external_api {

    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'attempttoken' => new external_value(PARAM_ALPHANUMEXT, 'Server-issued one-use attempt token'),
            'codelength' => new external_value(PARAM_INT, 'Code length'),
            'code' => new external_value(PARAM_TEXT, 'Submitted guess code'),
            'requestid' => new external_value(PARAM_ALPHANUMEXT, 'Unique id for this logical guess operation'),
        ]);
    }

    public static function execute_returns() {
        return new external_single_structure([
            'black' => new external_value(PARAM_INT, 'Correct colors in the correct position'),
            'white' => new external_value(PARAM_INT, 'Correct colors in the wrong position'),
            'guesses' => new external_value(PARAM_INT, 'Number of scored guesses on this token'),
            'completed' => new external_value(PARAM_BOOL, 'Whether the tokened game is complete'),
            'won' => new external_value(PARAM_BOOL, 'Whether the tokened game has been won'),
            'secret' => new external_value(PARAM_TEXT, 'Secret code after game completion', VALUE_DEFAULT, ''),
            'requestid' => new external_value(PARAM_ALPHANUMEXT, 'Echoed logical operation id'),
        ]);
    }

    public static function execute($cmid, $attempttoken, $codelength, $code, $requestid) {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'attempttoken' => $attempttoken,
            'codelength' => $codelength,
            'code' => $code,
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
            throw new \invalid_parameter_exception('valid score request id is required');
        }
        if (strlen((string)$params['code']) > 64) {
            throw new \invalid_parameter_exception('submitted code is too large');
        }

        $tokenhash = hash('sha256', $token);
        $lock = \mod_supermastermind\local\token_lock::acquire($tokenhash);
        $transaction = $DB->start_delegated_transaction();
        try {
            $record = $DB->get_record('supermastermind_tokens', ['tokenhash' => $tokenhash]);
            if (!$record || (int)$record->used !== 0) {
                throw new \invalid_parameter_exception('attempt token is invalid or already used');
            }
            if ((int)$record->supermastermindid !== (int)$supermastermind->id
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
            $guess = self::parse_code($params['code'], $length, $colors);
            try {
                $history = json_decode((string)$record->history, false, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \invalid_parameter_exception('saved score history is invalid');
            }
            if (!is_array($history)) {
                $history = [];
            }
            $formattedguess = self::format_code($guess);
            $retryindex = null;
            $retryattempt = null;
            foreach ($history as $index => $attempt) {
                if (is_object($attempt) && isset($attempt->requestid)
                        && hash_equals((string)$attempt->requestid, $requestid)) {
                    $retryindex = (int)$index;
                    $retryattempt = $attempt;
                    break;
                }
            }
            $isretry = $retryattempt !== null;
            if ((int)$record->completed !== 0 && !$isretry) {
                throw new \invalid_parameter_exception('attempt token is already complete');
            }
            if ($isretry) {
                if (!isset($retryattempt->code) || (string)$retryattempt->code !== $formattedguess
                        || !isset($retryattempt->mark)) {
                    throw new \invalid_parameter_exception('score retry payload does not match the original request');
                }
                $mark = self::parse_mark((string)$retryattempt->mark);
                $guesscount = $retryindex + 1;
                $won = $mark['black'] === $length;
                $completed = $won || $guesscount === supermastermind_max_attempts_for_length($length);
            } else {
                $mark = self::score_guess_against_secret($secret, $guess);
                $history[] = [
                    'code' => $formattedguess,
                    'mark' => $mark['black'] . 'B' . $mark['white'] . 'W',
                    'requestid' => $requestid,
                ];
                $guesscount = count($history);
                if ($guesscount > supermastermind_max_attempts_for_length($length)) {
                    throw new \invalid_parameter_exception('too many guesses for this token');
                }
                $won = $mark['black'] === $length;
                $completed = $won || $guesscount === supermastermind_max_attempts_for_length($length);
                if ((int)$record->guesscount === 0 && empty($record->timestarted)) {
                    $record->timestarted = time();
                }
                $record->guesscount = $guesscount;
                $record->history = json_encode($history, JSON_UNESCAPED_SLASHES);
                if ($completed) {
                    $record->completed = 1;
                    $record->timeused = time();
                }
                if (!$DB->update_record('supermastermind_tokens', $record)
                        || !$DB->record_exists('supermastermind_tokens', ['id' => $record->id])) {
                    throw new \dml_write_exception('supermastermind_tokens');
                }
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        } finally {
            $lock->release();
        }

        return [
            'black' => $mark['black'],
            'white' => $mark['white'],
            'guesses' => $guesscount,
            'completed' => $completed,
            'won' => $won,
            'secret' => $completed ? self::format_code($secret) : '',
            'requestid' => $requestid,
        ];
    }

    private static function parse_code($value, $length, $colors) {
        $value = trim((string)$value);
        if (strlen($value) > 64
                || !preg_match('/^(?:\[\s*(\d+(?:\s+\d+)*)\s*\]|(\d+(?:,\d+)*))$/', $value, $match)) {
            throw new \invalid_parameter_exception('invalid code format');
        }
        $matches = !empty($match[1])
            ? preg_split('/\s+/', trim($match[1]))
            : explode(',', $match[2]);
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

    private static function parse_mark($value) {
        if (!preg_match('/^(\d+)B(\d+)W$/', trim((string)$value), $matches)) {
            throw new \invalid_parameter_exception('saved score mark is invalid');
        }
        return ['black' => (int)$matches[1], 'white' => (int)$matches[2]];
    }

    private static function format_code(array $code) {
        return '[ ' . implode(' ', $code) . ' ]';
    }

    private static function score_guess_against_secret(array $secret, array $guess) {
        $black = 0;
        $secretcounts = [];
        $guesscounts = [];
        foreach ($secret as $idx => $secretcolor) {
            if ($secretcolor === $guess[$idx]) {
                $black++;
                continue;
            }
            $secretcounts[$secretcolor] = ($secretcounts[$secretcolor] ?? 0) + 1;
            $guesscolor = $guess[$idx];
            $guesscounts[$guesscolor] = ($guesscounts[$guesscolor] ?? 0) + 1;
        }

        $white = 0;
        foreach ($guesscounts as $color => $count) {
            $white += min($count, $secretcounts[$color] ?? 0);
        }
        return ['black' => $black, 'white' => $white];
    }
}
