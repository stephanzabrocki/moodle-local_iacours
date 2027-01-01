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
 * Upgrade steps.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrades the tables and the data.
 *
 * @param int $oldversion version installed before the upgrade
 * @return bool
 */
function xmldb_local_iacours_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026122900) {
        $table = new xmldb_table('local_iacours_token');
        $field = new xmldb_field('suivi', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'lastused');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $table = new xmldb_table('local_iacours_alias');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('code', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('courseid-userid', XMLDB_INDEX_UNIQUE, ['courseid', 'userid']);
        $table->add_index('courseid-code', XMLDB_INDEX_UNIQUE, ['courseid', 'code']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026122900, 'local', 'iacours');
    }

    if ($oldversion < 2026122902) {
        // Version 0.3.0 uses English names everywhere. Keys, codes and the change log are kept.
        $renamed = [
            ['local_iacours_token', new xmldb_field('suivi', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0'), 'tracking'],
            ['local_iacours_log', new xmldb_field('cible', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL), 'target'],
            ['local_iacours_log', new xmldb_field('avant', XMLDB_TYPE_TEXT), 'previousdata'],
        ];
        foreach ($renamed as [$tablename, $field, $newname]) {
            $table = new xmldb_table($tablename);
            if ($dbman->field_exists($table, $field)) {
                $dbman->rename_field($table, $field, $newname);
            }
        }
        foreach (['suivi' => 'tracking', 'dureemax' => 'maxdays'] as $oldname => $newname) {
            $value = get_config('local_iacours', $oldname);
            if ($value !== false) {
                set_config($newname, $value, 'local_iacours');
                unset_config($oldname, 'local_iacours');
            }
        }
        $tools = [
            'lire_cours' => 'read_course',
            'lire_activite' => 'read_activity',
            'creer_section' => 'create_section',
            'modifier_section' => 'update_section',
            'creer_page' => 'create_page',
            'creer_etiquette' => 'create_label',
            'creer_lien' => 'create_link',
            'creer_fichier' => 'create_file',
            'creer_test' => 'create_quiz',
            'ajouter_questions' => 'add_questions',
            'lire_banque' => 'read_question_bank',
            'lire_question' => 'read_question',
            'modifier_question' => 'update_question',
            'creer_livre' => 'create_book',
            'ajouter_chapitre' => 'add_chapter',
            'modifier_chapitre' => 'update_chapter',
            'creer_cartes' => 'create_flashcards',
            'ajouter_cartes' => 'add_flashcards',
            'modifier_carte' => 'update_flashcard',
            'modifier_h5p' => 'update_h5p',
            'dupliquer_activite' => 'duplicate_activity',
            'modifier_activite' => 'update_activity',
            'deplacer_activite' => 'move_activity',
            'changer_visibilite' => 'set_visibility',
            'suivre_classe' => 'track_class',
            'suivre_etudiant' => 'track_student',
            'analyser_test' => 'analyse_quiz',
        ];
        foreach ($tools as $oldname => $newname) {
            $DB->set_field('local_iacours_log', 'tool', $newname, ['tool' => $oldname]);
        }
        // The previous version of each changed item is stored as JSON.
        $keys = ['genre' => 'kind', 'activite' => 'activity', 'champs' => 'fields'];
        $kinds = [
            'activite' => 'activity', 'champs' => 'fields', 'visibilite_activite' => 'activity_visibility',
            'visibilite_section' => 'section_visibility',
        ];
        $records = $DB->get_recordset_select('local_iacours_log', 'previousdata IS NOT NULL', null, 'id', 'id, previousdata');
        foreach ($records as $record) {
            $data = [];
            foreach (json_decode($record->previousdata, true) ?? [] as $key => $value) {
                $data[$keys[$key] ?? $key] = $value;
            }
            if (isset($data['kind'])) {
                $data['kind'] = $kinds[$data['kind']] ?? $data['kind'];
                $DB->set_field('local_iacours_log', 'previousdata', json_encode($data, JSON_THROW_ON_ERROR), ['id' => $record->id]);
            }
        }
        $records->close();
        upgrade_plugin_savepoint(true, 2026122902, 'local', 'iacours');
    }

    if ($oldversion < 2026123000) {
        $table = new xmldb_table('local_iacours_oauth');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('selector', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('clientid', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_field('clientname', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
        $table->add_field('redirecturi', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_field('challenge', XMLDB_TYPE_CHAR, '43', null, XMLDB_NOTNULL);
        $table->add_field('codehash', XMLDB_TYPE_CHAR, '64');
        $table->add_field('codeexpires', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('accesshash', XMLDB_TYPE_CHAR, '64');
        $table->add_field('accessexpires', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('refreshhash', XMLDB_TYPE_CHAR, '64');
        $table->add_field('tracking', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('timeexpires', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('lastused', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_index('selector', XMLDB_INDEX_UNIQUE, ['selector']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026123000, 'local', 'iacours');
    }

    if ($oldversion < 2026123001) {
        $table = new xmldb_table('local_iacours_oauth');
        $field = new xmldb_field('usedcodehash', XMLDB_TYPE_CHAR, '64');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('refreshhistory', XMLDB_TYPE_TEXT);
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026123001, 'local', 'iacours');
    }

    return true;
}
