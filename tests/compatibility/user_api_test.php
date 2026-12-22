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

namespace local_taskflow\compatibility;

use local_taskflow\local\compatibility\user_api;

/**
 * Tests for the user create/update wrapper.
 *
 * @package   local_taskflow
 * @copyright 2026 Wunderbyte GmbH
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_taskflow\local\compatibility\user_api
 */
final class user_api_test extends \advanced_testcase {
    /**
     * A user can be created and updated, from an object or an array, without debugging() calls.
     *
     * @return void
     */
    public function test_create_and_update_user(): void {
        global $CFG, $DB;
        $this->resetAfterTest();

        $sink = $this->redirectEvents();
        $userid = user_api::create_user((object) [
            'username' => 'compatuser',
            'firstname' => 'Compat',
            'lastname' => 'User',
            'email' => 'compatuser@example.com',
            'password' => 'Not-used-1!',
            'auth' => 'manual',
            'confirmed' => 1,
            'mnethostid' => $CFG->mnet_localhost_id,
        ], false);
        $this->assertGreaterThan(0, $userid);
        $this->assertSame('Compat', $DB->get_field('user', 'firstname', ['id' => $userid]));
        $created = array_filter($sink->get_events(), fn($event) => $event instanceof \core\event\user_created);
        $this->assertCount(1, $created);

        // An object is accepted.
        user_api::update_user((object) ['id' => $userid, 'firstname' => 'Changed'], false);
        $this->assertSame('Changed', $DB->get_field('user', 'firstname', ['id' => $userid]));

        // An array is accepted as well, as with the old user_update_user().
        $sink->clear();
        user_api::update_user(['id' => $userid, 'lastname' => 'Array'], false, false);
        $this->assertSame('Array', $DB->get_field('user', 'lastname', ['id' => $userid]));
        $updated = array_filter($sink->get_events(), fn($event) => $event instanceof \core\event\user_updated);
        $this->assertCount(0, $updated);
        $sink->close();

        $this->assertDebuggingNotCalled();
    }
}
