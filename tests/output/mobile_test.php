<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tests for the Moodle App output of the attendance activity.
 *
 * @package    mod_attendance
 * @category   test
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_attendance\output;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/attendance/locallib.php');

/**
 * Tests for the Moodle App output of the attendance activity.
 *
 * @package    mod_attendance
 * @category   test
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_attendance\output\mobile
 */
final class mobile_test extends \advanced_testcase {
    /**
     * The student form must show its result in the activity page: the result template binds the module that only the
     * activity page provides, so a new page fails to render the activity information.
     */
    public function test_user_form_submits_in_same_page(): void {
        $this->resetAfterTest();
        set_config('studentscanmark', 1, 'attendance');
        [$course, $cm, $structure] = $this->create_attendance();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $sessionid = $this->add_session($structure, 0, true);

        $this->setUser($student);
        $result = $this->call_handler('mobile_user_form', [
            'cmid' => $cm->id,
            'courseid' => $course->id,
            'sessid' => $sessionid,
            'appversioncode' => 50200,
        ]);

        $html = $result['templates'][0]['html'];
        $this->assertSame(1, preg_match('/<ion-button\b[^>]*\bmethod="mobile_view_activity"[^>]*>/', $html, $button));
        $this->assertStringContainsString('samePage="true"', $button[0]);
        $this->assertStringContainsString('[preSets]="{getFromCache: 0, saveToCache: 0}"', $button[0]);
    }

    /**
     * The teacher form submission records marks only for the users on the session's attendance list.
     */
    public function test_teacher_submission_rejects_users_not_on_session_list(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $cm, $structure] = $this->create_attendance();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $member = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $nonmember = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $outsider = $this->getDataGenerator()->create_and_enrol($this->getDataGenerator()->create_course(), 'student');
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $member->id]);
        $commonsession = $this->add_session($structure, 0);
        $groupsession = $this->add_session($structure, $group->id);
        $statusid = array_key_first(attendance_get_statuses($structure->id));

        $this->setUser($teacher);
        $this->assert_teacher_submission_refused($cm, $commonsession, $outsider->id, $statusid, 'not on the attendance list');
        $this->assert_teacher_submission_refused($cm, $groupsession, $nonmember->id, $statusid, 'not on the attendance list');

        $this->call_handler('mobile_view_activity', [
            'cmid' => $cm->id,
            'courseid' => $course->id,
            'sessid' => $groupsession,
            'status' . $member->id => $statusid,
        ]);
        $log = $DB->get_record('attendance_log', ['sessionid' => $groupsession, 'studentid' => $member->id], '*', MUST_EXIST);
        $this->assertEquals($statusid, $log->statusid);
        $this->assertEquals($teacher->id, $log->takenby);
    }

    /**
     * The teacher form submission cannot record marks in a session of another attendance activity.
     */
    public function test_teacher_submission_rejects_session_of_another_activity(): void {
        $this->resetAfterTest();
        [$course, $cm] = $this->create_attendance();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        [$othercourse, , $otherstructure] = $this->create_attendance();
        $otherstudent = $this->getDataGenerator()->create_and_enrol($othercourse, 'student');
        $othersession = $this->add_session($otherstructure, 0);
        $statusid = array_key_first(attendance_get_statuses($otherstructure->id));

        $this->setUser($teacher);
        $this->assert_teacher_submission_refused($cm, $othersession, $otherstudent->id, $statusid, 'not in this activity');
    }

    /**
     * Creates a course with an attendance activity as the administrator, who also adds the test sessions.
     *
     * @return array the course, the course module and the attendance structure
     */
    private function create_attendance(): array {
        global $DB;
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $attendance = $this->getDataGenerator()->create_module('attendance', ['course' => $course->id]);
        $cm = get_coursemodule_from_id('attendance', $attendance->cmid, 0, false, MUST_EXIST);
        $record = $DB->get_record('attendance', ['id' => $cm->instance], '*', MUST_EXIST);
        $structure = new \mod_attendance_structure($record, $cm, $course, \context_module::instance($cm->id));
        return [$course, $cm, $structure];
    }

    /**
     * Adds a session that started a minute ago.
     *
     * @param \mod_attendance_structure $structure
     * @param int $groupid
     * @param bool $studentscanmark
     * @return int the session id
     */
    private function add_session(\mod_attendance_structure $structure, int $groupid, bool $studentscanmark = false): int {
        return $structure->add_session((object) [
            'sessdate' => time() - MINSECS,
            'duration' => HOURSECS,
            'groupid' => $groupid,
            'description' => '',
            'descriptionformat' => FORMAT_HTML,
            'descriptionitemid' => 0,
            'calendarevent' => 0,
            'timemodified' => time(),
            'statusset' => 0,
            'studentscanmark' => (int) $studentscanmark,
            'absenteereport' => 1,
        ]);
    }

    /**
     * Submits the teacher form for one user and asserts that the submission is refused without storing a mark.
     *
     * @param \stdClass $cm
     * @param int $sessionid
     * @param int $userid
     * @param int $statusid
     * @param string $reason expected text of the refusal
     */
    private function assert_teacher_submission_refused(
        \stdClass $cm,
        int $sessionid,
        int $userid,
        int $statusid,
        string $reason
    ): void {
        global $DB;
        $refusal = null;
        try {
            $this->call_handler('mobile_view_activity', [
                'cmid' => $cm->id,
                'courseid' => $cm->course,
                'sessid' => $sessionid,
                'status' . $userid => $statusid,
            ]);
        } catch (\Throwable $e) {
            $refusal = $e;
        }
        $this->assertFalse(
            $DB->record_exists('attendance_log', ['sessionid' => $sessionid, 'studentid' => $userid]),
            'A mark was stored for a submission that must be refused.'
        );
        $this->assertInstanceOf(\core\exception\invalid_parameter_exception::class, $refusal);
        $this->assertStringContainsString($reason, $refusal->debuginfo);
    }

    /**
     * Calls a mobile handler on a fresh page, as each app request does.
     *
     * @param string $method
     * @param array $args
     * @return array
     */
    private function call_handler(string $method, array $args): array {
        global $PAGE, $OUTPUT;
        $PAGE = new \moodle_page();
        $OUTPUT = new \core\output\bootstrap_renderer();
        return mobile::$method($args);
    }
}
