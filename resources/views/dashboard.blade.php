<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Efficient Queues</title>
    <style>
        :root { color-scheme: dark; --bg:#090d16; --panel:#111827; --line:#253047; --muted:#94a3b8; --text:#f8fafc; --green:#34d399; --yellow:#fbbf24; --red:#fb7185; --blue:#60a5fa; }
        * { box-sizing:border-box; }
        body { margin:0; background:radial-gradient(circle at top left,#18233b 0,#090d16 40%); color:var(--text); font:14px/1.45 ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif; min-height:100vh; }
        header, main { width:min(1500px,calc(100% - 32px)); margin:0 auto; }
        header { padding:34px 0 20px; display:flex; align-items:end; justify-content:space-between; gap:20px; }
        h1 { margin:0; font-size:28px; letter-spacing:-.04em; }
        h2 { margin:0 0 14px; font-size:15px; letter-spacing:.02em; }
        .subtitle,.muted { color:var(--muted); }
        .live { display:flex; align-items:center; gap:8px; color:var(--muted); }
        .dot { width:8px; height:8px; border-radius:50%; background:var(--yellow); box-shadow:0 0 14px currentColor; }
        .dot.connected { background:var(--green); }
        .grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:12px; }
        .card,.panel { border:1px solid var(--line); background:rgba(17,24,39,.88); box-shadow:0 20px 60px rgba(0,0,0,.2); border-radius:12px; }
        .card { padding:18px; }
        .metric { font-size:28px; font-weight:700; letter-spacing:-.04em; margin-top:5px; }
        .panel { margin-top:12px; padding:18px; overflow:hidden; }
        .panel-head { display:flex; align-items:center; justify-content:space-between; gap:12px; }
        table { border-collapse:collapse; width:100%; margin-top:4px; }
        th { color:var(--muted); font-size:11px; font-weight:600; letter-spacing:.08em; text-align:left; text-transform:uppercase; }
        th,td { border-bottom:1px solid rgba(37,48,71,.72); padding:11px 8px; white-space:nowrap; }
        td:first-child,th:first-child { padding-left:0; }
        td:last-child,th:last-child { padding-right:0; }
        tr:last-child td { border-bottom:0; }
        .scroll { overflow-x:auto; }
        .badge { border:1px solid var(--line); border-radius:999px; display:inline-flex; font-size:11px; font-weight:700; padding:3px 8px; text-transform:uppercase; }
        .badge.running,.badge.processed,.badge.completed { border-color:rgba(52,211,153,.35); color:var(--green); }
        .badge.failed,.badge.crashed,.badge.timed_out,.badge.connection_lost { border-color:rgba(251,113,133,.35); color:var(--red); }
        .badge.released,.badge.exception,.badge.booting { border-color:rgba(251,191,36,.35); color:var(--yellow); }
        .badge.idle,.badge.stopping,.badge.exited { color:var(--muted); }
        .mono { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:12px; }
        .empty { color:var(--muted); padding:24px 0; text-align:center; }
        .error { display:none; border:1px solid rgba(251,113,133,.4); background:rgba(127,29,29,.25); color:#fecdd3; padding:12px 16px; border-radius:10px; margin-bottom:12px; }
        .spark { width:100%; height:100px; display:block; margin-top:12px; }
        @media (max-width:900px) { .grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
        @media (max-width:520px) { .grid { grid-template-columns:1fr; } header { align-items:start; flex-direction:column; } }
    </style>
</head>
<body>
<header>
    <div><h1>Efficient Queues</h1><div class="subtitle">Copy-on-write Laravel queue workers</div></div>
    <div class="live"><span id="live-dot" class="dot"></span><span id="live-label">Connecting</span></div>
</header>
<main>
    <div id="error" class="error"></div>
    <section class="grid">
        <article class="card"><div class="muted">Active masters</div><div class="metric" id="masters-count">—</div></article>
        <article class="card"><div class="muted">Active worker slots</div><div class="metric" id="workers-count">—</div></article>
        <article class="card"><div class="muted">Running jobs</div><div class="metric" id="running-count">—</div></article>
        <article class="card"><div class="muted">Aggregate PSS</div><div class="metric" id="pss-total">—</div></article>
    </section>

    <section class="panel">
        <div class="panel-head"><h2>Memory</h2><span class="muted" id="memory-mode">Waiting for samples</span></div>
        <svg id="memory-chart" class="spark" viewBox="0 0 1000 100" preserveAspectRatio="none" aria-label="Recent process-group PSS samples"></svg>
    </section>

    <section class="panel"><div class="panel-head"><h2>Masters</h2></div><div class="scroll"><table><thead><tr><th>Host</th><th>PID</th><th>Connection</th><th>Slots</th><th>Status</th><th>PSS</th><th>Heartbeat</th></tr></thead><tbody id="masters"></tbody></table></div></section>
    <section class="panel"><div class="panel-head"><h2>Worker slots</h2></div><div class="scroll"><table><thead><tr><th>Pool</th><th>Slot</th><th>PID</th><th>State</th><th>Generation</th><th>Current run</th><th>Heartbeat</th></tr></thead><tbody id="workers"></tbody></table></div></section>
    <section class="panel"><div class="panel-head"><h2>Recent jobs</h2><span class="muted">Payloads and stack traces are never stored by default</span></div><div class="scroll"><table><thead><tr><th>Job</th><th>Pool</th><th>Queue</th><th>Attempt</th><th>Status</th><th>Duration</th><th>Started</th><th>Error</th></tr></thead><tbody id="jobs"></tbody></table></div></section>
    <section class="panel"><div class="panel-head"><h2>Queue depth</h2><span class="muted">SQS values are approximate</span></div><div class="scroll"><table><thead><tr><th>Pool</th><th>Connection</th><th>Queue</th><th>Depth</th><th>Precision</th><th>Sampled</th></tr></thead><tbody id="depths"></tbody></table></div></section>
</main>
<script>
(function () {
    'use strict';
    var apiUrl = {!! json_encode($apiUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};
    var pollMilliseconds = {{ (int) $pollMilliseconds }};
    var escapeHtml = function (value) { var node = document.createElement('div'); node.textContent = value == null ? '' : String(value); return node.innerHTML; };
    var escapeAttribute = function (value) { return escapeHtml(value).replace(/"/g,'&quot;').replace(/'/g,'&#39;'); };
    var badge = function (value) { var safe = escapeHtml(value || 'unknown'); return '<span class="badge ' + safe.toLowerCase().replace(/[^a-z_]/g, '') + '">' + safe + '</span>'; };
    var relative = function (value) { if (!value) return '—'; var seconds = Math.max(0,Math.floor((Date.now()-new Date(value.replace(' ','T')+'Z').getTime())/1000)); return seconds < 60 ? seconds+'s ago' : Math.floor(seconds/60)+'m ago'; };
    var memory = function (kb) { if (kb == null) return '—'; return kb >= 1048576 ? (kb/1048576).toFixed(2)+' GiB' : (kb/1024).toFixed(1)+' MiB'; };
    var emptyRow = function (columns, text) { return '<tr><td colspan="'+columns+'" class="empty">'+escapeHtml(text)+'</td></tr>'; };
    var rows = function (id, values, columns, renderer, emptyText) { document.getElementById(id).innerHTML = values.length ? values.map(renderer).join('') : emptyRow(columns,emptyText); };

    function chart(samples) {
        var svg = document.getElementById('memory-chart');
        var values = samples.map(function (sample) { return Number(sample.pss_kb || 0); });
        if (values.length < 2) { svg.innerHTML = ''; return; }
        var maximum = Math.max.apply(Math, values) || 1;
        var points = values.map(function (value,index) { return ((index/(values.length-1))*1000).toFixed(2)+','+(96-(value/maximum)*88).toFixed(2); }).join(' ');
        svg.innerHTML = '<defs><linearGradient id="area" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#60a5fa" stop-opacity=".45"/><stop offset="1" stop-color="#60a5fa" stop-opacity="0"/></linearGradient></defs><polygon points="0,100 '+points+' 1000,100" fill="url(#area)"/><polyline points="'+points+'" fill="none" stroke="#60a5fa" stroke-width="2" vector-effect="non-scaling-stroke"/>';
    }

    function render(data) {
        var summary = data.summary || {};
        var samples = data.memory_samples || [];
        var latest = samples.length ? samples[samples.length-1] : null;
        document.getElementById('masters-count').textContent = summary.masters || 0;
        document.getElementById('workers-count').textContent = summary.workers || 0;
        document.getElementById('running-count').textContent = summary.running_jobs || 0;
        document.getElementById('pss-total').textContent = summary.pss_kb ? memory(summary.pss_kb) : '—';
        document.getElementById('memory-mode').textContent = latest ? (Number(latest.precise) ? 'Precise Linux PSS/USS' : 'Approximate RSS only') : 'Waiting for samples';
        chart(samples);
        rows('masters',data.masters||[],7,function (item) { return '<tr><td>'+escapeHtml(item.host)+'</td><td class="mono">'+escapeHtml(item.pid)+'</td><td>'+escapeHtml(item.connection_name||'default')+'</td><td>'+escapeHtml(item.worker_count)+'</td><td>'+badge(item.status)+'</td><td>'+memory(item.last_pss_kb)+'</td><td>'+relative(item.heartbeat_at)+'</td></tr>'; },'No masters have reported yet.');
        rows('workers',data.workers||[],7,function (item) { return '<tr><td>'+escapeHtml(item.pool_name||'—')+'</td><td>'+escapeHtml(item.slot)+'</td><td class="mono">'+escapeHtml(item.pid)+'</td><td>'+badge(item.state)+'</td><td>'+escapeHtml(item.generation)+'</td><td class="mono">'+escapeHtml(item.current_run_id||'—')+'</td><td>'+relative(item.heartbeat_at)+'</td></tr>'; },'No worker slots have reported yet.');
        rows('jobs',data.recent_jobs||[],8,function (item) { return '<tr><td>'+escapeHtml(item.job_name)+'</td><td>'+escapeHtml(item.pool_name||'—')+'</td><td>'+escapeHtml(item.queue||'default')+'</td><td>'+escapeHtml(item.attempt)+'</td><td>'+badge(item.status)+'</td><td>'+escapeHtml(item.duration_ms==null?'—':item.duration_ms+' ms')+'</td><td>'+relative(item.started_at)+'</td><td title="'+escapeAttribute(item.exception_message||'')+'">'+escapeHtml(item.exception_class||'—')+'</td></tr>'; },'No jobs have been observed yet.');
        rows('depths',data.queue_depths||[],6,function (item) { return '<tr><td>'+escapeHtml(item.pool_name||'—')+'</td><td>'+escapeHtml(item.connection_name||'default')+'</td><td>'+escapeHtml(item.queue||'default')+'</td><td>'+escapeHtml(item.depth)+'</td><td>'+(Number(item.approximate)?'Approximate':'Reported')+'</td><td>'+relative(item.sampled_at)+'</td></tr>'; },'No queue depth samples are available.');
    }

    function poll() {
        fetch(apiUrl,{credentials:'same-origin',headers:{Accept:'application/json'}}).then(function (response) { if (!response.ok) throw new Error('Dashboard API returned HTTP '+response.status+'.'); return response.json(); }).then(function (data) {
            render(data); document.getElementById('error').style.display='none'; document.getElementById('live-dot').classList.add('connected'); document.getElementById('live-label').textContent='Live · '+new Date().toLocaleTimeString();
        }).catch(function (error) {
            var box=document.getElementById('error'); box.textContent=error.message; box.style.display='block'; document.getElementById('live-dot').classList.remove('connected'); document.getElementById('live-label').textContent='Disconnected';
        }).then(function () { window.setTimeout(poll,pollMilliseconds); });
    }
    poll();
}());
</script>
</body>
</html>
