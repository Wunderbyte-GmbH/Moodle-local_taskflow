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
 * Shortcodes for local_taskflow
 *
 * @package local_taskflow
 * @subpackage db
 * @copyright 2025 Georg Maißer
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_taskflow;

use context_system;
use core_component;
use local_taskflow\local\assignment_status\assignment_status_facade;
use local_taskflow\output\assignmentsdashboard;
use local_taskflow\output\assignmentsdashboard\myassignmentsprovider;
use local_taskflow\output\requestsdashboard;
use local_taskflow\output\requestsdashboardhr;
use local_taskflow\output\rulesdashboard;
use local_taskflow\output\assignmentsdashboard\supervisorassignmentsprovider;
use local_wunderbyte_table\wunderbyte_table;
use mod_booking\form\dynamicdeputyselect;

/**
 * Shows the dashboard.
 */
class shortcodes {
    /**
     * Prints the assignements.
     * @param string $shortcode
     * @param array $args
     * @param string|null $content
     * @param object $env
     * @param Closure $next
     * @return string
     */
    public static function assignmentsdashboard($shortcode, $args, $content, $env, $next) {
        global $PAGE;

        $error = shortcodes_handler::validatecondition($shortcode, $args, ['local/taskflow:editassignment']);
        if ($error['error'] === 1) {
            return $error['message'];
        }
        $arguments = self::normalize_arguments($args);
        $provider = new myassignmentsprovider(0, $arguments);

        $renderinstance = new assignmentsdashboard($provider, 0, $arguments);
        $renderinstance->table->declare_access_by_capability('local/taskflow:editassignment', context_system::instance());
        $renderinstance->get_assignmentsdashboard();
        $renderinstance->set_general_table_heading($args);

        $renderer = $PAGE->get_renderer('local_taskflow');
        return $renderer->render($renderinstance);
    }

    /**
     * My Assignments.
     *
     * @param string $shortcode
     * @param array $args
     * @param string|null $content
     * @param object $env
     * @param Closure $next
     * @return string
     */
    public static function myassignments($shortcode, $args, $content, $env, $next) {
        global $PAGE, $USER;

        $error = shortcodes_handler::validatecondition($shortcode, $args, []);
        if ($error['error'] === 1) {
            return $error['message'];
        }
        $arguments = self::normalize_arguments($args);
        $arguments['active'] = $arguments['active'] ?? 1;
        $arguments['userid'] = $arguments['userid'] ?? $USER->id;
        $provider = new myassignmentsprovider($arguments['userid'], $arguments);

        $renderinstance = new assignmentsdashboard($provider, $arguments['userid'], $arguments);
        if ((int)$arguments['userid'] === (int)$USER->id) {
            // The own assignments are only reloaded by the user they belong to.
            $renderinstance->table->declare_access_by_callback(
                [self::class, 'own_table_access_callback'],
                ['userid' => (int)$USER->id]
            );
        } else {
            // The author of the shortcode chose to show the assignments of a fixed user to everybody who sees the page.
            $renderinstance->table->declare_access_for_logged_in_users();
        }
        $renderinstance->get_assignmentsdashboard();
        $renderinstance->set_my_table_heading($args);
        $renderinstance->set_my_table_information();

        $renderer = $PAGE->get_renderer('local_taskflow');
        return $renderer->render($renderinstance);
    }

    /**
     * My Assignments.
     *
     * @param string $shortcode
     * @param array $args
     * @param string|null $content
     * @param object $env
     * @param Closure $next
     * @return string
     */
    public static function supervisorassignments($shortcode, $args, $content, $env, $next) {
        global $PAGE, $USER, $OUTPUT;

        $error = shortcodes_handler::validatecondition($shortcode, $args, ['local/taskflow:issupervisor']);
        if ($error['error'] === 1) {
            return $error['message'];
        }
        $arguments = self::normalize_arguments($args);
        $provider = new supervisorassignmentsprovider($USER->id, $arguments);

        $renderinstance = new assignmentsdashboard($provider, $USER->id, $arguments);
        // The table lists the team of this supervisor: only they reload it, and only as long as they are supervisor.
        $renderinstance->table->declare_access_by_callback(
            [self::class, 'own_table_access_callback'],
            ['userid' => (int)$USER->id],
            context_system::instance(),
            'local/taskflow:issupervisor'
        );
        $renderinstance->get_supervisordashboard();
        $renderinstance->set_supervisor_table_heading($args);

        $output = "";
        if (
            core_component::get_plugin_directory('mod', 'booking')
            && (isset($args['deputyselect']) || !empty($args['deputyselect']))
            && class_exists("\\bookingextension_confirmation_supervisor\\local\\confirmbooking")
            && get_config('bookingextension_confirmation_supervisor', 'confirmationsupervisorenabled')
        ) {
            if (has_capability('mod/booking:assigndeputies', context_system::instance())) {
                $deputytext = [];
                $output .= "<div>";
                $deputytext['deputydisplay'] = dynamicdeputyselect::get_display_deputies_data();
                $output .= $OUTPUT->render_from_template('mod_booking/deputydisplay', $deputytext);
                $output .= $OUTPUT->render_from_template('mod_booking/deputyselect', []);
                $output .= "</div>";
                $output .= "<br>";
            }
        }

        $renderer = $PAGE->get_renderer('local_taskflow');
        $output .= $renderer->render($renderinstance);
        return $output;
    }

    /**
     * Access check of tables built for a single user, called by the table for the current user.
     * The tables are cached and reloaded by their hash, so they have to do this check themselves.
     *
     * @param wunderbyte_table $table
     * @param array $args userid: the user the table was built for
     * @return bool
     */
    public static function own_table_access_callback(wunderbyte_table $table, array $args): bool {
        global $USER;
        return !empty($args['userid']) && (int)$args['userid'] === (int)$USER->id;
    }

    /**
     * Prints out list of previous history items in a card..
     * Arguments can be 'userid'.
     *
     * @param string $shortcode
     * @param array $args
     * @param string|null $content
     * @param object $env
     * @param Closure $next
     * @return string
     */
    public static function rulesdashboard($shortcode, $args, $content, $env, $next) {

        global $PAGE;

        $error = shortcodes_handler::validatecondition($shortcode, $args, ['local/taskflow:viewrules']);
        if ($error['error'] === 1) {
            return $error['message'];
        }

        $dashboard = new rulesdashboard([]);
        $renderer = $PAGE->get_renderer('local_taskflow');
        return $renderer->render($dashboard);
    }

    /**
     * Prints out a table of the requests.
     *
     * @param string $shortcode
     * @param array $args
     * @param string|null $content
     * @param object $env
     * @param Closure $next
     * @return string
     */
    public static function requests($shortcode, $args, $content, $env, $next) {

        global $PAGE, $OUTPUT, $USER;

        $error = shortcodes_handler::validatecondition($shortcode, $args, ['local/taskflow:viewrequests']);
        if ($error['error'] === 1) {
            return $error['message'];
        }
        if (!empty($args['noheader'])) {
            $header = false;
        } else {
            $header = true;
        }
        $perpage = !empty($args['perpage']) ? (int)$args['perpage'] : 10;
        // Optional scope: pass a different one for each occurrence when the requests list is shown
        // more than once on one page (the dashboards do), so the tables get distinct ids.
        $scope = !empty($args['scope']) ? (string)$args['scope'] : '';
        $output = "";
        $hrusersstring = get_config('bookingextension_confirmation_supervisor', 'confirmation_supervisor_hrusers');
        $hrusers = explode(',', $hrusersstring);
        $dashboarddata = [
            'header' => $header,
            'perpage' => $perpage,
            'scope' => $scope,
            'bulkactions' => !empty($args['bulkactions']),
            'toolbartemplate' => !empty($args['toolbartemplate']),
        ];
        if (!empty($args['all'])) {
            // The dashboards read "all" from any sub-array of their data (checked against viewallrequests);
            // not from 'scope', which keeps the tables of one page apart.
            $dashboarddata['requestscope'] = ['all' => 1];
        }
        if (in_array($USER->id, $hrusers, false)) {
            $dashboard = new requestsdashboardhr($dashboarddata);
        } else {
            $dashboard = new requestsdashboard($dashboarddata);
        }
        if (
            core_component::get_plugin_directory('mod', 'booking')
            && (isset($args['deputyselect']) || !empty($args['deputyselect']))
            && class_exists("\\bookingextension_confirmation_supervisor\\local\\confirmbooking")
            && get_config('bookingextension_confirmation_supervisor', 'confirmationsupervisorenabled')
        ) {
            if (has_capability('mod/booking:assigndeputies', context_system::instance())) {
                $deputytext = [];
                $output .= "<div>";
                $deputytext['deputydisplay'] = dynamicdeputyselect::get_display_deputies_data();
                $output .= $OUTPUT->render_from_template('mod_booking/deputydisplay', $deputytext);
                $output .= $OUTPUT->render_from_template('mod_booking/deputyselect', []);
                $output .= "</div>";
                $output .= "<br>";
            }
        }
        $renderer = $PAGE->get_renderer('local_taskflow');
        $output .= $renderer->render($dashboard);
        return $output;
    }

    /**
     * Outputs message(s) when assignment dashboards have data.
     *
     * @param string $shortcode
     * @param array $args
     * @param string|null $content
     * @param object $env
     * @param Closure $next
     * @return string
     */
    public static function assignmentsavailability($shortcode, $args, $content, $env, $next) {
        global $USER;

        $svproviderhasrecords = false;
        $hrefmy = $args['hrefmy'] ?? '';
        $hrefsv = $args['hrefsv'] ?? '';
        $myprovider = new myassignmentsprovider(
            $USER->id,
            [
            'active' => 1,
            'status' => [
            assignment_status_facade::get_status_identifier('overdue'),
            assignment_status_facade::get_status_identifier('prolonged'),
            assignment_status_facade::get_status_identifier('assigned'),
            assignment_status_facade::get_status_identifier('partially_completed'),
            assignment_status_facade::get_status_identifier('reprimand'),
            assignment_status_facade::get_status_identifier('sanction'),
            ],
            ]
        );
        $myproviderhasrecords = $myprovider->has_records();

        if (has_capability('local/taskflow:issupervisor', context_system::instance())) {
            $supervisorprovider = new supervisorassignmentsprovider($USER->id, ['active' => 1, 'toclarify' => 1]);
            $svproviderhasrecords = $supervisorprovider->has_records();
        }

        if (!$myproviderhasrecords && !$svproviderhasrecords) {
            return '';
        }

        $inner = '';
        $disclaimer = taskflow_stringmanager::get_string('disclaimer');
        if ($myproviderhasrecords) {
            $inner .= '<div>'
                . taskflow_stringmanager::get_string('assignmentsavailablemy', $hrefmy)
                . '</div>';
        }

        if ($svproviderhasrecords) {
            $inner .= '<br>'
                . '<div>'
                . taskflow_stringmanager::get_string('assignmentsavailablesupervisor', $hrefsv)
                . '</div>';
        }

        return '<div  class="alert alert-warning border-2" role="alert">'
            . "<div>{$disclaimer}</div>"
            . '<br>'
            . $inner
            . '</div>';
    }

    /**
     * So we don't have one place to interprete shortcode arguments,
     *
     * @param array $args
     *
     * @return array
     *
     */
    private static function normalize_arguments(array $args) {
        // 0 means inactive only.
        // 1 means active only.
        // 2 means all.
        $args['active'] = $args['active'] ?? 2;
        return $args;
    }
}
