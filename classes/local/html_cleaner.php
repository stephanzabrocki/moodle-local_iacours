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
 * HTML cleaner.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * Cleans the HTML written by the AI.
 *
 * A script written by the AI would run with the capabilities of the teacher and could read the names.
 * The AI can therefore not add any. Those of the course are shown to it as codes, which it can move.
 */
class html_cleaner {
    /** @var string scripts and embedded content */
    private const BLOCKS = '~<(script|iframe|object|svg|math|style|form|canvas|details)\b.*?</\1\s*>|<(?:embed|input|link)\b[^>]*>'
        . '|<img\b[^>]*\ssrc\s*=\s*["\']data:[^>]*>'
        . '|\[\[\s*(jsxgraph|javascript|geogebra|iframe|script|style|parsons|include|template|escape|textdownload)\b.*?'
        . '\[\[\s*/\s*\2\s*\]\]~is';
    /** @var string an HTML tag */
    private const TAG = '/<(?:"[^"]*"|\'[^\']*\'|[^\'">])*>/';
    /** @var string[] harmless tags the Moodle cleaning does not know, and the tag that replaces them during it */
    private const HTML5 = [
        'figure' => 'div', 'figcaption' => 'div', 'section' => 'div', 'article' => 'div', 'header' => 'div',
        'footer' => 'div', 'main' => 'div', 'aside' => 'div', 'nav' => 'div', 'mark' => 'span',
    ];
    /** @var string pattern of the code of a block */
    private const CODE = '/protected_block_[0-9a-f]{10}/';

    /**
     * Code of a block.
     *
     * @param string $block
     * @return string
     */
    private static function code(string $block): string {
        return 'protected_block_' . substr(hash_hmac('sha256', $block, get_config('local_iacours', 'secret')), 0, 10);
    }

    /**
     * Replaces scripts and embedded content by codes.
     *
     * @param string $html HTML text
     * @return string
     */
    public static function protect(string $html): string {
        return preg_replace_callback(self::BLOCKS, fn($m) => self::code($m[0]), $html)
            ?? throw new \moodle_exception('invaliddata', 'error');
    }

    /**
     * Cleans the HTML without touching the tags already in the item, which the Moodle cleaning would rewrite.
     *
     * @param string $html HTML text
     * @param string $known current text, as the AI read it
     * @param bool $stack whether it belongs to a STACK question
     * @return string
     */
    private static function clean(string $html, string $known, bool $stack): string {
        $guards = [];
        $guard = function (string $text) use (&$guards): string {
            $code = 'guard_' . substr(hash_hmac('sha256', $text, get_config('local_iacours', 'secret')), 0, 16);
            $guards[$code] = $text;
            return $code;
        };
        if ($stack) {
            $html = preg_replace_callback('/\{@.*?@\}|\{#.*?#\}|\[\[.*?\]\]/s', fn($m) => $guard($m[0]), $html);
        }
        $html = preg_replace_callback(self::TAG, function ($m) use ($known, $guard) {
            if (!preg_match('~^<(/?)([a-z][a-z0-9]*)(.*)>$~is', $m[0], $parts)) {
                return $m[0];
            }
            [, $end, $name, $attributes] = $parts;
            $neutral = self::HTML5[strtolower($name)] ?? $name;
            if ($end) {
                return "</$neutral>";
            }
            $bare = trim($attributes, " \n\r\t/") === '';
            if ($bare ? $neutral === $name : !str_contains($known, $m[0])) {
                return "<$neutral$attributes>";
            }
            if (strtolower($name) === 'img' || str_ends_with($attributes, '/')) {
                return $guard($m[0]);
            }
            return "<$neutral title=\"{$guard($m[0])}\">";
        }, $html);
        $html = clean_text($html, FORMAT_HTML);
        preg_match_all(self::TAG, $html, $tags);
        foreach ($tags[0] as $tag) {
            $allowed = preg_match('/^<[a-z][a-z0-9]* title="(guard_[0-9a-f]{16})">$/i', $tag, $g)
                && str_starts_with($guards[$g[1]] ?? '', '<');
            if (str_contains($tag, 'guard_') && !$allowed) {
                throw new tool_exception('calcintag');
            }
        }
        // Each closing tag takes back the name of the tag it closes.
        $open = ['div' => [], 'span' => []];
        $html = preg_replace_callback(self::TAG, function ($m) use ($guards, &$open) {
            if (preg_match('~^</(div|span)>$~i', $m[0], $end)) {
                return '</' . (array_pop($open[strtolower($end[1])]) ?? $end[1]) . '>';
            }
            $tag = preg_match('/ title="(guard_[0-9a-f]{16})">$/', $m[0], $g) ? $guards[$g[1]] ?? '' : $m[0];
            if (preg_match('/^<(div|span)\b/i', $m[0], $neutral) && preg_match('/^<([a-z][a-z0-9]*)/i', $tag, $name)) {
                $open[strtolower($neutral[1])][] = $name[1];
            }
            return $tag;
        }, $html);
        return preg_replace_callback('/guard_[0-9a-f]{16}/', fn($m) => $guards[$m[0]] ?? '', $html);
    }

    /**
     * Cleans the text of the AI, then restores the blocks and the names.
     *
     * @param string $html HTML text
     * @param string $old current text of the item
     * @param name_mask $mask names of the course
     * @param bool $stack whether it belongs to a STACK question
     * @return string
     */
    public static function prepare(string $html, string $old, name_mask $mask, bool $stack = false): string {
        $blocks = [];
        preg_match_all(self::BLOCKS, $old, $found);
        foreach ($found[0] as $block) {
            $blocks[self::code($block)] = $block;
        }
        $html = self::clean($html, $mask->mask(self::protect($old)), $stack);
        preg_match_all(self::TAG, $html, $tags);
        if (preg_match(self::CODE, implode('', $tags[0]))) {
            throw new tool_exception('blockintag');
        }
        $html = $mask->unmask($html, $old);
        return preg_replace_callback(self::CODE, function ($m) use ($blocks) {
            if (!isset($blocks[$m[0]])) {
                throw new tool_exception('unknownblock');
            }
            return $blocks[$m[0]];
        }, $html);
    }
}
