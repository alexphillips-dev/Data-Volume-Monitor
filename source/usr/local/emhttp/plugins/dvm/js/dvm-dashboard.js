/* Copyright 2026 alexphillips-dev. Licensed under GPL-2.0. */
(function (root) {
    'use strict';

    function threshold(markup) {
        if (markup.includes('red-text')) return ['fa-circle red-orb', 'Monitored - Limits Exceeded'];
        if (markup.includes('dvm-threshold-error')) return ['fa-exclamation-triangle', 'Threshold status unavailable'];
        if (markup.includes('green-text')) return ['fa-circle green-orb', 'Monitored - Limits Not Exceeded'];
        return ['fa-circle dvm-gray-orb', 'Monitored - No Limits'];
    }

    function rate(bytes) {
        const units = ['B/s', 'KB/s', 'MB/s', 'GB/s', 'TB/s'];
        let index = 0;
        while (bytes >= 1000 && index < units.length - 1) { bytes /= 1000; index++; }
        return bytes.toFixed(index ? 2 : 0) + ' ' + units[index];
    }

    function measure(previous, sample) {
        if (!previous || sample.index !== previous.index || sample.iface !== previous.iface) return null;
        const elapsed = sample.ms - previous.ms;
        if (elapsed <= 0 || elapsed > 5000) return null;
        const rx = BigInt(sample.rx) - BigInt(previous.rx);
        const tx = BigInt(sample.tx) - BigInt(previous.tx);
        if (rx < 0 || tx < 0) return null;
        return {ms: sample.ms, rx: Number(rx) * 1000 / elapsed, tx: Number(tx) * 1000 / elapsed};
    }

    function chart(element, listen) {
        const group = element.querySelector('g');
        const paths = group.querySelectorAll('path');
        const marker = element.querySelector('line');
        const tooltip = element.querySelector('output');
        const message = element.querySelector('.dvm-wait');
        const reduced = root.matchMedia('(prefers-reduced-motion: reduce)');
        const title = element.getAttribute('aria-label');
        let previous, animation, cursor = null;
        let points = [];

        function reset(text) {
            previous = null;
            points = [];
            if (animation) animation.cancel();
            paths.forEach(path => path.removeAttribute('d'));
            marker.setAttribute('visibility', 'hidden');
            tooltip.hidden = true;
            message.textContent = text;
            element.setAttribute('aria-label', title + '. ' + text);
        }

        function describe(point) {
            return '↓ ' + rate(point.rx) + '   ↑ ' + rate(point.tx);
        }

        function inspect(x) {
            cursor = x;
            tooltip.hidden = x === null || !points.length;
            marker.setAttribute('visibility', tooltip.hidden ? 'hidden' : 'visible');
            if (tooltip.hidden) return;
            if (animation) animation.cancel();
            const point = points.reduce((best, p) => Math.abs(p.x - x) < Math.abs(best.x - x) ? p : best);
            marker.setAttribute('x1', point.x);
            marker.setAttribute('x2', point.x);
            const age = Math.round((previous.ms - point.ms) / 1000);
            tooltip.textContent = (age ? age + 's ago' : 'Now') + '  ' + describe(point);
        }

        function draw(sample) {
            const point = measure(previous, sample);
            if (!point) {
                reset('Sampling…');
                previous = sample;
                return;
            }
            const dt = sample.ms - previous.ms;
            previous = sample;
            points.push(point);
            points = points.filter(p => sample.ms - p.ms <= 60000);
            const peak = Math.max(1, ...points.map(p => Math.max(p.rx, p.tx)));
            points.forEach(p => { p.x = 600 - (sample.ms - p.ms) / 100; });
            for (const [i, key] of ['rx', 'tx'].entries()) {
                let line = '';
                let last;
                // Keep peaks at the measured values and smooth only between samples.
                for (const [j, p] of points.entries()) {
                    const y = 94 - 86 * p[key] / peak;
                    const next = points[j + 1];
                    let slope = 0;
                    if (last && next) {
                        const a = (y - last.y) / (p.x - last.x);
                        const b = (p[key] - next[key]) * 86 / peak / (next.x - p.x);
                        if (a * b > 0) slope = 2 * a * b / (a + b);
                    }
                    if (last) {
                        const dx = (p.x - last.x) / 3;
                        line += ' C' + (last.x + dx) + ' ' + (last.y + last.slope * dx) +
                            ' ' + (p.x - dx) + ' ' + (y - slope * dx) + ' ' + p.x + ' ' + y;
                    } else {
                        line = 'M' + p.x + ' ' + y;
                    }
                    last = {x:p.x, y, slope};
                }
                paths[i].setAttribute('d', line + ' L600 100 L' + points[0].x + ' 100 Z');
                paths[i + 2].setAttribute('d', line);
            }
            if (animation) animation.cancel();
            if (!reduced.matches && group.animate && points.length > 1) {
                animation = group.animate([{transform:'translateX(' + dt / 100 + 'px)'}, {transform:'translateX(0)'}],
                    {duration:Math.min(950, dt), easing:'linear'});
            }
            message.textContent = points.length === 1 ? describe(point) : '';
            element.setAttribute('aria-label', title + '. Download ' + rate(point.rx) + ', upload ' + rate(point.tx));
            inspect(cursor);
        }

        listen(element, 'pointermove', event => {
            const box = element.getBoundingClientRect();
            inspect(600 * (event.clientX - box.left) / box.width);
        });
        listen(element, 'pointerleave', () => inspect(null));
        listen(element, 'focus', () => inspect(600));
        listen(element, 'blur', () => inspect(null));
        listen(element, 'keydown', event => {
            if (event.key === 'Escape') inspect(null);
            if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                event.preventDefault();
                inspect(Math.max(points[0]?.x ?? 0, Math.min(600, (cursor ?? 600) + (event.key === 'ArrowLeft' ? -10 : 10))));
            }
        });
        return {draw, reset};
    }

    function mount(tile, interval, period, timers) {
        if (!tile) return;
        if (root.DVMDashboard.dispose) root.DVMDashboard.dispose();
        const find = selector => tile.querySelector(selector);
        const choice = find('select');
        const body = find('.dvm-volumes');
        const values = body.querySelectorAll('.dvm-value');
        const orb = find('.dvmorbicon');
        const summary = find('.dvm-summary');
        const status = find('.dvm-collected');
        const removeListeners = [];
        function listen(target, type, handler) {
            target.addEventListener(type, handler);
            removeListeners.push(() => target.removeEventListener(type, handler));
        }
        const graph = chart(find('.dvm-graph'), listen);
        const historyQuery = {mode:'widget', iface:choice.value};
        const liveQuery = {iface:choice.value};
        let paused = false;
        const visible = () => tile.isConnected && !paused && !document.hidden && choice.getClientRects().length > 0;
        const expanded = () => visible() && body.getClientRects().length > 0;

        function acceptSnapshot(data) {
            const result = data && data.success;
            if (!result || result.iface !== historyQuery.iface) return false;
            // A missing primary measurement should still leave other interfaces selectable.
            const options = result.interfaces;
            if (!Array.isArray(options) || !options.includes(result.iface)) return false;
            if (options.length !== choice.length || options.some((name, i) => choice.options[i].value !== name)) {
                choice.replaceChildren(...options.map(name => new Option(name + ' / ' + period, name)));
                choice.value = historyQuery.iface;
            }
            return result.dataAvailable === true && typeof result.response === 'string' &&
                result.response.split(';').length === values.length;
        }

        function budget(plan) {
            const strip = find('.dvm-budget');
            strip.hidden = !plan;
            if (!plan) return;
            const incomplete = plan.error || plan.stale || plan.missing;
            strip.firstChild.textContent = incomplete ? 'Allowance · incomplete or stale history' :
                'Allowance · ' + plan.percent.toFixed(1) + '% used · ' +
                (plan.remaining / plan.size).toFixed(2) + ' ' + plan.unit + ' left · resets ' + plan.reset;
            strip.lastChild.hidden = !!incomplete;
            strip.lastChild.value = Math.min(100, plan.percent || 0);
        }

        function render({widget}) {
            const result = widget.success;
            const metrics = result.response.split(';');
            budget(result.allowance);
            values.forEach((value, i) => { value.innerHTML = metrics[i]; });
            const current = Array.from(body.querySelectorAll('[data-period]')).find(row =>
                row.firstElementChild.textContent === period);
            if (current) {
                const cells = current.querySelectorAll('.dvm-value');
                summary.innerHTML = '↓ ' + cells[0].innerHTML + '   ↑ ' + cells[1].innerHTML;
            }
            const [classes, title] = threshold(result.response);
            orb.className = 'dvmorbicon fa ' + classes;
            orb.title = title;
            orb.setAttribute('aria-label', title);
        }

        const history = DVMPoll.create({
            key:'getDVMDashboard', timerStore:timers, interval, isActive:visible,
            requests:[{key:'widget', data:historyQuery, validate:acceptSnapshot}],
            render,
            onState(state) {
                if (state.phase === 'stale' && !find('.dvm-budget').hidden) budget({stale:true});
                status.title = DVMPoll.statusText(state);
                status.dataset.state = state.phase;
                status.textContent = state.phase === 'fresh' && state.collectedAt
                    ? 'Updated ' + new Date(state.collectedAt * 1000).toLocaleTimeString()
                    : state.phase === 'stale' ? (state.lastSuccess ? 'Stale' : 'Unavailable') : status.title;
            }
        });
        const live = DVMPoll.create({
            key:'getDVMLive', timerStore:timers, interval:1000, timeout:4000, isActive:expanded,
            requests:[{key:'live', url:'/plugins/dvm/include/dvm_live.php', data:liveQuery,
                validate(data) {
                    const s = data && data.sample;
                    return s && s.iface === liveQuery.iface && Number.isSafeInteger(s.ms) &&
                        [s.rx, s.tx, s.index].every(n => typeof n === 'string' && /^\d{1,20}$/.test(n));
                }}],
            render({live}) { graph.draw(live.sample); },
            onState(state) {
                if (!state.pending && state.phase === 'stale') graph.reset('Live traffic unavailable');
            }
        });

        function sync() {
            if (!tile.isConnected) { dispose(); return; }
            if (visible()) history.start(); else history.stop();
            tile.classList.toggle('dvm-collapsed', !expanded());
            const button = find('.openclose, #dvm_view');
            if (button) button.setAttribute('aria-expanded', String(expanded()));
            if (expanded()) live.start();
            else { live.stop(); graph.reset('Sampling…'); }
        }
        function select() {
            history.stop(true);
            live.stop();
            historyQuery.iface = liveQuery.iface = choice.value;
            values.forEach(value => { value.textContent = '—'; });
            summary.textContent = '';
            budget(null);
            orb.className = 'dvmorbicon fa fa-circle dvm-gray-orb';
            orb.removeAttribute('title');
            orb.removeAttribute('aria-label');
            graph.reset('Sampling…');
            sync();
        }
        function hide() { paused = true; sync(); }
        function show() { paused = false; sync(); }
        // Earlier dashboards prepend the native chevron directly to the first cell.
        function positionControl() {
            const button = find('.openclose, #dvm_view');
            if (!button) return;
            const controls = find('.tile-header-right-controls');
            if (button !== controls.lastElementChild) controls.append(button);
            button.tabIndex = 0;
            button.setAttribute('role', 'button');
            button.setAttribute('aria-label', button.title || 'Show or hide content');
            listen(button, 'keydown', event => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    button.click();
                }
            });
        }
        const positionTimer = root.setTimeout(positionControl, 0);
        const observer = new ResizeObserver(sync);
        observer.observe(body);
        observer.observe(choice);
        function dispose() {
            root.clearTimeout(positionTimer);
            observer.disconnect();
            history.stop();
            live.stop();
            removeListeners.splice(0).forEach(remove => remove());
            graph.reset('Sampling…');
            if (root.DVMDashboard.dispose === dispose) delete root.DVMDashboard.dispose;
        }
        root.DVMDashboard.dispose = dispose;
        listen(choice, 'change', select);
        listen(document, 'visibilitychange', sync);
        listen(root, 'pagehide', hide);
        listen(root, 'pageshow', show);
        sync();
    }

    root.DVMDashboard = {mount, measure, threshold};
})(window);
