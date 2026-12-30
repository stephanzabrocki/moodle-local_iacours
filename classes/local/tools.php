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
 * Tools offered to the AI.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * Allow list of the tools offered to the AI. What is not here does not exist for it.
 */
class tools {
    /** @var string[] accepted file extensions */
    private const EXTENSIONS = [
        'pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'txt', 'csv', 'png', 'jpg', 'jpeg', 'gif', 'webp',
    ];

    /** @var course_content content of the course */
    private course_content $content;
    /** @var name_mask|null names of the course */
    private ?name_mask $mask = null;

    /**
     * Prepares the tools for a course.
     *
     * @param int $courseid
     * @param bool $tracking whether the tracking of students by codes is open
     */
    public function __construct(
        /** @var int course */
        private readonly int $courseid,
        /** @var bool whether the tracking of students by codes is open */
        private readonly bool $tracking = false
    ) {
        $this->content = new course_content($courseid);
    }

    /**
     * Name mask of the course, built only once.
     *
     * @return name_mask
     */
    private function mask(): name_mask {
        return $this->mask ??= name_mask::for_course($this->courseid);
    }

    /**
     * Description of one argument for the AI.
     *
     * @param string $type JSON type
     * @param string $key end of the language string identifier
     * @param array $more other JSON schema keywords
     * @return array
     */
    private static function arg(string $type, string $key, array $more = []): array {
        return ['type' => $type, 'description' => get_string("arg_$key", 'local_iacours')] + $more;
    }

    /**
     * JSON schema of an object.
     *
     * @param array $properties schemas by name
     * @param array $required names of the required properties
     * @return array
     */
    private static function object(array $properties, array $required = []): array {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required];
    }

    /**
     * JSON schema of a non-empty list.
     *
     * @param array $items schema of each item
     * @param string $key end of the language string identifier, or nothing
     * @param int $min minimum number of items
     * @return array
     */
    private static function items(array $items, string $key = '', int $min = 1): array {
        $schema = ['type' => 'array', 'minItems' => $min, 'items' => $items];
        return $key === '' ? $schema : $schema + ['description' => get_string("arg_$key", 'local_iacours')];
    }

    /**
     * Schema of a new question.
     *
     * @return array
     */
    private static function question_schema(): array {
        $html = self::arg('string', 'html');
        $maxima = self::arg('string', 'maxima');
        $input = self::object([
            'input' => self::arg('string', 'input'), 'type' => ['type' => 'string', 'enum' => question_editor::INPUTS],
            'expected_answer' => $maxima, 'test' => ['type' => 'string', 'enum' => question_editor::ANSWER_TESTS],
            'options' => self::arg('string', 'testoptions'), 'feedback_if_false' => $html,
        ], ['input', 'expected_answer']);
        return self::object([
            'type' => ['type' => 'string', 'enum' => ['multichoice', 'numerical', 'stack']],
            'name' => self::arg('string', 'name'),
            'questiontext' => $html,
            'points' => ['type' => 'number', 'exclusiveMinimum' => 0],
            'explanation' => self::arg('string', 'explanation'),
            'answers' => self::items(self::object(self::answer_properties(), ['text', 'correct']), 'answers', 2),
            'value' => self::arg('number', 'value'),
            'tolerance' => self::arg('number', 'tolerance', ['minimum' => 0]),
            'variables' => self::arg('string', 'variables'),
            'note' => self::arg('string', 'note'),
            'inputs' => self::items($input, 'inputs'),
        ], ['type', 'name', 'questiontext']);
    }

    /**
     * Schemas of the properties of an answer.
     *
     * @return array
     */
    private static function answer_properties(): array {
        return [
            'text' => self::arg('string', 'html'),
            'correct' => ['type' => 'boolean'],
            'feedback' => self::arg('string', 'answerfeedback'),
        ];
    }

    /**
     * Arguments of the tool that updates a question.
     *
     * @return array
     */
    private static function question_changes(): array {
        $html = self::arg('string', 'html');
        $maxima = self::arg('string', 'maxima');
        $next = self::arg('string', 'nextnode');
        $answer = self::answer_properties() + [
            'value' => ['type' => 'number'], 'tolerance' => ['type' => 'number', 'minimum' => 0],
        ];
        $input = [
            'input' => self::arg('string', 'input'), 'type' => ['type' => 'string', 'enum' => question_editor::INPUTS],
            'expected_answer' => $maxima,
        ];
        $node = [
            'tree' => self::arg('string', 'tree'), 'node' => self::arg('string', 'node'),
            'description' => self::arg('string', 'name'),
            'test' => ['type' => 'string', 'enum' => question_editor::ANSWER_TESTS],
            'student_answer' => $maxima, 'expected_answer' => $maxima, 'options' => $maxima,
            'score_if_true' => $maxima, 'score_if_false' => $maxima,
            'next_if_true' => $next, 'next_if_false' => $next,
            'feedback_if_true' => $html, 'feedback_if_false' => $html,
        ];
        return [
            'question' => self::arg('integer', 'question'), 'name' => self::arg('string', 'name'),
            'questiontext' => $html, 'explanation' => $html,
            'answers' => self::items(self::object($answer), 'newanswers'),
            'variables' => self::arg('string', 'allvariables'), 'note' => $html, 'specific_feedback' => $html,
            'inputs' => self::items(self::object($input, ['input']), 'changedinputs'),
            'nodes' => self::items(self::object($node, ['tree', 'node']), 'changednodes'),
        ];
    }

    /**
     * Tools and their arguments: name, properties, required properties, read-only.
     *
     * @param bool $tracking add the tools that track students by codes
     * @return array[]
     */
    private static function catalogue(bool $tracking): array {
        $section = self::arg('integer', 'section');
        $activity = self::arg('integer', 'activity');
        $name = self::arg('string', 'name');
        $html = self::arg('string', 'html');
        $boolean = ['type' => 'boolean'];
        $card = self::object(['front' => $html, 'back' => $html], ['front', 'back']);
        $chapter = self::object(['title' => $name, 'content' => $html, 'subchapter' => $boolean], ['title', 'content']);
        $change = self::object([
            'pointer' => self::arg('string', 'pointer'),
            'action' => ['type' => 'string', 'enum' => ['replace', 'add', 'remove']],
            'value' => self::arg('string', 'jsonvalue'),
        ], ['pointer']);
        $new = ['section' => $section, 'name' => $name, 'description' => $html];
        $catalogue = [
            ['read_course', [], [], true],
            ['read_activity', ['activity' => $activity], ['activity'], true],
            ['create_section', ['name' => $name, 'summary' => $html], ['name'], false],
            ['update_section', ['section' => $section, 'name' => $name, 'summary' => $html], ['section'], false],
            ['create_page', $new + ['content' => $html], ['section', 'name', 'content'], false],
            ['create_label', ['section' => $section, 'content' => $html], ['section', 'content'], false],
            ['create_link', $new + ['url' => self::arg('string', 'url')], ['section', 'name', 'url'], false],
            ['create_file', $new + [
                'filename' => self::arg('string', 'filename'), 'content_base64' => self::arg('string', 'base64'),
            ], ['section', 'name', 'filename', 'content_base64'], false],
            ['create_quiz', $new, ['section', 'name'], false],
            ['add_questions', [
                'activity' => $activity, 'category' => self::arg('integer', 'category'),
                'questions' => self::items(self::question_schema()),
            ], ['questions'], false],
            ['read_question_bank', [], [], true],
            ['read_question', ['question' => self::arg('integer', 'question')], ['question'], true],
            ['update_question', self::question_changes(), ['question'], false],
            ['create_book', $new + ['chapters' => self::items($chapter)], ['section', 'name', 'chapters'], false],
            ['add_chapter', [
                'activity' => $activity, 'title' => $name, 'content' => $html, 'subchapter' => $boolean,
                'after' => self::arg('integer', 'after'),
            ], ['activity', 'title', 'content'], false],
            ['update_chapter', [
                'chapter' => self::arg('integer', 'chapter'), 'title' => $name, 'content' => $html,
            ], ['chapter'], false],
            ['create_flashcards', $new + ['cards' => self::items($card)], ['section', 'name', 'cards'], false],
            ['add_flashcards', ['activity' => $activity, 'cards' => self::items($card)], ['activity', 'cards'], false],
            ['update_flashcard', ['card' => self::arg('integer', 'card'), 'front' => $html, 'back' => $html], ['card'], false],
            ['update_h5p', ['activity' => $activity, 'changes' => self::items($change)], ['activity', 'changes'], false],
            ['duplicate_activity', ['activity' => $activity], ['activity'], false],
            ['update_activity', [
                'activity' => $activity, 'name' => $name, 'description' => $html,
                'content' => self::arg('string', 'pagecontent'), 'url' => self::arg('string', 'newurl'),
            ], ['activity'], false],
            ['move_activity', [
                'activity' => $activity, 'section' => $section, 'before' => self::arg('integer', 'before'),
            ], ['activity', 'section'], false],
            ['set_visibility', [
                'activity' => $activity, 'section' => $section, 'chapter' => self::arg('integer', 'chapter'), 'visible' => $boolean,
            ], ['visible'], false],
        ];
        if ($tracking) {
            $catalogue[] = ['track_class', [], [], true];
            $catalogue[] = ['track_student', ['student' => self::arg('string', 'student')], ['student'], true];
            $catalogue[] = ['analyse_quiz', ['activity' => $activity], ['activity'], true];
        }
        return $catalogue;
    }

    /**
     * Description of the tools, in the MCP format and in the language of the teacher.
     *
     * @param bool $tracking add the tools that track students by codes
     * @return array[]
     */
    public static function definitions(bool $tracking = false): array {
        return array_map(fn($tool) => [
            'name' => $tool[0],
            'description' => get_string("tool_$tool[0]", 'local_iacours', implode(', ', self::EXTENSIONS)),
            'inputSchema' => [
                'type' => 'object',
                'properties' => (object)$tool[1],
                'required' => $tool[2],
                'additionalProperties' => false,
            ],
            'annotations' => [
                'readOnlyHint' => $tool[3],
                'destructiveHint' => str_starts_with($tool[0], 'update_') || $tool[0] === 'set_visibility',
                'openWorldHint' => false,
            ],
        ], self::catalogue($tracking));
    }

    /**
     * Runs a tool. Everything that comes out goes through the mask.
     *
     * @param string $name
     * @param array $args arguments sent by the AI
     * @return array
     */
    public function execute(string $name, array $args): array {
        global $DB;
        $definition = null;
        foreach (self::definitions($this->tracking) as $tool) {
            if ($tool['name'] === $name) {
                $definition = $tool;
            }
        }
        if (!$definition) {
            throw new tool_exception('notool');
        }
        $a = $this->check($args, $definition['inputSchema']);
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = $this->mask()->mask_all($this->$name($a));
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            if ($e instanceof tool_exception && $e->detail !== '') {
                $e = new tool_exception($e->errorcode, $this->mask()->mask($e->detail), $e->a, true);
            }
            try {
                $transaction->rollback($e);
            } catch (\Throwable) {
                // The rollback() method always throws the exception it receives.
                get_fast_modinfo(0, 0, true);
                rebuild_course_cache($this->courseid, true);
            }
            throw $e;
        }
        if ($this->mask()->has_lost_code()) {
            $result['warning'] = get_string('lostcode', 'local_iacours');
        }
        return $result;
    }

    /**
     * Checks the arguments against the schema of the tool.
     *
     * @param mixed $value
     * @param array $schema JSON schema
     * @return mixed
     */
    private function check(mixed $value, array $schema): mixed {
        $ok = match ($schema['type']) {
            'integer' => is_int($value) && $value > 0,
            'number' => (is_int($value) || is_float($value)) && is_finite((float)$value),
            'boolean' => is_bool($value),
            'string' => is_string($value) && mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0"),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
        };
        $ok = $ok && (!isset($schema['enum']) || in_array($value, $schema['enum'], true));
        $ok = $ok && (!isset($schema['minItems']) || count($value) >= $schema['minItems']);
        $ok = $ok && (!isset($schema['minimum']) || $value >= $schema['minimum']);
        $ok = $ok && (!isset($schema['exclusiveMinimum']) || $value > $schema['exclusiveMinimum']);
        if (!$ok) {
            throw new tool_exception('badargtype');
        }
        if ($schema['type'] === 'array') {
            return array_map(fn($v) => $this->check($v, $schema['items']), $value);
        }
        if ($schema['type'] === 'object') {
            $properties = (array)$schema['properties'];
            if (array_diff_key($value, $properties) || array_diff($schema['required'], array_keys($value))) {
                throw new tool_exception('badarguments');
            }
            foreach ($value as $key => $v) {
                $value[$key] = $this->check($v, $properties[$key]);
            }
        }
        return $value;
    }

    /**
     * Prepares a name without HTML.
     *
     * @param string $text
     * @param string $old current text of the item
     * @return string
     */
    private function name(string $text, string $old = ''): string {
        $name = trim($this->mask()->unmask(clean_param($text, PARAM_TEXT), $old));
        if ($name === '' || \core_text::strlen($name) > 255) {
            throw new tool_exception('badname');
        }
        return $name;
    }

    /**
     * Prepares an HTML text.
     *
     * @param string|null $text
     * @param string $old current text of the item
     * @return string
     */
    private function html(?string $text, string $old = ''): string {
        if ($text === null) {
            return '';
        }
        $this->mask()->compare($this->mask()->mask(html_cleaner::protect($old)), $text);
        return html_cleaner::prepare($text, $old, $this->mask());
    }

    /**
     * Checks a web address.
     *
     * @param string $url
     * @return string
     */
    private function url(string $url): string {
        $url = trim($url);
        if (!preg_match('~^https?://~i', $url) || clean_param($url, PARAM_URL) === '') {
            throw new tool_exception('badurl');
        }
        if (preg_match('/anonym_[0-9a-f]{10}/', $url)) {
            throw new tool_exception('codeinurl');
        }
        $this->mask()->assert_no_personal_data($url);
        return $url;
    }

    /**
     * Records a change.
     *
     * @param string $tool name of the tool
     * @param string $target name of the changed item
     * @param array|null $before activity before which to place it, or null for the end
     */
    private function log(string $tool, string $target, ?array $before = null): void {
        change_log::log($this->courseid, $tool, $target, $before);
    }

    /**
     * Records a new activity and describes it.
     *
     * @param string $tool name of the tool
     * @param int $cmid course module id
     * @return array
     */
    private function created(string $tool, int $cmid): array {
        $cm = $this->content->cm($cmid);
        $this->log($tool, $cm->name);
        return ['activity' => $cmid, 'type' => $cm->modname, 'name' => $cm->name, 'visible' => false,
            'information' => get_string('createdhidden', 'local_iacours')];
    }

    /**
     * Tool: outline of the course.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function read_course(array $a): array {
        return $this->content->outline();
    }

    /**
     * Tool: texts of an activity.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function read_activity(array $a): array {
        return $this->content->activity($this->content->cm($a['activity']));
    }

    /**
     * Tool: new section.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function create_section(array $a): array {
        $name = $this->name($a['name']);
        $id = $this->content->create_section($name, $this->html($a['summary'] ?? null));
        $this->log('create_section', $name);
        return ['section' => $id, 'name' => $name, 'visible' => false];
    }

    /**
     * Tool: change a section.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function update_section(array $a): array {
        $section = $this->content->section($a['section']);
        $before = ['name' => $section->name, 'summary' => (string)$section->summary, 'summaryformat' => $section->summaryformat];
        $fields = [];
        if (isset($a['name'])) {
            $fields['name'] = $this->name($a['name'], (string)$section->name);
        }
        if (isset($a['summary'])) {
            $fields['summary'] = $this->html($a['summary'], $before['summary']);
            $fields['summaryformat'] = FORMAT_HTML;
        }
        if (!$fields) {
            throw new tool_exception('nothingtochange');
        }
        $target = get_section_name($this->content->course, $section);
        $this->content->write_section($section, $fields);
        $this->log('update_section', $target, ['kind' => 'section', 'id' => (int)$section->id, 'fields' => $before]);
        return ['section' => $a['section'], 'information' => get_string('done_update_section', 'local_iacours')];
    }

    /**
     * Tool: new page.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function create_page(array $a): array {
        return $this->created('create_page', $this->content->create_activity(
            'page',
            $this->content->section($a['section']),
            $this->name($a['name']),
            $this->html($a['description'] ?? null),
            ['content' => $this->html($a['content']), 'contentformat' => FORMAT_HTML]
        ));
    }

    /**
     * Tool: new label.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function create_label(array $a): array {
        $section = $this->content->section($a['section']);
        $cmid = $this->content->create_activity('label', $section, '', $this->html($a['content']), []);
        return $this->created('create_label', $cmid);
    }

    /**
     * Tool: new link.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function create_link(array $a): array {
        return $this->created('create_link', $this->content->create_activity(
            'url',
            $this->content->section($a['section']),
            $this->name($a['name']),
            $this->html($a['description'] ?? null),
            ['externalurl' => $this->url($a['url'])]
        ));
    }

    /**
     * Tool: new file.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function create_file(array $a): array {
        $file = clean_param($this->name($a['filename']), PARAM_FILE);
        if (!in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::EXTENSIONS)) {
            throw new tool_exception('badfiletype');
        }
        $bytes = base64_decode($a['content_base64'], true);
        if ($bytes === false || $bytes === '') {
            throw new tool_exception('badbase64');
        }
        return $this->created('create_file', $this->content->create_activity(
            'resource',
            $this->content->section($a['section']),
            $this->name($a['name']),
            $this->html($a['description'] ?? null),
            ['files' => $this->content->draft_file($file, $bytes)]
        ));
    }

    /**
     * Tool: new quiz.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function create_quiz(array $a): array {
        $section = $this->content->section($a['section']);
        $name = $this->name($a['name']);
        $cmid = $this->content->create_activity('quiz', $section, $name, $this->html($a['description'] ?? null), []);
        return $this->created('create_quiz', $cmid);
    }

    /**
     * Question editor of the course.
     *
     * @return question_editor
     */
    private function questions(): question_editor {
        return new question_editor($this->content->course, $this->mask());
    }

    /**
     * Tool: new questions.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function add_questions(array $a): array {
        if (isset($a['activity']) === isset($a['category'])) {
            throw new tool_exception('activityorcategory');
        }
        $cm = isset($a['activity']) ? $this->content->cm($a['activity']) : null;
        $category = $cm ? $this->content->quiz_category($cm) : $this->questions()->category($a['category']);
        $questionids = [];
        foreach ($a['questions'] as $q) {
            $points = (float)($q['points'] ?? 1);
            if ($q['type'] === 'stack') {
                $questionid = $this->questions()->create_stack($category, $q, $points);
            } else {
                $questionid = $this->content->create_question($category, $q['type'], $this->question_form($q), $points);
            }
            if ($cm) {
                $this->content->place_question($cm, $questionid, $points);
            }
            $questionids[] = $questionid;
        }
        $this->log('add_questions', $cm ? $cm->name : $category->name);
        return ['added' => count($questionids), 'questions' => $questionids];
    }

    /**
     * Fields of the Moodle form for a multichoice or numerical question.
     *
     * @param array $q
     * @return \stdClass
     */
    private function question_form(array $q): \stdClass {
        $block = fn(?string $t) => ['text' => $this->html($t), 'format' => FORMAT_HTML];
        $f = (object)[
            'name' => $this->name($q['name']),
            'questiontext' => $block($q['questiontext']),
            'generalfeedback' => $block($q['explanation'] ?? null),
            'hint' => [],
        ];
        if ($q['type'] === 'multichoice') {
            $answers = $q['answers'] ?? [];
            $f->fraction = array_map(fn($p) => round($p, 7), question_editor::fractions(array_column($answers, 'correct')));
            $f->single = count(array_filter($f->fraction, fn($p) => $p > 0)) === 1 ? 1 : 0;
            $f->shuffleanswers = 1;
            $f->answernumbering = 'abc';
            $f->showstandardinstruction = 0;
            foreach (['correctfeedback', 'partiallycorrectfeedback', 'incorrectfeedback'] as $field) {
                $f->$field = $block(null);
            }
            foreach ($answers as $r) {
                $f->answer[] = $block($r['text']);
                $f->feedback[] = $block($r['feedback'] ?? null);
            }
            return $f;
        }
        if (!isset($q['value'])) {
            throw new tool_exception('numericalvalue');
        }
        $f->answer = [(string)$q['value']];
        $f->tolerance = [(string)($q['tolerance'] ?? 0)];
        $f->fraction = [1];
        $f->feedback = [$block(null)];
        // Loads the class that defines the constant.
        \question_bank::get_qtype('numerical');
        $f->unitrole = \qtype_numerical::UNITNONE;
        $f->unitpenalty = 0;
        $f->unitgradingtypes = 1;
        $f->unitsleft = 0;
        $f->multiplier = [];
        return $f;
    }

    /**
     * Tool: question bank.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function read_question_bank(array $a): array {
        return ['categories' => $this->questions()->bank()];
    }

    /**
     * Tool: whole question.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function read_question(array $a): array {
        return $this->questions()->read($a['question']);
    }

    /**
     * Tool: change a question.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function update_question(array $a): array {
        global $DB;
        if (count($a) < 2) {
            throw new tool_exception('nothingtochange');
        }
        $r = $this->questions()->update($a['question'], $a);
        $this->log('update_question', $r['name'], ['kind' => 'question', 'id' => $r['before']]);
        $pinned = $DB->record_exists_sql(
            'SELECT 1 FROM {question_references} f JOIN {question_versions} v ON v.questionbankentryid = f.questionbankentryid
              WHERE v.questionid = ? AND f.version IS NOT NULL',
            [$r['after']]
        );
        return ['question' => $r['after'], 'information' => $pinned
            ? get_string('newversionpinned', 'local_iacours')
            : get_string('newversion', 'local_iacours')];
    }

    /**
     * Tool: new book.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function create_book(array $a): array {
        $section = $this->content->section($a['section']);
        $name = $this->name($a['name']);
        $cmid = $this->content->create_activity('book', $section, $name, $this->html($a['description'] ?? null), []);
        foreach ($a['chapters'] as $c) {
            $this->content->add_chapter(
                $this->content->cm($cmid),
                $this->name($c['title']),
                $this->html($c['content']),
                $c['subchapter'] ?? false,
                false,
                null
            );
        }
        return $this->created('create_book', $cmid);
    }

    /**
     * Tool: new chapter.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function add_chapter(array $a): array {
        $cm = $this->activity_of_type($a['activity'], 'book');
        $title = $this->name($a['title']);
        $html = $this->html($a['content']);
        $id = $this->content->add_chapter($cm, $title, $html, $a['subchapter'] ?? false, true, $a['after'] ?? null);
        $this->log('add_chapter', "$cm->name: $title");
        return ['chapter' => $id, 'visible' => false];
    }

    /**
     * Tool: change a chapter.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function update_chapter(array $a): array {
        [$cm, $chapter] = $this->content->element('book_chapters', $a['chapter']);
        $fields = [];
        if (isset($a['title'])) {
            $fields['title'] = $this->name($a['title'], $chapter->title);
        }
        if (isset($a['content'])) {
            $fields += ['content' => $this->html($a['content'], $chapter->content), 'contentformat' => FORMAT_HTML];
        }
        $this->replace_fields('update_chapter', $cm, 'book_chapters', $chapter, $fields, "$cm->name: $chapter->title");
        return ['chapter' => $a['chapter'], 'information' => get_string('done_update_chapter', 'local_iacours')];
    }

    /**
     * Tool: new deck of flashcards.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function create_flashcards(array $a): array {
        global $DB;
        if (!$DB->record_exists('modules', ['name' => 'flashcard', 'visible' => 1])) {
            throw new tool_exception('noflashcards');
        }
        // Usual settings of the plugin: three decks, text on both sides.
        $settings = [
            'questionid' => 0, 'models' => 3, 'autodowngrade' => 0, 'decks' => 3, 'deck2_release' => 96, 'deck3_release' => 96,
            'deck4_release' => 96, 'deck1_delay' => 48, 'deck2_delay' => 96, 'deck3_delay' => 168, 'deck4_delay' => 336,
            'questionsmediatype' => 0, 'answersmediatype' => 0, 'audiostart' => 0, 'flipdeck' => 0,
            'custombackfileid' => 0, 'customfrontfileid' => 0, 'customemptyfileid' => 0, 'customreviewfileid' => 0,
            'customreviewedfileid' => 0, 'customreviewemptyfileid' => 0, 'completionallgood' => 0,
        ];
        $section = $this->content->section($a['section']);
        $name = $this->name($a['name']);
        $intro = $this->html($a['description'] ?? null);
        $cmid = $this->content->create_activity('flashcard', $section, $name, $intro, $settings);
        $this->insert_cards($cmid, $a['cards']);
        return $this->created('create_flashcards', $cmid);
    }

    /**
     * Adds cards to a deck.
     *
     * @param int $cmid course module id
     * @param array $cards
     */
    private function insert_cards(int $cmid, array $cards): void {
        foreach ($cards as $c) {
            $this->content->add_card($this->content->cm($cmid), $this->html($c['front']), $this->html($c['back']));
        }
    }

    /**
     * Tool: new cards in a deck.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function add_flashcards(array $a): array {
        $cm = $this->activity_of_type($a['activity'], 'flashcard');
        $this->insert_cards((int)$cm->id, $a['cards']);
        $this->log('add_flashcards', $cm->name);
        return ['activity' => (int)$cm->id, 'added' => count($a['cards'])];
    }

    /**
     * Tool: change a card.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function update_flashcard(array $a): array {
        [$cm, $card] = $this->content->element('flashcard_deckdata', $a['card']);
        $this->content->require_text($cm);
        $fields = [];
        foreach (['front' => 'questiontext', 'back' => 'answertext'] as $side => $field) {
            if (isset($a[$side])) {
                $fields[$field] = $this->html($a[$side], (string)$card->$field);
            }
        }
        $this->replace_fields('update_flashcard', $cm, 'flashcard_deckdata', $card, $fields, $cm->name);
        return ['card' => $a['card'], 'information' => get_string('done_update_flashcard', 'local_iacours')];
    }

    /**
     * Tool: change an H5P content.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function update_h5p(array $a): array {
        global $DB;
        $cm = $this->activity_of_type($a['activity'], 'hvp');
        $h5p = $DB->get_record('hvp', ['id' => $cm->instance], '*', MUST_EXIST);
        $fields = ['json_content' => h5p_editor::update($h5p->json_content, $a['changes'], $this->mask())];
        $this->replace_fields('update_h5p', $cm, 'hvp', $h5p, $fields, $cm->name);
        return ['activity' => (int)$cm->id, 'information' => get_string('done_update_h5p', 'local_iacours')];
    }

    /**
     * Tool: copy an activity.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function duplicate_activity(array $a): array {
        return $this->created('duplicate_activity', $this->content->duplicate($this->content->cm($a['activity'])));
    }

    /**
     * Finds an activity and checks its type.
     *
     * @param int $cmid course module id
     * @param string $type
     * @return \cm_info
     */
    private function activity_of_type(int $cmid, string $type): \cm_info {
        $cm = $this->content->cm($cmid);
        if ($cm->modname !== $type) {
            throw new tool_exception('wrongtype');
        }
        return $cm;
    }

    /**
     * Writes fields and keeps the old ones in the log.
     *
     * @param string $tool name of the tool
     * @param \cm_info $cm activity
     * @param string $table table name
     * @param \stdClass $record current values
     * @param array $fields values by field name
     * @param string $target name of the changed item
     */
    private function replace_fields(
        string $tool,
        \cm_info $cm,
        string $table,
        \stdClass $record,
        array $fields,
        string $target
    ): void {
        if (!$fields) {
            throw new tool_exception('nothingtochange');
        }
        $this->content->write_fields($cm, $table, (int)$record->id, $fields);
        $this->log($tool, $target, [
            'kind' => 'fields', 'activity' => (int)$cm->id, 'table' => $table, 'id' => (int)$record->id,
            'fields' => array_intersect_key((array)$record, $fields),
        ]);
    }

    /**
     * Tool: change an activity.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function update_activity(array $a): array {
        $cm = $this->content->cm($a['activity']);
        $before = $this->content->fields($cm);
        $fields = [];
        if (isset($a['name'])) {
            $fields['name'] = $this->name($a['name'], $before['name']);
        }
        if (isset($a['description'])) {
            $fields += ['intro' => $this->html($a['description'], $before['intro']), 'introformat' => FORMAT_HTML];
        }
        if (isset($a['content'])) {
            if ($cm->modname !== 'page') {
                throw new tool_exception('contentonlypage');
            }
            $fields += ['content' => $this->html($a['content'], $before['content']), 'contentformat' => FORMAT_HTML];
        }
        if (isset($a['url'])) {
            if ($cm->modname !== 'url') {
                throw new tool_exception('urlonlylink');
            }
            $fields['externalurl'] = $this->url($a['url']);
        }
        if (!$fields) {
            throw new tool_exception('nothingtochange');
        }
        $this->content->write_activity($cm, $fields);
        $this->log('update_activity', $cm->name, ['kind' => 'activity', 'id' => (int)$cm->id, 'fields' => $before]);
        return ['activity' => $a['activity'], 'information' => get_string('activityupdated', 'local_iacours')];
    }

    /**
     * Tool: move an activity.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function move_activity(array $a): array {
        $cm = $this->content->cm($a['activity']);
        $before = isset($a['before']) ? $this->content->cm($a['before']) : null;
        $this->content->move($cm, $this->content->section($a['section']), $before);
        $this->log('move_activity', $cm->name);
        return ['activity' => $a['activity'], 'section' => $a['section']];
    }

    /**
     * Tool: tracking of the class.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function track_class(array $a): array {
        $r = (new tracking($this->content->course))->class_overview();
        $this->log('track_class', $this->content->course->shortname);
        return $r;
    }

    /**
     * Tool: tracking of one student.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function track_student(array $a): array {
        $r = (new tracking($this->content->course))->student_detail($a['student']);
        $this->log('track_student', $a['student']);
        return $r;
    }

    /**
     * Tool: results of a quiz.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function analyse_quiz(array $a): array {
        $cm = $this->activity_of_type($a['activity'], 'quiz');
        $r = (new tracking($this->content->course))->quiz_analysis($cm);
        $this->log('analyse_quiz', $cm->name);
        return $r;
    }

    /**
     * Tool: show or hide an item.
     *
     * @param array $a arguments of the tool
     * @return array
     */
    private function set_visibility(array $a): array {
        if (count(array_intersect_key($a, array_flip(['activity', 'section', 'chapter']))) !== 1) {
            throw new tool_exception('onetarget');
        }
        if (isset($a['chapter'])) {
            [$cm, $chapter] = $this->content->element('book_chapters', $a['chapter']);
            $fields = ['hidden' => (int)!$a['visible']];
            $this->replace_fields('set_visibility', $cm, 'book_chapters', $chapter, $fields, "$cm->name: $chapter->title");
            return ['visible' => $a['visible']];
        }
        if (isset($a['activity'])) {
            $cm = $this->content->cm($a['activity']);
            $before = ['kind' => 'activity_visibility', 'id' => (int)$cm->id, 'visible' => (bool)$cm->visible];
            $target = $cm->name;
            $this->content->show_activity($cm, $a['visible']);
        } else {
            $section = $this->content->section($a['section']);
            $before = ['kind' => 'section_visibility', 'id' => (int)$section->id, 'visible' => (bool)$section->visible];
            $target = get_section_name($this->content->course, $section);
            $this->content->write_section($section, ['visible' => (int)$a['visible']]);
        }
        $this->log('set_visibility', $target, $before);
        return ['visible' => $a['visible']];
    }
}
