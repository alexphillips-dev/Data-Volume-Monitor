<?php
require_once __DIR__.'/../source/usr/local/emhttp/plugins/dvm/include/dvm_health.php';
require_once __DIR__.'/../source/usr/local/emhttp/plugins/dvm/include/dvm_allowance_notify.php';
function verify($ok,$message) { if (!$ok) throw new RuntimeException($message); }
$cfg = ['PRIMARY'=>'private-name','ALLOWANCE'=>'1','ALLOWUNIT'=>'GB','ALLOWMODE'=>'total','ALLOWDAY'=>'31','ALLOWNOTIFY'=>'enable'];
$rows = [];
foreach (['2024-01-31','2024-02-01','2024-02-29','2024-03-01','2024-03-02'] as $label) {
    $rows[] = ['label'=>$label,'rx'=>150000000,'tx'=>50000000];
}
$history = ['mode'=>'d','clock'=>'2024-03-02 12:00','iface'=>'private-name','sampleStale'=>false,'rows'=>$rows];
$summary = dvm_current_allowance($cfg,$history);
verify($summary['start']==='2024-02-29' && $summary['reset']==='2024-03-31', 'Leap cycle');
verify($summary['daysLeft']===29 && $summary['used']===600000000 && $summary['remaining']===400000000, 'Totals');
verify($summary['forecast']===7440000000 && $summary['exhaustion']==='2024-03-04' && $summary['comparison']['previous']===400000000, 'Forecast and comparison');
foreach (['rx'=>450000000,'tx'=>150000000] as $mode=>$used) {
    verify(dvm_current_allowance(['ALLOWMODE'=>$mode]+$cfg,$history)['used']===$used,'Direction');
}
verify(dvm_allowance_config([])===null && dvm_allowance_config(['ALLOWANCE'=>'0'])===null,'Disabled');
foreach (['ALLOWANCE'=>'-1','ALLOWDAY'=>'32','ALLOWMODE'=>'other','ALLOWUNIT'=>'invalid'] as $key=>$value) {
    verify(isset(dvm_allowance_config([$key=>$value]+$cfg)['error']), 'Invalid '.$key);
}
verify(dvm_allowance_config(['ALLOWUNIT'=>'TiB']+$cfg)['limit']===1099511627776, 'Binary unit');
$short = dvm_current_allowance($cfg,['clock'=>'2024-03-01 20:00']+$history);
verify($short['forecast']===null, 'Short history');
$gap = dvm_current_allowance($cfg,['rows'=>array_slice($rows,1,3)]+$history);
verify($gap['missing']===1 && $gap['forecast']===null && $gap['remaining']===null, 'Missing day');
$stale = dvm_current_allowance($cfg,['sampleStale'=>true]+$history);
verify($stale['forecast']===null && $stale['pace']===null, 'Stale history');

$dir = sys_get_temp_dir().'/dvm-warning-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
$file = $dir.'/state.json';
$messages=[];
$send = function($message) use (&$messages) { $messages[]=$message; return true; };
try {
    foreach ([$stale,$gap] as $invalid) verify(!dvm_allowance_warnings($cfg,$invalid,$file,$send),'Invalid history triggered');
    verify(!file_exists($file) && !$messages,'Unexpected write');
    for ($i=0;$i<2;$i++) verify(dvm_allowance_warnings($cfg,$summary,$file,$send),'Warning delivery');
    verify(count($messages)===1 && strpos($messages[0],'Projected')!==false,'Duplicate or missing warning');
    $later=['percent'=>99]+$summary;
    verify(!dvm_allowance_warnings($cfg,$later,$file,function(){return false;}),'Delivery failure hidden');
    verify(dvm_allowance_warnings(['WARN95'=>'disable']+$cfg,$later,$file,$send),'Level retry');
    verify(json_decode(file_get_contents($file),true)['sent']===[50,'forecast',75,90],'Level settings');
    verify(dvm_allowance_warnings($cfg,['start'=>'2024-03-31']+$summary,$file,$send) && count($messages)===3,'New cycle');
    verify(strpos(file_get_contents($file),'private-name')===false,'Names persisted');
} finally { if (file_exists($file)) unlink($file); rmdir($dir); }

$facts=['unraid'=>'7.2.1','backend'=>'2.14','storage'=>"database=verified\ncurrent=mismatch\nprevious=verified\nprivate-name",
    'sync'=>true,'daemon'=>0,'present'=>true,'history'=>$history,'hook'=>true,'restore'=>'private-name','cron'=>true,'docker'=>true,'vm'=>false];
$report=dvm_health_summary($cfg,['version'=>'2026.12.20.03','channel'=>'dev'],$facts,[['status'=>'failed','interface'=>'private-name']]);
verify($report['Failed or deferred rules']===1 && $report['Previous backup']==='Verified' && $report['Latest backup']==='Path mismatch','Health checks');
verify(strpos(json_encode($report),'private-name')===false && strpos(json_encode($report),'150000000')===false,'Support privacy');
echo "PASS cycle boundaries, totals, forecast, warnings and support privacy\n";
