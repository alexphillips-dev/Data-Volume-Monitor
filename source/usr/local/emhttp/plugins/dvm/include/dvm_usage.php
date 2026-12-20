<?php
/* Copyright 2026 alexphillips-dev. Licensed under GPL-2.0. */
require_once __DIR__.'/dvm_samples.php';

// Calendar labels are server civil time (or UTC for UseUTC databases). Use
// UTC arithmetic on the labels so a 23/25-hour day is still one billing day.
function dvm_usage_history($iface, $mode, $runner = null, $now = null, $limit = null)
{
    $groups = ['f'=>['fiveminute', 576], 'h'=>['hour', 1488], 'd'=>['day', 732], 'm'=>['month', 24]];
    if (!isset($groups[$mode]) || !is_string($iface) || $iface === '' || strlen($iface) > 15 ||
        preg_match('/[\x00-\x20\/]/', $iface)) return null;
    $policy = dvm_sample_policy($runner);
    if (!$policy) return null;
    [$group, $maximum] = $groups[$mode];
    $limit = min($maximum, max(1, $limit ?? $maximum));
    [$text, $status] = ($runner ?? 'dvm_vnstat_query')('vnstat --config /etc/vnstat/vnstat.conf --json '.$mode.
        ' --limit '.$limit.' -i '.escapeshellarg($iface).' 2>/dev/null');
    if ($status !== 0) return null;
    $json = json_decode($text, true);
    $interface = $json['interfaces'][0] ?? null;
    if (($interface['name'] ?? null) !== $iface) return null;
    $records = $interface['traffic'][$group] ?? null;
    if (!is_array($records)) return null;
    $sample = dvm_sample_epoch($interface['updated']['timestamp'] ?? null, $policy);
    $now = $now ?? time();
    $civilNow = $now + ($policy['UseUTC'] ? 0 : $policy['offset']);
    $rows = [];
    foreach ($records as $row) {
        $date = $row['date'] ?? [];
        $year = $date['year'] ?? 0;
        $month = $date['month'] ?? 0;
        $day = $mode === 'm' ? 1 : ($date['day'] ?? 0);
        $hour = in_array($mode, ['f','h'], true) ? ($row['time']['hour'] ?? -1) : 0;
        $minute = $mode === 'f' ? ($row['time']['minute'] ?? -1) : 0;
        foreach ([$year,$month,$day,$hour,$minute,$row['rx'] ?? null,$row['tx'] ?? null] as $n) {
            if (!is_int($n) || $n < 0) return null;
        }
        if (!checkdate($month,$day,$year) || $hour > 23 || $minute > 59) return null;
        $key = sprintf('%04d-%02d-%02d', $year, $month, $day);
        if ($mode === 'm') $key = substr($key, 0, 7);
        if ($mode === 'f' || $mode === 'h') $key .= sprintf(' %02d:%02d', $hour, $minute);
        if (isset($rows[$key])) return null;
        $rows[$key] = ['label'=>$key, 'rx'=>$row['rx'], 'tx'=>$row['tx']];
    }
    ksort($rows);
    return ['iface'=>$iface, 'mode'=>$mode, 'rows'=>array_values($rows), 'collectedAt'=>$sample,
        'sampleStale'=>!dvm_sample_fresh($sample, $policy, $now), 'clock'=>gmdate('Y-m-d H:i', $civilNow),
        'zone'=>$policy['UseUTC'] ? 'UTC' : 'Server time', 'monthRotate'=>$policy['MonthRotate']];
}

function dvm_allowance_config(array $config)
{
    $amount = trim((string)($config['ALLOWANCE'] ?? '0'));
    if ($amount === '0' || $amount === '') return null;
    $units = ['GB'=>1000000000, 'TB'=>1000000000000, 'GiB'=>1073741824, 'TiB'=>1099511627776];
    $unit = $config['ALLOWUNIT'] ?? 'GB';
    $day = $config['ALLOWDAY'] ?? '1';
    $mode = $config['ALLOWMODE'] ?? 'total';
    if (!preg_match('/^[1-9][0-9]{0,5}$/D', $amount) || !isset($units[$unit]) ||
        !preg_match('/^([1-9]|[12][0-9]|3[01])$/D', (string)$day) || !in_array($mode, ['rx','tx','total'], true)) {
        return ['error'=>'Invalid allowance settings'];
    }
    return ['limit'=>(int)$amount * $units[$unit], 'day'=>(int)$day, 'mode'=>$mode, 'unit'=>$unit,
        'size'=>$units[$unit], 'iface'=>$config['PRIMARY'] ?? 'eth0'];
}

function dvm_cycle_boundary(DateTimeImmutable $month, $day)
{
    return $month->setDate((int)$month->format('Y'), (int)$month->format('m'), min($day, (int)$month->format('t')));
}

function dvm_allowance_summary(array $plan, $history)
{
    if (!$history || $history['mode'] !== 'd' || $history['iface'] !== $plan['iface']) return ['error'=>'Daily history unavailable'];
    $clock = new DateTimeImmutable($history['clock'], new DateTimeZone('UTC'));
    $today = $clock->setTime(0, 0);
    $month = $today->modify('first day of this month');
    if (dvm_cycle_boundary($month, $plan['day']) > $today) $month = $month->modify('-1 month');
    $start = dvm_cycle_boundary($month, $plan['day']);
    $end = dvm_cycle_boundary($month->modify('+1 month'), $plan['day']);
    $previous = dvm_cycle_boundary($month->modify('-1 month'), $plan['day']);
    $byDate = array_column($history['rows'], null, 'label');
    $total = function ($from, $until) use ($byDate, $plan) {
        $bytes = 0;
        $missing = 0;
        for ($date = $from; $date < $until; $date = $date->modify('+1 day')) {
            $row = $byDate[$date->format('Y-m-d')] ?? null;
            if (!$row) { $missing++; continue; }
            $bytes += $plan['mode'] === 'total' ? $row['rx'] + $row['tx'] : $row[$plan['mode']];
        }
        return [$bytes, $missing];
    };
    [$used,$missing] = $total($start, $today->modify('+1 day'));
    $completed = $start->diff($today)->days;
    $days = $start->diff($end)->days;
    $elapsed = $completed + ((int)$clock->format('H') * 60 + (int)$clock->format('i')) / 1440;
    $complete = !$missing && !$history['sampleStale'];
    $remaining = $complete ? max(0, $plan['limit'] - $used) : null;
    $average = $complete && $elapsed >= 2 ? $used / $elapsed : null;
    $forecast = $average === null ? null : (int)round($average * $days);
    $exhaustion = null;
    if ($average && $forecast >= $plan['limit'] && $remaining > 0) {
        $offset = min($days - 1, (int)floor($plan['limit'] / $average));
        $exhaustion = $start->modify('+'.$offset.' days')->format('Y-m-d');
    }
    $compareDays = min($completed, $previous->diff($start)->days);
    [$last,$gaps] = $total($previous, $previous->modify('+'.$compareDays.' days'));
    [$current,$currentGaps] = $total($start, $start->modify('+'.$compareDays.' days'));
    return $plan + ['start'=>$start->format('Y-m-d'), 'reset'=>$end->format('Y-m-d'),
        'used'=>$used, 'remaining'=>$remaining, 'daysLeft'=>$days - $completed, 'missing'=>$missing,
        'stale'=>$history['sampleStale'], 'percent'=>100 * $used / $plan['limit'], 'forecast'=>$forecast,
        'daily'=>$average, 'pace'=>$complete ? $remaining / ($days - $elapsed) : null, 'exhaustion'=>$exhaustion,
        'comparison'=>$compareDays && !$gaps && !$currentGaps && $complete ?
            ['days'=>$compareDays, 'current'=>$current, 'previous'=>$last] : null];
}

function dvm_current_allowance($config, $history = null)
{
    $plan = dvm_allowance_config($config);
    if (!$plan || isset($plan['error'])) return $plan;
    return dvm_allowance_summary($plan, $history ?? dvm_usage_history($plan['iface'], 'd', null, null, 64));
}
