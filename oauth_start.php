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
require_sesskey();

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/local/teamssessions/oauth_start.php');

$client = new delegated_graph_client();
if (!$client->is_configured()) {
    redirect(new moodle_url('/local/teamssessions/index.php'),
        get_string('oauthnotconfigured', 'local_teamssessions'), null, \core\output\notification::NOTIFY_ERROR);
}

$state = bin2hex(random_bytes(16));
$SESSION->local_teamssessions_oauth_state = $state;

redirect($client->get_authorize_url($state));
