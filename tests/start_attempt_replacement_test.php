<?php
namespace mod_supermastermind;

defined('MOODLE_INTERNAL') || die();

/** Regression coverage for attempt replacement across code lengths. */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class start_attempt_replacement_test extends \advanced_testcase {

    public function test_same_tab_cross_length_replacements_keep_one_unstarted_attempt(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('supermastermind', [
            'course' => $course->id,
            'name' => 'Cross-length replacement game',
            'progressionmode' => 'locked',
            'codelengths' => '3,4,5,6,7',
            'grademode' => 'none',
        ]);
        $cm = get_coursemodule_from_instance('supermastermind', $activity->id, $course->id, false, MUST_EXIST);
        $this->setUser($student);

        $tabsessionid = str_repeat('1', 32);
        $oldtoken = str_repeat('a', 64);
        \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 3, $oldtoken, str_repeat('b', 32), $tabsessionid
        );
        $newtoken = str_repeat('c', 64);
        $started = \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 5, $newtoken, str_repeat('d', 32), $tabsessionid, $oldtoken
        );

        $this->assertSame(5, $started['codelength']);
        $this->assertSame($newtoken, $started['token']);
        $this->assertFalse($DB->record_exists('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $oldtoken),
        ]));
        $this->assertSame(5, (int)$DB->get_field('supermastermind_tokens', 'codelength', [
            'tokenhash' => hash('sha256', $newtoken),
        ], MUST_EXIST));
        $this->assertSame(1, $DB->count_records('supermastermind_tokens', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
            'tabsessionid' => $tabsessionid,
            'used' => 0,
            'completed' => 0,
        ]));

        // Model the request that loses a concurrent cross-length race. The global
        // start lock serializes it after the first request, so its replacement is
        // already gone and the first request's new zero-progress token is present.
        $latesttoken = str_repeat('e', 64);
        $latest = \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 4, $latesttoken, str_repeat('f', 32), $tabsessionid, $oldtoken
        );
        $this->assertSame(4, $latest['codelength']);
        $this->assertFalse($DB->record_exists('supermastermind_tokens', [
            'tokenhash' => hash('sha256', $newtoken),
        ]));
        $this->assertSame(1, $DB->count_records('supermastermind_tokens', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
            'tabsessionid' => $tabsessionid,
            'used' => 0,
            'completed' => 0,
        ]));
    }

    public function test_started_attempt_cannot_be_replaced_by_a_length_change(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('supermastermind', [
            'course' => $course->id,
            'name' => 'Started replacement game',
            'progressionmode' => 'locked',
            'codelengths' => '3,4,5,6,7',
            'grademode' => 'none',
        ]);
        $cm = get_coursemodule_from_instance('supermastermind', $activity->id, $course->id, false, MUST_EXIST);
        $this->setUser($student);

        $tabsessionid = str_repeat('1', 32);
        $oldtoken = str_repeat('a', 64);
        \mod_supermastermind\external\start_attempt::execute(
            $cm->id, 3, $oldtoken, str_repeat('b', 32), $tabsessionid
        );
        $DB->set_field('supermastermind_tokens', 'secret', '2,2,2', [
            'tokenhash' => hash('sha256', $oldtoken),
        ]);
        \mod_supermastermind\external\score_guess::execute(
            $cm->id, $oldtoken, 3, '[ 1 1 1 ]', str_repeat('c', 32)
        );

        $this->expectException(\invalid_parameter_exception::class);
        $this->expectExceptionMessage('replacement token has already started');
        try {
            \mod_supermastermind\external\start_attempt::execute(
                $cm->id, 5, str_repeat('d', 64), str_repeat('e', 32), $tabsessionid, $oldtoken
            );
        } finally {
            $this->assertTrue($DB->record_exists('supermastermind_tokens', [
                'tokenhash' => hash('sha256', $oldtoken),
            ]));
        }
    }
}
