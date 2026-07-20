<?php
namespace mod_supermastermind;

defined('MOODLE_INTERNAL') || die();

/**
 * Capability coverage for playable and view-only roles.
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class access_test extends \advanced_testcase {

    public function test_default_roles_receive_intentional_play_permissions(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('supermastermind', [
            'course' => $course->id,
            'name' => 'Capability test game',
        ]);
        $cm = get_coursemodule_from_instance('supermastermind', $activity->id, $course->id, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);

        $student = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $editingteacher = $this->getDataGenerator()->create_user();
        $manager = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'teacher');
        $this->getDataGenerator()->enrol_user($editingteacher->id, $course->id, 'editingteacher');

        $managerrole = get_archetype_roles('manager');
        $managerrole = reset($managerrole);
        role_assign($managerrole->id, $manager->id, \context_system::instance()->id);

        $this->assertTrue(has_capability('mod/supermastermind:view', $context, $student));
        $this->assertTrue(has_capability('mod/supermastermind:submit', $context, $student));
        $this->assertTrue(has_capability('mod/supermastermind:view', $context, $teacher));
        $this->assertTrue(has_capability('mod/supermastermind:submit', $context, $teacher));
        $this->assertTrue(has_capability('mod/supermastermind:view', $context, $editingteacher));
        $this->assertTrue(has_capability('mod/supermastermind:submit', $context, $editingteacher));
        $this->assertTrue(has_capability('mod/supermastermind:view', $context, $manager));
        $this->assertTrue(has_capability('mod/supermastermind:submit', $context, $manager));

        $guest = guest_user();
        $this->assertTrue(has_capability('mod/supermastermind:view', $context, $guest));
        $this->assertFalse(has_capability('mod/supermastermind:submit', $context, $guest));
    }
}
