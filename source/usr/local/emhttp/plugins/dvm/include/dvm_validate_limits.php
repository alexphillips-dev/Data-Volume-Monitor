<?php
// Included by Unraid update.php before it writes the shared threshold form.
require_once __DIR__.'/dvm_threshold.php';
if (!isset($save) || !$save) return;
// Hold the form lock until update.php has finished writing and running the command.
if (isset($keys, $default)) {
    $dvmApplyDir = '/var/run/dvm';
    $dvmApplyLock = @fopen('/var/lock/dvm-apply.lock', 'c');
    if (!$dvmApplyLock || !flock($dvmApplyLock, LOCK_EX | LOCK_NB) ||
        (!is_dir($dvmApplyDir) && !@mkdir($dvmApplyDir, 0755, true)) ||
        @file_put_contents($dvmApplyDir.'/apply-pending', 'pending') !== 7) {
        $save = false;
        unset($_POST['#command']);
        if (function_exists('write_log')) write_log('Settings busy or unable to verify this save. Reload and try again.');
        return;
    }
}
foreach ($_POST as $dvmField => $dvmValue) {
    if (isset($_POST['#default'])) break;
    if (!preg_match('/^(?:(?:RX|TX)LIMIT[HDMY]|CUSTOM[1-6]LIMIT)$/D', $dvmField)) continue;
    $dvmUnit = $_POST[str_replace('LIMIT', 'UNIT', $dvmField)] ?? null;
    $dvmLimit = dvm_threshold_limit($dvmValue, $dvmUnit);
    if ($dvmLimit === null || !is_string($dvmUnit) || !isset(dvm_threshold_maxima()[$dvmUnit])) {
        $save = false;
        unset($_POST['#command']);
        if (function_exists('write_log')) write_log('Invalid DVM threshold or unit. Settings were not saved.');
        return;
    }
    $_POST[$dvmField] = $dvmLimit;
}

// Mirror update.php's flat INI serialization, including native Default resolution.
if (isset($keys, $default)) {
    $dvmExpected = $keys;
    foreach ($_POST as $dvmField => $dvmValue) {
        if ($dvmField[0] !== '#') $dvmExpected[$dvmField] = $default[$dvmField] ?? $dvmValue;
    }
    $dvmText = '';
    foreach ($dvmExpected as $dvmField => $dvmValue) $dvmText .= "$dvmField=\"$dvmValue\"\n";
    $_POST['#arg'] = [hash('sha256', $dvmText)];
}
