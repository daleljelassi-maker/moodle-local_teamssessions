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

use local_teamssessions\local\scanner;
use local_teamssessions\local\sync_service;
use local_teamssessions\local\subscription_manager;
use local_teamssessions\local\notification_processor;

require_login();
require_sesskey();

$courseid = optional_param('courseid', 0, PARAM_INT);
$categoryid = optional_param('categoryid', 0, PARAM_INT);

// La génération se fait sur le périmètre de l'utilisateur :
//  - site entier : administrateur (droit managesync) ;
//  - une catégorie : gestionnaire de cette catégorie (droit viewcategory sur la catégorie) ;
//  - un cours : enseignant du cours (droit view) ou gestionnaire de sa catégorie.
$issiteadmin = has_capability('local/teamssessions:managesync', context_system::instance());
$courseids = [];

if ($categoryid) {
    $category = core_course_category::get($categoryid);
    $context = context_coursecat::instance($categoryid);
    require_capability('local/teamssessions:viewcategory', $context);
    $catids = array_merge([$categoryid], $category->get_all_children_ids());
    [$insql, $inparams] = $DB->get_in_or_equal($catids);
    $courseids = $DB->get_fieldset_select('course', 'id', "category $insql", $inparams);
    $courseid = 0;
    $scopekey = 'cat' . $categoryid;
    $redirect = new moodle_url('/local/teamssessions/index.php', ['categoryid' => $categoryid]);
} else if ($courseid) {
    $course = get_course($courseid);
    $context = context_course::instance($courseid);
    if (!$issiteadmin && !has_capability('local/teamssessions:viewcategory', $context)) {
        require_capability('local/teamssessions:view', $context);
    }
    $courseids = [$courseid];
    $scopekey = 'course' . $courseid;
    $redirect = new moodle_url('/local/teamssessions/index.php', ['courseid' => $courseid]);
} else {
    $context = context_system::instance();
    require_capability('local/teamssessions:managesync', $context);
    $scopekey = 'all';
    $redirect = new moodle_url('/local/teamssessions/index.php');
}

$PAGE->set_context($context);
$PAGE->set_url('/local/teamssessions/sync.php');

// Garde-fou : hors administrateur, une même génération ne peut pas être relancée plus d'une fois
// toutes les 2 minutes sur un même périmètre (évite de surcharger Moodle et Microsoft Graph).
if (!$issiteadmin) {
    $last = (int)get_config('local_teamssessions', 'lastsync_' . $scopekey);
    if (time() - $last < 2 * MINSECS) {
        redirect($redirect, get_string('toosoon', 'local_teamssessions'),
            null, \core\output\notification::NOTIFY_INFO);
    }
    set_config('lastsync_' . $scopekey, time(), 'local_teamssessions');
}

core_php_time_limit::raise(300);

$service = new sync_service();
$detected = 0;
$processed = 0;
$added = 0;

if (empty($courseids) && !$categoryid && !$courseid) {
    // Site entier.
    $detected = scanner::scan_all_courses();
    [$processed, $added] = $service->sync_all(null);
} else {
    foreach ($courseids as $cid) {
        $detected += scanner::scan_course((int)$cid);
        [$p, $a] = $service->sync_all((int)$cid);
        $processed += $p;
        $added += $a;
    }
}

// L'abonnement Microsoft est une infrastructure commune : seul l'administrateur le (re)vérifie.
if ($issiteadmin) {
    (new subscription_manager())->ensure_subscription();
}
notification_processor::process_pending();

redirect($redirect, get_string('syncdone', 'local_teamssessions', (object)[
    'detected' => $detected,
    'processed' => $processed,
    'added' => $added,
]));
