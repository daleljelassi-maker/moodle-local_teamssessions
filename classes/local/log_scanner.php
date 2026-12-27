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
 * Teams Session Tracker.
 *
 * @package    local_teamssessions
 * @copyright  2026 Teams Session Tracker contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_teamssessions\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Beaucoup d'intégrations Teams via LTI 1.3 (ex. "M365 LTI" / Réunions) ne
 * laissent aucune URL de réunion stable dans Moodle : la réunion est gérée
 * dynamiquement côté Microsoft à chaque lancement du lien LTI. Impossible
 * dans ce cas de corréler via un joinWebUrl.
 *
 * En revanche, Moodle journalise fidèlement chaque clic sur l'activité
 * (événement "course_module_viewed" du module concerné). C'est une source
 * fiable, disponible immédiatement, pour savoir SI et QUAND un tuteur a
 * lancé l'activité — même sans aucune configuration Microsoft Graph.
 */
class log_scanner {

    /**
     * Récupère les lancements (vues) d'une activité par son tuteur, depuis
     * les journaux standards de Moodle, à partir d'un timestamp donné.
     *
     * @return array liste d'objets {timecreated, userid}
     */
    public static function get_launches(int $cmid, array $tutorids, int $since): array {
        global $DB;

        if (empty($tutorids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal(array_values($tutorids), SQL_PARAMS_NAMED, 'tut');
        $params += [
            'contextinstanceid' => $cmid,
            'contextlevel' => CONTEXT_MODULE,
            'since' => $since,
        ];

        $sql = "SELECT id, timecreated, userid
                  FROM {logstore_standard_log}
                 WHERE contextinstanceid = :contextinstanceid
                   AND contextlevel = :contextlevel
                   AND userid {$insql}
                   AND timecreated >= :since
                   AND eventname LIKE '%course_module_viewed'
              ORDER BY timecreated ASC";

        return array_values($DB->get_records_sql($sql, $params));
    }

    /**
     * Enregistre dans local_teamssessions_log les lancements non encore connus
     * pour une activité donnée.
     *
     * @return int nombre de nouvelles occurrences enregistrées
     */
    public static function record_launches(\stdClass $activity, int $lookbackseconds): int {
        global $DB;

        $since = time() - $lookbackseconds;
        // Tuteurs pouvant lancer cette activité (enseignants du groupe si elle est réservée à un
        // groupe, sinon tous les enseignants du cours) : chaque séance est attribuée à celui qui
        // l'a lancée (colonne userid du journal).
        $tutorids = audience::activity_tutor_candidates(
            (int)$activity->cmid, (int)$activity->courseid, scanner::get_course_tutors((int)$activity->courseid));
        if (empty($tutorids) && !empty($activity->tutorid)) {
            $tutorids = [(int)$activity->tutorid];
        }
        $launches = self::get_launches((int)$activity->cmid, $tutorids, $since);
        $added = 0;

        foreach ($launches as $launch) {
            // L'index unique porte sur (activityid, starttime) SANS le champ
            // source (voir activitystart_idx dans install.xml). Il ne faut
            // donc pas filtrer sur source ici : une ligne déjà enrichie par
            // Graph (source = graph_webhook / graph_enriched) doit aussi
            // empêcher une réinsertion, sinon la contrainte unique rejette
            // l'INSERT ("Duplicate entry ... for key ...activstart_uix").
            $exists = $DB->record_exists('local_teamssessions_log', [
                'activityid' => $activity->id,
                'starttime' => $launch->timecreated,
            ]);
            if ($exists) {
                continue;
            }

            $user = $DB->get_record('user', ['id' => $launch->userid], 'email');

            $record = (object)[
                'activityid' => $activity->id,
                'graphcallid' => null,
                'started' => 1,
                'starttime' => $launch->timecreated,
                'endtime' => null,
                'durationseconds' => null,
                'participantcount' => null,
                'organizeremail' => $user->email ?? null,
                'userid' => $launch->userid,
                'source' => 'moodle_log',
                'rawjson' => null,
                'timecreated' => time(),
            ];
            $DB->insert_record('local_teamssessions_log', $record);
            $added++;
        }

        return $added;
    }

    /**
     * Récupère les clics sur l'activité par tous les étudiants inscrits au
     * cours (même principe que pour le tuteur), depuis un timestamp donné.
     *
     * @return array liste d'objets {timecreated, userid}
     */
    public static function get_student_views(int $cmid, int $courseid, int $since): array {
        global $DB;

        $context = \context_course::instance($courseid);
        $role = $DB->get_record('role', ['shortname' => 'student']);
        if (!$role) {
            return [];
        }

        $studentids = array_keys(get_role_users($role->id, $context, false, 'u.id, u.lastname, u.firstname'));
        if (empty($studentids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($studentids, SQL_PARAMS_NAMED);
        $params['contextinstanceid'] = $cmid;
        $params['contextlevel'] = CONTEXT_MODULE;
        $params['since'] = $since;

        $sql = "SELECT id, timecreated, userid
                  FROM {logstore_standard_log}
                 WHERE contextinstanceid = :contextinstanceid
                   AND contextlevel = :contextlevel
                   AND userid {$insql}
                   AND timecreated >= :since
                   AND eventname LIKE '%course_module_viewed'
              ORDER BY timecreated ASC";

        return array_values($DB->get_records_sql($sql, $params));
    }

    /**
     * Enregistre dans local_teamssessions_stview les clics étudiants non
     * encore connus pour une activité donnée.
     *
     * @return int nombre de nouveaux clics enregistrés
     */
    public static function record_student_views(\stdClass $activity, int $lookbackseconds): int {
        global $DB;

        $since = time() - $lookbackseconds;
        $views = self::get_student_views((int)$activity->cmid, (int)$activity->courseid, $since);
        $added = 0;

        foreach ($views as $view) {
            $exists = $DB->record_exists('local_teamssessions_stview', [
                'activityid' => $activity->id,
                'userid' => $view->userid,
                'timecreated' => $view->timecreated,
            ]);
            if ($exists) {
                continue;
            }

            $DB->insert_record('local_teamssessions_stview', (object)[
                'activityid' => $activity->id,
                'userid' => $view->userid,
                'timecreated' => $view->timecreated,
            ]);
            $added++;
        }

        return $added;
    }

    /**
     * Compte les étudiants distincts ayant cliqué sur l'activité dans une
     * fenêtre de temps autour d'une séance donnée (ex. ± la fenêtre configurée
     * autour de l'heure de lancement par le tuteur).
     */
    public static function count_students_near(int $activityid, int $sessionstart, int $window): int {
        global $DB;

        $sql = "SELECT COUNT(DISTINCT userid)
                  FROM {local_teamssessions_stview}
                 WHERE activityid = :activityid
                   AND timecreated BETWEEN :starttime AND :endtime";

        return (int)$DB->count_records_sql($sql, [
            'activityid' => $activityid,
            'starttime' => $sessionstart - $window,
            'endtime' => $sessionstart + $window,
        ]);
    }

    /**
     * Liste les étudiants ayant cliqué (avec heure du clic) dans la fenêtre
     * autour d'une séance, pour la vue de détail.
     */
    public static function get_students_near(int $activityid, int $sessionstart, int $window): array {
        global $DB;

        $sql = "SELECT MIN(id) as id, userid, MIN(timecreated) AS timecreated
                  FROM {local_teamssessions_stview}
                 WHERE activityid = :activityid
                   AND timecreated BETWEEN :starttime AND :endtime
              GROUP BY userid";

        return $DB->get_records_sql($sql, [
            'activityid' => $activityid,
            'starttime' => $sessionstart - $window,
            'endtime' => $sessionstart + $window,
        ]);
    }
}
