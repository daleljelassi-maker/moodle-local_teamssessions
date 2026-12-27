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

$string['absent'] = 'Absent';
$string['allperiods'] = 'all periods';
$string['allstatuses'] = 'All statuses';
$string['alltutors'] = 'All tutors';
$string['alreadyconnected'] = 'Your Microsoft account is connected.';
$string['avgduration'] = 'Average duration';
$string['avgmin'] = 'Average duration (min)';
$string['avgparticipants'] = 'Average participants';
$string['avgparticipantsshort'] = 'Avg. participants';
$string['azureheading'] = 'Microsoft Graph connection (Azure AD)';
$string['azureheading_desc'] = 'Microsoft Entra ID application (client credentials) used to query Microsoft Graph. Required application permissions with admin consent: CallRecords.Read.All and User.Read.All. Optional, for attendance reports of meetings with a fixed join link: OnlineMeetings.Read.All and OnlineMeetingArtifact.Read.All, plus a Teams application access policy (see README.md).';
$string['backtoreport'] = '← Back to report';
$string['bycategory'] = 'By category';
$string['byday'] = 'By day';
$string['bymonth'] = 'By month';
$string['bytutor'] = 'By tutor';
$string['byweek'] = 'By week';
$string['cachedef_aaduserids'] = 'Microsoft Entra user identifiers';
$string['cachedef_graphtoken'] = 'Microsoft Graph access token';
$string['charthour'] = 'Sessions by start hour';
$string['chartstatus'] = 'Breakdown by status';
$string['charttime'] = 'Trend and distribution over time';
$string['charttrend'] = 'Number of sessions over time';
$string['chartweekday'] = 'Sessions by weekday';
$string['clicked'] = 'Clicked';
$string['clickonly'] = 'Launched';
$string['clientid'] = 'Client ID (Application ID)';
$string['clientid_desc'] = 'Registered Azure AD application identifier.';
$string['clientsecret'] = 'Client Secret';
$string['clientsecret_desc'] = 'Client secret generated for the Azure AD application.';
$string['col_activity'] = 'Activity';
$string['col_clicked'] = 'Click detected';
$string['col_clicktime'] = 'Click time';
$string['col_confirmation'] = 'Confirmation';
$string['col_course'] = 'Course';
$string['col_duration'] = 'Duration';
$string['col_jointime'] = 'Join time';
$string['col_lastsession'] = 'Last session';
$string['col_participants'] = 'Participants';
$string['col_present'] = 'Attendance';
$string['col_sessiondate'] = 'Session date';
$string['col_status'] = 'Status';
$string['col_student'] = 'Student';
$string['col_tutor'] = 'Tutor';
$string['comparecategory'] = 'Comparison by category';
$string['comparetutor'] = 'Comparison by tutor';
$string['confirmeddelegated'] = 'Confirmed (tutor account connected)';
$string['confirmedteams'] = 'Launched and confirmed (Teams)';
$string['connectbutton'] = 'Connect my Microsoft account';
$string['connectexplain'] = 'Connecting your Microsoft account here lets the plugin read ONLY your own Teams meetings (start/end time), to automatically confirm your virtual classroom sessions in the report — without waiting for a global admin configuration.';
$string['connecttitle'] = 'Connect my Microsoft account';
$string['datefrom'] = 'From';
$string['dateto'] = 'to';
$string['day'] = 'Day';
$string['disconnect'] = 'Disconnect';
$string['durationminutes'] = '{$a} min';
$string['enrolledcount'] = '{$a} enrolled';
$string['error403accesspolicy'] = 'Graph access denied (403) for this user — check the Teams Application Access Policy.';
$string['exportcsv'] = 'Export as CSV';
$string['filterallstatuses'] = 'All statuses';
$string['filterapply'] = 'Apply';
$string['graphwindow'] = 'Graph correlation window';
$string['graphwindow_desc'] = 'Maximum time gap tolerated between the activity click (Moodle log) and the start of a Teams call (callRecord) to consider them the same session.';
$string['grouping'] = 'Grouping';
$string['inactive'] = 'Tutors with no joined session in the period';
$string['inferredgroups'] = 'Group(s) concerned, inferred from the participants: {$a}';
$string['inperiod'] = 'in the period';
$string['joined'] = 'Launched and joined';
$string['joinedlower'] = 'joined sessions';
$string['joinedsessions'] = 'Joined sessions';
$string['joinedshort'] = 'Joined';
$string['joinrate'] = 'Joined sessions rate (%)';
$string['keyfigures'] = 'Key figures';
$string['launched'] = 'Sessions launched';
$string['lturlpattern'] = 'Teams URL patterns';
$string['lturlpattern_desc'] = 'Comma-separated keywords searched in the activity URL to recognise it as a Teams session.';
$string['matchingheading'] = 'Teams activity detection';
$string['matchingheading_desc'] = 'Settings used to spot which course activities correspond to a Teams session.';
$string['month'] = 'Month';
$string['never'] = 'Never launched';
$string['neveractivities'] = 'Activities never launched';
$string['neverexplain'] = '"Never launched" means an activity with no session at all: it has no date, so it is counted separately (all periods) and is not shown in the trend chart.';
$string['nocategory'] = 'No category';
$string['noclick'] = 'No click detected';
$string['nodata'] = 'No session recorded for this scope and period.';
$string['nodetailavailable'] = 'Attendee detail is only available for sessions confirmed by Microsoft Graph (requires Azure configuration).';
$string['nosessionyet'] = 'No session launched in this period: the trend and the weekday and hour charts will appear after the first sessions.';
$string['nostudents'] = 'No enrolled students found in this course.';
$string['notedaytoolong'] = 'Period too long for a daily view: showing weeks.';
$string['noteweektoolong'] = 'Period too long for a weekly view: showing months.';
$string['notjoined'] = 'Launched, not joined';
$string['notjoinedsessions'] = 'Sessions not joined';
$string['notjoinedshort'] = 'Not joined';
$string['notutor'] = 'No tutor identified';
$string['oautherror'] = 'Connecting to Microsoft failed: {$a}';
$string['oauthnotconfigured'] = 'Microsoft connection is not configured yet by the administrator (missing Tenant ID / Client ID / Client Secret).';
$string['oauthstatemismatch'] = 'The connection failed (session expired). Please try again.';
$string['oauthsuccess'] = 'Your Microsoft account is now connected.';
$string['otherattendees'] = 'Other attendees (not matched to an enrolled student)';
$string['ownsessions'] = '{$a} (own sessions)';
$string['participantsdetail'] = 'Participant details';
$string['participantsmany'] = '{$a} participants';
$string['participantsone'] = '{$a} participant';
$string['percentlaunched'] = '{$a}% of launched sessions';
$string['period'] = 'Period';
$string['perjoined'] = 'per joined session';
$string['pluginname'] = 'Teams Session Tracker';
$string['present'] = 'Present';
$string['print'] = 'Print';
$string['printedon'] = 'Printed on {$a}';
$string['printfilters'] = 'Period: {$a->from} to {$a->to} · Grouping: {$a->grouping} · Tutor: {$a->tutor}';
$string['privacy:metadata:act'] = 'Teams activities found in courses.';
$string['privacy:metadata:email'] = 'The email address of the organiser.';
$string['privacy:metadata:graph'] = 'Data exchanged with Microsoft Graph to confirm sessions.';
$string['privacy:metadata:graph:email'] = 'Email addresses of tutors and students, used to find their Microsoft account.';
$string['privacy:metadata:graph:joinurl'] = 'The meeting join link.';
$string['privacy:metadata:log'] = 'Sessions launched or confirmed.';
$string['privacy:metadata:rawjson'] = 'Meeting details returned by Microsoft, including participant names or emails.';
$string['privacy:metadata:stview'] = 'Clicks on Teams activities.';
$string['privacy:metadata:time'] = 'The date and time.';
$string['privacy:metadata:token'] = 'Microsoft tokens of users who connected their account.';
$string['privacy:metadata:tokenvalue'] = 'OAuth access and refresh tokens.';
$string['privacy:metadata:userid'] = 'The user ID.';
$string['reportheading'] = 'Virtual classroom sessions tracking';
$string['sourcegraph'] = 'Attendance confirmed by Microsoft Teams (real data).';
$string['sourcemoodlelog'] = 'No Microsoft confirmation available: this table only shows who clicked the activity, not actual meeting attendance.';
$string['states'] = 'Statuses';
$string['statistics'] = 'Statistics';
$string['statstitle'] = 'Teams session statistics';
$string['statuslaunched'] = 'Session(s) held';
$string['statusnotlaunched'] = 'Never launched';
$string['studentclickratio'] = '{$a->clicked}/{$a->total} clicked';
$string['subactive'] = 'Microsoft webhook subscription active until {$a}.';
$string['subexpired'] = 'Microsoft webhook subscription expired, awaiting renewal.';
$string['subnotcreated'] = 'Microsoft webhook subscription not created yet — will be created on next sync.';
$string['syncdone'] = 'Sync complete: {$a->detected} activities detected, {$a->processed} processed, {$a->added} new sessions logged.';
$string['synchronisenow'] = 'Generate CV report';
$string['synclookback'] = 'Lookback period';
$string['synclookback_desc'] = 'Maximum age taken into account when searching for past sessions (based on Moodle logs).';
$string['taskrenewsubscription'] = 'Renew Microsoft Graph webhook subscription';
$string['tasksyncsessions'] = 'Sync Teams sessions (course scan + Microsoft Graph)';
$string['teamsactivities'] = 'Teams activities';
$string['teamssessions:managesync'] = 'Trigger Microsoft Graph synchronisation';
$string['teamssessions:view'] = 'View the Teams sessions report for the course';
$string['teamssessions:viewall'] = 'View the global Teams sessions report';
$string['teamssessions:viewcategory'] = 'View the Teams sessions report of all tutors in the category';
$string['tenantid'] = 'Tenant ID (Directory ID)';
$string['tenantid_desc'] = 'Azure AD / Entra ID tenant identifier.';
$string['toosoon'] = 'The report was generated less than 2 minutes ago. Please wait before running it again.';
$string['topactive'] = 'Most active tutors';
$string['topactivejoined'] = 'Most active tutors (joined sessions)';
$string['totalduration'] = 'Total duration';
$string['totalmin'] = 'Total duration (min)';
$string['trend'] = 'Trend';
$string['tutor'] = 'Tutor';
$string['tutorpresent'] = 'Tutor present in the meeting: {$a}';
$string['tutorroles'] = 'Role(s) treated as "tutor"';
$string['tutorroles_desc'] = 'Moodle role(s) used to identify a course tutor.';
$string['week'] = 'Week';
$string['weekof'] = 'Week of {$a}';
