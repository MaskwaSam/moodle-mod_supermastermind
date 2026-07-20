<?php
namespace mod_supermastermind;

defined('MOODLE_INTERNAL') || die();

/**
 * Tests for deterministic scoring and trusted duration formatting.
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class lib_test extends \advanced_testcase {

    public function test_duration_formatting(): void {
        $this->assertSame('0:00', supermastermind_format_duration(0));
        $this->assertSame('1:05', supermastermind_format_duration(65000));
        $this->assertSame('1:01:01', supermastermind_format_duration(3661000));
        $this->assertSame('0:00', supermastermind_format_duration(-1000));
    }

    public function test_lost_and_helped_games_cannot_earn_competitive_points(): void {
        $this->assertSame(0.0, supermastermind_calculate_points(3, false, 8, 1000, false));
        $this->assertSame(1.0, supermastermind_calculate_points(7, true, 1, 1000, true));
    }

    public function test_slower_trusted_time_does_not_improve_score(): void {
        $fast = supermastermind_calculate_points(5, true, 5, 10000, false);
        $slow = supermastermind_calculate_points(5, true, 5, 120000, false);
        $this->assertGreaterThan($slow, $fast);
    }

    public function test_global_grade_recalculation_includes_unenrolled_attempt_owner(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('supermastermind', [
            'course' => $course->id,
            'name' => 'Historical grade test',
            'progressionmode' => 'locked',
            'grademode' => 'selectedlengths',
            'grademax' => 100,
        ]);
        $DB->insert_record('supermastermind_attempts', (object)[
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
        supermastermind_update_grades($activity);

        $manualinstance = $DB->get_record('enrol', [
            'courseid' => $course->id,
            'enrol' => 'manual',
        ], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($manualinstance, $student->id);
        $activity->grademax = 50;
        $DB->update_record('supermastermind', $activity);
        supermastermind_grade_item_update($activity);
        supermastermind_update_grades($activity);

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
        $this->assertEqualsWithDelta(10.0, (float)$grade->finalgrade, 0.00001);
    }

    public function test_targeted_grade_callback_clears_grade_after_final_attempt_deleted(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $activity = $this->getDataGenerator()->create_module('supermastermind', [
            'course' => $course->id,
            'name' => 'Targeted grade clear test',
            'grademode' => 'selectedlengths',
            'grademax' => 100,
        ]);
        $DB->insert_record('supermastermind_attempts', (object)[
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
        supermastermind_update_grades($activity, $student->id);
        $DB->delete_records('supermastermind_attempts', [
            'supermastermindid' => $activity->id,
            'userid' => $student->id,
        ]);

        supermastermind_update_grades($activity, $student->id);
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
        $this->assertNull($grade->rawgrade);
    }
}
