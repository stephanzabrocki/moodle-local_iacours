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
 * Tracking of students by codes.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/**
 * Read-only tracking of students by codes. This option is off by default.
 *
 * The AI receives progress and scores, never an answer, a file or a message.
 */
class tracking {
    /** @var int below this number, progress alone would make it too easy to recognise someone */
    private const MIN_STUDENTS = 5;
    /** @var string no vowel and no ambiguous digit, so that no word is formed */
    private const LETTERS = 'BCDFGHJKLMNPQRSTVWXZ23456789';

    /** @var \context_course course context */
    private \context_course $context;

    /**
     * Prepares the tracking of a course.
     *
     * @param \stdClass $course course record
     */
    public function __construct(
        /** @var \stdClass course record */
        private readonly \stdClass $course
    ) {
        $this->context = \context_course::instance($course->id);
    }

    /**
     * Whether the option is open on the site.
     *
     * @return bool
     */
    public static function is_allowed(): bool {
        return (bool)get_config('local_iacours', 'tracking');
    }

    /**
     * Active students of the course and their codes.
     *
     * @return array codes by user id, sorted by code
     */
    public function codes(): array {
        global $DB;
        require_capability('moodle/grade:viewall', $this->context);
        require_capability('moodle/course:viewparticipants', $this->context);
        require_capability('moodle/site:accessallgroups', $this->context);
        $enrolled = get_enrolled_users($this->context, 'mod/quiz:attempt', 0, 'u.id', null, 0, 0, true);
        $teachers = get_users_by_capability($this->context, 'moodle/course:manageactivities', 'u.id');
        $enrolled = array_diff_key($enrolled, $teachers);
        $known = $DB->get_records_menu('local_iacours_alias', ['courseid' => $this->course->id], '', 'userid, code');
        foreach (array_diff_key($enrolled, $known) as $userid => $unused) {
            do {
                $code = 'ETU-';
                for ($i = 0; $i < 4; $i++) {
                    $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
                }
            } while (in_array($code, $known, true));
            $known[$userid] = $code;
            $DB->insert_record('local_iacours_alias', (object)[
                'courseid' => $this->course->id, 'userid' => $userid, 'code' => $code,
            ]);
        }
        $codes = array_intersect_key($known, $enrolled);
        asort($codes);
        return $codes;
    }

    /**
     * Codes, if the class is large enough to show them to the AI.
     *
     * @return array codes by user id
     */
    private function codes_for_ai(): array {
        $codes = $this->codes();
        if (count($codes) < self::MIN_STUDENTS) {
            throw new tool_exception('fewstudents', '', self::MIN_STUDENTS);
        }
        return $codes;
    }

    /**
     * Tracked activities: those with completion enabled.
     *
     * @return array
     */
    private function activities(): array {
        return array_filter(
            (new \completion_info($this->course))->get_activities(),
            fn($cm) => $cm->visible && !$cm->deletioninprogress
        );
    }

    /**
     * Completion states.
     *
     * @param array $activities
     * @return array states by activity, then by student
     */
    private function completions(array $activities): array {
        global $DB;
        $done = [];
        if ($activities) {
            [$sql, $params] = $DB->get_in_or_equal(array_keys($activities));
            $records = $DB->get_recordset_select(
                'course_modules_completion',
                "coursemoduleid $sql",
                $params,
                '',
                'id, coursemoduleid, userid, completionstate'
            );
            foreach ($records as $l) {
                $done[$l->coursemoduleid][$l->userid] = (int)$l->completionstate;
            }
            $records->close();
        }
        return $done;
    }

    /**
     * Visible quizzes of the course.
     *
     * @return array
     */
    private function quizzes(): array {
        $quizzes = get_fast_modinfo($this->course)->get_instances_of('quiz');
        return array_filter($quizzes, fn($cm) => $cm->visible && !$cm->deletioninprogress);
    }

    /**
     * Scores in percent.
     *
     * @return array scores by quiz, then by student
     */
    private function scores(): array {
        global $DB;
        $scores = [];
        $records = $DB->get_records_sql(
            'SELECT g.id, g.quiz, g.userid, g.grade AS points, q.grade AS maximum
               FROM {quiz_grades} g JOIN {quiz} q ON q.id = g.quiz
              WHERE q.course = ? AND q.grade > 0',
            [$this->course->id]
        );
        // A practice quiz without a grade has no row in quiz_grades: its best attempt is used instead.
        $attempts = $DB->get_records_sql(
            "SELECT MIN(a.id) AS id, a.quiz, a.userid, MAX(a.sumgrades) AS points, q.sumgrades AS maximum
               FROM {quiz_attempts} a JOIN {quiz} q ON q.id = a.quiz
              WHERE q.course = ? AND q.grade = 0 AND q.sumgrades > 0 AND a.preview = 0 AND a.state = 'finished'
                    AND a.sumgrades IS NOT NULL
           GROUP BY a.quiz, a.userid, q.sumgrades",
            [$this->course->id]
        );
        foreach (array_merge($records, $attempts) as $l) {
            $scores[$l->quiz][$l->userid] = round(100 * $l->points / $l->maximum);
        }
        return $scores;
    }

    /**
     * Overview: one line per student.
     *
     * @return array
     */
    public function class_overview(): array {
        global $DB;
        $codes = $this->codes_for_ai();
        $activities = $this->activities();
        $done = $this->completions($activities);
        $scores = $this->scores();
        $quizzes = $this->quizzes();
        $visits = $DB->get_records_menu('user_lastaccess', ['courseid' => $this->course->id], '', 'userid, timeaccess');
        $students = [];
        foreach ($codes as $userid => $code) {
            $own = array_map(fn($id) => $scores[$id][$userid] ?? null, array_keys($quizzes));
            $own = array_filter($own, fn($s) => $s !== null);
            $students[] = [
                'student' => $code,
                // The day only: an exact time would help to recognise someone.
                'last_visit' => empty($visits[$userid]) ? 'never' : userdate($visits[$userid], '%Y-%m-%d'),
                'activities_done' => count(array_filter(array_keys($activities), fn($id) => !empty($done[$id][$userid]))),
                'quizzes_done' => count($own),
                'average_score_percent' => $own ? round(array_sum($own) / count($own)) : null,
            ];
        }
        return ['tracked_activities' => count($activities), 'quizzes' => count($quizzes), 'students' => $students];
    }

    /**
     * Detail of one student, activity by activity.
     *
     * @param string $code
     * @return array
     */
    public function student_detail(string $code): array {
        global $DB;
        $userid = array_search($code, $this->codes_for_ai(), true);
        if ($userid === false) {
            throw new tool_exception('nostudentcode');
        }
        $activities = $this->activities();
        $done = $this->completions($activities);
        $scores = $this->scores();
        $r = ['student' => $code, 'activities' => [], 'quizzes' => []];
        foreach ($activities as $cm) {
            $r['activities'][] = ['activity' => (int)$cm->id, 'name' => $cm->name, 'done' => !empty($done[$cm->id][$userid])];
        }
        foreach ($this->quizzes() as $id => $cm) {
            $r['quizzes'][] = [
                'activity' => (int)$cm->id,
                'name' => $cm->name,
                'attempts' => $DB->count_records('quiz_attempts', ['quiz' => $id, 'userid' => $userid, 'preview' => 0]),
                'score_percent' => $scores[$id][$userid] ?? null,
            ];
        }
        return $r;
    }

    /**
     * Success rate of each question of a quiz, on the last finished attempt of each student.
     *
     * @param \cm_info $cm activity
     * @return array
     */
    public function quiz_analysis(\cm_info $cm): array {
        global $DB;
        $codes = $this->codes_for_ai();
        require_capability('mod/quiz:viewreports', $cm->context);
        $records = $DB->get_recordset_sql(
            "SELECT qa.id, qa.slot, qa.questionid, quiza.userid, q.name, q.qtype, s.fraction
               FROM {quiz_attempts} quiza
               JOIN {question_attempts} qa ON qa.questionusageid = quiza.uniqueid
               JOIN {question} q ON q.id = qa.questionid
               JOIN {question_attempt_steps} s ON s.questionattemptid = qa.id AND s.sequencenumber = (
                    SELECT MAX(t.sequencenumber) FROM {question_attempt_steps} t WHERE t.questionattemptid = qa.id)
              WHERE quiza.quiz = ? AND quiza.preview = 0 AND quiza.state = 'finished' AND quiza.attempt = (
                    SELECT MAX(b.attempt) FROM {quiz_attempts} b
                     WHERE b.quiz = quiza.quiz AND b.userid = quiza.userid AND b.preview = 0 AND b.state = 'finished')
           ORDER BY qa.slot, qa.questionid",
            [$cm->instance]
        );
        $questions = [];
        $participants = [];
        foreach ($records as $l) {
            if (!isset($codes[$l->userid])) {
                continue;
            }
            $participants[$l->userid] = true;
            $q = &$questions[$l->questionid];
            $q ??= [
                'question' => (int)$l->questionid, 'type' => $l->qtype, 'name' => $l->name, 'answers' => 0, 'sum' => 0.0,
                'students_failing' => [],
            ];
            $q['answers']++;
            $q['sum'] += max(0, (float)$l->fraction);
            if ((float)$l->fraction < 0.5) {
                $q['students_failing'][] = $codes[$l->userid];
            }
            unset($q);
        }
        $records->close();
        foreach ($questions as &$q) {
            $q['success_percent'] = round(100 * $q['sum'] / $q['answers']);
            unset($q['sum']);
        }
        unset($q);
        return [
            'activity' => (int)$cm->id, 'name' => $cm->name, 'participants' => count($participants), 'enrolled' => count($codes),
            'questions' => array_values($questions),
        ];
    }
}
