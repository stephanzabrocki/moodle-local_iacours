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
 * OAuth addresses called by the AI service: metadata and tokens.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_iacours\local\oauth;
use local_iacours\local\oauth_grant;

define('NO_MOODLE_COOKIES', true);
define('NO_DEBUG_DISPLAY', true);

// phpcs:ignore moodle.Files.RequireLogin.Missing -- Public metadata, and tokens protected by a code.
require(__DIR__ . '/../../config.php');

ob_start();
$path = $_SERVER['PATH_INFO'] ?? '';
$status = 200;
$body = null;
if (!oauth::is_open() || !empty($CFG->maintenance_enabled)) {
    $status = 503;
    $body = ['error' => 'temporarily_unavailable'];
} else if ($path === '/token') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        $status = 405;
        $body = ['error' => 'invalid_request'];
    } else {
        // Only the body counts: a code in the address would end up in the logs.
        $body = oauth_grant::answer(array_filter($_POST, 'is_string'));
        $status = isset($body['error']) ? 400 : 200;
    }
} else if ($path === oauth::DISCOVERY) {
    $body = oauth::server_metadata();
} else if ($path === '/jwks') {
    $body = ['keys' => []];
} else if (str_starts_with($path, oauth::RESOURCE)) {
    $courseid = oauth::course_in_path(substr($path, strlen(oauth::RESOURCE) - 1));
    $body = $courseid === null ? null : oauth::resource_metadata($courseid);
}
if ($body === null) {
    $status = 404;
    $body = ['error' => 'not_found'];
}

while (ob_get_level()) {
    ob_end_clean();
}
http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
