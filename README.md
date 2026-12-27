# Teams Session Tracker (local_teamssessions)

A Moodle local plugin that shows, per course and per tutor, which Microsoft Teams sessions were launched, which were
confirmed by Microsoft, how long they lasted and who attended.

**Status: beta.** Requires Moodle 5.0 to 5.2 and a Microsoft 365 tenant.

## Features

- Detects Teams activities (LTI, URL, Teams meeting activities) in courses.
- Records launches from the Moodle logs.
- Confirms sessions, duration and participants through Microsoft Graph.
- Reports per site, course category or course, with statistics, charts and CSV export.
- Interface in English and French.

## Installation

1. Install the ZIP in *Site administration > Plugins > Install plugins*, or copy the folder to `local/teamssessions`.
2. Complete the upgrade and make sure Moodle cron runs.
3. Fill in *Site administration > Plugins > Local plugins > Teams Session Tracker*.

## Microsoft Entra ID application

Register an application, create a client secret, add the **application** permissions below and grant admin consent.

| Permission | Required | Used for |
|---|---|---|
| `CallRecords.Read.All` | Yes | Duration and participants of finished Teams calls |
| `User.Read.All` | Yes | Finding the Microsoft account matching an email address |
| `OnlineMeetings.Read.All` | Optional | Meetings with a fixed join link |
| `OnlineMeetingArtifact.Read.All` | Optional | Attendance reports of those meetings |

The two optional permissions also need a Teams application access policy for each tutor:

```powershell
New-CsApplicationAccessPolicy -Identity "teams-session-tracker" -AppIds "<client id>"
Grant-CsApplicationAccessPolicy -PolicyName "teams-session-tracker" -Identity "tutor@example.com"
```

### Webhook

Microsoft sends a notification to `/local/teamssessions/webhook.php` when a call ends, so the site must be reachable
from the internet over HTTPS. Each notification is checked against a secret `clientState`.

### Optional: delegated connection

A tutor can connect their own account at `/local/teamssessions/connect.php`. Add the redirect URI
`https://your-site/local/teamssessions/oauth_callback.php` and the delegated permissions `OnlineMeetings.Read` and
`offline_access`.

## Capabilities

| Capability | Default role | Purpose |
|---|---|---|
| `local/teamssessions:view` | Teacher, manager | Own sessions in a course |
| `local/teamssessions:viewcategory` | Manager | All tutors of a category |
| `local/teamssessions:viewall` | Manager | Whole site |
| `local/teamssessions:managesync` | Manager | Site-wide synchronisation |

## Privacy

The plugin stores launches, clicks, meeting details (which can include participant names and emails) and, for connected
tutors, Microsoft OAuth tokens. It sends email addresses and join links to Microsoft Graph. It implements the Moodle
Privacy API.

## Known limits

- A click on an activity is not proof of attendance; only a Microsoft confirmation is.
- People joining with an account outside the tenant may not be matched to a Moodle user.
- Confirmation can take up to 24 hours.

## Licence

GNU GPL v3 or later.
