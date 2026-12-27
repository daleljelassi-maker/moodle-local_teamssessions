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
 * Petit client Microsoft Graph API en "client credentials flow" (app-only).
 *
 * Permissions d'application requises côté Azure AD (avec consentement admin) :
 *  - OnlineMeetings.Read.All        -> lire les réunions Teams d'un organisateur
 *  - OnlineMeetingArtifact.Read.All -> lire les "attendance reports" (présence réelle)
 *  - CallRecords.Read.All           -> lire les enregistrements d'appel (repli si pas de joinUrl exploitable)
 *
 * IMPORTANT (piège classique) : même avec le consentement admin sur ces permissions,
 * Microsoft exige en plus, pour OnlineMeetings.Read.All et OnlineMeetingArtifact.Read.All,
 * qu'une "Application Access Policy" Teams soit créée et assignée (via Teams PowerShell,
 * cmdlets New-CsApplicationAccessPolicy + Grant-CsApplicationAccessPolicy) aux comptes
 * des enseignants/tuteurs concernés. Sans cette étape, Graph renverra une erreur 403
 * même si tout est correctement configuré côté Azure Portal. Voir README.md.
 */
class graph_client {

    /** @var string */
    protected $tenantid;
    /** @var string */
    protected $clientid;
    /** @var string */
    protected $clientsecret;

    public function __construct() {
        $this->tenantid = get_config('local_teamssessions', 'tenantid');
        $this->clientid = get_config('local_teamssessions', 'clientid');
        $this->clientsecret = get_config('local_teamssessions', 'clientsecret');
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

    /**
     * Récupère (et met en cache dans MUC) un token d'application via client_credentials.
     */
    protected function get_token(): ?string {
        $cache = \cache::make('local_teamssessions', 'graphtoken');
        $cached = $cache->get('token');
        if ($cached && !empty($cached->expires) && $cached->expires > time() + 60) {
            return $cached->token;
        }

        if (!$this->is_configured()) {
            return null;
        }

        $url = "https://login.microsoftonline.com/{$this->tenantid}/oauth2/v2.0/token";
        $params = [
            'client_id' => $this->clientid,
            'client_secret' => $this->clientsecret,
            'scope' => 'https://graph.microsoft.com/.default',
            'grant_type' => 'client_credentials',
        ];

        $this->ensure_curl_loaded();
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 15, 'CURLOPT_CONNECTTIMEOUT' => 10]);
        $curl->setHeader('Content-Type: application/x-www-form-urlencoded');
        $response = $curl->post($url, http_build_query($params));
        $info = $curl->get_info();

        if (empty($info['http_code']) || $info['http_code'] >= 400) {
            debugging('local_teamssessions: could not get a Graph token: ' . $response, DEBUG_DEVELOPER);
            return null;
        }

        $data = json_decode($response);
        if (empty($data->access_token)) {
            return null;
        }

        $cache->set('token', (object)[
            'token' => $data->access_token,
            'expires' => time() + (int)($data->expires_in ?? 3600),
        ]);

        return $data->access_token;
    }

    /**
     * Appel générique GET vers Microsoft Graph.
     *
     * @return array [http_code, decoded_body_or_null, raw_body]
     */
    protected function graph_get(string $path, array $query = []): array {
        $token = $this->get_token();
        if (!$token) {
            return [0, null, ''];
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
        $decoded = json_decode($response);

        return [$code, $decoded, $response];
    }

    /**
     * Appel générique POST ou PATCH (JSON) vers Microsoft Graph.
     *
     * @return array [http_code, decoded_body_or_null, raw_body]
     */
    protected function graph_write(string $method, string $path, array $body): array {
        $token = $this->get_token();
        if (!$token) {
            return [0, null, ''];
        }

        $url = 'https://graph.microsoft.com/v1.0' . $path;

        $this->ensure_curl_loaded();
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 15, 'CURLOPT_CONNECTTIMEOUT' => 10]);
        $curl->setHeader('Authorization: Bearer ' . $token);
        $curl->setHeader('Content-Type: application/json');

        $json = json_encode($body);
        $response = strtoupper($method) === 'PATCH' ? $curl->patch($url, $json) : $curl->post($url, $json);
        $info = $curl->get_info();
        $code = (int)($info['http_code'] ?? 0);
        $decoded = json_decode($response);

        return [$code, $decoded, $response];
    }

    /**
     * Crée un abonnement Microsoft Graph aux notifications de fin d'appel
     * Teams (resource "communications/callRecords"), pour être averti par
     * Microsoft lui-même dès qu'une séance se termine — la seule méthode que
     * Microsoft documente pour obtenir les callRecords sans en connaître déjà
     * l'identifiant à l'avance.
     *
     * @return array [http_code, decoded_body_or_null]
     */
    public function create_subscription(string $notificationurl, string $clientstate, int $expirationtime): array {
        [$code, $data] = $this->graph_write('POST', '/subscriptions', [
            'changeType' => 'created',
            'notificationUrl' => $notificationurl,
            'resource' => 'communications/callRecords',
            'expirationDateTime' => gmdate('Y-m-d\TH:i:s\Z', $expirationtime),
            'clientState' => $clientstate,
        ]);

        return [$code, $data];
    }

    /**
     * Prolonge un abonnement existant (avant son expiration).
     */
    public function renew_subscription(string $subscriptionid, int $expirationtime): array {
        [$code, $data] = $this->graph_write('PATCH', "/subscriptions/{$subscriptionid}", [
            'expirationDateTime' => gmdate('Y-m-d\TH:i:s\Z', $expirationtime),
        ]);

        return [$code, $data];
    }

    /**
     * Récupère les détails complets d'un appel/réunion Teams précis, une fois
     * son identifiant connu (reçu via notification webhook).
     */
    public function get_call_record(string $callid, string $expand = ''): ?object {
        $query = $expand ? ['$expand' => $expand] : [];
        [$code, $data] = $this->graph_get("/communications/callRecords/{$callid}", $query);

        if ($code !== 200) {
            return null;
        }

        return $data;
    }

    /**
     * Résout l'object ID Azure AD (GUID) correspondant à un UPN/email.
     *
     * IMPORTANT : l'API /communications/callRecords ne renvoie JAMAIS
     * organizer.identity.user.userPrincipalName — seulement son "id" (object
     * ID Azure AD). Comparer l'organisateur d'un callRecord à un tuteur ne
     * peut donc se faire que par ID, jamais par email/UPN. Cette méthode
     * fait la résolution UPN -> ID une fois, puis met en cache (7 jours,
     * ce mapping ne change quasiment jamais) pour éviter un appel Graph
     * supplémentaire à chaque synchronisation.
     */
    public function resolve_user_id(string $upn): ?string {
        if (empty($upn)) {
            return null;
        }

        $cache = \cache::make('local_teamssessions', 'aaduserids');
        $cachekey = md5(strtolower($upn));
        $cached = $cache->get($cachekey);
        if ($cached !== false) {
            return $cached ?: null;
        }

        [$code, $data] = $this->graph_get('/users/' . rawurlencode($upn), ['$select' => 'id']);

        $id = ($code === 200 && !empty($data->id)) ? $data->id : null;
        // On met aussi en cache les échecs (chaîne vide) pour ne pas
        // re-interroger Graph en boucle pour un tuteur introuvable côté AAD.
        $cache->set($cachekey, $id ?? '');

        return $id;
    }

    /**
     * Compte les "vrais" participants humains dans un tableau participants
     * de callRecord, en excluant les bots système (bot d'enregistrement,
     * bot audio, etc.) : dans ce tenant, ces bots apparaissent bien comme
     * "user" mais avec displayName null, contrairement aux vraies personnes.
     */
    public static function count_real_participants(array $participants): int {
        $count = 0;
        foreach ($participants as $p) {
            if (!empty($p->user->displayName)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Cherche la réunion en ligne d'un organisateur correspondant à un joinWebUrl donné.
     *
     * @param string $organizeruserid ID Entra (object id) ou UPN de l'organisateur (le tuteur)
     * @param string $joinurl URL de jonction Teams stockée côté Moodle
     * @return object|null propriétés Graph "onlineMeeting" (id, subject, ...)
     */
    public function find_online_meeting(string $organizeruserid, string $joinurl): ?object {
        // Le filtre JoinWebUrl doit être une correspondance exacte côté Graph.
        $filter = "JoinWebUrl eq '" . str_replace("'", "''", $joinurl) . "'";
        [$code, $data] = $this->graph_get("/users/{$organizeruserid}/onlineMeetings", ['$filter' => $filter]);

        if ($code === 403) {
            throw new \moodle_exception(
                'error403accesspolicy',
                'local_teamssessions',
                '',
                null,
                get_string('error403accesspolicy', 'local_teamssessions')
            );
        }

        if ($code !== 200 || empty($data->value)) {
            return null;
        }

        return $data->value[0];
    }

    /**
     * Récupère les rapports de présence (attendance reports) d'une réunion :
     * dates réelles de début/fin, durée, nombre de participants, ET la liste
     * détaillée des personnes présentes (attendanceRecords, avec identité et
     * heures de connexion/déconnexion), via $expand pour éviter un appel
     * supplémentaire.
     *
     * @param string $organizeruserid
     * @param string $onlinemeetingid
     * @return array liste d'objets "meetingAttendanceReport" (chacun avec ->attendanceRecords)
     */
    public function get_attendance_reports(string $organizeruserid, string $onlinemeetingid): array {
        [$code, $data] = $this->graph_get(
            "/users/{$organizeruserid}/onlineMeetings/{$onlinemeetingid}/attendanceReports",
            ['$expand' => 'attendanceRecords']
        );

        if ($code !== 200 || empty($data->value)) {
            return [];
        }

        return $data->value;
    }

    /**
     * Repli : cherche dans les callRecords récents un enregistrement dont l'ID
     * de "chat thread" correspond au meetingId extrait du joinWebUrl. Moins fiable
     * que attendanceReports mais ne nécessite pas de retrouver l'onlineMeeting.
     */
    public function get_call_records_since(int $sincetimestamp): array {
        [$code, $data] = $this->fetch_call_records($sincetimestamp);

        if ($code !== 200 || empty($data->value)) {
            return [];
        }

        return $data->value;
    }

    /**
     * Version diagnostique : retourne le code HTTP brut et la réponse décodée,
     * pour pouvoir distinguer "0 résultat" d'une vraie erreur (403, 400...).
     */
    public function fetch_call_records(int $sincetimestamp): array {
        $since = gmdate('Y-m-d\TH:i:s\Z', $sincetimestamp);
        [$code, $data] = $this->graph_get('/communications/callRecords', [
            '$filter' => "startDateTime ge {$since}",
        ]);

        return [$code, $data];
    }
}
