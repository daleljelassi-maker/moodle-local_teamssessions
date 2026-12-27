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

class notification_processor {

    /**
     * Traite les notifications reçues et pas encore exploitées : pour chaque
     * callId reçu, va chercher le détail complet de l'appel auprès de Graph
     * (organisateur, heures réelles, participants), puis tente de le
     * rattacher à un lancement Moodle connu (même tuteur, heure proche).
     *
     * @return int nombre de notifications traitées avec succès (rattachées)
     */
    public static function process_pending(int $limit = 50): int {
        global $DB;

        $graph = new graph_client();
        if (!$graph->is_configured()) {
            return 0;
        }

        $pending = $DB->get_records('local_teamssessions_notif', ['processed' => 0], 'timecreated ASC', '*', 0, $limit);
        $matched = 0;

        foreach ($pending as $notif) {
            $record = $graph->get_call_record($notif->graphcallid);

            if (!$record) {
                // Peut-être pas encore disponible côté Microsoft : on réessaiera
                // au prochain passage plutôt que de marquer comme traité.
                continue;
            }

            if (self::attach_to_launch($record)) {
                $matched++;
            }

            $notif->processed = 1;
            $DB->update_record('local_teamssessions_notif', $notif);
        }

        return $matched;
    }

    protected static function attach_to_launch(\stdClass $record): bool {
        global $DB;

        // L'API callRecords ne renvoie JAMAIS organizer.user.userPrincipalName,
        // seulement son object ID Azure AD (GUID, dans organizer.user.id — pas
        // organizer.identity.user.id, il n'y a pas de niveau "identity" ici).
        // On ne peut donc pas retrouver
        // le tuteur Moodle par email : il faut résoudre l'ID Azure AD de chaque
        // tuteur connu (résolution mise en cache 7j, donc peu coûteuse au fil des
        // synchronisations) et comparer sur l'ID.
        $organizerid = $record->organizer->user->id ?? null;
        $start = !empty($record->startDateTime) ? strtotime($record->startDateTime) : null;

        if (!$organizerid || !$start) {
            return false;
        }

        $tutor = self::find_tutor_by_aad_id($organizerid);
        if (!$tutor) {
            return false;
        }

        $end = !empty($record->endDateTime) ? strtotime($record->endDateTime) : null;

        // Séances lancées PAR ce tuteur (plusieurs tuteurs peuvent partager une même activité).
        $window = (int)get_config('local_teamssessions', 'graphwindow') ?: (4 * HOURSECS);
        $params = [
            'uid' => (int)$tutor->id,
            'uid2' => (int)$tutor->id,
            'minstart' => $start - $window,
            'maxstart' => $start + $window,
        ];

        $sql = "SELECT l.*
                  FROM {local_teamssessions_log} l
                  JOIN {local_teamssessions_act} a ON a.id = l.activityid
                 WHERE (l.userid = :uid OR (l.userid IS NULL AND a.tutorid = :uid2))
                   AND l.source = 'moodle_log'
                   AND l.starttime BETWEEN :minstart AND :maxstart
              ORDER BY ABS(l.starttime - {$start}) ASC";
        $candidates = $DB->get_records_sql($sql, $params, 0, 1);

        if (empty($candidates)) {
            return false;
        }

        $entry = reset($candidates);
        $entry->graphcallid = $record->id;
        $entry->endtime = $end;
        $entry->durationseconds = ($end) ? max(0, $end - $start) : null;
        $entry->participantcount = !empty($record->participants)
            ? graph_client::count_real_participants($record->participants) : null;
        $entry->organizeremail = $tutor->email;
        $entry->source = 'graph_webhook';
        $entry->rawjson = json_encode($record);
        $DB->update_record('local_teamssessions_log', $entry);

        return true;
    }

    /**
     * Retrouve le tuteur Moodle dont l'ID Azure AD correspond à celui reçu
     * dans un callRecord. Ne résout (et n'appelle Graph) que pour les
     * tuteurs effectivement connus du plugin, et profite du cache 7 jours de
     * resolve_user_id() : en pratique un seul appel Graph par tuteur, une
     * fois par semaine, pas un par notification.
     */
    protected static function find_tutor_by_aad_id(string $aadid): ?\stdClass {
        global $DB;

        $graph = new graph_client();
        // Tuteurs connus : ceux qui ont lancé au moins une séance + les tuteurs par défaut des activités.
        $tutorids = $DB->get_fieldset_sql(
            'SELECT l.userid AS uid FROM {local_teamssessions_log} l WHERE l.userid IS NOT NULL
             UNION
             SELECT a.tutorid AS uid FROM {local_teamssessions_act} a WHERE a.tutorid IS NOT NULL'
        );

        foreach ($tutorids as $tutorid) {
            $user = $DB->get_record('user', ['id' => $tutorid], 'id, email');
            if (!$user || empty($user->email)) {
                continue;
            }
            $resolved = $graph->resolve_user_id($user->email);
            if ($resolved && strcasecmp($resolved, $aadid) === 0) {
                return $user;
            }
        }

        return null;
    }
}
