# Lookout

Lookout watches your websites and scheduled jobs from your own Kanboard. When one goes down, the project gets a task,
an email or a webhook message, once, and hears again when it is back.

Requires Kanboard 1.2.47 or later and PHP 8.4 or later. Works on SQLite, MariaDB/MySQL and PostgreSQL. It looks names
up through `/etc/resolv.conf`, so it runs on Linux, macOS, BSD and in Docker, but not on Windows.

| Plugin | Needed? | For |
| --- | --- | --- |
| [Harbor](https://github.com/carmelosantana/kanboard-harbor) 2.10.0 | Yes | The look and the charts |
| [Foreman](https://github.com/carmelosantana/kanboard-foreman) 1.2.1 | Yes | Runs the checks every minute |
| Footfall 1.1.0 | No | Its websites are watched without being typed again |
| Vault 2.0.0 | No | Keeps the webhook's address and request headers |
| McpServer 0.8.0 | No | Lets agents add sites and follow incidents |
| Porch 0.1.0 | No | Shows a public page, also on your own domain |
| Packet 1.5.0 | No | Takes reports from visitors |

## Install

Extract the release archive so that `Plugin.php` is at `plugins/Lookout/Plugin.php`. Then make sure Foreman has its
crontab line:

```cron
* * * * * cd /var/www/app && php cli foreman:run
```

Without it, page visits run the checks. That is fine for a look around, but nobody visiting means nobody checking.
Lookout then says that the state is unknown. It never shows a site as up because nobody looked.

## Use it

Open a project's menu and choose **Lookout**. Type an address and press Enter. Paste up to 20, one in each line, with
an optional name: `shop.example | Shop`. An address without `http://` or `https://` is asked over https.

- **Websites** are asked every minute. Two failures 20 seconds apart make an outage. The settings of a monitor hold the
  interval, the statuses and the text that count as working, the timeout and the headers.
- **Jobs** (backups, imports, cron) get an address to call when they finish. You hear about it when the call doesn't
  come. The address is shown once.
- **Certificates** that end within 14 days raise one alert.
- A site that never worked raises no alert. It is more likely a typing mistake than an outage.
- When most of a project's sites go silent at the same moment, Lookout suspects its own connection and holds the alerts
  back. See **Sites that show whether the internet works** below.
- **Quiet** mutes alerts for a while, or sets a maintenance window that is left out of the uptime.

Uptime is counted in seconds. Time nobody checked is left out and shown apart, as **Time checked**.

### Alerts

Managers choose for each project where alerts go, under **Alerts**.

| Channel | What happens |
| --- | --- |
| Task (on by default) | An outage opens a task and the recovery is a comment on it. Kanboard tells the members the way each set in their profile. |
| Email | The project's managers get a mail. |
| Webhook | A message to Slack, Discord or your own service. Its address stays in Vault and Lookout keeps only the reference. |

Vault entries for the webhook and for request headers have to be shared with Lookout, and you can only use one that you
can open in Vault yourself. The same goes for changing the text to look for on a site that gets a header. A header is
sent over https only, to the site it was set for. When a website moves to another domain in Footfall, Lookout follows
it without the headers, so set them again. A new website whose name can't be found is tried again every 15 minutes.

Each piece of news is sent once on each channel. What a run has no time for goes out first in the next one. Above 20
messages an hour in a project, the rest go out together.
Lookout doesn't post in AgentChat, because AgentChat has no sender for another plugin yet.

### Issues

An outage is what the checks saw. An **issue** is what your team does about it. Lookout opens one for each outage and
puts its task in a swimlane named **Issues** on the board. The lane is made with its first card. Sites that fail within
five minutes of each other are one issue, until somebody writes about it.

An issue has two sides:

| Only your team | On the public page |
| --- | --- |
| Notes, who is on it, the task, what the checks saw, visitors' reports | Title, where it stands, updates, when the next one comes |

You can open an issue yourself for trouble the checks don't see, and announce planned work. Planned work begins and ends
by itself and sets maintenance on its sites. When an agent plans it, it sets maintenance only if it is published and an hour long at
most. Otherwise its sites are watched as usual until a person saves the plan. An issue somebody wrote about stays open when the checks pass again, until a
person writes the last update.

Under **Issues → Set up the board** a manager can turn the lane off, or let a column say where an issue stands. A card moved there
changes the issue. It never publishes a word. Once visitors can read the issue, only somebody who may write to them moves it
this way; anyone else just moves the card.

### A public page

With Porch installed: project menu → **Public pages** → *Make a draft*. Then choose what is on it. Each site and job gets
a public name, a group and a line about what it is for. Visitors never see the address that is checked, an error, a task,
a note or a name of your team. An outage nobody has shown yet is there as the bare fact it is, also while you draft. A
manager can take it off. Times come from the sites on the page: one that isn't there lends it neither a beginning nor an end.

- **The promise.** With each update you can say when the next one comes. The page counts down to it, and says so when it
  is late. The history keeps count of how many came in time.
- **Reports.** With Packet installed, visitors can report a problem. Each report is a card in the Issues lane, which every
  member of the project can read, and never changes what the page says. The sender gets a private link that shows what
  came of it. If the report came before the checks were sure, the page thanks them for it. A page takes 20 to 40 reports an
  hour. The limit is another one each hour, so nobody can count the others by running into it. The private link works as
  long as days are kept (400 unless an administrator changes it); the card stays. A card that is moved to another project
  is let go, and nothing that happens to it there is told on the page. A report's card leads to its issue by an address, not
  by a link between cards, because Kanboard shows a linked card's title also to people who may not open it.
- **Following.** `/feed.atom` is a feed, `/status.json` is for programs, `/badge` is a small picture for your own site.
- **Unknown is unknown.** When Lookout's own checks stop, the page says that it can't tell. It never stays green.
- **When this server is down**, so is the page. `/copy` is the whole page in one file, without scripts, for a host that
  stays up. [docs/copy-worker.js](docs/copy-worker.js) is an example for Cloudflare.

The page needs no script and sets no cookie. Domain, colour, visits and publishing are Porch's part. Visits are counted by
Footfall where it is installed.

## Who may do what

| | Viewer | Member | Manager | Agent |
| --- | --- | --- | --- | --- |
| Read monitors, history and incidents | Yes | Yes | Yes | Yes |
| Check now, take an incident, add a note | | Yes | Yes | Yes |
| Add sites, rename, change the interval | | | Yes | Yes |
| Maintenance, also by planned work | | | Yes | Up to an hour |
| Pause and remove | | | Yes | If the administrator allows it |
| Mute | | | Yes | Never |
| Alerts, headers, job addresses | | | Yes, in the page | Never |
| Take an issue, add a note | | Yes | Yes | Yes |
| Write a draft | | | Yes | Yes, unless a visitor's report hangs on it |
| Write on the public page, choose what is on it, answer and link reports, give a column a stage | | | Yes | Unless the administrator limits agents to drafts |

An agent also needs the project role of the row, like anyone else.

Administrators find the switches and limits in **Settings → Lookout**: stop the checks, the alerts, one channel or one
project, set how much is kept, and open private address ranges. All private ranges are closed until then. Always
closed are loopback, the server's own private addresses, cloud metadata addresses and every port except 80, 443, 8080
and 8443. A website that shares the server's public address can be watched on ports 80 and 443. Lookout can't
see an address that belongs to your router or the Docker host, so add those under **More addresses of this server**.

When this server loses its own network, every site looks silent. Name two or three big sites from different companies
under **Sites that show whether the internet works**. Lookout asks them only when a site goes silent. If none answers,
nothing is marked down in any project, and administrators get a mail once the network is back. The list starts empty.
Without it each project is judged by its own sites, and it takes at least three on different addresses to tell.

## API

The JSON-RPC procedures follow the same rules as the pages: `getLookoutMonitors`, `getLookoutMonitor`,
`getLookoutHistory`, `getLookoutIncidents`, `getLookoutIncident`, `getLookoutChanges`, `createLookoutMonitors`,
`updateLookoutMonitors`, `checkLookoutMonitorNow`, `pauseLookoutMonitors`, `resumeLookoutMonitors`,
`muteLookoutMonitors`, `setLookoutMaintenance`, `removeLookoutMonitors`, `acknowledgeLookoutIncident` and
`addLookoutIncidentNote`.

For issues and the public page: `getLookoutIssues`, `getLookoutIssue`, `createLookoutIssue`, `updateLookoutIssue`,
`addLookoutIssueUpdate`, `correctLookoutIssueUpdate`, `addLookoutIssueNote`, `acknowledgeLookoutIssue`,
`showLookoutIssue`, `hideLookoutIssue`, `removeLookoutIssue`, `getLookoutBoard`, `updateLookoutBoard`, `getLookoutPage`,
`updateLookoutPage`, `getLookoutReports`, `linkLookoutReport` and `answerLookoutReport`. Making, publishing and removing a
page and its domains are Porch's procedures.

## MCP tools

With McpServer 0.8.0 or later. Older versions hide these tools.

| Tool | Actions |
| --- | --- |
| `lookout_read` | `list`, `get`, `history`, `incidents`, `incident`, `changes` |
| `lookout_monitors` | `create`, `update`, `check_now` |
| `lookout_incidents` | `acknowledge`, `note`, `maintenance` |
| `lookout_pause` | `pause`, `resume`, only when the administrator allows it |
| `lookout_removal` | `remove`, only when the administrator allows it |
| `lookout_issue_read` | `issues`, `issue`, `reports`, `page`, `board` |
| `lookout_issues` | `draft`, `edit`, `note`, `acknowledge` |
| `lookout_publish` | `update`, `correct`, `show`, `hide` |
| `lookout_page` | `show`, `hide`, `reports`, `lane`, `column`, `link`, `answer` |
| `lookout_issue_removal` | `remove` |

- What `lookout_publish` does is public at once, so it wants the issue's id a second time. A new issue is always a draft.
  An administrator can keep agents from publishing under **Settings → Public pages**. While Porch isn't there to ask, they
  can only draft.

- `changes` returns a cursor. Keep it and ask again after `retry_after` seconds.
- Nothing from a watched page is stored or returned, so a page can't talk to your agent through Lookout. Names and
  notes were written by people. Treat them as data.

## How much it can watch

By default 50 monitors in a project, 200 on the server and 100 checks a minute. In a test, 100 sites that take half a
second to answer were checked in 4 seconds. With 20 of them not answering at all, the run took 43 seconds, second look
included. When more is due than fits, every project gets its turn and the rest follow in the next minute.

A check reads the first 64 KB of a page and stops there. Names are looked up through the servers in `/etc/resolv.conf`
and get three seconds.

Lookout runs on the server it lives on. When that server is down, nobody watches. Point a second service at your
Kanboard if you need to know that too.

## Development

```bash
testing/run-plugin-tests.sh Lookout            # in the suite's harness; run-realdb-tests.sh for MariaDB and PostgreSQL
Test/e2e/up.sh                                 # a throwaway Kanboard on port 18122, with made-up sites
PLAYWRIGHT=<path to playwright> node Test/e2e/lookout-e2e.mjs
PLAYWRIGHT=<path to playwright> node Test/e2e/public-e2e.mjs   # on a stack of its own: up.sh first
node Test/e2e/mcp-e2e.mjs                      # an agent makes and removes a page, after either of them
Test/e2e/up.sh down
```

MIT
