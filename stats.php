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

/**
 * Statistiques du suivi des classes virtuelles : par jour / semaine / mois, avec
 * comparaison par catégorie (vue globale) ou par tuteur (vue catégorie / cours).
 * Mêmes périmètres et mêmes droits que le rapport (index.php).
 */
require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/csvlib.class.php');

use local_teamssessions\local\stats_service;
use local_teamssessions\local\sessions_table;

$courseid = optional_param('courseid', 0, PARAM_INT);
$categoryid = optional_param('categoryid', 0, PARAM_INT);
$selectedtutor = optional_param('tutorid', 0, PARAM_INT);
$granularity = optional_param('granularity', 'week', PARAM_ALPHA);
$fromstr = optional_param('from', '', PARAM_RAW_TRIMMED);
$tostr = optional_param('to', '', PARAM_RAW_TRIMMED);
$download = optional_param('download', 0, PARAM_BOOL);

// ------------------------------------------------------------------ Accès (comme index.php)
$tutorfilter = null;   // forcé pour un enseignant simple : il ne voit que ses séances.
$scopetitle = get_string('pluginname', 'local_teamssessions');

if ($categoryid) {
    require_login();
    $category = core_course_category::get($categoryid);
    $context = context_coursecat::instance($categoryid);
    require_capability('local/teamssessions:viewcategory', $context);
    $scopetitle = $category->get_formatted_name();
    $courseid = 0;
} else if ($courseid) {
    $course = get_course($courseid);
    require_login($course);
    $context = context_course::instance($courseid);
    if (!has_capability('local/teamssessions:viewcategory', $context)) {
        require_capability('local/teamssessions:view', $context);
    }
    if (!local_teamssessions_can_view_all_tutors($context)) {
        $tutorfilter = (int)$USER->id;
    }
    $scopetitle = format_string($course->fullname);
} else {
    require_login();
    $context = context_system::instance();
    require_capability('local/teamssessions:viewall', $context);
}

$showtutorfilter = ($tutorfilter === null);
if ($showtutorfilter && $selectedtutor) {
    $tutorfilter = $selectedtutor;
}

// Regroupement : catégorie dans la vue globale, tuteur dans une catégorie / un cours ;
// aucun pour un enseignant simple (il ne se compare à personne).
if (!$showtutorfilter) {
    $groupby = 'none';
} else if (!$courseid && !$categoryid) {
    $groupby = 'category';
} else {
    $groupby = 'tutor';
}

$PAGE->set_context($context);

// ------------------------------------------------------------------ Période
$tz = core_date::get_user_timezone_object();

function local_teamssessions_parse_ymd(string $s, DateTimeZone $tz, bool $endofday): ?int {
    $d = DateTime::createFromFormat('Y-m-d', $s, $tz);
    if (!$d || $d->format('Y-m-d') !== $s) {
        return null;
    }
    $endofday ? $d->setTime(23, 59, 59) : $d->setTime(0, 0, 0);
    return $d->getTimestamp();
}

$to = local_teamssessions_parse_ymd($tostr, $tz, true);
if ($to === null) {
    $d = new DateTime('today', $tz);
    $d->setTime(23, 59, 59);
    $to = $d->getTimestamp();
}
$from = local_teamssessions_parse_ymd($fromstr, $tz, false);
if ($from === null) {
    $d = new DateTime('@' . $to);
    $d->setTimezone($tz);
    $d->modify('-89 days')->setTime(0, 0, 0);
    $from = $d->getTimestamp();
}
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

if (!in_array($granularity, ['day', 'week', 'month'], true)) {
    $granularity = 'week';
}
// Garde-fou : trop de points illisibles sur un graphique.
$days = (int)ceil(($to - $from) / DAYSECS);
$granularitynote = '';
if ($granularity === 'day' && $days > 120) {
    $granularity = 'week';
    $granularitynote = get_string('notedaytoolong', 'local_teamssessions');
}
if ($granularity === 'week' && $days > 730) {
    $granularity = 'month';
    $granularitynote = get_string('noteweektoolong', 'local_teamssessions');
}

$fromvalue = (new DateTime('@' . $from))->setTimezone($tz)->format('Y-m-d');
$tovalue = (new DateTime('@' . $to))->setTimezone($tz)->format('Y-m-d');

$data = stats_service::compute($courseid ?: null, $categoryid ?: null, $tutorfilter, $from, $to, $granularity, $groupby);

$urlparams = [
    'courseid' => $courseid, 'categoryid' => $categoryid, 'granularity' => $granularity,
    'from' => $fromvalue, 'to' => $tovalue,
];
if ($showtutorfilter && $selectedtutor) {
    $urlparams['tutorid'] = $selectedtutor;
}

// ------------------------------------------------------------------ Export CSV
if ($download) {
    $granlabel = ['day' => get_string('day', 'local_teamssessions'), 'week' => get_string('week', 'local_teamssessions'), 'month' => get_string('month', 'local_teamssessions')][$granularity];
    $csv = new csv_export_writer();
    $csv->set_filename('teams_session_statistics_' . date('Ymd'));
    $csv->add_data([get_string('statstitle', 'local_teamssessions'), $scopetitle]);
    $csv->add_data([get_string('period', 'local_teamssessions'), $fromvalue, $tovalue, get_string('grouping', 'local_teamssessions') . ': ' . $granlabel]);
    $csv->add_data([]);
    $csv->add_data([get_string('keyfigures', 'local_teamssessions')]);
    $csv->add_data([get_string('launched', 'local_teamssessions'), $data->total]);
    $csv->add_data([get_string('joined', 'local_teamssessions'), $data->confirmed]);
    $csv->add_data([get_string('notjoined', 'local_teamssessions'), $data->clickonly]);
    $csv->add_data([get_string('neveractivities', 'local_teamssessions'), $data->never]);
    $csv->add_data([get_string('joinrate', 'local_teamssessions'), $data->confirmrate]);
    $csv->add_data([get_string('totalmin', 'local_teamssessions'), (int)round($data->durationsum / 60)]);
    $csv->add_data([get_string('avgmin', 'local_teamssessions'), (int)round($data->avgduration / 60)]);
    $csv->add_data([get_string('avgparticipants', 'local_teamssessions'), $data->avgparticipants]);
    $csv->add_data([]);
    $csv->add_data([get_string('trend', 'local_teamssessions'), get_string('launched', 'local_teamssessions'), get_string('joined', 'local_teamssessions')]);
    foreach ($data->labels as $i => $label) {
        $csv->add_data([$label, $data->series_total[$i], $data->series_confirmed[$i]]);
    }
    if (!empty($data->groups)) {
        $csv->add_data([]);
        $csv->add_data([$groupby === 'category' ? get_string('bycategory', 'local_teamssessions') : get_string('bytutor', 'local_teamssessions'),
            get_string('joined', 'local_teamssessions'), get_string('notjoined', 'local_teamssessions'), get_string('never', 'local_teamssessions')]);
        foreach ($data->groups as $g) {
            $csv->add_data([$g['name'], $g['confirmed'], $g['clickonly'], $g['never']]);
        }
    }
    if (!empty($data->topactive)) {
        $csv->add_data([]);
        $csv->add_data([get_string('topactive', 'local_teamssessions'), get_string('joinedsessions', 'local_teamssessions'), get_string('notjoinedshort', 'local_teamssessions'), get_string('totalmin', 'local_teamssessions'), get_string('avgparticipants', 'local_teamssessions')]);
        foreach ($data->topactive as $t) {
            $csv->add_data([$t->name, $t->confirmed, $t->clickonly, (int)round($t->duration / 60), $t->avgparticipants]);
        }
    }
    if (!empty($data->inactive)) {
        $csv->add_data([]);
        $csv->add_data([get_string('inactive', 'local_teamssessions'), get_string('notjoinedsessions', 'local_teamssessions'), get_string('teamsactivities', 'local_teamssessions')]);
        foreach ($data->inactive as $t) {
            $csv->add_data([$t->name, $t->clickonly, $t->acts]);
        }
    }
    $csv->download_file();
    exit;
}

// ------------------------------------------------------------------ Page
$PAGE->set_url('/local/teamssessions/stats.php', $urlparams);
$PAGE->set_title(get_string('statistics', 'local_teamssessions') . ' - ' . $scopetitle);
$PAGE->set_heading($scopetitle);
if (!$courseid) {
    $PAGE->set_pagelayout('report');
}

// Chart colours.
const TSX_BLUE = '#2B4C7E';
const TSX_GREEN = '#1E7A46';
const TSX_SLATE = '#6B7A8F';
const TSX_PALE = '#C9D3E0';
const TSX_RED = '#C0392B';

function local_teamssessions_kpi(string $label, string $value, string $color, string $sub = ''): string {
    $html = html_writer::tag('div', s($label), ['style' => 'font-size:.85rem;color:#4b5b63;']);
    $html .= html_writer::tag('div', s($value), ['style' => "font-size:1.9rem;font-weight:700;color:$color;line-height:1.2;"]);
    if ($sub !== '') {
        $html .= html_writer::tag('div', s($sub), ['style' => 'font-size:.8rem;color:#6b7b84;']);
    }
    return html_writer::tag('div', $html, ['style' =>
        "flex:1 1 170px;min-width:160px;background:#f4f7f8;border-left:5px solid $color;border-radius:6px;padding:10px 14px;"]);
}

/**
 * Axe des valeurs : entiers uniquement, démarre à 0 (sans cela, un graphique vide
 * affichait -1 / +1 et des graduations décimales).
 */
function local_teamssessions_axis(\core\chart_base $chart, int $maxvalue): void {
    $y = $chart->get_yaxis(0, true);
    $y->set_min(0);
    $y->set_max(max(4, (int)ceil($maxvalue * 1.15)));
    if ($maxvalue <= 10) {
        $y->set_stepsize(1);
    }
}

function local_teamssessions_card(string $title, string $inner): string {
    return html_writer::tag('div',
        html_writer::tag('h5', s($title), ['style' => 'color:' . TSX_BLUE . ';font-weight:700;margin-bottom:.6rem;']) . $inner,
        ['class' => 'tsx-chart-card', 'style' => 'min-width:0;overflow:hidden;background:#fff;border:1px solid ' . TSX_PALE .
            ';border-radius:8px;padding:14px;']);
}

function local_teamssessions_table(array $headers, array $rows): string {
    $thead = '';
    foreach ($headers as $h) {
        $thead .= html_writer::tag('th', s($h), ['style' => 'background:' . TSX_BLUE . ';color:#fff;padding:6px 10px;']);
    }
    $tbody = '';
    foreach ($rows as $r) {
        $cells = '';
        foreach ($r as $cell) {
            $cells .= html_writer::tag('td', s((string)$cell), ['style' => 'padding:6px 10px;']);
        }
        $tbody .= html_writer::tag('tr', $cells);
    }
    return html_writer::tag('table', html_writer::tag('thead', html_writer::tag('tr', $thead)) .
        html_writer::tag('tbody', $tbody), ['class' => 'generaltable', 'style' => 'width:100%;']);
}

echo $OUTPUT->header();

// Impression (bouton « Imprimer » ou Ctrl+P) : on garde le titre, les chiffres clés et les
// graphiques ; on retire menus, boutons et filtres, et on passe en paysage.
echo html_writer::tag('style', '
.tsx-printonly { display:none; }
@page { size: A4 landscape; margin: 10mm; }
@media print {
  * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  html, body { background:#fff !important; }
  .tsx-noprint, .navbar, nav.navbar, .fixed-top, .drawer, .drawer-toggles, [data-region="drawer"],
  .secondary-navigation, .tertiary-navigation, #page-navbar, .breadcrumb, #page-footer,
  #goto-top-link, .btn-footer-popover, .chart-table { display:none !important; }
  body, body.drawers, #page, #page.drawers, #page-content, #region-main-box, #region-main, .main-inner {
    margin:0 !important; padding:0 !important; max-width:none !important; width:100% !important; }
  .tsx-printonly { display:block !important; margin:0 0 10px 0; }
  .tsx-kpis { display:grid !important; grid-template-columns:repeat(4, minmax(0,1fr)); gap:8px !important; }
  .tsx-kpis > div { min-width:0 !important; }
  .tsx-grid { grid-template-columns:repeat(2, minmax(0,1fr)) !important; gap:10px !important; }
  .tsx-chart-card { break-inside:avoid; page-break-inside:avoid; }
}
');

$granword = ['day' => get_string('byday', 'local_teamssessions'), 'week' => get_string('byweek', 'local_teamssessions'), 'month' => get_string('bymonth', 'local_teamssessions')][$granularity];
$tutorlabel = get_string('alltutors', 'local_teamssessions');
if (!$showtutorfilter) {
    $tutorlabel = get_string('ownsessions', 'local_teamssessions', fullname($USER));
} else if ($selectedtutor) {
    $opts = sessions_table::get_tutor_options($courseid ?: null, $categoryid ?: null);
    $tutorlabel = $opts[$selectedtutor] ?? $tutorlabel;
}
$printdate = userdate(time(), get_string('strftimedatetimeshort', 'langconfig'));
echo html_writer::div(
    html_writer::div(s($scopetitle), '', ['style' => 'font-size:1.1rem;font-weight:600;color:' . TSX_BLUE . ';']) .
    html_writer::div(get_string('printfilters', 'local_teamssessions', (object)[
        'from' => userdate($from, get_string('strftimedatefullshort', 'langconfig')),
        'to' => userdate($to, get_string('strftimedatefullshort', 'langconfig')),
        'grouping' => $granword, 'tutor' => s($tutorlabel)]), '', ['style' => 'font-size:.9rem;']) .
    html_writer::div(get_string('printedon', 'local_teamssessions', $printdate), 'text-muted', ['style' => 'font-size:.8rem;']),
    'tsx-printonly');

echo html_writer::tag('h2', get_string('statstitle', 'local_teamssessions'),
    ['style' => 'color:' . TSX_BLUE . ';font-weight:700;border-bottom:3px solid ' . TSX_BLUE . ';padding-bottom:.4rem;']);

// Barre de navigation + filtres.
$reporturl = new moodle_url('/local/teamssessions/index.php', ['courseid' => $courseid, 'categoryid' => $categoryid]);
$csvurl = new moodle_url('/local/teamssessions/stats.php', $urlparams + ['download' => 1]);
echo html_writer::div(
    html_writer::link($reporturl, get_string('backtoreport', 'local_teamssessions'), ['class' => 'btn btn-outline-secondary mr-2']) .
    html_writer::link($csvurl, get_string('exportcsv', 'local_teamssessions'), ['class' => 'btn btn-secondary mr-2']) .
    html_writer::tag('button', get_string('print', 'local_teamssessions'), ['type' => 'button', 'class' => 'btn btn-secondary', 'onclick' => 'window.print()']),
    'mb-3 mt-2 tsx-noprint');

echo html_writer::start_tag('form', ['method' => 'get', 'action' => (new moodle_url('/local/teamssessions/stats.php'))->out(false),
    'class' => 'form-inline mb-3 tsx-noprint', 'style' => 'gap:.5rem;flex-wrap:wrap;']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'categoryid', 'value' => $categoryid]);
echo html_writer::tag('label', get_string('grouping', 'local_teamssessions'), ['for' => 'granularity']);
echo html_writer::select(['day' => get_string('byday', 'local_teamssessions'), 'week' => get_string('byweek', 'local_teamssessions'), 'month' => get_string('bymonth', 'local_teamssessions')], 'granularity',
    $granularity, false, ['id' => 'granularity', 'class' => 'custom-select']);
echo html_writer::tag('label', get_string('datefrom', 'local_teamssessions'), ['for' => 'from']);
echo html_writer::empty_tag('input', ['type' => 'date', 'name' => 'from', 'id' => 'from', 'value' => $fromvalue, 'class' => 'form-control']);
echo html_writer::tag('label', get_string('dateto', 'local_teamssessions'), ['for' => 'to']);
echo html_writer::empty_tag('input', ['type' => 'date', 'name' => 'to', 'id' => 'to', 'value' => $tovalue, 'class' => 'form-control']);
if ($showtutorfilter) {
    $tutoroptions = ['' => get_string('alltutors', 'local_teamssessions')]
        + sessions_table::get_tutor_options($courseid ?: null, $categoryid ?: null);
    echo html_writer::tag('label', get_string('col_tutor', 'local_teamssessions'), ['for' => 'tutorid']);
    echo html_writer::select($tutoroptions, 'tutorid', $selectedtutor ?: '', false, ['id' => 'tutorid', 'class' => 'custom-select']);
}
echo html_writer::empty_tag('input', ['type' => 'submit', 'value' => get_string('filterapply', 'local_teamssessions'), 'class' => 'btn btn-danger']);
echo html_writer::end_tag('form');

if ($granularitynote !== '') {
    echo $OUTPUT->notification($granularitynote, \core\output\notification::NOTIFY_INFO);
}

if ($data->total === 0 && $data->never === 0) {
    echo $OUTPUT->notification(get_string('nodata', 'local_teamssessions'), \core\output\notification::NOTIFY_INFO);
    echo $OUTPUT->footer();
    exit;
}

// Chiffres clés.
echo html_writer::div(
    local_teamssessions_kpi(get_string('launched', 'local_teamssessions'), (string)$data->total, TSX_BLUE, get_string('inperiod', 'local_teamssessions')) .
    local_teamssessions_kpi(get_string('joined', 'local_teamssessions'), (string)$data->confirmed, TSX_GREEN, get_string('percentlaunched', 'local_teamssessions', $data->confirmrate)) .
    local_teamssessions_kpi(get_string('notjoined', 'local_teamssessions'), (string)$data->clickonly, TSX_SLATE) .
    local_teamssessions_kpi(get_string('neveractivities', 'local_teamssessions'), (string)$data->never, TSX_RED, get_string('allperiods', 'local_teamssessions')) .
    local_teamssessions_kpi(get_string('totalduration', 'local_teamssessions'), $data->durationsum ? format_time($data->durationsum) : '-', TSX_BLUE, get_string('joinedlower', 'local_teamssessions')) .
    local_teamssessions_kpi(get_string('avgduration', 'local_teamssessions'), $data->avgduration ? format_time($data->avgduration) : '-', TSX_BLUE) .
    local_teamssessions_kpi(get_string('avgparticipants', 'local_teamssessions'), $data->avgparticipants ? (string)$data->avgparticipants : '-', TSX_BLUE, get_string('perjoined', 'local_teamssessions')),
    'tsx-kpis', ['style' => 'display:flex;flex-wrap:wrap;gap:12px;margin-bottom:18px;']);

echo html_writer::tag('p',
    get_string('neverexplain', 'local_teamssessions'),
    ['class' => 'text-muted small']);


// Les graphiques (Chart.js) fixaient une largeur en pixels plus grande que leur carte,
// qui les coupait. Le canvas suit maintenant la largeur de la carte et garde ses
// proportions (hauteur automatique).
echo html_writer::tag('style', '
.tsx-chart-card .chart-area, .tsx-chart-card .chart-image { max-width:100%; overflow:hidden; position:relative; }
.tsx-chart-card canvas { width:100% !important; height:auto !important; max-width:100% !important; }
');

$cards = [];

if ($data->total > 0) {
// 1) Courbe d'évolution.
$line = new \core\chart_line();
$line->set_smooth(true);
$s1 = new \core\chart_series(get_string('launched', 'local_teamssessions'), $data->series_total);
$s1->set_color(TSX_BLUE);
$s2 = new \core\chart_series(get_string('joined', 'local_teamssessions'), $data->series_confirmed);
$s2->set_color(TSX_GREEN);
$line->add_series($s1);
$line->add_series($s2);
$line->set_labels($data->labels);
local_teamssessions_axis($line, max(array_merge($data->series_total, [0])));
$cards[] = local_teamssessions_card(get_string('charttrend', 'local_teamssessions'), $OUTPUT->render($line));

}

// 2) Répartition par état.
$pie = new \core\chart_pie();
$pie->set_doughnut(true);
$ps = new \core\chart_series(get_string('states', 'local_teamssessions'), [$data->confirmed, $data->clickonly, $data->never]);
$ps->set_colors([TSX_GREEN, TSX_SLATE, TSX_RED]);
$pie->add_series($ps);
$pie->set_labels([get_string('joined', 'local_teamssessions'), get_string('notjoined', 'local_teamssessions'), get_string('never', 'local_teamssessions')]);
$cards[] = local_teamssessions_card(get_string('chartstatus', 'local_teamssessions'),
    html_writer::div($OUTPUT->render($pie), '', ['style' => 'max-width:360px;margin:0 auto;']));

// 3) Comparaison par catégorie ou par tuteur.
if (!empty($data->groups)) {
    $bar = new \core\chart_bar();
    $bar->set_stacked(true);
    $names = array_map(fn($n) => mb_strimwidth($n, 0, 26, '…'), array_column($data->groups, 'name'));
    foreach ([['confirmed', get_string('joined', 'local_teamssessions'), TSX_GREEN], ['clickonly', get_string('notjoined', 'local_teamssessions'), TSX_SLATE],
              ['never', get_string('never', 'local_teamssessions'), TSX_RED]] as [$k, $label, $color]) {
        $serie = new \core\chart_series($label, array_column($data->groups, $k));
        $serie->set_color($color);
        $bar->add_series($serie);
    }
    $bar->set_labels($names);
    local_teamssessions_axis($bar, max(array_map('array_sum', array_map(
        fn($g) => [$g['confirmed'], $g['clickonly'], $g['never']], $data->groups))));
    $title = $groupby === 'category' ? get_string('comparecategory', 'local_teamssessions') : get_string('comparetutor', 'local_teamssessions');
    $cards[] = local_teamssessions_card($title, $OUTPUT->render($bar));
}

if ($data->total > 0) {
// 4) Par jour de la semaine.
$wd = new \core\chart_bar();
$ws = new \core\chart_series(get_string('launched', 'local_teamssessions'), $data->weekdays);
$ws->set_color(TSX_BLUE);
$wd->add_series($ws);
$wd->set_labels(array_map(fn($d) => get_string($d, 'calendar'), ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']));
local_teamssessions_axis($wd, max($data->weekdays));
$cards[] = local_teamssessions_card(get_string('chartweekday', 'local_teamssessions'), $OUTPUT->render($wd));

// 5) Par heure de début.
$hr = new \core\chart_bar();
$hs = new \core\chart_series(get_string('launched', 'local_teamssessions'), $data->hours);
$hs->set_color(TSX_SLATE);
$hr->add_series($hs);
$hr->set_labels(array_map(fn($h) => sprintf('%02dh', $h), range(0, 23)));
local_teamssessions_axis($hr, max($data->hours));
$cards[] = local_teamssessions_card(get_string('charthour', 'local_teamssessions'), $OUTPUT->render($hr));

} else {
    $cards[] = local_teamssessions_card(get_string('charttime', 'local_teamssessions'),
        html_writer::tag('p', get_string('nosessionyet', 'local_teamssessions'), ['class' => 'text-muted']));
}

echo html_writer::div(implode('', $cards), 'tsx-grid', ['style' => 'display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,460px),1fr));gap:16px;margin-bottom:20px;']);

// Classements (inutiles pour un enseignant qui ne voit que lui-même).
if ($showtutorfilter) {
    $rank = '';
    if (!empty($data->topactive)) {
        $rows = [];
        foreach ($data->topactive as $t) {
            $rows[] = [$t->name, $t->confirmed, $t->clickonly, $t->duration ? format_time($t->duration) : '-',
                $t->avgparticipants ?: '-'];
        }
        $rank .= local_teamssessions_card(get_string('topactivejoined', 'local_teamssessions'),
            local_teamssessions_table([get_string('tutor', 'local_teamssessions'), get_string('joinedshort', 'local_teamssessions'), get_string('notjoinedshort', 'local_teamssessions'), get_string('totalduration', 'local_teamssessions'), get_string('avgparticipantsshort', 'local_teamssessions')], $rows));
    }
    if (!empty($data->inactive)) {
        $rows = [];
        foreach ($data->inactive as $t) {
            $rows[] = [$t->name, $t->clickonly, $t->acts];
        }
        $rank .= local_teamssessions_card(get_string('inactive', 'local_teamssessions'),
            local_teamssessions_table([get_string('tutor', 'local_teamssessions'), get_string('notjoinedshort', 'local_teamssessions'), get_string('teamsactivities', 'local_teamssessions')], $rows));
    }
    if ($rank !== '') {
        echo html_writer::div($rank, 'tsx-grid', ['style' => 'display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,460px),1fr));gap:16px;margin-bottom:20px;']);
    }
}

echo $OUTPUT->footer();
