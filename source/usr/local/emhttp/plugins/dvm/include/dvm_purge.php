<?php
/* Data Volume Monitor interface history retention. Licensed under GPL-2.0. */
require_once __DIR__.'/dvm_config_guard.php';
require_once __DIR__.'/dvm_samples.php';

function dvm_purge_snapshot($target = null)
{
    $config = @parse_ini_file('/boot/config/plugins/dvm/dvm.cfg', false, INI_SCANNER_RAW);
    $protected = [];
    for ($slot = 0; $slot <= 6; $slot++) {
        $name = $config[$slot ? 'CUSTOM'.$slot.'INTERFACE' : 'PRIMARY'] ?? null;
        if (!is_string($name) || !preg_match('/^[^\x00-\x20\/]{1,15}$/D', $name) || $name === '.' || $name === '..') {
            throw new RuntimeException('Incomplete interface settings. Review and save primary and secondary selections before purging.');
        }
        $protected[] = $name;
    }
    $path = '/etc/vnstat/vnstat.conf';
    $configDigest = @hash_file('sha256', $path);
    if ($configDigest === false) throw new RuntimeException('vnStat settings are unavailable.');
    static $effective = [];
    if (!isset($effective[$configDigest])) $effective[$configDigest] = dvm_config_effective_paths($path);
    $database = $effective[$configDigest]['DatabaseDir'].'vnstat.db';
    clearstatcache(true, $database);
    $stat = @stat($database);
    if (!$stat || !is_file($database)) throw new RuntimeException('Traffic database is unavailable.');
    $selection = $target === null ? '' : ' -i '.escapeshellarg($target);
    [$json, $status] = dvm_vnstat_query('vnstat --config '.escapeshellarg($path).' --db '.escapeshellarg($database).' --json f 1'.$selection.' 2>/dev/null');
    $data = json_decode($json, true, 32, JSON_BIGINT_AS_STRING);
    if ($status !== 0 || !is_array($data['interfaces'] ?? null)) {
        [$names, $listStatus] = dvm_vnstat_query('vnstat --config '.escapeshellarg($path).' --db '.escapeshellarg($database).' --dbiflist 1 2>/dev/null');
        if ($listStatus !== 0 || trim($names) !== '') throw new RuntimeException('Unable to read interface history from vnStat.');
        $data = ['interfaces' => []];
    }
    $interfaces = @scandir('/sys/class/net');
    if (!$interfaces || !in_array('lo', $interfaces, true)) {
        throw new RuntimeException('Unable to read the live network interfaces.');
    }
    $candidates = [];
    foreach ($data['interfaces'] as $record) {
        $iface = $record['name'] ?? null;
        if ($target !== null && $iface !== $target) throw new RuntimeException('Interface identity changed.');
        if (!is_string($iface) || !preg_match('/^[^\x00-\x20\/]{1,15}$/D', $iface) || $iface === '.' || $iface === '..') {
            throw new RuntimeException('vnStat returned an invalid interface identity.');
        }
        if (in_array($iface, $interfaces, true) || in_array($iface, $protected, true)) continue;
        $created = $record['created']['timestamp'] ?? null;
        $updated = $record['updated']['timestamp'] ?? null;
        if (!is_int($created) || !is_int($updated)) throw new RuntimeException('Unable to identify interface history.');
        $candidates[$iface] = [$created, $updated];
    }
    ksort($candidates, SORT_STRING);
    $identity = [$database, $stat['dev'], $stat['ino'], $configDigest, $protected];
    return ['identity' => $identity, 'candidates' => $candidates,
        'enabled' => ($config['AUTOPURGE'] ?? '') === 'enable' && ($config['SERVICE'] ?? '') === 'enable'];
}

function dvm_purge_token(array $snapshot, $expires)
{
    return hash('sha256', serialize([$snapshot['identity'], $snapshot['candidates'], $expires]));
}

function dvm_purge_preview()
{
    $snapshot = dvm_purge_snapshot();
    // Accept the current or previous five-minute window. Bound the lifetime
    // even when the database and eligible set stay unchanged.
    return ['interfaces' => array_map('strval', array_keys($snapshot['candidates'])),
        'token' => dvm_purge_token($snapshot, intdiv(time(), 300))];
}

function dvm_purge_retention(array $snapshot, $statePath, $now)
{
    $previous = is_file($statePath) ? json_decode(file_get_contents($statePath), true) : [];
    $identity = hash('sha256', serialize($snapshot['identity']));
    $observed = $previous['observed'] ?? 0;
    // Restart the grace period after a reboot, a long gap in observations or
    // a change of database. Only consecutive hourly observations count.
    $same = ($previous['identity'] ?? '') === $identity && is_int($observed) &&
        $observed <= $now && $observed >= $now - 7200;
    $pending = [];
    $eligible = [];
    foreach ($snapshot['candidates'] as $iface => $record) {
        $existing = $same ? ($previous['pending'][$iface] ?? []) : [];
        $since = ($existing['record'] ?? null) === $record && is_int($existing['since'] ?? null)
            ? $existing['since'] : $now;
        $pending[$iface] = ['record' => $record, 'since' => $since];
        if ($since <= $now - 7 * 86400) $eligible[$iface] = $record;
    }
    $temp = tempnam(dirname($statePath), '.dvm-purge-');
    if ($temp === false) throw new RuntimeException('Unable to stage purge observations.');
    try {
        $json = json_encode(['identity' => $identity, 'observed' => $now, 'pending' => $pending], JSON_THROW_ON_ERROR);
        if (file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $statePath)) {
            throw new RuntimeException('Unable to save purge observations.');
        }
    } finally {
        if (is_file($temp)) unlink($temp);
    }
    return $eligible;
}

function dvm_purge_run($token)
{
    $lock = fopen('/var/lock/dvm-database.lock', 'c');
    if (!$lock) throw new RuntimeException('DVM database lock is unavailable.');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Another DVM database operation is running.');
        $snapshot = dvm_purge_snapshot();
        $state = '/var/run/dvm/purge.json';
        if ($token === '--auto') {
            if (!$snapshot['enabled']) return [];
            [, $running] = dvm_vnstat_query('/etc/rc.d/rc.vnstat status 2>/dev/null');
            if ($running !== 0) return [];
            if (!is_dir(dirname($state)) && !mkdir(dirname($state), 0755, true) && !is_dir(dirname($state))) {
                throw new RuntimeException('Unable to create the purge observation directory.');
            }
            $candidates = dvm_purge_retention($snapshot, $state, time());
        } else {
            $window = intdiv(time(), 300);
            if (!hash_equals(dvm_purge_token($snapshot, $window), $token) &&
                !hash_equals(dvm_purge_token($snapshot, $window - 1), $token)) {
                throw new RuntimeException('The database, eligible interfaces, or preview changed. Open a new purge preview.');
            }
            $candidates = $snapshot['candidates'];
        }
        $results = [];
        foreach ($candidates as $iface => $identity) {
            try {
                $current = dvm_purge_snapshot((string)$iface);
            } catch (RuntimeException $error) {
                $results[$iface] = false;
                continue;
            }
            $eligible = $current['identity'] === $snapshot['identity'] && ($current['candidates'][$iface] ?? null) === $identity;
            if (!$eligible || ($token === '--auto' && !$current['enabled']) || file_exists('/sys/class/net/'.$iface)) {
                $results[$iface] = false;
                continue;
            }
            $directory = dirname($snapshot['identity'][0]);
            [, $status] = dvm_vnstat_query('vnstat --config /etc/vnstat/vnstat.conf --dbdir '.escapeshellarg($directory).
                ' --remove --force -i '.escapeshellarg((string)$iface).' 2>&1');
            $results[$iface] = $status === 0;
        }
        if ($results) {
            // Verify all removals in one final read. A failed read confirms none.
            [$names, $listStatus] = dvm_vnstat_query('vnstat --config /etc/vnstat/vnstat.conf --db '.escapeshellarg($snapshot['identity'][0]).' --dbiflist 1 2>/dev/null');
            $remaining = array_fill_keys(explode("\n", $names), true);
            foreach ($results as $iface => $ok) $results[$iface] = $ok && $listStatus === 0 && !isset($remaining[$iface]);
        }
        return $results;
    } finally {
        fclose($lock);
    }
}
