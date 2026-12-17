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

namespace local_taskflow\output;

use advanced_testcase;

/**
 * Layout of the rules dashboard template.
 *
 * @package     local_taskflow
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dashboard_rules_template_test extends advanced_testcase {
    /**
     * Heading and button use the grid of the table's top bar, so the button ends where the search ends.
     *
     * @coversNothing
     */
    public function test_button_in_grid_column(): void {
        global $OUTPUT;
        $this->resetAfterTest();

        $html = $OUTPUT->render_from_template('local_taskflow/dashboards/dashboard_rules', [
            'table' => '<div class="tablecontent"></div>',
            'url' => 'https://example.com/local/taskflow/editrule.php?id=0',
            'createrulelabel' => 'Create new rule',
        ]);

        $this->assertStringContainsString('<div class="container-fluid mb-2">', $html);
        $this->assertStringContainsString('<div class="col ps-0">', $html);
        $this->assertMatchesRegularExpression(
            '/<div class="col-auto">\s*<a class="btn btn-primary" href="[^"]*">Create new rule<\/a>/',
            $html
        );
        // The table is inside .rulestable, which the CSS for the action buttons is scoped to.
        $this->assertStringContainsString('<div class="rulestable"><div class="tablecontent"></div></div>', $html);
    }

    /**
     * Without the capability to create rules there is no button and no empty column.
     *
     * @coversNothing
     */
    public function test_no_button_without_url(): void {
        global $OUTPUT;
        $this->resetAfterTest();

        $html = $OUTPUT->render_from_template('local_taskflow/dashboards/dashboard_rules', [
            'table' => '',
        ]);

        $this->assertStringNotContainsString('col-auto', $html);
        $this->assertStringNotContainsString('btn-primary', $html);
        $this->assertStringContainsString('<div class="col ps-0">', $html);
    }
}
