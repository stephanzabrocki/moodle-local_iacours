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
 * Change log.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * Change log: the teacher sees what the AI changed and can go back.
 */
class change_log {
    /**
     * Records a change.
     *
     * @param int $courseid
     * @param string $tool name of the tool
     * @param string $target name of the changed item
     * @param array|null $previousdata previous values, or null if going back makes no sense
     */
    public static function log(int $courseid, string $tool, string $target, ?array $previousdata = null): void {
        global $DB, $USER;
        $DB->insert_record('local_iacours_log', (object)[
            'userid' => $USER->id,
            'courseid' => $courseid,
            'tool' => $tool,
            'target' => \core_text::substr($target, 0, 255),
            'previousdata' => $previousdata === null ? null : json_encode($previousdata, JSON_THROW_ON_ERROR),
            'timecreated' => time(),
        ]);
    }

    /**
     * Text shown to the teacher for a tool.
     *
     * @param string $tool name of the tool
     * @return string
     */
    public static function describe(string $tool): string {
        $exists = get_string_manager()->string_exists("done_$tool", 'local_iacours');
        return $exists ? get_string("done_$tool", 'local_iacours') : s($tool);
    }

    /**
     * Restores the previous version of an item.
     *
     * @param int $id identifier
     * @param int $courseid
     */
    public static function restore(int $id, int $courseid): void {
        global $DB;
        $record = $DB->get_record('local_iacours_log', ['id' => $id, 'courseid' => $courseid], '*', MUST_EXIST);
        if ($record->previousdata === null || $record->timerestored) {
            return;
        }
        $previousdata = json_decode($record->previousdata, true, 512, JSON_THROW_ON_ERROR);
        $content = new course_content($courseid);
        switch ($previousdata['kind']) {
            case 'activity':
                $content->write_activity($content->cm($previousdata['id']), $previousdata['fields']);
                break;
            case 'section':
                $content->write_section($content->section($previousdata['id']), $previousdata['fields']);
                break;
            case 'fields':
                $cm = $content->cm($previousdata['activity']);
                $content->write_fields($cm, $previousdata['table'], $previousdata['id'], $previousdata['fields']);
                break;
            case 'question':
                (new question_editor($content->course, name_mask::for_course($courseid)))->restore_version($previousdata['id']);
                break;
            case 'activity_visibility':
                $content->show_activity($content->cm($previousdata['id']), $previousdata['visible']);
                break;
            case 'section_visibility':
                $content->write_section($content->section($previousdata['id']), ['visible' => (int)$previousdata['visible']]);
                break;
        }
        $DB->set_field('local_iacours_log', 'timerestored', time(), ['id' => $id]);
    }
}
