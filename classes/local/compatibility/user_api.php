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

namespace local_taskflow\local\compatibility;

use stdClass;

/**
 * Create and update Moodle users on every supported Moodle version.
 *
 * Moodle 5.3 moved user_create_user() and user_update_user() from user/lib.php to \core\user
 * and deprecated the old functions (MDL-82650). The new methods do not exist before 5.3.
 *
 * TODO: Delete this class once Moodle 5.3 is the lowest supported version (4.5 to 5.2 dropped)
 * and call \core\user::create_user() and \core\user::update_user() directly instead.
 * Core removes the old functions in Moodle 6.0 (MDL-89001).
 *
 * @package local_taskflow
 * @copyright 2026 Wunderbyte GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class user_api {
    /**
     * Create a user.
     *
     * @param stdClass|array $user user to create
     * @param bool $updatepassword if true, the authentication plugin will update the password
     * @param bool $triggerevent set false if the user_created event should not be triggered
     * @return int id of the new user
     */
    public static function create_user($user, bool $updatepassword = true, bool $triggerevent = true): int {
        global $CFG;

        $user = (object) $user;
        if (method_exists(\core\user::class, 'create_user')) {
            return \core\user::create_user($user, $updatepassword, $triggerevent);
        }
        require_once($CFG->dirroot . '/user/lib.php');
        return user_create_user($user, $updatepassword, $triggerevent);
    }

    /**
     * Update a user. The user is identified by the id property.
     *
     * @param stdClass|array $user the user to update
     * @param bool $updatepassword if true, the authentication plugin will update the password
     * @param bool $triggerevent set false if the user_updated event should not be triggered
     * @return void
     */
    public static function update_user($user, bool $updatepassword = true, bool $triggerevent = true): void {
        global $CFG;

        $user = (object) $user;
        if (method_exists(\core\user::class, 'update_user')) {
            \core\user::update_user($user, $updatepassword, $triggerevent);
            return;
        }
        require_once($CFG->dirroot . '/user/lib.php');
        user_update_user($user, $updatepassword, $triggerevent);
    }
}
