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
 * Small fixed-window rate limiter for public connector endpoints.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * Limits requests without storing IP addresses or bearer tokens in clear text.
 */
class rate_limit {
    /**
     * Records one request and tells whether it is below the limit.
     *
     * @param string $key purpose and hashed client identifier
     * @param int $limit maximum requests per window
     * @param int $window window length in seconds
     * @return bool whether the request is allowed
     */
    public static function check(string $key, int $limit = 60, int $window = 60): bool {
        $limit = max(1, $limit);
        $window = max(1, $window);
        $now = time();
        $slot = intdiv($now, $window);
        $cachekey = hash('sha256', $key . '|' . $slot);
        $lock = \core\lock\lock_config::get_lock_factory('local_iacours')->get_lock('rate_' . $cachekey, 5);
        if (!$lock) {
            // Fail closed when the limiter cannot be synchronized.
            return false;
        }
        try {
            $cache = \cache::make('local_iacours', 'requests');
            $count = (int)$cache->get($cachekey);
            if ($count >= $limit) {
                return false;
            }
            if (!$cache->set($cachekey, $count + 1, $window - ($now % $window) + 1)) {
                // Do not let an unavailable cache turn the limiter off.
                return false;
            }
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Seconds before the current fixed window expires.
     *
     * @param int $window window length in seconds
     * @return int
     */
    public static function retry_after(int $window = 60): int {
        return $window - (time() % max(1, $window)) + 1;
    }
}
