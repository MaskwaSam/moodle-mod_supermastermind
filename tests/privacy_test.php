<?php
namespace mod_supermastermind;

defined('MOODLE_INTERNAL') || die();

/**
 * Privacy behavior for transient server-authoritative tokens.
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class privacy_test extends \advanced_testcase {

    private function create_graded_private_data(): array {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('supermastermind', [
            'course' => $course->id,
            'name' => 'Privacy deletion test',
            'progressionmode' => 'locked',
            'grademode' => 'selectedlengths',
            'grademax' => 100,
        ]);
        $cm = get_coursemodule_from_instance('supermastermind', $activity->id, $course->id, false, MUST_EXIST);
        $attemptid = $DB->insert_record('supermastermind_attempts', (object)[
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
            'codelength' => 3,
            'colors' => 5,
            'won' => 1,
            'guesses' => 1,
            'points' => 99,
            'timems' => 1000,
            'timetext' => '0:01',
            'helped' => 0,
            'performancesummary' => '{}',
            'gamesummary' => '{}',
            'timecompleted' => time(),
        ]);
        $this->setUser($student);
        $started = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $DB->set_field('supermastermind_tokens', 'attemptid', $attemptid, [
            'tokenhash' => hash('sha256', $started['token']),
        ]);
        $DB->set_field('supermastermind_tokens', 'used', 1, [
            'tokenhash' => hash('sha256', $started['token']),
        ]);
        supermastermind_update_grades($activity, $student->id);
        return [$course, $student, $activity, $cm];
    }

    private function assert_private_data_and_grade_deleted($student, $activity): void {
        global $DB;

        $this->assertFalse($DB->record_exists('supermastermind_attempts', [
            'supermastermindid' => $activity->id, 'userid' => $student->id,
        ]));
        $this->assertFalse($DB->record_exists('supermastermind_tokens', [
            'supermastermindid' => $activity->id, 'userid' => $student->id,
        ]));
        $gradeitemid = $DB->get_field('grade_items', 'id', [
            'itemtype' => 'mod',
            'itemmodule' => 'supermastermind',
            'iteminstance' => $activity->id,
            'itemnumber' => 0,
        ]);
        if ($gradeitemid) {
            $grade = $DB->get_record('grade_grades', [
                'itemid' => $gradeitemid, 'userid' => $student->id,
            ]);
            $this->assertTrue(!$grade || $grade->rawgrade === null);
        }
    }

    public function test_playable_secret_is_redacted_but_completed_secret_is_exportable(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('supermastermind', [
            'course' => $course->id,
            'name' => 'Privacy token test',
            'progressionmode' => 'locked',
        ]);
        $cm = get_coursemodule_from_instance('supermastermind', $activity->id, $course->id, false, MUST_EXIST);
        $this->setUser($student);
        $started = \mod_supermastermind\external\start_attempt::execute($cm->id, 3);
        $tokenhash = hash('sha256', $started['token']);

        $method = new \ReflectionMethod(\mod_supermastermind\privacy\provider::class, 'exportable_tokens');
        $method->setAccessible(true);
        $active = $method->invoke(null, $activity->id, $student->id);
        $this->assertCount(1, $active);
        $this->assertNull($active[0]['secret']);
        $this->assertNull($active[0]['tokenhash']);
        $this->assertTrue($active[0]['playablecredentialsredacted']);

        $DB->set_field('supermastermind_tokens', 'completed', 1, ['tokenhash' => $tokenhash]);
        $DB->set_field('supermastermind_tokens', 'timeused', time(), ['tokenhash' => $tokenhash]);
        $finished = $method->invoke(null, $activity->id, $student->id);
        $this->assertNotEmpty($finished[0]['secret']);
        $this->assertSame($tokenhash, $finished[0]['tokenhash']);
        $this->assertFalse($finished[0]['playablecredentialsredacted']);
    }

    public function test_delete_data_for_all_users_reconciles_grade(): void {
        $this->resetAfterTest();
        [, $student, $activity, $cm] = $this->create_graded_private_data();
        $context = \context_module::instance($cm->id);

        \mod_supermastermind\privacy\provider::delete_data_for_all_users_in_context($context);
        $this->assert_private_data_and_grade_deleted($student, $activity);
    }

    public function test_delete_data_for_user_reconciles_grade(): void {
        $this->resetAfterTest();
        [, $student, $activity, $cm] = $this->create_graded_private_data();
        $context = \context_module::instance($cm->id);
        $approved = new \core_privacy\local\request\approved_contextlist(
            $student,
            'mod_supermastermind',
            [$context->id]
        );

        \mod_supermastermind\privacy\provider::delete_data_for_user($approved);
        $this->assert_private_data_and_grade_deleted($student, $activity);
    }

    public function test_delete_data_for_users_reconciles_grade(): void {
        $this->resetAfterTest();
        [, $student, $activity, $cm] = $this->create_graded_private_data();
        $context = \context_module::instance($cm->id);
        $approved = new \core_privacy\local\request\approved_userlist(
            $context,
            'mod_supermastermind',
            [$student->id]
        );

        \mod_supermastermind\privacy\provider::delete_data_for_users($approved);
        $this->assert_private_data_and_grade_deleted($student, $activity);
    }
}
