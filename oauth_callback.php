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

require_once(__DIR__ . '/../../config.php');

use local_teamssessions\local\delegated_graph_client;

require_login();

$code = optional_param('code', '', PARAM_RAW);
$state = optional_param('state', '', PARAM_RAW);
$error = optional_param('error_description', '', PARAM_RAW);

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/local/teamssessions/oauth_callback.php');

$returnurl = new moodle_url('/local/teamssessions/connect.php');

if (empty($SESSION->local_teamssessions_oauth_state) || $state !== $SESSION->local_teamssessions_oauth_state) {
    unset($SESSION->local_teamssessions_oauth_state);
    redirect($returnurl, get_string('oauthstatemismatch', 'local_teamssessions'), null, \core\output\notification::NOTIFY_ERROR);
}
unset($SESSION->local_teamssessions_oauth_state);

if (!empty($error) || empty($code)) {
    redirect($returnurl, get_string('oautherror', 'local_teamssessions', $error), null, \core\output\notification::NOTIFY_ERROR);
}

$client = new delegated_graph_client();
$ok = $client->exchange_code($code, $USER->id);

if ($ok) {
    redirect($returnurl, get_string('oauthsuccess', 'local_teamssessions'), null, \core\output\notification::NOTIFY_SUCCESS);
} else {
    redirect($returnurl, get_string('oautherror', 'local_teamssessions', ''), null, \core\output\notification::NOTIFY_ERROR);
}
