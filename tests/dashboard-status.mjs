import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {renderDashboard} from './fixtures/dashboard.mjs';

const context = {window:{}};
vm.runInNewContext(fs.readFileSync('source/usr/local/emhttp/plugins/dvm/js/dvm-dashboard.js', 'utf8'), context);
const {threshold, measure} = context.window.DVMDashboard;
for (const [response, expected] of [
    ['dvm-threshold-error green-text', 'Threshold status unavailable'],
    ['dvm-threshold-error', 'Threshold status unavailable'],
    ['red-text dvm-threshold-error', 'Monitored - Limits Exceeded'],
    ['green-text', 'Monitored - Limits Not Exceeded'],
    ['plain volume data', 'Monitored - No Limits']
]) {
    const [classes, title] = threshold(response);
    assert.equal(title, expected);
    if (expected === 'Threshold status unavailable') assert.match(classes, /fa-exclamation-triangle/);
}
console.log('PASS dashboard threshold precedence');

for (const [version, theme] of [['6.11.5','gray'], ['7.1.5','white'], ['7.2.0','black'], ['7.2.1','azure']]) {
    const html = renderDashboard(version, theme);
    assert.equal(html.match(/id="tblDVMDash"/g)?.length, 1);
    assert.equal(html.match(/class="dvm-value"/g)?.length, 10);
    assert.match(html, /DVMDashboard.mount.*30000/);
    assert.match(html, /eth0 \/ Last Day/);
    assert.doesNotMatch(html, /dvm-(light|dark)\b/);
    assert.match(html, version.startsWith('6.') ? /toggleView\('dvm_view'/ : /tile-header-right-controls/);
    for (const asset of ['dvm-dashboard.js', 'dvm-dashboard.css']) {
        assert.match(html, new RegExp(asset + '\\?v=[a-f0-9]{64}'));
    }
    console.log('PASS dashboard markup', version, theme);
}

// Themes can override Unraid's colors after PHP renders the dashboard.
const css = fs.readFileSync('source/usr/local/emhttp/plugins/dvm/css/dvm-dashboard.css', 'utf8');
assert.doesNotMatch(css, /#[0-9a-f]{3,8}\b|color-scheme\s*:/i);
assert.match(css, /var\(--brand-orange,/);
assert.match(css, /\.dvm-tx\s*\{[^}]*stroke-dasharray:/);
assert.match(css, /\.dvm-line\s*\{[^}]*stroke: currentColor/);
console.log('PASS dashboard host palette and distinct traffic lines');

const first = {iface:'eth0', index:'2', ms:1000, rx:'18446744073709551000', tx:'123'};
const next = {...first, ms:2250, rx:'18446744073709551005', tx:'1250123'};
assert.equal(measure(first, next).rx, 4);
assert.equal(measure(first, next).tx, 1000000);
assert.equal(measure(first, {...first, ms:2000}).rx, 0);
assert.equal(measure(null, first), null);
for (const change of [{iface:'eth1'}, {index:'3'}, {ms:1000}, {ms:500}, {ms:6500}, {rx:'0'}, {tx:'0'}]) {
    assert.equal(measure(first, {...next,...change}), null);
}
console.log('PASS live rates, idle, counter precision, reset, gaps and interface replacement');
