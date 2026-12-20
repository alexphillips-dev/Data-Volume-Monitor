import fs from 'node:fs';
import {spawnSync} from 'node:child_process';

export function renderDashboard(version, theme) {
    const base = 'source/usr/local/emhttp/plugins/dvm/';
    const template = fs.readFileSync(base + 'DVMfooter.page', 'utf8').split('---\n').slice(1).join('---\n');
    const input = `<?php
        $path = '/Dashboard';
        $display = ['theme' => '${theme}', 'refresh' => 1000];
        $dvm_config_running = true;
        $dvm_config_dashb = 'enable';
        $dvm_config_footer = 'disable';
        $dvm_config_primary = 'eth0';
        $dvm_config_footerformat = 'd';
    ?>` + template.replace("require_once '/usr/local/emhttp/plugins/dvm/include/dvm_config.php';", '')
        .replaceAll("parse_ini_file('/etc/unraid-version')['version']", "'" + version + "'")
        .replaceAll('/usr/local/emhttp/plugins/dvm/', base)
        + `<?php if (isset($mytiles)) echo '<table class="dashboard">'.$mytiles['DVM']['column2'].'</table>'; ?>`;
    const result = spawnSync('php', ['-d', 'short_open_tag=1'], {input, encoding:'utf8'});
    if (result.status || result.stderr) throw Error(result.stderr || result.stdout);
    return result.stdout;
}
