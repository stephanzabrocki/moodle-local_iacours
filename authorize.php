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
 * Page where the teacher allows an AI service to use one course.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_iacours\local\oauth;
use local_iacours\local\oauth_client;
use local_iacours\local\oauth_grant;
use local_iacours\local\rate_limit;
use local_iacours\local\tracking;

require(__DIR__ . '/../../config.php');

$params = [];
foreach (
    ['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'resource', 'state', 'scope'] as $name
) {
    $params[$name] = optional_param($name, '', PARAM_RAW);
}
$url = new moodle_url('/local/iacours/authorize.php', array_filter($params, fn($value) => $value !== ''));
$PAGE->set_url($url);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('standard');
require_login(null, false);
if (isguestuser() || \core\session\manager::is_loggedinas() || !oauth::is_open()) {
    throw new moodle_exception('oauthclosed', 'local_iacours');
}
$maxbytes = min(52428800, max(1024, (int)get_config('local_iacours', 'maxrequestbytes') ?: 10485760));
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxbytes) {
    throw new moodle_exception('requesttoolarge', 'local_iacours');
}

$remote = hash('sha256', $USER->id . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
if (!rate_limit::check('authorize|' . $remote, 30, 60)) {
    header('Retry-After: ' . rate_limit::retry_after());
    throw new moodle_exception('rateLimited', 'local_iacours');
}

// As long as the client and the return address are not checked, nothing is sent back to them.
$client = oauth_client::load($params['client_id']);
if (!$client) {
    throw new moodle_exception('oauthbadclient', 'local_iacours');
}
if (!$client->accepts($params['redirect_uri'])) {
    throw new moodle_exception('oauthbadredirect', 'local_iacours');
}
$return = function (array $answer) use ($params): never {
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: ' . oauth::return_url($params['redirect_uri'], $params['state'], $answer), true, 303);
    exit;
};
$error = oauth::request_error($params);
if ($error) {
    $return(['error' => $error]);
}

$course = get_course(oauth::requested_course($params['resource']));
require_login($course, false);
$context = context_course::instance($course->id);
require_all_capabilities(['local/iacours:use', 'moodle/course:manageactivities'], $context);
if ($course->id == SITEID) {
    throw new moodle_exception('oauthclosed', 'local_iacours');
}

$decision = optional_param('decision', '', PARAM_ALPHA);
if ($decision !== '' && data_submitted()) {
    require_sesskey();
    if ($decision !== 'allow') {
        $return(['error' => 'access_denied']);
    }
    $return(['code' => oauth_grant::create(
        $USER->id,
        $course->id,
        $client,
        $params['redirect_uri'],
        $params['code_challenge'],
        required_param('days', PARAM_INT),
        optional_param('tracking', false, PARAM_BOOL)
    )]);
}

// Another site must not show this page in a frame to steal a click.
header("Content-Security-Policy: frame-ancestors 'none'");
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$title = get_string('oauthtitle', 'local_iacours');
$PAGE->set_title($title);
$PAGE->set_heading(format_string($course->fullname));
$loopback = oauth_client::is_loopback($params['redirect_uri']);
$names = [
    'client' => s($client->name),
    'host' => s(parse_url($client->id, PHP_URL_HOST)),
    'course' => format_string($course->fullname),
    'return' => s($params['redirect_uri']),
];

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo html_writer::tag('p', get_string('oauthquestion', 'local_iacours', $names), ['class' => 'lead']);
echo html_writer::alist([
    get_string('oauthcan', 'local_iacours'),
    get_string('oauthcannot', 'local_iacours'),
    get_string('oauthstop', 'local_iacours'),
    get_string('oauthreturn', 'local_iacours', $names),
]);
echo $OUTPUT->notification(get_string($loopback ? 'oauthwarninglocal' : 'oauthwarning', 'local_iacours'), 'warning', false);
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
$max = (int)get_config('local_iacours', 'maxdays');
echo html_writer::label(get_string('days', 'local_iacours'), 'iacours-days', true, ['class' => 'me-2 mr-2']);
echo html_writer::empty_tag('input', [
    'id' => 'iacours-days', 'name' => 'days', 'type' => 'number', 'min' => 1, 'max' => $max, 'value' => min(30, $max),
    'required' => 'required',
]);
if (tracking::is_allowed()) {
    echo html_writer::div(
        html_writer::checkbox('tracking', 1, false, get_string('opentracking', 'local_iacours'), ['class' => 'me-2 mr-2']),
        'my-2'
    );
}
$button = ['type' => 'submit', 'name' => 'decision'];
echo html_writer::div(
    html_writer::tag('button', get_string('oauthallow', 'local_iacours'), $button + [
        'value' => 'allow', 'class' => 'btn btn-primary me-2 mr-2',
    ])
    . html_writer::tag('button', get_string('oauthrefuse', 'local_iacours'), $button + [
        'value' => 'refuse', 'class' => 'btn btn-secondary', 'formnovalidate' => 'formnovalidate',
    ]),
    'my-3'
);
echo html_writer::end_tag('form');
echo $OUTPUT->footer();
