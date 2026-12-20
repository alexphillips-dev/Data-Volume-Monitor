<?php if (!isset($dvm_panel_dir)) return; ?>
<section id="dvm-analytics" class="dvm-insights">
    <div class="dvm-toolbar">
        <label>Interface <select data-field="iface"><option value="<?=$dvm_config_primary?>"><?=$dvm_config_primary?></option></select></label>
        <label>Period <select data-field="range">
            <option value="hour">Last hour</option><option value="day">Last 24 hours</option>
            <option value="week">Last 7 days</option><option selected value="month">Last 30 days</option>
            <option value="cycle">Billing cycle</option><option value="year">Last 12 months</option>
            <option value="custom">Custom dates</option>
        </select></label>
        <label hidden>From <input type="date" data-field="from"></label>
        <label hidden>Through <input type="date" data-field="until"></label>
        <label>Traffic <select data-field="series"><option value="both">Download and upload</option><option value="rx">Download</option><option value="tx">Upload</option><option value="total">Combined</option></select></label>
        <label><input type="checkbox" data-field="compare"> Compare previous period</label>
        <button type="button" data-field="refresh">Refresh</button>
    </div>
    <p data-field="status" role="status"></p>
    <div class="dvm-panel" data-field="budget" hidden></div>
    <p data-field="notice" role="status"></p>
    <div data-field="content" hidden>
        <div class="dvm-cards" data-field="cards"></div>
        <div class="dvm-panel">
            <div class="dvm-toolbar"><strong data-field="legend"></strong><span data-field="peak"></span></div>
            <canvas tabindex="0" role="img" aria-label="Traffic history. Use left and right arrows to inspect samples."></canvas>
            <div class="dvm-toolbar"><output data-field="point"></output></div>
            <small>Hover or use the arrow keys to inspect a period. Gaps indicate missing records. The latest bucket can be incomplete.</small>
        </div>
        <div class="dvm-panel" data-field="heat" hidden></div>
        <div class="dvm-toolbar">
            <strong>Export displayed history</strong>
            <button type="button" data-field="csv">CSV</button>
            <button type="button" data-field="json">JSON</button>
            <button type="button" data-field="png">Chart PNG</button>
        </div>
        <details><summary>Period breakdown</summary>
            <table class="tablesorter"><thead><tr><th>Period</th><th>Download</th><th>Upload</th><th>Combined</th><th>Previous total</th></tr></thead><tbody></tbody></table>
        </details>
    </div>
</section>
