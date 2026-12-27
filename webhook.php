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

// Endpoint PUBLIC appelé directement par les serveurs Microsoft — pas de
// require_login() ici, c'est normal et voulu. La légitimité de chaque
// notification est vérifiée via le "clientState" partagé (voir
// subscription_manager), pas via une session Moodle.

require_once(__DIR__ . '/../../config.php');

// 1. Poignée de main de validation, envoyée par Microsoft au moment de la
// création de l'abonnement : il faut renvoyer le token tel quel, en texte
// brut, avec un code 200, très rapidement.
$validationtoken = optional_param('validationToken', '', PARAM_RAW);
if ($validationtoken !== '') {
    header('Content-Type: text/plain');
    header('X-Content-Type-Options: nosniff');
    http_response_code(200);
    echo $validationtoken;
    exit;
}

// 2. Notification réelle (fin d'appel Teams).
global $DB;

$raw = file_get_contents('php://input');
$body = json_decode($raw);

if (empty($body->value) || !is_array($body->value)) {
    http_response_code(202);
    exit;
}

$expectedstate = $DB->get_field('local_teamssessions_sub', 'clientstate', [], IGNORE_MULTIPLE);

foreach ($body->value as $notification) {
    // Rejette toute notification dont le clientState ne correspond pas à
    // celui généré lors de la création de l'abonnement — protège contre des
    // notifications falsifiées envoyées par un tiers.
    if (empty($expectedstate) || empty($notification->clientState)
            || !hash_equals($expectedstate, $notification->clientState)) {
        continue;
    }

    $callid = $notification->resourceData->id ?? null;
    if (empty($callid)) {
        continue;
    }

    if (!$DB->record_exists('local_teamssessions_notif', ['graphcallid' => $callid])) {
        $DB->insert_record('local_teamssessions_notif', (object)[
            'graphcallid' => $callid,
            'processed' => 0,
            'timecreated' => time(),
        ]);
    }
}

// Microsoft attend un accusé de réception rapide ; le traitement détaillé
// (récupération des détails de l'appel, corrélation avec les cours) se fait
// séparément dans la tâche planifiée sync_sessions_task.
http_response_code(202);
