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

if ($hassiteconfig) {

    $settings = new admin_settingpage('local_teamssessions', get_string('pluginname', 'local_teamssessions'));
    $ADMIN->add('localplugins', $settings);

    // Entrée de menu pour la vue globale : Administration du site > Rapports.
    // Le bouton « Statistiques » se trouve ensuite sur cette page du rapport.
    $ADMIN->add('reports', new admin_externalpage(
        'local_teamssessions_report',
        get_string('reportheading', 'local_teamssessions'),
        new moodle_url('/local/teamssessions/index.php'),
        'local/teamssessions:viewall'
    ));

    $settings->add(new admin_setting_heading(
        'local_teamssessions/azureheading',
        get_string('azureheading', 'local_teamssessions'),
        get_string('azureheading_desc', 'local_teamssessions')
    ));

    $settings->add(new admin_setting_configtext(
        'local_teamssessions/tenantid',
        get_string('tenantid', 'local_teamssessions'),
        get_string('tenantid_desc', 'local_teamssessions'),
        '',
        PARAM_RAW_TRIMMED
    ));

    $settings->add(new admin_setting_configtext(
        'local_teamssessions/clientid',
        get_string('clientid', 'local_teamssessions'),
        get_string('clientid_desc', 'local_teamssessions'),
        '',
        PARAM_RAW_TRIMMED
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_teamssessions/clientsecret',
        get_string('clientsecret', 'local_teamssessions'),
        get_string('clientsecret_desc', 'local_teamssessions'),
        ''
    ));

    $settings->add(new admin_setting_heading(
        'local_teamssessions/matchingheading',
        get_string('matchingheading', 'local_teamssessions'),
        get_string('matchingheading_desc', 'local_teamssessions')
    ));

    $settings->add(new admin_setting_configtext(
        'local_teamssessions/lturlpattern',
        get_string('lturlpattern', 'local_teamssessions'),
        get_string('lturlpattern_desc', 'local_teamssessions'),
        'teams.microsoft.com,teams.cloud.microsoft,m365lti,edu.cloud.microsoft,teamsmeeting',
        PARAM_RAW_TRIMMED
    ));

    $roles = role_fix_names(get_all_roles());
    $rolechoices = [];
    foreach ($roles as $role) {
        $rolechoices[$role->shortname] = $role->localname;
    }
    $settings->add(new admin_setting_configmultiselect(
        'local_teamssessions/tutorroles',
        get_string('tutorroles', 'local_teamssessions'),
        get_string('tutorroles_desc', 'local_teamssessions'),
        ['editingteacher'],
        $rolechoices
    ));

    $settings->add(new admin_setting_configduration(
        'local_teamssessions/synclookback',
        get_string('synclookback', 'local_teamssessions'),
        get_string('synclookback_desc', 'local_teamssessions'),
        30 * DAYSECS
    ));

    $settings->add(new admin_setting_configduration(
        'local_teamssessions/graphwindow',
        get_string('graphwindow', 'local_teamssessions'),
        get_string('graphwindow_desc', 'local_teamssessions'),
        4 * HOURSECS
    ));
}
