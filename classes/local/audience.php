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
 * Gère les cours à plusieurs tuteurs et à plusieurs groupes.
 *
 * Deux organisations sont prises en charge :
 *  1. une activité Teams PAR GROUPE, avec accès limité à ce groupe (condition de
 *     disponibilité « groupe » ou regroupement) : le tuteur de l'activité est alors
 *     l'enseignant membre de ce groupe, et seuls les apprenants de ce groupe sont
 *     comptés dans la présence ;
 *  2. des tuteurs NON affectés à des groupes : n'importe quel enseignant peut lancer
 *     l'activité et inviter toute la classe ; chaque séance est alors attribuée à
 *     l'enseignant qui l'a réellement lancée, et tous les apprenants sont comptés.
 */
class audience {

    /**
     * Extrait d'un JSON de restrictions d'accès (course_modules.availability) les
     * identifiants de groupes et de regroupements dont l'appartenance est EXIGÉE.
     * Les conditions inversées (« ne doit pas appartenir à ») sont ignorées.
     * Fonction pure, sans accès à la base.
     *
     * @return array ['groups' => int[], 'groupings' => int[]]
     */
    public static function parse_availability(?string $json): array {
        $out = ['groups' => [], 'groupings' => []];
        if (empty($json)) {
            return $out;
        }
        $tree = json_decode($json);
        if (!is_object($tree)) {
            return $out;
        }
        self::collect($tree, false, $out);
        $out['groups'] = array_values(array_unique($out['groups']));
        $out['groupings'] = array_values(array_unique($out['groupings']));
        return $out;
    }

    protected static function collect($node, bool $negated, array &$out): void {
        if (!is_object($node)) {
            return;
        }
        if (isset($node->type)) {
            if (!$negated && isset($node->id)) {
                if ($node->type === 'group') {
                    $out['groups'][] = (int)$node->id;
                } else if ($node->type === 'grouping') {
                    $out['groupings'][] = (int)$node->id;
                }
            }
            return;
        }
        if (isset($node->op) && is_string($node->op) && strpos($node->op, '!') === 0) {
            $negated = !$negated;
        }
        foreach (($node->c ?? []) as $child) {
            self::collect($child, $negated, $out);
        }
    }

    protected static function load_grouplib(): void {
        global $CFG;
        require_once($CFG->libdir . '/grouplib.php');
    }

    /**
     * Groupes auxquels une activité est réservée (accès limité), regroupements inclus.
     *
     * @return int[] vide si l'activité n'est limitée à aucun groupe
     */
    public static function activity_group_ids(int $cmid, int $courseid): array {
        global $DB;
        self::load_grouplib();

        $cm = $DB->get_record('course_modules', ['id' => $cmid], 'id, availability, groupingid');
        if (!$cm) {
            return [];
        }
        $parsed = self::parse_availability($cm->availability);
        $groupids = $parsed['groups'];
        $groupings = $parsed['groupings'];
        if (!empty($cm->groupingid)) {
            $groupings[] = (int)$cm->groupingid;
        }
        foreach (array_unique($groupings) as $groupingid) {
            foreach (groups_get_all_groups($courseid, 0, $groupingid, 'g.id') as $g) {
                $groupids[] = (int)$g->id;
            }
        }
        return array_values(array_unique($groupids));
    }

    /** Groupes d'un cours auxquels appartient un utilisateur. */
    public static function user_group_ids(int $courseid, int $userid): array {
        self::load_grouplib();
        return array_map('intval', array_keys(groups_get_all_groups($courseid, $userid, 0, 'g.id')));
    }

    /** Ensemble des membres (identifiants) d'une liste de groupes. */
    public static function group_member_ids(array $groupids): array {
        self::load_grouplib();
        $members = [];
        foreach ($groupids as $gid) {
            foreach (array_keys(groups_get_members($gid, 'u.id')) as $uid) {
                $members[(int)$uid] = true;
            }
        }
        return $members;
    }

    /**
     * Tuteurs pouvant lancer une activité : si elle est réservée à un ou plusieurs
     * groupes, les enseignants membres de ces groupes ; sinon (ou si aucun enseignant
     * n'est membre) tous les enseignants du cours.
     *
     * @param int[] $coursetutors enseignants du cours (rôles « tuteur »)
     * @return int[]
     */
    public static function activity_tutor_candidates(int $cmid, int $courseid, array $coursetutors): array {
        $groupids = self::activity_group_ids($cmid, $courseid);
        if (empty($groupids)) {
            return array_values($coursetutors);
        }
        $members = self::group_member_ids($groupids);
        $candidates = array_values(array_filter($coursetutors, fn($t) => isset($members[(int)$t])));
        return $candidates ?: array_values($coursetutors);
    }

    /**
     * Apprenants attendus pour une séance : membres des groupes de l'activité, sinon
     * des groupes du tuteur ; null = pas de restriction (tous les apprenants du cours).
     *
     * @return int[]|null
     */
    public static function students_audience(int $courseid, int $cmid, ?int $tutorid): ?array {
        $groupids = self::activity_group_ids($cmid, $courseid);
        if (empty($groupids) && !empty($tutorid)) {
            $groupids = self::user_group_ids($courseid, (int)$tutorid);
        }
        if (empty($groupids)) {
            return null;
        }
        return array_keys(self::group_member_ids($groupids));
    }
}
