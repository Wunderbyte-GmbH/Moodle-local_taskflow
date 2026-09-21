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
 * Contains class mod_questionnaire\output\indexpage
 *
 * @package    local_taskflow
 * @copyright  2025 Wunderbyte Gmbh <info@wunderbyte.at>
 * @author     Magdalena Holczik
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 **/

namespace local_taskflow\output;

use context_system;
use local_taskflow\local\external_adapter\external_api_base;
use local_taskflow\local\requests;
use local_taskflow\plugininfo\taskflowadapter;
use local_wunderbyte_table\filters\types\datepicker;
use local_wunderbyte_table\filters\types\standardfilter;
use local_wunderbyte_table\wunderbyte_table;
use moodle_url;
use renderable;
use renderer_base;
use templatable;
use local_taskflow\taskflow_stringmanager;

/**
 * Display this element
 * @package local_taskflow
 *
 */
class requestsdashboard implements renderable, templatable {
    /**
     * data is the array used for output.
     *
     * @var array
     */
    public $data = [];

    /**
     * The requests table (lazy loaded, so its rows are only fetched via AJAX or printtable()).
     *
     * @var \local_taskflow\table\requests_table
     */
    public $table;

    /**
     * Constructor.
     * @param array $data
     */
    public function __construct(array $data) {
        global $DB, $USER;

        // Create the table.
        // The scope keeps tables apart when the same requests list is shown twice on one page
        // (e.g. supervisor and admin dashboard), see shortcodes::requests.
        $scope = !empty($data['scope']) ? '_' . preg_replace('/[^a-zA-Z0-9_]/', '', $data['scope']) : '';
        $table = new \local_taskflow\table\requests_table('local_taskflow_requests' . $scope . '_' . $USER->id);

        $columns = [
            'fullname' => taskflow_stringmanager::get_string('requestinguser'),
            'assignmentid' => taskflow_stringmanager::get_string('assignment'),
            'status' => get_string('status'),
            'act' => taskflow_stringmanager::get_string('actions'),
            'timecreated' => get_string('timecreated'),
            'comment' => taskflow_stringmanager::get_string('comment'),
        ];

        $table->define_headers(array_values($columns));
        $table->define_columns(array_keys($columns));
        $table->define_sortablecolumns(['timecreated']);

        $statusfilter = new standardfilter('treated', get_string('status'));
        $statusfilter->add_options([
                requests::TREATED_STATUS_UNTREATED => requests::resolve_treated(requests::TREATED_STATUS_UNTREATED),
                requests::TREATED_STATUS_CONFIRMED => requests::resolve_treated(requests::TREATED_STATUS_CONFIRMED),
                requests::TREATED_STATUS_DECLINED => requests::resolve_treated(requests::TREATED_STATUS_DECLINED),
        ]);
        $table->add_filter($statusfilter);

        $datepicker = new datepicker(
            'timecreated',
            get_string('timecreated'),
        );
            $datepicker->add_options(
                'in between',
                '<',
                get_string('apply_filter', 'local_wunderbyte_table'),
                'today 00:00',
                'today 00:00 1 year',
                ['within', 'before', 'after']
            );
        $table->add_filter($datepicker);

        $table->showfilterontop = 1;
        $table->filteronloadinactive = 1;

        [$fields, $from, $where, $params] = $this->get_sql_for_records($data);
        $table->set_sql($fields, $from, $where, $params);

        // Add default sorting.
        $table->sort_default_column = 'timecreated';
        $table->sort_default_order = SORT_DESC;
        if (!empty($data['bulkactions']) && has_capability('local/taskflow:treatrequests', context_system::instance())) {
            $table->addcheckboxes = true;
            $table->placebuttonandpageelementsontop = true;
            if (property_exists($table, 'actionbuttonslabel')) {
                $table->actionbuttonslabel = taskflow_stringmanager::get_string('bulk_label');
            }
            foreach (['confirmrequests' => 'btn-outline-success', 'declinerequests' => 'btn-outline-danger'] as $method => $class) {
                $table->actionbuttons[] = [
                    'label' => taskflow_stringmanager::get_string('bulk_' . $method),
                    'class' => 'btn btn-sm ' . $class,
                    'href' => '#',
                    'id' => -1,
                    'methodname' => $method,
                    'nomodal' => false,
                    'selectionmandatory' => true,
                    'data' => [
                        'id' => 'id',
                        'titlestring' => 'bulk_' . $method,
                        'bodystring' => 'bulk_' . $method . '_body',
                        'submitbuttonstring' => 'bulk_' . $method,
                        'component' => 'local_taskflow',
                        'labelcolumn' => 'fullname',
                    ],
                ];
            }
        }
        if (!empty($data['toolbartemplate'])) {
            $table->tabletemplate = 'local_taskflow/wbtable_toolbar';
        }
        $table->use_pages = true;
        $table->define_cache('local_taskflow', 'requestslist');
        // The sql is built for the current user (own team, or all requests), so only this user may load it.
        $table->declare_access_by_callback(
            [self::class, 'table_access_callback'],
            ['userid' => (int)$USER->id],
            context_system::instance(),
            'local/taskflow:viewrequests'
        );
        $perpage = $data['perpage'] ?? 10;
        // Lazy load: only the table definition is cached here, the rows are fetched via AJAX.
        [, , $html] = $table->lazyouthtml($perpage, true);
        $data['table'] = $html;
        $this->table = $table;

        $this->data = $data;
    }

    /**
     * Access check of the table, called by the table for the current user.
     * The sql of the table is built for the user who rendered it, so nobody else may load it.
     *
     * @param wunderbyte_table $table
     * @param array $args userid of the user the table was built for
     * @return bool
     */
    public static function table_access_callback(wunderbyte_table $table, array $args): bool {
        global $USER;

        $userid = (int)($args['userid'] ?? 0);
        return !empty($userid) && $userid == $USER->id;
    }

    /**
     * Returns the SQL to fetch the records for the table.
     *
     * @param array $data
     *
     * @return array
     *
     */
    public function get_sql_for_records($data): array {
        global $DB, $USER;

        $all = false;
        foreach ($data as $sub) {
            if (is_array($sub) && array_key_exists('all', $sub)) {
                $all = true;
                break;
            }
        }

        if (
            $all
            && has_capability('local/taskflow:viewallrequests', context_system::instance())
        ) {
            return ['r.*', self::wrap_with_row_data('{local_taskflow_requests}', $data), '1=1', []];
        } else {
            // Only fetch the records where current user is supervisor or deputy of user of request.
            $svfield = external_api_base::return_shortname_for_functionname(taskflowadapter::TRANSLATOR_USER_SUPERVISOR);
            $dpfield = external_api_base::return_shortname_for_functionname(taskflowadapter::TRANSLATOR_USER_DEPUTY);

            $dbfamily = $DB->get_dbfamily();

            if ($dbfamily === 'postgres') {
                $sql = "
                    SELECT r.*
                    FROM {local_taskflow_requests} r
                    WHERE EXISTS (
                        -- current user is supervisor
                        SELECT 1
                        FROM {user_info_data} uid
                        JOIN {user_info_field} uif ON uid.fieldid = uif.id
                        WHERE uid.userid = r.userid
                        AND uif.shortname = :supervisorfield
                        AND :currentuserid::text = ANY(string_to_array(uid.data, ','))
                        AND r.forhr = 0
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM {user_info_data} uid                       -- supervisor field of request user
                        JOIN {user_info_field} uif ON uid.fieldid = uif.id
                        JOIN {user_info_data} depuid
                            ON depuid.userid::text = ANY(string_to_array(uid.data, ','))   -- one depuid per supervisor
                        JOIN {user_info_field} depuif ON depuif.id = depuid.fieldid
                        WHERE uid.userid = r.userid
                            AND uif.shortname = :supervisorfield1
                            AND depuif.shortname = :deputyfield
                            AND :currentuserid_deputy::text = ANY(string_to_array(depuid.data, ','))
                            AND uid.data <> ''
                            AND depuid.data <> ''
                            AND r.forhr = 0
                    )
                ";
            } else {
                // MySQL / MariaDB.
                $sql = "
                    SELECT r.*
                    FROM {local_taskflow_requests} r
                    WHERE EXISTS (
                        -- current user is supervisor
                        SELECT 1
                        FROM {user_info_data} uid
                        JOIN {user_info_field} uif ON uid.fieldid = uif.id
                        WHERE uid.userid = r.userid
                        AND uif.shortname = :supervisorfield
                        AND FIND_IN_SET(:currentuserid, uid.data)
                        AND r.forhr = 0
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM {user_info_data} uid
                        JOIN {user_info_field} uif ON uid.fieldid = uif.id
                        JOIN {user_info_data} depuid
                            ON FIND_IN_SET(depuid.userid, uid.data)      -- match each supervisor in comma-separated list
                        JOIN {user_info_field} depuif ON depuif.id = depuid.fieldid
                        WHERE uid.userid = r.userid
                            AND uif.shortname = :supervisorfield1
                            AND depuif.shortname = :deputyfield
                            AND FIND_IN_SET(:currentuserid_deputy, depuid.data)
                            AND uid.data <> ''
                            AND depuid.data <> ''
                            AND r.forhr = 0
                    )
                    AND r.forhr = 0
                ";
            }

            $params = [
                'currentuserid' => $USER->id,
                'currentuserid_deputy' => $USER->id,
                'deputyfield' => $dpfield,
                'supervisorfield' => $svfield,
                'supervisorfield1' => $svfield,
            ];
            return ['r.*', self::wrap_with_row_data("($sql)", $data), '1=1', $params];
        }
    }

    /**
     * Wraps the requests source in a derived table that already carries the data the table
     * columns need per row (requesting user's name, rule json of the assignment), so
     * requests_table does not have to run one query per row for them.
     *
     * The scope is added as a constant column: wunderbyte_table derives the table id from the
     * sql, so two requests tables on one page (supervisor and admin dashboard) would otherwise
     * share one id and the lazy loading JS would only initialise the first of them.
     *
     * @param string $requestssource table name or parenthesised subquery returning request rows
     * @param array $data dashboard data, 'scope' is used when set
     * @return string FROM part, aliased "r", whose columns are unambiguous for filter and sort SQL
     */
    public static function wrap_with_row_data(string $requestssource, array $data = []): string {
        $scope = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($data['scope'] ?? ''));
        return "(
            SELECT r.*, u.firstname, u.lastname, tr.rulejson, '{$scope}' AS dashboardscope
            FROM {$requestssource} r
            LEFT JOIN {user} u ON u.id = r.userid
            LEFT JOIN {local_taskflow_assignment} ta ON ta.id = r.assignmentid
            LEFT JOIN {local_taskflow_rules} tr ON tr.id = ta.ruleid
        ) r";
    }

    /**
     * Prepare data for use in a template
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output) {
        return $this->data;
    }
}
