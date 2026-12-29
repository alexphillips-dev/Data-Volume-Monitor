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
const hourly = Array.from({length:12}, (_,i)=>({
    label:new Date(Date.UTC(2026,0,1,11,5+i*5)).toISOString().slice(0,16).replace('T',' '),rx:100,tx:0
}));
for (const minute of ['00','01','02','03','04']) {
    const result=windowRows({...history,clock:'2026-01-01 12:'+minute,rows:hourly},'hour');
    assert.equal(result.at(-1).label,'2026-01-01 12:00');
    assert.equal(totals(result,'row').total,1200);
    assert.doesNotMatch(csv(result),/12:05/);
}
const delayed=windowRows({...history,clock:'2026-01-01 12:05',rows:hourly},'hour');
assert.equal(delayed.at(-1).label,'2026-01-01 12:05');
assert.equal(delayed.at(-1).row,null);
assert.equal(delayed.at(-2).row.rx,100);
assert.equal(windowRows(history,'day')[0].label,'2024-03-01 02:00');
assert.throws(()=>windowRows(history,'custom',null,'2024-03-01','2024-02-29'));
assert.throws(()=>windowRows(history,'custom',null,'2024-03-01','2024-03-03'));
assert.equal(windowRows(history,'week').length,7);
assert.equal(windowRows(history,'month').length,30);
console.log('PASS analytics time windows, prior spans, missing data and CSV');
