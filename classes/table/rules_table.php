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
 * Rules table.
 *
 * @package     local_taskflow
 * @copyright   2025 Wunderbyte GmbH <info@wunderbyte.at>
 * @author      Georg Maißer
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_taskflow\table;

use html_writer;
use local_taskflow\task\removed_rule;
use local_wunderbyte_table\output\table;
use local_wunderbyte_table\wunderbyte_table;
use core\task\manager;
use moodle_url;
use local_taskflow\taskflow_stringmanager;

/**
 * Rules table
 *
 * @package     local_taskflow
 * @copyright   2025 Wunderbyte GmbH <info@wunderbyte.at>
 * @author      Georg Maißer
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rules_table extends wunderbyte_table {
    /**
     * Add column with actions.
     * @param mixed $values
     * @return string
     */
    public function col_actions($values) {
        global $OUTPUT, $PAGE;

        $returnurl = $PAGE->url;
        $returnurlout = $returnurl->out(false);
        // Fallback if the returnurl is an AJAX URL, then we set it to the dashboard URL.
        if (
            !empty(strpos($returnurlout, '/lib/ajax/service.php'))
        ) {
            $returnurlout = (new moodle_url('/index.php/my'))->out(false);
        }

        $url = new moodle_url('/local/taskflow/editrule.php', [
            'id' => $values->id,
            'returnurl' => $returnurlout,
        ]);

        $editlink = html_writer::link(
            $url->out(),
            "<i class='icon fa fa-edit'></i>",
            [
                'title' => get_string('edit'),
                'aria-label' => get_string('edit'),
            ]
        );
        $data[] = [
            'label' => '',
            'href' => '#',
            'iclass' => 'fa fa-trash',
            'arialabel' => 'trash',
            'title' => taskflow_stringmanager::get_string('deleterule'),
            'id' => $values->id . '-'  . $this->uniqueid,
            'name' => $this->uniqueid . '-' . $values->id,
            'methodname' => 'deleterule',
            'nomodal' => false,
            'selectionmandatory' => true,
            'data' => [
                'id' => "$values->id",
                'titlestring' => 'deletedatatitle',
                'ruleid' => $values->id,
                'bodystring' => 'deletedatabody',
                'submitbuttonstring' => 'deletedatasubmit',
                'component' => 'local_taskflow',
                'labelcolumn' => 'rulename',
            ],
        ];
        table::transform_actionbuttons_array($data);
        // Edit and delete side by side.
        return html_writer::div(
            $editlink .
            $OUTPUT->render_from_template('local_wunderbyte_table/component_actionbutton', ['showactionbuttons' => $data]),
            'd-flex align-items-center'
        );
    }

    /**
     * Description.
     * @param string $valueid
     * @return bool
     */
    private function get_activation_status($valueid) {
        global $DB;
        $rulestatus = $DB->get_field(
            'local_taskflow_rules',
            'isactive',
            [
                'id' => $valueid,
            ]
        );
        return $rulestatus == '1' ? true : false;
    }

    /**
     * Description.
     * @param mixed $values
     * @return string
     */
    public function col_description($values) {
        $jsonobject = json_decode($values->rulejson);
        return html_writer::div($jsonobject->rulejson->rule->description);
    }

    /**
     * Is active.
     * @param mixed $values
     * @return string
     */
    public function col_isactive($values) {
        return html_writer::div($values->isactive ? get_string('yes') : get_string('no'));
    }

    /**
     * Description.
     * @param int $id
     * @param string $data
     * @return array
     */
    public function action_deleterule(int $id, string $data) {
        $data = json_decode($data);
        $task = new removed_rule();
        $task->set_custom_data([
            'id' => $data->ruleid,
        ]);
        manager::queue_adhoc_task($task);
        $feedback = taskflow_stringmanager::get_string('ruledeletedsuccessfully');
        return [
           'success' => 1,
           'message' => $feedback,
        ];
    }
}
