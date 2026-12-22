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

use context_system;
use core_user;
use html_writer;
use local_taskflow\local\assignment_status\assignment_status_facade;
use local_taskflow\local\assignments\assignments_facade;
use local_taskflow\local\external_adapter\external_api_base;
use local_taskflow\local\supervisor\supervisor;
use local_taskflow\output\last_seen;
use local_taskflow\plugininfo\taskflowadapter;
use local_wunderbyte_table\wunderbyte_table;
use local_wunderbyte_table\output\table;
use moodle_url;
use local_taskflow\taskflow_stringmanager;

/**
 * Assignments table
 *
 * @package     local_taskflow
 * @copyright   2025 Wunderbyte GmbH <info@wunderbyte.at>
 * @author      Georg Maißer
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class assignments_table extends wunderbyte_table {
    /**
     * Store the return URL to be used in col_actions
     * @var string
     */
    public $returnurl = '';

    /**
     * Set the return URL for this table
     * @param string $url The URL to return to
     */
    public function set_return_url(string $url): void {
        $this->returnurl = $url;
    }

    /**
     * Add column with actions.
     * @param mixed $values
     * @return string
     */
    public function col_actions($values) {
        global $OUTPUT, $PAGE;
        if ($this->is_downloading()) {
                return '';
        }
        $returnurl = $PAGE->url;
        $returnurlout = $returnurl->out(false);
        // Fallback if the returnurl is an AJAX URL, then we set it to the dashboard URL.
        if (strpos($returnurlout, '/lib/ajax/service.php') !== false) {
            $returnurlout = (new moodle_url('/local/taskflow/index.php'))->out(false);
        }

        $url = new moodle_url('/local/taskflow/assignment.php', [
            'id' => $values->id,
            'returnurl' => $returnurlout,
            'taskflow_multiblock' => 'taskflow_multiblock',
        ]);

        $html = html_writer::div(html_writer::link(
            $url->out(),
            '<i class="icon fa fa-info-circle"></i>'
        ));
        $data = [];
        $hascapability = has_capability('local/taskflow:editassignment', context_system::instance());
        if (
            $hascapability ||
            $this->current_user_is_supervisor($values)
        ) {
            $url = new moodle_url('/local/taskflow/editassignment.php', [
                'id' => $values->id,
                'returnurl' => $returnurlout,
                'taskflow_multiblock' => 'taskflow_multiblock',
            ]);

            $html .= html_writer::div(html_writer::link(
                $url,
                "<i class='icon fa fa-edit'></i>"
            ));
            table::transform_actionbuttons_array($data);
        }
        return
            $html .
            $OUTPUT->render_from_template('local_wunderbyte_table/component_actionbutton', ['showactionbuttons' => $data]);
    }

    /**
     * Whether the current user is the supervisor of the assignment's user.
     *
     * Uses the supervisorid column the assignments SQL already selects (the supervisor profile
     * field of the assignee), so no query per row is needed. Falls back to the adapter lookup
     * for row sets that do not carry the column.
     *
     * @param mixed $values
     * @return bool
     */
    protected function current_user_is_supervisor($values): bool {
        global $USER;
        if (property_exists($values, 'supervisorid')) {
            return !empty($values->supervisorid) && (int)$values->supervisorid === (int)$USER->id;
        }
        $supervisor = supervisor::get_supervisor_for_user($values->userid ?? 0);
        return (int)($supervisor->id ?? -1) === (int)$USER->id;
    }

    /**
     * Description.
     * @param mixed $values
     * @return string
     */
    public function col_targets($values) {
        $jsonobject = json_decode($values->targets) ?? [];
        $html = '';
        $stringmanager = get_string_manager();
        foreach ($jsonobject as $item) {
            if ($stringmanager->string_exists($item->targettype, 'local_taskflow')) {
                $type = taskflow_stringmanager::get_string($item->targettype);
            } else {
                $type = $item->targettype;
            }
            $completionstatus = taskflow_stringmanager::get_string('notcompleted');
            if (
                isset($item->completionstatus) &&
                $item->completionstatus == 1
            ) {
                $completionstatus = taskflow_stringmanager::get_string('completed');
            }
            $html .= "<b>$type:</b> $item->targetname ($completionstatus)</br>";
        }
        return html_writer::div($html);
    }
    /**
     * Shows the latest comment.
     *
     * @param mixed $values
     *
     * @return string
     *
     */
    public function col_comment($values) {
        if ($this->is_downloading()) {
                return '';
        }
        $jsonstring = !empty($values->data) ? $values->data : '[]';
        $jsonobject = json_decode($jsonstring) ?? [];
        if (!isset($jsonobject->data->comment)) {
            $comment = "-";
        } else {
            $comment = $jsonobject->data->comment;
        }
        $shortcomment = shorten_text($comment, 50);
        return html_writer::div($shortcomment, '', ['title' => $comment]);
    }
    /**
     * Timecreated.
     *
     * @param mixed $values
     *
     * @return string
     *
     */
    public function col_timecreated($values) {
        $readabletime = userdate($values->timecreated, '%d.%m.%Y %H:%M');
        return html_writer::div($readabletime);
    }
    /**
     * Timemodified.
     *
     * @param mixed $values
     *
     * @return string
     *
     */
    public function col_timemodified($values) {
        $readabletime = userdate($values->timemodified, '%d.%m.%Y %H:%M');
        return html_writer::div($readabletime);
    }

    /**
     * Status Label
     * @param mixed $values
     * @return string
     */
    public function col_statussortkey($values): string {
        $statuscounter = explode('_', $values->statussortkey);
        $columnvalue = assignment_status_facade::get_specific_names($statuscounter[0]);
        if (assignment_status_facade::get_status_identifier('prolonged') == $statuscounter[0]) {
            $columnvalue .= ' (' . $statuscounter[1] . ')';
        } else if (assignment_status_facade::get_status_identifier('overdue') == $statuscounter[0]) {
            $columnvalue .= ' (' . $statuscounter[1] . ')';
        }
        return $columnvalue;
    }

    /**
     * Return parsed comments for table.
     * @param string $lastinternalcomment
     * @return array
     */
    private function get_parsed_comments($lastinternalcomment): array {
        $parsed = [];
        $comments = explode('___', $lastinternalcomment);
        foreach ($comments as $comment) {
            [$userid, $sender, $timestamp, $message] = array_pad(explode('|', $comment, 4), 4, null);
            $userid = trim((string)$userid);
            $sender = trim((string)$sender);
            $message = trim((string)$message);
            $timestamp = trim((string)$timestamp);

            if ($message === '' || !is_numeric($timestamp)) {
                continue;
            }

            $parsed[] = [
                'timestamp' => (int)$timestamp,
                'date' => date('d.m.Y H:i:s', (int)$timestamp),
                'sender' => $sender,
                'senderid' => $userid,
                'message' => $message,
            ];
        }
        return $parsed;
    }

    /**
     * Build comments preview.
     * @param array $first
     * @return string
     */
    private function get_comments_preview($first): string {
        $maxpreviewlength = get_config('local_taskflow', 'internalcommunicationpreviewlength') ?? 100;
        $short = mb_strlen($first['message']) > $maxpreviewlength
            ? mb_substr($first['message'], 0, $maxpreviewlength) . '…'
            : $first['message'];

        $content = s(
            $first['date'] . ' - ' .
            $first['sender'] . ': ' .
            $short
        );
        return html_writer::span(
            $content,
            'last-comment-preview'
        );
    }

    /**
     * Build comments modal.
     * @param array $parsed
     * @param string $modalid
     * @return string
     */
    private function get_comment_modal($parsed, $modalid): string {
        if ($this->is_downloading()) {
            return '';
        }
        $modalbody = '';
        foreach ($parsed as $entry) {
            // Date in a fixed column, so wrapped lines of the message start after "date -".
            $date = html_writer::span(
                html_writer::tag('strong', s($entry['date'])) . ' -',
                'text-nowrap flex-shrink-0 me-1'
            );
            $content = html_writer::div(s($entry['sender'] . ': ' . $entry['message']), 'text-break');
            $modalbody .= html_writer::div($date . $content, 'd-flex mb-2');
        }
        $closex = html_writer::tag(
            'button',
            html_writer::span('&times;', '', ['aria-hidden' => 'true']),
            [
                'type' => 'button',
                'class' => 'close ms-auto ml-auto',
                'data-dismiss' => 'modal',
                'data-bs-dismiss' => 'modal',
                'aria-label' => 'close',
            ]
        );

        $closebtn = html_writer::tag(
            'button',
            taskflow_stringmanager::get_string('close'),
            [
                'type' => 'button',
                'class' => 'btn btn-primary',
                'data-dismiss' => 'modal',
                'data-bs-dismiss' => 'modal',
            ]
        );

        return html_writer::tag(
            'div',
            html_writer::tag(
                'div',
                html_writer::tag(
                    'div',
                    html_writer::tag(
                        'div',
                        html_writer::tag(
                            'h5',
                            taskflow_stringmanager::get_string('internalcommunication'),
                            ['class' => 'modal-title']
                        ) . $closex,
                        ['class' => 'modal-header d-flex align-items-center']
                    ) .
                    html_writer::tag(
                        'div',
                        $modalbody,
                        ['class' => 'modal-body', 'style' => 'max-height: 60vh; overflow-y: auto;']
                    ) .
                    html_writer::tag('div', $closebtn, ['class' => 'modal-footer']),
                    ['class' => 'modal-content']
                ),
                ['class' => 'modal-dialog modal-lg']
            ),
            [
                'class' => 'modal fade',
                'id' => $modalid,
                'tabindex' => '-1',
                'role' => 'dialog',
                'aria-hidden' => 'true',
            ]
        );
    }


    /**
     * Status Label
     * @param mixed $values
     * @return string
     */
    public function col_lastinternalcomment($values): string {
        global $USER, $DB;
        if (empty($values->lastinternalcommentblob)) {
            return taskflow_stringmanager::get_string('nocomments');
        }

        $parsed = $this->get_parsed_comments($values->lastinternalcommentblob);
        if (empty($parsed)) {
            return taskflow_stringmanager::get_string('nocomments');
        }

        $preview = $this->get_comments_preview($parsed[0]);

        if ($this->is_downloading()) {
            return strip_tags($preview);
        }

        static $modalcounter = 0;
        $modalid = 'lastcomment-modal-' . (int)$values->id . '-' . (++$modalcounter);

        $eye = html_writer::link(
            '#',
            html_writer::tag('i', '', ['class' => 'icon fa-solid fa-eye']),
            [
                'data-toggle' => 'modal',
                'data-bs-toggle' => 'modal',
                'data-target' => '#' . $modalid,
                'data-bs-target' => '#' . $modalid,
                'class' => 'ms-2 ml-2 text-decoration-none',
                'title' => taskflow_stringmanager::get_string('showchatmessages'),
                'aria-label' => taskflow_stringmanager::get_string('showchatmessages'),
            ]
        );

        $modal = $this->get_comment_modal($parsed, $modalid);

        $notificationicon = '';
        $hasunread = $DB->record_exists_sql(
            "
            SELECT 1
            FROM {local_taskflow_int_com} ic
            LEFT JOIN {local_taskflow_last_seen} ls
                ON ls.assignmentid = ic.assignmentid
                AND ls.userid = :assignmentuserid
            WHERE ic.assignmentid = :assignmentid
            AND ic.usermodified <> :userid
            AND (
                    ls.lastseen IS NULL
                OR ic.timecreated > ls.lastseen
            )
            ",
            [
                'userid'       => $USER->id,
                'assignmentuserid'       => $USER->id,
                'assignmentid' => $values->id,
            ]
        );
        if (
            $parsed[0]['senderid'] != (string)$USER->id &&
            $hasunread
        ) {
            $notificationicon = html_writer::tag('i', '', [
                'class' => 'icon fa fa-bell text-warning',
                'title' => taskflow_stringmanager::get_string('newinternalmessages'),
                'aria-label' => taskflow_stringmanager::get_string('newinternalmessages'),
                'data-toggle' => 'tooltip',
                'data-bs-toggle' => 'tooltip',
                'data-placement' => 'top',
                'data-bs-placement' => 'top',
            ]);
        }
        return $notificationicon . $preview . $eye . $modal;
    }

    /**
     * Rule Link
     * @param mixed $values
     * @return string
     */
    public function col_rulename($values): string {
        global $PAGE;
        $returnurl = $PAGE->url;
        $returnurlout = $returnurl->out(false);
        // Fallback if the returnurl is an AJAX URL, then we set it to the dashboard URL.
        if (strpos($returnurlout, '/lib/ajax/service.php') !== false) {
            $returnurlout = (new moodle_url('/local/taskflow/index.php'))->out(false);
        }
        $url = new moodle_url('/local/taskflow/assignment.php', [
            'id' => $values->id,
            'returnurl' => $returnurlout,
            'taskflow_multiblock' => 'taskflow_multiblock',
        ]);
        return html_writer::link($url, $values->rulename, ['class' => 'assignment-rulename']);
    }

    /**
     * All other columns are here.
     *
     * @param mixed $column
     * @param mixed $values
     *
     * @return string
     *
     */
    public function other_cols($column, $values): string {
        $supervisorfield = external_api_base::return_shortname_for_functionname(
            taskflowadapter::TRANSLATOR_USER_SUPERVISOR
        );

        try {
            switch ($column) {
                // Cast userid to name of user.
                case "custom_$supervisorfield":
                    $user = core_user::get_user($values->$column);
                    if ($user) {
                        return core_user::get_fullname($user) ?? '';
                    }
                    return '';
                default:
                    return $values->$column ?? '';
            }
        } catch (\Throwable $e) {
            // If there is an error, we return an empty string.
            return $values->$column ?? '';
        }
    }

    /**
     * Toggle active state of assignement to active - unactive.
     *
     * @param int $id
     * @param string $data
     *
     * @return array
     *
     */
    public function action_toggleassigmentactive(int $id, string $data) {
        if ($this->is_downloading()) {
            return [];
        }
        $state = assignments_facade::toggle_assignment_active($id);
        $dataobject = json_decode($data);
        $uncheckedmessage = taskflow_stringmanager::get_string('assignmentuncheckedmess', $dataobject);
        $checkedmessage = taskflow_stringmanager::get_string('assignmentcheckedmess', $dataobject);
        return [
           'success' => 1,
           'message' => $state > 0 ? $checkedmessage : $uncheckedmessage,
        ];
    }
    /**
     * Returns just the info button
     *
     * @param mixed $values
     *
     * @return string
     *
     */
    public function col_info($values) {
        global $OUTPUT, $USER, $PAGE;
        if ($this->is_downloading()) {
                return '';
        }
        $returnurl = $PAGE->url;
        $returnurlout = $returnurl->out(false);
        // Fallback if the returnurl is an AJAX URL, then we set it to the dashboard URL.
        if (strpos($returnurlout, '/lib/ajax/service.php') !== false) {
            $returnurlout = (new moodle_url('/local/taskflow/index.php'))->out(false);
        }
        $url = new moodle_url('/local/taskflow/assignment.php', [
            'id' => $values->id,
            'returnurl' => $returnurlout,
            'taskflow_multiblock' => 'taskflow_multiblock',
        ]);

        $html = html_writer::div(html_writer::link(
            $url->out(),
            '<i class="icon fa fa-info-circle"></i>'
        ));
        $data = [];
            table::transform_actionbuttons_array($data);
        return
            $html .
            $OUTPUT->render_from_template('local_wunderbyte_table/component_actionbutton', ['showactionbuttons' => $data]);
    }

    /**
     * Transforms unixtimestamp to readable date for duedate.
     *
     * @param mixed $values
     * @return string
     */
    public function col_duedate($values) {
        $readabletime = userdate($values->duedate, '%d.%m.%Y %H:%M');
        return html_writer::div($readabletime);
    }
}
