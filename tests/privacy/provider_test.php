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
 * Tests of the privacy provider.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_iacours\local\token;

/**
 * Checks the export and the deletion of personal data.
 *
 * @covers \local_iacours\privacy\provider
 */
final class provider_test extends \core_privacy\tests\provider_testcase {
    /**
     * Every description has its language string.
     */
    public function test_metadata(): void {
        $items = provider::get_metadata(new collection('local_iacours'))->get_collection();
        $this->assertCount(4, $items);
        foreach ($items as $item) {
            foreach (array_merge([$item->get_summary()], $item->get_privacy_fields()) as $string) {
                $this->assertTrue(get_string_manager()->string_exists($string, 'local_iacours'), $string);
            }
        }
    }

    /**
     * The data of a user is exported, then deleted, without touching the others.
     */
    public function test_export_then_delete(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        token::create($teacher->id, $course->id, 'My key', 5);
        $DB->insert_record('local_iacours_alias', ['courseid' => $course->id, 'userid' => $student->id, 'code' => 'ETU-7K2B']);

        $this->assertEquals([$context->id], provider::get_contexts_for_userid($teacher->id)->get_contextids());
        $userlist = new userlist($context, 'local_iacours');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$teacher->id, $student->id], $userlist->get_userids());

        $path = [get_string('pluginname', 'local_iacours')];
        $this->export_context_data_for_user($teacher->id, $context, 'local_iacours');
        $this->assertSame('My key', writer::with_context($context)->get_data($path)->keys[0]->name);
        writer::reset();
        $this->export_context_data_for_user($student->id, $context, 'local_iacours');
        $this->assertSame('ETU-7K2B', writer::with_context($context)->get_data($path)->code);

        provider::delete_data_for_users(new approved_userlist($context, 'local_iacours', [$teacher->id]));
        $this->assertSame(0, $DB->count_records('local_iacours_token'));
        $this->assertSame(1, $DB->count_records('local_iacours_alias'));
        provider::delete_data_for_all_users_in_context($context);
        $this->assertSame(0, $DB->count_records('local_iacours_alias'));
    }
}
