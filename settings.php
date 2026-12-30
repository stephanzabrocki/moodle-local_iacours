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
 * Site settings.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_iacours', new lang_string('pluginname', 'local_iacours'));
    $ADMIN->add('localplugins', $settings);
    $settings->add(new admin_setting_configcheckbox(
        'local_iacours/enabled',
        new lang_string('enabled', 'local_iacours'),
        new lang_string('enabled_desc', 'local_iacours'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_iacours/tracking',
        new lang_string('tracking', 'local_iacours'),
        new lang_string('tracking_desc', 'local_iacours'),
        0
    ));
    $settings->add(new admin_setting_configtext(
        'local_iacours/maxdays',
        new lang_string('maxdays', 'local_iacours'),
        new lang_string('maxdays_desc', 'local_iacours'),
        90,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'local_iacours/maxrequestbytes',
        new lang_string('maxrequestbytes', 'local_iacours'),
        new lang_string('maxrequestbytes_desc', 'local_iacours'),
        10485760,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_iacours/oauth',
        new lang_string('oauth', 'local_iacours'),
        new lang_string('oauth_desc', 'local_iacours'),
        0
    ));
    $settings->add(new admin_setting_configtextarea(
        'local_iacours/oauthclients',
        new lang_string('oauthclients', 'local_iacours'),
        new lang_string('oauthclients_desc', 'local_iacours'),
        "https://claude.ai/oauth/mcp-oauth-client-metadata\nhttps://claude.ai/oauth/claude-code-client-metadata\n"
            . 'https://chatgpt.com/oauth/client.json',
        PARAM_RAW_TRIMMED
    ));
    $settings->add(new admin_setting_configtextarea(
        'local_iacours/oauthredirects',
        new lang_string('oauthredirects', 'local_iacours'),
        new lang_string('oauthredirects_desc', 'local_iacours'),
        '',
        PARAM_RAW_TRIMMED
    ));
}
