<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Privacy API implementation.
 *
 * @package    local_teamssessions
 * @copyright  2026 Teams Session Tracker contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_teamssessions\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Describes, exports and deletes the personal data stored by the plugin.
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\core_userlist_provider,
        \core_privacy\local\request\plugin\provider {

    /**
     * Describe the stored and transmitted data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $p = 'privacy:metadata:';
        $collection->add_database_table('local_teamssessions_act', ['tutorid' => $p . 'userid'], $p . 'act');
        $collection->add_database_table('local_teamssessions_log', [
            'userid' => $p . 'userid',
            'organizeremail' => $p . 'email',
            'starttime' => $p . 'time',
            'endtime' => $p . 'time',
            'rawjson' => $p . 'rawjson',
        ], $p . 'log');
        $collection->add_database_table('local_teamssessions_stview',
            ['userid' => $p . 'userid', 'timecreated' => $p . 'time'], $p . 'stview');
        $collection->add_database_table('local_teamssessions_token', [
            'userid' => $p . 'userid',
            'accesstoken' => $p . 'tokenvalue',
            'refreshtoken' => $p . 'tokenvalue',
        ], $p . 'token');
        $collection->add_external_location_link('microsoftgraph',
            ['email' => $p . 'graph:email', 'joinurl' => $p . 'graph:joinurl'], $p . 'graph');
        return $collection;
    }

    /**
     * Contexts holding data about a user.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {local_teamssessions_act} a ON a.courseid = ctx.instanceid AND ctx.contextlevel = :level
             LEFT JOIN {local_teamssessions_log} l ON l.activityid = a.id
             LEFT JOIN {local_teamssessions_stview} v ON v.activityid = a.id
                 WHERE a.tutorid = :u1 OR l.userid = :u2 OR v.userid = :u3";
        $list->add_from_sql($sql, ['level' => CONTEXT_COURSE, 'u1' => $userid, 'u2' => $userid, 'u3' => $userid]);
        $list->add_from_sql("SELECT ctx.id
                               FROM {context} ctx
                               JOIN {local_teamssessions_token} t ON t.userid = ctx.instanceid
                              WHERE ctx.contextlevel = :level AND t.userid = :userid",
            ['level' => CONTEXT_USER, 'userid' => $userid]);
        return $list;
    }

    /**
     * Users having data in a context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof \context_user) {
            $userlist->add_from_sql('userid',
                'SELECT userid FROM {local_teamssessions_token} WHERE userid = :userid',
                ['userid' => $context->instanceid]);
        } else if ($context instanceof \context_course) {
            $params = ['courseid' => $context->instanceid];
            $userlist->add_from_sql('tutorid',
                'SELECT tutorid FROM {local_teamssessions_act} WHERE courseid = :courseid AND tutorid IS NOT NULL', $params);
            foreach (['log', 'stview'] as $table) {
                $userlist->add_from_sql('userid', "SELECT t.userid
                      FROM {local_teamssessions_{$table}} t
                      JOIN {local_teamssessions_act} a ON a.id = t.activityid
                     WHERE a.courseid = :courseid AND t.userid IS NOT NULL", $params);
            }
        }
    }

    /**
     * Export a user's data.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        $path = [get_string('pluginname', 'local_teamssessions')];

        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_user && (int)$context->instanceid === $userid) {
                $token = $DB->get_record('local_teamssessions_token', ['userid' => $userid], 'timecreated, timemodified');
                if ($token) {
                    // Token values are secrets and are deliberately not exported.
                    writer::with_context($context)->export_data($path, (object)[
                        'connected' => transform::datetime($token->timecreated),
                        'updated' => transform::datetime($token->timemodified),
                    ]);
                }
            } else if ($context instanceof \context_course) {
                $params = ['courseid' => $context->instanceid, 'userid' => $userid];
                $data = (object)[
                    'tutorof' => array_values($DB->get_records('local_teamssessions_act',
                        ['courseid' => $context->instanceid, 'tutorid' => $userid], '', 'id, name')),
                    'sessions' => array_values($DB->get_records_sql(
                        'SELECT l.id, a.name, l.starttime, l.endtime, l.organizeremail
                           FROM {local_teamssessions_log} l
                           JOIN {local_teamssessions_act} a ON a.id = l.activityid
                          WHERE a.courseid = :courseid AND l.userid = :userid', $params)),
                    'clicks' => array_values($DB->get_records_sql(
                        'SELECT v.id, a.name, v.timecreated
                           FROM {local_teamssessions_stview} v
                           JOIN {local_teamssessions_act} a ON a.id = v.activityid
                          WHERE a.courseid = :courseid AND v.userid = :userid', $params)),
                ];
                writer::with_context($context)->export_data($path, $data);
            }
        }
    }

    /**
     * Delete all data in a context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context instanceof \context_user) {
            $DB->delete_records('local_teamssessions_token', ['userid' => $context->instanceid]);
        } else if ($context instanceof \context_course) {
            $select = 'activityid IN (SELECT id FROM {local_teamssessions_act} WHERE courseid = :courseid)';
            $params = ['courseid' => $context->instanceid];
            $DB->delete_records_select('local_teamssessions_log', $select, $params);
            $DB->delete_records_select('local_teamssessions_stview', $select, $params);
            $DB->delete_records('local_teamssessions_act', $params);
        }
    }

    /**
     * Delete one user's data.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        foreach ($contextlist->get_contexts() as $context) {
            self::delete_user_in_context($context, (int)$contextlist->get_user()->id);
        }
    }

    /**
     * Delete several users' data in one context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        foreach ($userlist->get_userids() as $userid) {
            self::delete_user_in_context($userlist->get_context(), (int)$userid);
        }
    }

    /**
     * Delete or anonymise one user's data in one context.
     *
     * @param \context $context
     * @param int $userid
     */
    protected static function delete_user_in_context(\context $context, int $userid) {
        global $DB;
        if ($context instanceof \context_user && (int)$context->instanceid === $userid) {
            $DB->delete_records('local_teamssessions_token', ['userid' => $userid]);
            return;
        }
        if (!$context instanceof \context_course) {
            return;
        }
        $inact = 'activityid IN (SELECT id FROM {local_teamssessions_act} WHERE courseid = :courseid)';
        $params = ['courseid' => $context->instanceid];
        $DB->delete_records_select('local_teamssessions_stview', "userid = :userid AND $inact",
            $params + ['userid' => $userid]);

        // Remove meeting details that name this user.
        $user = $DB->get_record('user', ['id' => $userid]);
        if ($user) {
            foreach ([$user->email, fullname($user)] as $needle) {
                if (trim($needle) === '') {
                    continue;
                }
                $like = $DB->sql_like('rawjson', ':needle', false);
                $DB->set_field_select('local_teamssessions_log', 'rawjson', null, "$inact AND $like",
                    $params + ['needle' => '%' . $DB->sql_like_escape($needle) . '%']);
            }
        }

        $where = "userid = :userid AND $inact";
        $userparams = $params + ['userid' => $userid];
        $DB->set_field_select('local_teamssessions_log', 'organizeremail', null, $where, $userparams);
        $DB->set_field_select('local_teamssessions_log', 'rawjson', null, $where, $userparams);
        $DB->set_field_select('local_teamssessions_log', 'userid', null, $where, $userparams);
        $DB->set_field('local_teamssessions_act', 'tutorid', null,
            ['courseid' => $context->instanceid, 'tutorid' => $userid]);
    }
}
