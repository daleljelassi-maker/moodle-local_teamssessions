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
 * Un abonnement Microsoft Graph aux callRecords expire au bout d'environ
 * 3 jours maximum (contrainte imposée par Microsoft pour cette ressource) :
 * il faut donc le renouveler régulièrement (voir renew_subscription_task,
 * exécutée toutes les heures) et le recréer s'il a expiré sans avoir pu être
 * renouvelé à temps.
 */
class subscription_manager {

    /** Durée max autorisée par Microsoft pour ce type de ressource (~3 jours, marge de sécurité incluse). */
    const MAX_EXPIRATION_SECONDS = 4200 * 60; // 4200 minutes.

    protected graph_client $graph;

    public function __construct(?graph_client $graph = null) {
        $this->graph = $graph ?? new graph_client();
    }

    protected function get_notification_url(): string {
        global $CFG;
        return $CFG->wwwroot . '/local/teamssessions/webhook.php';
    }

    public function get_current_client_state(): ?string {
        global $DB;
        $sub = $DB->get_record('local_teamssessions_sub', [], '*', IGNORE_MULTIPLE);
        return $sub->clientstate ?? null;
    }

    /**
     * Vérifie l'état de l'abonnement et crée/renouvelle si nécessaire.
     *
     * @return string message de statut, pour affichage/mtrace
     */
    public function ensure_subscription(): string {
        global $DB;

        if (!$this->graph->is_configured()) {
            return 'Azure/Graph not configured, webhook subscription skipped.';
        }

        $sub = $DB->get_record('local_teamssessions_sub', [], '*', IGNORE_MULTIPLE);
        $now = time();

        // Pas d'abonnement, ou expiré depuis plus d'1h (Microsoft refuserait
        // de toute façon un renouvellement d'un abonnement déjà expiré) :
        // on en recrée un.
        if (!$sub || $sub->expirationtime < ($now - HOURSECS)) {
            return $this->create($sub);
        }

        // Expire dans moins de 6h : on tente un renouvellement.
        if ($sub->expirationtime < ($now + 6 * HOURSECS)) {
            return $this->renew($sub);
        }

        return 'Webhook subscription valid until ' . userdate($sub->expirationtime) . '.';
    }

    protected function create($existing): string {
        global $DB;

        $clientstate = bin2hex(random_bytes(24));
        $expiration = time() + self::MAX_EXPIRATION_SECONDS;

        [$code, $data] = $this->graph->create_subscription($this->get_notification_url(), $clientstate, $expiration);

        if ($code !== 201 || empty($data->id)) {
            $error = $data->error->message ?? json_encode($data);
            return "Webhook subscription creation failed (code {$code}): {$error}";
        }

        $now = time();
        if ($existing) {
            $DB->delete_records('local_teamssessions_sub', ['id' => $existing->id]);
        }

        $DB->insert_record('local_teamssessions_sub', (object)[
            'subscriptionid' => $data->id,
            'clientstate' => $clientstate,
            'expirationtime' => $expiration,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        return 'Webhook subscription created, valid until ' . userdate($expiration) . '.';
    }

    protected function renew($sub): string {
        global $DB;

        $expiration = time() + self::MAX_EXPIRATION_SECONDS;
        [$code, $data] = $this->graph->renew_subscription($sub->subscriptionid, $expiration);

        if ($code !== 200) {
            // Le renouvellement a échoué (ex. l'abonnement a été supprimé côté
            // Microsoft entre-temps) : on en recrée un neuf.
            return $this->create($sub);
        }

        $sub->expirationtime = $expiration;
        $sub->timemodified = time();
        $DB->update_record('local_teamssessions_sub', $sub);

        return 'Webhook subscription renewed, valid until ' . userdate($expiration) . '.';
    }
}
