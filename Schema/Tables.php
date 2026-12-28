<?php

namespace Kanboard\Plugin\Lookout\Schema;

use PDO;

/**
 * The tables, once for all three databases. Every statement can run twice, because two first requests can both start
 * at version zero.
 *
 * @param string $id the type of a generated key
 * @param string $end what follows the closing bracket
 */
function create_tables(PDO $pdo, string $id, string $end = ''): void
{
    $project = 'project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE';
    $monitor = 'monitor_id INTEGER NOT NULL REFERENCES lookout_monitors(id) ON DELETE CASCADE';
    if ($end !== '') { // MySQL reads REFERENCES beside a column and ignores it
        $project = 'project_id INTEGER NOT NULL';
        $monitor = 'monitor_id INTEGER NOT NULL';
    }
    $owned = static fn (string $column, string $table): string => $end === '' ? '' : ", FOREIGN KEY ($column) REFERENCES $table(id) ON DELETE CASCADE";
    $time = 'up_s INTEGER NOT NULL DEFAULT 0, down_s INTEGER NOT NULL DEFAULT 0, held_s INTEGER NOT NULL DEFAULT 0, checks INTEGER NOT NULL DEFAULT 0, ms_mid INTEGER NULL, ms_high INTEGER NULL';

    $tables = [
        'lookout_monitors' => "id $id, $project, kind VARCHAR(8) NOT NULL, name VARCHAR(80) NOT NULL, url TEXT NOT NULL, host VARCHAR(253) NOT NULL,
            options TEXT NOT NULL, every_s INTEGER NOT NULL, grace_s INTEGER NOT NULL DEFAULT 0, source VARCHAR(8) NOT NULL, source_id INTEGER NULL,
            added_by INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL, state VARCHAR(10) NOT NULL, state_since INTEGER NOT NULL,
            next_at INTEGER NOT NULL, checked_at INTEGER NULL, good_at INTEGER NULL, good_ms INTEGER NULL,
            ms INTEGER NULL, status INTEGER NULL, error VARCHAR(16) NULL, cert_until INTEGER NULL,
            paused_at INTEGER NULL, paused_by INTEGER NULL, paused_why VARCHAR(16) NULL, muted_until INTEGER NULL, muted_by INTEGER NULL,
            held_until INTEGER NULL, held_by INTEGER NULL, turn_at INTEGER NOT NULL DEFAULT 0, beat_hash CHAR(64) NULL, beat_at INTEGER NULL" . $owned('project_id', 'projects'),
        'lookout_checks' => "id $id, $monitor, at INTEGER NOT NULL, ok INTEGER NOT NULL, held INTEGER NOT NULL DEFAULT 0, ms INTEGER NULL, status INTEGER NULL, error VARCHAR(16) NULL" . $owned('monitor_id', 'lookout_monitors'),
        'lookout_hours' => "$monitor, hour INTEGER NOT NULL, $time, PRIMARY KEY (monitor_id, hour)" . $owned('monitor_id', 'lookout_monitors'),
        'lookout_days' => "$monitor, day INTEGER NOT NULL, $time, PRIMARY KEY (monitor_id, day)" . $owned('monitor_id', 'lookout_monitors'),
        'lookout_incidents' => "id $id, $project, $monitor, started_at INTEGER NOT NULL, confirmed_at INTEGER NOT NULL, ended_at INTEGER NULL,
            error VARCHAR(16) NULL, status INTEGER NULL, good_at INTEGER NULL, good_ms INTEGER NULL, taken_by INTEGER NULL, taken_at INTEGER NULL,
            task_id INTEGER NULL, spells INTEGER NOT NULL DEFAULT 1" . $owned('project_id', 'projects') . $owned('monitor_id', 'lookout_monitors'),
        'lookout_events' => "id $id, $project, monitor_id INTEGER NULL, incident_id INTEGER NULL, at INTEGER NOT NULL, kind VARCHAR(16) NOT NULL,
            user_id INTEGER NOT NULL DEFAULT 0, body TEXT NOT NULL" . $owned('project_id', 'projects'),
        // `about` names the news once, as in "down:12:1", so nothing can be sent twice on a channel.
        'lookout_outbox' => "id $id, $project, $monitor, incident_id INTEGER NULL, about VARCHAR(48) NOT NULL, kind VARCHAR(8) NOT NULL, channel VARCHAR(8) NOT NULL,
            created_at INTEGER NOT NULL, due_at INTEGER NOT NULL, tries INTEGER NOT NULL DEFAULT 0, sent_at INTEGER NULL, outcome VARCHAR(16) NULL, told TEXT NULL, turn_at INTEGER NOT NULL DEFAULT 0,
            UNIQUE (about, channel)" . $owned('project_id', 'projects') . $owned('monitor_id', 'lookout_monitors'),
        'lookout_projects' => ($end === '' ? 'project_id INTEGER NOT NULL PRIMARY KEY REFERENCES projects(id) ON DELETE CASCADE' : 'project_id INTEGER NOT NULL PRIMARY KEY')
            . ', settings TEXT NOT NULL' . $owned('project_id', 'projects'),
        // What people started by hand in the last hour. It belongs to no project, so a new project brings no new limits.
        'lookout_counts' => "id $id, user_id INTEGER NOT NULL, kind VARCHAR(8) NOT NULL, monitor_id INTEGER NOT NULL DEFAULT 0, at INTEGER NOT NULL",
        'lookout_turns' => 'id INTEGER NOT NULL PRIMARY KEY, turn INTEGER NOT NULL', // one row, which Turns holds
    ];
    foreach ($tables as $name => $columns) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS $name ($columns)$end");
    }
    $pdo->exec($end === '' ? 'INSERT INTO lookout_turns (id, turn) VALUES (1, 0) ON CONFLICT DO NOTHING' : 'INSERT IGNORE INTO lookout_turns (id, turn) VALUES (1, 0)');
}

/** Index name => table and columns. @return array<string, array{string, string}> */
function indexes(): array
{
    return [
        'lookout_monitors_project' => ['lookout_monitors', 'project_id'],
        'lookout_monitors_due' => ['lookout_monitors', 'next_at'],
        'lookout_monitors_beat' => ['lookout_monitors', 'beat_hash'],
        'lookout_checks_time' => ['lookout_checks', 'monitor_id, at'],
        'lookout_checks_at' => ['lookout_checks', 'at'],
        'lookout_incidents_project' => ['lookout_incidents', 'project_id, ended_at'],
        'lookout_incidents_monitor' => ['lookout_incidents', 'monitor_id, started_at'],
        'lookout_events_project' => ['lookout_events', 'project_id, id'],
        'lookout_counts_user' => ['lookout_counts', 'user_id, kind, at'],
        'lookout_counts_monitor' => ['lookout_counts', 'monitor_id, kind, at'],
        'lookout_events_incident' => ['lookout_events', 'incident_id'],
        'lookout_outbox_due' => ['lookout_outbox', 'sent_at, due_at'],
        'lookout_outbox_project' => ['lookout_outbox', 'project_id, channel, sent_at'],
    ];
}

/** What visitors see and what they tell us. New in 1.1.0. */
function create_page_tables(PDO $pdo, string $id, string $end = ''): void
{
    $mysql = $end !== '';
    $key = static fn (string $column, string $table): string => "$column INTEGER NOT NULL" . ($mysql ? '' : " REFERENCES $table(id) ON DELETE CASCADE");
    $owned = static fn (string $column, string $table): string => $mysql ? ", FOREIGN KEY ($column) REFERENCES $table(id) ON DELETE CASCADE" : '';
    $project = $key('project_id', 'projects');
    $monitor = $key('monitor_id', 'lookout_monitors');
    $issue = $key('issue_id', 'lookout_issues');
    $tables = [
        // `page_id` is Porch's. It tells us when a page is gone.
        'lookout_pages' => 'page_id INTEGER NOT NULL PRIMARY KEY, ' . $project . ', settings TEXT NOT NULL' . $owned('project_id', 'projects'),
        'lookout_shown' => "page_id INTEGER NOT NULL, $monitor, public_key CHAR(8) NOT NULL, team VARCHAR(60) NOT NULL DEFAULT '', name VARCHAR(80) NOT NULL, about VARCHAR(160) NOT NULL DEFAULT '',
            speed INTEGER NOT NULL DEFAULT 1, position INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (page_id, monitor_id)" . $owned('monitor_id', 'lookout_monitors'),
        // `shown` is 1 when visitors may read it and -1 when a person took it off the page. `shown_at` is when they first could.
        // `seen` is 1 when the checks made it. Then its times may be those of a site no page shows. `everywhere` is said by a person: it is
        // about no site in particular. A list of sites that became empty is not that. `holds` is whether planned work sets
        // maintenance. `task_id` and `taken_by` are ours alone.
        'lookout_issues' => "id $id, $project, public_key CHAR(8) NOT NULL UNIQUE, kind VARCHAR(8) NOT NULL, title VARCHAR(120) NOT NULL DEFAULT '', stage VARCHAR(10) NOT NULL, shown INTEGER NOT NULL DEFAULT 0, shown_at INTEGER NULL, seen INTEGER NOT NULL DEFAULT 0,
            started_at INTEGER NOT NULL, ended_at INTEGER NULL, promise_at INTEGER NULL, kept INTEGER NOT NULL DEFAULT 0, late INTEGER NOT NULL DEFAULT 0, taken_by INTEGER NULL, taken_at INTEGER NULL,
            task_id INTEGER NULL, everywhere INTEGER NOT NULL DEFAULT 0, holds INTEGER NOT NULL DEFAULT 0, created_by INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL" . $owned('project_id', 'projects'),
        'lookout_issue_monitors' => "$issue, $monitor, PRIMARY KEY (issue_id, monitor_id)" . $owned('issue_id', 'lookout_issues') . $owned('monitor_id', 'lookout_monitors'),
        'lookout_issue_incidents' => $key('incident_id', 'lookout_incidents') . ", $issue, PRIMARY KEY (incident_id)" . $owned('incident_id', 'lookout_incidents') . $owned('issue_id', 'lookout_issues'),
        // `team` 1 is a note only the project reads. It is never on a page.
        'lookout_updates' => "id $id, $issue, at INTEGER NOT NULL, stage VARCHAR(10) NOT NULL, team INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0, edited_at INTEGER NULL, body TEXT NOT NULL" . $owned('issue_id', 'lookout_issues'),
        // What a visitor wrote is only in the task. Their private link is kept as a hash.
        'lookout_reports' => "id $id, $project, page_id INTEGER NOT NULL, monitor_id INTEGER NULL, about VARCHAR(80) NOT NULL DEFAULT '', secret_hash CHAR(64) NOT NULL UNIQUE, at INTEGER NOT NULL, state VARCHAR(8) NOT NULL,
            issue_id INTEGER NULL, task_id INTEGER NULL, reply TEXT NULL, replied_at INTEGER NULL" . $owned('project_id', 'projects'),
    ];
    foreach ($tables as $name => $columns) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS $name ($columns)$end");
    }
}

/** @return array<string, array{string, string}> */
function page_indexes(): array
{
    return [
        'lookout_issues_project' => ['lookout_issues', 'project_id, stage'],
        'lookout_issues_task' => ['lookout_issues', 'task_id'],
        'lookout_issue_incidents_issue' => ['lookout_issue_incidents', 'issue_id'],
        'lookout_updates_issue' => ['lookout_updates', 'issue_id, at'],
        'lookout_reports_project' => ['lookout_reports', 'project_id, id'],
        'lookout_reports_issue' => ['lookout_reports', 'issue_id'],
        'lookout_reports_page' => ['lookout_reports', 'page_id, at'],
    ];
}
