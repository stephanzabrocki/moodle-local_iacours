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
        $value = 'iac_' . bin2hex(random_bytes(32));
        $DB->insert_record('local_iacours_token', (object)[
            'tokenhash' => hash('sha256', $value),
            'userid' => $userid,
            'courseid' => $courseid,
            'name' => \core_text::substr($name, 0, 100),
            'timecreated' => time(),
            'tracking' => (int)($tracking && tracking::is_allowed()),
            'timeexpires' => time() + self::limit_days($days) * DAYSECS,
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
        if (!self::is_teacher_allowed($token->userid, $token->courseid)) {
            return null;
        }
        $DB->set_field('local_iacours_token', 'lastused', time(), ['id' => $token->id]);
        return $token;
    }

    /**
     * Tells whether a teacher may still connect an AI to a course.
     *
     * @param int $userid
     * @param int $courseid
     * @return bool
     */
    public static function is_teacher_allowed(int $userid, int $courseid): bool {
        global $DB;
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0, 'confirmed' => 1]);
        $context = \context_course::instance($courseid, IGNORE_MISSING);
        return $user && $context
            && (is_enrolled($context, $user, '', true) || is_viewing($context, $user))
            && has_all_capabilities(['local/iacours:use', 'moodle/course:manageactivities'], $context, $user);
    }

    /**
     * Keeps a lifetime within the site setting.
     *
     * @param int $days
     * @return int
     */
    public static function limit_days(int $days): int {
        return min(max(1, $days), max(1, (int)get_config('local_iacours', 'maxdays')));
    }

    /**
     * Deletes the keys, the connections, the codes and the log of a deleted course.
     *
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $DB->delete_records('local_iacours_token', ['courseid' => $event->objectid]);
        $DB->delete_records('local_iacours_oauth', ['courseid' => $event->objectid]);
        $DB->delete_records('local_iacours_log', ['courseid' => $event->objectid]);
        $DB->delete_records('local_iacours_alias', ['courseid' => $event->objectid]);
    }

    /**
     * Deletes connector data when a user account is deleted.
     *
     * @param \core\event\user_deleted $event
     */
    public static function user_deleted(\core\event\user_deleted $event): void {
        global $DB;
        $userid = $event->objectid;
        $DB->delete_records('local_iacours_token', ['userid' => $userid]);
        $DB->delete_records('local_iacours_oauth', ['userid' => $userid]);
        $DB->delete_records('local_iacours_log', ['userid' => $userid]);
        $DB->delete_records('local_iacours_alias', ['userid' => $userid]);
    }
}
