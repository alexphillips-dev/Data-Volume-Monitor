<?php
/* Copyright 2026 alexphillips-dev. Licensed under GPL-2.0. */

// Keep the one-second read independent of configuration, service checks and vnStat.
function dvm_live_sample($iface, $root = '/sys/class/net')
{
    if (!is_string($iface) || $iface === '' || strlen($iface) > 15 ||
        $iface === '.' || $iface === '..' || preg_match('/[\x00-\x20\/\\\\:]/', $iface)) {
        return null;
    }
    $dir = $root.'/'.$iface;
    $index = @file_get_contents($dir.'/ifindex');
    if ($index === false || !ctype_digit(trim($index))) return null;
    $rx = trim((string)@file_get_contents($dir.'/statistics/rx_bytes'));
    $tx = trim((string)@file_get_contents($dir.'/statistics/tx_bytes'));
    if (!ctype_digit($rx) || !ctype_digit($tx) || $index !== @file_get_contents($dir.'/ifindex')) {
        return null;
    }
    // Preserve 64-bit counters as decimal strings up to subtraction in the browser.
    $ms = function_exists('hrtime') ? intdiv(hrtime(true), 1000000) : (int)(microtime(true) * 1000);
    return ['iface' => $iface, 'index' => trim($index), 'ms' => $ms,
            'rx' => $rx, 'tx' => $tx];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['sample' => dvm_live_sample($_GET['iface'] ?? null)]);
}
