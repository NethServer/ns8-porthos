<?php

/*
 * Copyright (C) 2023 Nethesis S.r.l.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

ini_set('date.timezone', 'UTC');

// Disable the Content-Type header in PHP, so that nginx x-accel can add its own
ini_set('default_mimetype', FALSE);

// Share (percent) of clients assigned to each tier, smaller first. Keep
// them in sync with tier_shares in bin/edit-repodata.
const TIER_SHARES = [10, 20, 70];

// Static tier assignments: one "<username> <tier>" pair per line, tiers
// numbered from 1. Empty lines and lines starting with "#" are ignored.
const STATIC_TIERS_FILE = '/srv/porthos/tiers/static.conf';

// Return the static tier assignments, as an array of 0-based tier ids
// indexed by username
function static_tiers() {
    $tiers = [];
    $lines = @file(STATIC_TIERS_FILE, FILE_IGNORE_NEW_LINES);
    if ($lines === FALSE) {
        return $tiers; // missing file: no static assignment
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line == '' || $line[0] == '#') {
            continue;
        }
        $fields = preg_split('/\s+/', $line);
        $tier = $fields[1] ?? '';
        if (count($fields) != 2 || !ctype_digit($tier) || $tier < 1 || $tier > count(TIER_SHARES)) {
            // Invalid line: ignore it. Do not log it, or it would be
            // logged at every request
            continue;
        }
        $tiers[$fields[0]] = intval($tier) - 1;
    }
    return $tiers;
}

// Return the number of weeks elapsed since the Unix epoch. Weeks start
// on Mondays at 00:00 UTC: that is between Sunday noon and Monday
// afternoon client local time, outside the client update window.
function week_number($timestamp) {
    $first_monday = 4 * 86400; // 1970-01-05, Monday
    return intdiv($timestamp - $first_monday, 7 * 86400);
}

// Return the 0-based tier id for the given $system_id. A static
// assignment wins. Otherwise a hash of $system_id selects a slot in a
// ring of 100 slots, and the slot moves forward by the tier 1 share
// every week: tier shares stay the same, and every client goes through
// all tiers, smaller first, in a cycle of 100 / TIER_SHARES[0] weeks.
function system_tier($system_id, $timestamp = NULL) {
    $static = static_tiers();
    if (isset($static[$system_id])) {
        return $static[$system_id];
    }
    $week = week_number($timestamp ?? time());
    $slot = (abs(crc32($system_id)) + $week * TIER_SHARES[0]) % 100;
    $limit = 0;
    foreach (TIER_SHARES as $tier_id => $share) {
        $limit += $share;
        if ($slot < $limit) {
            return $tier_id;
        }
    }
    return count(TIER_SHARES) - 1;
}

// Return the age (days) of the given $snapshot
function snapshot_age($snapshot) {
    $year = substr($snapshot, 1, 4);
    $month = substr($snapshot, 5, 2);
    $day = substr($snapshot, 7, 2);
    $hour = substr($snapshot, 10, 2);
    $minute = substr($snapshot, 12, 2);
    $second = substr($snapshot, 14, 2);
    $frac = substr($snapshot, 16, 2);

    $dt_current = new DateTime();
    $dt_snapshot = new DateTime("$year-$month-$day $hour:$minute:$second.$frac");

    // Calculate the difference in days between the two dates
    $dt_interval = $dt_current->diff($dt_snapshot);

    $days_age = $dt_interval->format('%a');
    return $days_age;
}

function serve_from_latest_snapshot() {
    $lsnapshots = array_map('basename', glob('/srv/porthos/webroot/d20*'));
    if (count($lsnapshots) == 0) {
        return 'not-found'; // Nginx will fail the file and return 404 for us
    }
    sort($lsnapshots);
    $snapshot = array_pop($lsnapshots);
    return $snapshot;
}

function serve_from_snapshots() {
    $lsnapshots = array_map('basename', glob('/srv/porthos/webroot/d20*'));
    if (count($lsnapshots) == 0) {
        return 'not-found'; // Nginx will not find the file and return 404 for us
    }
    sort($lsnapshots);
    $snapshot = array_pop($lsnapshots);
    // Minimum age (days) expected by tiers
    $tier_age = [3, 4, 5];
    $tier_id = system_tier($_SERVER['PHP_AUTH_USER']);
    // Tell the client its tier, numbered from 1 like in README.md
    header('X-Porthos-Tier: ' . ($tier_id + 1));
    while($snapshot != NULL) {
        if (snapshot_age($snapshot) >= $tier_age[$tier_id]) {
            break;
        }
        $snapshot = array_pop($lsnapshots);
    }
    return $snapshot;
}

function main() {
    $repo_view = isset($_GET['view']) ? $_GET['view'] : "unknown";
    $username = isset($_SERVER['PHP_AUTH_USER']) ? $_SERVER['PHP_AUTH_USER'] : "";
    $password = isset($_SERVER['PHP_AUTH_PW']) ? $_SERVER['PHP_AUTH_PW'] : "";

    $is_authenticated = ($username != "") && ($password != "");
    $is_distfeed_request = substr($_SERVER['DOCUMENT_URI'], 0, 10) == "/distfeed/";

    //
    // This is the enumeration if input => output cases
    //
    // AX, AM => SS
    // UX => LL
    // AL, UL, UM => HL
    //
    // Where A=Authenticated, U=Not authenticated,
    //       X=no-view, M=managed view, L=latest view
    //       SS=from snapshots, LL=from latest,
    //       HL=distfeed from head, other content from latest
    //

    if($repo_view == "unknown") {
        // Core <2.10 does not send the querystring "view" parameter. We
        // implement the initial update policy for backward compatibility.
        if($is_authenticated) {
            $prefix = serve_from_snapshots(); // AX => SS
        } else {
            $prefix = serve_from_latest_snapshot(); // UX => LL
        }
    } else if($is_authenticated && $repo_view == "managed") {
        // Automated nightly update job receive managed updates.
        $prefix = serve_from_snapshots(); // AM => SS
    } else if($is_distfeed_request) {
        $prefix = 'head'; // AL, UL, UM => H.
    } else {
        // AL, UL, UM => .L
        $prefix = serve_from_latest_snapshot();
    }

    header('Cache-Control: private');
    header('X-Accel-Redirect: /' . $prefix . $_SERVER['DOCUMENT_URI']);
}

// Run
main();
