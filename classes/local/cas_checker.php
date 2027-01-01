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
 * Maxima code.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * Checks the Maxima code the AI writes in a STACK question.
 *
 * STACK displays the text produced by Maxima as it is. Code that builds text could therefore build a script.
 * The AI can calculate, but can neither build text character by character nor load a file.
 */
class cas_checker {
    /** @var string[] functions that build text, run text or read a file */
    private const FORBIDDEN = [
        'ascii', 'cint', 'unicode', 'castext', 'castext_simplify', 'stack_include', 'stack_include_contrib', 'concat',
        'sconcat', 'string', 'simplode', 'ssubst', 'ssubstfirst', 'sremove', 'sremovefirst', 'sinsert', 'smake',
        'strim', 'striml', 'strimr', 'charat', 'charlist', 'substring', 'sreverse', 'split', 'tokens', 'eval_string',
        'parse_string', 'sequal', 'supcase', 'sdowncase', 'printf', 'sprint', 'print', 'display', 'disp', 'tex', 'tex1',
        'texput', 'apply', 'map', 'funmap', 'load', 'batch', 'system', 'stackjson_stringify', 'stackjson_parse',
        'str_to_html', 'html_escape', 'jsstring', 'octets_to_string', 'us_ascii_only', 'stack_disp', 'stack_string',
        'outputstring', 'regex_subst', 'regex_subst_first', 'define', 'funcall', 'buildq', 'macroexpand', 'setelmx',
        'verb', 'noun', 'opsubst', 'subst_string', 'compile', 'translate',
    ];

    /** @var int maximum bytes of Maxima code accepted from the AI */
    private const MAX_CODE_BYTES = 10000;
    /** @var int maximum number of statements accepted from the AI */
    private const MAX_STATEMENTS = 100;

    /** @var string[] Maxima control constructs which can run unbounded code */
    private const CONTROL = ['for', 'while', 'do', 'block', 'return', 'lambda'];

    /** @var string[] usual functions in physics and mathematics */
    private const ALLOWED = [
        'rand', 'rand_with_prohib', 'rand_with_step', 'rand_selection', 'rand_selection_with_replacement',
        'random_permutation', 'if', 'then', 'else', 'and', 'or', 'not', 'is',
        'sum', 'product', 'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'atan2', 'sinh', 'cosh', 'tanh',
        'asinh', 'acosh', 'atanh', 'sec', 'csc', 'cot', 'exp', 'log', 'ln', 'lg', 'sqrt', 'abs', 'signum', 'floor',
        'ceiling', 'round', 'truncate', 'min', 'max', 'mod', 'gcd', 'lcm', 'factorial', 'binomial', 'float', 'numer',
        'bfloat', 'rationalize', 'rat', 'ratsimp', 'fullratsimp', 'radcan', 'ev', 'expand', 'factor', 'partfrac',
        'trigsimp', 'trigexpand', 'trigreduce', 'logcontract', 'subst', 'at', 'diff', 'int', 'integrate', 'limit',
        'taylor', 'solve', 'algsys', 'linsolve', 'find_root', 'rhs', 'lhs', 'num', 'denom', 'coeff', 'degree', 'hipow',
        'realpart', 'imagpart', 'cabs', 'carg', 'conjugate', 'polarform', 'rectform', 'matrix', 'transpose',
        'determinant', 'invert', 'ident', 'col', 'row', 'first', 'second', 'third', 'last', 'rest', 'length',
        'makelist', 'append', 'cons', 'endcons', 'member', 'listify', 'setify', 'sort', 'reverse', 'delete', 'unique',
        'sublist', 'part', 'numberp', 'integerp', 'floatnump', 'evenp', 'oddp', 'freeof', 'equal', 'notequal',
        'stackunits', 'stack_units_nums', 'stack_units_units', 'dispdp', 'dispsf', 'displaydp', 'displaysf',
        'decimalplaces', 'significantfigures', 'scientific_notation', 'displaysci', 'remove_displaydp', 'comp_square',
        'plusminus', 'noundiff', 'nounint', 'root', 'all_simp', 'exdowncase', 'cross', 'crossproduct', 'dotproduct',
        'vec', 'mean', 'std', 'var', 'linspace', 'zip_with', 'mcq_correct', 'mcq_incorrect', 'random',
    ];

    /**
     * Refuses new code that goes beyond calculation.
     *
     * @param array $newcode code written by the AI
     * @param array $oldcode safe code already in the question, accepted unchanged
     */
    public static function check(array $newcode, array $oldcode = []): void {
        $known = [];
        $allowed = array_fill_keys(self::ALLOWED, true);
        foreach ($oldcode as $code) {
            foreach (self::statements($code) as $instruction) {
                $known[$instruction] = true;
                foreach (self::called_names($instruction) as $name) {
                    // An old question must not become a way to reintroduce a
                    // forbidden function or an unbounded control construct.
                    if (!in_array($name, self::FORBIDDEN, true) && !in_array($name, self::CONTROL, true)) {
                        $allowed[$name] = true;
                    }
                }
            }
        }
        foreach ($newcode as $code) {
            if (strlen($code) > self::MAX_CODE_BYTES) {
                throw new tool_exception('castoolong');
            }
        }
        $codeblocks = array_map(self::statements(...), array_values($newcode));
        $instructions = array_merge([], ...$codeblocks);
        if (count($instructions) > self::MAX_STATEMENTS) {
            throw new tool_exception('castoomanys');
        }
        // Functions defined in the question itself can be called.
        foreach ($instructions as $instruction) {
            if (preg_match('/^([a-zA-Z_]\w*)\s*\([^()]*\)\s*:=/', $instruction, $m)) {
                $allowed[$m[1]] = true;
            }
        }
        foreach ($instructions as $instruction) {
            // Check even an instruction copied verbatim from the old question:
            // copying it to another question is still a new use of that code.
            self::check_forbidden($instruction);
            if (!isset($known[$instruction])) {
                self::check_statement($instruction, $allowed);
            }
        }
    }

    /**
     * Refuses forbidden functions and control constructs, including bare Maxima syntax.
     *
     * @param string $instruction one statement
     */
    private static function check_forbidden(string $instruction): void {
        $rest = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/s', '0', $instruction);
        preg_match_all('/[a-zA-Z_%][\w%]*/', $rest, $names);
        $forbidden = array_intersect($names[0], array_merge(self::FORBIDDEN, self::CONTROL));
        if ($forbidden) {
            throw new tool_exception('casforbidden', implode(', ', $forbidden));
        }
    }

    /**
     * Checks one statement.
     *
     * @param string $instruction
     * @param array $allowed function names as keys
     */
    private static function check_statement(string $instruction, array $allowed): void {
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"/s', $instruction, $texts);
        foreach ($texts[0] as $text) {
            if (preg_match('/[<>&]|\[\[|\{[@#]/', $text)) {
                throw new tool_exception('cashtml');
            }
        }
        $rest = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/s', '0', $instruction);
        if (preg_match('/["?\\\\]|:lisp|\'\'/', $rest)) {
            throw new tool_exception('casbadchar');
        }
        if (preg_match('/[)\]]\s*\(/', $rest)) {
            throw new tool_exception('cascall');
        }
        preg_match_all('/[a-zA-Z_%][\w%]*/', $rest, $names);
        if ($forbidden = array_intersect($names[0], self::FORBIDDEN)) {
            throw new tool_exception('casforbidden', implode(', ', $forbidden));
        }
        if ($unknown = array_diff(self::called_names($rest), array_keys($allowed))) {
            throw new tool_exception('casunknown', implode(', ', $unknown));
        }
    }

    /**
     * Names followed by a parenthesis.
     *
     * @param string $code
     * @return array
     */
    private static function called_names(string $code): array {
        $code = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/s', '0', $code);
        preg_match_all('/([a-zA-Z_%][\w%]*)\s*\(/', $code, $m);
        return $m[1];
    }

    /**
     * Splits code into statements, without comments.
     *
     * @param string $code
     * @return array
     */
    private static function statements(string $code): array {
        $code = html_entity_decode($code, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $statements = [''];
        preg_match_all('~"(?:[^"\\\\]|\\\\.)*"|/\*.*?\*/|.~su', $code, $chunks);
        foreach ($chunks[0] as $chunk) {
            if ($chunk === ';' || $chunk === '$') {
                $statements[] = '';
            } else if (!str_starts_with($chunk, '/*') || strlen($chunk) < 4) {
                $statements[count($statements) - 1] .= $chunk;
            }
        }
        $statements = array_map(fn($m) => trim(preg_replace('/\s+/', ' ', $m)), $statements);
        return array_values(array_filter($statements, fn($i) => $i !== ''));
    }

    /**
     * Maxima code inside a STACK text: {@...@}, {#...#} and block parameters.
     *
     * @param string $text
     * @return array
     */
    public static function in_text(string $text): array {
        preg_match_all('/\{@(.*?)@\}|\{#(.*?)#\}/s', $text, $m);
        $codes = array_merge($m[1], $m[2]);
        $pattern = '/\[\[\s*(?:if|elif|foreach|define)\b((?:"[^"]*"|\'[^\']*\'|[^\]"\'])*)\]\]/s';
        preg_match_all($pattern, self::decode($text), $blocks);
        foreach ($blocks[1] as $parameters) {
            preg_match_all('/=\s*(?:"([^"]*)"|\'([^\']*)\')/s', $parameters, $values);
            $codes = array_merge($codes, $values[1], $values[2]);
        }
        return array_values(array_filter($codes, fn($c) => trim($c) !== ''));
    }

    /**
     * Refuses the STACK blocks that run a script or load content.
     *
     * @param string $text
     */
    public static function check_blocks(string $text): void {
        $allowed = ['input', 'validation', 'feedback', 'if', 'elif', 'else', 'foreach', 'define', 'comment', 'hint', 'reveal',
            'lang', 'facts', 'commonstring', 'todo'];
        preg_match_all('~\[\[\s*/?\s*([a-zA-Z_]*)~', self::decode($text), $m);
        foreach ($m[1] as $block) {
            if (!in_array(strtolower($block), $allowed, true)) {
                throw new tool_exception('stackblock', $block);
            }
        }
        if (preg_match('/\{@(?!.*?@\})|\{#(?!.*?#\})/s', $text)) {
            throw new tool_exception('unclosedcalc');
        }
    }

    /**
     * Decodes HTML entities.
     *
     * @param string $text
     * @return string
     */
    private static function decode(string $text): string {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
