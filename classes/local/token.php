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
 * Access keys.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * Access keys: a key is valid for one teacher and one course only.
 */
class token {
    /**
     * Creates a key and returns its value, which is never stored.
     *
     * @param int $userid teacher
     * @param int $courseid course
     * @param string $name name given to the key
     * @param int $days lifetime, limited by the site setting
     * @param bool $tracking open the tracking of students by codes
     * @return string
     */
    public static function create(int $userid, int $courseid, string $name, int $days, bool $tracking = false): string {
        global $DB;
        $max = max(1, (int)get_config('local_iacours', 'maxdays'));
        $days = min(max(1, $days), $max);
        $value = 'iac_' . bin2hex(random_bytes(32));
        $DB->insert_record('local_iacours_token', (object)[
            'tokenhash' => hash('sha256', $value),
            'userid' => $userid,
            'courseid' => $courseid,
            'name' => \core_text::substr($name, 0, 100),
            'timecreated' => time(),
            'tracking' => (int)($tracking && tracking::is_allowed()),
            'timeexpires' => time() + $days * DAYSECS,
        ]);
        return $value;
    }

    /**
     * Returns the key if it is valid and its teacher still has the capabilities, or null.
     *
     * @param string $value value sent by the AI
     * @return \stdClass|null
     */
    public static function verify(string $value): ?\stdClass {
        global $DB;
        if (!get_config('local_iacours', 'enabled') || !preg_match('/^iac_[0-9a-f]{64}$/', $value)) {
            return null;
        }
        $token = $DB->get_record('local_iacours_token', ['tokenhash' => hash('sha256', $value)]);
        if (!$token || $token->timeexpires < time()) {
            return null;
        }
        $user = $DB->get_record('user', ['id' => $token->userid, 'deleted' => 0, 'suspended' => 0, 'confirmed' => 1]);
        $context = \context_course::instance($token->courseid, IGNORE_MISSING);
        if (!$user || !$context) {
            return null;
        }
        if (!is_enrolled($context, $user, '', true) && !is_viewing($context, $user)) {
            return null;
        }
        if (
            !has_capability('local/iacours:use', $context, $user)
            || !has_capability('moodle/course:manageactivities', $context, $user)
        ) {
            return null;
        }
        $DB->set_field('local_iacours_token', 'lastused', time(), ['id' => $token->id]);
        return $token;
    }

    /**
     * Deletes the keys, the codes and the log of a deleted course.
     *
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $DB->delete_records('local_iacours_token', ['courseid' => $event->objectid]);
        $DB->delete_records('local_iacours_log', ['courseid' => $event->objectid]);
        $DB->delete_records('local_iacours_alias', ['courseid' => $event->objectid]);
    }
}
