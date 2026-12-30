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
 * Tests of the content types.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours;

use local_iacours\local\cas_checker;
use local_iacours\local\change_log;
use local_iacours\local\h5p_editor;
use local_iacours\local\html_cleaner;
use local_iacours\local\name_mask;
use local_iacours\local\tool_exception;
use local_iacours\local\tools;
use local_iacours\local\tracking;

/**
 * Checks books, questions, H5P content and the tracking by codes.
 *
 * @covers \local_iacours\local\cas_checker
 * @covers \local_iacours\local\h5p_editor
 * @covers \local_iacours\local\question_editor
 * @covers \local_iacours\local\tracking
 */
final class content_test extends \advanced_testcase {
    /** @var \stdClass course record */
    private \stdClass $course;
    /** @var \stdClass teacher */
    private \stdClass $teacher;
    /** @var \stdClass student whose name must never be sent */
    private \stdClass $student;

    /**
     * Creates a course with a teacher and a student.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('enabled', 1, 'local_iacours');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['numsections' => 1, 'enablecompletion' => 1]);
        $teacher = ['firstname' => 'Marie', 'lastname' => 'Professeur'];
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher', $teacher);
        $this->student = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Léa', 'lastname' => 'Zimmermann']);
        $this->setUser($this->teacher);
    }

    /**
     * Runs a tool.
     *
     * @param string $tool name of the tool
     * @param array $args arguments sent by the AI
     * @param bool $tracking whether the tracking of students by codes is open
     * @return array
     */
    private function call(string $tool, array $args = [], bool $tracking = false): array {
        return (new tools($this->course->id, $tracking))->execute($tool, $args);
    }

    /**
     * Identifier of the first section.
     *
     * @return int
     */
    private function section(): int {
        return (int)get_fast_modinfo($this->course)->get_section_info(1)->id;
    }

    /**
     * Restores the last change.
     */
    private function undo_last(): void {
        global $DB;
        change_log::restore((int)$DB->get_field_sql('SELECT MAX(id) FROM {local_iacours_log}'), $this->course->id);
    }

    /**
     * Checks that a call is refused.
     *
     * @param callable $trial
     * @param string $message
     */
    private function assert_refused(callable $trial, string $message = ''): void {
        try {
            $trial();
        } catch (tool_exception) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail("Should have been refused. $message");
    }

    /**
     * Content the Moodle cleaning would damage.
     *
     * @return array
     */
    public static function fragile_provider(): array {
        return array_map(fn($t) => [$t], [
            '<figure style="text-align:center;margin:10px 0"><img src="@@PLUGINFILE@@/a.png" alt="" /></figure><div>x</div>',
            '<div class="a"><figure style="margin:0"><div>1</div><figcaption>2</figcaption></figure></div>',
            '<p style="display:none">caché</p>', '<p><img src="data:image/png;base64,iVBORw0KGgo=" alt="schéma" /></p>',
            '<p>Un <mark class="cle">mot</mark> et <span id="z">un autre</span>.</p>', '<section><p>a</p></section>',
        ]);
    }

    /**
     * A chapter written back as it was read is unchanged.
     *
     * @dataProvider fragile_provider
     * @param string $html HTML text
     */
    public function test_book_read_then_written_is_unchanged(string $html): void {
        global $DB;
        $book = $this->getDataGenerator()->create_module('book', ['course' => $this->course->id]);
        $id = $this->getDataGenerator()->get_plugin_generator('mod_book')
            ->create_chapter(['bookid' => $book->id, 'content' => $html, 'title' => 'Bilan de Zimmermann'])->id;
        $read = $this->call('read_activity', ['activity' => $book->cmid])['chapters'][0];
        $this->assertStringNotContainsString('Zimmermann', json_encode($read));
        $this->call('update_chapter', ['chapter' => (int)$id, 'title' => $read['title'], 'content' => $read['content']]);
        $this->assertSame($html, $DB->get_field('book_chapters', 'content', ['id' => $id]));
        $this->assertSame('Bilan de Zimmermann', $DB->get_field('book_chapters', 'title', ['id' => $id]));
        $this->call('update_chapter', ['chapter' => (int)$id, 'content' => '<p>Autre</p>']);
        $this->undo_last();
        $this->assertSame($html, $DB->get_field('book_chapters', 'content', ['id' => $id]));
    }

    /**
     * A code forgotten by the AI is reported.
     */
    public function test_lost_name_is_reported(): void {
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id, 'content' => '<p>Léa et Léa Zimmermann</p><script>x()</script>',
        ]);
        $read = $this->call('read_activity', ['activity' => $page->cmid])['content'];
        $write = fn(string $html) => $this->call('update_activity', ['activity' => $page->cmid, 'content' => $html]);
        $this->assertArrayNotHasKey('warning', $write("$read<p>Fin</p>"));
        $this->assertArrayHasKey('warning', $write(preg_replace('/anonym_\w+ et /', '', $read, 1)));
        $this->assertArrayHasKey('warning', $write('<p>Autre</p>'));
    }

    /**
     * A tag unknown to Moodle cannot carry a script.
     */
    public function test_unknown_tag_cannot_carry_a_script(): void {
        $mask = new name_mask([]);
        foreach (
            ['<figure onclick="x()">a</figure>', '<mark onmouseover="x()">a</mark>', '<section><script>x()</script></section>',
            '<figure style="background:url(javascript:x())">a</figure>'] as $trap
        ) {
            $clean = html_cleaner::prepare($trap, '<figure style="margin:0">b</figure>', $mask);
            $this->assertDoesNotMatchRegularExpression('/onclick|onmouse|<script|javascript/i', $clean);
        }
        $this->assert_refused(fn() => html_cleaner::prepare('<p title="{@x" onclick="y@}">a</p>', '', $mask, true));
    }

    /**
     * Chapters are created, ordered and shown.
     */
    public function test_chapters(): void {
        $book = $this->call('create_book', ['section' => $this->section(), 'name' => 'Livre', 'chapters' => [
            ['title' => 'Un', 'content' => '<p>1</p>'], ['title' => 'Deux', 'content' => '<p>2</p>'],
        ]])['activity'];
        $first = $this->call('read_activity', ['activity' => $book])['chapters'][0]['chapter'];
        $new = $this->call('add_chapter', ['activity' => $book, 'title' => 'Un bis', 'content' => 'x', 'after' => $first]);
        $read = $this->call('read_activity', ['activity' => $book])['chapters'];
        $this->assertSame(['Un', 'Un bis', 'Deux'], array_column($read, 'title'));
        $this->assertSame([true, false, true], array_column($read, 'visible'));
        $this->call('set_visibility', ['chapter' => $new['chapter'], 'visible' => true]);
        $this->assertTrue($this->call('read_activity', ['activity' => $book])['chapters'][1]['visible']);

        $other = $this->getDataGenerator()->create_module('book', ['course' => $this->getDataGenerator()->create_course()->id]);
        $elsewhere = $this->getDataGenerator()->get_plugin_generator('mod_book')->create_chapter(['bookid' => $other->id])->id;
        $this->assert_refused(fn() => $this->call('update_chapter', ['chapter' => (int)$elsewhere, 'content' => 'x']));
    }

    /**
     * A question gets a new version, then goes back.
     */
    public function test_question_updated_then_restored(): void {
        global $DB;
        if (!class_exists('\qbank_importasversion\importer')) {
            $this->markTestSkipped('The plugin qbank_importasversion is not installed.');
        }
        $quiz = $this->call('create_quiz', ['section' => $this->section(), 'name' => 'Test'])['activity'];
        $id = $this->call('add_questions', ['activity' => $quiz, 'questions' => [
            ['type' => 'multichoice', 'name' => 'Q1', 'questiontext' => '<p><b>Unité</b> à donner ?</p>', 'answers' => [
                ['text' => 'J', 'correct' => true], ['text' => 'N', 'correct' => false]]],
        ]])['questions'][0];
        $old = $this->call('read_question', ['question' => $id]);
        $changes = ['question' => $id, 'name' => 'Q1 bis', 'questiontext' => $old['questiontext']];
        $after = $this->call('update_question', $changes)['question'];
        $this->assertNotSame($id, $after);
        $this->assertSame('<p><b>Unité</b> à donner ?</p>', $DB->get_field('question', 'questiontext', ['id' => $after]));
        $this->assertSame(['J', 'N'], array_column($this->call('read_question', ['question' => $after])['answers'], 'text'));
        $this->undo_last();
        $latest = $DB->get_records('question_versions', null, 'version DESC', '*', 0, 1);
        $this->assertSame('Q1', $DB->get_field('question', 'name', ['id' => reset($latest)->questionid]));
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $other = $generator->create_question('truefalse', null, ['category' => $category->id]);
        $this->assert_refused(fn() => $this->call('read_question', ['question' => (int)$other->id]));
    }

    /**
     * Only calculations are accepted in Maxima code.
     */
    public function test_maxima_code(): void {
        cas_checker::check(['m: rand_with_step(1,5,0.5); F: m*9.81; f(x):=x^2; y: f(2)', 'ta1: displaydp(F, 2)']);
        // A safe function already present in the question remains usable.
        cas_checker::check(['s: f("a","c"); n: 3'], ['s: f("a","b"); n: 2']);
        foreach (
            ['s: concat("a","b")', 's: ascii(60)', 'system("ls")', 's: "<b>"', 'x: inconnue(2)', '?print(1)', 'x: (f)(2)',
            'apply(f,[1])', 'stack_include("https://a.b")', "x: ''y", 's: "[[iframe]]"'] as $code
        ) {
            $this->assert_refused(fn() => cas_checker::check([$code]), $code);
        }
        cas_checker::check_blocks('[[input:ans1]] [[validation:ans1]] [[feedback:prt1]] [[if test="a"]]x[[/if]]');
        foreach (['[[jsxgraph]]', '[[ javascript ]]', '&#91;[iframe]]', '[[include src="x"/]]', '{@x'] as $block) {
            $this->assert_refused(fn() => cas_checker::check_blocks($block), $block);
        }
    }

    /**
     * Unbounded loops and excessive STACK code are refused.
     */
    public function test_maxima_resource_limits(): void {
        foreach (
            ['while (true) x: 1;', 'for i:1:5 do x:x+1;', 'while true do x:x+1;', 'block([x],x:1)',
            'return(1)', 'lambda([x],x)'] as $code
        ) {
            $this->assert_refused(fn() => cas_checker::check([$code]), $code);
        }
        // Old code cannot whitelist a dangerous function or construct.
        foreach (['s: concat("a","b")', 'system("ls")', 'for i:1:5 do x:x+1;'] as $code) {
            $this->assert_refused(fn() => cas_checker::check([$code], [$code]), $code);
        }
        $this->assert_refused(fn() => cas_checker::check([str_repeat('x', 10001)]));
        $this->assert_refused(fn() => cas_checker::check(array_fill(0, 101, 'x: 1;')));
    }

    /**
     * H5P values can be changed, files and scripts cannot be added.
     */
    public function test_h5p(): void {
        $mask = name_mask::for_course($this->course->id);
        $json = '{"library":"H5P.A 1.1","title":"De Zimmermann","list":[{"text":"<p>a</p>","path":"images/a.png"}],"n":1}';
        $read = $mask->mask_all(['h5p' => json_decode($json, true)])['h5p'];
        $this->assertStringNotContainsString('Zimmermann', json_encode($read));
        $change = fn(string $path, string $value, string $action = 'replace') => json_decode(h5p_editor::update(
            $json,
            [['pointer' => $path, 'value' => $value, 'action' => $action]],
            $mask
        ), true);
        $this->assertSame('De Zimmermann !', $change('title', json_encode($read['title'] . ' !'))['title']);
        $this->assertCount(2, $change('list', '{"text":"b","path":"images/a.png"}', 'add')['list']);
        $this->assertCount(0, $change('list/0', '0', 'remove')['list']);
        $this->assertStringNotContainsString('script', $change('list/0/text', '"<p>x</p><script>y</script>"')['list'][0]['text']);
        foreach (
            [['title', '1'], ['library', '"H5P.B 1.0"'], ['list/0/path', '"https://a.b/x.png"'], ['absent', '"x"'],
            ['title', '"java\nscript:x"'], ['title', '"&#106;avascript:x"'], ['title', 'not json']] as [$path, $value]
        ) {
            $this->assert_refused(fn() => $change($path, $value), "$path $value");
        }
    }

    /**
     * Fixed keys are not trusted inside H5P.
     */
    public function test_names_under_a_fixed_key_of_h5p_are_masked(): void {
        $read = name_mask::for_course($this->course->id)->mask_all(['h5p' => ['type' => ['information' => 'Zimmermann']]]);
        $this->assertStringNotContainsString('Zimmermann', json_encode($read));
    }

    /**
     * A personal H5P key fails closed instead of being sent to the AI.
     */
    public function test_personal_h5p_key_is_refused(): void {
        $this->assert_refused(
            fn() => name_mask::for_course($this->course->id)->mask_all(['h5p' => ['Zimmermann' => 'value']])
        );
        global $DB;
        $DB->set_field('user', 'idnumber', '12345', ['id' => $this->student->id]);
        // A numeric JSON object key becomes an integer in a PHP array.
        $this->assert_refused(
            fn() => name_mask::for_course($this->course->id)->mask_all(['h5p' => [12345 => 'value']])
        );
    }

    /**
     * The same name has different pseudonyms in different courses.
     */
    public function test_pseudonyms_are_course_specific(): void {
        $other = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($this->student->id, $other->id, 'student');
        $first = name_mask::for_course($this->course->id);
        $second = name_mask::for_course($other->id);
        $this->assertNotSame($first->mask('Zimmermann'), $second->mask('Zimmermann'));
    }

    /**
     * Old site-wide pseudonyms remain readable and are upgraded on output.
     */
    public function test_legacy_pseudonym_is_supported(): void {
        $mask = name_mask::for_course($this->course->id);
        $secret = (string)get_config('local_iacours', 'secret');
        $legacy = 'anonym_' . substr(hash_hmac('sha256', 'Zimmermann', $secret), 0, 10);
        $current = $mask->mask('Zimmermann');
        $this->assertSame($current, $mask->mask($legacy));
        $this->assertSame('Zimmermann', $mask->unmask($legacy));
    }

    /**
     * An unknown pseudonym is not sent to the AI.
     */
    public function test_unknown_pseudonym_is_refused(): void {
        $this->expectException(tool_exception::class);
        name_mask::for_course($this->course->id)->mask_all('anonym_0123456789');
    }

    /**
     * Tracking is off by default.
     */
    public function test_tracking_closed_by_default(): void {
        $this->assertFalse(tracking::is_allowed());
        $names = array_column(tools::definitions(), 'name');
        $this->assertEmpty(array_intersect(['track_class', 'track_student', 'analyse_quiz'], $names));
        $this->assert_refused(fn() => $this->call('track_class'));
    }

    /**
     * Tracking gives codes and progress, never a name.
     */
    public function test_tracking_by_codes(): void {
        global $DB;
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id, 'name' => 'Rappel pour Zimmermann', 'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->assert_refused(fn() => $this->call('track_class', [], true), 'Fewer than five students.');
        for ($i = 0; $i < 5; $i++) {
            $names = ['firstname' => "Prénom$i", 'lastname' => 'Haddad'];
            $this->getDataGenerator()->create_and_enrol($this->course, 'student', $names);
        }
        $cm = get_fast_modinfo($this->course)->get_cm($page->cmid);
        (new \completion_info($this->course))->update_state($cm, COMPLETION_COMPLETE, $this->student->id);
        $class = $this->call('track_class', [], true);
        $this->assertCount(6, $class['students']);
        $done = array_column($class['students'], 'activities_done', 'student');
        $code = $DB->get_field('local_iacours_alias', 'code', ['userid' => $this->student->id]);
        $this->assertSame([$code => 1], array_filter($done));
        $detail = $this->call('track_student', ['student' => $code], true);
        $this->assertTrue($detail['activities'][0]['done']);
        $output = json_encode([$class, $detail], JSON_UNESCAPED_UNICODE);
        foreach (['Zimmermann', 'Léa', 'Haddad', 'Marie', '"' . $this->student->id . '"', $this->student->username] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $output);
        }
        // Codes do not change from one call to the next.
        $this->assertSame(array_keys($done), array_column($this->call('track_class', [], true)['students'], 'student'));
        $this->assert_refused(fn() => $this->call('track_student', ['student' => 'ETU-0000'], true));
    }

    /**
     * Practice quizzes without a grade count too.
     */
    public function test_tracking_counts_ungraded_quizzes(): void {
        $gen = $this->getDataGenerator();
        for ($i = 0; $i < 5; $i++) {
            $gen->create_and_enrol($this->course, 'student');
        }
        $quizgenerator = $gen->get_plugin_generator('mod_quiz');
        $questions = $gen->get_plugin_generator('core_question');
        $category = $questions->create_question_category();
        foreach ([0, 10] as $grade) {
            $quiz = $quizgenerator->create_instance(['course' => $this->course->id, 'grade' => $grade, 'sumgrades' => 2]);
            foreach (['Vrai', 'Faux'] as $unused) {
                quiz_add_quiz_question($questions->create_question('truefalse', null, ['category' => $category->id])->id, $quiz);
            }
            $this->setUser($this->student);
            $attempt = $quizgenerator->create_attempt($quiz->id, $this->student->id);
            $quizgenerator->submit_responses($attempt->id, [1 => 'True', 2 => 'False'], false, true);
            $this->setUser($this->teacher);
        }
        $class = $this->call('track_class', [], true);
        $active = array_values(array_filter($class['students'], fn($e) => $e['quizzes_done'] > 0));
        $this->assertCount(1, $active);
        $this->assertSame(2, $active[0]['quizzes_done']);
        $this->assertEquals(50, $active[0]['average_score_percent']);
        $quiz = $this->call('analyse_quiz', ['activity' => (int)$quiz->cmid], true);
        $this->assertEquals([100, 0], array_column($quiz['questions'], 'success_percent'));
    }

    /**
     * Tracking requires the capability to see grades.
     */
    public function test_tracking_requires_grade_capability(): void {
        for ($i = 0; $i < 5; $i++) {
            $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        }
        $context = \context_course::instance($this->course->id);
        $role = $this->getDataGenerator()->create_role();
        assign_capability('moodle/grade:viewall', CAP_PROHIBIT, $role, $context->id);
        role_assign($role, $this->teacher->id, $context->id);
        $this->expectException(\required_capability_exception::class);
        $this->call('track_class', [], true);
    }
}
