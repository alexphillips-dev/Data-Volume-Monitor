<?php if (!isset($dvm_panel_dir)) return; ?>
<section class="dvm-insights" id="dvm-health">
    <div class="dvm-toolbar">
        <button type="button" id="dvm-check">Check system health</button>
        <span role="status"></span>
    </div>
    <p>Checks collection, settings, the database and backup copies. No workload actions or notifications run. Backup checks may take a moment and use temporary RAM.</p>
    <div class="dvm-checks"></div>
    <details hidden>
        <summary>Review support bundle</summary>
        <p>This local JSON report contains versions, health states and counts. It excludes names, addresses, file paths, raw logs, scripts and traffic history. Review it before sharing. Nothing is uploaded.</p>
        <pre></pre>
        <button type="button" id="dvm-download">Download reviewed JSON</button>
    </details>
</section>
