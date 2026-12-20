/* Copyright 2026 alexphillips-dev. Licensed under GPL-2.0. */
(function (root) {
    'use strict';
    if (root.DVMDetails) return;
    let panel, visibility, observer;
    const rows = new Map();

    function cancel(cell) {
        const request = cell.request;
        cell.request = null;
        if (request) request.abort();
    }

    function refresh(cell) {
        const {details, status, output, iface, period, stamp} = cell;
        if (!details.isConnected || !visible() || !panel.open || !details.open) {
            cancel(cell);
            return;
        }
        if (cell.request || cell.rendered === stamp) return;
        status.textContent = 'Loading…';
        const request = $.ajax({url:'/plugins/dvm/include/dvm_report.php', timeout:15000,
            dataType:'json', data:{mode:'detail', iface, period}});
        cell.request = request;
        const failed = () => {
            if (cell.request !== request) return;
            status.textContent = output.childNodes.length ? 'Last report retained · refresh failed' : 'Report unavailable · reopen to retry';
        };
        request.done(data => {
            if (cell.request !== request) return;
            const result = data && data.success;
            if (!result || !result.dataAvailable || typeof result.response !== 'string' || !result.response) {
                failed();
                return;
            }
            output.innerHTML = result.response;
            const image = output.querySelector('img');
            if (image) {
                image.onerror = () => {
                    if (output.contains(image)) {
                        cell.rendered = null;
                        status.textContent = 'Image unavailable';
                    }
                };
                image.src += '?v=' + encodeURIComponent(stamp);
            }
            status.textContent = '';
            cell.rendered = stamp;
        }).fail(failed).always(() => {
            if (cell.request === request) cell.request = null;
        });
    }

    function each(callback) {
        rows.forEach(row => row.cells.forEach(callback));
    }
    function visible() { return !document.hidden && !!panel?.getClientRects().length; }
    function sync() { each(refresh); }
    function pause() { each(cancel); }
    function mount(element, onVisibility) {
        if (panel) {
            pause();
            observer.disconnect();
            rows.clear();
            panel.removeEventListener('toggle', sync);
            document.removeEventListener('visibilitychange', visibility);
        }
        panel = element;
        visibility = () => {
            if (!panel.isConnected) {
                observer.disconnect();
                document.removeEventListener('visibilitychange', visibility);
            }
            onVisibility(visible());
            sync();
        };
        let wasVisible = visible();
        observer = new ResizeObserver(() => {
            const active = visible();
            if (active !== wasVisible || !panel.isConnected) {
                wasVisible = active;
                visibility();
            }
        });
        observer.observe(panel);
        document.addEventListener('visibilitychange', visibility);
        panel.addEventListener('toggle', sync);
        panel.querySelector('tbody').replaceChildren();
    }

    function makeRow(iface) {
        const tr = document.createElement('tr');
        const label = tr.insertCell();
        const cells = ['s','5','h','d','m','y'].map((period, index) => {
            const td = tr.insertCell();
            td.innerHTML = '<details><summary>View</summary><small role="status"></small><div></div></details>';
            const details = td.firstChild;
            details.firstChild.setAttribute('aria-label', iface + ' ' + panel.querySelectorAll('th')[index+1].textContent);
            const cell = {iface, period, details, status:details.children[1], output:details.lastChild};
            details.addEventListener('toggle', () => refresh(cell));
            return cell;
        });
        panel.querySelector('tbody').append(tr);
        return {tr, label, cells};
    }

    function update(samples) {
        const seen = new Set();
        document.querySelectorAll('.dvm_lightreport tr').forEach(source => {
            const first = source.cells[0];
            if (!first || source.cells.length !== 11) return;
            const iface = Array.from(first.childNodes).filter(node => node.nodeType === 3)
                .map(node => node.textContent).join('').trim();
            if (!iface || seen.has(iface)) return;
            seen.add(iface);
            const row = rows.get(iface) || makeRow(iface);
            rows.set(iface, row);
            row.label.innerHTML = first.innerHTML;
            row.tr.style.border = source.style.border;
            const stamp = samples[iface]?.collectedAt || Date.now();
            row.cells.forEach(cell => {
                if (cell.stamp !== stamp) cancel(cell);
                cell.stamp = stamp;
                refresh(cell);
            });
        });
        rows.forEach((row, iface) => {
            if (seen.has(iface)) return;
            row.cells.forEach(cancel);
            row.tr.remove();
            rows.delete(iface);
        });
    }

    root.addEventListener('pagehide', pause);
    root.addEventListener('pageshow', sync);
    root.DVMDetails = {mount, update, visible};
})(window);
