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
 * Unit class to manage users.
 *
 * @package local_taskflow
 * @author Georg Maißer
 * @copyright 2025 Wunderbyte GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_taskflow\local\assignment_process;

use local_taskflow\local\assignment_process\assignments\assignments_controller;
use local_taskflow\local\assignment_process\filters\filters_controller;
use local_taskflow\local\rules\personal_rule_assignment_service;
use local_taskflow\local\rules\rules;
use local_taskflow\local\rules\unit_rules;
use local_taskflow\local\unassignment_process\unassignments\unassignment_controller;
use local_taskflow\local\units\unit_hierarchy;

/**
 * Class user_updated event handler.
 *
 * @author Georg Maißer
 * @copyright 2025 Wunderbyte GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class assignment_preprocessor {
    /** @var array Stores the external user data. */
    protected array $data;
    /** @var array Stores the external user data. */
    protected array $allaffectedusers;
    /** @var array Stores the external user data. */
    protected array $allaffectedrules;
    /** @var array Stores the external user data. */
    protected array $allaffectedunits;

    /**
     * Private constructor to prevent direct instantiation.
     * @param array $data
     */
    public function __construct(
        array $data
    ) {
        $this->data = $data;
        $this->allaffectedusers = [];
        $this->allaffectedrules = [];
        $this->allaffectedunits = [];
    }

    /**
     * React on the triggered event.
     * @return void
     */
    public function set_affected_users(): void {
        $datajson = json_decode($this->data['rulejson']);
        $inheritance = isset($datajson->rulejson->rule->inheritance) ? $datajson->rulejson->rule->inheritance : false;
        if ($inheritance) {
            $this->set_all_inheritance_affected_users();
        } else {
            $this->set_all_affected_users();
        }
        $this->add_personally_assigned_users();
        return;
    }

    /**
     * Adds the users the rule was assigned to individually (person page) to the affected users.
     * @return void
     */
    private function add_personally_assigned_users(): void {
        if (empty($this->data['id'])) {
            return;
        }
        $personal = personal_rule_assignment_service::get_user_ids_for_rule((int)$this->data['id']);
        if (empty($personal)) {
            return;
        }
        $this->allaffectedusers = array_values(array_unique(array_merge(
            array_map('intval', $this->allaffectedusers),
            $personal
        )));
    }

    /**
     * The users selected so far.
     * @return array
     */
    public function get_affected_users(): array {
        return $this->allaffectedusers;
    }

    /**
     * React on the triggered event.
     * @return void
     */
    public function set_all_affected_users(): void {
        if (!empty($this->data['unitid'])) {
            $this->allaffectedusers = $this->get_unit_users();
            return;
        }
        // A rule without unit and without user is a curriculum that is only assigned individually.
        $this->allaffectedusers = !empty($this->data['userid']) ? [$this->data['userid']] : [];
        return;
    }


    /**
     * React on the triggered event.
     * @return void
     */
    public function set_all_inheritance_affected_users(): void {
        $tree = new unit_hierarchy();
        $unitids = array_merge($tree->get_all_childerns($this->data['unitid']), [$this->data['unitid']]);
        $this->allaffectedusers = $this->get_units_users($unitids);
        return;
    }

    /**
     * React on the triggered event.
     * @return void
     */
    public function set_all_inheritance_unit_rules(): void {
        global $DB;
        $tree = new unit_hierarchy();
        $currentunitid = $this->data['other']['unitid'];
        unit_rules::reset_instances();
        $tmprules = unit_rules::instance($currentunitid);
        if (!empty($tmprules)) {
            $this->allaffectedrules = $tmprules;
        }

        $parentunitids = array_reverse($tree->get_all_parents($currentunitid));
        $childunitids = $tree->get_all_childerns($currentunitid);
        $userunits = $this->get_all_units_of_user($this->allaffectedusers ?? 0);
        if (count(array_intersect($childunitids, $userunits))) {
            return;
        }

        foreach ($parentunitids as $unit) {
            $tmprules = unit_rules::instance($unit);
            if (
                in_array($unit, $userunits) ||
                $this->is_reachable($tree, $userunits, $unit, $currentunitid)
            ) {
                return;
            }
            if (
                !empty($tmprules)
            ) {
                foreach ($tmprules as $tmprule) {
                    $rulesjson = json_decode($tmprule->get_rulesjson());
                    if (
                        $tmprule->get_isactive() == '1' &&
                        isset($rulesjson->rulejson->rule->recursive) &&
                        $rulesjson->rulejson->rule->recursive == '1'
                    ) {
                        $this->allaffectedrules[] = $tmprule;
                    }
                }
            }
        }
        return;
    }

    /**
     * React on the triggered event.
     * @param unit_hierarchy $tree
     * @param array $userunits
     * @param string $parentunit
     * @param string $affectedunit
     * @return bool
     */
    public function is_reachable($tree, $userunits, $parentunit, $affectedunit): bool {
        $hierarchy = $tree->get();
        foreach ($hierarchy as $unitid => $branch) {
            $unitarray = explode('/', $branch['pathtoou']);
            if (
                in_array($unitid, $userunits) &&
                in_array($parentunit, $unitarray) &&
                $unitid != $affectedunit
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * React on the triggered event.
     * @return void
     */
    public function set_all_user_affected_rules(): void {
        $rules = [];
        $units = $this->get_all_units_of_user($this->data['relateduserid']);
        foreach ($units as $unit) {
            $rules[] = unit_rules::instance($unit);
        }
        $personalrules = $this->get_all_personal_rules($this->data['relateduserid']);
        foreach ($personalrules as $ruleid) {
            $rules[] = rules::instance($ruleid);
        }
        $this->allaffectedrules = $rules;
        return;
    }

    /**
     * React on the triggered event.
     * @return void
     */
    public function set_all_user_affected_units(): void {
        $rules = [];
        $this->allaffectedunits = $this->get_all_units_of_user($this->data['relateduserid']);
        return;
    }

    /**
     * React on the triggered event.
     * @return void
     */
    public function set_all_affected_rules(): void {
        $rules = [];
        foreach ($this->data['unitid'] as $unit) {
            $tmprule = unit_rules::instance($unit);
            if (!empty($tmprule)) {
                $rules[] = $tmprule;
            }
        }
        $this->allaffectedrules = $rules;
        return;
    }

    /**
     * React on the triggered event.
     * @param array $userids
     * @return array
     */
    private function get_all_units_of_user($userids): array {
        global $DB;

        if (empty($userids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'userid');

        // A membership without a unit (unitid 0) is no unit: rules with unitid 0 are
        // curricula, which only reach users assigned individually.
        $unitids = $DB->get_fieldset_select(
            'local_taskflow_unit_members',
            'unitid',
            "userid $insql AND unitid <> 0",
            $params
        );
        return array_values(array_unique($unitids));
    }

    /**
     * React on the triggered event.
     * @param array $userids
     * @return array
     */
    private function get_all_personal_rules($userids): array {
        global $DB;

        if (empty($userids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'userid');

        $ruleids = $DB->get_fieldset_select(
            'local_taskflow_rules',
            'id',
            "userid $insql",
            $params
        );
        [$insql2, $params2] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'ruleuserid');
        $personalruleids = $DB->get_fieldset_select(
            'local_taskflow_rule_users',
            'ruleid',
            "userid $insql2",
            $params2
        );
        return array_values(array_unique(array_merge($ruleids, $personalruleids)));
    }

    /**
     * React on the triggered event.
     * @return void
     */
    public function set_this_rules(): void {
        $this->allaffectedrules = [[rules::instance($this->data['id'])]];
        return;
    }

    /**
     * React on the triggered event.
     * @param string $unit
     * @return void
     */
    public function set_this_unit($unit): void {
        $this->allaffectedunits = [$unit];
        return;
    }

    /**
     * React on the triggered event.
     * @param string $userid
     * @return void
     */
    public function set_this_user($userid): void {
        $this->allaffectedusers = [$userid];
        return;
    }

    /**
     * React on the triggered event.
     * @return array
     */
    private function get_unit_users(): array {
        global $DB;
        $unitids = $this->data['unitid'];
        [$insql, $inparams] = $DB->get_in_or_equal($unitids, SQL_PARAMS_NAMED);
        $params = $inparams + ['active' => 1];

        $longleavefieldid = $DB->get_field('user_info_field', 'id', ['shortname' => 'longleave']);
        if (!$longleavefieldid) {
            $sql = "SELECT DISTINCT um.userid
                FROM {local_taskflow_unit_members} um
                JOIN {user} u ON u.id = um.userid
                WHERE um.unitid $insql
                AND um.active = :active
                AND u.suspended = 0";
            $userrecords = $DB->get_records_sql($sql, $params);
            return array_keys($userrecords);
        }

        $sql = "SELECT DISTINCT um.userid
            FROM {local_taskflow_unit_members} um
            JOIN {user} u ON u.id = um.userid
            LEFT JOIN {user_info_data} uid
                    ON uid.userid = um.userid
                AND uid.fieldid = :longleavefieldid
            WHERE um.unitid $insql
            AND um.active = :active
            AND u.suspended = 0
            AND (uid.data IS NULL OR uid.data = '' OR uid.data = '0')";

        $params = $params + ['longleavefieldid' => $longleavefieldid];
        $userrecords = $DB->get_records_sql($sql, $params);

        return array_keys($userrecords);
    }

    /**
     * React on the triggered event.
     * @param array $unitids
     * @return array
     */
    private function get_units_users($unitids): array {
        global $DB;
        [$insql, $inparams] = $DB->get_in_or_equal($unitids, SQL_PARAMS_NAMED);
        $params = $inparams + ['active' => 1];

        $longleavefieldid = $DB->get_field('user_info_field', 'id', ['shortname' => 'longleave']);
        if (!$longleavefieldid) {
            $sql = "SELECT DISTINCT um.userid
                FROM {local_taskflow_unit_members} um
                JOIN {user} u ON u.id = um.userid
                WHERE um.unitid $insql
                AND um.active = :active
                AND u.suspended = 0";
            return $DB->get_fieldset_sql($sql, $params);
        }
        $sql = "SELECT DISTINCT um.userid
            FROM {local_taskflow_unit_members} um
            JOIN {user} u ON u.id = um.userid
            LEFT JOIN {user_info_data} uid
                        ON uid.userid = um.userid
                    AND uid.fieldid = :longleavefieldid
                WHERE um.unitid $insql
                AND um.active = :active
                AND u.suspended = 0
                AND (uid.data IS NULL OR uid.data = '' OR uid.data = '0')";

        $params = $params + ['longleavefieldid' => $longleavefieldid];
        return $DB->get_fieldset_sql($sql, $params);
    }

    /**
     * React on the triggered event.
     * @return void
     */
    public function process_assignemnts(): void {
        $assignment = new assignments_controller();
        $filter = new filters_controller();

        $controller = new assignment_controller(
            $this->allaffectedusers,
            $this->allaffectedrules,
            $filter,
            $assignment
        );
        $controller->process_assignments($this->data['changemanagement'] ?? []);
    }

    /**
     * React on the triggered event.
     * @return void
     */
    public function process_unassignemnts(): void {
        $controller = new unassignment_controller(
            $this->allaffectedunits,
            $this->allaffectedrules,
            $this->allaffectedusers
        );
        $controller->process_unassignments();
    }

    /**
     * React on the triggered event.
     * @param array $data
     * @return void
     */
    public function process_ruledeletion($data): void {
        $controller = new unassignment_controller(
            $this->allaffectedunits,
            [],
            $this->allaffectedusers
        );
        $controller->process_ruledeletion($data['id']);
    }
}
