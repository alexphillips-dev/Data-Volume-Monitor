/* Copyright 2026 alexphillips-dev. Licensed under GPL-2.0. */
$(function () {
    'use strict';
    const panel = document.getElementById('dvm-health');
    if (!panel) return;
    const check = panel.querySelector('#dvm-check'), status = panel.querySelector('[role=status]');
    const grid = panel.querySelector('.dvm-checks'), preview = panel.querySelector('details');
    const text = preview.querySelector('pre');
    let request;
    check.onclick = () => {
        if (request) return;
        check.disabled = true;
        preview.hidden = true;
        preview.open = false;
        text.textContent = '';
        grid.replaceChildren();
        status.textContent = 'Checking…';
        const failed = () => { status.textContent='Check unavailable. Verify the service and try again.'; };
        request = $.ajax({url:'/plugins/dvm/include/dvm_health.php', dataType:'json', timeout:60000});
        request.done(data => {
            if (!panel.isConnected || data?.schema !== 1 || !data.checks) { failed(); return; }
            for (const [label,value] of Object.entries(data.checks)) {
                const row = document.createElement('div'), state = document.createElement('strong');
                row.textContent=label;
                state.textContent=value;
                if (/failed|stale|missing|mismatch|unexpected|unavailable|invalid|required/i.test(value) || Number(value)>0) {
                    state.className='dvm-attention';
                }
                row.append(state);
                grid.append(row);
            }
            status.textContent='Checked ' + new Date().toLocaleTimeString();
            const engine = /Firefox\//.test(navigator.userAgent) ? 'Firefox' :
                /Chrome\//.test(navigator.userAgent) ? 'Chromium' : /Safari\//.test(navigator.userAgent) ? 'Safari' : 'Other';
            text.textContent=JSON.stringify({schema:1,checks:data.checks,browser:{engine,
                charts:!!document.createElement('canvas').getContext('2d'), resizeObserver:!!window.ResizeObserver}},null,2);
            preview.hidden=false;
        }).fail(failed).always(()=>{ check.disabled=false; request=null; });
    };
    panel.querySelector('#dvm-download').onclick=()=>{
        if (!preview.open || preview.hidden || !text.textContent) return;
        const link=document.createElement('a');
        link.href=URL.createObjectURL(new Blob([text.textContent],{type:'application/json'}));
        link.download='dvm-support.json';
        link.click();
        setTimeout(()=>URL.revokeObjectURL(link.href),30000);
    };
    window.addEventListener('pagehide',()=>request?.abort());
});
