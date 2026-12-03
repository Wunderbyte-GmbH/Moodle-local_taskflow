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

namespace local_taskflow\form;

use advanced_testcase;
use context_system;
use local_taskflow\local\access\form_access;
use moodle_exception;
use stdClass;

/**
 * Access checks of the taskflow dynamic forms.
 *
 * Hidden fields of dynamic forms are client controlled, so every form must
 * reject submissions for users/assignments the current user has no rights on.
 *
 * @package local_taskflow
 * @category test
 * @copyright 2025 Wunderbyte GmbH <info@wunderbyte.at>
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_taskflow\local\access\form_access
 */
final class form_access_checks_test extends advanced_testcase {
    /** @var stdClass assignee */
    private stdClass $owner;

    /** @var stdClass supervisor of the assignee */
    private stdClass $supervisor;

    /** @var stdClass user without any relation to the assignee */
    private stdClass $stranger;

    /** @var stdClass user who may treat requests */
    private stdClass $reviewer;

    /** @var int assignment of $owner */
    private int $assignmentid;

    /** @var int assignment of $stranger */
    private int $strangerassignmentid;

    /**
     * Set up users, supervisor relation and assignments.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        $plugingenerator = self::getDataGenerator()->get_plugin_generator('local_taskflow');
        $plugingenerator->create_custom_profile_fields(['supervisor']);
        $plugingenerator->set_config_values();

        $gen = $this->getDataGenerator();
        $this->owner = $gen->create_user();
        $this->supervisor = $gen->create_user();
        $this->stranger = $gen->create_user();
        $this->reviewer = $gen->create_user();

        $fieldid = $DB->get_field('user_info_field', 'id', ['shortname' => 'supervisor'], MUST_EXIST);
        $DB->insert_record('user_info_data', (object)[
            'userid' => $this->owner->id,
            'fieldid' => $fieldid,
            'data' => (string)$this->supervisor->id,
        ]);

        $syscontext = context_system::instance();
        $supervisorrole = $gen->create_role(['shortname' => 'tfsupervisortest']);
        assign_capability('local/taskflow:issupervisor', CAP_ALLOW, $supervisorrole, $syscontext);
        role_assign($supervisorrole, $this->supervisor->id, $syscontext);
        // The stranger is a supervisor too, just not of the owner.
        role_assign($supervisorrole, $this->stranger->id, $syscontext);

        $reviewerrole = $gen->create_role(['shortname' => 'tfreviewertest']);
        assign_capability('local/taskflow:treatrequests', CAP_ALLOW, $reviewerrole, $syscontext);
        role_assign($reviewerrole, $this->reviewer->id, $syscontext);

        $this->assignmentid = $this->create_assignment($this->owner->id);
        $this->strangerassignmentid = $this->create_assignment($this->stranger->id);
    }

    /**
     * Insert a minimal assignment.
     *
     * @param int $userid
     * @return int
     */
    private function create_assignment(int $userid): int {
        global $DB;
        return $DB->insert_record('local_taskflow_assignment', (object)[
            'userid' => $userid,
            'ruleid' => 0,
            'unitid' => 0,
            'active' => 1,
            'status' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Link an evidence to the owner's assignment.
     *
     * @param int $userid
     * @param int $assignmentid
     * @return stdClass record of local_taskflow_assgin_comp
     */
    private function create_evidence(int $userid, int $assignmentid): stdClass {
        global $DB;
        $evidenceid = $DB->insert_record('competency_userevidence', (object)[
            'userid' => $userid,
            'usermodified' => $userid,
            'name' => 'Evidence',
            'description' => '',
            'descriptionformat' => FORMAT_PLAIN,
            'url' => '',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $record = (object)[
            'userid' => $userid,
            'assignmentid' => $assignmentid,
            'competencyevidenceid' => $evidenceid,
            'competencyid' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ];
        $record->id = $DB->insert_record('local_taskflow_assgin_comp', $record);
        return $record;
    }

    /**
     * Run check_access_for_dynamic_submission() of a form with the given (client controlled) ajax data.
     *
     * @param string $class
     * @param array $ajaxdata
     * @return void
     */
    private function check_access(string $class, array $ajaxdata): void {
        $form = $this->getMockBuilder($class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $property = new \ReflectionProperty(\moodleform::class, '_ajaxformdata');
        $property->setValue($form, $ajaxdata);
        $method = new \ReflectionMethod($class, 'check_access_for_dynamic_submission');
        $method->invoke($form);
    }

    /**
     * Assert that the access check throws.
     *
     * @param string $class
     * @param array $ajaxdata
     * @return void
     */
    private function assert_denied(string $class, array $ajaxdata): void {
        try {
            $this->check_access($class, $ajaxdata);
        } catch (moodle_exception $e) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail("Access check of {$class} should have denied " . json_encode($ajaxdata));
    }

    /**
     * Assert that the access check passes.
     *
     * @param string $class
     * @param array $ajaxdata
     * @return void
     */
    private function assert_allowed(string $class, array $ajaxdata): void {
        $this->check_access($class, $ajaxdata);
        $this->addToAssertionCount(1);
    }

    /**
     * Forms where the assignee (or supervisor) files a request for an assignment.
     *
     * @return array
     */
    public static function request_form_provider(): array {
        return [
            'not relevant for me' => [notrelevantforme::class],
            'request prolongation' => [requestprolongation::class],
        ];
    }

    /**
     * Request forms: only assignee, supervisor or editassignment holders may submit.
     *
     * @dataProvider request_form_provider
     * @covers \local_taskflow\form\notrelevantforme
     * @covers \local_taskflow\form\requestprolongation
     * @param string $class
     */
    public function test_request_forms(string $class): void {
        $data = ['userid' => $this->owner->id, 'assignmentid' => $this->assignmentid];

        $this->setUser($this->owner);
        $this->assert_allowed($class, $data);

        $this->setUser($this->supervisor);
        $this->assert_allowed($class, $data);

        $this->setAdminUser();
        $this->assert_allowed($class, $data);

        // Stranger filing a request for someone else.
        $this->setUser($this->stranger);
        $this->assert_denied($class, $data);

        // Stranger claiming to be the owner of someone else's assignment.
        $this->setUser($this->stranger);
        $this->assert_denied($class, ['userid' => $this->stranger->id, 'assignmentid' => $this->assignmentid]);

        // Owner pointing at an assignment that is not theirs.
        $this->setUser($this->owner);
        $this->assert_denied($class, ['userid' => $this->owner->id, 'assignmentid' => $this->strangerassignmentid]);

        // Non existing assignment.
        $this->assert_denied($class, ['userid' => $this->owner->id, 'assignmentid' => 0]);
    }

    /**
     * Uploading evidence.
     *
     * @covers \local_taskflow\form\userevidence
     */
    public function test_userevidence_upload(): void {
        $data = [
            'userid' => $this->owner->id,
            'assignmentid' => $this->assignmentid,
            'statusmode' => 'view',
            'assingmentcompetencyid' => 0,
        ];

        $this->setUser($this->owner);
        $this->assert_allowed(userevidence::class, $data);

        $this->setUser($this->supervisor);
        $this->assert_allowed(userevidence::class, $data);

        $this->setUser($this->stranger);
        $this->assert_denied(userevidence::class, $data);
        // Same with an empty statusmode, which previously skipped all checks.
        $this->assert_denied(userevidence::class, ['statusmode' => ''] + $data);
    }

    /**
     * Referencing an evidence link of another user/assignment is rejected.
     *
     * @covers \local_taskflow\form\userevidence
     */
    public function test_userevidence_foreign_evidence_reference(): void {
        $foreign = $this->create_evidence($this->stranger->id, $this->strangerassignmentid);

        $this->setUser($this->owner);
        $this->assert_denied(userevidence::class, [
            'userid' => $this->owner->id,
            'assignmentid' => $this->assignmentid,
            'statusmode' => 'view',
            'assingmentcompetencyid' => $foreign->id,
        ]);
    }

    /**
     * Approving/rejecting evidence.
     *
     * @covers \local_taskflow\form\userevidence
     */
    public function test_userevidence_setstatus(): void {
        $evidence = $this->create_evidence($this->owner->id, $this->assignmentid);
        $data = [
            'userid' => $this->owner->id,
            'assignmentid' => $this->assignmentid,
            'statusmode' => 'setstatus',
            'assingmentcompetencyid' => $evidence->id,
        ];

        // Nobody may approve their own evidence.
        $this->setUser($this->owner);
        $this->assert_denied(userevidence::class, $data);

        $this->setUser($this->stranger);
        $this->assert_denied(userevidence::class, $data);

        $this->setUser($this->supervisor);
        $this->assert_allowed(userevidence::class, $data);

        $this->setUser($this->reviewer);
        $this->assert_allowed(userevidence::class, $data);
    }

    /**
     * Deleting evidence.
     *
     * @covers \local_taskflow\form\delete_userevidence
     */
    public function test_delete_userevidence(): void {
        $evidence = $this->create_evidence($this->owner->id, $this->assignmentid);
        $data = ['userid' => $this->owner->id, 'evidenceid' => $evidence->competencyevidenceid];

        $this->setUser($this->owner);
        $this->assert_allowed(delete_userevidence::class, $data);

        $this->setUser($this->supervisor);
        $this->assert_allowed(delete_userevidence::class, $data);

        $this->setUser($this->stranger);
        $this->assert_denied(delete_userevidence::class, $data);
        // Spoofing the userid to the own one does not help, the evidence must belong to the userid.
        $this->assert_denied(delete_userevidence::class, [
            'userid' => $this->stranger->id,
            'evidenceid' => $evidence->competencyevidenceid,
        ]);

        // Missing evidence.
        $this->setUser($this->owner);
        $this->assert_denied(delete_userevidence::class, ['userid' => $this->owner->id, 'evidenceid' => 0]);
    }

    /**
     * Dashboard user selector.
     *
     * @covers \local_taskflow\form\dynamic_select_users
     */
    public function test_dynamic_select_users(): void {
        $this->setUser($this->stranger);
        $this->assert_denied(dynamic_select_users::class, ['userid' => $this->owner->id]);
        $this->assert_allowed(dynamic_select_users::class, ['userid' => $this->stranger->id]);

        $this->setUser($this->supervisor);
        $this->assert_allowed(dynamic_select_users::class, ['userid' => $this->owner->id]);
        $this->assert_denied(dynamic_select_users::class, ['userid' => $this->reviewer->id]);

        $this->setAdminUser();
        $this->assert_allowed(dynamic_select_users::class, ['userid' => $this->owner->id]);
    }

    /**
     * Rule wizard steps require createrules, since the last step persists the rule.
     *
     * @covers \local_taskflow\form\form_base
     */
    public function test_rule_wizard_requires_createrules(): void {
        $this->setUser($this->owner);
        $this->assert_denied(\local_taskflow\form\rules\rule::class, []);

        $this->setAdminUser();
        $this->assert_allowed(\local_taskflow\form\rules\rule::class, []);
    }

    /**
     * Supervisor relation helper.
     */
    public function test_is_supervisor_of(): void {
        $this->setUser($this->supervisor);
        $this->assertTrue(form_access::is_supervisor_of($this->owner->id));
        $this->assertFalse(form_access::is_supervisor_of($this->stranger->id));

        // Has the capability, but is not the owner's supervisor.
        $this->setUser($this->stranger);
        $this->assertFalse(form_access::is_supervisor_of($this->owner->id));

        // Is the owner's supervisor by profile field, but lacks the capability.
        $this->setUser($this->supervisor);
        unassign_capability('local/taskflow:issupervisor', $this->get_roleid('tfsupervisortest'));
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse(form_access::is_supervisor_of($this->owner->id));
    }

    /**
     * Role id by shortname.
     *
     * @param string $shortname
     * @return int
     */
    private function get_roleid(string $shortname): int {
        global $DB;
        return (int)$DB->get_field('role', 'id', ['shortname' => $shortname], MUST_EXIST);
    }
}
