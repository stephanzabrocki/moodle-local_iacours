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
 * Course content.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->libdir . '/questionlib.php');

/**
 * Reads and writes the content of a course, with the capabilities of the connected teacher.
 */
class course_content {
    /** @var string[] activities whose text is written by the teacher and can be read and changed */
    public const TYPES = ['page', 'label', 'url', 'resource', 'folder', 'quiz', 'assign', 'h5pactivity',
        'book', 'flashcard', 'hvp'];

    /** @var \stdClass course record */
    public readonly \stdClass $course;
    /** @var \context_course course context */
    private \context_course $context;

    /**
     * Loads the course.
     *
     * @param int $courseid
     */
    public function __construct(int $courseid) {
        $this->course = get_course($courseid);
        $this->context = \context_course::instance($courseid);
    }

    /**
     * Finds an activity of the course.
     *
     * @param int $cmid course module id
     * @return \cm_info
     */
    public function cm(int $cmid): \cm_info {
        $cm = get_fast_modinfo($this->course)->cms[$cmid] ?? null;
        if (!$cm || $cm->deletioninprogress || !$cm->uservisible) {
            throw new tool_exception('noactivity');
        }
        return $cm;
    }

    /**
     * Finds a section of the course.
     *
     * @param int $id identifier
     * @return \section_info
     */
    public function section(int $id): \section_info {
        $section = get_fast_modinfo($this->course)->get_section_info_by_id($id);
        if (!$section) {
            throw new tool_exception('nosection');
        }
        return $section;
    }

    /**
     * Sections and activities of the course.
     *
     * @return array
     */
    public function outline(): array {
        $modinfo = get_fast_modinfo($this->course);
        $sections = [];
        foreach ($modinfo->get_section_info_all() as $s) {
            $activities = [];
            foreach ($modinfo->sections[$s->section] ?? [] as $cmid) {
                $cm = $modinfo->cms[$cmid];
                if ($cm->deletioninprogress || !$cm->uservisible) {
                    continue;
                }
                $activities[] = [
                    'activity' => (int)$cm->id,
                    'type' => $cm->modname,
                    'name' => $cm->name,
                    'visible' => (bool)$cm->visible,
                    'readable' => in_array($cm->modname, self::TYPES),
                ];
            }
            $sections[] = [
                'section' => (int)$s->id,
                'name' => get_section_name($this->course, $s),
                'summary' => html_cleaner::protect((string)$s->summary),
                'visible' => (bool)$s->visible,
                'activities' => $activities,
            ];
        }
        return ['course' => $this->course->fullname, 'sections' => $sections];
    }

    /**
     * Record of an activity whose content can be read.
     *
     * @param \cm_info $cm activity
     * @return \stdClass
     */
    private function instance(\cm_info $cm): \stdClass {
        global $DB;
        if (!in_array($cm->modname, self::TYPES)) {
            throw new tool_exception('unsupportedtype');
        }
        return $DB->get_record($cm->modname, ['id' => $cm->instance], '*', MUST_EXIST);
    }

    /**
     * Texts of an activity.
     *
     * @param \cm_info $cm activity
     * @return array
     */
    public function activity(\cm_info $cm): array {
        $instance = $this->instance($cm);
        $result = [
            'activity' => (int)$cm->id,
            'type' => $cm->modname,
            'name' => $instance->name,
            'visible' => (bool)$cm->visible,
            'description' => html_cleaner::protect((string)$instance->intro),
        ];
        if ($cm->modname === 'page') {
            $result['content'] = html_cleaner::protect((string)$instance->content);
        } else if ($cm->modname === 'url') {
            $result['url'] = $instance->externalurl;
        } else if ($cm->modname === 'resource' || $cm->modname === 'folder') {
            $files = get_file_storage()
                ->get_area_files($cm->context->id, 'mod_' . $cm->modname, 'content', 0, 'filename', false);
            $result['files'] = array_values(array_map(fn($f) => $f->get_filename(), $files));
        } else if ($cm->modname === 'quiz') {
            $result['questions'] = $this->questions($cm);
        } else if ($cm->modname === 'book') {
            $result['chapters'] = array_values(array_map(fn($c) => [
                'chapter' => (int)$c->id, 'title' => $c->title, 'subchapter' => (bool)$c->subchapter,
                'visible' => !$c->hidden, 'content' => html_cleaner::protect($c->content),
            ], $this->chapters($cm)));
        } else if ($cm->modname === 'flashcard') {
            // With images or sounds, the field holds a file number.
            $media = fn($c, $t) => $t == 0 ? html_cleaner::protect((string)$c) : get_string('mediaside', 'local_iacours');
            $result['cards'] = array_values(array_map(fn($c) => [
                'card' => (int)$c->id,
                'front' => $media($c->questiontext, $instance->questionsmediatype),
                'back' => $media($c->answertext, $instance->answersmediatype),
            ], $this->cards($cm)));
        } else if ($cm->modname === 'hvp') {
            $h5p = json_decode($instance->json_content, true) ?? [];
            array_walk_recursive($h5p, function (&$v) {
                $v = is_string($v) ? html_cleaner::protect($v) : $v;
            });
            $result['h5p'] = $h5p;
        }
        return $result;
    }

    /**
     * Questions of a quiz.
     *
     * @param \cm_info $cm activity
     * @return array
     */
    private function questions(\cm_info $cm): array {
        require_capability('mod/quiz:manage', $cm->context);
        $quiz = \mod_quiz\quiz_settings::create($cm->instance);
        $quiz->preload_questions();
        $quiz->load_questions();
        $list = [];
        foreach ($quiz->get_questions(null, false) as $q) {
            $list[] = [
                'question' => (int)$q->id,
                'type' => $q->qtype,
                'name' => (string)($q->name ?? ''),
                'questiontext' => html_cleaner::protect((string)($q->questiontext ?? '')),
                'feedback' => html_cleaner::protect((string)($q->generalfeedback ?? '')),
                'points' => (float)$q->maxmark,
                'answers' => array_values(array_map(fn($r) => [
                    'text' => html_cleaner::protect((string)$r->answer),
                    'fraction' => (float)$r->fraction,
                    'feedback' => html_cleaner::protect((string)$r->feedback),
                ], (array)($q->options->answers ?? []))),
            ];
        }
        return $list;
    }

    /**
     * Current fields of an activity, under the names used by write_activity().
     *
     * @param \cm_info $cm activity
     * @return array
     */
    public function fields(\cm_info $cm): array {
        $instance = $this->instance($cm);
        $fields = ['name' => $instance->name, 'intro' => (string)$instance->intro, 'introformat' => $instance->introformat];
        if ($cm->modname === 'page') {
            $fields += ['content' => $instance->content, 'contentformat' => $instance->contentformat];
        } else if ($cm->modname === 'url') {
            $fields += ['externalurl' => $instance->externalurl];
        }
        return $fields;
    }

    /**
     * Changes an activity.
     *
     * @param \cm_info $cm activity
     * @param array $fields values by field name
     */
    public function write_activity(\cm_info $cm, array $fields): void {
        global $CFG, $DB;
        require_capability('moodle/course:manageactivities', $cm->context);
        $instance = $this->instance($cm);
        if (isset($fields['name'])) {
            // A label takes its name from its text.
            if ($cm->modname !== 'label') {
                set_coursemodule_name($cm->id, $fields['name']);
            }
            unset($fields['name']);
        }
        if ($cm->modname === 'label' && isset($fields['intro'])) {
            require_once($CFG->dirroot . '/mod/label/lib.php');
            $fields['name'] = get_label_name((object)($fields + ['name' => '']));
        }
        if ($cm->modname === 'page' && isset($fields['content'])) {
            $fields['revision'] = $instance->revision + 1;
        }
        $DB->update_record($cm->modname, (object)($fields + ['id' => $instance->id, 'timemodified' => time()]));
        \course_modinfo::purge_course_module_cache($this->course->id, $cm->id);
        rebuild_course_cache($this->course->id, false, true);
        \core\event\course_module_updated::create_from_cm($this->cm($cm->id), $cm->context)->trigger();
    }

    /**
     * Chapters of a book, in order.
     *
     * @param \cm_info $cm activity
     * @return array
     */
    public function chapters(\cm_info $cm): array {
        global $DB;
        return $DB->get_records('book_chapters', ['bookid' => $cm->instance], 'pagenum');
    }

    /**
     * Cards of a deck, without the learning state of the students.
     *
     * @param \cm_info $cm activity
     * @return array
     */
    public function cards(\cm_info $cm): array {
        global $DB;
        return $DB->get_records('flashcard_deckdata', ['flashcardid' => $cm->instance], 'id');
    }

    /**
     * Finds the activity and the record of a chapter or a card of this course.
     *
     * @param string $table table name
     * @param int $id identifier
     * @return array
     */
    public function element(string $table, int $id): array {
        global $DB;
        [$type, $field] = ['book_chapters' => ['book', 'bookid'], 'flashcard_deckdata' => ['flashcard', 'flashcardid']][$table];
        $record = $DB->get_record($table, ['id' => $id]);
        $cm = $record ? (get_fast_modinfo($this->course)->get_instances_of($type)[$record->$field] ?? null) : null;
        if (!$cm) {
            throw new tool_exception('noelement');
        }
        return [$this->cm($cm->id), $record];
    }

    /**
     * Checks the capability to change the inside of an activity.
     *
     * @param \cm_info $cm activity
     */
    private function require_edit(\cm_info $cm): void {
        require_capability('moodle/course:manageactivities', $cm->context);
        $capability = ['book' => 'mod/book:edit', 'flashcard' => 'mod/flashcard:manage', 'hvp' => 'mod/hvp:addinstance'];
        require_capability($capability[$cm->modname], $cm->context);
    }

    /**
     * Writes fields of a chapter, a card or an H5P content.
     *
     * @param \cm_info $cm activity
     * @param string $table table name
     * @param int $id identifier
     * @param array $fields values by field name
     */
    public function write_fields(\cm_info $cm, string $table, int $id, array $fields): void {
        global $DB;
        $this->require_edit($cm);
        if ($table === 'hvp') {
            // H5P filters the content again when "filtered" is empty.
            $fields += ['filtered' => ''];
        } else {
            [$realcm] = $this->element($table, $id);
            if ($realcm->id != $cm->id) {
                throw new tool_exception('noelement');
            }
        }
        if ($table !== 'flashcard_deckdata') {
            $fields += ['timemodified' => time()];
        }
        $DB->update_record($table, (object)($fields + ['id' => $id]));
        $this->touch($cm);
    }

    /**
     * Adds a chapter after another one, or at the end.
     *
     * @param \cm_info $cm activity
     * @param string $title
     * @param string $html HTML text
     * @param bool $subchapter whether it is a subchapter
     * @param bool $hidden whether it is hidden
     * @param int|null $after chapter after which to place it, or null for the end
     * @return int identifier of the chapter
     */
    public function add_chapter(\cm_info $cm, string $title, string $html, bool $subchapter, bool $hidden, ?int $after): int {
        global $DB;
        $this->require_edit($cm);
        $chapters = $this->chapters($cm);
        if ($after !== null && !isset($chapters[$after])) {
            throw new tool_exception('badafterchapter');
        }
        $page = $after !== null ? $chapters[$after]->pagenum : max([0, ...array_column($chapters, 'pagenum')]);
        $DB->execute('UPDATE {book_chapters} SET pagenum = pagenum + 1 WHERE bookid = ? AND pagenum > ?', [$cm->instance, $page]);
        $id = $DB->insert_record('book_chapters', (object)[
            'bookid' => $cm->instance, 'pagenum' => $page + 1, 'subchapter' => (int)($subchapter && $chapters), 'title' => $title,
            'content' => $html, 'contentformat' => FORMAT_HTML, 'hidden' => (int)$hidden, 'timecreated' => time(),
            'timemodified' => time(), 'importsrc' => '',
        ]);
        $this->touch($cm);
        return $id;
    }

    /**
     * Refuses a deck that contains images or sounds.
     *
     * @param \cm_info $cm activity
     */
    public function require_text(\cm_info $cm): void {
        $deck = $this->instance($cm);
        if ($deck->questionsmediatype != 0 || $deck->answersmediatype != 0) {
            throw new tool_exception('mediacards');
        }
    }

    /**
     * Adds a text card to a deck.
     *
     * @param \cm_info $cm activity
     * @param string $front HTML text
     * @param string $back HTML text
     */
    public function add_card(\cm_info $cm, string $front, string $back): void {
        global $DB;
        $this->require_edit($cm);
        $this->require_text($cm);
        $DB->insert_record('flashcard_deckdata', (object)[
            'flashcardid' => $cm->instance, 'questiontext' => $front, 'answertext' => $back,
        ]);
        $this->touch($cm);
    }

    /**
     * Tells Moodle that the inside of an activity has changed.
     *
     * @param \cm_info $cm activity
     */
    private function touch(\cm_info $cm): void {
        global $DB;
        $fields = ['id' => $cm->instance, 'timemodified' => time()];
        if ($cm->modname === 'book') {
            $fields['revision'] = $DB->get_field('book', 'revision', ['id' => $cm->instance]) + 1;
        }
        $DB->update_record($cm->modname, (object)$fields);
        \course_modinfo::purge_course_module_cache($this->course->id, $cm->id);
        rebuild_course_cache($this->course->id, false, true);
        \core\event\course_module_updated::create_from_cm($this->cm($cm->id), $cm->context)->trigger();
    }

    /**
     * Duplicates an activity in the same section, without student data, and hides it.
     *
     * @param \cm_info $cm activity
     * @return int course module id of the copy
     */
    public function duplicate(\cm_info $cm): int {
        $this->instance($cm);
        require_capability('moodle/course:manageactivities', $cm->context);
        require_capability('moodle/backup:backuptargetimport', $this->context);
        require_capability('moodle/restore:restoretargetimport', $this->context);
        $new = duplicate_module($this->course, $cm);
        set_coursemodule_visible($new->id, 0);
        return (int)$new->id;
    }

    /**
     * Changes a section.
     *
     * @param \section_info $section
     * @param array $fields values by field name
     */
    public function write_section(\section_info $section, array $fields): void {
        require_capability('moodle/course:update', $this->context);
        if (isset($fields['visible'])) {
            require_capability('moodle/course:sectionvisibility', $this->context);
        }
        course_update_section($this->course, $section, $fields);
    }

    /**
     * Creates a hidden section at the end of the course.
     *
     * @param string $name
     * @param string $summary HTML text
     * @return int identifier of the section
     */
    public function create_section(string $name, string $summary): int {
        global $CFG;
        require_capability('moodle/course:update', $this->context);
        // Moodle 5.1 removed the limit on the number of sections.
        if ($CFG->branch < 501) {
            $format = course_get_format($this->course);
            if ($format->get_last_section_number() >= $format->get_max_sections()) {
                throw new tool_exception('maxsections');
            }
        }
        $section = course_create_section($this->course);
        $this->write_section($this->section($section->id), [
            'name' => $name, 'summary' => $summary, 'summaryformat' => FORMAT_HTML, 'visible' => 0,
        ]);
        return (int)$section->id;
    }

    /**
     * Shows or hides an activity.
     *
     * @param \cm_info $cm activity
     * @param bool $visible
     */
    public function show_activity(\cm_info $cm, bool $visible): void {
        require_capability('moodle/course:activityvisibility', $cm->context);
        set_coursemodule_visible($cm->id, (int)$visible);
        \core\event\course_module_updated::create_from_cm($this->cm($cm->id), $cm->context)->trigger();
    }

    /**
     * Moves an activity.
     *
     * @param \cm_info $cm activity
     * @param \section_info $section
     * @param \cm_info|null $before activity before which to place it, or null for the end
     */
    public function move(\cm_info $cm, \section_info $section, ?\cm_info $before): void {
        require_capability('moodle/course:manageactivities', $cm->context);
        if ($before && $before->sectionid != $section->id) {
            throw new tool_exception('badbefore');
        }
        moveto_module($cm->get_course_module_record(true), $section, $before?->get_course_module_record(true));
    }

    /**
     * Creates a hidden activity, with the default settings of the site.
     *
     * @param string $type
     * @param \section_info $section
     * @param string $name
     * @param string $intro HTML text
     * @param array $fields values by field name
     * @return int course module id
     */
    public function create_activity(string $type, \section_info $section, string $name, string $intro, array $fields): int {
        [, , , , $data] = prepare_new_moduleinfo_data($this->course, $type, $section->section);
        $defaults = array_diff_key((array)get_config($type), ['version' => 1, 'requiremodintro' => 1]);
        if ($type === 'quiz') {
            $defaults = $this->quiz_defaults($defaults);
        }
        foreach ($fields + $defaults as $field => $value) {
            $data->$field ??= $value;
        }
        $data->name = $name;
        $data->introeditor = ['text' => $intro, 'format' => FORMAT_HTML, 'itemid' => $data->introeditor['itemid'] ?? 0];
        $data->visible = 0;
        $data->visibleoncoursepage = 1;
        $data->cmidnumber = '';
        return (int)create_module($data)->coursemodule;
    }

    /**
     * Converts the site settings to the format of the quiz form.
     *
     * @param array $config site settings of the quiz module
     * @return array
     */
    private function quiz_defaults(array $config): array {
        $periods = ['during' => 0x10000, 'immediately' => 0x01000, 'open' => 0x00100, 'closed' => 0x00010];
        $fields = [
            'attempt', 'correctness', 'maxmarks', 'marks', 'specificfeedback', 'generalfeedback', 'rightanswer',
            'overallfeedback',
        ];
        $defaults = ['quizpassword' => '', 'timeopen' => 0, 'timeclose' => 0, 'grade' => $config['maximumgrade'] ?? 10];
        foreach ($fields as $field) {
            foreach ($periods as $when => $bit) {
                $defaults[$field . $when] = ((int)($config['review' . $field] ?? 0) & $bit) ? 1 : 0;
            }
        }
        $names = [
            'timelimit', 'overduehandling', 'graceperiod', 'attempts', 'grademethod', 'questionsperpage', 'navmethod',
            'shuffleanswers', 'preferredbehaviour', 'canredoquestions', 'attemptonlast', 'decimalpoints',
            'questiondecimalpoints', 'showuserpicture', 'showblocks', 'subnet', 'delay1', 'delay2', 'browsersecurity',
        ];
        return $defaults + array_intersect_key($config, array_flip($names))
            + ['subnet' => '', 'browsersecurity' => '-', 'preferredbehaviour' => 'deferredfeedback'];
    }

    /**
     * Puts a file in the draft area.
     *
     * @param string $name
     * @param string $bytes file content
     * @return int draft item id
     */
    public function draft_file(string $name, string $bytes): int {
        global $USER;
        $sitemax = get_config('moodlecourse', 'maxbytes') ?: 0;
        $max = get_user_max_upload_file_size($this->context, $sitemax, $this->course->maxbytes);
        if ($max > 0 && strlen($bytes) > $max) {
            throw new tool_exception('filetoolarge');
        }
        $itemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $name,
        ], $bytes);
        return $itemid;
    }

    /**
     * Adds a question at the end of a quiz.
     *
     * @param \cm_info $cm activity
     * @param string $type
     * @param \stdClass $form fields of the question form
     * @param float $points maximum mark
     */
    public function add_question(\cm_info $cm, string $type, \stdClass $form, float $points): void {
        $category = $this->quiz_category($cm);
        $this->place_question($cm, $this->create_question($category, $type, $form, $points), $points);
    }

    /**
     * Checks that a question can be added to the quiz and returns the category to store it in.
     *
     * @param \cm_info $cm activity
     * @return \stdClass
     */
    public function quiz_category(\cm_info $cm): \stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_capability('moodle/question:add', $cm->context);
        if ($cm->modname !== 'quiz') {
            throw new tool_exception('notaquiz');
        }
        if (quiz_has_attempts($cm->instance)) {
            throw new tool_exception('quizattempted');
        }
        require_capability('mod/quiz:manage', $cm->context);
        return question_get_default_category($cm->context->id) ?: question_make_default_categories([$cm->context]);
    }

    /**
     * Creates a question in a category.
     *
     * @param \stdClass $category question category
     * @param string $type
     * @param \stdClass $form fields of the question form
     * @param float $points maximum mark
     * @return int question id
     */
    public function create_question(\stdClass $category, string $type, \stdClass $form, float $points): int {
        $context = \context::instance_by_id($category->contextid);
        require_capability('moodle/question:add', $context);
        $form->category = $category->id . ',' . $context->id;
        $form->context = $context;
        $form->qtype = $type;
        $form->defaultmark = $points;
        $form->penalty = 0.3333333;
        $form->status = \core_question\local\bank\question_version_status::QUESTION_STATUS_READY;
        $question = (object)['qtype' => $type, 'category' => $category->id];
        return (int)\question_bank::get_qtype($type)->save_question($question, $form)->id;
    }

    /**
     * Places a question at the end of a quiz.
     *
     * @param \cm_info $cm activity
     * @param int $question
     * @param float $points maximum mark
     */
    public function place_question(\cm_info $cm, int $question, float $points): void {
        global $DB;
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $quiz->cmid = $cm->id;
        quiz_add_quiz_question($question, $quiz, 0, $points);
        \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
    }
}
