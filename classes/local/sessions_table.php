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

namespace local_teamssessions\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/tablelib.php');

/**
 * Rapport : une ligne par occurrence de séance connue, PLUS une ligne pour
 * chaque activité qui n'a jamais été lancée (grâce au LEFT JOIN vers le
 * journal des séances). Niveau de confirmation par ligne :
 *  - "Jamais lancée" : aucune trace, ni clic ni réunion.
 *  - "Clic sur l'activité (non confirmé)" (source = moodle_log) : le tuteur
 *    a ouvert l'activité, mais on ne sait pas si une réunion a eu lieu.
 *  - "Confirmée par Teams" (source = graph / graph_enriched) : réunion Teams
 *    réelle retrouvée via Microsoft Graph, avec durée et participants.
 */
class sessions_table extends \table_sql {

    public function __construct(string $uniqueid, ?int $courseid = null, string $statusfilter = '',
            ?int $categoryid = null, ?int $tutorid = null) {
        parent::__construct($uniqueid);

        $columns = ['coursename', 'tutorname', 'activityname', 'sessiondate', 'confirmation', 'duration', 'participants'];
        $headers = [
            get_string('col_course', 'local_teamssessions'),
            get_string('col_tutor', 'local_teamssessions'),
            get_string('col_activity', 'local_teamssessions'),
            get_string('col_sessiondate', 'local_teamssessions'),
            get_string('col_confirmation', 'local_teamssessions'),
            get_string('col_duration', 'local_teamssessions'),
            get_string('col_participants', 'local_teamssessions'),
        ];

        $this->define_columns($columns);
        $this->define_headers($headers);
        $this->sortable(true, 'sessiondate', SORT_DESC);
        // Ces colonnes sont calculées à l'affichage et ne correspondent à aucune
        // colonne/alias SQL unique : le tri dessus casserait la requête (comme
        // "sessiondate" le faisait avant d'être aliasé ci-dessous).
        $this->no_sorting('tutorname');
        $this->no_sorting('confirmation');
        $this->no_sorting('duration');
        $this->no_sorting('participants');
        $this->collapsible(false);
        $this->is_downloadable(true);

        $fields = "COALESCE(l.id, -a.id) AS id,
                   a.id AS activityid, a.name AS activityname, a.cmid, COALESCE(l.userid, a.tutorid) AS tutorid,
                   c.id AS courseid, c.fullname AS coursename,
                   u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                   u.middlename, u.alternatename,
                   l.starttime AS sessiondate, l.endtime, l.durationseconds,
                   l.participantcount, l.source";

        $from = "{local_teamssessions_act} a
                 JOIN {course} c ON c.id = a.courseid
                 LEFT JOIN {local_teamssessions_log} l ON l.activityid = a.id
                 LEFT JOIN {user} u ON u.id = COALESCE(l.userid, a.tutorid)";

        $where = '1=1';
        $params = [];
        if (!empty($courseid)) {
            $where .= ' AND a.courseid = :courseid';
            $params['courseid'] = $courseid;
        }

        // Rapport au niveau d'une catégorie : uniquement les cours de cette
        // catégorie et de ses sous-catégories.
        if (!empty($categoryid)) {
            global $DB;
            $catids = [$categoryid];
            $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
            if ($category) {
                $catids = array_merge($catids, $category->get_all_children_ids());
            }
            [$insql, $inparams] = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED, 'cat');
            $where .= " AND c.category $insql";
            $params += $inparams;
        }

        // Un enseignant ne voit que ses propres séances.
        if (!empty($tutorid)) {
            // Tuteur de la séance = celui qui l'a lancée (plusieurs tuteurs possibles par activité),
            // à défaut le tuteur par défaut de l'activité (activité jamais lancée).
            $where .= ' AND COALESCE(l.userid, a.tutorid) = :onlytutorid';
            $params['onlytutorid'] = $tutorid;
        }

        // Filtre par état de la séance (voir col_confirmation() pour la
        // logique équivalente à l'affichage : on la reproduit ici en SQL).
        if ($statusfilter === 'notlaunched') {
            $where .= ' AND l.id IS NULL';
        } else if ($statusfilter === 'clickonly') {
            $where .= " AND l.id IS NOT NULL AND (l.source IS NULL OR l.source = 'moodle_log')";
        } else if ($statusfilter === 'confirmed') {
            $where .= " AND l.id IS NOT NULL AND l.source IN ('graph', 'graph_enriched', 'graph_webhook', 'graph_delegated')";
        }

        $this->set_sql($fields, $from, $where, $params);
    }

    /**
     * Liste des tuteurs/enseignants proposés dans le filtre, selon le périmètre
     * du rapport : un cours, une catégorie (sous-catégories incluses), ou tout
     * le site. Retourne [id => "Prénom Nom"], triée par nom puis prénom.
     */
    public static function get_tutor_options(?int $courseid = null, ?int $categoryid = null): array {
        global $DB;

        $where = 'COALESCE(l.userid, a.tutorid) IS NOT NULL';
        $params = [];
        if (!empty($courseid)) {
            $where .= ' AND a.courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        if (!empty($categoryid)) {
            $catids = [$categoryid];
            $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
            if ($category) {
                $catids = array_merge($catids, $category->get_all_children_ids());
            }
            [$insql, $inparams] = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED, 'tcat');
            $where .= " AND c.category $insql";
            $params += $inparams;
        }

        $sql = "SELECT DISTINCT u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                       u.middlename, u.alternatename
                  FROM {local_teamssessions_act} a
                  JOIN {course} c ON c.id = a.courseid
             LEFT JOIN {local_teamssessions_log} l ON l.activityid = a.id
                  JOIN {user} u ON u.id = COALESCE(l.userid, a.tutorid)
                 WHERE $where AND u.deleted = 0
              ORDER BY u.lastname, u.firstname";

        $options = [];
        foreach ($DB->get_records_sql($sql, $params) as $u) {
            $options[$u->id] = fullname($u);
        }
        return $options;
    }

    public function col_tutorname($row) {
        if (empty($row->tutorid)) {
            return get_string('notutor', 'local_teamssessions');
        }
        return fullname($row);
    }

    public function col_coursename($row) {
        $url = new \moodle_url('/course/view.php', ['id' => $row->courseid]);
        return \html_writer::link($url, format_string($row->coursename));
    }

    public function col_activityname($row) {
        return format_string($row->activityname);
    }

    public function col_sessiondate($row) {
        if (empty($row->sessiondate)) {
            return '-';
        }
        return userdate($row->sessiondate, get_string('strftimedatetimeshort', 'core_langconfig'));
    }

    public function col_confirmation($row) {
        if (empty($row->sessiondate)) {
            return \html_writer::tag('span', get_string('statusnotlaunched', 'local_teamssessions'),
                ['class' => 'badge badge-secondary']);
        }

        if (in_array($row->source, ['graph', 'graph_enriched', 'graph_webhook'], true)) {
            return \html_writer::tag('span', get_string('confirmedteams', 'local_teamssessions'),
                ['class' => 'badge badge-success']);
        }
        if ($row->source === 'graph_delegated') {
            return \html_writer::tag('span', get_string('confirmeddelegated', 'local_teamssessions'),
                ['class' => 'badge badge-success']);
        }
        return \html_writer::tag('span', get_string('clickonly', 'local_teamssessions'),
            ['class' => 'badge badge-warning']);
    }

    public function col_duration($row) {
        if (empty($row->durationseconds)) {
            return '-';
        }
        $minutes = round($row->durationseconds / 60);
        return get_string('durationminutes', 'local_teamssessions', $minutes);
    }

    /** @var array<int,int> cache du nombre d'inscrits (rôle étudiant) par cours */
    protected $enrolledcountcache = [];

    /**
     * Nombre d'apprenants attendus : ceux du groupe de l'activité / du tuteur s'il y en a
     * un (une activité par groupe), sinon tous les apprenants du cours.
     */
    protected function get_enrolled_student_count(int $courseid, int $cmid = 0, int $tutorid = 0): int {
        $cachekey = $courseid . '-' . $cmid . '-' . $tutorid;
        if (isset($this->enrolledcountcache[$cachekey])) {
            return $this->enrolledcountcache[$cachekey];
        }

        global $DB;
        static $studentroleid = null;
        if ($studentroleid === null) {
            $role = $DB->get_record('role', ['shortname' => 'student']);
            $studentroleid = $role ? (int)$role->id : 0;
        }

        $audience = $cmid ? audience::students_audience($courseid, $cmid, $tutorid ?: null) : null;
        $count = 0;
        if ($studentroleid) {
            $context = \context_course::instance($courseid);
            if ($audience === null) {
                $count = count_role_users($studentroleid, $context);
            } else {
                $studentids = array_keys(get_role_users($studentroleid, $context, false, 'u.id, u.lastname, u.firstname'));
                $count = count(array_intersect($studentids, $audience));
            }
        }

        $this->enrolledcountcache[$cachekey] = $count;
        return $count;
    }

    public function col_participants($row) {
        // Séance confirmée par Graph (admin ou déléguée) : vrai nombre de
        // participants si disponible, cliquable.
        if (!empty($row->participantcount) && in_array($row->source, ['graph', 'graph_enriched', 'graph_delegated', 'graph_webhook'], true)) {
            $url = new \moodle_url('/local/teamssessions/session_detail.php', ['logid' => $row->id]);
            $label = ($row->participantcount > 1
                ? get_string('participantsmany', 'local_teamssessions', $row->participantcount)
                : get_string('participantsone', 'local_teamssessions', $row->participantcount));
            return \html_writer::link($url, $label, ['style' => 'color:#1E7A46;text-decoration:underline;']);
        }

        // Séance lancée (clic tuteur détecté) mais pas encore confirmée par
        // Graph : on affiche le nombre d'étudiants ayant eux aussi cliqué sur
        // l'activité autour du même moment — même principe que pour le
        // tuteur, via les journaux Moodle. Approximatif (un clic n'est pas
        // une preuve de présence), mais bien plus parlant qu'un simple total
        // d'inscrits.
        if (!empty($row->sessiondate)) {
            $window = (int)get_config('local_teamssessions', 'graphwindow') ?: (4 * HOURSECS);
            $clicked = log_scanner::count_students_near((int)$row->activityid, (int)$row->sessiondate, $window);
            $total = $this->get_enrolled_student_count((int)$row->courseid, (int)$row->cmid, (int)$row->tutorid);
            $url = new \moodle_url('/local/teamssessions/session_detail.php', ['logid' => $row->id]);
            return \html_writer::link($url, get_string('studentclickratio', 'local_teamssessions', (object)[
                'clicked' => $clicked, 'total' => $total,
            ]), ['style' => 'color:#2B4C7E;text-decoration:underline;']);
        }

        // Activité jamais lancée : pas de séance à rattacher, on ne peut
        // donner qu'un repère (le nombre total d'inscrits).
        $count = $this->get_enrolled_student_count((int)$row->courseid, (int)$row->cmid, (int)$row->tutorid);
        return get_string('enrolledcount', 'local_teamssessions', $count);
    }
}
