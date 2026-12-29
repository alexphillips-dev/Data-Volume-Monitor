<?php
// Included by Unraid update.php before it writes the shared threshold form.
require_once __DIR__.'/dvm_threshold.php';
if (!isset($save) || isset($_POST['#default'])) return;
foreach ($_POST as $dvmField => $dvmValue) {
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
