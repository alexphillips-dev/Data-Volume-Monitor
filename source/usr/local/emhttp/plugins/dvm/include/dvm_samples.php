<?php
/* Data Volume Monitor traffic sample validation. Licensed under GPL-2.0. */

function dvm_vnstat_query($command)
{
    $output = [];
    $status = 1;
    exec($command, $output, $status);
    return [implode("\n", $output), $status];
}

function dvm_sample_policy($runner = null)
{
    static $policy;
    if ($runner === null && $policy !== null) return $policy;

    [$config, $status] = ($runner ?? 'dvm_vnstat_query')('vnstat --config /etc/vnstat/vnstat.conf --showconfig 2>/dev/null');
    if ($status !== 0) return null;
    $settings = [];
    foreach (['SaveInterval', 'UpdateInterval', 'MonthRotate', 'MonthRotateAffectsYears', 'UseUTC'] as $key) {
        if (!preg_match('/^\h*;?'.$key.'\h+([0-9]+)\h*$/m', $config, $match)) return null;
        $settings[$key] = (int)$match[1];
    }
    // vnStat uses the host's libc timezone. PHP's configured timezone can differ.
    [$offset, $status] = dvm_vnstat_query('date +%z');
    if ($status !== 0 || !preg_match('/^([+-])([0-9]{2})([0-9]{2})$/D', $offset, $parts)) return null;
    $settings['offset'] = ($parts[1] === '-' ? -1 : 1) * ((int)$parts[2] * 3600 + (int)$parts[3] * 60);
    $settings['maxAge'] = 2 * $settings['SaveInterval'] * 60 + $settings['UpdateInterval'];
    if ($runner === null) $policy = $settings;
    return $settings;
}

function dvm_sample_epoch($value, array $policy)
{
    if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,10}$/D', (string)$value)) {
        return null;
    }
    // The backend interprets stored civil dates in the system zone, including
    // dates stored in UTC. Undo that offset for UTC databases.
    if (!$policy['UseUTC']) return (int)$value;
    [$offset, $status] = dvm_vnstat_query('date -d @'.(int)$value.' +%z');
    if ($status !== 0 || !preg_match('/^([+-])([0-9]{2})([0-9]{2})$/D', $offset, $parts)) return null;
    return (int)$value + ($parts[1] === '-' ? -1 : 1) * ((int)$parts[2] * 3600 + (int)$parts[3] * 60);
}

function dvm_sample_fresh($sample, array $policy, $now)
{
    return $sample !== null && $sample <= $now + $policy['UpdateInterval'] && $now - $sample <= $policy['maxAge'];
}

function dvm_sample_in_period($timestamp, $period, array $policy, $now)
{
    if ((!is_int($timestamp) && !is_string($timestamp)) || !preg_match('/^[1-9][0-9]{0,10}$/D', (string)$timestamp)) {
        return false;
    }
    // vnStat stores local (or UTC) civil bucket labels. It renders both using
    // libc local time, so compare labels in that same calendar.
    static $labels = [];
    if (!isset($labels[$timestamp])) {
        [$label, $status] = dvm_vnstat_query('date -d @'.(int)$timestamp.' +%Y%m%d%H%M');
        if ($status !== 0 || !preg_match('/^[0-9]{12}$/D', $label)) return false;
        $labels[$timestamp] = $label;
    }
    $label = $labels[$timestamp];
    $civilNow = $now + ($policy['UseUTC'] ? 0 : $policy['offset']);
    if ($period === '5') {
        // vnStat labels traffic by the start of its five-minute interval.
        $start = $civilNow - $civilNow % 300;
        if ($label === gmdate('YmdHi', $start)) return true;

        // A fresh interface can still be waiting for the first update and save
        // of the new interval. Only the immediately preceding record qualifies.
        $grace = $policy['SaveInterval'] * 60 + $policy['UpdateInterval'];
        return $civilNow - $start < $grace && $label === gmdate('YmdHi', $start - 300);
    }
    if ($period === 'm' || ($period === 'y' && $policy['MonthRotateAffectsYears'])) {
        $civilNow -= ($policy['MonthRotate'] - 1) * 86400;
    }
    $length = ['h' => 10, 'd' => 8, 'm' => 6, 'y' => 4][$period] ?? 0;
    return $length > 0 && substr($label, 0, $length) === substr(gmdate('YmdHi', $civilNow), 0, $length);
}
