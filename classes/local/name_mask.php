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
 * Name mask.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * Replaces the names of enrolled people by codes before anything is sent to the AI, then restores them on writing.
 *
 * The same name always gives the same code. Only Moodle can find the name back.
 */
class name_mask {
    /** @var string[] particles too common to be handled as names */
    private const PARTICLES = [
        'de', 'du', 'des', 'la', 'le', 'les', 'da', 'di', 'do', 'dos', 'del', 'della', 'van', 'von', 'der', 'den',
        'el', 'al', 'ben', 'bin', 'ibn', 'ould', 'et', 'saint', 'sainte',
    ];

    /** @var string[] French words that are also names: masked with a capital, left in lower case */
    private const COMMON_WORDS = [
        'petit', 'petite', 'grand', 'grande', 'blanc', 'blanche', 'noir', 'rouge', 'vert', 'brun', 'roux', 'gros', 'long',
        'bon', 'bonne', 'fort', 'jeune', 'vieux', 'moyen', 'simple', 'marchand', 'boulanger', 'berger', 'meunier', 'potier',
        'charpentier', 'chevalier', 'roi', 'roy', 'duc', 'comte', 'page', 'maire', 'juge', 'clerc', 'moulin', 'pont', 'mur',
        'bois', 'foret', 'fontaine', 'riviere', 'montagne', 'mont', 'val', 'roche', 'rocher', 'pierre', 'sable', 'lac', 'mer',
        'champ', 'pre', 'jardin', 'maison', 'chateau', 'ville', 'place', 'fleur', 'rose', 'olive', 'olivier', 'pomme',
        'poirier', 'prune', 'renard', 'loup', 'lievre', 'mouton', 'poisson', 'colin', 'merle', 'faucon', 'coq', 'jour', 'hiver',
        'ete', 'mai', 'juin', 'avril', 'mars', 'lundi', 'vendredi', 'soleil', 'lune', 'etoile', 'vent', 'marine', 'aurore',
        'clair', 'claire', 'franc', 'france', 'martin', 'marin', 'image', 'force', 'masse', 'marche', 'temps', 'point',
        'droit', 'courant', 'bien', 'an', 'as', 'a', 'on', 'or', 'son', 'ma', 'sa', 'ta', 'si', 'tu', 'ou', 'en', 'un',
        'max', 'tan', 'sin', 'phi', 'alpha', 'charge', 'constant', 'aime', 'prudence', 'victoire', 'table', 'cours', 'test',
    ];

    /** @var string[] keys whose value is written by the connector, never by a teacher or a student */
    private const FIXED_KEYS = ['type', 'information', 'student', 'students_failing', 'last_visit', 'state'];

    /** @var string pattern of the code of a name */
    private const CODE = '/anonym_[0-9a-f]{10}/';

    /** @var bool[] words of the names, without accents or capitals, as keys */
    private array $words = [];

    /** @var bool[] addresses, usernames and numbers, as keys */
    private array $identifiers = [];

    /** @var string[] known spellings of each name */
    private array $spellings = [];

    /** @var string[]|null names by code */
    private ?array $names = null;

    /** @var array<string, string>|null names by legacy code */
    private ?array $legacynames = null;

    /** @var array<string, string>|null legacy code to current code */
    private ?array $legacytocurrent = null;

    /** @var array<string, string> codes issued by this mask and their spellings */
    private array $issuednames = [];

    /** @var int course used to make pseudonyms unlinkable between courses */
    private int $courseid;

    /** @var string secret key of the site */
    private string $secret;

    /** @var bool whether a code of an old text is missing from the new one */
    private bool $lost = false;

    /**
     * Prepares the mask.
     *
     * @param array $people users to protect
     * @param int $courseid course used to isolate pseudonyms
     */
    public function __construct(array $people, int $courseid = 0) {
        $this->courseid = $courseid;
        $this->secret = (string)get_config('local_iacours', 'secret');
        if (strlen($this->secret) < 32) {
            throw new \coding_exception('local_iacours: the secret key is missing');
        }
        foreach ($people as $p) {
            $fields = ['firstname', 'lastname', 'middlename', 'alternatename', 'firstnamephonetic', 'lastnamephonetic'];
            foreach ($fields as $field) {
                $this->add_name((string)($p->$field ?? ''));
            }
            foreach (['email', 'username', 'idnumber'] as $field) {
                $value = trim((string)($p->$field ?? ''));
                if (\core_text::strlen($value) >= 4) {
                    $this->identifiers[\core_text::strtolower($value)] = true;
                    $this->spellings[] = $value;
                }
            }
        }
    }

    /**
     * Mask of everyone related to a course, including former participants.
     *
     * @param int $courseid
     * @return self
     */
    public static function for_course(int $courseid): self {
        global $DB;
        $context = \context_course::instance($courseid);
        $fields = 'u.id, u.firstname, u.lastname, u.middlename, u.alternatename, u.firstnamephonetic, '
            . 'u.lastnamephonetic, u.email, u.username, u.idnumber';
        $people = get_enrolled_users($context, '', 0, $fields);
        // Keep former participants, even when their enrolment has ended.
        $people += $DB->get_records_sql(
            "SELECT $fields FROM {user} u WHERE u.id IN (
                SELECT ue.userid FROM {user_enrolments} ue
                JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?)",
            [$courseid]
        );
        // A visit, a completion or an attempt is enough to identify a participant.
        $people += $DB->get_records_sql(
            "SELECT $fields FROM {user} u WHERE u.id IN (
                SELECT la.userid FROM {user_lastaccess} la WHERE la.courseid = ?)",
            [$courseid]
        );
        $people += $DB->get_records_sql(
            "SELECT $fields FROM {user} u WHERE u.id IN (
                SELECT cmc.userid FROM {course_modules_completion} cmc
                JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid WHERE cm.course = ?)",
            [$courseid]
        );
        $people += $DB->get_records_sql(
            "SELECT $fields FROM {user} u WHERE u.id IN (
                SELECT qa.userid FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz WHERE q.course = ?)",
            [$courseid]
        );
        // Former participants who still have, or once had, a grade in the course.
        foreach (['grade_grades', 'grade_grades_history'] as $table) {
            $people += $DB->get_records_sql(
                "SELECT $fields FROM {user} u WHERE u.id IN (
                    SELECT g.userid FROM {{$table}} g JOIN {grade_items} i ON i.id = g.itemid WHERE i.courseid = ?)",
                [$courseid]
            );
        }
        // Group members and roles given in the course without enrolment.
        $people += $DB->get_records_sql(
            "SELECT $fields FROM {user} u WHERE u.id IN (
                SELECT m.userid FROM {groups_members} m JOIN {groups} g ON g.id = m.groupid WHERE g.courseid = ?)
              OR u.id IN (SELECT r.userid FROM {role_assignments} r WHERE r.contextid = ?)",
            [$courseid, $context->id]
        );
        // Do not exempt users with a powerful role: a student must never become
        // readable merely because a role also grants manageactivities.
        return new self($people, $courseid);
    }

    /**
     * Adds each word of a name, for example "Jean" and "Pierre" for "Jean-Pierre".
     *
     * @param string $name
     */
    private function add_name(string $name): void {
        preg_match_all('/\p{L}[\p{L}\p{M}]*/u', $this->nfc($name), $found);
        foreach ($found[0] as $word) {
            $key = $this->normalise($word);
            if (\core_text::strlen($word) < 2 || in_array($key, self::PARTICLES)) {
                continue;
            }
            $this->words[$key] = true;
            $this->spellings[] = $word;
        }
    }

    /**
     * Unicode normal form C.
     *
     * @param string $text
     * @return string
     */
    private function nfc(string $text): string {
        return \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
    }

    /**
     * Word without accents or capitals.
     *
     * @param string $word
     * @return string
     */
    private function normalise(string $word): string {
        return \core_text::strtolower(\core_text::specialtoascii($this->nfc($word)));
    }

    /**
     * Code of a word.
     *
     * @param string $spelling word as it is written
     * @return string
     */
    private function code(string $spelling): string {
        // The course id prevents the same person from being linked between courses.
        $value = $this->courseid > 0 ? $this->courseid . "\0" . $spelling : $spelling;
        $code = 'anonym_' . substr(hash_hmac('sha256', $value, $this->secret), 0, 10);
        $this->issuednames[$code] = $spelling;
        return $code;
    }

    /**
     * Code used by versions before course-specific pseudonyms.
     *
     * @param string $spelling word as it is written
     * @return string
     */
    private function legacy_code(string $spelling): string {
        return 'anonym_' . substr(hash_hmac('sha256', $spelling, $this->secret), 0, 10);
    }

    /**
     * Converts old pseudonyms to the course-specific form when possible.
     *
     * @param string $text text to normalize
     * @return string
     */
    private function replace_legacy_codes(string $text): string {
        if (!str_contains($text, 'anonym_')) {
            return $text;
        }
        $this->known_names();
        if (empty($this->legacytocurrent)) {
            return $text;
        }
        return preg_replace_callback('/anonym_[0-9a-f]{10}/', function ($m) {
            return $this->legacytocurrent[$m[0]] ?? $m[0];
        }, $text) ?? throw new \moodle_exception('invaliddata', 'error');
    }

    /**
     * Replaces the names of a text by codes.
     *
     * @param string $text
     * @return string
     */
    public function mask(string $text): string {
        $text = $this->replace_legacy_codes($this->nfc(self::decode_letters($text)));
        // Addresses, usernames, student numbers.
        $text = preg_replace_callback('/[\p{L}\p{N}][\p{L}\p{M}\p{N}._@+\-]*[\p{L}\p{N}]/u', function ($m) {
            return isset($this->identifiers[\core_text::strtolower($m[0])]) ? $this->code($m[0]) : $m[0];
        }, $text) ?? throw new \moodle_exception('invaliddata', 'error');
        // Words of names, outside codes, tags, entities and LaTeX commands.
        $pattern = '~anonym_[0-9a-f]{10}|protected_block_[0-9a-f]{10}|@@PLUGINFILE@@|</?[a-z][a-z0-9]*(?=[\s>/])|&[a-zA-Z]+;'
            . '|\\\\(?:[a-z]+|Delta|Omega|Phi|Psi|Sigma|Theta|Lambda|Gamma|Pi|Xi|Upsilon)(?![\p{L}])'
            . '|(\p{L}[\p{L}\p{M}]*)~u';
        return preg_replace_callback($pattern, function ($m) {
            return !empty($m[1]) && $this->is_name($m[1]) ? $this->code($m[1]) : $m[0];
        }, $text) ?? throw new \moodle_exception('invaliddata', 'error');
    }

    /**
     * Whether a word is the name of someone.
     *
     * @param string $word
     * @return bool
     */
    private function is_name(string $word): bool {
        $key = $this->normalise($word);
        if (!isset($this->words[$key])) {
            return false;
        }
        return $word !== \core_text::strtolower($word) || !in_array($key, self::COMMON_WORDS);
    }

    /**
     * Writes encoded letters, such as &eacute; or %C3%A9, in plain form, without touching &lt; or %20.
     *
     * @param string $text
     * @return string
     */
    private static function decode_letters(string $text): string {
        $text = preg_replace('/\x{00AD}|\x{200B}|\x{200C}|\x{200D}|\x{2060}|&shy;/u', '', $text) ?? '';
        $text = preg_replace_callback('/&(?:#[0-9]+|#[xX][0-9a-fA-F]+|[a-zA-Z]+);/', function ($m) {
            $c = html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return preg_match('/^[\p{L}\p{M}\p{N}@._\-]+$/u', $c) ? $c : $m[0];
        }, $text);
        return preg_replace_callback('/(?:%[0-9a-fA-F]{2})+/', function ($m) {
            $c = rawurldecode($m[0]);
            return preg_match('/^[\p{L}\p{M}\p{N}@._\-]+$/u', $c) ? $c : $m[0];
        }, $text);
    }

    /**
     * Refuses raw names and identifiers supplied by the AI.
     *
     * Masked codes are allowed: they are the only way to write a protected name back.
     *
     * @param string $text text to inspect
     */
    public function assert_no_personal_data(string $text): void {
        $normalized = $this->nfc(self::decode_letters($text));
        $found = false;
        $normalized = preg_replace_callback('/[\p{L}\p{N}][\p{L}\p{M}\p{N}._@+\-]*[\p{L}\p{N}]/u', function ($m) use (&$found) {
            if (isset($this->identifiers[\core_text::strtolower($m[0])])) {
                $found = true;
            }
            return $m[0];
        }, $normalized) ?? throw new \moodle_exception('invaliddata', 'error');
        if ($found) {
            throw new tool_exception('personaldata');
        }
        $pattern = '~anonym_[0-9a-f]{10}|protected_block_[0-9a-f]{10}|@@PLUGINFILE@@|</?[a-z][a-z0-9]*(?=[\s>/])|&[a-zA-Z]+;'
            . '|\\\\(?:[a-z]+|Delta|Omega|Phi|Psi|Sigma|Theta|Lambda|Gamma|Pi|Xi|Upsilon)(?![\p{L}])'
            . '|(\p{L}[\p{L}\p{M}]*)~u';
        preg_replace_callback($pattern, function ($m) use (&$found) {
            if (!empty($m[1]) && $this->is_name($m[1])) {
                $found = true;
            }
            return $m[0];
        }, $normalized) ?? throw new \moodle_exception('invaliddata', 'error');
        if ($found) {
            throw new tool_exception('personaldata');
        }
    }

    /**
     * Restores the names in a text written by the AI, already cleaned.
     *
     * @param string $text
     * @param string $old current text of the item
     * @return string
     */
    public function unmask(string $text, string $old = ''): string {
        $this->assert_no_personal_data($text);
        if (!preg_match(self::CODE, $text)) {
            return $text;
        }
        $this->refuse_leak($text, $old);
        $this->known_names();
        $names = array_merge($this->legacynames ?? [], $this->names, $this->issuednames, $this->names_in_text($old));
        return preg_replace_callback(self::CODE, function ($m) use ($names) {
            if (!isset($names[$m[0]])) {
                throw new tool_exception('unknowncode');
            }
            return $names[$m[0]];
        }, $text);
    }

    /**
     * Refuses a name placed in an address: the page would send it to another site when displayed.
     *
     * @param string $text
     * @param string $old current text of the item
     */
    private function refuse_leak(string $text, string $old): void {
        $known = $old === '' ? '' : $this->mask($old);
        $known .= clean_text($known, FORMAT_HTML);
        $code = 'anonym_[0-9a-f]{10}';
        preg_match_all('/<(?:"[^"]*"|\'[^\']*\'|[^\'">])*>/', $text, $tags);
        preg_match_all("~(?:[a-z][a-z0-9+.\-]*:|www\.|//)[^\s<>\"']*$code~i", strip_tags($text), $addresses);
        foreach (array_merge($tags[0], $addresses[0]) as $extract) {
            if (!preg_match("/$code/", $extract) || ($known !== '' && str_contains($known, $extract))) {
                continue;
            }
            $rest = preg_replace('/\s(?:alt|title)="[^"]*"/', '', $extract);
            $rest = preg_replace('~\s(?:src|href)="@@PLUGINFILE@@/[^"]*"~', '', $rest);
            if (preg_match("/$code/", $rest)) {
                throw new tool_exception('codeinattribute');
            }
        }
    }

    /**
     * Notices a code the AI forgot when copying a text: a name or a figure would silently disappear.
     *
     * @param string $read current text, as the AI read it
     * @param string $written text sent by the AI
     */
    public function compare(string $read, string $written): void {
        $pattern = '/(?:anonym|protected_block)_[0-9a-f]{10}/';
        preg_match_all($pattern, $read, $before);
        preg_match_all($pattern, $written, $after);
        $remaining = array_count_values($after[0]);
        foreach (array_count_values($before[0]) as $code => $count) {
            $this->lost = $this->lost || $count > ($remaining[$code] ?? 0);
        }
    }

    /**
     * Whether a code of an old text is missing from the new one.
     *
     * @return bool
     */
    public function has_lost_code(): bool {
        return $this->lost;
    }

    /**
     * Names found by their usual spellings.
     *
     * @return array names by code
     */
    private function known_names(): array {
        if ($this->names === null) {
            $this->names = [];
            $this->legacynames = [];
            $this->legacytocurrent = [];
            foreach (array_unique($this->spellings) as $e) {
                foreach ([$e, \core_text::specialtoascii($e)] as $v) {
                    $lower = \core_text::strtolower($v);
                    $forms = [$v, $lower, \core_text::strtoupper($v), \core_text::strtotitle($lower)];
                    foreach ($forms as $form) {
                        $current = $this->code($form);
                        $legacy = $this->legacy_code($form);
                        $this->names[$current] = $form;
                        $this->legacynames[$legacy] = $form;
                        if ($legacy !== $current) {
                            $this->legacytocurrent[$legacy] = $current;
                        }
                    }
                }
            }
        }
        return $this->names;
    }

    /**
     * Names found in the current text, whatever their spelling.
     *
     * @param string $text
     * @return array names by code
     */
    private function names_in_text(string $text): array {
        $names = [];
        $text = $this->nfc(self::decode_letters($text));
        preg_match_all('/\p{L}[\p{L}\p{M}]*|[\p{L}\p{N}][\p{L}\p{M}\p{N}._@+\-]*[\p{L}\p{N}]/u', $text, $words);
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}._@+\-]*[\p{L}\p{N}]/u', $text, $long);
        foreach (array_merge($words[0], $long[0]) as $word) {
            if ($this->is_name($word) || isset($this->identifiers[\core_text::strtolower($word)])) {
                $names[$this->code($word)] = $word;
            }
        }
        return $names;
    }

    /**
     * Refuses an unknown pseudonym instead of sending it to the AI.
     *
     * @param string $text masked text
     */
    private function assert_known_codes(string $text): void {
        if (!str_contains($text, 'anonym_')) {
            return;
        }
        $this->known_names();
        $known = $this->issuednames + ($this->legacynames ?? []);
        preg_match_all('/anonym_[0-9a-f]{10}/', $text, $found);
        foreach ($found[0] as $code) {
            if (!isset($known[$code])) {
                throw new tool_exception('unknowncode');
            }
        }
    }

    /**
     * Masks all the strings of a result, except the fixed words of the connector.
     *
     * Personal data in an H5P key makes the whole read fail closed: silently
     * leaving or renaming such a key could disclose it or break the H5P structure.
     *
     * @param mixed $data result of a tool
     * @param bool $everywhere mask the values of fixed keys too
     * @return mixed
     */
    public function mask_all(mixed $data, bool $everywhere = false): mixed {
        if (is_string($data)) {
            $masked = $this->mask($data);
            $this->assert_known_codes($masked);
            return $masked;
        }
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if ($everywhere && (is_string($key) || is_int($key))) {
                    // JSON decoding can turn a numeric object key into an integer.
                    $this->assert_no_personal_data((string)$key);
                    if (is_string($key) && preg_match('/anonym_[0-9a-f]{10}/', $key)) {
                        throw new tool_exception('personaldata');
                    }
                }
                if ($everywhere || !in_array($key, self::FIXED_KEYS, true)) {
                    $data[$key] = $this->mask_all($value, $everywhere || $key === 'h5p');
                }
            }
        }
        return $data;
    }
}
