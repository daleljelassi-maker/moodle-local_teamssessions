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
 * Alternative au client "app-only" (graph_client) : ici, chaque tuteur se
 * connecte une fois avec son propre compte Microsoft (flux OAuth2
 * "authorization code"), et autorise l'application à lire UNIQUEMENT SES
 * PROPRES réunions Teams. Ce type de permission ("déléguée") ne nécessite
 * généralement PAS de consentement administrateur — contrairement aux
 * permissions "application" utilisées par graph_client, qui exigent un
 * Global/Application Administrator.
 *
 * Limites à connaître :
 *  - Ne fonctionne que pour les tuteurs qui ont fait la connexion.
 *  - Les rapports de présence détaillés (OnlineMeetingArtifact.Read.All)
 *    peuvent malgré tout exiger un consentement admin selon la politique du
 *    tenant, même en délégué — dans ce cas, seules les heures de début/fin
 *    de la réunion seront récupérables ici, pas la liste des participants.
 *  - Reste à calibrer une fois testé avec un vrai compte (voir README).
 */
class delegated_graph_client {

    protected string $tenantid;
    protected string $clientid;
    protected string $clientsecret;

    public function __construct() {
        $this->tenantid = (string)get_config('local_teamssessions', 'tenantid');
        $this->clientid = (string)get_config('local_teamssessions', 'clientid');
        $this->clientsecret = (string)get_config('local_teamssessions', 'clientsecret');
    }

    public function is_configured(): bool {
        return !empty($this->tenantid) && !empty($this->clientid) && !empty($this->clientsecret);
    }

    /** Garantit que la classe \curl de Moodle est chargée avant usage. */
    protected function ensure_curl_loaded(): void {
        global $CFG;
        if (!class_exists('\\curl')) {
            require_once($CFG->libdir . '/filelib.php');
        }
    }

    public function get_redirect_uri(): string {
        global $CFG;
        return $CFG->wwwroot . '/local/teamssessions/oauth_callback.php';
    }

    /**
     * Scopes délégués demandés : lecture des réunions en ligne de
     * l'utilisateur connecté, + offline_access pour obtenir un refresh token
     * (sinon la connexion expire au bout d'~1h et il faudrait se reconnecter
     * sans arrêt).
     */
    protected function get_scopes(): string {
        return 'openid profile offline_access OnlineMeetings.Read';
    }

    public function get_authorize_url(string $state): string {
        $params = [
            'client_id' => $this->clientid,
            'response_type' => 'code',
            'redirect_uri' => $this->get_redirect_uri(),
            'response_mode' => 'query',
            'scope' => $this->get_scopes(),
            'state' => $state,
        ];
        return "https://login.microsoftonline.com/{$this->tenantid}/oauth2/v2.0/authorize?" . http_build_query($params);
    }

    /**
     * Échange le code d'autorisation reçu contre un access token + refresh
     * token, et les enregistre pour l'utilisateur Moodle courant.
     *
     * @return bool succès
     */
    public function exchange_code(string $code, int $userid): bool {
        global $DB;

        $url = "https://login.microsoftonline.com/{$this->tenantid}/oauth2/v2.0/token";
        $params = [
            'client_id' => $this->clientid,
            'client_secret' => $this->clientsecret,
            'scope' => $this->get_scopes(),
            'code' => $code,
            'redirect_uri' => $this->get_redirect_uri(),
            'grant_type' => 'authorization_code',
        ];

        $this->ensure_curl_loaded();
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 15, 'CURLOPT_CONNECTTIMEOUT' => 10]);
        $curl->setHeader('Content-Type: application/x-www-form-urlencoded');
        $response = $curl->post($url, http_build_query($params));
        $data = json_decode($response);

        if (empty($data->access_token)) {
            debugging('local_teamssessions: OAuth code exchange failed: ' . $response, DEBUG_DEVELOPER);
            return false;
        }

        $this->store_tokens($userid, $data);
        return true;
    }

    protected function store_tokens(int $userid, \stdClass $data): void {
        global $DB;

        $record = $DB->get_record('local_teamssessions_token', ['userid' => $userid]);
        $now = time();

        if ($record) {
            $record->accesstoken = $data->access_token;
            $record->refreshtoken = $data->refresh_token ?? $record->refreshtoken;
            $record->expires = $now + (int)($data->expires_in ?? 3600);
            $record->timemodified = $now;
            $DB->update_record('local_teamssessions_token', $record);
        } else {
            $DB->insert_record('local_teamssessions_token', (object)[
                'userid' => $userid,
                'accesstoken' => $data->access_token,
                'refreshtoken' => $data->refresh_token ?? null,
                'expires' => $now + (int)($data->expires_in ?? 3600),
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        }
    }

    public function is_connected(int $userid): bool {
        global $DB;
        return $DB->record_exists('local_teamssessions_token', ['userid' => $userid]);
    }

    public function disconnect(int $userid): void {
        global $DB;
        $DB->delete_records('local_teamssessions_token', ['userid' => $userid]);
    }

    /**
     * Retourne un access token valide pour cet utilisateur, en le rafraîchissant
     * via le refresh token si besoin. Null si non connecté ou refresh impossible.
     */
    protected function get_valid_token(int $userid): ?string {
        global $DB;

        $record = $DB->get_record('local_teamssessions_token', ['userid' => $userid]);
        if (!$record) {
            return null;
        }

        if (!empty($record->expires) && $record->expires > time() + 60) {
            return $record->accesstoken;
        }

        if (empty($record->refreshtoken)) {
            return null;
        }

        $url = "https://login.microsoftonline.com/{$this->tenantid}/oauth2/v2.0/token";
        $params = [
            'client_id' => $this->clientid,
            'client_secret' => $this->clientsecret,
            'scope' => $this->get_scopes(),
            'refresh_token' => $record->refreshtoken,
            'grant_type' => 'refresh_token',
        ];

        $this->ensure_curl_loaded();
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 15, 'CURLOPT_CONNECTTIMEOUT' => 10]);
        $curl->setHeader('Content-Type: application/x-www-form-urlencoded');
        $response = $curl->post($url, http_build_query($params));
        $data = json_decode($response);

        if (empty($data->access_token)) {
            return null;
        }

        $this->store_tokens($userid, $data);
        return $data->access_token;
    }

    protected function graph_get(int $userid, string $path, array $query = []): array {
        $token = $this->get_valid_token($userid);
        if (!$token) {
            return [0, null];
        }

        $url = 'https://graph.microsoft.com/v1.0' . $path;
        if (!empty($query)) {
            $url .= '?' . http_build_query($query);
        }

        $this->ensure_curl_loaded();
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 15, 'CURLOPT_CONNECTTIMEOUT' => 10]);
        $curl->setHeader('Authorization: Bearer ' . $token);
        $curl->setHeader('Content-Type: application/json');
        $response = $curl->get($url);
        $info = $curl->get_info();
        $code = (int)($info['http_code'] ?? 0);

        return [$code, json_decode($response)];
    }

    /**
     * Cherche, parmi les réunions du tuteur connecté, celle correspondant à
     * un joinWebUrl exact. C'est le SEUL filtre que Microsoft documente pour
     * /onlineMeetings (confirmé empiriquement : un appel sans filtre du tout
     * renvoie "One of the required parameters to lookup meeting by
     * QueryOptions is null or empty" — le filtre n'est pas optionnel, et
     * aucune combinaison sur startDateTime/endDateTime n'est acceptée).
     */
    public function find_meeting_by_join_url(int $userid, string $joinurl): ?object {
        $filter = "JoinWebUrl eq '" . str_replace("'", "''", $joinurl) . "'";
        [$code, $data] = $this->graph_get($userid, '/me/onlineMeetings', ['$filter' => $filter]);

        if ($code !== 200 || empty($data->value)) {
            return null;
        }

        return $data->value[0];
    }

    /**
     * Tente de récupérer le rapport de présence (peut échouer par 403 si le
     * tenant exige un consentement admin même en délégué pour cette donnée).
     */
    public function get_attendance_reports(int $userid, string $onlinemeetingid): array {
        [$code, $data] = $this->graph_get($userid, "/me/onlineMeetings/{$onlinemeetingid}/attendanceReports", [
            '$expand' => 'attendanceRecords',
        ]);

        if ($code !== 200 || empty($data->value)) {
            return [];
        }

        return $data->value;
    }
}
