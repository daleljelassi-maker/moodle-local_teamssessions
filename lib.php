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

defined('MOODLE_INTERNAL') || die();

/**
 * Ajoute un lien "Séances Teams" dans le menu de navigation secondaire du cours,
 * visible pour les personnes qui ont la capacité local/teamssessions:view.
 */
function local_teamssessions_extend_navigation_course($navigation, $course, $context) {
    if (!has_capability('local/teamssessions:view', $context)
            && !has_capability('local/teamssessions:viewcategory', $context)) {
        return;
    }

    $url = new moodle_url('/local/teamssessions/index.php', ['courseid' => $course->id]);
    $navigation->add(
        get_string('reportheading', 'local_teamssessions'),
        $url,
        navigation_node::TYPE_SETTING,
        null,
        'teamssessions',
        new pix_icon('i/report', '')
    );
}

/**
 * Vrai si l'utilisateur voit les séances de TOUS les tuteurs dans ce contexte
 * (gestionnaire de catégorie pour sa catégorie, ou administrateur du site).
 * Faux pour un enseignant « simple » : il ne voit que ses propres séances.
 */
function local_teamssessions_can_view_all_tutors(context $context): bool {
    return has_capability('local/teamssessions:viewcategory', $context)
        || has_capability('local/teamssessions:viewall', context_system::instance());
}

/**
 * Ajoute un lien « Suivi des Classes Virtuelles » dans le menu de la catégorie de
 * cours, pour les gestionnaires de catégorie (rapport limité à cette catégorie).
 */
function local_teamssessions_extend_navigation_category_settings(navigation_node $parentnode, context_coursecat $context) {
    if (!has_capability('local/teamssessions:viewcategory', $context)) {
        return;
    }

    $url = new moodle_url('/local/teamssessions/index.php', ['categoryid' => $context->instanceid]);
    $parentnode->add(
        get_string('reportheading', 'local_teamssessions'),
        $url,
        navigation_node::TYPE_SETTING,
        null,
        'teamssessions_category',
        new pix_icon('i/report', '')
    );
}
