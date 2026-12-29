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
 * Address the AI connects to (MCP, HTTP transport).
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_iacours\local\oauth;
use local_iacours\local\oauth_grant;
use local_iacours\local\server;
use local_iacours\local\token;
use local_iacours\local\tracking;

define('NO_MOODLE_COOKIES', true);
define('NO_DEBUG_DISPLAY', true);

// phpcs:ignore moodle.Files.RequireLogin.Missing -- Access is granted by a key or an OAuth token.
require(__DIR__ . '/../../config.php');

/**
 * Sends the response and stops.
 *
 * @param int $status HTTP status
 * @param array|null $body JSON-RPC message, or null for an empty response
 */
function local_iacours_send(int $status, ?array $body = null): never {
    while (ob_get_level()) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Cache-Control: no-store');
    if ($body !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    exit;
}

ob_start();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    local_iacours_send(405);
}
// A browser has no reason to call this address from another site.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && !str_starts_with($CFG->wwwroot . '/', $origin . '/')) {
    local_iacours_send(403);
}
if (!empty($CFG->maintenance_enabled)) {
    local_iacours_send(503);
}
// Depending on the web server, the header is only visible in one of these ways.
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : []);
$header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $headers['authorization'] ?? '';
$value = preg_match('/^Bearer\s+(\S+)$/i', $header, $m) ? $m[1] : null;
// The plain address takes keys. The address of a course, "mcp.php/12", takes the OAuth tokens of this course only.
$path = $_SERVER['PATH_INFO'] ?? '';
$courseid = oauth::course_in_path($path);
if ($path !== '' && ($courseid === null || !oauth::is_open())) {
    local_iacours_send(404);
}
$token = null;
if ($value !== null) {
    $token = $courseid === null ? token::verify($value) : oauth_grant::verify($value, $courseid);
}
if (!$token) {
    header('WWW-Authenticate: ' . ($courseid === null ? 'Bearer' : oauth::challenge($courseid, $value !== null)));
    local_iacours_send(401, server::failure(null, -32001, get_string('badkey', 'local_iacours')));
}
\core\session\manager::set_user(core_user::get_user($token->userid, '*', MUST_EXIST));
$PAGE->set_context(context_course::instance($token->courseid));
$PAGE->set_url('/local/iacours/mcp.php');

$server = new server($token->courseid, $token->tracking && tracking::is_allowed());
$response = $server->respond(json_decode(file_get_contents('php://input'), true));
local_iacours_send($response === null ? 202 : 200, $response);
