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
 * Questions.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');

/**
 * Reads and writes questions through the Moodle XML format, the only one shared by all question types.
 *
 * A change creates a new version: the old one stays in Moodle.
 */
class question_editor {
    /** @var string[] fields of a STACK tree node: name for the AI, then name in the XML */
    private const NODE = [
        'description' => 'description', 'test' => 'answertest', 'student_answer' => 'sans', 'expected_answer' => 'tans',
        'options' => 'testoptions', 'score_if_true' => 'truescore', 'score_if_false' => 'falsescore',
        'next_if_true' => 'truenextnode', 'next_if_false' => 'falsenextnode',
    ];
    /** @var string[] HTML fields of a node */
    private const NODE_HTML = ['feedback_if_true' => 'truefeedback', 'feedback_if_false' => 'falsefeedback'];
    /** @var string[] fields whose value is Maxima code */
    private const NODE_CAS = ['sans', 'tans', 'testoptions', 'truescore', 'falsescore', 'truepenalty', 'falsepenalty'];
    /** @var string[] other texts of a STACK question */
    private const STACK_TEXTS = ['specific_feedback' => 'specificfeedback', 'note' => 'questionnote'];

    /** @var string[] accepted answer tests */
    public const ANSWER_TESTS = [
        'AlgEquiv', 'EqualComAss', 'CasEqual', 'SameType', 'FacForm', 'Expanded', 'NumRelative', 'NumAbsolute', 'NumSigFigs',
        'UnitsRelative', 'UnitsAbsolute', 'UnitsSigFigs', 'UnitsStrictRelative', 'UnitsStrictAbsolute',
    ];
    /** @var string[] accepted input types */
    public const INPUTS = ['algebraic', 'numerical', 'units', 'boolean', 'matrix', 'equiv'];

    /** @var \context_course course context */
    private \context_course $context;

    /**
     * Prepares the editor for a course.
     *
     * @param \stdClass $course course record
     * @param name_mask $mask names of the course
     */
    public function __construct(
        /** @var \stdClass course record */
        private readonly \stdClass $course,
        /** @var name_mask names of the course */
        private readonly name_mask $mask
    ) {
        $this->context = \context_course::instance($course->id);
    }

    /**
     * Loads a question of the course, in its latest version.
     *
     * @param int $id identifier
     * @return \stdClass
     */
    private function load(int $id): \stdClass {
        global $DB;
        $context = $DB->get_field_sql(
            'SELECT c.contextid FROM {question_versions} v JOIN {question_bank_entries} e ON e.id = v.questionbankentryid
               JOIN {question_categories} c ON c.id = e.questioncategoryid WHERE v.questionid = ?',
            [$id]
        );
        $course = $context ? \context::instance_by_id($context)->get_course_context(false) : false;
        if (!$course || $course->id != $this->context->id) {
            throw new tool_exception('noquestion');
        }
        $latest = $DB->get_field_sql(
            'SELECT v.questionid FROM {question_versions} v
               JOIN {question_versions} w ON w.questionbankentryid = v.questionbankentryid
              WHERE w.questionid = ? ORDER BY v.version DESC',
            [$id],
            IGNORE_MULTIPLE
        );
        \question_bank::notify_question_edited($latest);
        $question = \question_bank::load_question_data($latest);
        question_require_capability_on($question, 'view');
        return $question;
    }

    /**
     * Question in the Moodle XML format.
     *
     * @param \stdClass $question
     * @return \DOMDocument
     */
    private function xml(\stdClass $question): \DOMDocument {
        $format = new \qformat_xml();
        $doc = new \DOMDocument();
        $doc->preserveWhiteSpace = false;
        $doc->loadXML('<?xml version="1.0" encoding="UTF-8"?><quiz>' . $format->writequestion($question) . '</quiz>', LIBXML_NONET);
        return $doc;
    }

    /**
     * First child element with this name.
     *
     * @param \DOMElement $parent
     * @param string $name
     * @return \DOMElement|null
     */
    private static function child(\DOMElement $parent, string $name): ?\DOMElement {
        foreach ($parent->childNodes as $n) {
            if ($n instanceof \DOMElement && $n->tagName === $name) {
                return $n;
            }
        }
        return null;
    }

    /**
     * Child elements with this name.
     *
     * @param \DOMElement $parent
     * @param string $name
     * @return array
     */
    private static function children(\DOMElement $parent, string $name): array {
        return array_values(array_filter(
            iterator_to_array($parent->childNodes),
            fn($n) => $n instanceof \DOMElement && $n->tagName === $name
        ));
    }

    /**
     * Reads a field, whether or not it contains a text tag.
     *
     * @param \DOMElement $parent
     * @param string $name
     * @return string
     */
    private static function value_of(\DOMElement $parent, string $name): string {
        $n = self::child($parent, $name);
        return $n ? trim((self::child($n, 'text') ?? $n)->textContent) : '';
    }

    /**
     * Writes a field.
     *
     * @param \DOMElement $parent
     * @param string $name
     * @param string $value
     * @param bool $html HTML text
     */
    private static function write(\DOMElement $parent, string $name, string $value, bool $html = false): void {
        $doc = $parent->ownerDocument;
        $n = self::child($parent, $name) ?? $parent->appendChild($doc->createElement($name));
        $target = self::child($n, 'text');
        if ($html) {
            $n->setAttribute('format', 'html');
            $target ??= $n->insertBefore($doc->createElement('text'), $n->firstChild);
        }
        $target ??= $n;
        $target->textContent = '';
        // The Moodle XML reader can lose a space between two entities: CDATA avoids entities.
        $target->appendChild(preg_match('/[<&]/', $value) && !str_contains($value, ']]>')
            ? $doc->createCDATASection($value)
            : $doc->createTextNode($value));
    }

    /**
     * Element of the question.
     *
     * @param \DOMDocument $doc
     * @return \DOMElement
     */
    private static function root(\DOMDocument $doc): \DOMElement {
        return $doc->getElementsByTagName('question')->item(0);
    }

    /**
     * Whole question, as shown to the AI.
     *
     * @param int $id identifier
     * @return array
     */
    public function read(int $id): array {
        $question = $this->load($id);
        $q = self::root($this->xml($question));
        $text = fn(\DOMElement $e, string $n) => html_cleaner::protect(self::value_of($e, $n));
        $r = [
            'question' => (int)$question->id,
            'type' => $question->qtype,
            'name' => self::value_of($q, 'name'),
            'questiontext' => $text($q, 'questiontext'),
            'explanation' => $text($q, 'generalfeedback'),
        ];
        if ($question->qtype !== 'stack') {
            foreach (self::children($q, 'answer') as $a) {
                $r['answers'][] = array_filter([
                    'text' => $text($a, 'text'),
                    'percentage' => (float)$a->getAttribute('fraction'),
                    'tolerance' => self::value_of($a, 'tolerance'),
                    'feedback' => $text($a, 'feedback'),
                ], fn($v) => $v !== '');
            }
            return $r;
        }
        $r['variables'] = self::value_of($q, 'questionvariables');
        foreach (self::STACK_TEXTS as $name => $tag) {
            $r[$name] = $text($q, $tag);
        }
        foreach (self::children($q, 'input') as $e) {
            $r['inputs'][] = [
                'input' => self::value_of($e, 'name'),
                'type' => self::value_of($e, 'type'),
                'expected_answer' => self::value_of($e, 'tans'),
            ];
        }
        foreach (self::children($q, 'prt') as $tree) {
            $nodes = [];
            foreach (self::children($tree, 'node') as $n) {
                $node = ['node' => self::value_of($n, 'name')];
                foreach (self::NODE as $name => $tag) {
                    $node[$name] = self::value_of($n, $tag);
                }
                foreach (self::NODE_HTML as $name => $tag) {
                    $node[$name] = $text($n, $tag);
                }
                $nodes[] = $node;
            }
            $r['trees'][] = [
                'tree' => self::value_of($tree, 'name'), 'points' => self::value_of($tree, 'value'),
                'variables' => self::value_of($tree, 'feedbackvariables'), 'nodes' => $nodes,
            ];
        }
        $r['deployed_variants'] = count(self::children($q, 'deployedseed'));
        return $r;
    }

    /**
     * Questions of the bank of the course and of its quizzes, by category.
     *
     * @return array
     */
    public function bank(): array {
        global $DB;
        $contexts = array_merge([$this->context->id], array_keys($this->context->get_child_contexts()));
        [$sql, $params] = $DB->get_in_or_equal($contexts);
        $records = $DB->get_records_sql(
            "SELECT q.id, q.name, q.qtype, c.id AS category, c.name AS categoryname, c.contextid
               FROM {question} q
               JOIN {question_versions} v ON v.questionid = q.id
               JOIN {question_bank_entries} e ON e.id = v.questionbankentryid
               JOIN {question_categories} c ON c.id = e.questioncategoryid
              WHERE c.contextid $sql AND q.parent = 0 AND v.version = (
                    SELECT MAX(w.version) FROM {question_versions} w WHERE w.questionbankentryid = e.id AND w.status <> 'hidden')
           ORDER BY c.contextid, c.id, q.name, q.id",
            $params
        );
        $categories = [];
        foreach ($records as $l) {
            if (!has_capability('moodle/question:viewall', \context::instance_by_id($l->contextid))) {
                continue;
            }
            $categories[$l->category] ??= ['category' => (int)$l->category, 'name' => $l->categoryname, 'questions' => []];
            $categories[$l->category]['questions'][] = ['question' => (int)$l->id, 'type' => $l->qtype, 'name' => $l->name];
        }
        return array_values($categories);
    }

    /**
     * Category of the question bank of the course.
     *
     * @param int $id identifier
     * @return \stdClass
     */
    public function category(int $id): \stdClass {
        global $DB;
        $category = $DB->get_record('question_categories', ['id' => $id]);
        $course = $category ? \context::instance_by_id($category->contextid)->get_course_context(false) : false;
        if (!$course || $course->id != $this->context->id || !$category->parent) {
            throw new tool_exception('nocategory');
        }
        return $category;
    }

    /**
     * Prepares a text; in a STACK question, also checks its calculations and blocks.
     *
     * @param string $new text written by the AI
     * @param string $old current text of the item
     * @param bool $stack whether it belongs to a STACK question
     * @param array $codes Maxima code already in the question
     * @return string
     */
    private function text(string $new, string $old, bool $stack, array $codes = []): string {
        if ($stack) {
            cas_checker::check_blocks($new);
            $expressions = cas_checker::in_text($new);
            cas_checker::check($expressions, $codes);
            foreach (array_diff($expressions, cas_checker::in_text($this->mask->mask($old))) as $expression) {
                if (preg_match('~<[a-z/!?]~i', $expression)) {
                    throw new tool_exception('spaceafterless');
                }
            }
        }
        $this->mask->compare($this->mask->mask(html_cleaner::protect($old)), $new);
        return html_cleaner::prepare($new, $old, $this->mask, $stack);
    }

    /**
     * Maxima code, with the names restored.
     *
     * @param string $new text written by the AI
     * @param string $old current text of the item
     * @param array $codes Maxima code already in the question
     * @return string
     */
    private function code(string $new, string $old, array $codes): string {
        $code = $this->mask->unmask($new, $old);
        cas_checker::check([$code], $codes);
        return $code;
    }

    /**
     * All the Maxima code of a question.
     *
     * @param \DOMElement $q
     * @return array
     */
    private static function codes(\DOMElement $q): array {
        $codes = [];
        foreach ($q->getElementsByTagName('*') as $n) {
            if (in_array($n->tagName, array_merge(self::NODE_CAS, ['questionvariables', 'feedbackvariables']))) {
                $codes[] = (self::child($n, 'text') ?? $n)->textContent;
            } else if ($n->tagName === 'text') {
                $codes = array_merge($codes, cas_checker::in_text($n->textContent));
            }
        }
        return $codes;
    }

    /**
     * Creates a new version of the question.
     *
     * @param int $id identifier
     * @param array $a arguments of the tool
     * @return array old and new identifiers, and name of the question
     */
    public function update(int $id, array $a): array {
        $question = $this->load($id);
        question_require_capability_on($question, 'edit');
        $doc = $this->xml($question);
        $q = self::root($doc);
        $stack = $question->qtype === 'stack';
        $codes = $stack ? self::codes($q) : [];

        if (isset($a['name'])) {
            self::write($q, 'name', $this->mask->unmask(clean_param($a['name'], PARAM_TEXT), $question->name));
        }
        $texts = ['questiontext' => 'questiontext', 'explanation' => 'generalfeedback'] + ($stack ? self::STACK_TEXTS : []);
        foreach ($texts as $name => $tag) {
            if (isset($a[$name])) {
                self::write($q, $tag, $this->text($a[$name], self::value_of($q, $tag), $stack, $codes), true);
            }
        }
        if ($stack) {
            $this->update_stack($q, $a, $codes);
        } else if (array_intersect_key($a, array_flip(['variables', 'inputs', 'nodes', 'specific_feedback', 'note']))) {
            throw new tool_exception('stackonly');
        }
        if (isset($a['answers'])) {
            if (!in_array($question->qtype, ['multichoice', 'numerical'])) {
                throw new tool_exception('answersnotreplaceable');
            }
            $this->replace_answers($q, $a['answers'], $question->qtype);
        }
        $before = $stack ? $this->try_out((int)$question->id) : null;
        $newid = $this->import_version($question, $doc);
        if ($stack) {
            $after = $this->try_out($newid);
            if ($after['errors'] !== '' && $before['errors'] === '') {
                throw new tool_exception('questionbroken', $after['errors']);
            }
            if ($before['correct'] && !$after['correct']) {
                throw new tool_exception('expectedanswerlost');
            }
        }
        return ['before' => (int)$question->id, 'after' => $newid, 'name' => self::value_of($q, 'name')];
    }

    /**
     * Changes the parts of a STACK question.
     *
     * @param \DOMElement $q
     * @param array $a arguments of the tool
     * @param array $codes Maxima code already in the question
     */
    private function update_stack(\DOMElement $q, array $a, array $codes): void {
        if (isset($a['variables'])) {
            $old = self::value_of($q, 'questionvariables');
            self::write($q, 'questionvariables', $this->code($a['variables'], $old, $codes));
        }
        foreach ($a['inputs'] ?? [] as $e) {
            $target = self::find(self::children($q, 'input'), $e['input']);
            if (isset($e['type'])) {
                self::write($target, 'type', $e['type']);
            }
            if (isset($e['expected_answer'])) {
                self::write($target, 'tans', $this->code($e['expected_answer'], self::value_of($target, 'tans'), $codes));
            }
        }
        foreach ($a['nodes'] ?? [] as $n) {
            $target = self::find(self::children(self::find(self::children($q, 'prt'), $n['tree']), 'node'), $n['node']);
            foreach (self::NODE as $name => $tag) {
                if (!isset($n[$name])) {
                    continue;
                }
                $old = self::value_of($target, $tag);
                $value = match (true) {
                    in_array($tag, self::NODE_CAS) => $this->code($n[$name], $old, $codes),
                    str_ends_with($tag, 'nextnode') => (string)clean_param($n[$name], PARAM_INT),
                    default => $this->mask->unmask(clean_param($n[$name], PARAM_TEXT), $old),
                };
                self::write($target, $tag, $value);
            }
            foreach (self::NODE_HTML as $name => $tag) {
                if (isset($n[$name])) {
                    self::write($target, $tag, $this->text($n[$name], self::value_of($target, $tag), true, $codes), true);
                }
            }
        }
    }

    /**
     * Finds an input, a tree or a node by its name.
     *
     * @param array $elements
     * @param string $name
     * @return \DOMElement
     */
    private static function find(array $elements, string $name): \DOMElement {
        foreach ($elements as $e) {
            if (self::value_of($e, 'name') === $name) {
                return $e;
            }
        }
        throw new tool_exception('unknownstackpart');
    }

    /**
     * Replaces all the answers of a question.
     *
     * @param \DOMElement $q
     * @param array $answers answers written by the AI
     * @param string $type
     */
    private function replace_answers(\DOMElement $q, array $answers, string $type): void {
        $doc = $q->ownerDocument;
        $oldanswers = self::children($q, 'answer');
        $old = implode("\n", array_map(fn($a) => self::value_of($a, 'text') . "\n" . self::value_of($a, 'feedback'), $oldanswers));
        if (str_contains($old, '@@PLUGINFILE@@')) {
            throw new tool_exception('answerswithimages');
        }
        foreach ($oldanswers as $a) {
            $q->removeChild($a);
        }
        if ($type === 'numerical') {
            if (count($answers) !== 1 || !isset($answers[0]['value'])) {
                throw new tool_exception('numericalanswer');
            }
            $a = $q->appendChild($doc->createElement('answer'));
            $a->setAttribute('fraction', '100');
            self::write($a, 'text', (string)$answers[0]['value']);
            self::write($a, 'feedback', $this->text($answers[0]['feedback'] ?? '', $old, false), true);
            self::write($a, 'tolerance', (string)($answers[0]['tolerance'] ?? 0));
            return;
        }
        $parts = self::fractions(array_map(fn($r) => $r['correct'] ?? false, $answers));
        foreach ($answers as $i => $r) {
            $a = $q->appendChild($doc->createElement('answer'));
            $a->setAttribute('fraction', (string)round($parts[$i] * 100, 5));
            $a->setAttribute('format', 'html');
            self::write($a, 'text', $this->text($r['text'] ?? '', $old, false));
            self::write($a, 'feedback', $this->text($r['feedback'] ?? '', $old, false), true);
        }
        self::write($q, 'single', count(array_filter($parts, fn($p) => $p > 0)) === 1 ? 'true' : 'false');
    }

    /**
     * Fraction of the mark of each answer. With several correct answers, a wrong choice removes points.
     *
     * @param array $flags whether each answer is correct
     * @return array
     */
    public static function fractions(array $flags): array {
        $right = count(array_filter($flags));
        $wrong = count($flags) - $right;
        if (!$right || !$wrong) {
            throw new tool_exception('multichoiceanswers');
        }
        return array_map(fn($c) => $c ? 1 / $right : ($right === 1 ? 0 : -1 / $wrong), $flags);
    }

    /**
     * Saves the XML as a new version of the question.
     *
     * @param \stdClass $question
     * @param \DOMDocument $doc
     * @return int question id
     */
    private function import_version(\stdClass $question, \DOMDocument $doc): int {
        global $PAGE;
        if (!class_exists('\qbank_importasversion\importer')) {
            throw new tool_exception('noimporter');
        }
        $PAGE->set_pagetype('question-bank-importasversion-import');
        $format = $this->format();
        $result = \qbank_importasversion\importer::import_file(
            $format,
            \question_bank::load_question($question->id),
            $this->write_file($doc),
            true,
            false
        );
        if ($result !== true && !empty($result->error)) {
            throw new tool_exception('questionrefused', self::plain($result->error));
        }
        if (empty($format->questionids)) {
            throw new tool_exception('questionrefused');
        }
        return (int)end($format->questionids);
    }

    /**
     * Moodle XML format for this course.
     *
     * @return \qformat_xml
     */
    private function format(): \qformat_xml {
        $format = new \qformat_xml();
        $format->displayprogress = false;
        $format->setCourse($this->course);
        $format->setContexts([$this->context]);
        return $format;
    }

    /**
     * Writes the XML to a temporary file.
     *
     * @param \DOMDocument $doc
     * @return string path of the file
     */
    private function write_file(\DOMDocument $doc): string {
        $path = make_request_directory() . '/question.xml';
        file_put_contents($path, $doc->saveXML());
        return $path;
    }

    /**
     * Short plain text of an HTML message.
     *
     * @param string $html HTML text
     * @return string
     */
    private static function plain(string $html): string {
        return shorten_text(trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', $html)))), 800, true);
    }

    /**
     * Restores an older version by copying it as the latest one.
     *
     * @param int $id identifier
     */
    public function restore_version(int $id): void {
        $question = \question_bank::load_question_data($id);
        $this->load($id);
        question_require_capability_on($question, 'edit');
        $this->import_version($question, $this->xml($question));
    }

    /**
     * Creates a STACK question.
     *
     * @param \stdClass $category question category
     * @param array $q
     * @param float $points maximum mark
     * @return int question id
     */
    public function create_stack(\stdClass $category, array $q, float $points): int {
        global $PAGE;
        require_capability('moodle/question:add', \context::instance_by_id($category->contextid));
        if (!\question_bank::is_qtype_installed('stack')) {
            throw new tool_exception('nostack');
        }
        if (empty($q['inputs'])) {
            throw new tool_exception('stackneedsinput');
        }
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $e = $doc->appendChild($doc->createElement('quiz'))->appendChild($doc->createElement('question'));
        $e->setAttribute('type', 'stack');
        $name = $e->appendChild($doc->createElement('name'));
        $name->appendChild($doc->createElement('text'));
        self::write($e, 'name', $this->mask->unmask(clean_param($q['name'], PARAM_TEXT)));

        $questiontext = $q['questiontext'];
        $feedback = '';
        foreach ($q['inputs'] as $i => $input) {
            $id = $input['input'];
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9]{0,17}$/', $id)) {
                throw new tool_exception('badinputname');
            }
            if (!str_contains($questiontext, "[[input:$id]]")) {
                $questiontext .= "<p>[[input:$id]]</p>";
            }
            if (!str_contains($questiontext, "[[validation:$id]]")) {
                $questiontext .= "<div>[[validation:$id]]</div>";
            }
            $feedback .= '[[feedback:prt' . ($i + 1) . ']]';
        }
        self::write($e, 'questiontext', $this->text($questiontext, '', true), true);
        self::write($e, 'generalfeedback', $this->text($q['explanation'] ?? '', '', true), true);
        self::write($e, 'defaultgrade', (string)$points);
        self::write($e, 'penalty', '0.1');
        self::write($e, 'hidden', '0');
        $variables = $e->appendChild($doc->createElement('questionvariables'));
        $variables->appendChild($doc->createElement('text'));
        self::write($e, 'questionvariables', $this->code($q['variables'] ?? '', '', []));
        self::write($e, 'specificfeedback', $feedback, true);
        self::write($e, 'questionnote', $this->text($q['note'] ?? '', '', true), true);
        self::write($e, 'prtcorrect', get_string('stackcorrect', 'local_iacours'), true);
        self::write($e, 'prtpartiallycorrect', get_string('stackpartial', 'local_iacours'), true);
        self::write($e, 'prtincorrect', get_string('stackwrong', 'local_iacours'), true);
        foreach ($q['inputs'] as $i => $input) {
            $this->add_input($e, $input, 'prt' . ($i + 1));
        }

        $PAGE->set_pagetype('question-bank-importasversion-import');
        $format = $this->format();
        $format->setCategory($category);
        $format->setContexts([\context::instance_by_id($category->contextid)]);
        $format->setFilename($this->write_file($doc));
        $format->setCatfromfile(false);
        $format->setContextfromfile(false);
        $format->setStoponerror(true);
        ob_start();
        $ok = $format->importpreprocess() && $format->importprocess();
        $output = ob_get_clean();
        if (!$ok || empty($format->questionids)) {
            $problem = '';
            foreach ($format->readquestions([$doc->saveXML()]) ?: [] as $imported) {
                $problem .= $imported->validationerrors ?? '';
            }
            throw new tool_exception('stackrefused', self::plain($problem ?: $output));
        }
        $id = (int)end($format->questionids);
        $trial = $this->try_out($id);
        if ($trial['errors'] !== '' || !$trial['correct']) {
            throw new tool_exception('stacknotworking', $trial['errors']);
        }
        return $id;
    }

    /**
     * Adds an input and its response tree.
     *
     * @param \DOMElement $q
     * @param array $input input written by the AI
     * @param string $tree name of the response tree
     */
    private function add_input(\DOMElement $q, array $input, string $tree): void {
        $doc = $q->ownerDocument;
        $expected = $this->code($input['expected_answer'], '', []);
        $i = $q->appendChild($doc->createElement('input'));
        $fields = [
            'name' => $input['input'], 'type' => $input['type'] ?? 'algebraic', 'tans' => $expected, 'boxsize' => '15',
            'strictsyntax' => '1', 'insertstars' => '0', 'syntaxhint' => '', 'syntaxattribute' => '0', 'forbidwords' => '',
            'allowwords' => '', 'forbidfloat' => '0', 'requirelowestterms' => '0', 'checkanswertype' => '0', 'mustverify' => '1',
            'showvalidation' => '1', 'options' => '',
        ];
        foreach ($fields as $name => $value) {
            self::write($i, $name, $value);
        }
        $p = $q->appendChild($doc->createElement('prt'));
        foreach (['name' => $tree, 'value' => '1.0000000', 'autosimplify' => '1', 'feedbackstyle' => '1'] as $name => $value) {
            self::write($p, $name, $value);
        }
        $p->appendChild($doc->createElement('feedbackvariables'))->appendChild($doc->createElement('text'));
        $n = $p->appendChild($doc->createElement('node'));
        $fields = [
            'name' => '0', 'description' => '', 'answertest' => $input['test'] ?? 'AlgEquiv', 'sans' => $input['input'],
            'tans' => $expected, 'testoptions' => $this->code($input['options'] ?? '', '', []), 'quiet' => '0',
            'truescoremode' => '=', 'truescore' => '1', 'truepenalty' => '', 'truenextnode' => '-1',
            'trueanswernote' => "$tree-1-T", 'falsescoremode' => '=', 'falsescore' => '0', 'falsepenalty' => '',
            'falsenextnode' => '-1', 'falseanswernote' => "$tree-1-F",
        ];
        foreach ($fields as $name => $value) {
            self::write($n, $name, $value);
        }
        self::write($n, 'truefeedback', '', true);
        self::write($n, 'falsefeedback', $this->text($input['feedback_if_false'] ?? '', '', true), true);
    }

    /**
     * Runs the question for a few variants and grades the expected answer.
     *
     * @param int $id identifier
     * @return array errors found, and whether the expected answer gets full marks
     */
    private function try_out(int $id): array {
        $previous = (int)ini_get('max_execution_time');
        $limit = function_exists('set_time_limit') && ($previous <= 0 || $previous > 10);
        if ($limit) {
            set_time_limit(10);
        }
        try {
            \question_bank::notify_question_edited($id);
            $correct = true;
            foreach ([1, 2, 3] as $seed) {
                try {
                    $question = \question_bank::load_question($id);
                    $trial = \question_engine::make_questions_usage_by_activity('local_iacours', $this->context);
                    $trial->set_preferred_behaviour('deferredfeedback');
                    $slot = $trial->add_question($question, 1);
                    $trial->start_question($slot, min($seed, $question->get_num_variants()));
                    if ($question->runtimeerrors) {
                        return ['errors' => self::plain(implode(' ', array_keys($question->runtimeerrors))), 'correct' => false];
                    }
                    $answer = $question->get_correct_response();
                    $correct = $correct && $answer && $question->grade_response($answer)[0] > 0.999;
                } catch (\Throwable $e) {
                    $reference = bin2hex(random_bytes(4));
                    // phpcs:ignore moodle.PHP.ForbiddenFunctions.FoundWithAlternative
                    error_log("local_iacours stack $reference: " . get_class($e) . ' ' . $e->getFile() . ':' . $e->getLine());
                    return ['errors' => get_string('servererror', 'local_iacours', $reference), 'correct' => false];
                }
            }
            return ['errors' => '', 'correct' => $correct];
        } finally {
            if ($limit) {
                set_time_limit($previous);
            }
        }
    }
}
