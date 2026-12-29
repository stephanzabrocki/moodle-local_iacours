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
 * Error the AI can be shown.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * Error whose message comes from the language files only, so that it can be shown to the AI.
 *
 * The detail may come from Moodle: it goes through the name mask before it is shown.
 */
class tool_exception extends \moodle_exception {
    /**
     * Builds the error.
     *
     * @param string $errorcode language string identifier
     * @param string $detail text that may contain a name
     * @param mixed $a parameter of the language string
     * @param bool $masked whether the detail has been masked and can be shown
     */
    public function __construct(
        string $errorcode,
        /** @var string text that may contain a name */
        public readonly string $detail = '',
        mixed $a = null,
        bool $masked = false
    ) {
        parent::__construct($errorcode, 'local_iacours', '', $a);
        if ($masked && $detail !== '') {
            $this->message = get_string('withdetail', 'local_iacours', ['message' => $this->message, 'detail' => $detail]);
        }
    }
}
