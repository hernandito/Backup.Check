<?php
/*
 * Backup Check - how much space each backup copy takes, and (for folder copies) each top-level
 * folder inside it, so a copy can be compared with the live data and with the other copies.
 *
 * Measuring a big folder means reading every file's details, so it never happens while the page
 * loads, and never wakes a drive by itself:
 *   - the collector (every 30 min) asks for a measurement soon after a copy's own backup run,
 *     while its drive is still awake (bc_size_wanted);
 *   - this file measures what was asked for, in the background at the lowest CPU and disk
 *     priority, one at a time, and keeps the results with their history in <state>/sizes.json;
 *   - "Measure now" in the Compare window asks for every copy of one kind of data at once.
 * It only reads (du and file sizes): it never changes a backup.
 *
 * A target is one string:
 *   tree:<path>   a folder, with the size of each folder (and file) directly inside it
 *   du:<path>     a folder or a file, total only
 *   glob:<pat>    the files (or folders) matching a pattern, added up
 */

const BC_SIZES_HIST = 26;            // measurements kept per target (about half a year of weekly ones)
const BC_SIZES_WEEK = 6.5 * 86400;   // folder copies are measured at most this often
const BC_SIZES_AWAKE = 3 * 3600;     // ... and only this soon after their own run (drive still awake)

// The target for one backup copy, or null when its size isn't its own (a copy kept inside another
// copy) or its path isn't one that can be measured. $folder: the copy is a folder copy (No Deletes,
// mirror) whose top-level folders are worth comparing.
function bc_size_target($path, $job, $included, $folder)
{
    if ($included || !is_string($path) || $path === '' || $path[0] !== '/') return null;
    // the Appdata Backup plugin: its nightly set folder -> every set it keeps
    if ($job === 'abp' && preg_match('#^(.*)/ab_\d{8}_\d+[^/]*/?$#', $path, $m)) return 'du:' . $m[1];
    // a part of every plugin set: "/…/appdata-via_plugin/ (mariadb.tar.gz in each set)"
    if (preg_match('#^(/.*?/)\s*\((.+?) in each set\)$#', $path, $m)) {
        $pat = str_replace(['...', '…', ' '], ['*', '*', ''], $m[2]);
        return 'glob:' . $m[1] . '*/' . $pat;
    }
    if (strpos($path, '*') !== false) return 'glob:' . $path;
    if (strpos($path, ' (') !== false) return null;
    return ($folder ? 'tree:' : 'du:') . rtrim($path, '/');
}

// Folder copies (No Deletes, mirrors) are compared folder by folder and measured weekly;
// everything else (plugin sets, dumps, archives, snapshots, reports) is a few files: after each run.
function bc_size_is_folder_copy($label)
{
    return stripos($label, 'No Deletes') === 0 || stripos($label, 'Mirror') !== false;
}

function bc_sizes_file() { return bc_state_dir() . '/sizes.json'; }
function bc_sizes_read()
{
    $j = @json_decode((string)@file_get_contents(bc_sizes_file()), true);
    return is_array($j) ? $j : [];
}

// Does this target need measuring now? Only soon after its own run; a folder copy once a week,
// anything else after each run.
function bc_size_wanted($target, $lastOk, array $sizes, $now)
{
    if (!$target || !$lastOk || $now - $lastOk > BC_SIZES_AWAKE) return false;
    $at = $sizes[$target]['at'] ?? 0;
    if (strpos($target, 'tree:') === 0) return $now - $at >= BC_SIZES_WEEK;
    return $lastOk > $at;
}

// The size of one target as the page shows it: bytes and when measured (null if never).
function bc_size_of($target, array $sizes)
{
    $s = $target ? ($sizes[$target] ?? null) : null;
    return $s && $s['bytes'] !== null ? ['bytes' => $s['bytes'], 'at' => $s['at']] : null;
}

/* ---- the background measurer ----------------------------------------------------------- */

function bc_sizes_state_file($n) { return bc_state_dir() . "/sizes-$n.json"; }

// Is it measuring right now? With what it is doing: ['current' => target, 'done' => n, 'total' => n].
function bc_sizes_progress()
{
    $lock = @fopen(bc_state_dir() . '/sizes.lock', 'c');
    if (!$lock) return null;
    $busy = !flock($lock, LOCK_EX | LOCK_NB);
    if (!$busy) flock($lock, LOCK_UN);
    fclose($lock);
    if (!$busy) return null;
    return @json_decode((string)@file_get_contents(bc_sizes_state_file('progress')), true) ?: ['current' => null, 'done' => 0, 'total' => 0];
}

// Ask for these targets to be measured, and start the measurer in the background if it isn't
// running (a running one picks up what is added while it works).
function bc_sizes_start(array $targets)
{
    $targets = array_values(array_filter(array_unique($targets)));
    if (!$targets) return false;
    $wf = bc_sizes_state_file('wanted');
    $have = @json_decode((string)@file_get_contents($wf), true) ?: [];
    @file_put_contents($wf, json_encode(array_values(array_unique(array_merge($have, $targets)))));
    if (bc_sizes_progress() === null)
        exec('nice -n 19 ionice -c 3 setsid /usr/bin/php ' . escapeshellarg(__FILE__) . ' --measure > /dev/null 2>&1 < /dev/null &');
    return true;
}

function bc_du_lines($path, $depth)
{
    $out = [];
    exec('timeout 3600 du -b ' . ($depth ? '--max-depth=1' : '-s') . ' -- ' . escapeshellarg($path) . ' 2>/dev/null', $out);
    return $out;
}

// Measure one target: ['bytes' => n|null, 'folders' => [name => bytes] (tree only)].
function bc_measure($target)
{
    [$kind, $what] = explode(':', $target, 2);
    if ($kind === 'glob') {
        $sum = 0; $any = false;
        foreach (glob($what, GLOB_NOSORT) ?: [] as $f) {
            $b = is_dir($f) ? (int)(explode("\t", bc_du_lines($f, false)[0] ?? '0')[0]) : @filesize($f);
            if ($b !== false) { $sum += $b; $any = true; }
        }
        return ['bytes' => $any ? $sum : null];
    }
    if (!file_exists($what)) return ['bytes' => null];
    $rows = bc_du_lines($what, $kind === 'tree' && is_dir($what));
    $folders = []; $total = null;
    foreach ($rows as $l) {
        $p = explode("\t", $l, 2);
        if (count($p) < 2) continue;
        if (rtrim($p[1], '/') === $what) $total = (int)$p[0];
        else $folders[basename($p[1])] = (int)$p[0];
    }
    if ($kind === 'tree' && is_dir($what)) {   // files directly in the folder count too, as one row
        $loose = 0;
        foreach (@scandir($what) ?: [] as $f) if ($f !== '.' && $f !== '..' && is_file("$what/$f")) $loose += (int)@filesize("$what/$f");
        if ($loose) $folders['(files in the top folder)'] = $loose;
    }
    $r = ['bytes' => $total];
    if ($kind === 'tree') $r['folders'] = $folders;
    return $r;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['argv'][0] ?? '') === realpath(__FILE__) && in_array('--measure', $_SERVER['argv'], true)) {
    require_once __DIR__ . '/collect.php';
    $lock = fopen(bc_state_dir() . '/sizes.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);   // already measuring
    $wf = bc_sizes_state_file('wanted'); $pf = bc_sizes_state_file('progress');
    $done = [];
    while (true) {
        $wanted = array_values(array_diff(@json_decode((string)@file_get_contents($wf), true) ?: [], $done));
        if (!$wanted) break;
        $t = $wanted[0];
        @file_put_contents($pf, json_encode(['current' => $t, 'done' => count($done), 'total' => count($done) + count($wanted), 'started' => time()]));
        $t0 = time();
        $m = bc_measure($t);
        $sizes = bc_sizes_read();   // re-read: keep what else was written meanwhile
        $prev = $sizes[$t] ?? [];
        $hist = $prev['hist'] ?? [];
        if ($m['bytes'] !== null) { $hist[] = [time(), $m['bytes']]; $hist = array_slice($hist, -BC_SIZES_HIST); }
        // a path that couldn't be read (drive not mounted) keeps its last measurement and date
        $sizes[$t] = ['bytes' => $m['bytes'] ?? ($prev['bytes'] ?? null), 'at' => $m['bytes'] !== null ? time() : ($prev['at'] ?? time()), 'secs' => time() - $t0,
                      'folders' => $m['folders'] ?? ($prev['folders'] ?? null), 'hist' => $hist,
                      'missing' => $m['bytes'] === null];
        $tmp = bc_sizes_file() . '.tmp';
        if (@file_put_contents($tmp, json_encode($sizes, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false) @rename($tmp, bc_sizes_file());
        $done[] = $t;
    }
    @unlink($wf); @unlink($pf);
    // refresh the page's status so the new sizes show (our lock is still held: it can't start us again)
    $doc = bc_collect(false, true);
    if (!isset($doc['error'])) bc_write_status($doc);
}
