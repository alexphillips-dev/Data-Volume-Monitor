<?php
require_once __DIR__.'/../source/usr/local/emhttp/plugins/dvm/include/dvm_live.php';
function check_live($ok) { if (!$ok) throw new RuntimeException('Unexpected live sample'); }

$root = sys_get_temp_dir().'/dvm-counter-'.bin2hex(random_bytes(6));
$dir = $root.'/br0.10';
mkdir($dir.'/statistics', 0700, true);
try {
    file_put_contents($dir.'/ifindex', "4\n");
    file_put_contents($dir.'/statistics/rx_bytes', "18446744073709551615\n");
    file_put_contents($dir.'/statistics/tx_bytes', "0\n");
    $sample = dvm_live_sample('br0.10', $root);
    check_live($sample['iface'] === 'br0.10' && $sample['rx'] === '18446744073709551615'
        && $sample['tx'] === '0' && $sample['index'] === '4' && is_int($sample['ms']));
    foreach ([null, [], '.', '..', '', 'missing', './br0.10', "br0.10\0"] as $bad) {
        check_live(dvm_live_sample($bad, $root) === null);
    }
    file_put_contents($dir.'/statistics/tx_bytes', "bad\n");
    check_live(dvm_live_sample('br0.10', $root) === null);
    unlink($dir.'/statistics/tx_bytes');
    check_live(dvm_live_sample('br0.10', $root) === null);
} finally {
    foreach (['ifindex','statistics/rx_bytes','statistics/tx_bytes'] as $path) {
        if (is_file($dir.'/'.$path)) unlink($dir.'/'.$path);
    }
    rmdir($dir.'/statistics');
    rmdir($dir);
    rmdir($root);
}
echo "PASS isolated live interface counters and unavailable samples\n";
