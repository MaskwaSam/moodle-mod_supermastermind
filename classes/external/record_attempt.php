<?php
namespace mod_supermastermind\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/supermastermind/lib.php');

use context_module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

class record_attempt extends external_api {

    private const MAX_SUMMARY_BYTES = 16384;

    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'codelength' => new external_value(PARAM_INT, 'Code length'),
            'colors' => new external_value(PARAM_INT, 'Color count used by the game'),
            'won' => new external_value(PARAM_BOOL, 'Whether the game was won'),
            'guesses' => new external_value(PARAM_INT, 'Number of guesses used'),
            'clientpoints' => new external_value(PARAM_FLOAT, 'Client-side points hint; ignored for stored points', VALUE_DEFAULT, 0),
            'timems' => new external_value(PARAM_INT, 'Client duration hint; ignored for stored time'),
            'timetext' => new external_value(PARAM_TEXT, 'Client duration text; ignored for stored time', VALUE_DEFAULT, ''),
            'helped' => new external_value(PARAM_BOOL, 'Whether a secret-code color was revealed'),
            'performancesummary' => new external_value(PARAM_RAW, 'Performance summary JSON or text', VALUE_DEFAULT, ''),
            'gamesummary' => new external_value(PARAM_RAW, 'Game summary JSON or text', VALUE_DEFAULT, ''),
            'attempttoken' => new external_value(PARAM_ALPHANUMEXT, 'Server-issued one-use attempt token', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute_returns() {
        return new external_single_structure([
            'saved' => new external_value(PARAM_BOOL, 'Whether the attempt was saved'),
            'points' => new external_value(PARAM_FLOAT, 'Server-computed points'),
            'unlocked' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Unlocked code length'),
                'Unlocked code lengths'
            ),
            'bestjson' => new external_value(PARAM_RAW, 'JSON-encoded current best-attempt summary'),
        ]);
    }

    public static function execute($cmid, $codelength, $colors, $won, $guesses, $clientpoints = 0,
            $timems = 0, $timetext = '', $helped = false, $performancesummary = '', $gamesummary = '',
            $attempttoken = '') {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'codelength' => $codelength,
            'colors' => $colors,
            'won' => $won,
            'guesses' => $guesses,
            'clientpoints' => $clientpoints,
            'timems' => $timems,
            'timetext' => $timetext,
            'helped' => $helped,
            'performancesummary' => $performancesummary,
            'gamesummary' => $gamesummary,
            'attempttoken' => $attempttoken,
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

        $maxattempts = supermastermind_max_attempts_for_length($length);
        $guesses = (int)$params['guesses'];
        $won = (bool)$params['won'];
        if ($guesses < 1 || $guesses > $maxattempts) {
            throw new \invalid_parameter_exception('guesses out of range');
        }
        if (!$won && $guesses !== $maxattempts) {
            throw new \invalid_parameter_exception('lost games must use all guesses');
        }

        $clienttimems = (int)$params['timems'];
        if ($clienttimems < 0 || $clienttimems > 7 * DAYSECS * 1000) {
            throw new \invalid_parameter_exception('time out of range');
        }

        $expectedcolors = supermastermind_colors_for_length($length);
        $helped = (bool)$params['helped'];
        if (strlen((string)$params['performancesummary']) > self::MAX_SUMMARY_BYTES
                || strlen((string)$params['gamesummary']) > self::MAX_SUMMARY_BYTES) {
            throw new \invalid_parameter_exception('attempt summary is too large');
        }
        $canonicalperformance = self::validate_performance_summary($params['performancesummary']);
        $decodedgamesummary = self::decode_game_summary($params['gamesummary'], $maxattempts);
        $token = trim((string)$params['attempttoken']);
        if ($token === '' || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
            throw new \invalid_parameter_exception('valid attempt token is required');
        }
        $tokenhash = hash('sha256', $token);
        $lock = \mod_supermastermind\local\token_lock::acquire($tokenhash);
        $transaction = null;
        $isnewattempt = false;
        try {
            $transaction = $DB->start_delegated_transaction();
            $tokenrecord = $DB->get_record('supermastermind_tokens', ['tokenhash' => $tokenhash]);
            self::validate_token_identity($tokenrecord, $supermastermind, $USER->id, $length, $expectedcolors);

            if ((int)$tokenrecord->used === 1) {
                $attemptid = !empty($tokenrecord->attemptid) ? (int)$tokenrecord->attemptid : 0;
                $row = $attemptid ? $DB->get_record('supermastermind_attempts', [
                    'id' => $attemptid,
                    'supermastermindid' => $supermastermind->id,
                    'userid' => $USER->id,
                    'codelength' => $length,
                ]) : false;
                if (!$row) {
                    throw new \invalid_parameter_exception('attempt token is invalid or already used');
                }
                $won = (bool)$row->won;
                $guesses = (int)$row->guesses;
                $helped = (bool)$row->helped;
                $points = (float)$row->points;
            } else {
                [$validatedwon, $validatedguesses, $validatedhelped, $canonicalsummary]
                    = self::validate_tokened_outcome(
                    $tokenrecord, $length, $expectedcolors, $won, $guesses, $decodedgamesummary);
                $won = $validatedwon;
                $guesses = $validatedguesses;
                $helped = $helped || $validatedhelped;
                $completiontime = !empty($tokenrecord->timeused) ? (int)$tokenrecord->timeused : time();
                $starttime = !empty($tokenrecord->timestarted)
                    ? (int)$tokenrecord->timestarted
                    : (int)$tokenrecord->timecreated;
                $timems = max(0, $completiontime - $starttime) * 1000;
                $points = supermastermind_calculate_points($length, $won, $guesses, $timems, $helped);

                $row = (object)[
                    'supermastermindid' => $supermastermind->id,
                    'userid' => $USER->id,
                    'codelength' => $length,
                    'colors' => $expectedcolors,
                    'won' => $won ? 1 : 0,
                    'guesses' => $guesses,
                    'points' => $points,
                    'timems' => $timems,
                    'timetext' => supermastermind_format_duration($timems),
                    'helped' => $helped ? 1 : 0,
                    'performancesummary' => $canonicalperformance,
                    'gamesummary' => $canonicalsummary,
                    'timecompleted' => $completiontime,
                ];
                $attemptid = $DB->insert_record('supermastermind_attempts', $row);
                $row->id = $attemptid;
                $tokenrecord->used = 1;
                $tokenrecord->attemptid = $attemptid;
                $tokenrecord->timeused = $completiontime;
                if (!$DB->update_record('supermastermind_tokens', $tokenrecord)
                        || !$DB->record_exists('supermastermind_tokens', ['id' => $tokenrecord->id])) {
                    throw new \dml_write_exception('supermastermind_tokens');
                }
                $isnewattempt = true;
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            if ($transaction) {
                $transaction->rollback($e);
            }
            throw $e;
        } finally {
            $lock->release();
        }

        if ($isnewattempt) {
            $event = \mod_supermastermind\event\attempt_recorded::create([
                'context' => $context,
                'objectid' => $attemptid,
                'other' => [
                    'supermastermindid' => $supermastermind->id,
                    'codelength' => $length,
                    'won' => $won ? 1 : 0,
                    'guesses' => $guesses,
                    'points' => $points,
                ],
            ]);
            $event->add_record_snapshot('supermastermind_attempts', $row);
            $event->trigger();
        }

        supermastermind_update_grades($supermastermind, $USER->id);
        $state = supermastermind_public_state_for_user($supermastermind, $USER->id);

        return [
            'saved' => true,
            'points' => $points,
            'unlocked' => $state['unlocked'],
            'bestjson' => json_encode($state['best'], JSON_UNESCAPED_SLASHES),
        ];
    }

    private static function validate_performance_summary($value) {
        $value = trim((string)$value);
        if ($value === '') {
            return '{}';
        }
        $summary = self::decode_json_object($value, 'performance summary');
        self::require_allowed_keys($summary,
            ['version', 'sum', 'unknown', 'uselessCode', 'shortGame', 'randomCodes', 'helped', 'complete'],
            'performance summary');
        foreach (get_object_vars($summary) as $item) {
            if (is_array($item) || is_object($item)) {
                throw new \invalid_parameter_exception('performance summary values must be scalar');
            }
        }
        return json_encode($summary, JSON_UNESCAPED_SLASHES);
    }

    private static function decode_game_summary($value, int $maxattempts) {
        $summary = self::decode_json_object((string)$value, 'game summary');
        self::require_allowed_keys($summary,
            ['version', 'codeLength', 'colors', 'won', 'guesses', 'secret', 'attempts', 'performanceComplete'],
            'game summary');
        if (!isset($summary->attempts) || !is_array($summary->attempts)
                || count($summary->attempts) > $maxattempts) {
            throw new \invalid_parameter_exception('game summary attempts are invalid');
        }
        foreach ($summary->attempts as $attempt) {
            if (!is_object($attempt)) {
                throw new \invalid_parameter_exception('game summary attempt is invalid');
            }
            self::require_allowed_keys($attempt,
                ['attempt', 'mark', 'code', 'possible', 'performance', 'best'], 'game summary attempt');
            foreach (get_object_vars($attempt) as $item) {
                if (is_array($item) || is_object($item)) {
                    throw new \invalid_parameter_exception('game summary attempt values must be scalar');
                }
            }
        }
        return $summary;
    }

    private static function decode_json_object(string $value, string $label) {
        try {
            $decoded = json_decode($value, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \invalid_parameter_exception($label . ' is not valid JSON');
        }
        if (!is_object($decoded)) {
            throw new \invalid_parameter_exception($label . ' must be a JSON object');
        }
        return $decoded;
    }

    private static function require_allowed_keys($object, array $allowed, string $label): void {
        $unknown = array_diff(array_keys(get_object_vars($object)), $allowed);
        if ($unknown) {
            throw new \invalid_parameter_exception($label . ' contains unsupported fields');
        }
    }

    private static function validate_token_identity($record, $supermastermind, $userid, $length, $colors) {
        if (!$record) {
            throw new \invalid_parameter_exception('attempt token is invalid');
        }
        if ((int)$record->supermastermindid !== (int)$supermastermind->id
                || (int)$record->userid !== (int)$userid
                || (int)$record->codelength !== (int)$length
                || (int)$record->colors !== (int)$colors) {
            throw new \invalid_parameter_exception('attempt token does not match this game');
        }
        $expiryreference = ((int)$record->completed === 1 || (int)$record->used === 1)
                && !empty($record->timeused)
            ? (int)$record->timeused
            : (int)$record->timecreated;
        if ($expiryreference < time() - DAYSECS) {
            throw new \invalid_parameter_exception('attempt token has expired');
        }
    }

    private static function validate_tokened_outcome($record, $length, $colors,
            $clientwon, $clientguesses, $summary) {
        if ((int)$record->completed !== 1) {
            throw new \invalid_parameter_exception('attempt token is not complete');
        }

        if (!is_object($summary) || !isset($summary->attempts) || !is_array($summary->attempts)) {
            throw new \invalid_parameter_exception('game summary is required for tokened attempts');
        }
        if (isset($summary->codeLength) && (int)$summary->codeLength !== (int)$length) {
            throw new \invalid_parameter_exception('game summary code length mismatch');
        }
        if (isset($summary->colors) && (int)$summary->colors !== (int)$colors) {
            throw new \invalid_parameter_exception('game summary colors mismatch');
        }

        $secret = self::parse_code($record->secret, $length, $colors);
        if (isset($summary->secret) && trim((string)$summary->secret) !== '') {
            $reportedsecret = self::parse_code($summary->secret, $length, $colors);
            if ($reportedsecret !== $secret) {
                throw new \invalid_parameter_exception('game summary secret mismatch');
            }
        }

        $serverhistory = json_decode((string)$record->history);
        if (!is_array($serverhistory) || count($serverhistory) < 1) {
            throw new \invalid_parameter_exception('server-scored game history is required');
        }

        $attempts = array_values($summary->attempts);
        if (count($attempts) !== (int)$clientguesses) {
            throw new \invalid_parameter_exception('game summary guess count mismatch');
        }
        if (count($attempts) !== count($serverhistory) || count($attempts) !== (int)$record->guesscount) {
            throw new \invalid_parameter_exception('game summary does not match server-scored history');
        }

        $won = false;
        $canonicalattempts = [];
        foreach ($attempts as $idx => $attempt) {
            if (!is_object($attempt) || !property_exists($attempt, 'code')) {
                throw new \invalid_parameter_exception('game summary attempt code missing');
            }
            $guess = self::parse_code($attempt->code, $length, $colors);
            $serverattempt = $serverhistory[$idx];
            if (!is_object($serverattempt) || !property_exists($serverattempt, 'code')
                    || !property_exists($serverattempt, 'mark')) {
                throw new \invalid_parameter_exception('server-scored history is invalid');
            }
            $serverguess = self::parse_code($serverattempt->code, $length, $colors);
            if ($guess !== $serverguess) {
                throw new \invalid_parameter_exception('game summary code does not match server-scored history');
            }
            $mark = self::score_guess($secret, $guess);
            $servermark = self::parse_mark($serverattempt->mark);
            if ($servermark !== $mark) {
                throw new \invalid_parameter_exception('server-scored history mark is invalid');
            }
            if (property_exists($attempt, 'mark') && trim((string)$attempt->mark) !== '') {
                $reportedmark = self::parse_mark($attempt->mark);
                if ($reportedmark !== $mark) {
                    throw new \invalid_parameter_exception('game summary mark mismatch');
                }
            }
            $canonicalattempts[] = [
                'attempt' => $idx + 1,
                'code' => self::format_code($serverguess),
                'mark' => $mark['black'] . 'B' . $mark['white'] . 'W',
            ];
            $isfinal = ($idx === count($attempts) - 1);
            if ($mark['black'] === (int)$length) {
                if (!$isfinal) {
                    throw new \invalid_parameter_exception('game summary continues after a winning guess');
                }
                $won = true;
            }
        }

        if (isset($summary->won) && (bool)$summary->won !== $won) {
            throw new \invalid_parameter_exception('game summary result mismatch');
        }
        if ((bool)$clientwon !== $won) {
            throw new \invalid_parameter_exception('submitted result mismatch');
        }

        $revealed = self::parse_revealed_positions(isset($record->revealed) ? $record->revealed : '', $length);
        $canonicalsummary = json_encode([
            'version' => 2,
            'codeLength' => (int)$length,
            'colors' => (int)$colors,
            'won' => $won,
            'guesses' => count($canonicalattempts),
            'secret' => self::format_code($secret),
            'attempts' => $canonicalattempts,
        ], JSON_UNESCAPED_SLASHES);
        return [$won, count($canonicalattempts), count($revealed) > 0, $canonicalsummary];
    }

    private static function format_code(array $code) {
        return '[ ' . implode(' ', $code) . ' ]';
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

    private static function parse_code($value, $length, $colors) {
        if (is_array($value)) {
            $matches = $value;
        } else {
            $value = trim((string)$value);
            if (strlen($value) > 64
                    || !preg_match('/^(?:\[\s*)?(\d+(?:[\s,]+\d+)*)(?:\s*\])?$/', $value, $match)) {
                throw new \invalid_parameter_exception('invalid code format in game summary');
            }
            $matches = preg_split('/[\s,]+/', trim($match[1]));
        }
        if (count($matches) !== (int)$length) {
            throw new \invalid_parameter_exception('invalid code length in game summary');
        }

        $code = [];
        foreach ($matches as $part) {
            $color = (int)$part;
            if ($color < 1 || $color > (int)$colors) {
                throw new \invalid_parameter_exception('invalid color in game summary');
            }
            $code[] = $color;
        }
        return $code;
    }

    private static function parse_mark($value) {
        if (!preg_match('/^(\d+)B(\d+)W$/', trim((string)$value), $matches)) {
            throw new \invalid_parameter_exception('invalid mark in game summary');
        }
        return [
            'black' => (int)$matches[1],
            'white' => (int)$matches[2],
        ];
    }

    private static function score_guess(array $secret, array $guess) {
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
        return [
            'black' => $black,
            'white' => $white,
        ];
    }
}
