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
 * Parcourt les cours pour détecter les activités Teams (LTI "Microsoft Education" / Teams
 * Meetings, ou lien direct mod_url) et enregistre/actualise leur trace dans
 * local_teamssessions_act, avec le tuteur associé (premier utilisateur ayant un rôle
 * "tuteur" configuré dans le cours).
 */
class scanner {

    /**
     * @return string[] mots-clés (en minuscules) utilisés pour repérer les URL/outils Teams
     */
    protected static function get_patterns(): array {
        $raw = (string)get_config('local_teamssessions', 'lturlpattern');
        $parts = array_filter(array_map('trim', explode(',', $raw)));
        return array_map('strtolower', $parts);
    }

    protected static function url_matches_teams(string $url): bool {
        $url = strtolower($url);
        foreach (self::get_patterns() as $pattern) {
            if ($pattern !== '' && strpos($url, $pattern) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Détermine le tuteur d'un cours : premier utilisateur inscrit avec un des rôles
     * configurés dans local_teamssessions/tutorroles.
     */
    protected static function get_course_tutor(int $courseid): ?int {
        $tutors = self::get_course_tutors($courseid);
        return $tutors ? $tutors[0] : null;
    }

    /**
     * Tous les enseignants (rôles « tuteur ») d'un cours, dans l'ordre d'inscription.
     * Un cours peut en avoir plusieurs (un par groupe, ou plusieurs sans groupes).
     *
     * @return int[]
     */
    public static function get_course_tutors(int $courseid): array {
        global $DB;

        $rolesconfig = (string)get_config('local_teamssessions', 'tutorroles');
        $shortnames = array_filter(explode(',', $rolesconfig));
        if (empty($shortnames)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($shortnames, SQL_PARAMS_NAMED);
        $params['courseid'] = $courseid;
        $context = \context_course::instance($courseid);
        $params['contextid'] = $context->id;

        $sql = "SELECT ra.userid AS id, MIN(ra.id) AS firstassign
                  FROM {role_assignments} ra
                  JOIN {role} r ON r.id = ra.roleid
                 WHERE ra.contextid = :contextid
                   AND r.shortname {$insql}
              GROUP BY ra.userid
              ORDER BY firstassign ASC";

        return array_map('intval', array_keys($DB->get_records_sql($sql, $params)));
    }

    /**
     * Détermine si un course_module correspond à une activité Teams, et retourne
     * un identifiant/URL utile pour l'affichage (mais pas forcément un vrai
     * joinWebUrl exploitable pour Microsoft Graph — voir README, section sur les
     * intégrations LTI 1.3 type "M365 LTI" où aucune URL de réunion stable
     * n'est stockée côté Moodle).
     *
     * @param \cm_info|\core_course\cm_info $cm objet retourné par get_fast_modinfo()->get_cms()
     */
    protected static function extract_join_url($cm): ?string {
        global $DB;

        if ($cm->modname === 'url') {
            $instance = $DB->get_record('url', ['id' => $cm->instance], 'externalurl');
            if (!empty($instance->externalurl) && self::url_matches_teams($instance->externalurl)) {
                return $instance->externalurl;
            }
            return null;
        }

        if ($cm->modname === 'lti') {
            $instance = $DB->get_record('lti', ['id' => $cm->instance], 'toolurl, typeid, name');
            if (!empty($instance->toolurl) && self::url_matches_teams($instance->toolurl)) {
                return $instance->toolurl;
            }

            // Beaucoup de déploiements utilisent un "type d'outil" préconfiguré au
            // niveau du site (Site administration > Outils externes) : dans ce cas
            // toolurl est vide sur l'instance et l'URL réelle vit dans lti_types.
            if (!empty($instance->typeid)) {
                $type = $DB->get_record('lti_types', ['id' => $instance->typeid], 'name, baseurl, tooldomain');
                if ($type) {
                    $haystack = strtolower(($type->name ?? '') . ' ' . ($type->baseurl ?? '') . ' ' . ($type->tooldomain ?? ''));
                    foreach (self::get_patterns() as $pattern) {
                        if ($pattern !== '' && strpos($haystack, $pattern) !== false) {
                            return $type->baseurl ?: ('lti-type:' . $type->name);
                        }
                    }
                }
            }

            return null;
        }

        // mod_teammeeting / mod_msteams (si installés) : table portant probablement
        // un champ contenant l'URL. Traité de façon générique et prudente.
        if (in_array($cm->modname, ['teammeeting', 'msteams'], true)) {
            $instance = $DB->get_record($cm->modname, ['id' => $cm->instance]);
            foreach (['meetingurl', 'externalurl', 'url', 'joinurl'] as $field) {
                if (!empty($instance->$field) && self::url_matches_teams($instance->$field)) {
                    return $instance->$field;
                }
            }
        }

        return null;
    }

    /**
     * Scanne un cours et met à jour local_teamssessions_act pour ses activités Teams.
     *
     * @return int nombre d'activités détectées/mises à jour dans ce cours
     */
    public static function scan_course(int $courseid): int {
        global $DB;

        $modinfo = get_fast_modinfo($courseid);
        $coursetutors = self::get_course_tutors($courseid);
        $count = 0;

        foreach ($modinfo->get_cms() as $cm) {
            if (!in_array($cm->modname, ['lti', 'url', 'teammeeting', 'msteams'], true)) {
                continue;
            }

            $joinurl = self::extract_join_url($cm);
            if (empty($joinurl) || !self::url_matches_teams($joinurl)) {
                continue;
            }

            // Tuteur « par défaut » de l'activité : si elle est réservée à un groupe, l'enseignant
            // de ce groupe ; sinon le premier enseignant du cours. Pour une activité partagée entre
            // plusieurs tuteurs, la séance est attribuée à celui qui la lance réellement (voir
            // log_scanner) : ce tuteur par défaut ne sert que tant qu'aucune séance n'existe.
            $candidates = audience::activity_tutor_candidates((int)$cm->id, $courseid, $coursetutors);
            $tutorid = $candidates ? (int)$candidates[0] : null;

            $existing = $DB->get_record('local_teamssessions_act', ['cmid' => $cm->id]);
            $now = time();

            if ($existing) {
                $existing->name = $cm->name;
                $existing->joinurl = $joinurl;
                $existing->tutorid = $tutorid;
                $existing->timemodified = $now;
                $DB->update_record('local_teamssessions_act', $existing);
            } else {
                $record = (object)[
                    'courseid' => $courseid,
                    'cmid' => $cm->id,
                    'modname' => $cm->modname,
                    'name' => $cm->name,
                    'joinurl' => $joinurl,
                    'graphmeetingid' => null,
                    'tutorid' => $tutorid,
                    'timecreated' => $now,
                    'timemodified' => $now,
                ];
                $DB->insert_record('local_teamssessions_act', $record);
            }
            $count++;
        }

        return $count;
    }

    /**
     * Scanne tous les cours visibles (hors cours site 1).
     */
    public static function scan_all_courses(): int {
        global $DB;

        $courseids = $DB->get_fieldset_select('course', 'id', 'id <> 1');
        $total = 0;
        foreach ($courseids as $courseid) {
            $total += self::scan_course((int)$courseid);
        }
        return $total;
    }
}
