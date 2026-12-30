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
 * Tests of the endpoint rate limiter.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours;

use local_iacours\local\rate_limit;

/**
 * Tests the fixed-window rate limiter.
 *
 * @covers \local_iacours\local\rate_limit
 */
final class rate_limit_test extends \advanced_testcase {
    /**
     * The limiter accepts the configured number of requests and then refuses.
     */
    public function test_limit(): void {
        $this->resetAfterTest();
        $key = 'test|' . bin2hex(random_bytes(8));
        $this->assertTrue(rate_limit::check($key, 2, 60));
        $this->assertTrue(rate_limit::check($key, 2, 60));
        $this->assertFalse(rate_limit::check($key, 2, 60));
    }
}
