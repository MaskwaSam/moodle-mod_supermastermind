<?php
namespace mod_supermastermind;

defined('MOODLE_INTERNAL') || die();

use mod_supermastermind\local\report_repository;

/**
 * Behavioral coverage for report participant visibility and selector pagination.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(report_repository::class)]
final class report_test extends \advanced_testcase {
    public function test_selector_and_history_apply_consistent_visibility_beyond_fifty_users(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('supermastermind', [
            'course' => $course->id,
            'name' => 'Report visibility test',
        ]);
        $cm = get_coursemodule_from_instance('supermastermind', $activity->id, $course->id, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);

        $enrolledids = [];
        for ($index = 0; $index < 51; $index++) {
            $user = $this->getDataGenerator()->create_user([
                'firstname' => 'Participant',
                'lastname' => sprintf('%03d', $index),
            ]);
            $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
            $enrolledids[] = (int)$user->id;
        }

        $historical = $this->getDataGenerator()->create_user([
            'firstname' => 'Historical',
            'lastname' => 'Participant',
        ]);
        $unrelated = $this->getDataGenerator()->create_user([
            'firstname' => 'Unrelated',
            'lastname' => 'Site User',
        ]);
        $deleted = $this->getDataGenerator()->create_user([
            'firstname' => 'Deleted',
            'lastname' => 'Attempt Owner',
        ]);
        $this->insert_attempt($activity->id, $historical->id);
        delete_user($deleted);
        $this->insert_attempt($activity->id, $deleted->id);

        $this->assertSame(52, report_repository::count_participants($context, $activity->id, false));
        $firstpage = report_repository::get_participants($context, $activity->id, false, 0, 50);
        $secondpage = report_repository::get_participants($context, $activity->id, false, 50, 50);
        $this->assertCount(50, $firstpage);
        $this->assertCount(2, $secondpage);
        $visibleids = array_merge(array_keys($firstpage), array_keys($secondpage));
        foreach ($enrolledids as $userid) {
            $this->assertContains($userid, $visibleids);
        }
        $this->assertContains((int)$historical->id, $visibleids);
        $this->assertNotContains((int)$unrelated->id, $visibleids);
        $this->assertNotContains((int)$deleted->id, $visibleids);

        $this->assertSame(1, report_repository::count_participants($context, $activity->id, true));
        $this->assertNotFalse(report_repository::get_participant(
            $context, $activity->id, false, $historical->id
        ));
        $this->assertFalse(report_repository::get_participant(
            $context, $activity->id, false, $unrelated->id
        ));
        $this->assertFalse(report_repository::get_participant(
            $context, $activity->id, false, $deleted->id
        ));

        $historyusers = report_repository::get_history_users([$historical->id, $deleted->id]);
        $this->assertArrayHasKey($historical->id, $historyusers);
        $this->assertArrayNotHasKey($deleted->id, $historyusers);
    }

    private function insert_attempt(int $supermastermindid, int $userid): void {
        global $DB;
        $DB->insert_record('supermastermind_attempts', (object)[
            'supermastermindid' => $supermastermindid,
            'userid' => $userid,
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
    }
}
