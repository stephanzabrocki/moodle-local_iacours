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
 * Page of the teacher: keys and change log.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_iacours\local\oauth;
use local_iacours\local\token;
use local_iacours\local\change_log;
use local_iacours\local\tracking;

require(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$course = get_course($id);
require_login($course);
$context = context_course::instance($id);
require_capability('local/iacours:use', $context);
require_capability('moodle/course:manageactivities', $context);

$url = new moodle_url('/local/iacours/index.php', ['id' => $id]);
$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('pluginname', 'local_iacours'));
$PAGE->set_heading(format_string($course->fullname));

if (!get_config('local_iacours', 'enabled') || $id == SITEID) {
    throw new moodle_exception('disabled', 'local_iacours');
}

$newkey = null;
if ($action !== '' && data_submitted()) {
    require_sesskey();
    if ($action === 'create') {
        $newkey = token::create(
            $USER->id,
            $id,
            required_param('name', PARAM_TEXT),
            required_param('days', PARAM_INT),
            optional_param('tracking', false, PARAM_BOOL)
        );
    } else if ($action === 'revoke') {
        $DB->delete_records('local_iacours_token', [
            'id' => required_param('key', PARAM_INT), 'userid' => $USER->id, 'courseid' => $id,
        ]);
        redirect($url);
    } else if ($action === 'disconnect') {
        $DB->delete_records('local_iacours_oauth', [
            'id' => required_param('connection', PARAM_INT), 'userid' => $USER->id, 'courseid' => $id,
        ]);
        redirect($url);
    } else if ($action === 'restore') {
        require_capability('moodle/course:manageactivities', $context);
        change_log::restore(required_param('record', PARAM_INT), $id);
        redirect($url, get_string('restored', 'local_iacours'));
    }
}

// Button that sends an action.
$button = function (string $action, array $fields, string $text) use ($url, $OUTPUT): string {
    $target = new moodle_url($url, ['action' => $action] + $fields);
    return $OUTPUT->single_button($target, $text, 'post');
};

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', 'local_iacours'));
echo html_writer::div(get_string('explanation', 'local_iacours'), 'mb-3');
echo html_writer::div(get_string('address', 'local_iacours') . get_string('labelsep', 'langconfig')
    . html_writer::tag('code', (new moodle_url('/local/iacours/mcp.php'))->out()), 'mb-3');
if ($newkey) {
    echo $OUTPUT->notification(
        get_string('keycreated', 'local_iacours') . html_writer::empty_tag('br') . html_writer::tag('code', $newkey),
        'warning',
        false
    );
}

echo $OUTPUT->heading(get_string('keys', 'local_iacours'), 3);
$keys = $DB->get_records('local_iacours_token', ['userid' => $USER->id, 'courseid' => $id], 'timecreated DESC');
$table = new html_table();
$table->head = [
    get_string('keyname', 'local_iacours'), get_string('expires', 'local_iacours'), get_string('lastused', 'local_iacours'), '',
];
foreach ($keys as $c) {
    $table->data[] = [
        s($c->name) . ($c->tracking ? ' (' . get_string('withtracking', 'local_iacours') . ')' : ''),
        userdate($c->timeexpires),
        $c->lastused ? userdate($c->lastused) : get_string('never'),
        $button('revoke', ['key' => $c->id], get_string('revoke', 'local_iacours')),
    ];
}
echo $keys ? html_writer::table($table) : html_writer::tag('p', get_string('nokeys', 'local_iacours'));

echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'mb-4']);
foreach (['sesskey' => sesskey(), 'action' => 'create'] as $name => $value) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
}
echo html_writer::label(get_string('keyname', 'local_iacours'), 'iacours-name', true, ['class' => 'me-2 mr-2']);
echo html_writer::empty_tag('input', [
    'id' => 'iacours-name', 'name' => 'name', 'required' => 'required', 'maxlength' => 100,
    'value' => get_string('defaultkeyname', 'local_iacours'), 'class' => 'me-3 mr-3',
]);
echo html_writer::label(get_string('days', 'local_iacours'), 'iacours-days', true, ['class' => 'me-2 mr-2']);
echo html_writer::empty_tag('input', [
    'id' => 'iacours-days', 'name' => 'days', 'type' => 'number', 'min' => 1,
    'max' => (int)get_config('local_iacours', 'maxdays'), 'value' => min(30, (int)get_config('local_iacours', 'maxdays')),
    'class' => 'me-3 mr-3',
]);
if (tracking::is_allowed()) {
    echo html_writer::div(
        html_writer::checkbox('tracking', 1, false, get_string('opentracking', 'local_iacours'), ['class' => 'me-2 mr-2']),
        'my-2'
    );
}
echo html_writer::tag('button', get_string('createkey', 'local_iacours'), ['type' => 'submit', 'class' => 'btn btn-primary']);
echo html_writer::end_tag('form');

if (oauth::is_open()) {
    echo $OUTPUT->heading(get_string('oauthconnections', 'local_iacours'), 3);
    echo html_writer::tag('p', get_string('oauthconnections_desc', 'local_iacours'));
    echo html_writer::tag('p', html_writer::tag('code', oauth::resource($id)));
    $connections = $DB->get_records_select(
        'local_iacours_oauth',
        'userid = ? AND courseid = ? AND accesshash IS NOT NULL',
        [$USER->id, $id],
        'timecreated DESC'
    );
    $table = new html_table();
    $table->head = [
        get_string('oauthservice', 'local_iacours'), get_string('expires', 'local_iacours'),
        get_string('lastused', 'local_iacours'), '',
    ];
    foreach ($connections as $c) {
        $table->data[] = [
            s($c->clientname) . ' (' . s(parse_url($c->clientid, PHP_URL_HOST)) . ')'
                . ($c->tracking ? ' (' . get_string('withtracking', 'local_iacours') . ')' : ''),
            userdate($c->timeexpires),
            $c->lastused ? userdate($c->lastused) : get_string('never'),
            $button('disconnect', ['connection' => $c->id], get_string('oauthdisconnect', 'local_iacours')),
        ];
    }
    echo $connections ? html_writer::table($table) : html_writer::tag('p', get_string('oauthnone', 'local_iacours'));
}

$seesnames = has_all_capabilities(
    ['moodle/grade:viewall', 'moodle/course:viewparticipants', 'moodle/site:accessallgroups'],
    $context
);
if (tracking::is_allowed() && $seesnames) {
    echo $OUTPUT->heading(get_string('studentcodes', 'local_iacours'), 3);
    echo html_writer::tag('p', get_string('studentcodes_desc', 'local_iacours'));
    $table = new html_table();
    $table->head = [get_string('code', 'local_iacours'), get_string('fullname')];
    foreach ((new tracking($course))->codes() as $userid => $code) {
        $table->data[] = [$code, s(fullname(core_user::get_user($userid)))];
    }
    echo html_writer::tag('details', html_writer::tag('summary', get_string('showstudentcodes', 'local_iacours'))
        . html_writer::table($table), ['class' => 'mb-4']);
}

echo $OUTPUT->heading(get_string('log', 'local_iacours'), 3);
$records = $DB->get_records('local_iacours_log', ['courseid' => $id], 'id DESC', '*', 0, 100);
$table = new html_table();
$table->head = [
    get_string('date', 'local_iacours'), get_string('action', 'local_iacours'), get_string('target', 'local_iacours'), '',
];
foreach ($records as $l) {
    $next = '';
    if ($l->timerestored) {
        $next = get_string('restored', 'local_iacours');
    } else if ($l->previousdata !== null) {
        $next = $button('restore', ['record' => $l->id], get_string('restore', 'local_iacours'));
    }
    $table->data[] = [userdate($l->timecreated), local_iacours\local\change_log::describe($l->tool), s($l->target), $next];
}
echo $records ? html_writer::table($table) : html_writer::tag('p', get_string('nolog', 'local_iacours'));
echo $OUTPUT->footer();
