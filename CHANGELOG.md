# Changelog

## 1.1.0 — 2026-12-30

- A public uptime page, with Porch: what works, what is wrong, who is on it and when the next update comes, on your own
  domain. It shows only the names and sites a manager chose.
- Issues: Lookout opens one for each outage. Notes stay with the team, updates go to the page once a manager shows them.
- Outage tasks go to a swimlane named Issues, made with the first card. A manager can turn that off for the project.
- Planned work, announced ahead. It begins and ends by itself and sets maintenance on its sites.
- Visitors can report a problem, with Packet. Each report is a card in the Issues lane, and its sender gets a private link.
- A feed, JSON, a badge, and a copy of the page for a host that stays up when this one doesn't.
- 18 more JSON-RPC procedures and five more MCP tools.
- Footfall's own sites for public pages are not offered as something to watch.

## 1.0.0 — 2026-12-23

- Watches websites every minute and jobs by the address they call. An outage needs two failures 20 seconds apart.
- Paste up to 20 addresses at once. Each one answers with its first result.
- Finds the websites Footfall knows in the same project.
- Alerts as a task on the board, by email to the managers, or to a webhook kept in Vault. Each is sent once.
- Incidents with a timeline, notes and who is on it. Mute, maintenance and pause.
- Uptime, response time and 90 days of history that never count unchecked time as up.
- 16 JSON-RPC procedures and five MCP tools under the same rules as the pages.
- Administrators can stop everything or one part, set limits, and open private address ranges.
- Lookout can tell its own network's fault from an outage, by sites the administrator names or by a project's own.
