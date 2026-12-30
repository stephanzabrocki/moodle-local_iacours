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
 * H5P content.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * Changes the JSON content of an H5P activity without changing its nature.
 */
class h5p_editor {
    /** @var string[] keys of a file, a library or an identifier: only values already present */
    private const FIXED = ['path', 'mime', 'library', 'subContentId', 'codecs'];

    /**
     * Checks an H5P key or JSON pointer segment before it is used.
     *
     * @param string $key key to inspect
     * @param name_mask $mask course mask
     * @param bool $validate whether to enforce the safe key syntax
     */
    private static function check_key(string $key, name_mask $mask, bool $validate = true): void {
        $mask->assert_no_personal_data($key);
        if (preg_match('/anonym_[0-9a-f]{10}/', $key)) {
            throw new tool_exception('personaldata');
        }
        if ($validate && !preg_match('/^[\w\-]+$/', $key)) {
            throw new tool_exception('h5pbadkey');
        }
    }

    /**
     * Applies changes.
     *
     * @param string $json current content
     * @param array $changes each with a pointer, an action and a value in JSON
     * @param name_mask $mask names of the course
     * @return string new content
     */
    public static function update(string $json, array $changes, name_mask $mask): string {
        $content = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $present = [];
        array_walk_recursive($content, function ($v, $k) use (&$present) {
            if (in_array($k, self::FIXED, true)) {
                $present[$k][] = $v;
            }
        });
        foreach ($changes as $c) {
            $path = array_map(
                fn($p) => str_replace(['~1', '~0'], ['/', '~'], $p),
                explode('/', ltrim($c['pointer'], '/'))
            );
            foreach ($path as $key) {
                self::check_key($key, $mask, false);
            }
            $last = array_pop($path);
            self::check_key($last, $mask, false);
            $parent = &$content;
            foreach ($path as $key) {
                if (!is_array($parent) || !array_key_exists($key, $parent)) {
                    throw new tool_exception('h5pnopath');
                }
                $parent = &$parent[$key];
            }
            $action = $c['action'] ?? 'replace';
            if ($action === 'add') {
                if (!isset($parent[$last]) || !is_array($parent[$last]) || !array_is_list($parent[$last])) {
                    throw new tool_exception('h5paddlist');
                }
                $sample = $parent[$last][0] ?? null;
                $parent[$last][] = self::value($c, $sample, $last, $json, $present, $mask);
            } else {
                if (!is_array($parent) || !array_key_exists($last, $parent)) {
                    throw new tool_exception('h5pnopath');
                }
                if ($action === 'remove') {
                    if (!array_is_list($parent)) {
                        throw new tool_exception('h5premovelist');
                    }
                    array_splice($parent, (int)$last, 1);
                } else {
                    $parent[$last] = self::value($c, $parent[$last], $last, $json, $present, $mask);
                }
            }
            unset($parent);
        }
        return json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Decodes and checks a new value.
     *
     * @param array $c change asked by the AI
     * @param mixed $sample value whose kind must be kept
     * @param string $key
     * @param string $json current content
     * @param array $present values already in the content for fixed keys
     * @param name_mask $mask names of the course
     * @return mixed
     */
    private static function value(array $c, mixed $sample, string $key, string $json, array $present, name_mask $mask): mixed {
        $value = json_decode($c['value'] ?? '', true);
        if ($value === null) {
            throw new tool_exception('h5pbadvalue');
        }
        if ($sample !== null && gettype($value) !== gettype($sample) && !(is_numeric($value) && is_numeric($sample))) {
            throw new tool_exception('h5pwrongkind');
        }
        return self::clean($value, $key, self::texts($json), $present, $mask);
    }

    /**
     * All the texts of the current content, where the names and blocks to restore are.
     *
     * @param string $json current content
     * @return string
     */
    private static function texts(string $json): string {
        $texts = [];
        $content = json_decode($json, true);
        array_walk_recursive($content, function ($v) use (&$texts) {
            if (is_string($v)) {
                $texts[] = $v;
            }
        });
        return implode("\n", $texts);
    }

    /**
     * Cleans a value and everything inside it.
     *
     * @param mixed $v
     * @param string $key
     * @param string $old current text of the item
     * @param array $present values already in the content for fixed keys
     * @param name_mask $mask names of the course
     * @return mixed
     */
    private static function clean(mixed $v, string $key, string $old, array $present, name_mask $mask): mixed {
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                if (is_string($k)) {
                    self::check_key($k, $mask);
                }
                $v[$k] = self::clean($x, (string)$k, $old, $present, $mask);
            }
            return $v;
        }
        if (!is_string($v)) {
            return $v;
        }
        if (in_array($key, self::FIXED, true)) {
            $v = $mask->unmask($v, $old);
            if ($key !== 'subContentId' && !in_array($v, $present[$key] ?? [], true)) {
                throw new tool_exception('h5pnewfile');
            }
            return $key === 'subContentId' ? \core\uuid::generate() : $v;
        }
        $plain = preg_replace('/[\x00-\x20]+/', '', html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (preg_match('/^(?:javascript|data|vbscript):/i', $plain)) {
            throw new tool_exception('h5pbadurl');
        }
        return str_contains($v, '<') || preg_match('/protected_block_/', $v)
            ? html_cleaner::prepare($v, $old, $mask)
            : $mask->unmask($v, $old);
    }
}
