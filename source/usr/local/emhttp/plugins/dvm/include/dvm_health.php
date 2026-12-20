<?php
/* Copyright 2026 alexphillips-dev. Licensed under GPL-2.0. */
require_once __DIR__.'/dvm_usage.php';
require_once __DIR__.'/dvm_release.php';
require_once __DIR__.'/dvm_shutdown_hook.php';
require_once __DIR__.'/dvm_outcome_store.php';

// Build the export from public status values. Never serialize raw configuration,
// execution output, interface names, paths, outcome records or traffic samples.
function dvm_health_summary($cfg, $release, $facts, $outcomes)
{
    $version = function ($value) {
        return is_string($value) && preg_match('/^\d{1,4}(\.\d{1,4}){1,4}(-(?:beta|rc)\.?\d+)?$/D', $value) ? $value : 'Unknown';
    };
    $states = ['verified'=>'Verified','missing'=>'Missing','mismatch'=>'Path mismatch','legacy'=>'Readable · no checksum',
        'failed'=>'Check failed','disabled'=>'Disabled','unavailable'=>'Unavailable'];
    $storage = [];
    foreach (explode("\n", $facts['storage']) as $line) {
        if (preg_match('/^(database|current|previous)=([a-z]+)$/D', $line, $m)) $storage[$m[1]] = $states[$m[2]] ?? 'Unavailable';
    }
    $scheduled = false;
    foreach (['GOODNOTIFY','BADNOTIFY','GOODACTIONS','BADACTIONS'] as $switch) {
        if (($cfg[$switch] ?? '') === 'enable') $scheduled = true;
    }
    $plan = dvm_allowance_config($cfg);
    if ($plan && ($cfg['ALLOWNOTIFY'] ?? '') === 'enable') $scheduled = true;
    $counts = ['failed'=>0,'running'=>0];
    foreach ($outcomes as $item) {
        if (isset($counts[$item['status']])) $counts[$item['status']]++;
    }
    $collection = $facts['history'];
    $restore = ['current'=>'Latest','previous'=>'Previous','failed'=>'Failed'];
    $backup = ($cfg['BACKUPDB'] ?? '') === 'enable';
    return [
        'DVM version'=>$version($release['version'] ?? null),
        'Channel'=>['main'=>'Stable','dev'=>'Development'][$release['channel'] ?? ''] ?? 'Unknown',
        'Unraid'=>$version($facts['unraid']),
        'vnStat'=>$version($facts['backend']),
        'Service'=>[0=>'Running',1=>'Stopped'][$facts['daemon']] ?? 'Unknown',
        'Settings copies'=>$facts['sync'] ? 'Match' : 'Check required',
        'Primary interface'=>$facts['present'] ? 'Present' : 'Unavailable',
        'Collection'=>!$collection ? 'Unavailable' : ($collection['sampleStale'] ? 'Stale' : 'Current'),
        'Database'=>$storage['database'] ?? 'Unavailable',
        'Shutdown hook'=>$facts['hook'] ? ($backup ? 'Installed' : 'Unexpected') : ($backup ? 'Missing' : 'Disabled'),
        'Latest backup'=>$storage['current'] ?? 'Unavailable',
        'Previous backup'=>$storage['previous'] ?? 'Unavailable',
        'Restore this boot'=>$restore[$facts['restore']] ?? 'None recorded',
        'Notifier schedule'=>$facts['cron'] === null ? 'Unavailable' :
            ($facts['cron'] ? ($scheduled ? 'Scheduled' : 'Unexpected') : ($scheduled ? 'Missing' : 'Disabled')),
        'Allowance'=>!$plan ? 'Disabled' : (isset($plan['error']) ? 'Invalid settings' : 'Enabled'),
        'Workload recovery'=>($cfg['RESTOREOWNED'] ?? '') === 'disable' ? 'Legacy' : 'Verified changes only',
        'Docker'=>$facts['docker'] ? 'Reachable' : 'Unavailable',
        'VM service'=>$facts['vm'] ? 'Reachable' : 'Unavailable',
        'Failed or deferred rules'=>$counts['failed'],
        'Unconfirmed attempts'=>$counts['running']
    ];
}

function dvm_health_inspect()
{
    $flash = '/boot/config/plugins/dvm/dvm.cfg';
    $cfg = @parse_ini_file($flash) ?: [];
    $iface = $cfg['PRIMARY'] ?? 'eth0';
    [$backend] = dvm_vnstat_query('vnstat --version 2>/dev/null');
    preg_match('/\bvnStat\s+([0-9.]+)/i', $backend, $version);
    [, $daemon] = dvm_vnstat_query('/etc/rc.d/rc.vnstat status 2>/dev/null');
    [$storage, $check] = dvm_vnstat_query('/etc/rc.d/rc.vnstat health 2>/dev/null');
    [$cron,$status] = dvm_vnstat_query('crontab -l 2>/dev/null');
    $runtime = @hash_file('sha256','/etc/vnstat/dvm.cfg');
    $hook = (string)@file_get_contents('/etc/rc.d/rc.local_shutdown');
    $facts = [
        'unraid'=>@parse_ini_file('/etc/unraid-version')['version'] ?? '',
        'backend'=>$version[1] ?? '',
        'storage'=>$check === 0 ? $storage : '',
        'sync'=>$runtime && $runtime === @hash_file('sha256',$flash),
        'daemon'=>$daemon,
        'present'=>in_array($iface, @scandir('/sys/class/net') ?: [], true),
        'history'=>dvm_usage_history($iface, 'd', null, null, 1),
        'hook'=>substr_count($hook, dvm_shutdown_hook_block()) === 1,
        'restore'=>trim((string)@file_get_contents('/var/run/dvm/restore-status', false, null, 0, 32)),
        'cron'=>$status === 0 ? (bool)preg_match('~^\h*\*\h+\*\h+\*\h+\*\h+\*\h+/usr/sbin/dvm-notify(?:\s|$)~m', $cron) : null,
        'docker'=>dvm_vnstat_query('timeout 5 docker info >/dev/null 2>&1')[1] === 0,
        'vm'=>dvm_vnstat_query('timeout 5 virsh list >/dev/null 2>&1')[1] === 0
    ];
    return dvm_health_summary($cfg, dvm_release_read(), $facts, dvm_outcome_list());
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    ini_set('display_errors','0');
    try { echo json_encode(['schema'=>1, 'checks'=>dvm_health_inspect()]); }
    catch (Throwable $error) { http_response_code(500); echo '{"error":"Health check unavailable"}'; }
}
