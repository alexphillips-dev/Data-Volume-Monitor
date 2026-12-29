<?php
require __DIR__.'/../source/usr/local/emhttp/plugins/dvm/include/dvm_editor.php';
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function failure($operation) {
    try { $operation(); return false; }
    catch (RuntimeException $error) { return true; }
}
function save_current($file, $contents, $base, $persistent, $replace = null) {
    $revision = dvm_editor_revision(file_get_contents($file), $persistent.'/'.basename($file));
    return dvm_editor_save($file, $contents, $base, $persistent, $revision, $replace, $base.'/service.lock');
}
$root = sys_get_temp_dir().'/dvm-save-'.bin2hex(random_bytes(8));
mkdir($root); mkdir($root.'/runtime'); mkdir($root.'/flash');
$file = $root.'/runtime/actions.sh'; $backup = $root.'/flash/actions.sh';
file_put_contents($file, 'original-runtime'); file_put_contents($backup, 'original-flash');
file_put_contents($root.'/blocked-directory', 'blocker');
try {
    check(failure(function () use ($file, $root) {
        save_current($file, 'new-data', $root.'/runtime', $root.'/blocked-directory');
    }), 'Failed persistent write reported success');
    check(file_get_contents($file) === 'original-runtime', 'Runtime changed after persistence failure');
    save_current($file, '', $root.'/runtime', $root.'/flash');
    check(file_get_contents($file) === '' && file_get_contents($backup) === '', 'Empty save did not commit both copies');
    file_put_contents($file, 'runtime-before'); file_put_contents($backup, 'flash-before');
    $replace = function ($from, $to) use ($file) {
        if ($to === realpath($file)) return false;
        return rename($from, $to);
    };
    check(failure(function () use ($file, $root, $replace) {
        save_current($file, 'rejected-update', $root.'/runtime', $root.'/flash', $replace);
    }), 'Failed runtime replacement reported success');
    check(file_get_contents($file) === 'runtime-before', 'Runtime original lost');
    check(file_get_contents($backup) === 'flash-before', 'Persistent original was not rolled back');
    check(failure(function () use ($file, $root) {
        save_current($file, 'rejected-flash-update', $root.'/runtime', $root.'/flash', function () { return false; });
    }), 'Failed flash replacement reported success');
    check(file_get_contents($file) === 'runtime-before' && file_get_contents($backup) === 'flash-before', 'Flash replacement failure changed files');
    unlink($backup);
    check(failure(function () use ($file, $root, $replace) {
        save_current($file, 'rejected-new-backup', $root.'/runtime', $root.'/flash', $replace);
    }), 'Failed runtime save with new backup reported success');
    check(!file_exists($backup), 'New persistent copy remained after failed runtime save');
    save_current($file, "line1\r\nline2\n", $root.'/runtime', $root.'/flash');
    check(file_get_contents($file) === "line1\nline2\n", 'Line endings not normalized');
    check(file_get_contents($file) === file_get_contents($backup), 'Saved copies differ');
    check(glob($root.'/runtime/.dvm-stage-*') === [] && glob($root.'/flash/.dvm-stage-*') === [], 'Staged files leaked');
    $token = dvm_editor_revision(file_get_contents($file), $backup);
    $lockPath = $root.'/runtime/service.lock';
    $service = fopen($lockPath, 'c');
    flock($service, LOCK_EX);
    $busy = failure(function () use ($file,$root,$token,$lockPath) {
        dvm_editor_save($file,'locked',$root.'/runtime',$root.'/flash',$token,null,$lockPath);
    });
    fclose($service);
    file_put_contents($file,'other editor');
    file_put_contents($backup,'other editor');
    $conflict = failure(function () use ($file,$root,$token,$lockPath) {
        dvm_editor_save($file,'stale',$root.'/runtime',$root.'/flash',$token,null,$lockPath);
    });
    check($busy && $conflict, "Service lock respected=$busy, stale save rejected=$conflict");
    check(file_get_contents($file) === 'other editor' && file_get_contents($backup) === 'other editor', 'Stale save changed copies');
    $token = dvm_editor_revision(file_get_contents($file), $backup);
    file_put_contents($backup,'flash changed');
    check(failure(function () use ($file,$root,$token,$lockPath) {
        dvm_editor_save($file,'stale',$root.'/runtime',$root.'/flash',$token,null,$lockPath);
    }), 'Stale flash copy overwritten');
    check(file_get_contents($backup) === 'flash changed', 'Flash conflict changed file');
    echo "PASS: persistence failure, empty save, rollback, line endings, and successful paired save\n";
} finally {
    foreach ([$root.'/runtime', $root.'/flash'] as $dir) {
        foreach (new FilesystemIterator($dir) as $entry) unlink($entry->getPathname());
        rmdir($dir);
    }
    unlink($root.'/blocked-directory'); rmdir($root);
}
