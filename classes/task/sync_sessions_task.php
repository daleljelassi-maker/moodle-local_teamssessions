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

namespace local_teamssessions\task;

defined('MOODLE_INTERNAL') || die();

use local_teamssessions\local\scanner;
use local_teamssessions\local\sync_service;
use local_teamssessions\local\notification_processor;

class sync_sessions_task extends \core\task\scheduled_task {

    public function get_name() {
        return get_string('tasksyncsessions', 'local_teamssessions');
    }

    public function execute() {
        mtrace('local_teamssessions: scanning courses for Teams activities...');
        $detected = scanner::scan_all_courses();
        mtrace("  -> {$detected} Teams activities detected or updated.");

        mtrace('local_teamssessions: synchronising with Microsoft Graph...');
        $service = new sync_service();
        [$processed, $added] = $service->sync_all();
        mtrace("  -> {$processed} activities processed, {$added} new sessions recorded.");

        mtrace('local_teamssessions: processing pending webhook notifications...');
        $matched = notification_processor::process_pending();
        mtrace("  -> {$matched} notifications matched to a session.");
    }
}
