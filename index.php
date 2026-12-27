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
require_once($CFG->libdir . '/adminlib.php');

use local_teamssessions\local\sessions_table;

$courseid = optional_param('courseid', 0, PARAM_INT);
$categoryid = optional_param('categoryid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
$statusfilter = optional_param('statusfilter', '', PARAM_ALPHA);
$selectedtutor = optional_param('tutorid', 0, PARAM_INT);

// $tutorfilter : si renseigné, le rapport est limité aux séances de ce tuteur
// (cas d'un enseignant qui consulte le rapport de son propre cours).
$tutorfilter = null;

if ($categoryid) {
    // Rapport au niveau d'une catégorie : réservé aux gestionnaires de cette
    // catégorie (capacité viewcategory), et limité à ses cours.
    require_login();
    $category = core_course_category::get($categoryid);
    $context = context_coursecat::instance($categoryid);
    require_capability('local/teamssessions:viewcategory', $context);
    $PAGE->set_context($context);
    $PAGE->set_url('/local/teamssessions/index.php', ['categoryid' => $categoryid]);
    $PAGE->set_title(get_string('pluginname', 'local_teamssessions') . ' - ' . $category->get_formatted_name());
    $PAGE->set_heading($category->get_formatted_name());
    $PAGE->set_pagelayout('report');
    $courseid = 0;
} else if ($courseid) {
    $course = get_course($courseid);
    require_login($course);
    $context = context_course::instance($courseid);
    if (!has_capability('local/teamssessions:viewcategory', $context)) {
        require_capability('local/teamssessions:view', $context);
    }
    // Un enseignant ne voit que ses propres séances ; le gestionnaire de la
    // catégorie (ou l'administrateur) voit celles de tous les tuteurs du cours.
    if (!local_teamssessions_can_view_all_tutors($context)) {
        $tutorfilter = (int)$USER->id;
    }
    $PAGE->set_context($context);
    $PAGE->set_url('/local/teamssessions/index.php', ['courseid' => $courseid]);
    $PAGE->set_title(get_string('pluginname', 'local_teamssessions') . ' - ' . format_string($course->fullname));
    $PAGE->set_heading(format_string($course->fullname));
} else {
    require_login();
    $context = context_system::instance();
    require_capability('local/teamssessions:viewall', $context);
    $PAGE->set_context($context);
    $PAGE->set_url('/local/teamssessions/index.php');
    $PAGE->set_title(get_string('pluginname', 'local_teamssessions'));
    $PAGE->set_heading(get_string('pluginname', 'local_teamssessions'));
    $PAGE->set_pagelayout('report');
}

// Un enseignant simple reste limité à ses propres séances (aucune liste de tuteurs) ;
// pour les autres profils (administrateur, gestionnaire de catégorie), le tuteur
// choisi dans la liste filtre le rapport.
$showtutorfilter = ($tutorfilter === null);
if ($showtutorfilter && $selectedtutor) {
    $tutorfilter = $selectedtutor;
}

$table = new sessions_table('teamssessions-' . $courseid . '-' . $categoryid, $courseid ?: null, $statusfilter,
    $categoryid ?: null, $tutorfilter);
$baseparams = ['courseid' => $courseid, 'categoryid' => $categoryid];
if ($statusfilter !== '') {
    $baseparams['statusfilter'] = $statusfilter;
}
if ($showtutorfilter && $selectedtutor) {
    $baseparams['tutorid'] = $selectedtutor;
}
$PAGE->set_url('/local/teamssessions/index.php', $baseparams);
$table->define_baseurl($PAGE->url);

// Le déclenchement du téléchargement doit se faire AVANT toute sortie HTML,
// sinon le fichier exporté (CSV/Excel) est corrompu par le HTML de la page.
$table->is_downloading($download, 'teams_sessions', get_string('reportheading', 'local_teamssessions'));

if (!$table->is_downloading()) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('reportheading', 'local_teamssessions'));

    // Génération à la demande : l'administrateur (vue globale), le gestionnaire de catégorie (sa catégorie)
    // et l'enseignant (son cours) peuvent la lancer sur LEUR périmètre. Dans une vue de cours ou de
    // catégorie, l'accès à la page est déjà contrôlé plus haut.
    if ($courseid || $categoryid || has_capability('local/teamssessions:managesync', context_system::instance())) {
        $syncurl = new moodle_url('/local/teamssessions/sync.php',
            ['sesskey' => sesskey(), 'courseid' => $courseid, 'categoryid' => $categoryid]);
        echo html_writer::div(
            html_writer::link($syncurl, get_string('synchronisenow', 'local_teamssessions'), ['class' => 'btn btn-danger']),
            'mb-3'
        );
    }

    // Accès aux statistiques (mêmes périmètre et filtres que le rapport).
    $statsparams = ['courseid' => $courseid, 'categoryid' => $categoryid];
    if ($showtutorfilter && $selectedtutor) {
        $statsparams['tutorid'] = $selectedtutor;
    }
    echo html_writer::div(
        html_writer::link(new moodle_url('/local/teamssessions/stats.php', $statsparams), get_string('statistics', 'local_teamssessions'),
            ['class' => 'btn', 'style' => 'background-color:#2B4C7E;border-color:#2B4C7E;color:#fff;']),
        'mb-3'
    );

    $statusoptions = [
        '' => get_string('allstatuses', 'local_teamssessions'),
        'notlaunched' => get_string('statusnotlaunched', 'local_teamssessions'),
        'clickonly' => get_string('clickonly', 'local_teamssessions'),
        'confirmed' => get_string('confirmedteams', 'local_teamssessions'),
    ];
    echo html_writer::start_tag('form', ['method' => 'get', 'action' => new moodle_url('/local/teamssessions/index.php'), 'class' => 'form-inline mb-3']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'categoryid', 'value' => $categoryid]);
    echo html_writer::tag('label', get_string('col_confirmation', 'local_teamssessions'), ['for' => 'statusfilter', 'class' => 'mr-2']);
    echo html_writer::select($statusoptions, 'statusfilter', $statusfilter, false,
        ['id' => 'statusfilter', 'class' => 'custom-select mr-2', 'onchange' => 'this.form.submit()']);
    if ($showtutorfilter) {
        $tutoroptions = ['' => get_string('alltutors', 'local_teamssessions')]
            + sessions_table::get_tutor_options($courseid ?: null, $categoryid ?: null);
        echo html_writer::tag('label', get_string('col_tutor', 'local_teamssessions'), ['for' => 'tutorid', 'class' => 'ml-3 mr-2']);
        echo html_writer::select($tutoroptions, 'tutorid', $selectedtutor ?: '', false,
            ['id' => 'tutorid', 'class' => 'custom-select mr-2', 'onchange' => 'this.form.submit()']);
    }
    echo html_writer::tag('noscript', html_writer::empty_tag('input', ['type' => 'submit', 'value' => get_string('filterapply', 'local_teamssessions'), 'class' => 'btn btn-secondary']));
    echo html_writer::end_tag('form');
}

$table->out(50, true);

if (!$table->is_downloading()) {
    echo $OUTPUT->footer();
}
