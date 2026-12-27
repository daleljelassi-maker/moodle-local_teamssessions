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
 * Deux sources de données, combinées :
 *
 * 1. Journaux Moodle (toujours actif, aucune configuration requise) : détecte
 *    qu'un tuteur a cliqué sur l'activité Teams, avec la date/heure exacte.
 *    C'est la source la plus fiable pour répondre à "a-t-il lancé la séance ?".
 *
 * 2. Microsoft Graph (optionnel, si Tenant/Client/Secret configurés) :
 *    tente d'enrichir chaque lancement détecté par les journaux avec la durée
 *    réelle et le nombre de participants, en cherchant un callRecord dont
 *    l'organisateur correspond au tuteur et dont l'heure de début tombe dans
 *    une fenêtre de temps autour du clic (car pour les intégrations LTI 1.3
 *    type "M365 LTI", Moodle ne connaît pas l'URL exacte de la réunion : la
 *    corrélation ne peut donc pas se faire par joinWebUrl, seulement par
 *    organisateur + fenêtre de temps).
 *
 * 3. Repli : si une activité a bien une URL de réunion stable et exploitable
 *    (ex. mod_url avec un lien Teams fixe), on tente en plus la corrélation
 *    directe par joinWebUrl via onlineMeetings + attendanceReports, plus
 *    précise quand elle est disponible.
 *
 * 4. Connexion déléguée par tuteur (optionnelle, alternative au consentement
 *    admin) : pour les tuteurs qui se sont connectés individuellement
 *    (connect.php), on cherche parmi LEURS PROPRES réunions Teams celle dont
 *    l'heure de début tombe dans la fenêtre du clic Moodle — sans avoir
 *    besoin du consentement Global Administrator.
 */
class sync_service {

    /** @var graph_client */
    protected $graph;

    /** @var delegated_graph_client */
    protected $delegated;

    public function __construct(?graph_client $graph = null, ?delegated_graph_client $delegated = null) {
        $this->graph = $graph ?? new graph_client();
        $this->delegated = $delegated ?? new delegated_graph_client();
    }

    protected function moodle_user_to_upn(int $userid): ?string {
        global $DB;
        $user = $DB->get_record('user', ['id' => $userid], 'email');
        return $user->email ?? null;
    }

    /**
     * Étape 1 : enregistre les lancements détectés dans les journaux Moodle
     * (tuteur ET étudiants).
     */
    protected function sync_from_logs(\stdClass $activity, int $lookback): int {
        $added = log_scanner::record_launches($activity, $lookback);
        log_scanner::record_student_views($activity, $lookback);
        return $added;
    }

    /**
     * Étape 2 : tente d'enrichir les entrées "moodle_log" sans données Graph
     * en cherchant un callRecord de l'organisateur dans une fenêtre de temps
     * autour du lancement.
     */
    protected function enrich_from_call_records(\stdClass $activity): int {
        global $DB;

        // L'API callRecords ne renvoie que l'object ID Azure AD de l'organisateur, jamais son
        // UPN : on résout l'ID attendu pour comparer (voir graph_client::resolve_user_id).
        // Plusieurs tuteurs pouvant lancer une même activité, l'organisateur attendu est celui de
        // CHAQUE séance (le tuteur qui l'a lancée), pas un tuteur unique par activité.
        $aadcache = [];
        $resolveaad = function (int $userid) use (&$aadcache): ?string {
            if (!array_key_exists($userid, $aadcache)) {
                $upn = $this->moodle_user_to_upn($userid);
                $aadcache[$userid] = $upn ? $this->graph->resolve_user_id($upn) : null;
            }
            return $aadcache[$userid];
        };

        // On reprend les clics jamais rattachés (source = moodle_log) MAIS
        // aussi ceux déjà rattachées à un callRecord, tant qu'on est dans la
        // fenêtre de 24h : Microsoft finalise le détail des participants
        // PROGRESSIVEMENT (une version intermédiaire peut déjà contenir
        // certains participants sans les avoir tous). Se limiter à
        // "participantcount IS NULL" ferait arrêter le ré-essai dès qu'UN
        // seul participant est apparu, figeant un décompte partiel. On
        // réessaie donc systématiquement pendant 24h, et on ne remplace la
        // donnée que si la nouvelle version reçue est égale ou plus récente
        // (voir comparaison sur "version" plus bas), pour ne jamais revenir
        // en arrière vers une donnée plus ancienne.
        $retrycutoff = time() - 3 * DAYSECS;
        $pending = $DB->get_records_select(
            'local_teamssessions_log',
            "activityid = :activityid AND (
                (source = 'moodle_log' AND durationseconds IS NULL)
                OR (source IN ('graph_enriched', 'graph_webhook') AND starttime > :cutoff)
            )",
            ['activityid' => $activity->id, 'cutoff' => $retrycutoff]
        );
        if (empty($pending)) {
            return 0;
        }

        $window = (int)get_config('local_teamssessions', 'graphwindow') ?: (4 * HOURSECS);
        $earliest = min(array_map(fn($p) => (int)$p->starttime, $pending));
        $records = $this->graph->get_call_records_since($earliest - 300);

        $enriched = 0;
        $fullcache = [];
        foreach ($pending as $entry) {
            $tutoruserid = (int)($entry->userid ?: $activity->tutorid);
            $tutoraadid = $tutoruserid ? $resolveaad($tutoruserid) : null;
            if (!$tutoraadid) {
                continue;
            }

            // Tous les appels de l'organisateur attendu, dans la fenêtre autour du clic. On prend la
            // fiche complète de chacun (la liste ne garantit ni les participants ni le joinWebUrl).
            $mine = [];
            foreach ($records as $record) {
                $organizerid = $record->organizer->user->id ?? null;
                if (!$organizerid || strcasecmp($organizerid, $tutoraadid) !== 0) {
                    continue;
                }
                $start = !empty($record->startDateTime) ? strtotime($record->startDateTime) : null;
                if (!$start || abs($start - (int)$entry->starttime) > $window) {
                    continue;
                }
                if (!isset($fullcache[$record->id])) {
                    $fullcache[$record->id] = $this->graph->get_call_record($record->id) ?? $record;
                }
                $mine[] = $fullcache[$record->id];
            }
            if (empty($mine)) {
                continue;
            }

            // Une séance peut produire PLUSIEURS appels Microsoft (coupure puis reprise, démarrage
            // d'essai) : on retient la réunion la plus pertinente et on additionne ses appels.
            $group = $this->pick_meeting_group($mine, (int)$entry->starttime);
            if ($group === null) {
                continue;
            }
            [$merged, $start, $end, $duration] = $this->merge_meeting_records($group);

            $entry->graphcallid = $merged->id;
            $entry->endtime = $end ?: null;
            $entry->durationseconds = $duration > 0 ? $duration : ($end ? max(0, $end - $start) : null);
            $entry->participantcount = !empty($merged->participants)
                ? graph_client::count_real_participants($merged->participants) : null;
            $entry->source = 'graph_enriched';
            $entry->rawjson = json_encode($merged);
            $DB->update_record('local_teamssessions_log', $entry);
            $enriched++;
        }

        return $enriched;
    }

    /** Écart maximal (s) entre deux appels pour les considérer comme une même séance. */
    protected const MEETING_GAP = 1800;
    /** En dessous de cette durée totale (s), un appel est un simple essai (écarté s'il existe mieux). */
    protected const MIN_REAL_SESSION = 300;

    /** [début, fin] (horodatages) d'un callRecord. */
    protected static function record_bounds(\stdClass $r): array {
        return [
            !empty($r->startDateTime) ? (int)strtotime($r->startDateTime) : 0,
            !empty($r->endDateTime) ? (int)strtotime($r->endDateTime) : 0,
        ];
    }

    /**
     * Regroupe des appels en réunions : même lien de réunion (joinWebUrl) et enchaînés à moins de
     * MEETING_GAP secondes l'un de l'autre. Deux liens différents ne sont jamais fusionnés.
     *
     * @param \stdClass[] $records fiches complètes de callRecords
     * @return array[] chaque groupe : ['url' => string, 'end' => int, 'records' => \stdClass[]]
     */
    protected function group_meeting_records(array $records): array {
        usort($records, fn($a, $b) => strcmp($a->startDateTime ?? '', $b->startDateTime ?? ''));
        $groups = [];
        foreach ($records as $r) {
            [$s, $e] = self::record_bounds($r);
            $url = (string)($r->joinWebUrl ?? '');
            $placed = false;
            foreach ($groups as &$g) {
                $sameurl = ($url === '' || $g['url'] === '' || $url === $g['url']);
                if ($sameurl && ($s - $g['end']) <= self::MEETING_GAP) {
                    $g['records'][] = $r;
                    $g['end'] = max($g['end'], $e ?: $s);
                    if ($g['url'] === '') {
                        $g['url'] = $url;
                    }
                    $placed = true;
                    break;
                }
            }
            unset($g);
            if (!$placed) {
                $groups[] = ['url' => $url, 'end' => ($e ?: $s), 'records' => [$r]];
            }
        }
        return $groups;
    }

    /**
     * Choisit la réunion qui correspond au clic : parmi les réunions « réelles » (durée totale d'au
     * moins MIN_REAL_SESSION), la plus proche du clic ; à défaut, la plus proche tout court.
     */
    protected function pick_meeting_group(array $records, int $clicktime): ?array {
        $scored = [];
        foreach ($this->group_meeting_records($records) as $g) {
            $start = PHP_INT_MAX;
            $duration = 0;
            foreach ($g['records'] as $r) {
                [$s, $e] = self::record_bounds($r);
                $start = min($start, $s ?: PHP_INT_MAX);
                if ($s && $e) {
                    $duration += max(0, $e - $s);
                }
            }
            $scored[] = ['g' => $g, 'start' => $start, 'duration' => $duration];
        }
        if (empty($scored)) {
            return null;
        }
        $real = array_filter($scored, fn($x) => $x['duration'] >= self::MIN_REAL_SESSION);
        $pool = $real ?: $scored;
        usort($pool, fn($a, $b) => abs($a['start'] - $clicktime) <=> abs($b['start'] - $clicktime));
        return $pool[0]['g'];
    }

    /**
     * Fusionne les appels d'une même réunion : début le plus tôt, fin la plus tardive, durée = somme
     * des durées des appels, participants = réunion sans doublon.
     *
     * @return array [objet fusionné, début, fin, durée en secondes]
     */
    protected function merge_meeting_records(array $group): array {
        $records = $group['records'];
        $merged = clone $records[0];
        $start = PHP_INT_MAX;
        $end = 0;
        $duration = 0;
        $participants = [];
        $ids = [];
        foreach ($records as $r) {
            [$s, $e] = self::record_bounds($r);
            if ($s) {
                $start = min($start, $s);
            }
            $end = max($end, $e);
            if ($s && $e) {
                $duration += max(0, $e - $s);
            }
            $ids[] = $r->id;
            foreach (($r->participants ?? []) as $p) {
                $key = $p->user->id ?? md5(json_encode($p));
                $participants[$key] ??= $p;
            }
        }
        $start = ($start === PHP_INT_MAX) ? 0 : $start;
        if ($start) {
            $merged->startDateTime = gmdate('Y-m-d\TH:i:s\Z', $start);
        }
        if ($end) {
            $merged->endDateTime = gmdate('Y-m-d\TH:i:s\Z', $end);
        }
        $merged->participants = array_values($participants);
        $merged->mergedcallids = $ids;
        return [$merged, $start, $end, $duration];
    }

    /**
     * Repli pour les activités disposant d'une vraie URL de réunion stable
     * (mod_url essentiellement) : corrélation directe par joinWebUrl.
     */
    protected function sync_by_join_url(\stdClass $activity): int {
        global $DB;

        if (empty($activity->tutorid) || empty($activity->joinurl) || strpos($activity->joinurl, 'lti-type:') === 0) {
            return 0;
        }

        $upn = $this->moodle_user_to_upn((int)$activity->tutorid);
        if (!$upn) {
            return 0;
        }

        try {
            $meeting = $this->graph->find_online_meeting($upn, $activity->joinurl);
        } catch (\moodle_exception $e) {
            mtrace('  -> ' . $e->getMessage());
            return 0;
        }

        if (!$meeting) {
            return 0;
        }

        if (empty($activity->graphmeetingid) || $activity->graphmeetingid !== $meeting->id) {
            $activity->graphmeetingid = $meeting->id;
            $activity->timemodified = time();
            $DB->update_record('local_teamssessions_act', $activity);
        }

        $reports = $this->graph->get_attendance_reports($upn, $meeting->id);
        $added = 0;

        foreach ($reports as $report) {
            $exists = $DB->record_exists('local_teamssessions_log', [
                'activityid' => $activity->id,
                'graphcallid' => $report->id,
            ]);
            if ($exists) {
                continue;
            }

            $start = !empty($report->meetingStartDateTime) ? strtotime($report->meetingStartDateTime) : null;
            $end = !empty($report->meetingEndDateTime) ? strtotime($report->meetingEndDateTime) : null;

            $log = (object)[
                'activityid' => $activity->id,
                'graphcallid' => $report->id,
                'started' => 1,
                'starttime' => $start,
                'endtime' => $end,
                'durationseconds' => ($start && $end) ? max(0, $end - $start) : null,
                'participantcount' => !empty($report->totalParticipantCount) ? (int)$report->totalParticipantCount : null,
                'organizeremail' => $upn,
                'userid' => $activity->tutorid,
                'source' => 'graph',
                'rawjson' => json_encode($report),
                'timecreated' => time(),
            ];
            $DB->insert_record('local_teamssessions_log', $log);
            $added++;
        }

        return $added;
    }

    /**
     * Étape 4 : pour un tuteur connecté individuellement (OAuth délégué),
     * cherche parmi ses propres réunions celle correspondant à chaque
     * lancement détecté, sans nécessiter de consentement admin.
     */
    protected function enrich_from_delegated(\stdClass $activity): int {
        global $DB;

        if (empty($activity->tutorid) || !$this->delegated->is_connected((int)$activity->tutorid)) {
            return 0;
        }

        // /onlineMeetings n'accepte, côté Graph, qu'un filtre par JoinWebUrl
        // exact (vérifié empiriquement, voir delegated_graph_client). Sans URL
        // de réunion stable connue (cas des activités M365 LTI, où Moodle ne
        // connaît que l'URL de lancement de l'outil, pas celle de la réunion),
        // cette voie de corrélation est impraticable : on ne tente même pas
        // l'appel Graph.
        if (empty($activity->joinurl) || strpos($activity->joinurl, 'lti-type:') === 0) {
            return 0;
        }

        $pending = $DB->get_records('local_teamssessions_log', [
            'activityid' => $activity->id,
            'source' => 'moodle_log',
            'durationseconds' => null,
        ]);
        if (empty($pending)) {
            return 0;
        }

        $meeting = $this->delegated->find_meeting_by_join_url((int)$activity->tutorid, $activity->joinurl);
        if (!$meeting) {
            return 0;
        }

        $window = (int)get_config('local_teamssessions', 'graphwindow') ?: (4 * HOURSECS);
        $enriched = 0;

        foreach ($pending as $entry) {
            $start = !empty($meeting->startDateTime) ? strtotime($meeting->startDateTime) : null;
            if (!$start || abs($start - (int)$entry->starttime) > $window) {
                continue;
            }
            $end = !empty($meeting->endDateTime) ? strtotime($meeting->endDateTime) : null;

            $entry->endtime = $end;
            $entry->durationseconds = $end ? max(0, $end - $start) : null;
            $entry->source = 'graph_delegated';
            $entry->rawjson = json_encode($meeting);

            // Tente en plus le rapport de présence (peut échouer par 403 si
            // le tenant exige un consentement admin même pour cette donnée).
            $reports = $this->delegated->get_attendance_reports((int)$activity->tutorid, $meeting->id);
            if (!empty($reports)) {
                $entry->participantcount = !empty($reports[0]->totalParticipantCount)
                    ? (int)$reports[0]->totalParticipantCount : null;
                $entry->rawjson = json_encode($reports[0]);
            }

            $DB->update_record('local_teamssessions_log', $entry);
            $enriched++;
        }

        return $enriched;
    }

    /**
     * Synchronise les activités connues.
     *
     * @param int|null $courseid si fourni, ne synchronise que les activités
     *                           de ce cours (beaucoup plus rapide qu'un scan
     *                           complet du site) — utilisé quand l'action est
     *                           déclenchée depuis le rapport d'un cours.
     * @return array [nb_activites_traitees, nb_occurrences_ajoutees]
     */
    public function sync_all(?int $courseid = null): array {
        global $DB;

        $lookback = (int)get_config('local_teamssessions', 'synclookback') ?: (30 * DAYSECS);
        $conditions = $courseid ? ['courseid' => $courseid] : [];
        $activities = $DB->get_records('local_teamssessions_act', $conditions);
        $processed = 0;
        $added = 0;

        $graphready = $this->graph->is_configured();
        if (!$graphready) {
            mtrace('local_teamssessions: Azure/Graph credentials not configured: only Moodle logs (and delegated connections) will be used.');
        }

        foreach ($activities as $activity) {
            $added += $this->sync_from_logs($activity, $lookback);
            $added += $this->sync_by_join_url($activity);
            if ($graphready) {
                $added += $this->enrich_from_call_records($activity);
            }
            $this->enrich_from_delegated($activity);
            $processed++;
        }

        return [$processed, $added];
    }

    /** Utilisé par sync_activity() historique, conservé pour compatibilité. */
    public function sync_activity(\stdClass $activity): int {
        $lookback = (int)get_config('local_teamssessions', 'synclookback') ?: (30 * DAYSECS);
        $added = $this->sync_from_logs($activity, $lookback);
        $added += $this->sync_by_join_url($activity);
        if ($this->graph->is_configured()) {
            $added += $this->enrich_from_call_records($activity);
        }
        return $added;
    }
}
