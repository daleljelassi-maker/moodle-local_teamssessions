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
 * Calcule les statistiques du suivi des classes virtuelles sur un périmètre
 * (site, catégorie, cours, éventuellement un seul tuteur) et une période.
 *
 * Trois états, comme dans le rapport :
 *  - « Lancée et rejointe » : une ligne du journal confirmée par Microsoft ;
 *  - « Lancée, non rejointe » : une ligne du journal sans confirmation ;
 *  - « Jamais lancée » : une ACTIVITÉ qui n'a aucune ligne dans le journal.
 *    Elle n'a pas de date, donc elle n'apparaît pas dans les courbes par
 *    période : elle est comptée à part, indépendamment de la période choisie.
 */
class stats_service {

    /** Sources qui correspondent à une confirmation Microsoft. */
    const CONFIRMED_SOURCES = ['graph', 'graph_enriched', 'graph_webhook', 'graph_delegated'];

    /** Nombre maximum de groupes (catégories ou tuteurs) affichés dans la comparaison. */
    const MAX_GROUPS = 15;

    public static function is_confirmed(?string $source): bool {
        return in_array((string)$source, self::CONFIRMED_SOURCES, true);
    }

    /**
     * Condition SQL commune (alias a = activité, c = cours).
     */
    protected static function scope(?int $courseid, ?int $categoryid, ?int $tutorid, string $tutorexpr = 'a.tutorid'): array {
        global $DB;

        $where = '1=1';
        $params = [];

        if (!empty($courseid)) {
            $where .= ' AND a.courseid = :scopecourse';
            $params['scopecourse'] = $courseid;
        }
        if (!empty($categoryid)) {
            $catids = [$categoryid];
            $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
            if ($category) {
                $catids = array_merge($catids, $category->get_all_children_ids());
            }
            [$insql, $inparams] = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED, 'scopecat');
            $where .= " AND c.category $insql";
            $params += $inparams;
        }
        if (!empty($tutorid)) {
            $where .= " AND $tutorexpr = :scopetutor";
            $params['scopetutor'] = $tutorid;
        }

        return [$where, $params];
    }

    /**
     * Clé de regroupement temporel d'un horodatage (fuseau de l'utilisateur).
     */
    protected static function bucket_key(int $ts, string $granularity, \DateTimeZone $tz): string {
        $d = new \DateTime('@' . $ts);
        $d->setTimezone($tz);
        if ($granularity === 'week') {
            $d->modify('-' . ((int)$d->format('N') - 1) . ' days');
            return $d->format('Y-m-d');
        }
        if ($granularity === 'month') {
            return $d->format('Y-m');
        }
        return $d->format('Y-m-d');
    }

    /**
     * Liste ordonnée [clé => libellé] de toutes les périodes entre $from et $to
     * (les périodes sans séance restent à zéro dans les graphiques).
     */
    protected static function buckets(int $from, int $to, string $granularity, \DateTimeZone $tz): array {
        $cursor = new \DateTime('@' . $from);
        $cursor->setTimezone($tz);
        $end = new \DateTime('@' . $to);
        $end->setTimezone($tz);

        if ($granularity === 'week') {
            $cursor->modify('-' . ((int)$cursor->format('N') - 1) . ' days');
        } else if ($granularity === 'month') {
            $cursor->setDate((int)$cursor->format('Y'), (int)$cursor->format('n'), 1);
        }
        $cursor->setTime(0, 0, 0);

        $step = ['day' => '+1 day', 'week' => '+7 days', 'month' => '+1 month'][$granularity] ?? '+1 day';
        $list = [];
        $guard = 0;
        while ($cursor <= $end && $guard++ < 800) {
            if ($granularity === 'month') {
                $list[$cursor->format('Y-m')] = $cursor->format('m/Y');
            } else if ($granularity === 'week') {
                $list[$cursor->format('Y-m-d')] = get_string('weekof', 'local_teamssessions', $cursor->format('d/m'));
            } else {
                $list[$cursor->format('Y-m-d')] = $cursor->format('d/m');
            }
            $cursor->modify($step);
        }
        return $list;
    }

    protected static function user_names(array $ids): array {
        global $DB;
        $ids = array_values(array_filter(array_unique($ids)));
        if (empty($ids)) {
            return [];
        }
        $users = $DB->get_records_list('user', 'id', $ids, '',
            'id, firstname, lastname, firstnamephonetic, lastnamephonetic, middlename, alternatename');
        $names = [];
        foreach ($users as $u) {
            $names[$u->id] = fullname($u);
        }
        return $names;
    }

    /**
     * @param string $groupby 'category' | 'tutor' | 'none'
     */
    public static function compute(?int $courseid, ?int $categoryid, ?int $tutorid, int $from, int $to,
            string $granularity, string $groupby): \stdClass {
        global $DB;

        $tz = \core_date::get_user_timezone_object();
        [$where, $params] = self::scope($courseid, $categoryid, $tutorid);
        // Séances : le tuteur est celui qui a lancé la séance (plusieurs tuteurs possibles par activité).
        [$wherelog, $paramslog] = self::scope($courseid, $categoryid, $tutorid, 'COALESCE(l.userid, a.tutorid)');

        // Structure de résultat.
        $buckets = self::buckets($from, $to, $granularity, $tz);
        $out = new \stdClass();
        $out->labels = array_values($buckets);
        $seriestotal = array_fill_keys(array_keys($buckets), 0);
        $seriesconfirmed = $seriestotal;

        $out->total = 0;
        $out->confirmed = 0;
        $out->clickonly = 0;
        $out->never = 0;
        $out->durationsum = 0;
        $durationcount = 0;
        $participantsum = 0;
        $participantcount = 0;
        $out->weekdays = array_fill(0, 7, 0);
        $out->hours = array_fill(0, 24, 0);

        $groups = [];   // clé => ['confirmed' => n, 'clickonly' => n, 'never' => n]
        $tutors = [];   // tutorid => stats détaillées

        // 1) Séances lancées dans la période.
        $sql = "SELECT l.id, l.starttime, l.durationseconds, l.participantcount, l.source,
                       COALESCE(l.userid, a.tutorid) AS tutorid, c.category AS categoryid
                  FROM {local_teamssessions_log} l
                  JOIN {local_teamssessions_act} a ON a.id = l.activityid
                  JOIN {course} c ON c.id = a.courseid
                 WHERE $wherelog AND l.starttime >= :pfrom AND l.starttime <= :pto";
        $rs = $DB->get_recordset_sql($sql, $paramslog + ['pfrom' => $from, 'pto' => $to]);
        foreach ($rs as $row) {
            $confirmed = self::is_confirmed($row->source);
            $out->total++;
            $key = self::bucket_key((int)$row->starttime, $granularity, $tz);
            if (isset($seriestotal[$key])) {
                $seriestotal[$key]++;
                if ($confirmed) {
                    $seriesconfirmed[$key]++;
                }
            }

            $d = new \DateTime('@' . (int)$row->starttime);
            $d->setTimezone($tz);
            $out->weekdays[(int)$d->format('N') - 1]++;
            $out->hours[(int)$d->format('G')]++;

            $tid = (int)$row->tutorid;
            $gkey = ($groupby === 'category') ? (int)$row->categoryid : $tid;
            if ($groupby !== 'none') {
                $groups[$gkey] ??= ['confirmed' => 0, 'clickonly' => 0, 'never' => 0];
            }
            $tutors[$tid] ??= ['confirmed' => 0, 'clickonly' => 0, 'duration' => 0, 'psum' => 0, 'pcount' => 0, 'acts' => 0];

            if ($confirmed) {
                $out->confirmed++;
                $tutors[$tid]['confirmed']++;
                if ($groupby !== 'none') {
                    $groups[$gkey]['confirmed']++;
                }
                if ((int)$row->durationseconds > 0) {
                    $out->durationsum += (int)$row->durationseconds;
                    $durationcount++;
                    $tutors[$tid]['duration'] += (int)$row->durationseconds;
                }
                if ((int)$row->participantcount > 0) {
                    $participantsum += (int)$row->participantcount;
                    $participantcount++;
                    $tutors[$tid]['psum'] += (int)$row->participantcount;
                    $tutors[$tid]['pcount']++;
                }
            } else {
                $out->clickonly++;
                $tutors[$tid]['clickonly']++;
                if ($groupby !== 'none') {
                    $groups[$gkey]['clickonly']++;
                }
            }
        }
        $rs->close();

        // 2) Activités jamais lancées (aucune ligne au journal, sur toute la durée).
        $sql = "SELECT a.id, a.tutorid, c.category AS categoryid
                  FROM {local_teamssessions_act} a
                  JOIN {course} c ON c.id = a.courseid
                 WHERE $where
                   AND NOT EXISTS (SELECT 1 FROM {local_teamssessions_log} l2 WHERE l2.activityid = a.id)";
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $row) {
            $out->never++;
            if ($groupby !== 'none') {
                $gkey = ($groupby === 'category') ? (int)$row->categoryid : (int)$row->tutorid;
                $groups[$gkey] ??= ['confirmed' => 0, 'clickonly' => 0, 'never' => 0];
                $groups[$gkey]['never']++;
            }
        }
        $rs->close();

        // 3) Nombre d'activités par tuteur (pour repérer ceux sans séance confirmée).
        $sql = "SELECT a.tutorid, COUNT(a.id) AS acts
                  FROM {local_teamssessions_act} a
                  JOIN {course} c ON c.id = a.courseid
                 WHERE $where AND a.tutorid IS NOT NULL
              GROUP BY a.tutorid";
        $actsbytutor = $DB->get_records_sql_menu($sql, $params);
        foreach ($actsbytutor as $tid => $acts) {
            $tutors[(int)$tid] ??= ['confirmed' => 0, 'clickonly' => 0, 'duration' => 0, 'psum' => 0, 'pcount' => 0, 'acts' => 0];
            $tutors[(int)$tid]['acts'] = (int)$acts;
        }

        // Séries temporelles.
        $out->series_total = array_values($seriestotal);
        $out->series_confirmed = array_values($seriesconfirmed);

        // Chiffres clés.
        $out->avgduration = $durationcount ? (int)round($out->durationsum / $durationcount) : 0;
        $out->avgparticipants = $participantcount ? round($participantsum / $participantcount, 1) : 0;
        $out->confirmrate = $out->total ? (int)round(100 * $out->confirmed / $out->total) : 0;

        // Comparaison : noms lisibles, tri par volume, limite d'affichage.
        $out->groupby = $groupby;
        $out->groups = [];
        if ($groupby !== 'none') {
            $names = [];
            if ($groupby === 'category') {
                $ids = array_filter(array_keys($groups));
                if ($ids) {
                    foreach ($DB->get_records_list('course_categories', 'id', $ids, '', 'id, name') as $cat) {
                        $names[$cat->id] = format_string($cat->name);
                    }
                }
                $fallback = get_string('nocategory', 'local_teamssessions');
            } else {
                $names = self::user_names(array_keys($groups));
                $fallback = get_string('notutor', 'local_teamssessions');
            }
            uasort($groups, fn($a, $b) => array_sum($b) <=> array_sum($a));
            $groups = array_slice($groups, 0, self::MAX_GROUPS, true);
            foreach ($groups as $gid => $g) {
                $g['name'] = $names[$gid] ?? $fallback;
                $out->groups[] = $g;
            }
        }

        // Classements de tuteurs.
        $tutornames = self::user_names(array_keys($tutors));
        $active = [];
        $inactive = [];
        foreach ($tutors as $tid => $t) {
            if (!$tid) {
                continue;
            }
            $row = (object)[
                'name' => $tutornames[$tid] ?? ('#' . $tid),
                'confirmed' => $t['confirmed'],
                'clickonly' => $t['clickonly'],
                'duration' => $t['duration'],
                'avgparticipants' => $t['pcount'] ? round($t['psum'] / $t['pcount'], 1) : 0,
                'acts' => $t['acts'],
            ];
            if ($t['confirmed'] > 0) {
                $active[] = $row;
            } else if ($t['acts'] > 0) {
                $inactive[] = $row;
            }
        }
        usort($active, fn($a, $b) => [$b->confirmed, $b->duration] <=> [$a->confirmed, $a->duration]);
        usort($inactive, fn($a, $b) => strcmp($a->name, $b->name));
        $out->topactive = array_slice($active, 0, 10);
        $out->inactive = $inactive;

        return $out;
    }
}
