<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Moodle callbacks.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Adds "AI connector" to the course menu.
 *
 * @param navigation_node $navigation course node
 * @param stdClass $course
 * @param context $context course context
 */
function local_iacours_extend_navigation_course(navigation_node $navigation, stdClass $course, context $context) {
    if (get_config('local_iacours', 'enabled') && has_capability('local/iacours:use', $context)) {
        $navigation->add(
            get_string('pluginname', 'local_iacours'),
            new moodle_url('/local/iacours/index.php', ['id' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'local_iacours',
            new pix_icon('i/settings', '')
        );
    }
}
