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

namespace local_taskflow\external;

use advanced_testcase;
use tool_mocktesttime\time_mock;
use context_system;

/**
 * Test unit class of local_taskflow.
 *
 * @package local_taskflow
 * @category test
 * @copyright 2025 Wunderbyte GmbH <info@wunderbyte.at>
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class load_dashboard_test extends advanced_testcase {
    /** @var string|null Stores the external user data. */
    protected ?string $externaldata = null;

    /**
     * Setup the test environment.
     */
    protected function setUp(): void {
        parent::setUp();
        time_mock::init();
        time_mock::set_mock_time(strtotime('now'));
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
    }

    /**
     * Mandatory clean-up after each test.
     */
    public function tearDown(): void {
        global $DB;
        parent::tearDown();
        $plugingenerator = self::getDataGenerator()->get_plugin_generator('local_taskflow');
        $plugingenerator->teardown();
    }


    /**
     * Example test: Ensure external data is loaded.
     * @covers \local_taskflow\external\load_dashboard
     * @covers \local_taskflow\output\dashboard
     * @covers \local_taskflow\local\assignment_information\assignment_information
     * @covers \local_taskflow\local\assignments\assignment_query_builder
     * @runInSeparateProcess
     */
    public function test_execute_removes_user_from_cache(): void {
        global $PAGE;
        $PAGE->set_url('/local/taskflow/tests/fake.php');

        if (!method_exists('mod_booking\shortcodes', 'listtoapprove')) {
            $this->markTestSkipped('mod_booking\\shortcodes already loaded; cannot simulate missing class.');
        }
        global $PAGE;

        // Ensure the page has system context (like in execute()).
        $PAGE->set_context(context_system::instance());
        $this->setAdminUser();
        $result = load_dashboard::execute();

        // Basic structure.
        $this->assertIsArray($result);
        $this->assertArrayHasKey('data', $result);
        $this->assertArrayHasKey('template', $result);
        $this->assertArrayHasKey('js', $result);

        // Data should be valid JSON.
        $decoded = json_decode($result['data'], true);
        $this->assertIsArray($decoded);

        // Template should be local_taskflow/dashboard.
        $this->assertEquals('local_taskflow/dashboard', $result['template']);
        $this->assertEquals('local_taskflow/dashboard', $decoded['template']);

        // JS footer code may be empty string or contain AMD requires.
        $this->assertIsString($result['js']);

        // The web service must not call debugging(), e.g. for deprecated class names.
        $this->assertDebuggingNotCalled();
    }

    /**
     * Example test: Ensure external data is loaded.
     * @covers \local_taskflow\external\load_dashboard
     * @covers \local_taskflow\local\assignments\assignment_query_builder
     *
     * @runInSeparateProcess
     */
    public function test_execute_returns_definition_matches_execute_returns(): void {
        if (!method_exists('mod_booking\shortcodes', 'listtoapprove')) {
            $this->markTestSkipped('mod_booking\\shortcodes already loaded; cannot simulate missing class.');
        }
        global $PAGE;
        $PAGE->set_url('/local/taskflow/tests/fake.php');
        $this->setAdminUser();
        $definition = load_dashboard::execute_returns();
        $keys = array_keys($definition->keys);
        $this->assertEqualsCanonicalizing(['data', 'template', 'js'], $keys);
    }
}
