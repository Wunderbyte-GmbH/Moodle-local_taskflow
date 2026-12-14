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

namespace local_taskflow\local\wizard\taskflow\skills;

use local_taskflow\local\assignment_status\assignment_status_facade;
use local_taskflow\local\assignments\assignment_query_builder;
use local_taskflow\local\wizard\engine\observation_time;
use local_taskflow\local\wizard\engine\skill_risk_class;
use local_taskflow\local\wizard\taskflow\preview\taskflow_preview_renderer_factory;
use local_taskflow\local\wizard\taskflow\taskflow_input_normalizer;
use local_taskflow\local\wizard\taskflow\taskflow_permission_resolver;
use local_taskflow\local\wizard\taskflow\taskflow_result_link_builder;
use local_taskflow\local\wizard\taskflow\taskflow_skill_base;
use local_taskflow\local\wizard\taskflow\taskflow_unit_resolver;

/**
 * Read-only skill local_taskflow.search_assignments (implementation plan §2 #5).
 *
 * Lists assignments visible to the acting user. The visibility scope is derived from
 * taskflow_permission_resolver (admin: everything; supervisor/deputy: subordinates plus
 * self; everybody else: own assignments only) and never from a native capability, so
 * supervisors are not locked out by the engine's hard capability check. Status filters
 * accept status ids or status names and are resolved against assignment_status_facade
 * (engine state); numeric status ids are never hard-coded.
 *
 * @package    local_taskflow
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class search_assignments_skill extends taskflow_skill_base {
    /** Skill name. */
    public const TASK_NAME = 'local_taskflow.search_assignments';

    /** Default number of rows. */
    public const DEFAULT_LIMIT = 25;

    /** Upper bound of rows. */
    public const MAX_LIMIT = 100;

    /** Issue code: a status value could not be resolved. */
    public const ISSUE_STATUS_UNKNOWN = 'TASKFLOW_STATUS_UNKNOWN';

    /** Issue code: a date value could not be parsed. */
    public const ISSUE_DATE_INVALID = 'TASKFLOW_DATE_INVALID';

    /** Issue code: the organisational unit does not exist. */
    public const ISSUE_UNIT_NOT_FOUND = 'TASKFLOW_UNIT_NOT_FOUND';

    /** Issue code: several organisational units match the query. */
    public const ISSUE_UNIT_AMBIGUOUS = 'TASKFLOW_UNIT_AMBIGUOUS';

    /** @var taskflow_unit_resolver|null */
    private ?taskflow_unit_resolver $unitresolver = null;

    /**
     * Constructor.
     */
    public function __construct() {
        parent::__construct(true, skill_risk_class::R0);
    }

    /**
     * Skill name.
     *
     * @return string
     */
    public function get_name(): string {
        return self::TASK_NAME;
    }

    /**
     * Input schema.
     *
     * @return array
     */
    protected function define_schema(): array {
        return [
            'version' => 1,
            // The selector sees only the first 240 characters (sentence-aware): what it answers, for which
            // objects and what it is NOT come first (#471).
            'description' => 'Search and list taskflow assignments: who is overdue or due soon, filtered by person, unit '
                . '(unitquery "Team Nord"), rule, status, duebefore/dueafter, overdueonly. Scope: admin sees all, '
                . 'supervisor/deputy their subordinates and own, everybody else own only. Unit membership includes sub-units; a '
                . 'person or unit filter that matches nothing is rejected, never widened to all assignments. Deadline questions '
                . 'belong here.',
            'is' => 'Lists of assignments and due dates.',
            'not' => 'A team overview per subordinate (supervisor_overview); the unit list (list_units); WHY one person lacks '
                . 'an assignment (diagnose_user_assignments).',
            'readonly' => $this->is_read_only(),
            'example_utterances' => [
                'Which assignments does Anna Muster have?',
                'Show all overdue assignments of my team',
                'Who in unit 7 is overdue?',
                'Who in Team Nord is past their deadline?',
                'Which assignments in the Facility unit are due within the next 14 days?',
                'List assignments of rule 17 that are due before 30 September',
                'What do I still have to complete?',
                'Assignments in unit 3 with status paused',
            ],
            'properties' => [
                'userid' => [
                    'type' => 'integer',
                    'description' => 'Restrict to assignments of this user id.',
                    'required' => false,
                ],
                'userquery' => [
                    'type' => 'string',
                    'description' => 'Restrict to assignments of the user matching this id, e-mail, username or name.',
                    'required' => false,
                ],
                'unitid' => [
                    'type' => 'integer',
                    'description' => 'Restrict to assignments of the members of this organisational unit id, '
                        . 'sub-units included (membership, not the unit a rule is attached to).',
                    'required' => false,
                ],
                'unitquery' => [
                    'type' => 'string',
                    'description' => 'Leave out for the acting user\'s own people ("my people", "my '
                        . 'team"): the scope already covers '
                        . 'them. Otherwise a unit or team name; never a userquery.',
                    'required' => false,
                ],
                'ruleunitid' => [
                    'type' => 'integer',
                    'description' => 'Restrict to assignments created by rules attached to this unit id (the '
                        . 'unit of the rule, regardless of where the person is a member).',
                    'required' => false,
                ],
                'ruleid' => [
                    'type' => 'integer',
                    'description' => 'Restrict to assignments created by this rule id.',
                    'required' => false,
                ],
                'rulequery' => [
                    'type' => 'string',
                    'description' => 'Restrict to assignments created by the rule or training of this name, when no '
                        . 'id is known.',
                    'required' => false,
                ],
                'status' => [
                    'type' => 'array',
                    'description' => 'Status ids or names (assigned, overdue, completed, paused, prolonged). Unknown values are '
                        . 'answered with the valid names.',
                    'required' => false,
                ],
                // Praxissuite T1 (thread 18243): "who has not finished" arrived as status [assigned, overdue] and the
                // people who are enrolled or partly done never came back. Open work is every active state but
                // completed; the code knows the states, the model does not have to list them.
                'notcompleted' => [
                    'type' => 'boolean',
                    'description' => 'Only open work: every assignment not completed yet, in whatever state (assigned, '
                        . 'enrolled, partly done, overdue). Takes the place of a status list.',
                    'required' => false,
                ],
                // Wave 32 (TSA-4, run L40 call 76807): "due in the next 14 days" arrived as duebefore alone, the
                // overdue backlog (4034 rows) filled the page and the answer said nothing was due.
                'duebefore' => [
                    'type' => 'string',
                    'description' => 'Only assignments due before this date (ISO 8601 or Unix timestamp). Without '
                        . 'dueafter overdue ones are included.',
                    'required' => false,
                ],
                'dueafter' => [
                    'type' => 'string',
                    'description' => 'Only assignments due after this date (ISO 8601 or Unix timestamp). For "due '
                        . 'in the next N days" set it to now, duebefore to now + N days.',
                    'required' => false,
                ],
                'activeonly' => [
                    'type' => 'boolean',
                    'description' => 'Only active assignments (default true; false when a status '
                        . 'filter is given, as paused ones are '
                        . 'inactive).',
                    'required' => false,
                ],
                'overdueonly' => [
                    'type' => 'boolean',
                    'description' => 'Only overdue assignments: status overdue, or an active status with a due date '
                        . 'in the past.',
                    'required' => false,
                ],
                'self' => [
                    'type' => 'boolean',
                    'description' => 'Only the acting user\'s own assignments ("my", "I"). Set true instead of '
                        . 'guessing a userquery for the person who is asking.',
                    'required' => false,
                ],
                'limit' => [
                    'type' => 'integer',
                    'description' => 'Maximum number of rows (default ' . self::DEFAULT_LIMIT . ', max '
                        . self::MAX_LIMIT . ').',
                    'required' => false,
                ],
            ],
        ];
    }

    /**
     * Prompt metadata.
     *
     * @return array<string,mixed>
     */
    protected function prompt_meta(): array {
        return [
            'intent' => 'List or count taskflow assignments of one person, a team, a unit or a rule, '
                . 'including who is overdue or due before/after a date.',
            'when' => 'The user wants assignments listed or counted: who is overdue or due by a date, for a person, team,'
                . ' unit or rule.',
            // Every filter is optional: a sentence here would render as one required token on the
            // constructor card and make the model ask for it (#468).
            'input_fields_for_prompt' => [],
            'anchor_fields' => ['userquery', 'userid', 'unitquery', 'ruleid'],
        ];
    }

    /**
     * Construction hints: the constructor never sees the property schema, only these lines, so
     * the valid status values travel here (data-derived from the status engine, #468) — the model
     * must never guess "pending" or "pause".
     *
     * @param int $contextid
     * @param int $userid
     * @return array{guidance:string[]}
     */
    public function get_dynamic_construction_hints(int $contextid, int $userid): array {
        $values = [];
        foreach (assignment_status_facade::get_all() as $statusid => $info) {
            $values[] = '"' . (string)($info['label'] ?? $statusid) . '" (id ' . (int)$statusid . ')';
        }
        return [
            'guidance' => [
                '- status accepts ONLY these values (label or id): ' . implode(', ', $values)
                    . '. Open, pending or not finished work is not a status: set notcompleted=true and leave status '
                    . 'out; overdueonly for overdue ones, duebefore/dueafter for a time window.',
                '- A rule or training named by its title goes into rulequery; ruleid takes a number only.',
                '- For the asking person\'s own assignments set self=true; never invent a userquery for them.',
            ],
        ];
    }

    /**
     * Example input for the planner contract.
     *
     * @return array
     */
    public function get_example_input(): array {
        return ['userquery' => 'anna.muster@example.org', 'overdueonly' => true, 'limit' => 25];
    }

    /**
     * Preflight: resolve the target user, the scope and the filter values.
     *
     * @param array $input
     * @param int $contextid
     * @param int $userid
     * @return array{status:string,prepared_input:array,issues:array}
     */
    protected function run_preflight(array $input, int $contextid, int $userid): array {
        $resolved = $this->resolve_filters($input, $userid);
        if (!empty($resolved['issues'])) {
            return $this->invalid($resolved['issues']);
        }
        return $this->pass($resolved['prepared']);
    }

    /**
     * Resolve every filter of the raw input against engine/DB state (shared by preflight and execute).
     *
     * A person filter that resolves nobody is a hard stop (not found / ambiguous) and never
     * widens the search to the acting user's scope; unknown status values and unparsable
     * dates are rejected as well. Already prepared input (ids, timestamps) passes unchanged.
     *
     * @param array $input Raw or prepared input.
     * @param int $userid Acting user.
     * @return array{prepared:array,issues:array}
     */
    private function resolve_filters(array $input, int $userid): array {
        $input = $this->canonical_input($input);
        $lang = $this->get_output_language($input);
        $issues = [];
        $prepared = $input;

        // Target user (optional): unresolvable ⇒ hard stop, never "all visible".
        $targetuserid = 0;
        $hasuserfilter = !empty(taskflow_input_normalizer::to_int($input['userid'] ?? null))
            || trim((string)($input['userquery'] ?? '')) !== '';
        // The flag self = the acting user; wins over any user filter (a guessed userquery for "me" is ignored, #468).
        unset($prepared['self']);
        if (taskflow_input_normalizer::to_bool($input['self'] ?? null) ?? false) {
            $targetuserid = $userid;
            $prepared['userid'] = $userid;
            unset($prepared['userquery']);
        } else if ($hasuserfilter) {
            $targetuserid = $this->resolve_userid($input, $userid);
            if ($targetuserid <= 0) {
                return ['prepared' => [], 'issues' => [$this->user_lookup_issue($input, $lang)]];
            }
            $prepared['userid'] = $targetuserid;
            unset($prepared['userquery']);
        }

        // Scope (admin > supervisor > self) — never a native capability.
        $visible = $this->permissions()->visible_userids($userid);
        if ($visible !== null && $targetuserid > 0 && !in_array($targetuserid, $visible, true)) {
            return ['prepared' => [], 'issues' => [$this->scope_denied_issue($lang, ['field' => 'userid'])]];
        }

        // Unit filter: name or id ⇒ member user ids (sub-units included); unknown/ambiguous ⇒ hard stop.
        $unitquery = trim((string)($input['unitquery'] ?? ''));
        $unitid = taskflow_input_normalizer::to_int($input['unitid'] ?? null) ?? 0;
        if ($unitid <= 0 && $unitquery !== '') {
            $candidates = $this->units()->candidates($unitquery);
            if (count($candidates) !== 1) {
                $issue = $this->not_found_issue(
                    empty($candidates) ? self::ISSUE_UNIT_NOT_FOUND : self::ISSUE_UNIT_AMBIGUOUS,
                    empty($candidates)
                        ? $this->localized_string('agent_unit_notfound', $unitquery, $lang)
                        : $this->localized_string('agent_unit_ambiguous', (object)[
                            'query' => $unitquery,
                            'candidates' => implode(', ', array_map(
                                static fn(int $id, string $name): string =>
                                    taskflow_unit_resolver::own_name($name) . ' (#' . $id . ')',
                                array_keys($candidates),
                                array_values($candidates)
                            )),
                        ], $lang),
                    ['field' => 'unitquery']
                );
                // Choices, not an error (wave 30): a name that matches nothing offers the units that exist.
                $offered = !empty($candidates)
                    ? $candidates
                    : array_slice($this->units()->all_units(), 0, self::MAX_CHOICES, true);
                if (!empty($offered)) {
                    $issue['candidates'] = array_map(
                        static fn(int $id, string $name): array => ['id' => $id, 'unitid' => $id, 'name' => $name],
                        array_keys($offered),
                        array_values($offered)
                    );
                }
                return ['prepared' => [], 'issues' => [$issue]];
            }
            $unitid = (int)array_key_first($candidates);
        }
        if ($unitid > 0) {
            if (!$this->units()->exists($unitid)) {
                return ['prepared' => [], 'issues' => [$this->not_found_issue(
                    self::ISSUE_UNIT_NOT_FOUND,
                    $this->localized_string('agent_unit_notfound', (string)$unitid, $lang),
                    ['field' => 'unitid']
                )]];
            }
            $prepared['unitid'] = $unitid;
            $prepared['unitmemberids'] = $this->units()->member_userids($unitid, true);
        } else {
            unset($prepared['unitid'], $prepared['unitmemberids']);
        }
        unset($prepared['unitquery']);
        $ruleunitid = taskflow_input_normalizer::to_int($input['ruleunitid'] ?? null) ?? 0;
        if ($ruleunitid > 0) {
            $prepared['ruleunitid'] = $ruleunitid;
        } else {
            unset($prepared['ruleunitid']);
        }

        // The rule by its name: a name that resolves no single rule is a hard stop that offers the rules, never a
        // search over every rule.
        $rulequery = trim((string)($input['rulequery'] ?? ''));
        if ($rulequery !== '' && (taskflow_input_normalizer::to_int($input['ruleid'] ?? null) ?? 0) <= 0) {
            $ruleid = $this->resolve_ruleid($input);
            if ($ruleid <= 0) {
                return ['prepared' => [], 'issues' => [$this->rule_lookup_issue($input, $lang)]];
            }
            $prepared['ruleid'] = $ruleid;
        }
        unset($prepared['rulequery']);

        // Open work: every state an active assignment can be in except completed. It takes the place of a status
        // list, also of one written beside it (Praxissuite T1, thread 18243: [assigned, overdue] left out the people
        // who are enrolled or partly done).
        $notcompleted = taskflow_input_normalizer::to_bool($input['notcompleted'] ?? null) ?? false;
        if ($notcompleted) {
            $prepared['notcompleted'] = true;
        } else {
            unset($prepared['notcompleted']);
        }

        // Status filter: ids or names, resolved against the status facade; unknown ⇒ rejected.
        $statusinput = $notcompleted ? [] : (taskflow_input_normalizer::to_list($input['status'] ?? null) ?? []);
        $statusids = [];
        foreach ($statusinput as $value) {
            $resolved = $this->resolve_status_id($value, $lang);
            if ($resolved === null) {
                // The value set travels as localized candidates, never as a list in the user text (#464).
                $candidates = [];
                foreach (array_keys(assignment_status_facade::get_all()) as $statusid) {
                    $candidates[] = [
                        'id' => (int)$statusid,
                        'label' => assignment_status_facade::get_specific_names((int)$statusid, $lang === '' ? null : $lang),
                    ];
                }
                $issues[] = [
                    'code' => self::ISSUE_STATUS_UNKNOWN,
                    'severity' => 'needs_clarification',
                    'field' => 'status',
                    'message' => $this->localized_string(
                        'agent_status_unknown_choose',
                        (string)(is_scalar($value) ? $value : json_encode($value)),
                        $lang
                    ),
                    'candidates' => $candidates,
                ];
                continue;
            }
            $statusids[] = $resolved;
        }
        if ($notcompleted) {
            $completed = (int)assignment_status_facade::get_status_identifier('completed');
            foreach (assignment_status_facade::get_all_active_states() as $statusid) {
                if ((int)$statusid !== $completed) {
                    $statusids[] = (int)$statusid;
                }
            }
        }
        $prepared['status'] = array_values(array_unique($statusids));

        // Due date bounds.
        foreach (['duebefore', 'dueafter'] as $field) {
            if (!isset($input[$field]) || trim((string)$input[$field]) === '') {
                unset($prepared[$field]);
                continue;
            }
            $timestamp = $this->parse_timestamp((string)$input[$field]);
            if ($timestamp === null) {
                $issues[] = [
                    'code' => self::ISSUE_DATE_INVALID,
                    'severity' => 'needs_clarification',
                    'field' => $field,
                    'message' => $this->localized_string('agent_date_invalid', (string)$input[$field], $lang),
                ];
                continue;
            }
            $prepared[$field] = $timestamp;
        }

        if (!empty($issues)) {
            return ['prepared' => [], 'issues' => $issues];
        }

        $limit = taskflow_input_normalizer::to_int($input['limit'] ?? null) ?? self::DEFAULT_LIMIT;
        $prepared['limit'] = max(1, min(self::MAX_LIMIT, $limit));
        // An explicit status filter (e.g. paused, which deactivates the row) includes inactive rows unless
        // activeonly was set explicitly.
        $prepared['activeonly'] = taskflow_input_normalizer::to_bool($input['activeonly'] ?? null)
            ?? ($notcompleted || empty($statusids));
        $prepared['overdueonly'] = taskflow_input_normalizer::to_bool($input['overdueonly'] ?? null) ?? false;

        return ['prepared' => $prepared, 'issues' => []];
    }

    /**
     * Execute the search.
     *
     * The read-only chat path calls execute() with the raw command input (no preflight), so
     * every filter is resolved again here with the same rule: an unresolvable person or an
     * unknown status is an error result without any assignments.
     *
     * @param array $input Prepared or raw input.
     * @param int $contextid
     * @param int $userid
     * @return array
     */
    public function execute(array $input, int $contextid, int $userid): array {
        global $DB;

        $lang = $this->get_output_language($input);
        $now = time();

        // Filters and scope (recomputed: execute() must be safe without preflight).
        $resolved = $this->resolve_filters($input, $userid);
        if (!empty($resolved['issues'])) {
            $first = reset($resolved['issues']);
            $message = implode(' ', array_map(
                static fn(array $issue): string => (string)($issue['message'] ?? ''),
                $resolved['issues']
            ));
            // Candidates (e.g. the status value set) travel structured and in the planner-facing
            // observation, so the next construction can pick a valid value; the user text stays
            // free of value lists (#464).
            $candidates = [];
            foreach ($resolved['issues'] as $issue) {
                foreach ((array)($issue['candidates'] ?? []) as $candidate) {
                    $candidates[] = $candidate;
                }
            }
            $extra = [
                'issue_codes' => array_values(array_unique(array_map(
                    static fn(array $issue): string => (string)($issue['code'] ?? ''),
                    $resolved['issues']
                ))),
                'debugmessage' => $this->build_task_debug_message(self::TASK_NAME, $input),
            ];
            if (!empty($candidates)) {
                $extra['candidates'] = $candidates;
                $extra['observation_full'] = $message . "\n" . implode(', ', array_map(
                    static fn(array $candidate): string => (string)($candidate['label'] ?? $candidate['fullname'] ?? '')
                        . ' (id=' . (string)($candidate['id'] ?? $candidate['userid'] ?? '') . ')',
                    $candidates
                ));
            }
            return $this->error_result((string)($first['code'] ?? self::ISSUE_STATUS_UNKNOWN), $message, $extra);
        }
        $input = $resolved['prepared'];
        $visible = $this->permissions()->visible_userids($userid);
        $scope = $this->scope_name($visible, $userid);
        $targetuserid = taskflow_input_normalizer::to_int($input['userid'] ?? null) ?? 0;

        $activeonly = taskflow_input_normalizer::to_bool($input['activeonly'] ?? null) ?? true;
        $overdueonly = taskflow_input_normalizer::to_bool($input['overdueonly'] ?? null) ?? false;
        $limit = max(1, min(self::MAX_LIMIT, taskflow_input_normalizer::to_int($input['limit'] ?? null) ?? self::DEFAULT_LIMIT));
        // Status ids were validated against the facade in resolve_filters(); no casting of names here.
        $statusids = array_values(array_map('intval', taskflow_input_normalizer::to_list($input['status'] ?? null) ?? []));
        $unitid = taskflow_input_normalizer::to_int($input['unitid'] ?? null) ?? 0;
        $unitmemberids = array_map('intval', (array)($input['unitmemberids'] ?? []));
        $ruleunitid = taskflow_input_normalizer::to_int($input['ruleunitid'] ?? null) ?? 0;
        $ruleid = taskflow_input_normalizer::to_int($input['ruleid'] ?? null) ?? 0;
        $duebefore = taskflow_input_normalizer::to_int($input['duebefore'] ?? null);
        $dueafter = taskflow_input_normalizer::to_int($input['dueafter'] ?? null);

        // Inner filters through the domain query builder (unaliased columns → subselect).
        $builder = (new assignment_query_builder())
            ->where_active($activeonly ? 1 : null)
            ->where_userid($targetuserid > 0 ? (string)$targetuserid : null)
            ->where_status(!empty($statusids) ? $statusids : null);
        [$innerwhere, $params] = $builder->get_sql();
        $innerwhere = empty($innerwhere) ? '1 = 1' : implode(' AND ', $innerwhere);

        $outer = [];
        if ($visible !== null) {
            if (empty($visible)) {
                $outer[] = '1 = 0';
            } else {
                [$insql, $inparams] = $DB->get_in_or_equal($visible, SQL_PARAMS_NAMED, 'vis');
                $outer[] = "ta.userid {$insql}";
                $params = array_merge($params, $inparams);
            }
        }
        if ($unitid > 0) {
            // Membership semantics: the people in the unit (and its sub-units), whatever rule assigned them.
            if (empty($unitmemberids)) {
                $outer[] = '1 = 0';
            } else {
                [$memsql, $memparams] = $DB->get_in_or_equal($unitmemberids, SQL_PARAMS_NAMED, 'mem');
                $outer[] = "ta.userid {$memsql}";
                $params = array_merge($params, $memparams);
            }
        }
        if ($ruleunitid > 0) {
            $outer[] = 'ta.unitid = :ruleunitid';
            $params['ruleunitid'] = $ruleunitid;
        }
        if ($ruleid > 0) {
            $outer[] = 'ta.ruleid = :ruleid';
            $params['ruleid'] = $ruleid;
        }
        if ($duebefore !== null) {
            $outer[] = 'ta.duedate < :duebefore';
            $params['duebefore'] = $duebefore;
        }
        if ($dueafter !== null) {
            $outer[] = 'ta.duedate > :dueafter';
            $params['dueafter'] = $dueafter;
        }
        if ($overdueonly) {
            // Overdue status, or an open (active, not completed) row past its due date; see is_overdue().
            $params['overduestatus'] = assignment_status_facade::get_status_identifier('overdue');
            $params['completedstatus'] = assignment_status_facade::get_status_identifier('completed');
            $params['now'] = $now;
            $outer[] = '(ta.status = :overduestatus OR (ta.active = 1 AND ta.status <> :completedstatus'
                . ' AND ta.duedate > 0 AND ta.duedate < :now))';
        }
        $outerwhere = empty($outer) ? '1 = 1' : implode(' AND ', $outer);

        $from = "FROM (SELECT * FROM {local_taskflow_assignment} WHERE {$innerwhere}) ta
                 JOIN {user} u ON u.id = ta.userid
            LEFT JOIN {local_taskflow_rules} r ON r.id = ta.ruleid
                WHERE {$outerwhere}";

        $total = (int)$DB->count_records_sql("SELECT COUNT(ta.id) {$from}", $params);
        // Wave 32 (TSA-4, L40 thread 12110 and L43 thread 13117): an upper due bound alone also matches the overdue
        // backlog, which fills the page (sorted by due date) - both answers said nothing was due in the window
        // although one assignment was. The split is counted from the data, so the answer need not infer it.
        // Only for a bound still ahead (a past bound has no window from now); rows without a due date (0) are
        // neither upcoming nor past.
        $duesplit = null;
        if ($duebefore !== null && $dueafter === null && $duebefore > $now) {
            $split = $DB->get_record_sql(
                "SELECT COALESCE(SUM(CASE WHEN ta.duedate >= :splitnowa THEN 1 ELSE 0 END), 0) AS upcoming,
                        COALESCE(SUM(CASE WHEN ta.duedate > 0 AND ta.duedate < :splitnowb THEN 1 ELSE 0 END), 0) AS past
                 {$from}",
                array_merge($params, ['splitnowa' => $now, 'splitnowb' => $now])
            );
            $duesplit = ['upcoming' => (int)($split->upcoming ?? 0), 'past' => (int)($split->past ?? 0)];
        }
        $userfields = \core_user\fields::for_name()->get_sql('u')->selects;
        $records = $DB->get_records_sql(
            "SELECT ta.id, ta.userid, ta.ruleid, ta.unitid, ta.status, ta.active, ta.assigneddate, ta.duedate,
                    ta.overduecounter, ta.prolongedcounter, ta.keepchanges, r.rulejson, r.rulename, u.email {$userfields}
             {$from}
             ORDER BY CASE WHEN ta.duedate IS NULL OR ta.duedate = 0 THEN 1 ELSE 0 END, ta.duedate ASC, ta.id ASC",
            $params,
            0,
            $limit
        );

        $rows = [];
        $userids = [];
        foreach ($records as $record) {
            $rulename = trim((string)($record->rulename ?? ''));
            if ($rulename === '' && !empty($record->rulejson)) {
                $decoded = json_decode((string)$record->rulejson, true);
                $rulename = (string)($decoded['rulejson']['rule']['name'] ?? '');
            }
            $status = (int)$record->status;
            $duedate = (int)($record->duedate ?? 0);
            $rows[] = [
                'id' => (int)$record->id,
                'userid' => (int)$record->userid,
                'fullname' => fullname($record),
                'email' => (string)($record->email ?? ''),
                'ruleid' => (int)$record->ruleid,
                'rulename' => $rulename,
                'unitid' => (int)($record->unitid ?? 0),
                'status' => $status,
                'statuslabel' => $this->status_label($status, $lang),
                'active' => (bool)$record->active,
                'assigneddate' => (int)($record->assigneddate ?? 0),
                'assigneddate_text' => $this->format_time((int)($record->assigneddate ?? 0)),
                'duedate' => $duedate,
                'duedate_text' => $this->format_time($duedate),
                'overdue' => $this->is_overdue($status, $duedate, $now, !empty($record->active)),
                'overduecounter' => (int)($record->overduecounter ?? 0),
                'prolongedcounter' => (int)($record->prolongedcounter ?? 0),
                'keepchanges' => (bool)($record->keepchanges ?? 0),
                'url' => taskflow_result_link_builder::assignment_url((int)$record->id),
            ];
            $userids[] = (int)$record->userid;
        }

        $filters = $this->describe_filters($input, $statusids, $targetuserid, $lang);
        $scopelabel = $this->localized_string('agent_scope_' . $scope, null, $lang);
        $usermessage = $this->localized_string('agent_search_assignments_summary', (object)[
            'shown' => count($rows),
            'total' => $total,
            'scope' => $scopelabel,
        ], $lang);

        $observation = [$usermessage];
        if (!empty($filters)) {
            $observation[] = $this->localized_string('agent_preview_filters', null, $lang) . ': ' . implode('; ', $filters);
        }
        if ($duesplit !== null) {
            $observation[] = $this->localized_string('agent_search_assignments_due_split', (object)[
                'upcoming' => $duesplit['upcoming'],
                'past' => $duesplit['past'],
                'before' => $this->format_time((int)$duebefore),
            ], $lang);
        }
        foreach ($rows as $row) {
            $observation[] = sprintf(
                '#%d %s | %s (rule %d) | %s | %s: %s%s%s',
                $row['id'],
                $row['fullname'],
                $row['rulename'],
                $row['ruleid'],
                $row['statuslabel'],
                $this->localized_string('duedate', null, $lang),
                $row['duedate_text'] !== '' ? $row['duedate_text'] : '-',
                $row['overdue'] ? ' [overdue]' : '',
                $row['active'] ? '' : ' [inactive]'
            );
        }

        return $this->base_result(self::STATUS_EXECUTED, [
            'detail' => $usermessage,
            'usermessage' => $usermessage,
            'observation_full' => implode("\n", $observation),
            'resultid' => $rows[0]['id'] ?? 0,
            'assignments' => $rows,
            'scope' => $scope,
            'total' => $total,
            'shown' => count($rows),
            'filters' => $filters,
            'due_split' => $duesplit,
            'links' => $this->links(
                taskflow_result_link_builder::dashboard_url(),
                ['dashboard', 'assignments_status_lifecycle']
            ),
            'debugmessage' => $this->build_task_debug_message(self::TASK_NAME, $input, [
                'Scope: ' . $scope,
                'Visible userids: ' . ($visible === null ? 'all' : implode(',', $visible)),
                'Unit: ' . ($unitid > 0 ? $unitid . ' (members: ' . implode(',', $unitmemberids) . ')' : '-'),
                'Total: ' . $total . ', shown: ' . count($rows),
            ]),
            'preview' => [
                'type' => taskflow_preview_renderer_factory::TYPE_ASSIGNMENT_LIST,
                'data' => [
                    'assignments' => $rows,
                    'scope' => $scope,
                    'total' => $total,
                    'filters' => $filters,
                ],
                'payload' => [
                    'assignmentids' => array_column($rows, 'id'),
                    'userids' => array_values(array_unique($userids)),
                ],
            ],
        ]);
    }

    /**
     * Unit resolver (memoized per skill instance).
     *
     * @return taskflow_unit_resolver
     */
    private function units(): taskflow_unit_resolver {
        if ($this->unitresolver === null) {
            $this->unitresolver = new taskflow_unit_resolver();
        }
        return $this->unitresolver;
    }

    /**
     * Scope name of the acting user derived from the visible id list.
     *
     * @param int[]|null $visible
     * @param int $userid
     * @return string admin|supervisor|self
     */
    private function scope_name(?array $visible, int $userid): string {
        if ($visible === null) {
            return taskflow_permission_resolver::SCOPE_ADMIN;
        }
        $others = array_filter($visible, static fn(int $id): bool => $id !== $userid);
        return empty($others) ? taskflow_permission_resolver::SCOPE_SELF : taskflow_permission_resolver::SCOPE_SUPERVISOR;
    }

    /**
     * Resolve one status input value (id, type name or localized name) to a status id.
     *
     * @param mixed $value
     * @param string $lang
     * @return int|null Null when unknown.
     */
    private function resolve_status_id($value, string $lang): ?int {
        $all = assignment_status_facade::get_all();
        $int = taskflow_input_normalizer::to_int($value);
        if ($int !== null) {
            return isset($all[$int]) ? $int : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $needle = \core_text::strtolower(trim($value));
        if ($needle === '') {
            return null;
        }
        foreach ($all as $id => $info) {
            if (\core_text::strtolower((string)($info['label'] ?? '')) === $needle) {
                return (int)$id;
            }
        }
        $languages = array_values(array_unique(array_filter([$lang, current_language(), 'en'])));
        foreach ($all as $id => $info) {
            foreach ($languages as $language) {
                if (\core_text::strtolower(assignment_status_facade::get_specific_names((int)$id, $language)) === $needle) {
                    return (int)$id;
                }
            }
        }
        return null;
    }

    /**
     * Whether an assignment counts as overdue: status overdue, or an open row (active, not
     * completed) with a past due date. Mirrors the team dashboard; "completed" is an active state
     * of the status engine and must never count as overdue (#459).
     *
     * @param int $status
     * @param int $duedate
     * @param int $now
     * @param bool $active The row's active flag.
     * @return bool
     */
    private function is_overdue(int $status, int $duedate, int $now, bool $active): bool {
        if ($status === assignment_status_facade::get_status_identifier('overdue')) {
            return true;
        }
        if (!$active || $status === assignment_status_facade::get_status_identifier('completed')) {
            return false;
        }
        return $duedate > 0 && $duedate < $now;
    }

    /**
     * Timezone-adjusted date text for observations ('' when unset).
     *
     * @param int $timestamp
     * @return string
     */
    private function format_time(int $timestamp): string {
        if ($timestamp <= 0) {
            return '';
        }
        if (class_exists(observation_time::class)) {
            return (string)observation_time::format($timestamp);
        }
        return userdate($timestamp, get_string('strftimedatetime', 'langconfig'));
    }

    /**
     * Human readable list of the active filters.
     *
     * @param array $input
     * @param int[] $statusids
     * @param int $targetuserid
     * @param string $lang
     * @return string[]
     */
    private function describe_filters(array $input, array $statusids, int $targetuserid, string $lang): array {
        $filters = [];
        if ($targetuserid > 0) {
            $user = \core_user::get_user($targetuserid, '*', IGNORE_MISSING);
            $filters[] = $this->localized_string('fullname', null, $lang) . ': '
                . ($user ? fullname($user) : (string)$targetuserid);
        }
        $ruleid = taskflow_input_normalizer::to_int($input['ruleid'] ?? null) ?? 0;
        if ($ruleid > 0) {
            $filters[] = $this->localized_string('rule', null, $lang) . ' #' . $ruleid;
        }
        $unitid = taskflow_input_normalizer::to_int($input['unitid'] ?? null) ?? 0;
        if ($unitid > 0) {
            $unitname = taskflow_unit_resolver::own_name($this->units()->name($unitid));
            $filters[] = $this->localized_string(
                'agent_filter_unitmembers',
                ($unitname !== '' ? $unitname . ' ' : '') . '#' . $unitid,
                $lang
            );
        }
        $ruleunitid = taskflow_input_normalizer::to_int($input['ruleunitid'] ?? null) ?? 0;
        if ($ruleunitid > 0) {
            $filters[] = $this->localized_string('agent_filter_ruleunit', '#' . $ruleunitid, $lang);
        }
        if (taskflow_input_normalizer::to_bool($input['notcompleted'] ?? null) ?? false) {
            $filters[] = $this->localized_string('agent_filter_notcompleted', null, $lang);
        } else if (!empty($statusids)) {
            $filters[] = $this->localized_string('status', null, $lang) . ': ' . implode(', ', array_map(
                fn(int $id): string => $this->status_label($id, $lang),
                $statusids
            ));
        }
        $duebefore = taskflow_input_normalizer::to_int($input['duebefore'] ?? null);
        if ($duebefore !== null) {
            $filters[] = $this->localized_string('agent_filter_duebefore', $this->format_time($duebefore), $lang);
        }
        $dueafter = taskflow_input_normalizer::to_int($input['dueafter'] ?? null);
        if ($dueafter !== null) {
            $filters[] = $this->localized_string('agent_filter_dueafter', $this->format_time($dueafter), $lang);
        }
        if (taskflow_input_normalizer::to_bool($input['overdueonly'] ?? null) ?? false) {
            $filters[] = $this->localized_string('agent_filter_overdueonly', null, $lang);
        }
        if (!(taskflow_input_normalizer::to_bool($input['activeonly'] ?? null) ?? true)) {
            $filters[] = $this->localized_string('agent_filter_includeinactive', null, $lang);
        }
        return $filters;
    }
}
