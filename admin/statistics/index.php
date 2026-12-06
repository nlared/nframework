<?php
require '../common2.php';
$nframework->usecommon = true;
$nframework->metas['title'] = 'Estadísticas de tráfico';

$today = date('Y-m-d');
$weekAgo = date('Y-m-d', strtotime('-6 days'));

$nframework->jss[] = 'https://cdn.jsdelivr.net/npm/chart.js';
?>
<div class="container nf-stats stats-print-area py-6">
    <header class="nf-stats-head">
        <div>
            <div class="nf-eyebrow">Administración</div>
            <h1 class="nf-stats-title">Estadísticas de tráfico</h1>
            <p class="nf-muted m-0" id="status" role="status" aria-live="polite">Cargando…</p>
        </div>
        <button class="button" id="printBtn" type="button"><span class="mif-printer"></span>&nbsp;Imprimir</button>
    </header>

    <div class="nf-stats-print-filters" id="printFilters"></div>

    <section class="nf-card nf-stats-toolbar" aria-label="Filtros">
        <div class="nf-stats-presets" role="group" aria-label="Periodo">
            <button type="button" data-days="1">Hoy</button>
            <button type="button" data-days="7" class="is-on">7 días</button>
            <button type="button" data-days="30">30 días</button>
            <button type="button" data-days="90">90 días</button>
            <button type="button" data-days="custom">Personalizado</button>
        </div>
        <div class="nf-stats-dates" id="customDates" hidden>
            <label>Desde <input type="date" id="dateini" value="<?= $weekAgo ?>" max="<?= $today ?>"></label>
            <label>Hasta <input type="date" id="dateend" value="<?= $today ?>" max="<?= $today ?>"></label>
        </div>
        <div class="nf-stats-selects">
            <label>Método
                <select id="methodFilter">
                    <option value="">Todos</option>
                    <option>GET</option>
                    <option>POST</option>
                    <option>PUT</option>
                    <option>PATCH</option>
                    <option>DELETE</option>
                    <option>HEAD</option>
                    <option>OPTIONS</option>
                </select>
            </label>
            <label>Respuesta
                <select id="statusFilter">
                    <option value="">Todas</option>
                    <option value="2XX">2xx correctas</option>
                    <option value="3XX">3xx redirecciones</option>
                    <option value="4XX">4xx errores del cliente</option>
                    <option value="5XX">5xx errores del servidor</option>
                    <option value="404">404</option>
                    <option value="403">403</option>
                    <option value="500">500</option>
                </select>
            </label>
            <label>Bloqueos
                <select id="blockedFilter">
                    <option value="all">Incluir</option>
                    <option value="exclude">Excluir</option>
                    <option value="only">Solo bloqueados</option>
                </select>
            </label>
        </div>
    </section>

    <section class="nf-stats-kpis" aria-label="Resumen">
        <div class="nf-stats-kpi"><span>Peticiones</span><b id="kRequests">–</b></div>
        <div class="nf-stats-kpi"><span>Sesiones</span><b id="kSessions">–</b></div>
        <div class="nf-stats-kpi"><span>IPs únicas</span><b id="kIps">–</b></div>
        <div class="nf-stats-kpi"><span>Rutas únicas</span><b id="kPaths">–</b></div>
        <div class="nf-stats-kpi"><span>Transferencia</span><b id="kSize">–</b></div>
        <div class="nf-stats-kpi"><span>Latencia promedio</span><b id="kLatency">–</b></div>
        <div class="nf-stats-kpi" data-tone="danger"><span><span class="mif-warning"></span> Errores (4xx/5xx)</span><b id="kErrors">–</b><small id="kErrorsRate"></small></div>
        <div class="nf-stats-kpi" data-tone="warning"><span><span class="mif-block"></span> Bloqueadas</span><b id="kBlocked">–</b><small id="kBlockedRate"></small></div>
    </section>

    <section class="nf-card nf-stats-panel nf-stats-wide">
        <div class="nf-stats-panel-head">
            <h2>Tráfico por día</h2>
            <button type="button" class="button small flat" id="tableToggle" aria-expanded="false"><span class="mif-table"></span>&nbsp;Ver tabla</button>
        </div>
        <div class="nf-stats-canvas"><canvas id="trafficChart" aria-label="Peticiones, sesiones e IPs por día"></canvas></div>
        <div class="nf-stats-table-wrap" id="dailyTable" hidden>
            <table class="nf-stats-table">
                <thead>
                    <tr><th>Día</th><th>Peticiones</th><th>Sesiones</th><th>IPs</th><th>Rutas</th><th>Transferencia</th><th>Latencia prom.</th><th>Errores</th><th>Bloqueadas</th></tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </section>

    <div class="nf-stats-grid">
        <section class="nf-card nf-stats-panel">
            <h2>Errores y bloqueos por día</h2>
            <div class="nf-stats-canvas"><canvas id="securityChart" aria-label="Errores y peticiones bloqueadas por día"></canvas></div>
        </section>
        <section class="nf-card nf-stats-panel">
            <h2>Latencia promedio por día</h2>
            <div class="nf-stats-canvas"><canvas id="latencyChart" aria-label="Latencia promedio por día en milisegundos"></canvas></div>
        </section>
        <section class="nf-card nf-stats-panel">
            <h2>Transferencia por día</h2>
            <div class="nf-stats-canvas"><canvas id="transferChart" aria-label="Megabytes transferidos por día"></canvas></div>
        </section>
        <section class="nf-card nf-stats-panel">
            <h2>Códigos de respuesta</h2>
            <ol class="nf-stats-rank" id="statusList"></ol>
        </section>
        <section class="nf-card nf-stats-panel">
            <h2>Rutas más solicitadas</h2>
            <ol class="nf-stats-rank" id="pathsList"></ol>
        </section>
        <section class="nf-card nf-stats-panel">
            <h2>Agentes de usuario</h2>
            <ol class="nf-stats-rank" id="agentsList"></ol>
        </section>
    </div>
</div>

<style>
    .nf-stats {
        max-width: 1280px;
        /* Series de las gráficas (validadas para daltonismo sobre --nf-surface) y estados. */
        --viz-1: #257de0;
        --viz-2: #f47230;
        --viz-3: #00b894;
        --viz-grid: #eceef2;
        --viz-axis: #c9ced6;
        --st-good: #0aac23;
        --st-info: #6a4ce2;
        --st-warning: #e09a00;
        --st-critical: #dc3c3d;
    }

    .dark-side .nf-stats {
        --viz-1: #338ced;
        --viz-2: #e76624;
        --viz-3: #00a888;
        --viz-grid: #2c3036;
        --viz-axis: #474c55;
        --st-info: #9887ef;
        --st-warning: #fbb315;
    }

    .nf-stats section, .nf-stats header { margin-left: 0; margin-right: 0; }
    .nf-stats-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 1rem; flex-wrap: wrap; margin-bottom: 1rem; }
    .nf-stats-title { font-size: 1.75rem; font-weight: 650; margin: .15rem 0 .25rem; line-height: 1.2; }
    .nf-stats h2 { font-size: 1rem; font-weight: 600; margin: 0 0 .75rem; }

    .nf-stats-toolbar { display: flex; flex-wrap: wrap; align-items: flex-end; gap: .75rem 1.25rem; padding: .85rem 1rem; margin-bottom: 1rem; }
    .nf-stats-presets { display: inline-flex; flex-wrap: wrap; padding: 3px; gap: 2px; border: 1px solid var(--nf-line); border-radius: var(--nf-radius); background: var(--nf-surface-2); }
    .nf-stats-presets button { border: 0; background: transparent; color: var(--nf-muted); padding: .35rem .75rem; border-radius: var(--nf-radius-sm); cursor: pointer; font: inherit; font-size: .9rem; }
    .nf-stats-presets button:hover { color: var(--nf-ink); }
    .nf-stats-presets button.is-on { background: var(--nf-surface); color: var(--nf-ink); font-weight: 600; box-shadow: var(--nf-shadow); }
    .nf-stats-presets button:focus-visible { outline: none; box-shadow: var(--nf-ring); }
    .nf-stats-dates, .nf-stats-selects { display: flex; flex-wrap: wrap; gap: .75rem; }
    .nf-stats-selects { margin-left: auto; }
    .nf-stats-toolbar label { display: flex; flex-direction: column; gap: .2rem; font-size: .75rem; color: var(--nf-muted); }
    .nf-stats-toolbar input, .nf-stats-toolbar select { padding: .35rem .5rem; border: 1px solid var(--nf-line-strong); border-radius: var(--nf-radius-sm);
        background: var(--nf-surface); color: var(--nf-ink); font-size: .9rem; min-width: 9rem; }
    .nf-stats-toolbar input:focus, .nf-stats-toolbar select:focus { outline: none; box-shadow: var(--nf-ring); border-color: var(--nf-accent); }

    .nf-stats-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: .75rem; margin-bottom: 1rem; }
    .nf-stats-kpi { display: flex; flex-direction: column; gap: .2rem; padding: .85rem 1rem; border: 1px solid var(--nf-line); border-radius: var(--nf-radius); background: var(--nf-surface); }
    .nf-stats-kpi > span { font-size: .8rem; color: var(--nf-muted); }
    .nf-stats-kpi b { font-size: 1.5rem; font-weight: 650; line-height: 1.15; }
    .nf-stats-kpi small { font-size: .8rem; color: var(--nf-muted); }
    .nf-stats-kpi[data-tone="danger"] > span .mif-warning { color: var(--st-critical); }
    .nf-stats-kpi[data-tone="warning"] > span .mif-block { color: var(--st-warning); }

    .nf-stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 420px), 1fr)); gap: 1rem; }
    .nf-stats-panel { min-width: 0; }
    .nf-stats-wide { margin-bottom: 1rem; }
    .nf-stats-panel-head { display: flex; justify-content: space-between; align-items: center; gap: 1rem; margin-bottom: .5rem; }
    .nf-stats-panel-head h2 { margin: 0; }
    .nf-stats-canvas { position: relative; height: 260px; }
    .nf-stats-wide .nf-stats-canvas { height: 300px; }

    .nf-stats-table-wrap { overflow-x: auto; margin-top: 1rem; }
    .nf-stats-table { width: 100%; border-collapse: collapse; font-size: .875rem; }
    .nf-stats-table th, .nf-stats-table td { padding: .4rem .6rem; border-bottom: 1px solid var(--nf-line); text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .nf-stats-table th { color: var(--nf-muted); font-weight: 600; }
    .nf-stats-table th:first-child, .nf-stats-table td:first-child { text-align: left; }

    .nf-stats-rank { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: .5rem; max-height: 320px; overflow-y: auto; }
    .nf-stats-rank li { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .15rem .75rem; font-size: .875rem; }
    .nf-stats-rank .lbl { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .nf-stats-rank .num { font-variant-numeric: tabular-nums; color: var(--nf-muted); }
    .nf-stats-rank .num b { color: var(--nf-ink); font-weight: 600; }
    .nf-stats-rank .bar { grid-column: 1 / -1; height: 6px; border-radius: 3px; background: var(--nf-surface-2); overflow: hidden; }
    .nf-stats-rank .bar i { display: block; height: 100%; border-radius: 3px; background: var(--viz-1); }
    .nf-stats-rank .tag { display: inline-block; margin-right: .4rem; padding: 0 .4rem; border-radius: 999px; font-size: .75rem; border: 1px solid var(--nf-line); color: var(--nf-muted); }
    .nf-stats-rank .empty { color: var(--nf-muted); display: block; padding: 1rem 0; text-align: center; }
    .nf-stats-print-filters { display: none; }

    @media (max-width: 640px) {
        .nf-stats-selects { margin-left: 0; }
        .nf-stats-title { font-size: 1.4rem; }
    }

    @media print {
        @page { size: auto; margin: 12mm; }
        html.stats-printing body > *:not(.stats-print-area) { display: none !important; }
        .stats-print-area { position: static !important; width: 100% !important; max-width: none; height: auto !important; overflow: visible !important; margin: 0 !important; }
        .stats-print-area * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .nf-stats-toolbar, #printBtn, #tableToggle { display: none !important; }
        .nf-stats-print-filters { display: block; font-size: 12px; margin-bottom: 10px; }
        .nf-stats-grid { display: block; }
        .nf-stats-panel { margin-bottom: 12px; box-shadow: none; break-inside: avoid; }
        .nf-stats-rank { max-height: none; overflow: visible; }
        .nf-stats-canvas canvas { width: 100% !important; height: 100% !important; }
    }
</style>

<script>
    (() => {
        const POLL_MS = 30000;
        const $ = (id) => document.getElementById(id);
        const root = document.querySelector('.nf-stats');
        const statusEl = $('status');
        const dateIniEl = $('dateini');
        const dateEndEl = $('dateend');
        const methodEl = $('methodFilter');
        const statusFilterEl = $('statusFilter');
        const blockedEl = $('blockedFilter');
        const charts = {};
        let timer = null;
        let lastPayload = null;
        let controller = null;

        const nf = new Intl.NumberFormat('es-MX');
        const n = (v) => {
            const x = Number(v);
            return Number.isFinite(x) ? x : 0;
        };
        const pct = (a, b) => (b > 0 ? (a / b) * 100 : 0);
        const fmtPct = (v) => `${v.toFixed(v > 0 && v < 1 ? 2 : 1)} %`;

        function fmtBytes(bytes) {
            const units = ['B', 'KB', 'MB', 'GB', 'TB'];
            let i = 0;
            while (bytes >= 1024 && i < units.length - 1) {
                bytes /= 1024;
                i++;
            }
            return `${bytes.toLocaleString('es-MX', {maximumFractionDigits: i ? 1 : 0})} ${units[i]}`;
        }

        function fmtMs(ms) {
            return ms >= 1000 ? `${(ms / 1000).toLocaleString('es-MX', {maximumFractionDigits: 2})} s` : `${Math.round(ms)} ms`;
        }

        function isoDay(d) {
            return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
        }

        const todayIso = () => isoDay(new Date());
        const rangeIncludesToday = () => !!dateEndEl.value && dateEndEl.value >= todayIso();

        function dayLabel(iso, long) {
            return new Intl.DateTimeFormat('es-MX', long ? {dateStyle: 'medium'} : {day: 'numeric', month: 'short'})
                .format(new Date(`${iso}T00:00:00`));
        }

        // Colores desde las variables CSS: cambian con el tema claro/oscuro.
        function theme() {
            const cs = getComputedStyle(root);
            const v = (name) => cs.getPropertyValue(name).trim();
            return {
                s1: v('--viz-1'), s2: v('--viz-2'), s3: v('--viz-3'),
                grid: v('--viz-grid'), axis: v('--viz-axis'),
                ink: v('--nf-ink'), muted: v('--nf-muted'), surface: v('--nf-surface'),
                good: v('--st-good'), info: v('--st-info'), warning: v('--st-warning'), critical: v('--st-critical'),
            };
        }

        function baseOptions(t, yFormat) {
            return {
                maintainAspectRatio: false,
                animation: {duration: 250},
                interaction: {mode: 'index', intersect: false},
                plugins: {
                    legend: {position: 'top', align: 'start', labels: {color: t.muted, boxWidth: 10, boxHeight: 10, usePointStyle: true, pointStyle: 'rectRounded'}},
                    tooltip: {
                        backgroundColor: t.surface, titleColor: t.ink, bodyColor: t.ink, borderColor: t.axis, borderWidth: 1,
                        padding: 10, usePointStyle: true, boxPadding: 4,
                        callbacks: {
                            title: (items) => items.length ? dayLabel(items[0].label, true) : '',
                            label: (ctx) => ` ${ctx.dataset.label}: ${yFormat(ctx.parsed.y)}`,
                        },
                    },
                },
                scales: {
                    x: {
                        grid: {display: false}, border: {color: t.axis},
                        ticks: {color: t.muted, maxRotation: 0, autoSkipPadding: 16, callback(value) {
                            return dayLabel(this.getLabelForValue(value));
                        }},
                    },
                    y: {
                        beginAtZero: true, grid: {color: t.grid}, border: {display: false},
                        ticks: {color: t.muted, maxTicksLimit: 6, callback: (value) => yFormat(value)},
                    },
                },
            };
        }

        function line(label, data, color) {
            return {label, data, borderColor: color, backgroundColor: color, borderWidth: 2, pointRadius: data.length === 1 ? 4 : 0, pointHoverRadius: 4, tension: 0.25};
        }

        function draw(name, config) {
            if (charts[name]) {
                charts[name].data = config.data;
                charts[name].options = config.options;
                charts[name].update();
                return;
            }
            charts[name] = new Chart($(name).getContext('2d'), config);
        }

        function rank(listId, entries, total, labelFn, colorFn) {
            const ol = $(listId);
            if (!entries.length) {
                const li = document.createElement('li');
                li.innerHTML = '<span class="empty">Sin datos en el periodo</span>';
                ol.replaceChildren(li);
                return;
            }
            const max = Math.max(...entries.map((e) => e.count), 1);
            ol.replaceChildren(...entries.map((e) => {
                const li = document.createElement('li');
                const lbl = document.createElement('span');
                lbl.className = 'lbl';
                labelFn(lbl, e);
                const num = document.createElement('span');
                num.className = 'num';
                const b = document.createElement('b');
                b.textContent = nf.format(e.count);
                num.append(b, ` · ${fmtPct(pct(e.count, total))}`);
                const bar = document.createElement('span');
                bar.className = 'bar';
                const fill = document.createElement('i');
                fill.style.width = `${Math.max(1, (e.count / max) * 100)}%`;
                if (colorFn) fill.style.background = colorFn(e);
                bar.append(fill);
                li.append(lbl, num, bar);
                return li;
            }));
        }

        function render(payload) {
            const t = theme();
            const raw = payload.stats || {};
            const days = Object.keys(raw).sort().map((iso) => {
                const d = raw[iso] || {};
                return {
                    iso,
                    requests: n(d.request_count), sessions: n(d.sessions), ips: n(d.ips), paths: n(d.paths),
                    bytes: n(d.size_bytes), latency: n(d.avg_response_time_ms),
                    errors: n(d.error_count), blocked: n(d.blocked_count),
                };
            });
            const total = n(payload.total_requests);

            $('kRequests').textContent = nf.format(total);
            $('kSessions').textContent = nf.format(n(payload.total_sessions));
            $('kIps').textContent = nf.format(n(payload.total_ips));
            $('kPaths').textContent = nf.format(n(payload.total_paths));
            $('kSize').textContent = fmtBytes(n(payload.total_size_bytes));
            $('kLatency').textContent = fmtMs(n(payload.avg_response_time_ms));
            $('kErrors').textContent = nf.format(n(payload.total_errors));
            $('kErrorsRate').textContent = `${fmtPct(n(payload.error_rate) * 100)} de las peticiones`;
            $('kBlocked').textContent = nf.format(n(payload.total_blocked));
            $('kBlockedRate').textContent = `${fmtPct(n(payload.blocked_rate) * 100)} de las peticiones`;

            const labels = days.map((d) => d.iso);
            const count = (v) => nf.format(Math.round(v));

            draw('trafficChart', {
                type: 'line',
                data: {labels, datasets: [
                    line('Peticiones', days.map((d) => d.requests), t.s1),
                    line('Sesiones', days.map((d) => d.sessions), t.s2),
                    line('IPs únicas', days.map((d) => d.ips), t.s3),
                ]},
                options: baseOptions(t, count),
            });
            draw('securityChart', {
                type: 'line',
                data: {labels, datasets: [
                    line('Errores (4xx/5xx)', days.map((d) => d.errors), t.s1),
                    line('Bloqueadas', days.map((d) => d.blocked), t.s2),
                ]},
                options: baseOptions(t, count),
            });
            const latencyOpts = baseOptions(t, fmtMs);
            latencyOpts.plugins.legend.display = false;
            draw('latencyChart', {
                type: 'line',
                data: {labels, datasets: [line('Latencia promedio', days.map((d) => d.latency), t.s1)]},
                options: latencyOpts,
            });
            const transferOpts = baseOptions(t, fmtBytes);
            transferOpts.plugins.legend.display = false;
            draw('transferChart', {
                type: 'bar',
                data: {labels, datasets: [{
                    label: 'Transferencia', data: days.map((d) => d.bytes), backgroundColor: t.s1,
                    borderRadius: {topLeft: 4, topRight: 4}, borderSkipped: 'bottom', maxBarThickness: 28,
                    borderColor: t.surface, borderWidth: {left: 1, right: 1},
                }]},
                options: transferOpts,
            });

            // Tabla diaria (también es la alternativa accesible a las gráficas).
            $('dailyTable').querySelector('tbody').replaceChildren(...days.slice().reverse().map((d) => {
                const tr = document.createElement('tr');
                [dayLabel(d.iso, true), nf.format(d.requests), nf.format(d.sessions), nf.format(d.ips), nf.format(d.paths),
                    fmtBytes(d.bytes), fmtMs(d.latency), nf.format(d.errors), nf.format(d.blocked)].forEach((v) => {
                    const td = document.createElement('td');
                    td.textContent = v;
                    tr.append(td);
                });
                return tr;
            }));

            const families = {2: ['correcta', t.good], 3: ['redirección', t.info], 4: ['error del cliente', t.warning], 5: ['error del servidor', t.critical]};
            const statusEntries = Object.entries(payload.status_codes || {})
                .map(([code, c]) => ({code: String(code), count: n(c)}))
                .sort((a, b) => b.count - a.count);
            rank('statusList', statusEntries, total, (el, e) => {
                const fam = families[e.code[0]];
                const tag = document.createElement('span');
                tag.className = 'tag';
                tag.textContent = fam ? fam[0] : 'sin código';
                const code = document.createElement('b');
                code.textContent = e.code === '0' ? '—' : e.code;
                el.append(code, ' ', tag);
            }, (e) => (families[e.code[0]] || [null, t.axis])[1]);

            rank('pathsList', (payload.top_paths || []).map((p) => ({label: String(p.path || ''), count: n(p.count)})).filter((p) => p.label),
                total, (el, e) => {
                    el.textContent = e.label;
                    el.title = e.label;
                });
            rank('agentsList', Object.entries(payload.agents || {}).map(([label, c]) => ({label, count: n(c)})).sort((a, b) => b.count - a.count).slice(0, 15),
                total, (el, e) => {
                    el.textContent = e.label;
                    el.title = e.label;
                });
        }

        async function load() {
            const dateini = dateIniEl.value;
            const dateend = dateEndEl.value;
            if (!dateini || !dateend || dateini > dateend) {
                statusEl.textContent = 'Elija un periodo válido: la fecha inicial no puede ser posterior a la final.';
                return;
            }
            if (controller) controller.abort();
            controller = new AbortController();
            statusEl.textContent = 'Actualizando…';
            const params = new URLSearchParams({dateini, dateend, method: methodEl.value, status: statusFilterEl.value, blocked: blockedEl.value});
            try {
                const response = await fetch(`data.php?${params}`, {
                    cache: 'no-store', signal: controller.signal,
                    headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.error || `HTTP ${response.status}`);
                lastPayload = payload;
                render(payload);
                const when = new Intl.DateTimeFormat('es-MX', {timeStyle: 'short'}).format(new Date());
                statusEl.textContent = `${dayLabel(dateini, true)} – ${dayLabel(dateend, true)} · actualizado ${when}` + (rangeIncludesToday() ? ' · en vivo' : '');
            } catch (error) {
                if (error.name !== 'AbortError') statusEl.textContent = `No se pudieron cargar los datos: ${error.message}`;
            }
        }

        // Refresca solo si el periodo incluye hoy y la pestaña está visible.
        function schedule() {
            clearInterval(timer);
            timer = null;
            if (rangeIncludesToday() && !document.hidden) timer = setInterval(load, POLL_MS);
        }

        function reload() {
            load();
            schedule();
        }

        document.querySelectorAll('.nf-stats-presets button').forEach((btn) => btn.addEventListener('click', () => {
            document.querySelectorAll('.nf-stats-presets button').forEach((b) => b.classList.toggle('is-on', b === btn));
            const custom = btn.dataset.days === 'custom';
            $('customDates').hidden = !custom;
            if (!custom) {
                const end = new Date();
                const start = new Date();
                start.setDate(end.getDate() - (Number(btn.dataset.days) - 1));
                dateIniEl.value = isoDay(start);
                dateEndEl.value = isoDay(end);
                reload();
            }
        }));
        [dateIniEl, dateEndEl, methodEl, statusFilterEl, blockedEl].forEach((el) => el.addEventListener('change', reload));

        $('tableToggle').addEventListener('click', (e) => {
            const table = $('dailyTable');
            table.hidden = !table.hidden;
            e.currentTarget.setAttribute('aria-expanded', String(!table.hidden));
            e.currentTarget.lastChild.textContent = table.hidden ? ' Ver tabla' : ' Ocultar tabla';
        });

        document.addEventListener('visibilitychange', () => {
            if (!document.hidden && rangeIncludesToday()) load();
            schedule();
        });

        // Cambio de tema (ThemeSwitcher pone .dark-side en <html> o <body>): se vuelven a pintar las gráficas.
        new MutationObserver(() => lastPayload && render(lastPayload))
            .observe(document.documentElement, {attributes: true, attributeFilter: ['class'], subtree: false});
        new MutationObserver(() => lastPayload && render(lastPayload))
            .observe(document.body, {attributes: true, attributeFilter: ['class']});

        $('printBtn').addEventListener('click', () => {
            clearInterval(timer);
            timer = null;
            const sel = (el) => el.options[el.selectedIndex]?.text || '';
            $('printFilters').textContent = `Periodo: ${dayLabel(dateIniEl.value, true)} – ${dayLabel(dateEndEl.value, true)} · Método: ${sel(methodEl)}`
                + ` · Respuesta: ${sel(statusFilterEl)} · Bloqueos: ${sel(blockedEl)}`
                + ` · Generado: ${new Intl.DateTimeFormat('es-MX', {dateStyle: 'medium', timeStyle: 'short'}).format(new Date())}`;
            window.print();
        });

        // Al imprimir se mueve el reporte directo a <body> para que ningún contenedor de la plantilla
        // (altura fija u overflow oculto) lo recorte a una sola hoja.
        const printArea = document.querySelector('.stats-print-area');
        const placeholder = document.createComment('stats-print-area');
        window.addEventListener('beforeprint', () => {
            if (!placeholder.parentNode) {
                printArea.parentNode.insertBefore(placeholder, printArea);
                document.body.appendChild(printArea);
            }
            document.documentElement.classList.add('stats-printing');
            Object.values(charts).forEach((c) => c.resize());
        });
        window.addEventListener('afterprint', () => {
            document.documentElement.classList.remove('stats-printing');
            if (placeholder.parentNode) placeholder.parentNode.replaceChild(printArea, placeholder);
            Object.values(charts).forEach((c) => c.resize());
            schedule();
        });

        reload();
    })();
</script>
