<?
/* Copyright Derek Macias (parts of code from NUT package)
 * Copyright macester (parts of code from NUT package)
 * Copyright gfjardim (parts of code from NUT package)
 * Copyright SimonF (parts of code from NUT package)
 * Copyright Mohamed Emad (icon from vnstat-client package)
 * Copyright desertwitch
 * Modified 2026-11-04: Data Volume Monitor naming and repository transition.
 * Modified 2026-11-04: escape report labels and isolate generated image paths.
 *
 * Copyright Dan Landon
 * Copyright Bergware International
 * Copyright Lime Technology
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License 2
 * as published by the Free Software Foundation.
 *
 * The above copyright notice and this permission notice shall be
 * included in all copies or substantial portions of the Software.
 *
 */
require_once __DIR__.'/dvm_config.php';
require_once __DIR__.'/dvm_threshold.php';
require_once __DIR__.'/dvm_usage.php';
require_once __DIR__.'/dvm_report_escape.php';

function dvm_humanFileSize($sizeObj,$unit="") {
    try {
        $size = intval($sizeObj);
        if($size) {
            if( (!$unit && $size >= 1000000000000) || $unit == "TB")
                return number_format(($size/1000000000000),2) . " TB";
            if( (!$unit && $size >= 1000000000) || $unit == "GB")
                return number_format(($size/1000000000),2) . " GB";
            if( (!$unit && $size >= 1000000) || $unit == "MB")
                return number_format(($size/1000000),2) . " MB";
            if( (!$unit && $size >= 1000) || $unit == "KB")
                return number_format(($size/1000),2) . " KB";
            return number_format($size) . " B";
        } else {
            return "0 B";
        }
    } catch (\Throwable $t) {
        return "-";
    } catch (\Exception $e) {
        return "-";
    }
}

function dvm_getVirtualInterfaceServiceMatches() {
    try {
        $matches_raw = shell_exec("/usr/local/emhttp/plugins/dvm/scripts/match_virts 2>/dev/null");
        if($matches_raw) {
            $returnArr = [];
            foreach(preg_split("/\r?\n/", rtrim($matches_raw, "\r\n")) as $match) {
                $submatch = explode(":", $match, 2);
                if(count($submatch) === 2 && $submatch[0] !== '' && $submatch[1] !== '') {
                    if(!empty($returnArr[$submatch[0]])) {
                        $returnArr[$submatch[0]] = $returnArr[$submatch[0]] . " <span>" . dvm_report_html($submatch[1]) . "</span>";
                    } else {
                        $returnArr[$submatch[0]] = "<span>" . dvm_report_html($submatch[1]) . "</span>";
                    }
                } else {
                    continue;
                }
            }
            return $returnArr;
        } else {
            return false;
        }
    } catch (\Throwable $t) {
        error_log($t);
        return false;
    } catch (\Exception $e) {
        error_log($e);
        return false;
    }
}

function dvm_net_inventory($filter = '')
{
    $paths = shell_exec("find /sys/class/net/ -type l".$filter." 2>/dev/null");
    return $paths ? array_fill_keys(explode("\n", trim($paths)), true) : [];
}

function dvm_isPhysicalInterface($string, &$existing_ifaces = null, &$phys_ifaces = null) {
    $phys_ifaces = $phys_ifaces ?? dvm_net_inventory(" ! -lname '*/devices/virtual/net/*'");
    $existing_ifaces = $existing_ifaces ?? dvm_net_inventory();
    if (!$phys_ifaces || !$existing_ifaces) return true;
    $path = '/sys/class/net/'.$string;
    return substr($string, 0, 4) !== 'veth' && (!isset($existing_ifaces[$path]) || isset($phys_ifaces[$path]));
}

function dvm_isExistingInterface($string, &$existing_ifaces = null) {
    $existing_ifaces = $existing_ifaces ?? dvm_net_inventory();
    return !$existing_ifaces || isset($existing_ifaces['/sys/class/net/'.$string]);
}

// Availability describes the data queries in one response, independently of
// threshold decisions. A partial measurement failure makes the whole batch stale.
function dvm_report_query_failed()
{
    $GLOBALS['dvm_report_data_available'] = false;
    return false;
}

function dvm_report_read_query($command)
{
    $lines = [];
    $status = 1;
    exec($command, $lines, $status);
    if ($status !== 0) {
        throw new \RuntimeException('Network statistics query failed.');
    }
    return implode("\n", $lines);
}

function dvm_report_render_query($command, $expectsText = false)
{
    try {
        $result = dvm_report_read_query($command);
        if ($expectsText && trim($result) === '') {
            throw new \RuntimeException('Network statistics query returned no data.');
        }
        return $result;
    } catch (\Throwable $error) {
        dvm_report_query_failed();
        error_log($error->getMessage());
        return $expectsText ? 'Network statistics data is unavailable.' : '';
    }
}

function dvm_getInterfaces(&$existing = null)
{
    global $dvm_config_vifaces;
    global $dvm_config_oifaces;

    $db_ifaces_array = "";
    try {
        $db_ifaces_raw = dvm_report_read_query("vnstat --config /etc/vnstat/vnstat.conf --dbiflist 2>/dev/null");
        if($db_ifaces_raw) {
            $db_ifaces_regex = '/Interfaces in database\: (.*)/';
            if (!preg_match($db_ifaces_regex, $db_ifaces_raw, $db_ifaces_matches)
                || trim($db_ifaces_matches[1]) === '') {
                return dvm_report_query_failed();
            }
            $db_ifaces_array = preg_split('/\s+/', trim($db_ifaces_matches[1]));
            // Share sysfs lookups within one inventory only. Later reports must see changes.
            $existing = $physical = null;
            foreach ($db_ifaces_array as $key => $name) {
                if (($dvm_config_vifaces !== "enable" && !dvm_isPhysicalInterface($name, $existing, $physical)) ||
                    ($dvm_config_oifaces !== "enable" && !dvm_isExistingInterface($name, $existing))) {
                    unset($db_ifaces_array[$key]);
                }
            }
        } else {
            return dvm_report_query_failed();
        }
    } catch (\Throwable $t) {
        error_log($t);
        return dvm_report_query_failed();
    } catch (\Exception $e) {
        error_log($e);
        return dvm_report_query_failed();
    }
    return $db_ifaces_array;
}

function dvm_report_xml_index($iface = null)
{
    try {
        $selection = $iface === null ? '' : ' -i '.escapeshellarg($iface);
        $raw = dvm_report_read_query("vnstat --config /etc/vnstat/vnstat.conf".$selection." --limit 1 --xml 2>/dev/null");
        if (strpos($raw, 'xmlversion') === false) return [];
        $xml = new SimpleXMLElement($raw);
        if ($iface !== null && count($xml->interface) !== 1) return [];
        $index = [];
        foreach ($xml->interface as $node) {
            $name = (string)$node['name'];
            if ($name === '' || array_key_exists($name, $index) || !isset($node->traffic[0])) {
                $index[$name] = null;
                continue;
            }
            $index[$name] = (object)['interface' => [$node]];
        }
        return $index;
    } catch (\Throwable $error) {
        return [];
    }
}

function dvm_getXMLforInterface($iface, $index = null)
{
    if ($iface === '' || $iface === 'noiface') return dvm_report_query_failed();
    $index = $index ?? dvm_report_xml_index($iface);
    // vnStat can resolve aliases. Only the requested database name is valid.
    if (!isset($index[$iface])) return dvm_report_query_failed();
    $xml = $index[$iface];
    $policy = dvm_report_sample_policy();
    $sample = $policy ? dvm_sample_epoch((string)$xml->interface[0]->updated->timestamp, $policy) : null;
    $GLOBALS['dvm_report_samples'][$iface] = [
        'collectedAt' => $sample,
        'sampleStale' => !$policy || !dvm_sample_fresh($sample, $policy, time())
    ];
    return $xml;
}

function dvm_report_sample_policy()
{
    static $policy;
    if ($policy === null) {
        $policy = dvm_sample_policy(function ($command) {
            return [dvm_report_read_query($command), 0];
        }) ?? false;
    }
    return $policy;
}

function dvm_report_collected_label($iface)
{
    $sample = $GLOBALS['dvm_report_samples'][$iface] ?? [];
    if (!isset($sample['collectedAt'])) return ' <small>(Collection time unavailable)</small>';
    $timestamp = $sample['collectedAt'];
    $label = ($sample['sampleStale'] ? 'Stale. ' : '').'Last collected '.gmdate('Y-m-d H:i:s', $timestamp).' UTC';
    return ' <small><time datetime="'.gmdate('c', $timestamp).'">'.$label.'</time></small>';
}

function dvm_report_volume($xml, $period, $direction)
{
    $groups = ['5' => ['fiveminutes', 'fiveminute'], 'h' => ['hours', 'hour'], 'd' => ['days', 'day'],
        'm' => ['months', 'month'], 'y' => ['years', 'year']];
    [$group, $entry] = $groups[$period];
    $record = $xml->interface[0]->traffic[0]->{$group}[0]->{$entry}[0] ?? null;
    if (!isset($record->{$direction}) || !ctype_digit((string)$record->{$direction})) return '—';
    // Keep retained historical data visible on stale interfaces. Current
    // interfaces with no entry for this bucket display a missing value.
    $iface = (string)$xml->interface[0]['name'];
    $sample = $GLOBALS['dvm_report_samples'][$iface] ?? [];
    $policy = dvm_report_sample_policy();
    if ($policy && isset($sample['sampleStale']) && !$sample['sampleStale'] &&
        !dvm_sample_in_period((string)$record->timestamp, $period, $policy, time())) return '—';
    return dvm_humanFileSize($record->{$direction});
}

function dvm_checkAgainstLimits($iface, $time, $limit, $unit, $mode, $str)
{
    $sample = $GLOBALS['dvm_report_samples'][$iface] ?? [];
    $missing = $str === '—' || ($sample['sampleStale'] ?? false);
    $state = $missing && (string)$limit !== '-1' ? 'unavailable' : dvm_threshold_evaluate($iface, $time, $limit, $unit, $mode);
    switch ($state) {
        case 'disabled':
            return $str;
        case 'exceeded':
            return "<span class='red-text'>$str</span>";
        case 'normal':
            return "<span class='green-text'>$str</span>";
        default:
            return "<span class='dvm-threshold-error' title='Threshold status unavailable'>$str <i class='fa fa-exclamation-triangle'></i></span>";
    }
}

function dvm_get_primary_metrics()
{
    global $dvm_config_primary;
    return dvm_primary_volumes(dvm_report_identity($dvm_config_primary));
}

function dvm_primary_volumes($iface)
{
    $xml = dvm_getXMLforInterface($iface);
    return $xml ? dvm_metric_rows($xml, $iface, true) : false;
}

function dvm_report_image($iface, $period, $args, $target)
{
    $path = dvm_report_image_path($iface, $period);
    $stage = $path.'.'.bin2hex(random_bytes(8)).'.png';
    try {
        dvm_report_read_query("vnstati".$args." -c 0 -o ".escapeshellarg($stage).$target);
        if (@file_get_contents($stage, false, null, 0, 8) !== "\x89PNG\r\n\x1a\n" ||
            !($hash = hash_file('sha256', $stage)) || !@rename($stage, $path)) {
            throw new \RuntimeException('Unable to publish traffic image.');
        }
        return "<img alt='Traffic report' src='".dvm_report_html(dvm_report_image_url($iface, $period).'?v='.$hash)."'>";
    } catch (\Throwable $error) {
        dvm_report_query_failed();
        return '<em>Traffic image unavailable.</em>';
    } finally {
        if (is_file($stage)) unlink($stage);
    }
}

function dvm_period_detail($iface, $period)
{
    global $dvm_config_report;
    if (!in_array($period, ['s', '5', 'h', 'd', 'm', 'y'], true)) {
        return dvm_report_query_failed();
    }
    $args = " --config /etc/vnstat/vnstat.conf -".$period;
    $target = " -i ".escapeshellarg($iface)." 2>/dev/null";
    $html = '';
    if (in_array($dvm_config_report, ['images', 'both'], true)) {
        $html .= dvm_report_image($iface, $period, $args, $target);
    }
    if ($dvm_config_report !== 'images') {
        $text = dvm_report_render_query("vnstat".$args.$target, true);
        $html .= "<pre style='font-size:x-small;'>".dvm_report_html($text)."</pre>";
    }
    return $html;
}

function dvm_build_report()
{
    global $dvm_config_report;
    global $dvm_config_vifaces;
    global $dvm_config_primary;
    global $dvm_config_match_virts;

    $returnStr = "";
    $db_ifaces_array = dvm_getInterfaces();

    $virt_iface_matches = false;
    if($dvm_config_match_virts == "enable") {
        $virt_iface_matches = dvm_getVirtualInterfaceServiceMatches();
    }

    if($db_ifaces_array) {
        foreach($db_ifaces_array as $db_iface) {
            $matchedService = "";
            if($virt_iface_matches) {
                $matchedService = $virt_iface_matches[$db_iface] ?? false;
                if($matchedService) {
                    $matchedService = "<span style='font-size:x-small;color:gray;'> {$matchedService}</span>";
                }
            }
            $returnStr .= $db_iface === dvm_report_identity($dvm_config_primary) && count($db_ifaces_array) > 1
                ? "<tr style='border:2px solid;'>" : "<tr>";
            $returnStr .= "<td>".dvm_report_html($db_iface).$matchedService."</td>";
            foreach (['s', '5', 'h', 'd', 'm', 'y'] as $period) {
                $returnStr .= "<td><details><summary>...</summary>".dvm_period_detail($db_iface, $period)."</details></td>";
            }
            $returnStr .= "</tr>";
        }
    } else {
        $returnStr .= "<tr>";
        $returnStr .= "<td colspan='7'><em>Error Occured While Querying Network Interfaces</em></td>";
        $returnStr .= "</tr>";
    }
    return $returnStr;
}

function dvm_build_report_light()
{
    global $dvm_config_primary, $dvm_config_vifaces, $dvm_config_match_virts;
    $primary = dvm_report_identity($dvm_config_primary);
    $existing = null;
    $interfaces = dvm_getInterfaces($existing);
    if (!$interfaces) return "<tr><td colspan='11'><em>Error querying network interfaces</em></td></tr>";
    $matches = $dvm_config_vifaces === 'enable' && $dvm_config_match_virts === 'enable'
        ? dvm_getVirtualInterfaceServiceMatches() : [];
    $index = count($interfaces) > 1 ? dvm_report_xml_index() : null;
    $html = '';
    foreach ($interfaces as $iface) {
        $xml = dvm_getXMLforInterface($iface, $index);
        $label = dvm_report_html($iface);
        if (!$xml) {
            $html .= "<tr><td>".$label."</td><td colspan='10'><em>Error querying network interface</em></td></tr>";
            continue;
        }
        $rows = dvm_metric_rows($xml, $iface, $iface === $primary);
        $cells = '<td>'.implode('</td><td>', array_merge(...$rows)).'</td>';
        $active = dvm_isExistingInterface($iface, $existing);
        if (!$active) {
            $icon = 'fa-low-vision'; $title = 'Removed or Inactive Interface';
        } elseif (strpos($cells, 'red-text') !== false) {
            $icon = 'fa-circle red-orb'; $title = 'Monitored - Limits Exceeded';
        } elseif (strpos($cells, 'dvm-threshold-error') !== false) {
            $icon = 'fa-exclamation-triangle'; $title = 'Threshold status unavailable';
        } elseif (strpos($cells, 'green-text') !== false) {
            $icon = 'fa-circle green-orb'; $title = 'Monitored - Limits Not Exceeded';
        } else {
            $icon = 'fa-circle dvm-gray-orb'; $title = 'Monitored - No Limits';
        }
        if ($active && isset($matches[$iface])) {
            $label .= "<span style='font-size:x-small;color:gray;'> ".$matches[$iface]."</span>";
        }
        $html .= $iface === $primary && count($interfaces) > 1 ? "<tr style='border:2px solid;'>" : '<tr>';
        $html .= "<td><i class='dvmorbiconactive fa $icon' title='$title'></i>".$label.dvm_report_collected_label($iface).'</td>'.$cells.'</tr>';
    }
    return $html;
}

function dvm_metric_rows($xml, $iface, $primary, $periods = ['5', 'h', 'd', 'm', 'y'])
{
    $rows = [];
    foreach ($periods as $period) {
        $row = [];
        foreach (['rx', 'tx'] as $direction) {
            $value = dvm_report_volume($xml, $period, $direction);
            if ($period !== '5') {
                $prefix = 'dvm_config_'.$period;
                $value = $primary ? dvm_checkAgainstLimits($iface, $period, $GLOBALS[$prefix.'limit_'.$direction],
                    $GLOBALS[$prefix.'unit_'.$direction], $direction, $value)
                    : dvm_checkCustomLimits($iface, $period, $direction, $value);
            }
            $row[] = $value;
        }
        $rows[] = $row;
    }
    return $rows;
}

function dvm_checkCustomLimits($iface, $time, $mode, $str)
{
    $normal = $str;
    $unknown = null;
    for ($i = 1; $i <= 6; $i++) {
        $prefix = 'dvm_config_custom'.$i.'_';
        if (dvm_report_identity($GLOBALS[$prefix.'interface'] ?? '') !== $iface
            || ($GLOBALS[$prefix.'time'] ?? null) !== $time
            || ($GLOBALS[$prefix.'mode'] ?? null) !== $mode) {
            continue;
        }
        $result = dvm_checkAgainstLimits($iface, $time, $GLOBALS[$prefix.'limit'], $GLOBALS[$prefix.'unit'], $mode, $str);
        if (strpos($result, 'red-text') !== false) return $result;
        if (strpos($result, 'dvm-threshold-error') !== false) $unknown = $result;
        if (strpos($result, 'green-text') !== false) $normal = $result;
    }
    return $unknown ?? $normal;
}

function dvm_build_dashboard() {
    $metrics = dvm_get_primary_metrics();
    $error = "<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>";
    return implode(';', $metrics ? array_merge(...$metrics) : array_fill(0, 10, $error));
}

function dvm_build_footer()
{
    global $dvm_config_primary, $dvm_config_footerformat;
    $iface = dvm_report_identity($dvm_config_primary);
    $xml = dvm_getXMLforInterface($iface);
    $period = in_array($dvm_config_footerformat, ['5','h','d','m','y'], true) ? $dvm_config_footerformat : 'd';
    if ($xml) {
        [$trafficRx, $trafficTx] = dvm_metric_rows($xml, $iface, true, [$period])[0];
    } else {
        $trafficRx = $trafficTx = "<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>";
    }
    return "<i class='fa fa-arrow-down'></i> ".$trafficRx." <i class='fa fa-arrow-up'></i> ".$trafficTx;
}

function dvm_build_dashboard_mini() {
    global $dvm_config_primary;
    global $dvm_config_footerformat;

    $returnStr = "";
    $dvm_mini_descr = "";

    $dvm_mini = dvm_build_footer();

    if($dvm_mini) {
        switch ($dvm_config_footerformat) {
            case '5':
                $dvm_mini_descr = "Last 5 Minutes:";
                break;
            case 'h':
                $dvm_mini_descr = "Last Hour:";
                break;
            case 'd':
                $dvm_mini_descr = "Last Day:";
                break;
            case 'm':
                $dvm_mini_descr = "Last Month:";
                break;
            case 'y':
                $dvm_mini_descr = "Last Year:";
                break;
        }
        $returnStr .= "$dvm_config_primary / $dvm_mini_descr $dvm_mini";
    } else {
        $returnStr = "$dvm_config_primary / $dvm_mini_descr / <i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>";
    }
    return $returnStr;
}

// One snapshot supplies both the expanded table and the collapsed summary.
// A temporary selection never changes the primary interface or its limits.
function dvm_widget_report($iface)
{
    global $dvm_config_primary, $dvm_report_data_available, $dvm_report_samples;
    $primary = dvm_report_identity($dvm_config_primary);
    // Keep inventory failure separate from availability of primary measurements.
    $available = $dvm_report_data_available;
    $interfaces = dvm_getInterfaces();
    $dvm_report_data_available = $available;
    $choices = array_values(array_unique(array_merge([$primary], $interfaces ?: [])));
    $result = ['interfaces' => $choices, 'iface' => $iface, 'response' => ''];
    if (!is_string($iface) || !in_array($iface, $choices, true)) {
        dvm_report_query_failed();
        return $result;
    }
    if ($iface === $primary) {
        $rows = dvm_primary_volumes($iface);
    } else {
        $xml = dvm_getXMLforInterface($iface);
        if (!$xml) return $result;
        $rows = dvm_metric_rows($xml, $iface, false);
    }
    if ($rows) $result['response'] = implode(';', array_merge(...$rows));
    return $result + ($dvm_report_samples[$iface] ?? []);
}

if(!empty($_GET["mode"])) {
    try {
        $dvm_retarr = [];
        $dvm_report_data_available = true;
        $GLOBALS['dvm_report_samples'] = [];
        switch($_GET["mode"]) {
            case "history":
                $primary = dvm_report_identity($dvm_config_primary);
                $iface = $_GET['iface'] ?? $primary;
                $period = $_GET['period'] ?? 'd';
                $choices = array_values(array_unique(array_merge([$primary], dvm_getInterfaces() ?: [])));
                if (!is_string($iface) || !is_string($period) || !in_array($iface, $choices, true)) {
                    $dvm_retarr['error']['response'] = 'Interface unavailable';
                    break;
                }
                $history = dvm_usage_history($iface, $period);
                $dvm_report_data_available = $history !== null;
                $dvm_retarr['success'] = ['interfaces'=>$choices, 'history'=>$history, 'primary'=>$primary,
                    'sampleStale'=>$history['sampleStale'] ?? true, 'collectedAt'=>$history['collectedAt'] ?? null];
                if ($iface === $primary && $history) {
                    $dvm_retarr['success']['allowance'] = dvm_current_allowance($GLOBALS['dvm_config_cfg'] ?? [],
                        $period === 'd' ? $history : null);
                }
                break;
            case "widget":
                $dvm_retarr["success"] = dvm_widget_report($_GET['iface'] ?? null);
                $cfg = $GLOBALS['dvm_config_cfg'] ?? [];
                if (!empty($cfg['ALLOWANCE']) && ($_GET['iface'] ?? null) === ($cfg['PRIMARY'] ?? 'eth0')) {
                    $dvm_retarr['success']['allowance'] = dvm_current_allowance($cfg);
                }
                break;
            case "detail":
                $iface = $_GET['iface'] ?? null;
                if (!is_string($iface) || !in_array($iface, dvm_getInterfaces() ?: [], true)) {
                    $dvm_retarr['error']['response'] = 'Interface unavailable';
                    break;
                }
                $dvm_retarr['success']['response'] = dvm_period_detail($iface, $_GET['period'] ?? null);
                break;
            case "report":
                $dvm_funcout = dvm_build_report();
                if($dvm_funcout) {
                    $dvm_retarr["success"]["response"] = $dvm_funcout;
                } else {
                    $dvm_retarr["error"]["response"] = "Falsy dvm_build_report() function response!";
                }
                break;
            case "lightreport":
                $dvm_funcout = dvm_build_report_light();
                $dvm_retarr["success"]["samples"] = $GLOBALS["dvm_report_samples"];
                if($dvm_funcout) {
                    $dvm_retarr["success"]["response"] = $dvm_funcout;
                } else {
                    $dvm_retarr["error"]["response"] = "Falsy dvm_build_report_light() function response!";
                }
                break;
            case "footer":
                $dvm_funcout = dvm_build_footer();
                if($dvm_funcout) {
                    $dvm_retarr["success"]["response"] = $dvm_funcout;
                } else {
                    $dvm_retarr["error"]["response"] = "Falsy dvm_build_footer() function response!";
                }
                break;
            case "dashboard":
                $dvm_funcout = dvm_build_dashboard();
                if($dvm_funcout) {
                    $dvm_retarr["success"]["response"] = $dvm_funcout;
                } else {
                    $dvm_retarr["error"]["response"] = "Falsy dvm_build_dashboard() function response!";
                }
                break;
            case "dashboardmini":
                $dvm_funcout = dvm_build_dashboard_mini();
                if($dvm_funcout) {
                    $dvm_retarr["success"]["response"] = $dvm_funcout;
                } else {
                    $dvm_retarr["error"]["response"] = "Falsy dvm_build_dashboard_mini() function response!";
                }
                break;
            default:
                $dvm_retarr["error"]["response"] = "Invalid GET parameters";
                break;
        }
        if (isset($dvm_retarr["success"])) {
            $dvm_retarr["success"]["dataAvailable"] = $dvm_report_data_available;
            if (isset($GLOBALS['dvm_report_samples'][dvm_report_identity($GLOBALS['dvm_config_primary'])])) {
                $dvm_retarr["success"] += $GLOBALS['dvm_report_samples'][dvm_report_identity($GLOBALS['dvm_config_primary'])];
            }
        }
    }
    catch (\Throwable $t) {
        error_log($t);
        $dvm_retarr = [];
        $dvm_retarr["error"]["response"] = $t->getMessage();
    }
    catch (\Exception $e) {
        error_log($e);
        $dvm_retarr = [];
        $dvm_retarr["error"]["response"] = $e->getMessage();
    }
    echo(json_encode($dvm_retarr));
}
?>
