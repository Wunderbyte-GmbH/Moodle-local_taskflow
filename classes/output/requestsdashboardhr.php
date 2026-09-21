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
class requestsdashboardhr implements renderable, templatable {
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
        $table = new \local_taskflow\table\requests_table('local_taskflow_requests_hr' . $scope . '_' . $USER->id);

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

        $table->define_cache('local_taskflow', 'requestslist');
        // HR requests of all users: only the HR user the table was built for may load it.
        $table->declare_access_by_callback(
            [self::class, 'table_access_callback'],
            ['userid' => (int)$USER->id],
            context_system::instance(),
            'local/taskflow:viewrequests'
        );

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
        $perpage = $data['perpage'] ?? 10;
        // Lazy load: only the table definition is cached here, the rows are fetched via AJAX.
        [, , $html] = $table->lazyouthtml($perpage, true);
        $data['table'] = $html;
        $this->table = $table;

        $this->data = $data;
    }

    /**
     * Access check of the table, called by the table for the current user.
     * Only the user the table was built for, and only while this user is still an HR user
     * (same rule as the requests shortcode, which renders this table for HR users).
     *
     * @param wunderbyte_table $table
     * @param array $args userid of the user the table was built for
     * @return bool
     */
    public static function table_access_callback(wunderbyte_table $table, array $args): bool {
        global $USER;

        $userid = (int)($args['userid'] ?? 0);
        if (empty($userid) || $userid != $USER->id) {
            return false;
        }
        $hrusersstring = (string)get_config('bookingextension_confirmation_supervisor', 'confirmation_supervisor_hrusers');
        $hrusers = array_filter(array_map('trim', explode(',', $hrusersstring)));
        return in_array((string)$USER->id, $hrusers, true);
    }

    /**
     * Returns the SQL to fetch the records for the table.
     *
     * @param array $data
     *
     * @return string
     *
     */
    public function get_sql_for_records($data): array {
        global $USER;

        $all = false;
        foreach ($data as $sub) {
            if (is_array($sub) && array_key_exists('all', $sub)) {
                $all = true;
                break;
            }
        }

        $from = requestsdashboard::wrap_with_row_data('{local_taskflow_requests}', $data);
        if ($all && has_capability('local/taskflow:viewallrequests', context_system::instance())) {
            return ['r.*', $from, '1=1', []];
        } else {
            $fields = 'r.*';
            $where = 'forhr = :forhr';
            $params = ['forhr' => 1];
            return [$fields, $from, $where, $params];
        }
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
