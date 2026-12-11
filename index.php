<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>Power profiler</title>
  <style>
    :root {
      color-scheme: dark;
      --bg: #121611;
      --panel: #1b221a;
      --ink: #e8f2e6;
      --muted: #9aab9c;
      --line: #314033;
      --source: #e2b657;
      --load: #f0ddb2;
      --current: #73d39a;
      --power: #79b8ff;
      --energy: #d7a1ff;
      --ch1: #5fd0c8;
      --ch2: #e39a55;
      --ch3: #ef746b;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      background: var(--bg);
      color: var(--ink);
      font: 15px/1.45 "Segoe UI", Helvetica, sans-serif;
    }
    body::before {
      content: "";
      position: fixed;
      inset: 0;
      pointer-events: none;
      background-image: linear-gradient(rgba(255,255,255,0.025) 1px, transparent 1px),
        linear-gradient(90deg, rgba(255,255,255,0.025) 1px, transparent 1px);
      background-size: 24px 24px;
      mask-image: linear-gradient(#000, transparent 80%);
    }
    .wrap { max-width: 1180px; margin: 0 auto; padding: 24px 16px 48px; position: relative; }
    header { display: flex; justify-content: space-between; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
    .eyebrow { margin: 0; letter-spacing: 0.14em; text-transform: uppercase; color: var(--current); font-size: 12px; }
    h1 { margin: 4px 0; font-size: 32px; font-weight: 650; letter-spacing: -0.03em; }
    .lede { margin: 0; max-width: 62ch; color: var(--muted); }
    .pill { margin: 0; padding: 6px 12px; border-radius: 999px; font-weight: 650; }
    .pill[data-state="live"] { background: var(--current); color: #102216; }
    .pill[data-state="stale"] { background: var(--source); color: #2c220c; }
    .pill[data-state="idle"] { background: #2a3329; color: #d5e0d4; }
    form { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; margin: 22px 0 10px; }
    label { display: grid; gap: 4px; color: var(--muted); font-size: 12px; }
    input, select, button, a.btn {
      background: #10150f;
      color: var(--ink);
      border: 1px solid var(--line);
      border-radius: 8px;
      padding: 8px 10px;
      font: inherit;
      text-decoration: none;
    }
    a.btn { display: inline-flex; align-items: center; }
    button.primary { background: #245c3a; border-color: #34784d; cursor: pointer; }
    button.danger { background: #5a2420; border-color: #8a3a34; cursor: pointer; }
    .reset-box {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      align-items: end;
      margin: 0 0 12px;
      padding: 12px;
      border: 1px solid #8a3a34;
      border-radius: 10px;
      background: #241614;
    }
    .reset-box p { margin: 0; flex: 1 1 240px; }
    a.btn, button { cursor: pointer; }
    .check { display: flex; align-items: center; gap: 6px; padding-bottom: 8px; }
    .check input { accent-color: var(--current); }
    button:focus-visible, a:focus-visible, select:focus-visible, input:focus-visible {
      outline: 2px solid var(--current);
      outline-offset: 2px;
    }
    .error { background: #3a201d; color: #ffd0cb; padding: 10px 12px; border-radius: 8px; }
    .status { color: var(--muted); min-height: 1.4em; margin: 8px 0 14px; }
    .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; }
    .stat { background: var(--panel); border: 1px solid var(--line); border-radius: 12px; padding: 12px 14px; }
    .stat p { margin: 0; }
    .k { color: var(--muted); font-size: 12px; text-transform: uppercase; letter-spacing: 0.06em; }
    .v { font: 26px/1.2 "Cascadia Mono", Consolas, monospace; margin: 6px 0 4px; }
    .s { color: var(--muted); font-size: 12px; }
    .panel { margin-top: 14px; background: var(--panel); border: 1px solid var(--line); border-radius: 14px; padding: 12px 12px 8px; }
    .panel-head { display: flex; justify-content: space-between; gap: 10px; align-items: center; flex-wrap: wrap; }
    h2 { margin: 0; font-size: 16px; }
    .chips { display: flex; flex-wrap: wrap; gap: 6px; }
    .chip { display: inline-flex; align-items: center; gap: 6px; background: transparent; opacity: 0.45; }
    .chip.on { opacity: 1; }
    .swatch { width: 10px; height: 10px; border-radius: 50%; display: inline-block; }
    .hint { color: var(--muted); font-size: 12px; margin: 4px 2px 0; }
    .plot { position: relative; height: 340px; margin-top: 8px; }
    canvas { width: 100%; height: 100%; display: block; touch-action: none; cursor: crosshair; }
    .tip {
      position: absolute;
      z-index: 2;
      pointer-events: none;
      background: #10150f;
      border: 1px solid var(--line);
      padding: 8px 10px;
      white-space: pre;
      font: 12px/1.45 "Cascadia Mono", Consolas, monospace;
      box-shadow: 0 10px 24px rgba(0,0,0,0.35);
    }
    .table-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; font: 13px/1.35 "Cascadia Mono", Consolas, monospace; min-width: 920px; }
    th, td { text-align: right; padding: 7px 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
    th:first-child, td:first-child, th:nth-child(2), td:nth-child(2) { text-align: left; }
    th { color: var(--muted); font-weight: 600; position: sticky; top: 0; background: var(--panel); }
    tr.range-1 td:first-child { box-shadow: inset 3px 0 0 var(--ch1); }
    tr.range-2 td:first-child { box-shadow: inset 3px 0 0 var(--ch2); }
    tr.range-3 td:first-child { box-shadow: inset 3px 0 0 var(--ch3); }
    footer { margin-top: 18px; color: var(--muted); font-size: 13px; }
    [hidden] { display: none !important; }
    @media (max-width: 700px) {
      h1 { font-size: 26px; }
      .plot { height: 250px; }
      .v { font-size: 22px; }
    }
  </style>
</head>
<body>
  <div class="wrap">
    <header>
      <div>
        <p class="eyebrow">ESP32 · INA3221</p>
        <h1>Power profiler</h1>
        <p class="lede">Source voltage, load voltage, current, power, and the three shunt ranges. Samples are appended to a CSV file on this server.</p>
      </div>
      <p id="pill" class="pill" data-state="idle">No samples</p>
    </header>

    <form id="filters">
      <label>Device
        <select id="device" name="device"><option value="">All devices</option></select>
      </label>
      <label>Window
        <select id="preset">
          <option value="15m">Last 15 min</option>
          <option value="1h" selected>Last hour</option>
          <option value="6h">Last 6 hours</option>
          <option value="24h">Last 24 hours</option>
          <option value="7d">Last 7 days</option>
          <option value="custom">Custom</option>
        </select>
      </label>
      <label>From
        <input id="from" type="datetime-local">
      </label>
      <label>To
        <input id="to" type="datetime-local">
      </label>
      <button class="primary" type="submit">Apply</button>
      <label class="check"><input id="live" type="checkbox" checked> Live</label>
      <a class="btn" id="csv" href="export.php?format=csv">CSV for this view</a>
      <a class="btn" id="xlsx" href="export.php?format=xlsx">Excel for this view</a>
      <a class="btn" id="full" href="export.php?format=csv">Entire log CSV</a>
      <button class="danger" id="resetOpen" type="button">Reset all data</button>
    </form>

    <div id="resetBox" class="reset-box" hidden>
      <p>Delete every stored sample on the server? Charts, the table, and the CSV log are cleared. This cannot be undone.</p>
      <label>API key
        <input id="resetKey" type="password" autocomplete="off" spellcheck="false">
      </label>
      <button id="resetCancel" type="button">Cancel</button>
      <button id="resetConfirm" class="danger" type="button">Delete log</button>
    </div>

    <p id="error" class="error" hidden></p>
    <p id="status" class="status" aria-live="polite"></p>

    <section class="stats" aria-label="Latest reading">
      <article class="stat"><p class="k">Source</p><p class="v" id="sourceV">—</p><p class="s" id="sourceS">waiting</p></article>
      <article class="stat"><p class="k">Load</p><p class="v" id="loadV">—</p><p class="s" id="loadS">waiting</p></article>
      <article class="stat"><p class="k">Current</p><p class="v" id="currentV">—</p><p class="s" id="currentS">waiting</p></article>
      <article class="stat"><p class="k">Power</p><p class="v" id="powerV">—</p><p class="s" id="powerS">waiting</p></article>
      <article class="stat"><p class="k">Energy</p><p class="v" id="energyV">—</p><p class="s" id="energyS">waiting</p></article>
      <article class="stat"><p class="k">Range</p><p class="v" id="rangeV">—</p><p class="s" id="rangeS">waiting</p></article>
    </section>

    <section class="panel">
      <div class="panel-head">
        <h2>Voltage and current</h2>
        <div class="chips" id="chipsA"></div>
        <button type="button" id="resetA">Reset zoom</button>
      </div>
      <p class="hint">Scroll to zoom, drag to pan, double-click to reset. The current trace keeps the highest sample in each bucket so short spikes stay visible.</p>
      <div class="plot"><canvas id="chartA"></canvas><div id="tipA" class="tip" hidden></div></div>
    </section>

    <section class="panel">
      <div class="panel-head">
        <h2>Power and energy</h2>
        <div class="chips" id="chipsB"></div>
        <button type="button" id="resetB">Reset zoom</button>
      </div>
      <div class="plot"><canvas id="chartB"></canvas><div id="tipB" class="tip" hidden></div></div>
    </section>

    <section class="panel">
      <div class="panel-head">
        <h2>Shunt voltage</h2>
        <div class="chips" id="chipsC"></div>
        <button type="button" id="resetC">Reset zoom</button>
      </div>
      <p class="hint">CH1 is 100 ohm, CH2 is 10 ohm, CH3 is 0.1 ohm. A channel above about 100 mV is no longer used for current.</p>
      <div class="plot"><canvas id="chartC"></canvas><div id="tipC" class="tip" hidden></div></div>
    </section>

    <section class="panel">
      <div class="panel-head"><h2>Latest samples</h2></div>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Time</th><th>Device</th><th>Source V</th><th>Load V</th><th>mA</th><th>mW</th><th>Wh</th><th>Range</th><th>CH1 mV</th><th>CH2 mV</th><th>CH3 mV</th>
            </tr>
          </thead>
          <tbody id="rows"></tbody>
        </table>
      </div>
    </section>

    <footer>
      Logged at server UTC into storage/power_logs.csv. Download a copy to open in Excel. Leave the live file alone while the ESP32 is posting.
    </footer>
  </div>
  <noscript>This dashboard needs JavaScript to draw the charts. CSV and Excel links above still download the log.</noscript>
  <script>
'use strict';

const PRESETS = { '15m': 15 * 60, '1h': 3600, '6h': 6 * 3600, '24h': 24 * 3600, '7d': 7 * 24 * 3600 };
const RANGE_OHMS = { 1: '100 ohm', 2: '10 ohm', 3: '0.1 ohm' };

const preset = document.getElementById('preset');
const deviceSel = document.getElementById('device');
const fromInput = document.getElementById('from');
const toInput = document.getElementById('to');
const liveBox = document.getElementById('live');
const errorBox = document.getElementById('error');
const statusBox = document.getElementById('status');
const pill = document.getElementById('pill');
const csvLink = document.getElementById('csv');
const xlsxLink = document.getElementById('xlsx');
const fullLink = document.getElementById('full');

function createScope(canvas, tip, config) {
  const ctx = canvas.getContext('2d');
  const state = { points: [], hidden: new Set(), view: null, drag: null };

  function dataExtent() {
    if (!state.points.length) return { x0: 0, x1: 1 };
    return { x0: state.points[0].t, x1: state.points[state.points.length - 1].t };
  }

  function clampView(view) {
    const full = dataExtent();
    const fullSpan = Math.max(1, full.x1 - full.x0);
    let span = view.x1 - view.x0;
    span = Math.max(fullSpan / 500, Math.min(fullSpan, span));
    let x0 = view.x0;
    let x1 = x0 + span;
    if (x0 < full.x0) { x0 = full.x0; x1 = x0 + span; }
    if (x1 > full.x1) { x1 = full.x1; x0 = x1 - span; }
    if (x0 < full.x0) x0 = full.x0;
    if (span >= fullSpan - 1) return null;
    return { x0, x1 };
  }

  function shownExtent() {
    const full = dataExtent();
    let x0 = state.view ? state.view.x0 : full.x0;
    let x1 = state.view ? state.view.x1 : full.x1;
    if (x1 - x0 < 1) { x0 -= 500; x1 += 500; }
    return { x0, x1 };
  }

  function metrics() {
    const rect = canvas.getBoundingClientRect();
    const hasRight = config.series.some((s) => s.axis === 'right' && !state.hidden.has(s.key));
    const padL = 62;
    const padR = hasRight ? 62 : 14;
    const padT = 12;
    const padB = 28;
    return {
      w: rect.width,
      h: rect.height,
      plot: {
        l: padL,
        t: padT,
        r: Math.max(padL + 1, rect.width - padR),
        b: Math.max(padT + 1, rect.height - padB),
        w: Math.max(1, rect.width - padR - padL),
        h: Math.max(1, rect.height - padB - padT)
      }
    };
  }

  function yExtent(side, x0, x1) {
    let min = Infinity;
    let max = -Infinity;
    for (const series of config.series) {
      if (series.axis !== side || state.hidden.has(series.key)) continue;
      for (const point of state.points) {
        if (point.t < x0 || point.t > x1) continue;
        const value = point[series.key];
        if (!Number.isFinite(value)) continue;
        if (value < min) min = value;
        if (value > max) max = value;
      }
    }
    if (min === Infinity) return { min: 0, max: 1 };
    if (min === max) { min -= 1; max += 1; }
    const pad = (max - min) * 0.08;
    return { min: min - pad, max: max + pad };
  }

  function xOf(t, extent, plot) {
    return plot.l + ((t - extent.x0) / (extent.x1 - extent.x0)) * plot.w;
  }
  function yOf(value, extent, plot) {
    return plot.b - ((value - extent.min) / (extent.max - extent.min)) * plot.h;
  }

  function formatTick(value) {
    const abs = Math.abs(value);
    if (abs >= 100) return value.toFixed(1);
    if (abs >= 10) return value.toFixed(2);
    if (abs >= 0.01) return value.toFixed(3);
    if (abs === 0) return '0';
    return value.toExponential(1);
  }

  function formatAxisTime(ms, extent) {
    const span = extent.x1 - extent.x0;
    const date = new Date(ms);
    if (span >= 36 * 3600 * 1000) {
      return date.toLocaleString(undefined, { month: 'short', day: '2-digit', hour: '2-digit', minute: '2-digit' });
    }
    const opts = { hour: '2-digit', minute: '2-digit' };
    if (span < 15 * 60 * 1000) opts.second = '2-digit';
    return date.toLocaleTimeString(undefined, opts);
  }

  function draw() {
    const box = metrics();
    if (box.w < 20 || box.h < 20) return;
    const dpr = window.devicePixelRatio || 1;
    canvas.width = Math.max(1, Math.floor(box.w * dpr));
    canvas.height = Math.max(1, Math.floor(box.h * dpr));
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, box.w, box.h);
    const plot = box.plot;
    const extent = state.points.length ? shownExtent() : { x0: 0, x1: 1 };
    const yLeft = yExtent('left', extent.x0, extent.x1);
    const yRight = yExtent('right', extent.x0, extent.x1);
    const showRight = config.series.some((s) => s.axis === 'right' && !state.hidden.has(s.key));

    ctx.font = '12px "Segoe UI", sans-serif';
    ctx.textBaseline = 'middle';
    ctx.lineWidth = 1;
    for (let i = 0; i <= 4; i++) {
      const y = plot.t + (plot.h * i) / 4;
      ctx.strokeStyle = '#2c382c';
      ctx.beginPath();
      ctx.moveTo(plot.l, y);
      ctx.lineTo(plot.r, y);
      ctx.stroke();
      ctx.fillStyle = '#9aab9c';
      ctx.textAlign = 'right';
      const leftValue = yLeft.max - ((yLeft.max - yLeft.min) * i) / 4;
      ctx.fillText(formatTick(leftValue), plot.l - 8, y);
      if (showRight) {
        ctx.fillStyle = '#8eb7e0';
        ctx.textAlign = 'left';
        const rightValue = yRight.max - ((yRight.max - yRight.min) * i) / 4;
        ctx.fillText(formatTick(rightValue), plot.r + 8, y);
      }
    }

    ctx.fillStyle = '#9aab9c';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    for (let i = 0; i <= 4; i++) {
      const x = plot.l + (plot.w * i) / 4;
      const t = extent.x0 + ((extent.x1 - extent.x0) * i) / 4;
      ctx.fillText(formatAxisTime(t, extent), x, plot.b + 8);
    }

    if (!state.points.length) {
      ctx.fillStyle = '#9aab9c';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText('No samples in this window', box.w / 2, box.h / 2);
      return;
    }

    let inView = 0;
    for (const point of state.points) {
      if (point.t >= extent.x0 && point.t <= extent.x1) inView++;
    }
    const gap = Math.max(15000, (extent.x1 - extent.x0) / 80);

    ctx.save();
    ctx.beginPath();
    ctx.rect(plot.l, plot.t, plot.w, plot.h);
    ctx.clip();
    for (const series of config.series) {
      if (state.hidden.has(series.key)) continue;
      const yExt = series.axis === 'right' ? yRight : yLeft;
      ctx.strokeStyle = series.color;
      ctx.lineWidth = 1.7;
      ctx.lineJoin = 'round';
      ctx.lineCap = 'round';
      ctx.beginPath();
      let started = false;
      let prevT = null;
      const dots = [];
      for (const point of state.points) {
        const value = point[series.key];
        if (!Number.isFinite(value)) { started = false; prevT = point.t; continue; }
        if (prevT !== null && point.t - prevT > gap) {
          ctx.stroke();
          ctx.beginPath();
          started = false;
        }
        const x = xOf(point.t, extent, plot);
        const y = yOf(value, yExt, plot);
        if (!started) ctx.moveTo(x, y);
        else ctx.lineTo(x, y);
        started = true;
        prevT = point.t;
        if (inView <= 80 && point.t >= extent.x0 && point.t <= extent.x1) dots.push([x, y]);
      }
      ctx.stroke();
      if (dots.length) {
        ctx.fillStyle = series.color;
        for (const [x, y] of dots) {
          ctx.beginPath();
          ctx.arc(x, y, 2.4, 0, Math.PI * 2);
          ctx.fill();
        }
      }
    }
    ctx.restore();
  }

  function nearest(clientX) {
    const box = metrics();
    const extent = shownExtent();
    const x = clientX - canvas.getBoundingClientRect().left;
    let best = null;
    let bestDist = 28;
    for (const point of state.points) {
      if (point.t < extent.x0 || point.t > extent.x1) continue;
      const dist = Math.abs(xOf(point.t, extent, box.plot) - x);
      if (dist < bestDist) { bestDist = dist; best = point; }
    }
    return best;
  }

  function showTip(event, point) {
    const lines = [new Date(point.t).toLocaleString()];
    for (const series of config.series) {
      if (state.hidden.has(series.key)) continue;
      const value = point[series.key];
      lines.push(series.label + '  ' + (Number.isFinite(value) ? formatTick(value) : '—') + ' ' + series.unit);
    }
    if (config.extra) lines.push(config.extra(point));
    tip.textContent = lines.join('\n');
    tip.hidden = false;
    const wrap = canvas.parentElement.getBoundingClientRect();
    let left = event.clientX - wrap.left + 14;
    let top = event.clientY - wrap.top + 14;
    if (left + tip.offsetWidth > wrap.width) left -= tip.offsetWidth + 28;
    if (top + tip.offsetHeight > wrap.height) top -= tip.offsetHeight + 28;
    tip.style.left = Math.max(4, left) + 'px';
    tip.style.top = Math.max(4, top) + 'px';
  }

  canvas.addEventListener('pointermove', (event) => {
    if (state.drag) {
      const dx = event.clientX - state.drag.x;
      if (Math.abs(dx) > 3) state.drag.moved = true;
      if (state.drag.moved) {
        const plot = metrics().plot;
        const view = state.drag.view;
        const dt = (dx / plot.w) * (view.x1 - view.x0);
        state.view = clampView({ x0: view.x0 - dt, x1: view.x1 - dt });
        draw();
      }
      return;
    }
    const point = nearest(event.clientX);
    if (!point) { tip.hidden = true; return; }
    showTip(event, point);
  });
  canvas.addEventListener('pointerleave', () => { if (!state.drag) tip.hidden = true; });
  canvas.addEventListener('pointerdown', (event) => {
    if (event.button !== 0) return;
    canvas.setPointerCapture(event.pointerId);
    const full = dataExtent();
    const view = state.view || { x0: full.x0, x1: Math.max(full.x1, full.x0 + 1) };
    state.drag = { x: event.clientX, view, moved: false };
  });
  canvas.addEventListener('pointerup', () => { state.drag = null; });
  canvas.addEventListener('dblclick', () => { state.view = null; tip.hidden = true; draw(); });
  canvas.addEventListener('wheel', (event) => {
    if (!state.points.length) return;
    event.preventDefault();
    const box = metrics();
    const extent = shownExtent();
    const px = event.clientX - canvas.getBoundingClientRect().left;
    const ratio = Math.min(1, Math.max(0, (px - box.plot.l) / box.plot.w));
    const focus = extent.x0 + ratio * (extent.x1 - extent.x0);
    const factor = event.deltaY > 0 ? 1.25 : 1 / 1.25;
    const span = (extent.x1 - extent.x0) * factor;
    state.view = clampView({ x0: focus - ratio * span, x1: focus - ratio * span + span });
    draw();
  }, { passive: false });

  if (typeof ResizeObserver === 'function') {
    const observer = new ResizeObserver(() => draw());
    observer.observe(canvas.parentElement);
  } else {
    window.addEventListener('resize', draw);
  }

  return {
    setHidden(keys) { state.hidden = new Set(keys); draw(); },
    reset() { state.view = null; draw(); },
    setData(points, opts) {
      const prevEnd = state.points.length ? state.points[state.points.length - 1].t : null;
      const span = state.view ? state.view.x1 - state.view.x0 : 0;
      const follow = !opts.reset && state.view && prevEnd !== null && Math.abs(state.view.x1 - prevEnd) < 2000;
      state.points = points;
      if (opts.reset) state.view = null;
      else if (follow && points.length) state.view = clampView({ x0: points[points.length - 1].t - span, x1: points[points.length - 1].t });
      else if (state.view) state.view = clampView(state.view);
      draw();
    }
  };
}

const chartA = createScope(document.getElementById('chartA'), document.getElementById('tipA'), {
  series: [
    { key: 'source_voltage', label: 'Source', unit: 'V', color: '#e2b657', axis: 'left' },
    { key: 'load_voltage', label: 'Load', unit: 'V', color: '#f0ddb2', axis: 'left' },
    { key: 'current_ma', label: 'Current', unit: 'mA', color: '#73d39a', axis: 'right' }
  ],
  extra(point) { return 'Range CH' + point.range; }
});
const chartB = createScope(document.getElementById('chartB'), document.getElementById('tipB'), {
  series: [
    { key: 'power_mw', label: 'Power', unit: 'mW', color: '#79b8ff', axis: 'left' },
    { key: 'energy_wh', label: 'Energy', unit: 'Wh', color: '#d7a1ff', axis: 'right' }
  ]
});
const chartC = createScope(document.getElementById('chartC'), document.getElementById('tipC'), {
  series: [
    { key: 'ch1_mv', label: 'CH1', unit: 'mV', color: '#5fd0c8', axis: 'left' },
    { key: 'ch2_mv', label: 'CH2', unit: 'mV', color: '#e39a55', axis: 'left' },
    { key: 'ch3_mv', label: 'CH3', unit: 'mV', color: '#ef746b', axis: 'left' }
  ]
});

function mountChips(container, chart, series) {
  for (const item of series) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'chip on';
    button.dataset.key = item.key;
    button.setAttribute('aria-pressed', 'true');
    const swatch = document.createElement('i');
    swatch.className = 'swatch';
    swatch.style.background = item.color;
    button.append(swatch, document.createTextNode(item.label + ' ' + item.unit));
    container.appendChild(button);
  }
  container.addEventListener('click', (event) => {
    const button = event.target.closest('button');
    if (!button) return;
    button.classList.toggle('on');
    button.setAttribute('aria-pressed', button.classList.contains('on') ? 'true' : 'false');
    const hidden = [...container.querySelectorAll('button:not(.on)')].map((node) => node.dataset.key);
    chart.setHidden(hidden);
  });
}
mountChips(document.getElementById('chipsA'), chartA, chartA ? [
  { key: 'source_voltage', label: 'Source', unit: 'V', color: '#e2b657' },
  { key: 'load_voltage', label: 'Load', unit: 'V', color: '#f0ddb2' },
  { key: 'current_ma', label: 'Current', unit: 'mA', color: '#73d39a' }
] : []);
mountChips(document.getElementById('chipsB'), chartB, [
  { key: 'power_mw', label: 'Power', unit: 'mW', color: '#79b8ff' },
  { key: 'energy_wh', label: 'Energy', unit: 'Wh', color: '#d7a1ff' }
]);
mountChips(document.getElementById('chipsC'), chartC, [
  { key: 'ch1_mv', label: 'CH1', unit: 'mV', color: '#5fd0c8' },
  { key: 'ch2_mv', label: 'CH2', unit: 'mV', color: '#e39a55' },
  { key: 'ch3_mv', label: 'CH3', unit: 'mV', color: '#ef746b' }
]);
document.getElementById('resetA').addEventListener('click', () => chartA.reset());
document.getElementById('resetB').addEventListener('click', () => chartB.reset());
document.getElementById('resetC').addEventListener('click', () => chartC.reset());

function toLocalInput(ms) {
  const date = new Date(ms);
  const pad = (n) => String(n).padStart(2, '0');
  return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
    + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
}

function resolveWindow() {
  if (preset.value !== 'custom') {
    const to = Date.now();
    const from = to - PRESETS[preset.value] * 1000;
    if (document.activeElement !== fromInput && document.activeElement !== toInput) {
      fromInput.value = toLocalInput(from);
      toInput.value = toLocalInput(to);
    }
    return { from, to };
  }
  return { from: new Date(fromInput.value).getTime(), to: new Date(toInput.value).getTime() };
}

function maxPoints(spanMs) {
  if (spanMs <= 20 * 60 * 1000) return 1200;
  if (spanMs <= 2 * 60 * 60 * 1000) return 1800;
  if (spanMs <= 24 * 60 * 60 * 1000) return 2200;
  return 2500;
}

function setLinks() {
  const span = resolveWindow();
  const full = new URLSearchParams();
  full.set('format', 'csv');
  if (deviceSel.value) full.set('device', deviceSel.value);
  fullLink.href = 'export.php?' + full.toString();
  if (!Number.isFinite(span.from) || !Number.isFinite(span.to) || span.from > span.to) return;
  const query = new URLSearchParams(full);
  query.set('from', String(Math.floor(span.from / 1000)));
  query.set('to', String(Math.floor(span.to / 1000)));
  csvLink.href = 'export.php?' + query.toString();
  query.set('format', 'xlsx');
  xlsxLink.href = 'export.php?' + query.toString();
}

function showError(message) {
  errorBox.hidden = !message;
  errorBox.textContent = message || '';
}

function fmt(value, digits) {
  if (!Number.isFinite(value)) return '—';
  return value.toLocaleString(undefined, { minimumFractionDigits: digits, maximumFractionDigits: digits });
}

function aggLine(stats, digits, unit) {
  if (!stats) return 'no samples';
  return 'min ' + fmt(stats.min, digits) + ' · avg ' + fmt(stats.avg, digits) + ' · max ' + fmt(stats.max, digits) + ' ' + unit;
}

function formatAge(seconds) {
  if (seconds < 60) return seconds + ' s';
  if (seconds < 3600) return Math.floor(seconds / 60) + ' min';
  if (seconds < 86400) return Math.floor(seconds / 3600) + ' h';
  return Math.floor(seconds / 86400) + ' d';
}

function fillDevices(list) {
  const current = deviceSel.value;
  const ids = [];
  const seen = new Set();
  for (const id of list) {
    if (!id || seen.has(id)) continue;
    seen.add(id);
    ids.push(id);
  }
  const existing = [...deviceSel.options].map((option) => option.value);
  const next = ['', ...ids];
  if (existing.length === next.length && existing.every((value, index) => value === next[index])) return;
  deviceSel.replaceChildren();
  const all = document.createElement('option');
  all.value = '';
  all.textContent = 'All devices';
  deviceSel.appendChild(all);
  for (const id of ids) {
    const option = document.createElement('option');
    option.value = id;
    option.textContent = id;
    deviceSel.appendChild(option);
  }
  if ([...deviceSel.options].some((option) => option.value === current)) deviceSel.value = current;
}

function renderCards(data) {
  const latest = data.latest;
  const stats = data.stats;
  document.getElementById('sourceV').textContent = latest ? fmt(latest.source_voltage, 3) + ' V' : '—';
  document.getElementById('loadV').textContent = latest ? fmt(latest.load_voltage, 3) + ' V' : '—';
  document.getElementById('currentV').textContent = latest ? fmt(latest.current_ma, 4) + ' mA' : '—';
  document.getElementById('powerV').textContent = latest ? fmt(latest.power_mw, 3) + ' mW' : '—';
  document.getElementById('energyV').textContent = latest ? fmt(latest.energy_wh, 6) + ' Wh' : '—';
  document.getElementById('rangeV').textContent = latest ? 'CH' + latest.range : '—';
  document.getElementById('sourceS').textContent = aggLine(stats && stats.source_voltage, 3, 'V');
  document.getElementById('loadS').textContent = aggLine(stats && stats.load_voltage, 3, 'V');
  document.getElementById('currentS').textContent = aggLine(stats && stats.current_ma, 4, 'mA');
  document.getElementById('powerS').textContent = aggLine(stats && stats.power_mw, 3, 'mW');
  if (!stats) {
    document.getElementById('energyS').textContent = 'no samples';
    document.getElementById('rangeS').textContent = 'no samples';
  } else if (stats.energy_wh.delta < -1e-9) {
    document.getElementById('energyS').textContent = 'counter reset in this window';
  } else {
    document.getElementById('energyS').textContent = '+' + fmt(stats.energy_wh.delta, 6) + ' Wh in view';
  }
  document.getElementById('rangeS').textContent = latest ? (RANGE_OHMS[latest.range] || 'range') : 'no samples';
  if (data.latest_age_s === null || data.latest_age_s === undefined) {
    pill.textContent = 'No samples';
    pill.dataset.state = 'idle';
  } else if (data.latest_age_s <= 20) {
    pill.textContent = 'Receiving';
    pill.dataset.state = 'live';
  } else {
    pill.textContent = 'Last sample ' + formatAge(data.latest_age_s) + ' ago';
    pill.dataset.state = 'stale';
  }
}

function renderTable(rows) {
  const body = document.getElementById('rows');
  body.replaceChildren();
  const ordered = (rows || []).slice().reverse();
  if (!ordered.length) {
    const tr = document.createElement('tr');
    const td = document.createElement('td');
    td.colSpan = 11;
    td.textContent = 'No samples in this window.';
    tr.appendChild(td);
    body.appendChild(tr);
    return;
  }
  for (const row of ordered) {
    const tr = document.createElement('tr');
    tr.className = 'range-' + row.range;
    const values = [
      new Date(row.ts * 1000).toLocaleString(),
      row.device,
      fmt(row.source_voltage, 3),
      fmt(row.load_voltage, 3),
      fmt(row.current_ma, 4),
      fmt(row.power_mw, 3),
      fmt(row.energy_wh, 6),
      'CH' + row.range,
      fmt(row.ch1_mv, 3),
      fmt(row.ch2_mv, 3),
      fmt(row.ch3_mv, 3)
    ];
    for (const value of values) {
      const td = document.createElement('td');
      td.textContent = value;
      tr.appendChild(td);
    }
    body.appendChild(tr);
  }
}

function toChartPoints(points) {
  return (points || []).map((point) => ({
    t: point.ts * 1000,
    source_voltage: point.source_voltage,
    load_voltage: point.load_voltage,
    current_ma: point.current_ma,
    power_mw: point.power_mw,
    energy_wh: point.energy_wh,
    ch1_mv: point.ch1_mv,
    ch2_mv: point.ch2_mv,
    ch3_mv: point.ch3_mv,
    range: point.range
  }));
}

let requestSeq = 0;
let timer = 0;

async function refresh(resetView) {
  const span = resolveWindow();
  setLinks();
  if (!Number.isFinite(span.from) || !Number.isFinite(span.to) || span.from > span.to) {
    showError('Choose a start time that is before the end time.');
    return;
  }
  showError('');
  const query = new URLSearchParams({
    op: 'series',
    from: String(Math.floor(span.from / 1000)),
    to: String(Math.floor(span.to / 1000)),
    max_points: String(maxPoints(span.to - span.from))
  });
  if (deviceSel.value) query.set('device', deviceSel.value);
  const seq = ++requestSeq;
  try {
    const response = await fetch('api.php?' + query.toString(), { cache: 'no-store' });
    const data = await response.json();
    if (seq !== requestSeq) return;
    if (!response.ok || !data.success) throw new Error(data.error || 'Could not load samples');
    fillDevices(data.devices || []);
    renderCards(data);
    renderTable(data.recent || []);
    const points = toChartPoints(data.points);
    const opts = { reset: resetView };
    chartA.setData(points, opts);
    chartB.setData(points, opts);
    chartC.setData(points, opts);
    statusBox.textContent = data.matched.toLocaleString() + ' samples in this window · '
      + data.plotted.toLocaleString() + ' plotted · '
      + data.file_rows.toLocaleString() + ' stored';
  } catch (error) {
    if (seq !== requestSeq) return;
    showError(error.message || 'Could not load samples');
  }
}

function delayMs() {
  const span = PRESETS[preset.value];
  if (!span || span > 3600) return 20000;
  return 5000;
}

function schedule() {
  clearTimeout(timer);
  if (!liveBox.checked || document.hidden) return;
  timer = setTimeout(async () => {
    await refresh(false);
    schedule();
  }, delayMs());
}

document.getElementById('filters').addEventListener('submit', (event) => {
  event.preventDefault();
  if (preset.value !== 'custom' && document.activeElement && (document.activeElement === fromInput || document.activeElement === toInput)) {
    preset.value = 'custom';
  }
  refresh(true).then(schedule);
});
preset.addEventListener('change', () => { if (preset.value !== 'custom') refresh(true).then(schedule); });
fromInput.addEventListener('input', () => { preset.value = 'custom'; setLinks(); });
toInput.addEventListener('input', () => { preset.value = 'custom'; setLinks(); });
deviceSel.addEventListener('change', () => refresh(true).then(schedule));
preset.addEventListener('change', () => setLinks());
liveBox.addEventListener('change', () => { if (liveBox.checked) refresh(false).then(schedule); else clearTimeout(timer); });
document.addEventListener('visibilitychange', () => {
  if (document.hidden) clearTimeout(timer);
  else if (liveBox.checked) refresh(false).then(schedule);
});

const resetBox = document.getElementById('resetBox');
const resetKey = document.getElementById('resetKey');
document.getElementById('resetOpen').addEventListener('click', () => {
  resetBox.hidden = false;
  resetKey.focus();
});
document.getElementById('resetCancel').addEventListener('click', () => {
  resetBox.hidden = true;
  resetKey.value = '';
});
document.getElementById('resetConfirm').addEventListener('click', async () => {
  const apiKey = resetKey.value.trim();
  if (apiKey === '') {
    showError('Enter the API key to delete the log.');
    return;
  }
  showError('');
  try {
    const response = await fetch('api.php?op=reset', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-API-Key': apiKey },
      body: '{}'
    });
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.error || 'Could not clear the log');
    resetKey.value = '';
    resetBox.hidden = true;
    deviceSel.value = '';
    await refresh(true);
    statusBox.textContent = 'Log cleared. New samples will append from zero.';
    schedule();
  } catch (error) {
    showError(error.message || 'Could not clear the log');
  }
});

refresh(true).then(schedule);
  </script>
</body>
</html>
