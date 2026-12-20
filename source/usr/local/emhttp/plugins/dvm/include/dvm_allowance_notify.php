<?php
/* Copyright 2026 alexphillips-dev. Licensed under GPL-2.0. */
require_once __DIR__.'/dvm_usage.php';

// Called only by the regular notifier while it owns the transition lock.
function dvm_allowance_warnings($config, $summary, $path, $send)
{
    if (($config['ALLOWNOTIFY'] ?? '') !== 'enable' || !$summary) return true;
    if (isset($summary['error']) || $summary['missing'] || $summary['stale']) return false;
    $identity = hash('sha256', json_encode([$summary['iface'], $summary['mode'], $summary['limit'], $summary['start']]));
    $state = ['id'=>$identity, 'sent'=>[]];
    if (is_link($path)) return false;
    if (file_exists($path)) {
        $prior = json_decode((string)@file_get_contents($path, false, null, 0, 4096), true);
        if (!is_array($prior['sent'] ?? null) || !is_string($prior['id'] ?? null)) return false;
        if ($prior['id'] === $identity) $state = $prior;
    }
    $levels = [];
    foreach ([50,75,90,95,100] as $level) {
        if (($config['WARN'.$level] ?? 'enable') === 'enable' && $summary['percent'] >= $level &&
            !in_array($level, $state['sent'], true)) $levels[] = $level;
    }
    if (($config['WARNFORECAST'] ?? 'enable') === 'enable' && $summary['forecast'] > $summary['limit'] &&
        $summary['percent'] < 100 && !in_array('forecast', $state['sent'], true)) $levels[] = 'forecast';
    if (!$levels) return true;
    $message = sprintf('%.1f%% used. Billing cycle resets %s.', $summary['percent'], $summary['reset']);
    if (in_array('forecast', $levels, true)) $message .= ' Projected usage exceeds your allowance.';
    // Coalesce several crossed levels into one warning. Reserve before delivery
    // so an interruption cannot replay it. Undo a confirmed delivery failure.
    $publish = function ($value) use ($path) {
        $stage = @tempnam(dirname($path), '.dvm-warning-');
        if (!$stage) return false;
        try {
            $body = json_encode($value);
            return $body !== false && dirname($stage) === realpath(dirname($path)) &&
                @file_put_contents($stage, $body) === strlen($body) && @rename($stage, $path);
        } finally { if (file_exists($stage)) @unlink($stage); }
    };
    $next = $state;
    $next['sent'] = array_merge($state['sent'], $levels);
    if (!$publish($next)) return false;
    if ($send($message)) return true;
    $publish($state);
    return false;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $path = '/etc/vnstat/dvm.cfg';
    $snapshot = @file_get_contents($path);
    if (!$snapshot || !hash_equals($argv[1] ?? '', hash('sha256', $snapshot))) exit(1);
    $config = @parse_ini_string($snapshot);
    if (!$config || ($config['ALLOWNOTIFY'] ?? '') !== 'enable') exit(1);
    // Limit flash writes if delivery keeps failing. A changed configuration
    // gets its own immediate check. Missing traffic still gets checked each minute.
    $retry = '/var/run/dvm/allowance-retry';
    if (@filemtime($retry) > time() - 900 && @file_get_contents($retry) === $argv[1]) exit(1);
    $summary = dvm_current_allowance($config);
    if (!hash_equals($argv[1], (string)@hash_file('sha256', $path))) exit(1);
    $ok = dvm_allowance_warnings($config, $summary, '/boot/config/plugins/dvm/allowance-state.json',
        function ($message) use ($argv, $retry) {
            if (!hash_equals($argv[1] ?? '', (string)@hash_file('sha256', '/etc/vnstat/dvm.cfg'))) return false;
            exec('/usr/local/emhttp/plugins/dynamix/scripts/notify -e "Data Volume Monitor" -s "Monthly allowance" -i warning -d '.
                escapeshellarg($message), $output, $status);
            if ($status !== 0) {
                if (!is_dir(dirname($retry))) @mkdir(dirname($retry), 0755, true);
                if (!is_link($retry)) @file_put_contents($retry, $argv[1]);
            } else {
                @unlink($retry);
            }
            return $status === 0;
        });
    exit($ok ? 0 : 1);
}
