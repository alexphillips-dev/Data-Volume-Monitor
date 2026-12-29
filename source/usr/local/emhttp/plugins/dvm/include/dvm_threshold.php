<?php
/* Data Volume Monitor threshold results shared by the UI and notifier.
 * Copyright 2026 alexphillips-dev. Licensed under GPL-2.0.
 */
require_once __DIR__.'/dvm_samples.php';

function dvm_threshold_decode($json, $iface, $time, $mode, $policy = null, $now = null)
{
    $periods = ['h' => 'hour', 'd' => 'day', 'm' => 'month', 'y' => 'year'];
    if (!isset($periods[$time]) || !in_array($mode, ['rx', 'tx'], true) || !is_string($json) || strlen($json) > 1048576) {
        return 'error';
    }
    $data = json_decode($json, true, 64, JSON_BIGINT_AS_STRING);
    if (!is_array($data) || !isset($data['interfaces']) || !is_array($data['interfaces']) || count($data['interfaces']) !== 1) {
        return 'error';
    }
    $interface = $data['interfaces'][0] ?? [];
    $alert = $interface['alert'] ?? [];
    $limit = $alert['limit'] ?? [];
    if (!is_array($interface) || !is_array($alert) || !is_array($limit) ||
        ($interface['name'] ?? null) !== $iface || ($alert['type'] ?? null) !== $periods[$time] ||
        ($limit['condition'] ?? null) !== $mode || !isset($limit['exceeded']) || !is_bool($limit['exceeded'])) {
        return 'error';
    }
    foreach (['limit_bytes', 'used_bytes'] as $field) {
        $value = $limit[$field] ?? null;
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]+$/D', (string)$value)) {
            return 'error';
        }
        $digits = ltrim((string)$value, '0');
        if (strlen($digits) > 20 || (strlen($digits) === 20 && strcmp($digits, '18446744073709551615') > 0)) {
            return 'error';
        }
    }
    if (ltrim((string)$limit['limit_bytes'], '0') === '') {
        return 'error';
    }
    $now = $now ?? time();
    if ($policy === null ||
        !dvm_sample_fresh(dvm_sample_epoch($interface['updated']['timestamp'] ?? null, $policy), $policy, $now) ||
        !dvm_sample_in_period($alert[$periods[$time]]['timestamp'] ?? null, $time, $policy, $now)) {
        return 'unavailable';
    }
    return $limit['exceeded'] ? 'exceeded' : 'normal';
}

// vnStat 2.14 matches IEC and JEDEC spellings before SI in its alert parser.
// Exact decimal strings keep the full unsigned range in PHP and JavaScript.
function dvm_threshold_maxima()
{
    return ['B'=>'18446744073709551615',
        'KB'=>'18014398509481983', 'MB'=>'17592186044415', 'GB'=>'17179869183',
        'TB'=>'16777215', 'PB'=>'16383', 'EB'=>'15',
        'KiB'=>'18014398509481983', 'MiB'=>'17592186044415', 'GiB'=>'17179869183',
        'TiB'=>'16777215', 'PiB'=>'16383', 'EiB'=>'15', 'kB'=>'18446744073709551'];
}

function dvm_threshold_unit_options($selected)
{
    $units = dvm_threshold_maxima();
    $html = isset($units[$selected]) ? '' : '<option value="" selected>Choose unit</option>';
    foreach (array_keys($units) as $unit) {
        $html .= mk_option($selected, $unit, $unit === 'kB' ? 'kB (1000 B)' : $unit);
    }
    return $html;
}

function dvm_threshold_limit($limit, $unit)
{
    if ((!is_string($limit) && !is_int($limit)) || !is_string($unit)) return null;
    $limit = trim((string)$limit);
    if ($limit === '-1') return $limit;
    $max = dvm_threshold_maxima()[$unit] ?? null;
    if (!$max || !preg_match('/^[0-9]+$/D', $limit)) return null;
    // Canonical decimal avoids vnStat interpreting a leading zero as octal.
    $limit = ltrim($limit, '0');
    if ($limit === '' || strlen($limit) > strlen($max) ||
        (strlen($limit) === strlen($max) && strcmp($limit, $max) > 0)) return null;
    return $limit;
}

function dvm_threshold_evaluate($iface, $time, $limit, $unit, $mode, $runner = null)
{
    if (!is_string($iface) || !is_string($time) || !is_string($mode)) return 'error';
    $limit = dvm_threshold_limit($limit, $unit);
    if ($limit === '-1') return 'disabled';
    if ($limit === null || $iface === '' || $iface === 'noiface' || strlen($iface) > 15 || preg_match('/[\x00-\x20\/]/', $iface) ||
        !in_array($time, ['h', 'd', 'm', 'y'], true) || !in_array($mode, ['rx', 'tx'], true)) {
        return 'error';
    }
    // vnStat emits a native structured alert. Exit 0 is requested for both
    // normal and exceeded states; missing/invalid JSON is always an error.
    // Its native comparison preserves units, latest-period and boundary rules.
    $command = 'vnstat --config /etc/vnstat/vnstat.conf --json --alert 1 0 ' .
        implode(' ', array_map('escapeshellarg', [$time, $mode, $limit, $unit])) . ' -i ' . escapeshellarg($iface) . ' 2>/dev/null';
    try {
        [$json, $status] = ($runner ?? 'dvm_vnstat_query')($command);
        if ($status !== 0) {
            return 'error';
        }
        return dvm_threshold_decode($json, $iface, $time, $mode, dvm_sample_policy($runner));
    } catch (\Throwable $error) {
        return 'error';
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (($argv[1] ?? '') === '--batch') {
        $rules = array_slice($argv, 2);
        if (!$rules || count($rules) % 5 || count($rules) > 70) exit(2);
        foreach (array_chunk($rules, 5) as $args) echo dvm_threshold_evaluate(...$args) . "\n";
        exit(0);
    }
    $state = count($argv) === 6 ? dvm_threshold_evaluate($argv[1], $argv[2], $argv[3], $argv[4], $argv[5]) : 'error';
    echo $state . "\n";
    exit(in_array($state, ['error', 'unavailable'], true) ? 3 : 0);
}
