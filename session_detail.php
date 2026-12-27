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
require_once(__DIR__ . '/lib.php');

use local_teamssessions\local\log_scanner;
use local_teamssessions\local\graph_client;
use local_teamssessions\local\audience;

$logid = required_param('logid', PARAM_INT);

global $DB;
$log = $DB->get_record('local_teamssessions_log', ['id' => $logid], '*', MUST_EXIST);
$activity = $DB->get_record('local_teamssessions_act', ['id' => $log->activityid], '*', MUST_EXIST);
$course = get_course($activity->courseid);

require_login($course);
$context = context_course::instance($course->id);
if (!has_capability('local/teamssessions:viewcategory', $context)) {
    require_capability('local/teamssessions:view', $context);
}
// Un enseignant n'ouvre que le détail de ses propres séances ; le gestionnaire de
// catégorie (ou l'administrateur) peut ouvrir celui de tous les tuteurs.
// Tuteur de la séance = celui qui l'a lancée (plusieurs tuteurs possibles par activité).
$launcherid = (int)($log->userid ?: $activity->tutorid);
if (!local_teamssessions_can_view_all_tutors($context) && $launcherid !== (int)$USER->id) {
    throw new required_capability_exception($context, 'local/teamssessions:viewcategory', 'nopermissions', '');
}

$PAGE->set_context($context);
$PAGE->set_url('/local/teamssessions/session_detail.php', ['logid' => $logid]);
$PAGE->set_title(get_string('pluginname', 'local_teamssessions'));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($activity->name) . ' — ' . userdate($log->starttime));

// Liste des étudiants inscrits (rôle "student") dans ce cours.
$enrolled = get_enrolled_users($context, 'moodle/course:isincompletionreports', 0, 'u.*', null, 0, 0, true);
$students = [];
foreach ($enrolled as $user) {
    $roles = get_user_roles($context, $user->id);
    foreach ($roles as $role) {
        if ($role->shortname === 'student') {
            $students[] = $user;
            break;
        }
    }
}

// Une activité par groupe : seuls les apprenants de ce groupe sont attendus ; sinon toute la classe.
$audienceids = audience::students_audience((int)$course->id, (int)$activity->cmid, $launcherid ?: null);
if ($audienceids !== null) {
    $audienceset = array_flip($audienceids);
    $students = array_values(array_filter($students, fn($u) => isset($audienceset[(int)$u->id])));
}

$confirmedbygraph = in_array($log->source, ['graph', 'graph_enriched', 'graph_delegated', 'graph_webhook'], true) && !empty($log->rawjson);

if ($confirmedbygraph) {
    echo html_writer::tag('div', get_string('sourcegraph', 'local_teamssessions'), ['class' => 'alert alert-success']);

    $report = json_decode($log->rawjson);
    $attendees = [];
    $attendeesbyid = [];
    if (!empty($report->attendanceRecords)) {
        // Format "attendanceReport" (rapport de présence détaillé) : contient
        // un vrai email, on peut matcher directement.
        foreach ($report->attendanceRecords as $record) {
            $email = $record->emailAddress ?? ($record->identity->userPrincipalName ?? null);
            if ($email) {
                $attendees[strtolower($email)] = $record;
            }
        }
    } else if (!empty($report->participants)) {
        // Format "callRecord" (reçu via CallRecords/le webhook) : structure
        // PLATE (pas de wrapper "identity"), et surtout AUCUN email/UPN
        // disponible ici — seulement un id Azure AD et un displayName. On ne
        // peut donc pas matcher par email : on résout l'ID Azure AD de
        // chaque étudiant inscrit (mis en cache 7j, voir
        // graph_client::resolve_user_id) et on compare les ID.
        $graph = new graph_client();
        foreach ($report->participants as $participant) {
            $pid = $participant->user->id ?? null;
            $displayname = $participant->user->displayName ?? null;
            // Les bots système (enregistrement, audio) apparaissent aussi
            // dans ce tableau mais avec displayName vide : on les ignore.
            if (!$pid || !$displayname) {
                continue;
            }
            $attendeesbyid[strtolower($pid)] = $participant;
        }
    }

    // Pour le format callRecord (attendeesbyid), il faut résoudre l'ID Azure
    // AD de chaque étudiant pour pouvoir le comparer — pas d'email dispo
    // dans ce format. Résolution mise en cache 7j (voir resolve_user_id).
    $graphforstudents = !empty($attendeesbyid) ? new graph_client() : null;
    $matchedids = [];
    $studentrows = [];

    // Premier passage : détermine la présence de chaque étudiant (sans rien
    // afficher), pour pouvoir ensuite reconnaître le tuteur AVANT le tableau.
    foreach ($students as $student) {
        $email = strtolower($student->email);
        $present = isset($attendees[$email]);

        if (!$present && $graphforstudents && !empty($student->email)) {
            $studentaadid = $graphforstudents->resolve_user_id($student->email);
            if ($studentaadid && isset($attendeesbyid[strtolower($studentaadid)])) {
                $present = true;
                $matchedids[strtolower($studentaadid)] = true;
            }
        }

        $studentrows[] = ['student' => $student, 'present' => $present];
    }

    // Tuteur non affecté à un groupe et activité partagée : Moodle ne sait pas quel groupe a été
    // invité à cette séance. On le déduit des participants réels : le(s) groupe(s) le plus
    // représenté(s) parmi les apprenants présents. Les absents ne sont alors listés que parmi les
    // membres de ce(s) groupe(s) ; les présents restent toujours affichés, quel que soit leur groupe.
    $inferredgroups = [];
    if ($audienceids === null && !empty($attendeesbyid)) {
        $counts = [];
        foreach ($studentrows as $r) {
            if (!$r['present']) {
                continue;
            }
            foreach (audience::user_group_ids((int)$course->id, (int)$r['student']->id) as $gid) {
                $counts[$gid] = ($counts[$gid] ?? 0) + 1;
            }
        }
        if (!empty($counts)) {
            $max = max($counts);
            $inferredgroups = array_keys(array_filter($counts, fn($n) => $n === $max));
            $groupmembers = audience::group_member_ids($inferredgroups);
            $studentrows = array_values(array_filter($studentrows,
                fn($r) => $r['present'] || isset($groupmembers[(int)$r['student']->id])));
        }
    }

    // Résout l'ID Azure AD du tuteur pour le reconnaître explicitement (sinon
    // il apparaîtrait à tort comme "non rattaché à un compte Moodle", alors
    // qu'il a bien un compte : ce n'est juste pas un étudiant).
    $tutor = $launcherid ? $DB->get_record('user', ['id' => $launcherid]) : null;
    $tutoraadidforothers = ($tutor && !empty($tutor->email) && !empty($attendeesbyid))
        ? (new graph_client())->resolve_user_id($tutor->email) : null;

    $studentemails = array_map(fn($s) => strtolower($s->email), $students);
    $others = array_filter(array_keys($attendees), fn($email) => !in_array($email, $studentemails, true));
    $tutorpresent = false;
    foreach ($attendeesbyid as $pid => $participant) {
        if (isset($matchedids[$pid])) {
            continue;
        }
        if ($tutoraadidforothers && strcasecmp($pid, $tutoraadidforothers) === 0) {
            $tutorpresent = true;
            continue;
        }
        $others[] = $participant->user->displayName ?? $pid;
    }

    // Le tuteur est affiché avant la liste des participants : il est tout à
    // fait reconnu, ce n'est juste pas un "étudiant inscrit".
    if ($tutorpresent && $tutor) {
        echo html_writer::tag('p', get_string('tutorpresent', 'local_teamssessions', fullname($tutor)));
    }

    if (!empty($inferredgroups)) {
        global $CFG;
        require_once($CFG->libdir . '/grouplib.php');
        $groupnames = array_map(fn($gid) => format_string(groups_get_group_name($gid)), $inferredgroups);
        echo html_writer::tag('p', get_string('inferredgroups', 'local_teamssessions', implode(', ', $groupnames)),
            ['class' => 'text-muted']);
    }

    // Les présents en premier, plus lisible d'un coup d'œil.
    usort($studentrows, function ($a, $b) {
        return $b['present'] <=> $a['present'];
    });

    echo html_writer::start_tag('table', ['class' => 'generaltable', 'style' => 'width:100%']);
    echo html_writer::tag('thead', html_writer::tag('tr',
        html_writer::tag('th', get_string('col_student', 'local_teamssessions')) .
        html_writer::tag('th', get_string('col_present', 'local_teamssessions'))
    ));
    echo html_writer::start_tag('tbody');

    foreach ($studentrows as $row) {
        $badge = $row['present']
            ? html_writer::tag('span', get_string('present', 'local_teamssessions'), ['class' => 'badge badge-success'])
            : html_writer::tag('span', get_string('absent', 'local_teamssessions'), ['class' => 'badge badge-danger']);

        echo html_writer::tag('tr',
            html_writer::tag('td', fullname($row['student'])) .
            html_writer::tag('td', $badge)
        );
    }

    if (empty($students)) {
        echo html_writer::tag('tr', html_writer::tag('td', get_string('nostudents', 'local_teamssessions'), ['colspan' => 2]));
    }

    echo html_writer::end_tag('tbody');
    echo html_writer::end_tag('table');

    if (!empty($others)) {
        echo $OUTPUT->heading(get_string('otherattendees', 'local_teamssessions'), 4);
        echo html_writer::alist($others);
    }
} else {
    // Pas de confirmation Graph : on se base sur les clics Moodle des
    // étudiants autour de l'heure de lancement (même principe que le tuteur).
    echo html_writer::tag('div', get_string('sourcemoodlelog', 'local_teamssessions'), ['class' => 'alert alert-warning']);

    $window = (int)get_config('local_teamssessions', 'graphwindow') ?: (4 * HOURSECS);
    $clicks = log_scanner::get_students_near((int)$activity->id, (int)$log->starttime, $window);
    $clickeduserids = array_map(fn($c) => (int)$c->userid, $clicks);
    $clicksbyuser = [];
    foreach ($clicks as $c) {
        $clicksbyuser[(int)$c->userid] = $c;
    }

    echo html_writer::start_tag('table', ['class' => 'generaltable', 'style' => 'width:100%']);
    echo html_writer::tag('thead', html_writer::tag('tr',
        html_writer::tag('th', get_string('col_student', 'local_teamssessions')) .
        html_writer::tag('th', get_string('col_clicked', 'local_teamssessions')) .
        html_writer::tag('th', get_string('col_clicktime', 'local_teamssessions'))
    ));
    echo html_writer::start_tag('tbody');

    foreach ($students as $student) {
        $clicked = in_array((int)$student->id, $clickeduserids, true);
        $clicktime = $clicked ? userdate($clicksbyuser[(int)$student->id]->timecreated) : '-';

        $badge = $clicked
            ? html_writer::tag('span', get_string('clicked', 'local_teamssessions'), ['class' => 'badge badge-success'])
            : html_writer::tag('span', get_string('noclick', 'local_teamssessions'), ['class' => 'badge badge-secondary']);

        echo html_writer::tag('tr',
            html_writer::tag('td', fullname($student)) .
            html_writer::tag('td', $badge) .
            html_writer::tag('td', $clicktime)
        );
    }

    if (empty($students)) {
        echo html_writer::tag('tr', html_writer::tag('td', get_string('nostudents', 'local_teamssessions'), ['colspan' => 3]));
    }

    echo html_writer::end_tag('tbody');
    echo html_writer::end_tag('table');
}

echo $OUTPUT->footer();
