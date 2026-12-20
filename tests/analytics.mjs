import fs from 'node:fs';
import assert from 'node:assert/strict';
import vm from 'node:vm';
const context = {window:{}};
vm.runInNewContext(fs.readFileSync(new URL('../source/usr/local/emhttp/plugins/dvm/js/dvm-analytics.js',import.meta.url),'utf8'),context);
const {windowRows,totals,csv} = context.window.DVMAnalytics;
const history = {clock:'2024-03-02 01:04',monthRotate:5,rows:[
    {label:'2024-02-29',rx:1,tx:2},{label:'2024-03-02',rx:0,tx:0}
]};
const rows=windowRows(history,'cycle',{start:'2024-02-29'});
assert.equal(rows.length,3);
assert.equal(rows[1].row,null);
assert.equal(rows[2].row.rx,0);
assert.equal(rows[0].prior,'2024-02-26');
assert.equal(totals(rows,'row').missing,1);
assert.equal(totals(rows,'row').total,3);
assert.match(csv(rows),/2024-03-01,,,,2024-02-27,,/);
assert.match(csv(rows),/2024-03-02,0,0,0/);
assert.equal(windowRows(history,'year').at(-1).label,'2024-02');
assert.equal(windowRows(history,'hour').at(-1).label,'2024-03-02 01:05');
assert.equal(windowRows(history,'day')[0].label,'2024-03-01 02:00');
assert.throws(()=>windowRows(history,'custom',null,'2024-03-01','2024-02-29'));
assert.throws(()=>windowRows(history,'custom',null,'2024-03-01','2024-03-03'));
assert.equal(windowRows(history,'week').length,7);
assert.equal(windowRows(history,'month').length,30);
console.log('PASS analytics time windows, prior spans, missing data and CSV');
