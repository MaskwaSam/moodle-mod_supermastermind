<?php
namespace mod_supermastermind;

defined('MOODLE_INTERNAL') || die();

/**
 * Behavioural coverage for the server-authoritative game protocol.
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class external_test extends \advanced_testcase {

    /**
     * Create a playable activity and logged-in student.
     *
     * @return array
     */
    private function create_game(): array {
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('supermastermind', [
            'course' => $course->id,
            'name' => 'Protocol test game',
            'progressionmode' => 'locked',
            'codelengths' => '3,4,5,6,7',
            'grademode' => 'none',
        ]);
        $cm = get_coursemodule_from_instance('supermastermind', $activity->id, $course->id, false, MUST_EXIST);
        $this->setUser($student);
        return [$course, $student, $activity, $cm];
    }

    public function test_start_keeps_tabs_independent_and_operations_are_idempotent(): void {
        global $DB;
        $this->resetAfterTest();
        [, $student, $activity, $cm] = $this->create_game();

        $first = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $second = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $this->assertNotSame($first['token'], $second['token']);
        $this->assertSame(2, $DB->count_records('supermastermind_tokens', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
            'codelength' => 3,
            'used' => 0,
            'completed' => 0,
        ]));

        $revealrequestid = str_repeat('a', 32);
        $reveal1 = \mod_supermastermind\external\reveal_color::execute(
            $cm->id,
            $second['token'],
            3,
            $revealrequestid
        );
        $reveal2 = \mod_supermastermind\external\reveal_color::execute(
            $cm->id,
            $second['token'],
            3,
            $revealrequestid
        );
        $this->assertSame($reveal1, $reveal2);
        $this->assertSame(1, $reveal2['revealedcount']);

        $scorerequestid = str_repeat('b', 32);
        $score1 = \mod_supermastermind\external\score_guess::execute(
            $cm->id,
            $second['token'],
            3,
            '[ 1 1 1 ]',
            $scorerequestid
        );
        $score2 = \mod_supermastermind\external\score_guess::execute(
            $cm->id,
            $second['token'],
            3,
            '[ 1 1 1 ]',
            $scorerequestid
        );
        $this->assertSame($score1, $score2);

        $tokenrecord = $DB->get_record('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $second['token']),
        ], '*', MUST_EXIST);
        $this->assertSame(1, (int)$tokenrecord->guesscount);
        $this->assertGreaterThan(0, (int)$tokenrecord->timestarted);
        $history = json_decode($tokenrecord->history);
        $this->assertCount(1, $history);
        $this->assertSame($scorerequestid, $history[0]->requestid);

        $firstscore = \mod_supermastermind\external\score_guess::execute(
            $cm->id,
            $first['token'],
            3,
            '[ 2 2 2 ]',
            str_repeat('d', 32)
        );
        $this->assertSame(1, $firstscore['guesses']);
        $firstrecord = $DB->get_record('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $first['token']),
        ], '*', MUST_EXIST);
        $this->assertSame(1, (int)$firstrecord->guesscount);
    }

    public function test_saved_duration_starts_with_first_accepted_guess(): void {
        global $DB;
        $this->resetAfterTest();
        [, $student, $activity, $cm] = $this->create_game();

        $started = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $tokenhash = hash('sha256', $started['token']);
        $DB->set_field('supermastermind_tokens', 'secret', '1,1,1', ['tokenhash' => $tokenhash]);
        $DB->set_field('supermastermind_tokens', 'timecreated', time() - 3600, ['tokenhash' => $tokenhash]);

        $score = \mod_supermastermind\external\score_guess::execute(
            $cm->id,
            $started['token'],
            3,
            '[ 1 1 1 ]',
            str_repeat('c', 32)
        );
        $this->assertTrue($score['completed']);
        $this->assertTrue($score['won']);
        // Completion retention is based on timeused, so crossing the original creation
        // boundary after the final score must not make the save impossible.
        $DB->set_field('supermastermind_tokens', 'timecreated', time() - DAYSECS - 10,
            ['tokenhash' => $tokenhash]);
        $retriedscore = \mod_supermastermind\external\score_guess::execute(
            $cm->id,
            $started['token'],
            3,
            '[ 1 1 1 ]',
            str_repeat('c', 32)
        );
        $this->assertSame($score, $retriedscore);

        $gamesummary = json_encode([
            'version' => 1,
            'codeLength' => 3,
            'colors' => 5,
            'won' => true,
            'guesses' => 1,
            'attempts' => [[
                'attempt' => 99,
                'code' => '[ 1 1 1 ]',
            ]],
        ]);
        $maxsummary = '{"sum":"' . str_repeat('x', 16384 - strlen('{"sum":"') - strlen('"}')) . '"}';
        $this->assertSame(16384, strlen($maxsummary));
        \mod_supermastermind\external\record_attempt::execute(
            $cm->id,
            3,
            5,
            true,
            1,
            999,
            3600000,
            '1:00:00',
            false,
            $maxsummary,
            $gamesummary,
            $started['token']
        );

        $attempt = $DB->get_record('supermastermind_attempts', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertLessThan(5000, (int)$attempt->timems);
        $this->assertSame(16384, strlen($attempt->performancesummary));
        $canonical = json_decode($attempt->gamesummary);
        $this->assertSame(2, (int)$canonical->version);
        $this->assertSame('[ 1 1 1 ]', $canonical->secret);
        $this->assertSame(1, (int)$canonical->attempts[0]->attempt);
        $this->assertSame('3B0W', $canonical->attempts[0]->mark);
    }

    public function test_unfinished_token_limit_reclaims_only_unstarted_games(): void {
        global $DB;
        $this->resetAfterTest();
        [, $student, $activity, $cm] = $this->create_game();

        $tokens = [];
        for ($index = 0; $index < 8; $index++) {
            $tokens[] = \mod_supermastermind\external\start_attempt::execute($cm->id, 3)['token'];
        }
        $this->assertSame(8, count(array_unique($tokens)));
        $this->assertSame(8, $DB->count_records('supermastermind_tokens', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
            'codelength' => 3,
            'used' => 0,
            'completed' => 0,
        ]));

        $oldesthash = hash('sha256', $tokens[0]);
        $new = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $this->assertSame(8, $DB->count_records('supermastermind_tokens', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
            'codelength' => 3,
            'used' => 0,
            'completed' => 0,
        ]));
        $this->assertFalse($DB->record_exists('supermastermind_tokens', ['tokenhash' => $oldesthash]));
        $this->assertTrue($DB->record_exists('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $new['token']),
        ]));

        $DB->set_field('supermastermind_tokens', 'timestarted', time(), [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
            'codelength' => 3,
            'used' => 0,
            'completed' => 0,
        ]);
        try {
            \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
            $this->fail('A ninth game was accepted while eight games had already started.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('toomanyunfinished', $exception->errorcode);
        }
        $this->assertSame(8, $DB->count_records('supermastermind_tokens', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
            'codelength' => 3,
            'used' => 0,
            'completed' => 0,
        ]));
    }

    public function test_tab_can_replace_more_than_eight_tokens_without_harming_another_tab(): void {
        global $DB;
        $this->resetAfterTest();
        [, $student, $activity, $cm] = $this->create_game();

        $taboneid = str_repeat('1', 32);
        $tabtwoid = str_repeat('2', 32);
        $firsttoken = str_repeat('a', 64);
        $firstrequest = str_repeat('b', 32);
        $first = \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 3, $firsttoken, $firstrequest, $taboneid
        );
        $retry = \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 3, $firsttoken, $firstrequest, $taboneid
        );
        $this->assertSame($first, $retry);

        $othertoken = str_repeat('c', 64);
        $other = \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 3, $othertoken, str_repeat('d', 32), $tabtwoid
        );
        $reloadtoken = str_repeat('f', 64);
        $reload = \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 3, $reloadtoken, str_repeat('0', 32), $taboneid
        );
        $this->assertSame($reloadtoken, $reload['token']);
        $this->assertFalse($DB->record_exists('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $first['token']),
        ]));
        $this->assertTrue($DB->record_exists('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $other['token']),
        ]));
        $this->assertSame($taboneid, $DB->get_field('supermastermind_tokens', 'tabsessionid', [
            'tokenhash' => hash('sha256', $reloadtoken),
        ], MUST_EXIST));

        $current = $reload['token'];
        for ($index = 0; $index < 12; $index++) {
            $candidate = hash('sha256', 'candidate-' . $index);
            $started = \mod_supermastermind\external\start_attempt::execute(
                $cm->id,
                3,
                $candidate,
                substr(hash('sha256', 'request-' . $index), 0, 32),
                $taboneid,
                $current
            );
            $this->assertSame($candidate, $started['token']);
            $current = $candidate;
        }

        $this->assertSame(2, $DB->count_records('supermastermind_tokens', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
            'codelength' => 3,
            'used' => 0,
            'completed' => 0,
        ]));
        $this->assertTrue($DB->record_exists('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $other['token']),
        ]));
        $score = \mod_supermastermind\external\score_guess::execute(
            $cm->id, $other['token'], 3, '[ 1 1 1 ]', str_repeat('e', 32)
        );
        $this->assertSame(1, $score['guesses']);
    }

    public function test_replacement_recovers_after_pruning_but_cannot_cross_tabs(): void {
        global $DB;
        $this->resetAfterTest();
        [, , $activity, $cm] = $this->create_game();

        $taboneid = str_repeat('1', 32);
        $tabtwoid = str_repeat('2', 32);
        $prunedtoken = str_repeat('a', 64);
        \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 3, $prunedtoken, str_repeat('b', 32), $taboneid
        );
        $DB->delete_records('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $prunedtoken),
        ]);

        $recoveredtoken = str_repeat('c', 64);
        $recovered = \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 3, $recoveredtoken, str_repeat('d', 32), $taboneid, $prunedtoken
        );
        $this->assertSame($recoveredtoken, $recovered['token']);
        $this->assertSame($taboneid, $DB->get_field('supermastermind_tokens', 'tabsessionid', [
            'tokenhash' => hash('sha256', $recoveredtoken),
        ], MUST_EXIST));

        $tabtwotoken = str_repeat('e', 64);
        \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 3, $tabtwotoken, str_repeat('f', 32), $tabtwoid
        );
        try {
            \mod_supermastermind\external\start_attempt::execute(
                $cm->id, 3, str_repeat('0', 64), str_repeat('3', 32), $taboneid, $tabtwotoken
            );
            $this->fail('One browser tab replaced another tab\'s unfinished game.');
        } catch (\invalid_parameter_exception $exception) {
            $this->assertStringContainsString('does not match this game', $exception->getMessage());
        }
        $this->assertTrue($DB->record_exists('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $tabtwotoken),
        ]));
    }

    public function test_score_and_reveal_replay_any_historical_operation(): void {
        global $DB;
        $this->resetAfterTest();
        [, , $activity, $cm] = $this->create_game();

        $started = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $DB->set_field('supermastermind_tokens', 'secret', '5,5,5', [
            'tokenhash' => hash('sha256', $started['token']),
        ]);
        $requesta = str_repeat('1', 32);
        $requestb = str_repeat('2', 32);
        $scorea = \mod_supermastermind\external\score_guess::execute(
            $cm->id, $started['token'], 3, '[ 1 1 1 ]', $requesta
        );
        \mod_supermastermind\external\score_guess::execute(
            $cm->id, $started['token'], 3, '[ 2 2 2 ]', $requestb
        );
        $replaya = \mod_supermastermind\external\score_guess::execute(
            $cm->id, $started['token'], 3, '[ 1 1 1 ]', $requesta
        );
        $this->assertSame($scorea, $replaya);
        $this->assertSame(2, (int)$DB->get_field('supermastermind_tokens', 'guesscount', [
            'tokenhash' => hash('sha256', $started['token']),
        ]));

        $DB->set_field('supermastermind', 'progressionmode', 'free', ['id' => $activity->id]);
        $revealstarted = \mod_supermastermind\external\start_attempt::execute($cm->id, 5);
        $reveala = \mod_supermastermind\external\reveal_color::execute(
            $cm->id, $revealstarted['token'], 5, str_repeat('3', 32)
        );
        \mod_supermastermind\external\reveal_color::execute(
            $cm->id, $revealstarted['token'], 5, str_repeat('4', 32)
        );
        $replayreveal = \mod_supermastermind\external\reveal_color::execute(
            $cm->id, $revealstarted['token'], 5, str_repeat('3', 32)
        );
        $this->assertSame($reveala, $replayreveal);
        $record = $DB->get_record('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $revealstarted['token']),
        ], '*', MUST_EXIST);
        $this->assertCount(2, json_decode($record->revealhistory));

        $this->expectException(\invalid_parameter_exception::class);
        $this->expectExceptionMessage('does not match');
        \mod_supermastermind\external\score_guess::execute(
            $cm->id, $started['token'], 3, '[ 3 3 3 ]', $requesta
        );
    }

    public function test_external_payload_boundaries_reject_before_parsing(): void {
        $this->resetAfterTest();
        [, , , $cm] = $this->create_game();
        $started = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);

        try {
            \mod_supermastermind\external\score_guess::execute(
                $cm->id, $started['token'], 3, str_repeat('1', 65), str_repeat('5', 32)
            );
            $this->fail('Oversized score input was accepted.');
        } catch (\invalid_parameter_exception $exception) {
            $this->assertStringContainsString('too large', $exception->getMessage());
        }

        try {
            \mod_supermastermind\external\record_attempt::execute(
                $cm->id, 3, 5, true, 1, 0, 0, '', false,
                str_repeat('x', 16385), '{}', $started['token']
            );
            $this->fail('Oversized summary input was accepted.');
        } catch (\invalid_parameter_exception $exception) {
            $this->assertStringContainsString('too large', $exception->getMessage());
        }

        try {
            \mod_supermastermind\external\record_attempt::execute(
                $cm->id, 3, 5, true, 1, 0, 0, '', false, '{}',
                '{"attempts":[],"unexpected":true}', $started['token']
            );
            $this->fail('Unexpected JSON structure was accepted.');
        } catch (\invalid_parameter_exception $exception) {
            $this->assertStringContainsString('unsupported fields', $exception->getMessage());
        }
    }

    public function test_tampered_mark_is_rejected_without_consuming_token(): void {
        global $DB;
        $this->resetAfterTest();
        [, $student, $activity, $cm] = $this->create_game();

        $started = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $tokenhash = hash('sha256', $started['token']);
        $DB->set_field('supermastermind_tokens', 'secret', '1,1,1', ['tokenhash' => $tokenhash]);
        \mod_supermastermind\external\score_guess::execute(
            $cm->id,
            $started['token'],
            3,
            '[ 1 1 1 ]',
            str_repeat('e', 32)
        );
        $summary = json_encode([
            'attempts' => [[
                'attempt' => 77,
                'code' => '[ 1 1 1 ]',
                'mark' => '0B0W',
            ]],
        ]);
        try {
            \mod_supermastermind\external\record_attempt::execute(
                $cm->id, 3, 5, true, 1, 0, 0, '', false, '{}', $summary, $started['token']
            );
            $this->fail('Tampered mark was accepted.');
        } catch (\invalid_parameter_exception $exception) {
            $this->assertStringContainsString('mark mismatch', $exception->getMessage());
        }
        $this->assertFalse($DB->record_exists('supermastermind_attempts', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
        ]));
        $this->assertSame(0, (int)$DB->get_field('supermastermind_tokens', 'used', [
            'tokenhash' => $tokenhash,
        ], MUST_EXIST));
    }

    public function test_purge_uses_timeused_for_completed_retry_window(): void {
        global $DB;
        $this->resetAfterTest();
        [, , , $cm] = $this->create_game();

        $unfinished = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $recentcompleted = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $oldcompleted = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $old = time() - DAYSECS - 10;

        $DB->set_field('supermastermind_tokens', 'timecreated', $old, [
            'tokenhash' => hash('sha256', $unfinished['token']),
        ]);
        $DB->set_field('supermastermind_tokens', 'timecreated', $old, [
            'tokenhash' => hash('sha256', $recentcompleted['token']),
        ]);
        $DB->set_field('supermastermind_tokens', 'completed', 1, [
            'tokenhash' => hash('sha256', $recentcompleted['token']),
        ]);
        $DB->set_field('supermastermind_tokens', 'timeused', time(), [
            'tokenhash' => hash('sha256', $recentcompleted['token']),
        ]);
        $DB->set_field('supermastermind_tokens', 'timecreated', $old - DAYSECS, [
            'tokenhash' => hash('sha256', $oldcompleted['token']),
        ]);
        $DB->set_field('supermastermind_tokens', 'completed', 1, [
            'tokenhash' => hash('sha256', $oldcompleted['token']),
        ]);
        $DB->set_field('supermastermind_tokens', 'timeused', $old, [
            'tokenhash' => hash('sha256', $oldcompleted['token']),
        ]);

        $task = new \mod_supermastermind\task\purge_expired_tokens();
        $task->execute();

        $this->assertFalse($DB->record_exists('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $unfinished['token']),
        ]));
        $this->assertTrue($DB->record_exists('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $recentcompleted['token']),
        ]));
        $this->assertFalse($DB->record_exists('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $oldcompleted['token']),
        ]));
    }

    public function test_course_reset_deletes_attempts_and_tokens(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $student, $activity, $cm] = $this->create_game();

        \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $DB->insert_record('supermastermind_attempts', (object)[
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
            'codelength' => 3,
            'colors' => 5,
            'won' => 0,
            'guesses' => 8,
            'points' => 0,
            'timems' => 1000,
            'timetext' => '0:01',
            'helped' => 0,
            'performancesummary' => '{}',
            'gamesummary' => '{}',
            'timecompleted' => time(),
        ]);

        $status = \supermastermind_reset_userdata((object)[
            'courseid' => $course->id,
            'reset_supermastermind_attempts' => 1,
        ]);
        $this->assertFalse($status[0]['error']);
        $this->assertFalse($DB->record_exists('supermastermind_tokens', [
            'supermastermindid' => $activity->id,
        ]));
        $this->assertFalse($DB->record_exists('supermastermind_attempts', [
            'supermastermindid' => $activity->id,
        ]));
    }

    public function test_independent_session_saves_contribute_to_the_final_grade(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('supermastermind', [
            'course' => $course->id,
            'name' => 'Independent graded sessions',
            'progressionmode' => 'locked',
            'codelength3' => 1,
            'codelength4' => 1,
            'grademode' => 'selectedlengths',
            'grademax' => 100,
        ]);
        $cm = get_coursemodule_from_instance('supermastermind', $activity->id, $course->id, false, MUST_EXIST);
        $this->setUser($student);

        foreach ([3, 4] as $length) {
            $started = \mod_supermastermind\external\start_attempt::execute(
                $cm->id,
                $length,
                str_repeat((string)$length, 64),
                str_repeat((string)($length + 1), 32),
                str_repeat((string)($length + 2), 32)
            );
            $tokenhash = hash('sha256', $started['token']);
            $secret = implode(',', array_fill(0, $length, 1));
            $DB->set_field('supermastermind_tokens', 'secret', $secret, ['tokenhash' => $tokenhash]);
            $code = '[ ' . implode(' ', array_fill(0, $length, 1)) . ' ]';
            \mod_supermastermind\external\score_guess::execute(
                $cm->id,
                $started['token'],
                $length,
                $code,
                str_repeat((string)($length + 3), 32)
            );
            $summary = json_encode([
                'version' => 2,
                'codeLength' => $length,
                'colors' => supermastermind_colors_for_length($length),
                'won' => true,
                'guesses' => 1,
                'secret' => $code,
                'attempts' => [[
                    'attempt' => 1,
                    'code' => $code,
                    'mark' => $length . 'B0W',
                ]],
            ], JSON_UNESCAPED_SLASHES);
            \mod_supermastermind\external\record_attempt::execute(
                $cm->id,
                $length,
                supermastermind_colors_for_length($length),
                true,
                1,
                0,
                0,
                '',
                false,
                '{}',
                $summary,
                $started['token']
            );
        }

        $this->assertSame(2, $DB->count_records('supermastermind_attempts', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
        ]));
        $gradeitemid = $DB->get_field('grade_items', 'id', [
            'itemtype' => 'mod',
            'itemmodule' => 'supermastermind',
            'iteminstance' => $activity->id,
            'itemnumber' => 0,
        ], MUST_EXIST);
        $grade = $DB->get_record('grade_grades', [
            'itemid' => $gradeitemid,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(100.0, (float)$grade->finalgrade, 0.00001);
    }
}
