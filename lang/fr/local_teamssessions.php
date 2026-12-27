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
$string['allperiods'] = 'toutes périodes';
$string['allstatuses'] = 'Tous les statuts';
$string['alltutors'] = 'Tous les tuteurs/tutrices';
$string['alreadyconnected'] = 'Votre compte Microsoft est connecté.';
$string['avgduration'] = 'Durée moyenne';
$string['avgmin'] = 'Durée moyenne (min)';
$string['avgparticipants'] = 'Participants moyens';
$string['avgparticipantsshort'] = 'Participants moy.';
$string['azureheading'] = 'Connexion Microsoft Graph (Azure AD)';
$string['azureheading_desc'] = 'Application Microsoft Entra ID (client credentials) utilisée pour interroger Microsoft Graph. Permissions d\'application requises avec consentement administrateur : CallRecords.Read.All et User.Read.All. En option, pour les rapports de présence des réunions à lien fixe : OnlineMeetings.Read.All et OnlineMeetingArtifact.Read.All, avec une stratégie d\'accès aux applications Teams (voir README.md).';
$string['backtoreport'] = '← Retour au rapport';
$string['bycategory'] = 'Par catégorie';
$string['byday'] = 'Par jour';
$string['bymonth'] = 'Par mois';
$string['bytutor'] = 'Par tuteur/tutrice';
$string['byweek'] = 'Par semaine';
$string['cachedef_aaduserids'] = 'Identifiants des utilisateurs Microsoft Entra';
$string['cachedef_graphtoken'] = 'Jeton d\'accès Microsoft Graph';
$string['charthour'] = 'Séances par heure de début';
$string['chartstatus'] = 'Répartition par état';
$string['charttime'] = 'Évolution et répartition dans le temps';
$string['charttrend'] = 'Évolution du nombre de séances';
$string['chartweekday'] = 'Séances par jour de la semaine';
$string['clicked'] = 'A cliqué';
$string['clickonly'] = 'Lancée, non rejointe';
$string['clientid'] = 'Client ID (Application ID)';
$string['clientid_desc'] = 'Identifiant de l\'application Azure AD enregistrée.';
$string['clientsecret'] = 'Client Secret';
$string['clientsecret_desc'] = 'Secret client généré pour l\'application Azure AD.';
$string['col_activity'] = 'Activité Teams';
$string['col_clicked'] = 'Clic détecté';
$string['col_clicktime'] = 'Heure du clic';
$string['col_confirmation'] = 'État de la séance';
$string['col_course'] = 'Cours';
$string['col_duration'] = 'Durée de la séance';
$string['col_jointime'] = 'Heure de connexion';
$string['col_lastsession'] = 'Dernière séance';
$string['col_participants'] = 'Présence Teams';
$string['col_present'] = 'Présence';
$string['col_sessiondate'] = 'Date de la séance';
$string['col_status'] = 'Statut';
$string['col_student'] = 'Apprenant';
$string['col_tutor'] = 'Tuteur/tutrice';
$string['comparecategory'] = 'Comparaison par catégorie';
$string['comparetutor'] = 'Comparaison par tuteur/tutrice';
$string['confirmeddelegated'] = 'Lancée et rejointe (compte tuteur connecté)';
$string['confirmedteams'] = 'Lancée et rejointe';
$string['connectbutton'] = 'Connecter mon compte Microsoft';
$string['connectexplain'] = 'En connectant votre compte Microsoft ici, vous autorisez le plugin à lire UNIQUEMENT vos propres réunions Teams (heure de début/fin), afin de confirmer automatiquement vos séances de classe virtuelle dans le rapport — sans attendre une configuration administrateur globale.';
$string['connecttitle'] = 'Connecter mon compte Microsoft';
$string['datefrom'] = 'Du';
$string['dateto'] = 'au';
$string['day'] = 'jour';
$string['disconnect'] = 'Déconnecter';
$string['durationminutes'] = '{$a} min';
$string['enrolledcount'] = '{$a} inscrit(s)';
$string['error403accesspolicy'] = 'Accès Graph refusé (403) pour cet utilisateur — vérifiez la Teams Application Access Policy.';
$string['exportcsv'] = 'Exporter en CSV';
$string['filterallstatuses'] = 'Tous les statuts';
$string['filterapply'] = 'Filtrer';
$string['graphwindow'] = 'Fenêtre de corrélation Graph';
$string['graphwindow_desc'] = 'Écart de temps maximal toléré entre le clic sur l\'activité (journal Moodle) et le début d\'un appel Teams (callRecord) pour les considérer comme la même séance.';
$string['grouping'] = 'Regroupement';
$string['inactive'] = 'Tuteurs sans séance rejointe sur la période';
$string['inferredgroups'] = 'Groupe(s) concerné(s), déduit(s) des participants : {$a}';
$string['inperiod'] = 'sur la période';
$string['joined'] = 'Lancée et rejointe';
$string['joinedlower'] = 'séances rejointes';
$string['joinedsessions'] = 'Séances rejointes';
$string['joinedshort'] = 'Rejointes';
$string['joinrate'] = 'Taux de séances rejointes (%)';
$string['keyfigures'] = 'Chiffres clés';
$string['launched'] = 'Séances lancées';
$string['lturlpattern'] = 'Motifs d\'URL Teams';
$string['lturlpattern_desc'] = 'Liste de mots-clés (séparés par des virgules) recherchés dans l\'URL de l\'activité pour la reconnaître comme une séance Teams.';
$string['matchingheading'] = 'Détection des activités Teams';
$string['matchingheading_desc'] = 'Réglages utilisés pour repérer, parmi les activités des cours, celles qui correspondent à une séance Teams.';
$string['month'] = 'mois';
$string['never'] = 'Jamais lancée';
$string['neveractivities'] = 'Activités jamais lancées';
$string['neverexplain'] = '« Jamais lancée » désigne une activité sans aucune séance : elle n\'a pas de date, elle est donc comptée à part (toutes périodes) et n\'apparaît pas dans la courbe d\'évolution.';
$string['nocategory'] = 'Sans catégorie';
$string['noclick'] = 'Pas de clic détecté';
$string['nodata'] = 'Aucune séance enregistrée sur ce périmètre et cette période.';
$string['nodetailavailable'] = 'Le détail des participants n\'est disponible que pour les séances confirmées par Microsoft Graph (nécessite la configuration Azure).';
$string['nosessionyet'] = 'Aucune séance lancée sur cette période : la courbe et les histogrammes par jour et par heure apparaîtront dès les premières séances.';
$string['nostudents'] = 'Aucun apprenant inscrit trouvé dans ce cours.';
$string['notedaytoolong'] = 'Période trop longue pour un affichage par jour : affichage par semaine.';
$string['noteweektoolong'] = 'Période trop longue pour un affichage par semaine : affichage par mois.';
$string['notjoined'] = 'Lancée, non rejointe';
$string['notjoinedsessions'] = 'Séances non rejointes';
$string['notjoinedshort'] = 'Non rejointes';
$string['notutor'] = 'Aucun tuteur/tutrice identifié';
$string['oautherror'] = 'La connexion à Microsoft a échoué : {$a}';
$string['oauthnotconfigured'] = 'La connexion Microsoft n\'est pas encore configurée par l\'administrateur (Tenant ID / Client ID / Client Secret manquants).';
$string['oauthstatemismatch'] = 'La connexion a échoué (session expirée). Merci de réessayer.';
$string['oauthsuccess'] = 'Votre compte Microsoft est maintenant connecté.';
$string['otherattendees'] = 'Autres participants (non reconnus comme étudiants inscrits)';
$string['ownsessions'] = '{$a} (ses propres séances)';
$string['participantsdetail'] = '{$a} participant(s)';
$string['participantsmany'] = '{$a} participants';
$string['participantsone'] = '{$a} participant';
$string['percentlaunched'] = '{$a} % des séances lancées';
$string['period'] = 'Période';
$string['perjoined'] = 'par séance rejointe';
$string['pluginname'] = 'Teams Session Tracker';
$string['present'] = 'Présent';
$string['print'] = 'Imprimer';
$string['printedon'] = 'Édité le {$a}';
$string['printfilters'] = 'Période : du {$a->from} au {$a->to} · Regroupement : {$a->grouping} · Tuteur/tutrice : {$a->tutor}';
$string['privacy:metadata:act'] = 'Activités Teams détectées dans les cours.';
$string['privacy:metadata:email'] = 'L\'adresse e-mail de l\'organisateur.';
$string['privacy:metadata:graph'] = 'Données échangées avec Microsoft Graph pour confirmer les séances.';
$string['privacy:metadata:graph:email'] = 'Adresses e-mail des tuteurs et étudiants, pour retrouver leur compte Microsoft.';
$string['privacy:metadata:graph:joinurl'] = 'Le lien de la réunion.';
$string['privacy:metadata:log'] = 'Séances lancées ou confirmées.';
$string['privacy:metadata:rawjson'] = 'Détails de la réunion renvoyés par Microsoft, avec les noms ou e-mails des participants.';
$string['privacy:metadata:stview'] = 'Clics sur les activités Teams.';
$string['privacy:metadata:time'] = 'La date et l\'heure.';
$string['privacy:metadata:token'] = 'Jetons Microsoft des utilisateurs qui ont connecté leur compte.';
$string['privacy:metadata:tokenvalue'] = 'Jetons OAuth d\'accès et de renouvellement.';
$string['privacy:metadata:userid'] = 'L\'identifiant de l\'utilisateur.';
$string['reportheading'] = 'Suivi des Classes Virtuelles';
$string['sourcegraph'] = 'Présence confirmée par Microsoft Teams (données réelles).';
$string['sourcemoodlelog'] = 'Aucune confirmation Microsoft disponible : ce tableau indique seulement qui a cliqué sur l\'activité, pas une présence réelle en réunion.';
$string['states'] = 'États';
$string['statistics'] = 'Statistiques';
$string['statstitle'] = 'Statistiques des classes virtuelles';
$string['statuslaunched'] = 'Séance(s) tenue(s)';
$string['statusnotlaunched'] = 'Jamais lancée';
$string['studentclickratio'] = '{$a->clicked}/{$a->total} ont cliqué';
$string['subactive'] = 'Abonnement webhook Microsoft actif jusqu\'au {$a}.';
$string['subexpired'] = 'Abonnement webhook Microsoft expiré, en attente de renouvellement.';
$string['subnotcreated'] = 'Abonnement webhook Microsoft pas encore créé — sera créé à la prochaine synchronisation.';
$string['syncdone'] = 'Synchronisation terminée : {$a->detected} activité(s) détectée(s), {$a->processed} traitée(s), {$a->added} nouvelle(s) séance(s) enregistrée(s).';
$string['synchronisenow'] = 'Générer le rapport des classes virtuelles';
$string['synclookback'] = 'Période de recherche';
$string['synclookback_desc'] = 'Ancienneté maximale prise en compte lors de la recherche des séances passées (basé sur les journaux Moodle).';
$string['taskrenewsubscription'] = 'Renouvellement de l\'abonnement webhook Microsoft Graph';
$string['tasksyncsessions'] = 'Synchronisation des séances Teams (scan cours + Microsoft Graph)';
$string['teamsactivities'] = 'Activités Teams';
$string['teamssessions:managesync'] = 'Déclencher la synchronisation Microsoft Graph';
$string['teamssessions:view'] = 'Voir le rapport des séances Teams du cours';
$string['teamssessions:viewall'] = 'Voir le rapport global des séances Teams';
$string['teamssessions:viewcategory'] = 'Voir le rapport des classes virtuelles de tous les tuteurs de la catégorie';
$string['tenantid'] = 'Tenant ID (Directory ID)';
$string['tenantid_desc'] = 'Identifiant du tenant Azure AD / Entra ID.';
$string['toosoon'] = 'Le rapport vient d\'être généré il y a moins de 2 minutes : patientez un peu avant de le relancer.';
$string['topactive'] = 'Tuteurs les plus actifs';
$string['topactivejoined'] = 'Tuteurs les plus actifs (séances rejointes)';
$string['totalduration'] = 'Durée totale';
$string['totalmin'] = 'Durée totale (min)';
$string['trend'] = 'Évolution';
$string['tutor'] = 'Tuteur/tutrice';
$string['tutorpresent'] = 'Tuteur présent dans la réunion : {$a}';
$string['tutorroles'] = 'Rôle(s) considéré(s) comme "tuteur"';
$string['tutorroles_desc'] = 'Rôle(s) Moodle utilisé(s) pour identifier le tuteur d\'un cours.';
$string['week'] = 'semaine';
$string['weekof'] = 'Sem. {$a}';
