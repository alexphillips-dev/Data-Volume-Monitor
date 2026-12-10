<?php
require __DIR__.'/../source/usr/local/emhttp/plugins/dvm/include/dvm_purge.php';

$path = tempnam(sys_get_temp_dir(), 'dvm-purge-fixture-');
$start = 1800000000;
$snapshot = ['identity' => ['/fixture/vnstat.db', 1, 2, 'config', ['lo']], 'candidates' => ['old0' => [1, 2]]];
function expect($actual, $expected, $label) {
    if ($actual !== $expected) throw new RuntimeException($label);
}
try {
    expect(dvm_purge_retention($snapshot, $path, $start), [], 'First observation must keep history');
    for ($hour = 1; $hour <= 167; $hour++) {
        expect(dvm_purge_retention($snapshot, $path, $start + $hour * 3600), [], 'Seven days must elapse');
    }
    $end = $start + 168 * 3600;
    expect(dvm_purge_retention($snapshot, $path, $end), $snapshot['candidates'], 'Expired absence should be eligible');
    $present = $snapshot;
    $present['candidates'] = [];
    expect(dvm_purge_retention($present, $path, $end + 3600), [], 'Reappearing interfaces are protected');
    expect(dvm_purge_retention($snapshot, $path, $end + 7200), [], 'New absence needs a new grace period');
    expect(dvm_purge_retention($snapshot, $path, $end + 86400 * 9), [], 'A gap resets the grace period');
    echo "PASS: seven-day retention, returning interfaces and interrupted observations\n";
} finally {
    unlink($path);
}
