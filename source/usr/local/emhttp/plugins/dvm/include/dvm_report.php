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

function dvm_isPhysicalInterface($string, &$existing_ifaces = null, &$phys_ifaces = null) {
    try {
        $phys_ifaces = $phys_ifaces ?? shell_exec("find /sys/class/net/ -type l ! -lname '*/devices/virtual/net/*' 2>/dev/null");
        $existing_ifaces = $existing_ifaces ?? shell_exec("find /sys/class/net/ -type l 2>/dev/null");

        if($phys_ifaces && $existing_ifaces) {

            $phys_ifaces_array = explode(PHP_EOL, trim($phys_ifaces));
            $existing_ifaces_array = explode(PHP_EOL, trim($existing_ifaces));

            if(substr($string, 0, 4) == "veth") { return false; }
            if(!in_array("/sys/class/net/" . $string, $existing_ifaces_array)) {
                return true; // keep removed interfaces for later removal
            }

            return in_array("/sys/class/net/" . $string, $phys_ifaces_array);
        } else {
            return true;
        }
    } catch (\Throwable $t) {
        error_log($t);
        return true;
    } catch (\Exception $e) {
        error_log($e);
        return true;
    }
}

function dvm_isExistingInterface($string, &$existing_ifaces = null) {
    try {
        $existing_ifaces = $existing_ifaces ?? shell_exec("find /sys/class/net/ -type l 2>/dev/null");
        if($existing_ifaces) {
            $existing_ifaces_array = explode(PHP_EOL, trim($existing_ifaces));
            return in_array("/sys/class/net/" . $string, $existing_ifaces_array);
        } else {
            return true;
        }
    } catch (\Throwable $t) {
        error_log($t);
        return true;
    } catch (\Exception $e) {
        error_log($e);
        return true;
    }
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

function dvm_getInterfaces()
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

function dvm_getXMLforInterface($iface)
{
    $xml = "";
    $iface = trim($iface);

    try {
        if(!empty($iface) && $iface !== "noiface") {
            $xml_raw = dvm_report_read_query("vnstat --config /etc/vnstat/vnstat.conf -i ". escapeshellarg($iface) ." --limit 1 --xml 2>/dev/null");
            if($xml_raw) {
                if(strpos($xml_raw, "xmlversion") !== false) {
                    $xml = new SimpleXMLElement($xml_raw);
                    if (!isset($xml->interface[0]->traffic[0])) {
                        return dvm_report_query_failed();
                    }
                    $policy = dvm_report_sample_policy();
                    $sample = $policy ? dvm_sample_epoch((string)$xml->interface[0]->updated->timestamp, $policy) : null;
                    $GLOBALS['dvm_report_samples'][$iface] = [
                        'collectedAt' => $sample,
                        'sampleStale' => !$policy || !dvm_sample_fresh($sample, $policy, time())
                    ];
                } else {
                    return dvm_report_query_failed();
                }
            } else {
                return dvm_report_query_failed();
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
    return dvm_primary_volumes($dvm_config_primary);
}

function dvm_primary_volumes($dvm_config_primary)
{
    global $dvm_config_hlimit_rx;
    global $dvm_config_hunit_rx;
    global $dvm_config_dlimit_rx;
    global $dvm_config_dunit_rx;
    global $dvm_config_mlimit_rx;
    global $dvm_config_munit_rx;
    global $dvm_config_ylimit_rx;
    global $dvm_config_yunit_rx;
    global $dvm_config_hlimit_tx;
    global $dvm_config_hunit_tx;
    global $dvm_config_dlimit_tx;
    global $dvm_config_dunit_tx;
    global $dvm_config_mlimit_tx;
    global $dvm_config_munit_tx;
    global $dvm_config_ylimit_tx;
    global $dvm_config_yunit_tx;

    $trafficTotal = [];
    $xml = dvm_getXMLforInterface($dvm_config_primary);

    if($xml) {
        $trafficTotal[0][0] = dvm_report_volume($xml, "5", "rx");
        $trafficTotal[0][1] = dvm_report_volume($xml, "5", "tx");

        $trafficTotal[1][0] = dvm_checkAgainstLimits($dvm_config_primary, "h", $dvm_config_hlimit_rx, $dvm_config_hunit_rx, "rx", dvm_report_volume($xml, "h", "rx"));
        $trafficTotal[1][1] = dvm_checkAgainstLimits($dvm_config_primary, "h", $dvm_config_hlimit_tx, $dvm_config_hunit_tx, "tx", dvm_report_volume($xml, "h", "tx"));

        $trafficTotal[2][0] = dvm_checkAgainstLimits($dvm_config_primary, "d", $dvm_config_dlimit_rx, $dvm_config_dunit_rx, "rx", dvm_report_volume($xml, "d", "rx"));
        $trafficTotal[2][1] = dvm_checkAgainstLimits($dvm_config_primary, "d", $dvm_config_dlimit_tx, $dvm_config_dunit_tx, "tx", dvm_report_volume($xml, "d", "tx"));

        $trafficTotal[3][0] = dvm_checkAgainstLimits($dvm_config_primary, "m", $dvm_config_mlimit_rx, $dvm_config_munit_rx, "rx", dvm_report_volume($xml, "m", "rx"));
        $trafficTotal[3][1] = dvm_checkAgainstLimits($dvm_config_primary, "m", $dvm_config_mlimit_tx, $dvm_config_munit_tx, "tx", dvm_report_volume($xml, "m", "tx"));

        $trafficTotal[4][0] = dvm_checkAgainstLimits($dvm_config_primary, "y", $dvm_config_ylimit_rx, $dvm_config_yunit_rx, "rx", dvm_report_volume($xml, "y", "rx"));
        $trafficTotal[4][1] = dvm_checkAgainstLimits($dvm_config_primary, "y", $dvm_config_ylimit_tx, $dvm_config_yunit_tx, "tx", dvm_report_volume($xml, "y", "tx"));
    } else {
        return false;
    }
    return $trafficTotal;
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
            if ($dvm_config_report == "both") {
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -s -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "s")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -5 -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "5")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -h -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "h")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -d -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "d")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -m -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "m")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -y -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "y")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");

                if($db_iface == $dvm_config_primary) {
                    if(count($db_ifaces_array) > 1) {
                        $returnStr .= "<tr style='border:2px solid;'>";
                    } else {
                        $returnStr .= "<tr>";
                    }
                } else {
                    $returnStr .= "<tr>";
                }
                $returnStr .= "<td>". dvm_report_html($db_iface) . $matchedService . "</td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "s")) ."'><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -s -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "5")) ."'><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -5 -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "h")) ."'><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -h -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "d")) ."'><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -d -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "m")) ."'><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -m -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "y")) ."'><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -y -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "</tr>";
            } else if ($dvm_config_report == "images") {
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -s -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "s")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -5 -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "5")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -h -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "h")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -d -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "d")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -m -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "m")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");
                dvm_report_render_query("vnstati --config /etc/vnstat/vnstat.conf -y -c 1 -o ". escapeshellarg(dvm_report_image_path($db_iface, "y")) ." -i ". escapeshellarg($db_iface) ." 2>/dev/null");

                if($db_iface == $dvm_config_primary) {
                    if(count($db_ifaces_array) > 1) {
                        $returnStr .= "<tr style='border:2px solid;'>";
                    } else {
                        $returnStr .= "<tr>";
                    }
                } else {
                    $returnStr .= "<tr>";
                }
                $returnStr .= "<td>". dvm_report_html($db_iface) . $matchedService . "</td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "s")) ."'></details></td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "5")) ."'></details></td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "h")) ."'></details></td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "d")) ."'></details></td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "m")) ."'></details></td>";
                $returnStr .= "<td><details><summary>...</summary><img src='". dvm_report_html(dvm_report_image_url($db_iface, "y")) ."'></details></td>";
                $returnStr .= "</tr>";
            } else {
                if($db_iface == $dvm_config_primary) {
                    if(count($db_ifaces_array) > 1) {
                        $returnStr .= "<tr style='border:2px solid;'>";
                    } else {
                        $returnStr .= "<tr>";
                    }
                } else {
                    $returnStr .= "<tr>";
                }
                $returnStr .= "<td>". dvm_report_html($db_iface) . $matchedService . "</td>";
                $returnStr .= "<td><details><summary>...</summary><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -s -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "<td><details><summary>...</summary><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -5 -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "<td><details><summary>...</summary><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -h -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "<td><details><summary>...</summary><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -d -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "<td><details><summary>...</summary><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -m -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "<td><details><summary>...</summary><pre style='font-size:x-small;'>".dvm_report_html(dvm_report_render_query("vnstat --config /etc/vnstat/vnstat.conf -y -i ". escapeshellarg($db_iface) ." 2>/dev/null", true))."</pre></details></td>";
                $returnStr .= "</tr>";
            }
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
    global $dvm_config_hlimit_rx;
    global $dvm_config_hunit_rx;
    global $dvm_config_dlimit_rx;
    global $dvm_config_dunit_rx;
    global $dvm_config_mlimit_rx;
    global $dvm_config_munit_rx;
    global $dvm_config_ylimit_rx;
    global $dvm_config_yunit_rx;
    global $dvm_config_hlimit_tx;
    global $dvm_config_hunit_tx;
    global $dvm_config_dlimit_tx;
    global $dvm_config_dunit_tx;
    global $dvm_config_mlimit_tx;
    global $dvm_config_munit_tx;
    global $dvm_config_ylimit_tx;
    global $dvm_config_yunit_tx;
    global $dvm_config_primary;

    global $dvm_config_custom1_interface;
    global $dvm_config_custom1_mode;
    global $dvm_config_custom1_time;
    global $dvm_config_custom1_limit;
    global $dvm_config_custom1_unit;
    global $dvm_config_custom2_interface;
    global $dvm_config_custom2_mode;
    global $dvm_config_custom2_time;
    global $dvm_config_custom2_limit;
    global $dvm_config_custom2_unit;
    global $dvm_config_custom3_interface;
    global $dvm_config_custom3_mode;
    global $dvm_config_custom3_time;
    global $dvm_config_custom3_limit;
    global $dvm_config_custom3_unit;
    global $dvm_config_custom4_interface;
    global $dvm_config_custom4_mode;
    global $dvm_config_custom4_time;
    global $dvm_config_custom4_limit;
    global $dvm_config_custom4_unit;
    global $dvm_config_custom5_interface;
    global $dvm_config_custom5_mode;
    global $dvm_config_custom5_time;
    global $dvm_config_custom5_limit;
    global $dvm_config_custom5_unit;
    global $dvm_config_custom6_interface;
    global $dvm_config_custom6_mode;
    global $dvm_config_custom6_time;
    global $dvm_config_custom6_limit;
    global $dvm_config_custom6_unit;

    global $dvm_config_vifaces;
    global $dvm_config_match_virts;

    $custom_iface_string = "{$dvm_config_custom1_interface};{$dvm_config_custom2_interface};{$dvm_config_custom3_interface};{$dvm_config_custom4_interface};{$dvm_config_custom5_interface};{$dvm_config_custom6_interface}";
    $custom_iface_array = explode(";", trim($custom_iface_string)) ?? [];

    $virt_iface_matches = false;
    if($dvm_config_vifaces == "enable" && $dvm_config_match_virts == "enable") {
        $virt_iface_matches = dvm_getVirtualInterfaceServiceMatches();
    }

    $returnStr = "";
    $db_ifaces_array = dvm_getInterfaces();

    if($db_ifaces_array) {
        foreach($db_ifaces_array as $db_iface) {
            $xml = dvm_getXMLforInterface($db_iface);

            if($xml) {
                if($db_iface == $dvm_config_primary) {
                    $tmpStr = "";

                    $tmpStr .= "<td>". dvm_report_volume($xml, "5", "rx") . "</td>";
                    $tmpStr .= "<td>". dvm_report_volume($xml, "5", "tx") . "</td>";
                    $tmpStr .= "<td>". dvm_checkAgainstLimits($db_iface, "h", $dvm_config_hlimit_rx, $dvm_config_hunit_rx, "rx", dvm_report_volume($xml, "h", "rx")) . "</td>";
                    $tmpStr .= "<td>". dvm_checkAgainstLimits($db_iface, "h", $dvm_config_hlimit_tx, $dvm_config_hunit_tx, "tx", dvm_report_volume($xml, "h", "tx")) . "</td>";
                    $tmpStr .= "<td>". dvm_checkAgainstLimits($db_iface, "d", $dvm_config_dlimit_rx, $dvm_config_dunit_rx, "rx", dvm_report_volume($xml, "d", "rx")) . "</td>";
                    $tmpStr .= "<td>". dvm_checkAgainstLimits($db_iface, "d", $dvm_config_dlimit_tx, $dvm_config_dunit_tx, "tx", dvm_report_volume($xml, "d", "tx")) . "</td>";
                    $tmpStr .= "<td>". dvm_checkAgainstLimits($db_iface, "m", $dvm_config_mlimit_rx, $dvm_config_munit_rx, "rx", dvm_report_volume($xml, "m", "rx")) . "</td>";
                    $tmpStr .= "<td>". dvm_checkAgainstLimits($db_iface, "m", $dvm_config_mlimit_tx, $dvm_config_munit_tx, "tx", dvm_report_volume($xml, "m", "tx")) . "</td>";
                    $tmpStr .= "<td>". dvm_checkAgainstLimits($db_iface, "y", $dvm_config_ylimit_rx, $dvm_config_yunit_rx, "rx", dvm_report_volume($xml, "y", "rx")) . "</td>";
                    $tmpStr .= "<td>". dvm_checkAgainstLimits($db_iface, "y", $dvm_config_ylimit_tx, $dvm_config_yunit_tx, "tx", dvm_report_volume($xml, "y", "tx")) . "</td>";

                    if(count($db_ifaces_array) > 1) {
                        $returnStr .= "<tr style='border:2px solid;'>";
                    } else {
                        $returnStr .= "<tr>";
                    }

                    if(dvm_isExistingInterface($db_iface)) {
                        $matchedService = "";
                        if($virt_iface_matches) {
                            $matchedService = $virt_iface_matches[$db_iface] ?? false;
                            if($matchedService) {
                                $matchedService = "<span style='font-size:x-small;color:gray;'> {$matchedService}</span>";
                            }
                        }
                        if ( strpos ( $tmpStr , "red-text" ) !== false ) {
                            $returnStr .= "<td><i class='dvmorbiconactive fa fa-circle red-orb' title='Monitored - Limits Exceeded'></i>" . dvm_report_html($db_iface) . $matchedService . dvm_report_collected_label($db_iface) . "</td>";
                        } else if ( strpos ( $tmpStr , "dvm-threshold-error" ) !== false ) {
                            $returnStr .= "<td><i class='dvmorbiconactive fa fa-exclamation-triangle' title='Threshold status unavailable'></i>" . dvm_report_html($db_iface) . $matchedService . dvm_report_collected_label($db_iface) . "</td>";
                        } else if ( strpos ( $tmpStr , "green-text" ) !== false ) {
                            $returnStr .= "<td><i class='dvmorbiconactive fa fa-circle green-orb' title='Monitored - Limits Not Exceeded'></i>" . dvm_report_html($db_iface) .  $matchedService . dvm_report_collected_label($db_iface) . "</td>";
                        } else {
                            $returnStr .= "<td><i class='dvmorbiconactive fa fa-circle dvm-gray-orb' title='Monitored - No Limits'></i>" . dvm_report_html($db_iface) . $matchedService . dvm_report_collected_label($db_iface) . "</td>";
                        }
                    } else {
                        $returnStr .= "<td><i class='dvmorbiconactive fa fa-low-vision' title='Removed or Inactive Interface'></i>" . dvm_report_html($db_iface) . dvm_report_collected_label($db_iface) . "</td>";
                    }
                    $returnStr .= $tmpStr;
                    $returnStr .= "</tr>";
                } else if (in_array($db_iface,$custom_iface_array)) {
                    $tmpStr = "";
                    $tmpStr .= "<td>". dvm_report_volume($xml, "5", "rx") . "</td>";
                    $tmpStr .= "<td>". dvm_report_volume($xml, "5", "tx") . "</td>";
                    foreach (['h', 'd', 'm', 'y'] as $time) {
                        foreach (['rx', 'tx'] as $mode) {
                            $value = dvm_report_volume($xml, $time, $mode);
                            $tmpStr .= "<td>".dvm_checkCustomLimits($db_iface, $time, $mode, $value)."</td>";
                        }
                    }

                    $returnStr .= "<tr>";

                    if(dvm_isExistingInterface($db_iface)) {
                        $matchedService = "";
                        if($virt_iface_matches) {
                            $matchedService = $virt_iface_matches[$db_iface] ?? false;
                            if($matchedService) {
                                $matchedService = "<span style='font-size:x-small;color:gray;'> {$matchedService}</span>";
                            }
                        }
                        if ( strpos ( $tmpStr , "red-text" ) !== false ) {
                            $returnStr .= "<td><i class='dvmorbiconactive fa fa-circle red-orb' title='Monitored - Limits Exceeded'></i>" . dvm_report_html($db_iface) . $matchedService . dvm_report_collected_label($db_iface) . "</td>";
                        } else if ( strpos ( $tmpStr , "dvm-threshold-error" ) !== false ) {
                            $returnStr .= "<td><i class='dvmorbiconactive fa fa-exclamation-triangle' title='Threshold status unavailable'></i>" . dvm_report_html($db_iface) . $matchedService . dvm_report_collected_label($db_iface) . "</td>";
                        } else if ( strpos ( $tmpStr , "green-text" ) !== false ) {
                            $returnStr .= "<td><i class='dvmorbiconactive fa fa-circle green-orb' title='Monitored - Limits Not Exceeded'></i>" . dvm_report_html($db_iface) . $matchedService . dvm_report_collected_label($db_iface) . "</td>";
                        } else {
                            $returnStr .= "<td><i class='dvmorbiconactive fa fa-circle dvm-gray-orb' title='Monitored - No Limits'></i>" . dvm_report_html($db_iface) . $matchedService . dvm_report_collected_label($db_iface) . "</td>";
                        }
                    } else {
                        $returnStr .= "<td><i class='dvmorbiconactive fa fa-low-vision' title='Removed or Inactive Interface'></i>" . dvm_report_html($db_iface) . dvm_report_collected_label($db_iface) . "</td>";
                    }
                    $returnStr .= $tmpStr;
                    $returnStr .= "</tr>";
                } else {
                    $returnStr .= "<tr>";

                    if(dvm_isExistingInterface($db_iface)) {
                        $matchedService = "";
                        if($virt_iface_matches) {
                            $matchedService = $virt_iface_matches[$db_iface] ?? false;
                            if($matchedService) {
                                $matchedService = "<span style='font-size:x-small;color:gray;'> {$matchedService}</span>";
                            }
                        }
                        $returnStr .= "<td><i class='dvmorbiconactive fa fa-circle dvm-gray-orb' title='Monitored - No Limits'></i>". dvm_report_html($db_iface) . $matchedService . dvm_report_collected_label($db_iface) . "</td>";
                    } else {
                        $returnStr .= "<td><i class='dvmorbiconactive fa fa-low-vision' title='Removed or Inactive Interface'></i>" . dvm_report_html($db_iface) . dvm_report_collected_label($db_iface) . "</td>";
                    }
                    $returnStr .= "<td>". dvm_report_volume($xml, "5", "rx") . "</td>";
                    $returnStr .= "<td>". dvm_report_volume($xml, "5", "tx") . "</td>";
                    $returnStr .= "<td>". dvm_report_volume($xml, "h", "rx") . "</td>";
                    $returnStr .= "<td>". dvm_report_volume($xml, "h", "tx") . "</td>";
                    $returnStr .= "<td>". dvm_report_volume($xml, "d", "rx") . "</td>";
                    $returnStr .= "<td>". dvm_report_volume($xml, "d", "tx") . "</td>";
                    $returnStr .= "<td>". dvm_report_volume($xml, "m", "rx") . "</td>";
                    $returnStr .= "<td>". dvm_report_volume($xml, "m", "tx") . "</td>";
                    $returnStr .= "<td>". dvm_report_volume($xml, "y", "rx") . "</td>";
                    $returnStr .= "<td>". dvm_report_volume($xml, "y", "tx") . "</td>";
                    $returnStr .= "</tr>";
                }
            } else {
                $returnStr .= "<tr>";
                $returnStr .= "<td>". dvm_report_html($db_iface) . dvm_report_collected_label($db_iface) . "</td>";
                $returnStr .= "<td colspan='10'><i class='dvmorbiconactive fa fa-exclamation-circle' title='Removed or Inactive Interface'></i><em>Error Occured While Querying Network Interface</em></td>";
                $returnStr .= "</tr>";
            }
        }
    } else {
        $returnStr .= "<tr>";
        $returnStr .= "<td colspan='11'><em>Error Occured While Querying Network Interfaces</em></td>";
        $returnStr .= "</tr>";
    }
    return $returnStr;
}

function dvm_checkCustomLimits($iface, $time, $mode, $str)
{
    $normal = $str;
    $unknown = null;
    for ($i = 1; $i <= 6; $i++) {
        $prefix = 'dvm_config_custom'.$i.'_';
        if (($GLOBALS[$prefix.'interface'] ?? null) !== $iface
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
    $returnStr = "";
    $dvm_metrics = [];

    $dvm_5 = [];
    $dvm_h = [];
    $dvm_d = [];
    $dvm_m = [];
    $dvm_y = [];

    $dvm_metrics = dvm_get_primary_metrics();

    if($dvm_metrics) {
        $dvm_5 = $dvm_metrics[0];
        $dvm_h = $dvm_metrics[1];
        $dvm_d = $dvm_metrics[2];
        $dvm_m = $dvm_metrics[3];
        $dvm_y = $dvm_metrics[4];

        $returnStr .= "{$dvm_5[0]};{$dvm_5[1]};{$dvm_h[0]};{$dvm_h[1]};{$dvm_d[0]};{$dvm_d[1]};{$dvm_m[0]};{$dvm_m[1]};{$dvm_y[0]};{$dvm_y[1]}";
    } else {
        $returnStr .= "<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>;<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>;<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>;<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>;<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>;<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>;<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>;<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>;<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>;<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>";
    }
    return $returnStr;
}

function dvm_build_footer()
{
    global $dvm_config_hlimit_rx;
    global $dvm_config_hunit_rx;
    global $dvm_config_dlimit_rx;
    global $dvm_config_dunit_rx;
    global $dvm_config_mlimit_rx;
    global $dvm_config_munit_rx;
    global $dvm_config_ylimit_rx;
    global $dvm_config_yunit_rx;
    global $dvm_config_hlimit_tx;
    global $dvm_config_hunit_tx;
    global $dvm_config_dlimit_tx;
    global $dvm_config_dunit_tx;
    global $dvm_config_mlimit_tx;
    global $dvm_config_munit_tx;
    global $dvm_config_ylimit_tx;
    global $dvm_config_yunit_tx;
    global $dvm_config_primary;
    global $dvm_config_footerformat;

    $xml = dvm_getXMLforInterface($dvm_config_primary);

    if($xml) {
        switch ($dvm_config_footerformat) {
            case '5':
                $trafficRx = dvm_report_volume($xml, "5", "rx");
                $trafficTx = dvm_report_volume($xml, "5", "tx");
                break;
            case 'h':
                $trafficRx = dvm_checkAgainstLimits($dvm_config_primary, "h", $dvm_config_hlimit_rx, $dvm_config_hunit_rx, "rx", dvm_report_volume($xml, "h", "rx"));
                $trafficTx = dvm_checkAgainstLimits($dvm_config_primary, "h", $dvm_config_hlimit_tx, $dvm_config_hunit_tx, "tx", dvm_report_volume($xml, "h", "tx"));
                break;
            case 'd':
                $trafficRx = dvm_checkAgainstLimits($dvm_config_primary, "d", $dvm_config_dlimit_rx, $dvm_config_dunit_rx, "rx", dvm_report_volume($xml, "d", "rx"));
                $trafficTx = dvm_checkAgainstLimits($dvm_config_primary, "d", $dvm_config_dlimit_tx, $dvm_config_dunit_tx, "tx", dvm_report_volume($xml, "d", "tx"));
                break;
            case 'm':
                $trafficRx = dvm_checkAgainstLimits($dvm_config_primary, "m", $dvm_config_mlimit_rx, $dvm_config_munit_rx, "rx", dvm_report_volume($xml, "m", "rx"));
                $trafficTx = dvm_checkAgainstLimits($dvm_config_primary, "m", $dvm_config_mlimit_tx, $dvm_config_munit_tx, "tx", dvm_report_volume($xml, "m", "tx"));
                break;
            case 'y':
                $trafficRx = dvm_checkAgainstLimits($dvm_config_primary, "y", $dvm_config_ylimit_rx, $dvm_config_yunit_rx, "rx", dvm_report_volume($xml, "y", "rx"));
                $trafficTx = dvm_checkAgainstLimits($dvm_config_primary, "y", $dvm_config_ylimit_tx, $dvm_config_yunit_tx, "tx", dvm_report_volume($xml, "y", "tx"));
                break;
        }
    } else {
        $trafficRx = "<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>";
        $trafficTx = "<i class='fa fa-times dvm-threshold-error' title='Error Querying Network Interface - Missing or Misspelled Primary Interface?'></i>";
    }
    return("<i class='fa fa-arrow-down'></i> " . $trafficRx . " <i class='fa fa-arrow-up'></i> " . $trafficTx);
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
    $primary = html_entity_decode($dvm_config_primary, ENT_QUOTES, 'UTF-8');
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
        $rows = [];
        foreach (['5', 'h', 'd', 'm', 'y'] as $period) {
            $row = [];
            foreach (['rx', 'tx'] as $direction) {
                $value = dvm_report_volume($xml, $period, $direction);
                $row[] = $period === '5' ? $value : dvm_checkCustomLimits($iface, $period, $direction, $value);
            }
            $rows[] = $row;
        }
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
            case "widget":
                $dvm_retarr["success"] = dvm_widget_report($_GET['iface'] ?? null);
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
            if (isset($GLOBALS['dvm_report_samples'][$GLOBALS['dvm_config_primary']])) {
                $dvm_retarr["success"] += $GLOBALS['dvm_report_samples'][$GLOBALS['dvm_config_primary']];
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
