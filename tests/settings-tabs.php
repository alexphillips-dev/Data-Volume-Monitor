<?php
// Exercise the real controls without running inventory, service or flash commands.
$root = __DIR__.'/../source/usr/local/emhttp/plugins/dvm';
require_once $root.'/include/dvm_threshold.php';
require $root.'/include/dvm_inventory.php';
require $root.'/include/dvm_release.php';

function autov($path) { return $path; }
function mk_option($selected, $value, $label) {
    return '<option value="'.htmlspecialchars($value).'"'.($selected === $value ? ' selected' : '').'>'.htmlspecialchars($label).'</option>';
}
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function render_settings($running) {
    global $root;
    $dvm_config_cfg = parse_ini_file($root.'/default.cfg');
    $dvm_config_cfg['SERVICE'] = $running ? 'enable' : 'disable';
    $config = file_get_contents($root.'/include/dvm_config.php');
    check(preg_match('/(\$dvm_config_service[\s\S]*?)(?=\$dvm_config_running)/', $config, $mapping), 'Missing setting mappings');
    eval($mapping[1]);
    $dvm_panel_dir = $root.'/include';
    $display = ['theme'=>'black'];
    $dvm_config_running = $running;
    $dvm_config_installed_backend = 'vnStat 2.14';
    $dvm_interface_inventory = ['status'=>'ok','items'=>['eth0','eth1']];
    $dvm_docker_inventory = $dvm_vm_inventory = ['status'=>'ok','items'=>[]];
    $dvm_last_backup = $double_primary = false;
    $dvm_restore_status = '';
    $dvm_inventory_messages = [];
    $source = file_get_contents($root.'/DVMcontrol.page');
    $html = substr($source, strpos($source, '<link rel="stylesheet"'));
    $html = str_replace("parse_ini_file('/etc/unraid-version')['version']", "'7.2.1'", $html);
    $html = str_replace("hash_file('sha256', '/usr/local/emhttp/plugins/dvm/", "hash_file('sha256', \$root.'/", $html);
    $html = preg_replace('/<\?(?!php|=)/', '<?php ', $html);
    ob_start();
    eval('?>'.$html);
    return ob_get_clean();
}
$html = render_settings(($argv[1] ?? '') === 'running');
if (in_array($argv[1] ?? '', ['running','stopped'], true)) { echo $html; exit; }

$dom = new DOMDocument();
@$dom->loadHTML('<!doctype html><html><body>'.$html.'</body></html>');
$xpath = new DOMXPath($dom);
$expected = ['service'=>'SERVICE','display'=>'PRIMARY','allowance'=>'ALLOWANCE','automation'=>'BADACTIONS',
    'primary'=>'RXLIMITH','secondary'=>'CUSTOM6LIMIT','diagnostics'=>'MANUALCHECK',
    'editor'=>'editdata','analytics'=>'dvm-analytics','health'=>'dvm-health'];
check($xpath->query('//form[@id="editform" and not(ancestor::form)]')->length === 1, 'Editor must have an independent form');
foreach (['DVMeditor', 'DVManalytics', 'DVMhealth'] as $obsolete) {
    check(!is_file($root.'/'.$obsolete.'.page'), 'Duplicate standalone tool registration');
}
foreach (['dvm-poll.js','dvm-insights.css','dvm-health.js','dvm-analytics.js','codemirror.min.js'] as $asset) {
    check(substr_count($html, '/'.$asset) === 1, 'Missing or duplicated '.$asset);
}
check($xpath->query('//*[@data-dvm-tab]')->length === count($expected), 'Unexpected settings tab count');
foreach ($expected as $id=>$field) {
    check($xpath->query("//*[@id='dvm-panel-$id' and @data-dvm-tab]//*[@id='$field']")->length === 1, 'Missing '.$field.' in '.$id);
}
$keys = [];
foreach (['settings'=>2,'display'=>27,'alarms'=>102] as $id=>$count) {
    $form = "//*[@id='dvm-$id' and @method='POST' and @action='/update.php' and @target='progressFrame']";
    foreach (['#command','#file','#apply','#default'] as $key) {
        check($xpath->query($form."//input[@name='$key']")->length === 1, 'Missing or duplicated '.$key.' in '.$id);
    }
    $fields = $xpath->query($form."//*[@name and not(starts-with(@name,'#'))]");
    check($fields->length === $count, 'Unexpected field count for '.$id.' '.$fields->length);
    foreach ($fields as $field) $keys[] = $field->getAttribute('name');
}
$defaults = array_keys(parse_ini_file($root.'/default.cfg'));
sort($defaults);
sort($keys);
check($defaults === $keys, 'Saved setting names changed');
echo "PASS settings tab membership, form targets and every persisted field\n";
