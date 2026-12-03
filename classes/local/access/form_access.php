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
 * Server-side access checks for taskflow dynamic forms.
 *
 * Dynamic form hidden fields (userid, assignmentid, evidenceid, ...) are fully client controlled,
 * so every form must re-validate them here instead of trusting what the JS sent.
 *
 * @package local_taskflow
 * @copyright 2025 Wunderbyte GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_taskflow\local\access;

use context_system;
use local_taskflow\local\supervisor\supervisor;
use required_capability_exception;
use stdClass;

/**
 * Server-side access checks for taskflow dynamic forms.
 */
class form_access {
    /**
     * Is the current user the (deputy) supervisor of $userid?
     *
     * @param int $userid
     * @return bool
     */
    public static function is_supervisor_of(int $userid): bool {
        global $USER;
        if (!has_capability('local/taskflow:issupervisor', context_system::instance())) {
            return false;
        }
        return supervisor::is_subordinate((int)$USER->id, $userid);
    }

    /**
     * Require that the current user may look at data of $userid (dashboard user selector).
     *
     * @param int $userid
     * @return void
     */
    public static function require_view_user(int $userid): void {
        global $USER;
        $context = context_system::instance();
        if (
            $userid == $USER->id
            || has_capability('local/taskflow:viewreports', $context)
            || self::is_supervisor_of($userid)
        ) {
            return;
        }
        throw new required_capability_exception($context, 'local/taskflow:viewreports', 'nopermissions', '');
    }

    /**
     * Load the assignment and make sure it belongs to $userid.
     *
     * @param int $assignmentid
     * @param int $userid
     * @return stdClass
     */
    public static function get_assignment_of_user(int $assignmentid, int $userid): stdClass {
        global $DB;
        $assignment = $DB->get_record('local_taskflow_assignment', ['id' => $assignmentid], '*', IGNORE_MISSING);
        if (!$assignment || (int)$assignment->userid !== $userid) {
            throw new \moodle_exception('invalidrecord', 'error', '', 'local_taskflow_assignment');
        }
        return $assignment;
    }

    /**
     * Require that the current user may act on (create requests / upload evidence for) an assignment.
     *
     * Allowed: the assignee, their supervisor/deputy, or holders of $capability.
     *
     * @param int $assignmentid
     * @param int $userid the assignee as submitted by the form
     * @param string $capability capability that grants access to any user's assignment
     * @return stdClass the assignment record
     */
    public static function require_act_on_assignment(
        int $assignmentid,
        int $userid,
        string $capability = 'local/taskflow:editassignment'
    ): stdClass {
        global $USER;
        $assignment = self::get_assignment_of_user($assignmentid, $userid);
        $context = context_system::instance();
        if (
            $userid == $USER->id
            || has_capability($capability, $context)
            || self::is_supervisor_of($userid)
        ) {
            return $assignment;
        }
        throw new required_capability_exception($context, $capability, 'nopermissions', '');
    }

    /**
     * Require that the current user may approve/reject evidence of $userid.
     *
     * Never your own evidence; otherwise request treaters or the user's supervisor.
     *
     * @param int $assignmentid
     * @param int $userid
     * @return void
     */
    public static function require_review_evidence(int $assignmentid, int $userid): void {
        global $USER;
        self::get_assignment_of_user($assignmentid, $userid);
        $context = context_system::instance();
        if (
            $userid != $USER->id
            && (
                has_capability('local/taskflow:treatrequests', $context)
                || self::is_supervisor_of($userid)
            )
        ) {
            return;
        }
        throw new required_capability_exception($context, 'local/taskflow:treatrequests', 'nopermissions', '');
    }
}
