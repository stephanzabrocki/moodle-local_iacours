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
 * Privacy.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Declares the stored personal data: that of the teachers who create a key, and the code of the students if tracking is open.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string[] tables with personal data */
    private const TABLES = ['local_iacours_token', 'local_iacours_oauth', 'local_iacours_log', 'local_iacours_alias'];

    /**
     * Describes the stored data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $fields = [
            'local_iacours_token' => ['userid', 'courseid', 'name', 'timecreated', 'timeexpires', 'lastused', 'tracking'],
            'local_iacours_oauth' => [
                'userid', 'courseid', 'clientid', 'clientname', 'redirecturi', 'timecreated', 'timeexpires', 'lastused', 'tracking',
            ],
            'local_iacours_log' => ['userid', 'courseid', 'tool', 'target', 'previousdata', 'timecreated'],
            'local_iacours_alias' => ['userid', 'code'],
        ];
        foreach ($fields as $table => $names) {
            $descriptions = [];
            foreach ($names as $name) {
                $descriptions[$name] = "privacy:metadata:$table:$name";
            }
            $collection->add_database_table($table, $descriptions, "privacy:metadata:$table");
        }
        $collection->add_external_location_link(
            'aiservice',
            ['content' => 'privacy:metadata:aiservice:content', 'tracking' => 'privacy:metadata:aiservice:tracking'],
            'privacy:metadata:aiservice'
        );
        return $collection;
    }

    /**
     * Courses with data about a user.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        foreach (self::TABLES as $table) {
            $list->add_from_sql(
                "SELECT c.id FROM {context} c JOIN {{$table}} t ON t.courseid = c.instanceid
                  WHERE c.contextlevel = :level AND t.userid = :userid",
                ['level' => CONTEXT_COURSE, 'userid' => $userid]
            );
        }
        return $list;
    }

    /**
     * Users with data in a course.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof \context_course) {
            foreach (self::TABLES as $table) {
                $userlist->add_from_sql('userid', "SELECT userid FROM {{$table}} WHERE courseid = ?", [$context->instanceid]);
            }
        }
    }

    /**
     * Exports the data of a user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_course) {
                continue;
            }
            $filter = ['userid' => $contextlist->get_user()->id, 'courseid' => $context->instanceid];
            writer::with_context($context)->export_data([get_string('pluginname', 'local_iacours')], (object)[
                'keys' => array_values($DB->get_records(
                    'local_iacours_token',
                    $filter,
                    'id',
                    'id, courseid, name, timecreated, timeexpires, lastused, tracking'
                )),
                'connections' => array_values($DB->get_records(
                    'local_iacours_oauth',
                    $filter,
                    'id',
                    'id, courseid, clientid, clientname, redirecturi, timecreated, timeexpires, lastused, tracking'
                )),
                'code' => $DB->get_field('local_iacours_alias', 'code', $filter) ?: null,
                'log' => array_values($DB->get_records(
                    'local_iacours_log',
                    $filter,
                    'id',
                    'id, courseid, tool, target, previousdata, timecreated'
                )),
            ]);
        }
    }

    /**
     * Deletes the data of a course.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context instanceof \context_course) {
            foreach (self::TABLES as $table) {
                $DB->delete_records($table, ['courseid' => $context->instanceid]);
            }
        }
    }

    /**
     * Deletes the data of a user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        self::delete_records_for($contextlist->get_contexts(), [$contextlist->get_user()->id]);
    }

    /**
     * Deletes the data of several users.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        self::delete_records_for([$userlist->get_context()], $userlist->get_userids());
    }

    /**
     * Deletes the records of these users in these courses.
     *
     * @param array $contexts
     * @param array $userids
     */
    private static function delete_records_for(array $contexts, array $userids): void {
        global $DB;
        foreach ($contexts as $context) {
            if (!$context instanceof \context_course) {
                continue;
            }
            foreach (self::TABLES as $table) {
                foreach ($userids as $userid) {
                    $DB->delete_records($table, ['courseid' => $context->instanceid, 'userid' => $userid]);
                }
            }
        }
    }
}
