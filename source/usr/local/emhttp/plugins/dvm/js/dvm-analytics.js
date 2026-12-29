/* Copyright 2026 alexphillips-dev. Licensed under GPL-2.0. */
(function (root) {
    'use strict';
    if (root.DVMAnalytics) return;
    const modes = {hour:'f', day:'h', week:'d', month:'d', year:'m', custom:'d', cycle:'d'};
    const day = 86400000;
    const date = value => Date.parse(value.replace(' ', 'T') + (value.length === 10 ? 'T00:00' : '') + ':00Z');
    const label = (ms, mode) => new Date(ms).toISOString().slice(0, mode === 'm' ? 7 : mode === 'd' ? 10 : 16).replace('T',' ');
    const sum = row => row ? row.rx + row.tx : null;
    const number = (n, unit) => n.toFixed(2) + ' ' + unit;

    function bytes(n) {
        if (n == null) return '—';
        const units = ['B','KB','MB','GB','TB','PB','EB'];
        let i = 0;
        while (n >= 1000 && i < units.length-1) { n /= 1000; i++; }
        return i ? number(n, units[i]) : Math.round(n) + ' B';
    }

    function windowRows(history, range, plan, from, until) {
        const mode = modes[range];
        const clock = date(history.clock);
        const step = mode === 'f' ? 300000 : mode === 'h' ? 3600000 : day;
        let end = Math.floor(clock / step) * step;
        let count = {hour:12,day:24,week:7,month:30,year:12}[range];
        if (range === 'cycle') {
            if (!plan || plan.error) throw Error('Select the primary interface and configure a monthly allowance under DVM Settings.');
            from = plan.start;
            until = history.clock.slice(0,10);
        }
        if (range === 'custom' || range === 'cycle') {
            end = date(until);
            count = 1 + (end - date(from)) / day;
            if (!Number.isInteger(count) || count < 1 || count > 366 || end > clock) {
                throw Error('Choose 1–366 days ending no later than the server’s current date.');
            }
        }
        const month = new Date(clock - (history.monthRotate - 1) * day);
        const buckets = new Map(history.rows.map(row => [row.label,row]));
        function key(i) {
            return label(mode === 'm' ? Date.UTC(month.getUTCFullYear(), month.getUTCMonth()+i, 1) : end + i*step, mode);
        }
        return Array.from({length:count}, (_, i) => {
            const current = key(i-count+1), prior = key(i-2*count+1);
            return {label:current, row:buckets.get(current) || null, prior, previous:buckets.get(prior) || null};
        });
    }

    function totals(rows, field) {
        const values = rows.map(r => r[field]).filter(Boolean);
        const rx = values.reduce((n,r) => n+r.rx,0), tx = values.reduce((n,r) => n+r.tx,0);
        return {rx,tx,total:rx+tx,missing:rows.length-values.length};
    }

    function csv(rows) {
        return ['period,rx_bytes,tx_bytes,total_bytes,previous_period,previous_rx_bytes,previous_tx_bytes',
            ...rows.map(({label,row,prior,previous}) =>
                [label,row?.rx,row?.tx,sum(row),prior,previous?.rx,previous?.tx].join(','))].join('\r\n');
    }

    function download(blob, name) {
        if (!blob) return;
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'dvm-' + name;
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 30000);
    }

    function showBudget(panel, plan) {
        panel.replaceChildren();
        panel.hidden = !plan;
        if (!plan) return;
        if (plan.error) { panel.textContent = plan.error; return; }
        const volume = n => number(n/plan.size, plan.unit);
        const text = (tag, value) => {
            const line = document.createElement(tag);
            line.textContent = value;
            panel.append(line);
        };
        const direction = {total:'Combined',rx:'Download',tx:'Upload'}[plan.mode];
        text('strong', direction + ' allowance · ' + plan.start + ' · Resets ' + plan.reset);
        if (plan.missing || plan.stale) {
            text('div', 'Incomplete history · ' + plan.missing + ' missing daily records' + (plan.stale ? ' · collection stale' : '') +
                '. Forecast and warnings paused.');
            return;
        }
        const progress = document.createElement('progress');
        progress.max = 100;
        progress.value = Math.min(plan.percent,100);
        progress.setAttribute('aria-label', 'Percentage used');
        panel.append(progress);
        text('div', plan.percent.toFixed(1) + '% · ' + volume(plan.used) + ' of ' + volume(plan.limit) +
            ' · ' + volume(plan.remaining) + ' left · ' + plan.daysLeft + ' days including today');
        text('div', 'Daily budget ' + volume(plan.pace) + (plan.forecast == null ? ' · Forecast available after two days' :
            ' · Average ' + volume(plan.daily) + ' · Projected ' + volume(plan.forecast) +
            (plan.exhaustion ? ' · Expected to reach limit on ' + plan.exhaustion : '')));
        const c = plan.comparison;
        if (c) text('small', 'First ' + c.days + ' complete days · ' + volume(c.current) + ' this cycle vs ' + volume(c.previous) + ' last cycle');
    }

    function paint(canvas, rows, series, compare, index) {
        const bounds = canvas.getBoundingClientRect();
        const w = bounds.width, h = bounds.height;
        if (w < 1 || h < 1) return;
        const style = getComputedStyle(canvas);
        const ratio = Math.max(1, window.devicePixelRatio);
        canvas.width = Math.round(w*ratio);
        canvas.height = Math.round(h*ratio);
        const ctx = canvas.getContext('2d');
        ctx.scale(ratio,ratio);
        ctx.fillStyle = style.backgroundColor;
        ctx.fillRect(0,0,w,h);
        const panel = canvas.closest('.dvm-insights');
        const colors = {
            rx:getComputedStyle(panel.querySelector('.dvm-cards > div:first-child strong')).color,
            tx:getComputedStyle(panel.querySelector('.dvm-cards > div:nth-child(2) strong')).color,
            total:style.color
        };
        const channels = series === 'both' ? ['rx','tx'] : [series];
        const fields = compare ? ['previous','row'] : ['row'];
        const read = (r,key) => r ? key === 'total' ? sum(r) : r[key] : null;
        let peak = 1;
        for (const {row,previous} of rows) for (const key of channels) {
            peak = Math.max(peak, read(row,key), compare ? read(previous,key) : 0);
        }
        const left = 78, bottom = h-30;
        const x = i => left + (w-left-12)*(rows.length === 1 ? .5 : i/(rows.length-1));
        const y = value => bottom - (bottom-18)*value/peak;
        ctx.font = '11px sans-serif';
        ctx.fillStyle = style.color;
        ctx.strokeStyle = style.color;
        for (let j=0;j<=4;j++) {
            const v = peak*j/4;
            ctx.fillText(bytes(v),5,y(v)+4);
            ctx.globalAlpha=.25;
            ctx.beginPath(); ctx.moveTo(left,y(v)); ctx.lineTo(w-8,y(v)); ctx.stroke();
            ctx.globalAlpha=1;
        }
        ctx.fillText(rows[0].label, left-12,h-8);
        if (rows.length > 1 && w>290) {
            ctx.textAlign='right';
            ctx.fillText(rows[rows.length-1].label,w-7,h-8);
        }
        for (const field of fields) for (const key of channels) {
            ctx.strokeStyle = ctx.fillStyle = colors[key];
            ctx.globalAlpha = field === 'row' ? 1 : .55;
            ctx.lineWidth = 2;
            ctx.setLineDash(field === 'row' ? [] : [5,4]);
            ctx.beginPath();
            let gap = true;
            rows.forEach((r,i) => {
                const v = read(r[field],key);
                if (v == null) { gap=true; return; }
                if (gap) ctx.moveTo(x(i),y(v)); else ctx.lineTo(x(i),y(v));
                if (gap || i===index) ctx.fillRect(x(i)-2,y(v)-2,4,4);
                gap=false;
            });
            ctx.stroke();
        }
        ctx.globalAlpha=1;
        ctx.setLineDash([]);
        ctx.fillStyle=style.color;
        ctx.globalAlpha=.6;
        ctx.fillRect(x(index),5,1,bottom);
    }
    function mount(panel) {
        if (root.DVMAnalytics.dispose) root.DVMAnalytics.dispose();
        const field = name => panel.querySelector('[data-field="'+name+'"]');
        const iface = field('iface'), range = field('range'), series = field('series');
        const from = field('from'), until = field('until'), compare = field('compare');
        const canvas = panel.querySelector('canvas');
        let result, rows = [], index = 0, disposed = false;
        const query = {mode:'history', period:modes[range.value], iface:iface.value};

        function inspect(i) {
            if (!rows.length) return;
            index = Math.max(0, Math.min(i,rows.length-1));
            const sample = rows[index];
            const describe = r => r ? '↓ ' + bytes(r.rx) + '  ↑ ' + bytes(r.tx) + '  Total ' + bytes(sum(r)) : 'No record';
            field('point').textContent = sample.label + ' · ' + describe(sample.row) +
                (compare.checked ? ' | ' + sample.prior + ' · ' + describe(sample.previous) : '');
            paint(canvas, rows, series.value, compare.checked, index);
        }

        function heatmap() {
            const heat = field('heat');
            heat.hidden = result.history.mode !== 'd';
            if (heat.hidden) return;
            heat.innerHTML = '<strong>Daily traffic · stronger color indicates higher combined usage</strong><div class="dvm-days"></div>';
            const grid = heat.lastChild;
            for (const title of ['Mon','Tue','Wed','Thu','Fri','Sat','Sun']) {
                const span = document.createElement('span');
                span.textContent = title;
                grid.append(span);
            }
            const peak = Math.max(1,...rows.map(r => sum(r.row)));
            rows.forEach(({label,row},i) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = row ? label.slice(5) : '—';
                button.title = label + ' · ' + bytes(sum(row));
                button.setAttribute('aria-label',button.title);
                if (!i) button.style.gridColumnStart = String(1+(new Date(date(label)).getUTCDay()+6)%7);
                if (row) button.style.backgroundColor = 'color-mix(in srgb, var(--rx) ' + (6+42*sum(row)/peak) + '%, transparent)';
                button.onclick = () => inspect(i);
                grid.append(button);
            });
        }

        function render() {
            from.parentElement.hidden = until.parentElement.hidden = range.value !== 'custom';
            if (!result) return;
            const history = result.history;
            showBudget(field('budget'), result.allowance);
            from.max = until.max = history.clock.slice(0,10);
            if (!from.value) from.value = label(date(until.max)-6*day,'d');
            if (!until.value) until.value = until.max;
            try {
                rows = windowRows(history,range.value,result.allowance,from.value,until.value);
            } catch (error) {
                rows = [];
                field('content').hidden = true;
                field('notice').textContent = error.message;
                return;
            }
            const t = totals(rows,'row'), previous = totals(rows,'previous');
            field('content').hidden = t.missing === rows.length;
            const warnings = [history.zone];
            if (history.mode === 'm') warnings.push('vnStat month starts on day ' + history.monthRotate);
            if (t.missing) warnings.push(t.missing + ' missing records · totals cover recorded buckets only');
            if (compare.checked && previous.missing) warnings.push('Prior period incomplete');
            field('notice').textContent = warnings.join(' · ');
            if (field('content').hidden) return;
            const cards = field('cards');
            cards.replaceChildren();
            const metric = (caption,value) => {
                const box = document.createElement('div');
                box.textContent=caption;
                const strong = document.createElement('strong');
                strong.textContent=value;
                box.append(strong); cards.append(box);
            };
            metric('Download',bytes(t.rx)); metric('Upload',bytes(t.tx)); metric('Combined',bytes(t.total));
            metric('Average per ' + ({f:'5 min',h:'hour',d:'day',m:'month'})[history.mode],bytes(t.total/(rows.length-t.missing)));
            if (compare.checked) metric('Previous total', previous.missing ? 'Incomplete' : bytes(previous.total));
            const peak = rows.filter(r=>r.row).reduce((a,b)=>sum(b.row)>sum(a.row)?b:a);
            field('peak').textContent='Peak combined · ' + peak.label + ' · ' + bytes(sum(peak.row));
            field('legend').innerHTML=({both:'<span class="dvm-download">↓ Download</span> · <span class="dvm-upload">↑ Upload</span>',rx:'↓ Download',tx:'↑ Upload',total:'Combined'})[series.value] +
                (compare.checked ? ' · Dashed = preceding equal span' : '');
            const body=panel.querySelector('tbody');
            body.replaceChildren();
            for (const {label,row,previous} of rows) {
                const tr=body.insertRow();
                for (const value of [label,bytes(row?.rx),bytes(row?.tx),bytes(sum(row)),bytes(sum(previous))]) tr.insertCell().textContent=value;
            }
            heatmap();
            inspect(rows.length-1);
        }

        const visible = () => !disposed && panel.isConnected && !document.hidden && panel.getClientRects().length>0;
        const poll = DVMPoll.create({
            key:'dvmAnalytics', interval:60000, isActive:visible,
            requests:[{key:'data',data:query,validate(data) {
                const success=data?.success;
                if (!Array.isArray(success?.interfaces)) return false;
                if (success.interfaces.includes(query.iface) &&
                    JSON.stringify(success.interfaces)!==JSON.stringify(Array.from(iface.options,o=>o.value))) {
                    iface.replaceChildren(...success.interfaces.map(name=>new Option(name,name)));
                    iface.value=query.iface;
                }
                return success.dataAvailable && success.history?.iface===query.iface && success.history.mode===query.period;
            }}],
            render(responses) { result=responses.data.success; render(); },
            onState(state) {
                field('status').textContent = DVMPoll.statusText(state);
                if (state.phase === 'stale' && result) {
                    field('status').textContent += ' Check collection and retention before using these totals.';
                    if (result.allowance) {
                        result.allowance.stale = true;
                        showBudget(field('budget'), result.allowance);
                    }
                }
            }
        });
        function refresh() {
            const changed = iface.value !== query.iface || query.period !== modes[range.value];
            poll.stop(changed);
            if (changed) {
                result=null; rows=[];
                field('content').hidden=field('budget').hidden=true;
                field('notice').textContent='';
            }
            query.iface=iface.value;
            query.period=modes[range.value];
            render();
            if (visible()) poll.start();
        }
        function pointer(event) {
            const box=canvas.getBoundingClientRect();
            inspect(Math.round((event.clientX-box.left-78)*(rows.length-1)/Math.max(1,box.width-90)));
        }
        function keyboard(event) {
            if (['ArrowLeft','ArrowRight'].includes(event.key)) {
                event.preventDefault(); inspect(index+(event.key==='ArrowLeft'?-1:1));
            }
        }
        canvas.addEventListener('pointermove',pointer);
        canvas.addEventListener('keydown',keyboard);
        for (const input of [from,until,series,compare]) input.onchange=render;
        iface.onchange=range.onchange=field('refresh').onclick=refresh;
        field('csv').onclick=()=>download(new Blob([csv(rows)],{type:'text/csv'}),'history.csv');
        field('json').onclick=()=>download(new Blob([JSON.stringify({iface:query.iface,zone:result.history.zone,
            collectedAt:result.history.collectedAt,mode:query.period,rows},null,2)],{type:'application/json'}),'history.json');
        field('png').onclick=()=>canvas.toBlob(blob=>download(blob,'chart.png'));
        function sync() {
            if (!panel.isConnected) { dispose(); return; }
            if (visible()) { poll.start(); inspect(index); } else poll.stop();
        }
        function dispose() {
            disposed = true;
            cancelAnimationFrame(frame);
            observer.disconnect();
            themeObserver.disconnect();
            document.removeEventListener('load',themeLoad,true);
            canvas.removeEventListener('pointermove',pointer);
            canvas.removeEventListener('keydown',keyboard);
            for (const input of [from,until,series,compare,iface,range]) input.onchange=null;
            for (const key of ['refresh','csv','json','png']) field(key).onclick=null;
            document.removeEventListener('visibilitychange',sync);
            poll.stop();
        }
        let frame;
        const observer = new ResizeObserver(() => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(sync);
        });
        observer.observe(panel);
        function redraw() {
            if (visible()) inspect(index);
        }
        function themeLoad(event) {
            if (event.target.tagName === 'LINK') redraw();
        }
        const themeObserver = new MutationObserver(redraw);
        themeObserver.observe(document.documentElement,{attributes:true});
        themeObserver.observe(document.body,{attributes:true});
        themeObserver.observe(document.head,{childList:true,subtree:true,attributes:true,characterData:true});
        document.addEventListener('load',themeLoad,true);
        document.addEventListener('visibilitychange',sync);
        root.DVMAnalytics.dispose=dispose;
        sync();
        return sync;
    }

    root.DVMAnalytics={mount,windowRows,totals,csv};
})(window);
