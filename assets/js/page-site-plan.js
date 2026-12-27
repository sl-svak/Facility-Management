/**
 * Modul Situace – interaktivní prohlížeč výkresu s vrstvami.
 *
 * Data (vrstvy, místnosti, výchozí pohled) přicházejí z bloku <script type="application/json" id="splanData">,
 * samotný výkres se dotahuje zvlášť (index.php?page=site_plan_file) a vkládá do <g id="splanRoot">.
 * Vrstvy jsou ve výkresu označené atributem data-layer="<klíč>", jejich nastavení je v DB.
 *
 * Pro další úpravy chování vrstev je k dispozici window.SitePlanViewer (viz konec souboru).
 */
(function () {
'use strict';

const dataEl = document.getElementById('splanData');
if (!dataEl) return;
let D;
try { D = JSON.parse(dataEl.textContent); } catch (e) { return; }

const $ = id => document.getElementById(id);
const svg = $('splanSvg'), stage = $('splanStage'), root = $('splanRoot'), hl = $('splanHl');
const panel = $('splanPanel');
const SVG_NS = 'http://www.w3.org/2000/svg';

const store = {
    get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set(k, v) { try { localStorage.setItem(k, v); } catch (e) {} },
    del(k) { try { localStorage.removeItem(k); } catch (e) {} }
};
const STATE_KEY = 'splan-' + D.id + '-v' + D.version + '-layers';

const FULL = Array.isArray(D.full) ? D.full : (D.width ? [0, 0, D.width, D.height] : [0, 0, 1000, 1000]);
const INIT = Array.isArray(D.init) ? D.init : FULL;

function msg(t) {
    const m = $('splanMsg'); if (!m) return;
    m.textContent = t; m.style.display = 'block';
    clearTimeout(m._t); m._t = setTimeout(() => { m.style.display = 'none'; }, 2500);
}

// =====================================================================
// POHLED (posun / zoom) – během gesta jen CSS transformace, viewBox se zapíše po 180 ms
// =====================================================================
let W = 1, H = 1, vb = null, cv = null, commitT = null;
function aspectFit(v) {
    const a = W / H; let [x, y, w, h] = v;
    if (w / h > a) { const nh = w / a; y -= (nh - h) / 2; h = nh; } else { const nw = h * a; x -= (nw - w) / 2; w = nw; }
    return [x, y, w, h];
}
function resize() {
    W = stage.clientWidth || 1; H = stage.clientHeight || 1;
    if (cv) { cv = [cv[0], cv[1], cv[2], cv[2] * H / W]; commit(); }
}
function commit() { vb = cv.slice(); svg.setAttribute('viewBox', vb.join(' ')); svg.style.transform = ''; status(); }
function apply() {
    const s = vb[2] / cv[2], tx = (vb[0] - cv[0]) * W / cv[2], ty = (vb[1] - cv[1]) * H / cv[3];
    svg.style.transform = `translate(${tx}px,${ty}px) scale(${s})`;
    clearTimeout(commitT); commitT = setTimeout(commit, 180); status();
}
function setView(v, instant) { cv = aspectFit(v); if (instant || !vb) commit(); else apply(); }
function status() {
    const el = $('splanStatus'); if (!el) return;
    el.textContent = D.kind === 'svg' ? 'Šířka pohledu: ' + (cv[2] / 1000).toFixed(1) + ' m' : 'Zvětšení: ' + Math.round(W / cv[2] * 100) + ' %';
}
function zoomAt(px, py, f) {
    const wx = cv[0] + px / W * cv[2], wy = cv[1] + py / H * cv[3];
    const minW = D.kind === 'svg' ? 500 : 20;
    let nw = cv[2] * f; nw = Math.max(minW, Math.min(nw, FULL[2] * 6)); f = nw / cv[2];
    cv = [wx - (wx - cv[0]) * f, wy - (wy - cv[1]) * f, cv[2] * f, cv[3] * f]; apply();
}

stage.addEventListener('wheel', e => {
    e.preventDefault();
    const r = stage.getBoundingClientRect();
    zoomAt(e.clientX - r.left, e.clientY - r.top, Math.exp(e.deltaY * (e.deltaMode ? 0.05 : 0.0015)));
}, { passive: false });

const ptrs = new Map(); let last = null, pinch = null;
stage.addEventListener('pointerdown', e => {
    stage.setPointerCapture(e.pointerId); ptrs.set(e.pointerId, [e.clientX, e.clientY]);
    stage.classList.add('drag'); last = [e.clientX, e.clientY];
    if (ptrs.size === 2) { const p = [...ptrs.values()]; pinch = Math.hypot(p[0][0] - p[1][0], p[0][1] - p[1][1]); }
});
stage.addEventListener('pointermove', e => {
    if (!ptrs.has(e.pointerId)) return;
    ptrs.set(e.pointerId, [e.clientX, e.clientY]);
    const r = stage.getBoundingClientRect();
    if (ptrs.size === 2) {
        const p = [...ptrs.values()]; const d = Math.hypot(p[0][0] - p[1][0], p[0][1] - p[1][1]);
        if (pinch) zoomAt((p[0][0] + p[1][0]) / 2 - r.left, (p[0][1] + p[1][1]) / 2 - r.top, pinch / d);
        pinch = d; return;
    }
    const dx = e.clientX - last[0], dy = e.clientY - last[1]; last = [e.clientX, e.clientY];
    cv = [cv[0] - dx * cv[2] / W, cv[1] - dy * cv[3] / H, cv[2], cv[3]]; apply();
});
function up(e) {
    ptrs.delete(e.pointerId);
    if (ptrs.size < 2) pinch = null;
    if (ptrs.size === 1) last = [...ptrs.values()][0];
    if (!ptrs.size) stage.classList.remove('drag');
}
stage.addEventListener('pointerup', up);
stage.addEventListener('pointercancel', up);
stage.addEventListener('dblclick', e => { const r = stage.getBoundingClientRect(); zoomAt(e.clientX - r.left, e.clientY - r.top, 0.5); });
window.addEventListener('resize', resize);
if (window.ResizeObserver) new ResizeObserver(resize).observe(stage);

$('splanFit').onclick = () => setView(INIT, true);
$('splanAll').onclick = () => setView(FULL, true);

const sel = $('splanSelect');
if (sel) sel.onchange = () => { window.location.href = 'index.php?page=site_plan&id=' + encodeURIComponent(sel.value); };

// =====================================================================
// POZADÍ VÝKRESU (tmavé / světlé) – nezávislé na motivu aplikace
// =====================================================================
const splan = $('splan');
function setTheme(t) { splan.dataset.bg = t; store.set('splan-bg', t); }
(function initTheme() {
    let t = store.get('splan-bg');
    if (t !== 'light' && t !== 'dark') {
        const b = document.body.classList;
        t = b.contains('theme-dark') ? 'dark' : b.contains('theme-light') ? 'light'
            : (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    }
    splan.dataset.bg = t;
})();
if ($('splanTheme')) $('splanTheme').onclick = () => setTheme(splan.dataset.bg === 'light' ? 'dark' : 'light');

// =====================================================================
// VRSTVY
// =====================================================================
const layerEls = {};          // klíč -> [elementy ve výkresu]
const state = {};             // klíč -> viditelnost
const rowsByKey = {};         // klíč -> {cb, sync}
const groupEls = [];
const listeners = [];

(function loadState() {
    let saved = null;
    try { saved = JSON.parse(store.get(STATE_KEY) || 'null'); } catch (e) { saved = null; }
    D.layers.forEach(l => { state[l.key] = saved && typeof saved[l.key] === 'boolean' ? saved[l.key] : !!l.visible; });
})();
function saveState() { store.set(STATE_KEY, JSON.stringify(state)); }

function applyLayer(key) {
    (layerEls[key] || []).forEach(el => { el.style.display = state[key] ? '' : 'none'; });
}
function setLayer(key, on, silent) {
    if (!(key in state)) return;
    state[key] = !!on;
    applyLayer(key);
    const r = rowsByKey[key];
    if (r) { r.cb.checked = state[key]; r.sync(); }
    if (!silent) { saveState(); listeners.forEach(fn => { try { fn(key, state[key]); } catch (e) {} }); }
}

function buildPanel() {
    const box = $('splanLayers'); if (!box) return;
    const groups = [];
    D.layers.forEach(l => { if (l.panel && groups.indexOf(l.group) < 0) groups.push(l.group); });
    groups.forEach(gn => {
        const ls = D.layers.filter(l => l.panel && l.group === gn);
        const det = document.createElement('details');
        if (ls.some(l => l.rooms)) det.open = true;
        const sum = document.createElement('summary');
        const arr = document.createElement('span'); arr.className = 'arr'; arr.textContent = '▶';
        const gcb = document.createElement('input'); gcb.type = 'checkbox';
        const t = document.createElement('span'); t.className = 'n'; t.textContent = gn;
        const c = document.createElement('span'); c.className = 'cnt'; c.textContent = ls.length;
        sum.append(arr, gcb, t, c); det.appendChild(sum);

        const rows = [];
        function sync() {
            const on = rows.filter(r => r.cb.checked).length;
            gcb.checked = on === rows.length; gcb.indeterminate = on > 0 && on < rows.length;
        }
        ls.forEach(l => {
            const row = document.createElement('label'); row.className = 'lay'; row.dataset.name = (l.name + ' ' + gn).toLowerCase();
            const cb = document.createElement('input'); cb.type = 'checkbox'; cb.checked = state[l.key];
            const sw = document.createElement('span'); sw.className = 'sw'; if (l.color) sw.style.background = l.color;
            const n = document.createElement('span'); n.className = 'n'; n.textContent = l.name; n.title = l.name;
            const k = document.createElement('span'); k.className = 'cnt'; k.textContent = l.count;
            row.append(cb, sw, n, k); det.appendChild(row);
            cb.onchange = () => setLayer(l.key, cb.checked);
            rows.push({ l, cb, row });
            rowsByKey[l.key] = { cb, sync };
        });
        gcb.onclick = e => e.stopPropagation();
        gcb.onchange = () => { rows.forEach(r => setLayer(r.l.key, gcb.checked, true)); saveState(); sync(); };
        sync();
        groupEls.push({ det, rows, sync });
        box.appendChild(det);
    });

    function setAll(fn) { D.layers.forEach(l => setLayer(l.key, fn(l), true)); saveState(); groupEls.forEach(g => g.sync()); }
    $('splanOn').onclick = () => setAll(() => true);
    $('splanOff').onclick = () => setAll(() => false);
    $('splanDef').onclick = () => { store.del(STATE_KEY); setAll(l => !!l.visible); };
    $('splanFilter').oninput = e => {
        const q = e.target.value.trim().toLowerCase();
        groupEls.forEach(g => {
            let any = false;
            g.rows.forEach(r => { const m = !q || r.row.dataset.name.includes(q); r.row.style.display = m ? '' : 'none'; any = any || m; });
            g.det.style.display = any ? '' : 'none';
            if (q && any) g.det.open = true;
        });
    };
}

if (panel) {
    $('splanToggle').onclick = () => { panel.classList.toggle('hidden'); setTimeout(resize, 0); };
    if (window.innerWidth < 700) panel.classList.add('hidden');
}

// =====================================================================
// MÍSTNOSTI
// =====================================================================
function findRoom(q) {
    q = String(q || '').trim().toLowerCase(); if (!q || !D.rooms.length) return false;
    let hits = D.rooms.filter(r => r[0].toLowerCase() === q);
    if (!hits.length) hits = D.rooms.filter(r => r[0].toLowerCase().includes(q));
    if (!hits.length) { msg('Místnost „' + q + '“ nenalezena'); return false; }
    const r = hits[0]; const size = r[3] || FULL[2] / 400;
    const w = Math.max(D.kind === 'svg' ? 12000 : FULL[2] / 8, size * 60);
    setView([r[1] - w / 2, r[2] - w / 2, w, w], true);
    hl.setAttribute('cx', r[1]); hl.setAttribute('cy', r[2]); hl.setAttribute('r', Math.max(size * 3, w / 20)); hl.style.display = '';
    // vrstva s čísly místností se při hledání zapne
    const rl = D.layers.find(l => l.rooms) || D.layers.find(l => /m[ií]stnost/i.test(l.name));
    if (rl && !state[rl.key]) setLayer(rl.key, true);
    clearTimeout(hl._t); hl._t = setTimeout(() => { hl.style.display = 'none'; }, 4000);
    if (hits.length > 1 && hits[0][0].toLowerCase() !== q) msg('Nalezeno ' + hits.length + ' shod, zobrazena ' + r[0]);
    return true;
}
const roomInput = $('splanRoom');
if (roomInput) {
    const dl = $('splanRoomList');
    [...new Set(D.rooms.map(r => r[0]))].sort().forEach(n => { const o = document.createElement('option'); o.value = n; dl.appendChild(o); });
    $('splanGo').onclick = () => findRoom(roomInput.value);
    roomInput.addEventListener('keydown', e => { if (e.key === 'Enter') findRoom(roomInput.value); });
    roomInput.addEventListener('change', () => findRoom(roomInput.value));
}

// =====================================================================
// ULOŽENÍ VÝCHOZÍHO POHLEDU (manager / admin)
// =====================================================================
const saveBtn = $('splanSaveView');
if (saveBtn) saveBtn.onclick = () => {
    const fd = new FormData();
    fd.append('csrf_token', D.csrf); fd.append('id', D.id); fd.append('view', cv.map(n => Math.round(n * 100) / 100).join(','));
    fetch(D.saveViewUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(r => r.ok ? r.json() : { ok: false })
        .then(j => { if (j.ok) { INIT.splice(0, 4, ...cv); msg('Výchozí pohled uložen'); } else msg('Pohled se nepodařilo uložit'); })
        .catch(() => msg('Pohled se nepodařilo uložit'));
};

// =====================================================================
// NAČTENÍ VÝKRESU
// =====================================================================
// Obrana do hloubky: server výkres čistí už při nahrání, tady se znovu zahodí cokoli aktivního.
const BAD_TAGS = /^(script|foreignobject|iframe|object|embed|a|use|image|style|animate|set|animatemotion|animatetransform|handler|listener)$/i;
function scrub(node) {
    const all = node.querySelectorAll('*');
    for (let i = all.length - 1; i >= 0; i--) {
        const el = all[i];
        if (BAD_TAGS.test(el.localName)) { el.remove(); continue; }
        for (let j = el.attributes.length - 1; j >= 0; j--) {
            const a = el.attributes[j];
            if (/^on/i.test(a.name) || /href$/i.test(a.name) || /url\s*\(|javascript:/i.test(a.value)) el.removeAttribute(a.name);
        }
    }
}

function indexLayers() {
    root.querySelectorAll('[data-layer]').forEach(el => {
        const k = el.getAttribute('data-layer');
        (layerEls[k] = layerEls[k] || []).push(el);
    });
    Object.keys(state).forEach(applyLayer);
}

function done() {
    const l = $('splanLoading'); if (l) l.style.display = 'none';
    buildPanel();
    resize(); setView(INIT, true);
    if (location.hash.length > 1 && roomInput) { roomInput.value = decodeURIComponent(location.hash.slice(1)); findRoom(roomInput.value); }
}

resize(); setView(INIT, true);

if (D.kind === 'image') {
    const img = document.createElementNS(SVG_NS, 'image');
    img.setAttribute('x', 0); img.setAttribute('y', 0);
    img.setAttribute('width', D.width); img.setAttribute('height', D.height);
    img.setAttribute('href', D.src);
    root.appendChild(img);
    done();
} else {
    fetch(D.src, { credentials: 'same-origin' })
        .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
        .then(txt => {
            const doc = new DOMParser().parseFromString(txt, 'image/svg+xml');
            const src = doc.documentElement;
            if (!src || src.localName !== 'svg' || doc.getElementsByTagName('parsererror').length) throw new Error('parse');
            scrub(src);
            const frag = document.createDocumentFragment();
            Array.from(src.childNodes).forEach(n => frag.appendChild(document.importNode(n, true)));
            root.appendChild(frag);
            indexLayers();
            done();
        })
        .catch(() => { const l = $('splanLoading'); if (l) l.textContent = 'Výkres se nepodařilo načíst.'; });
}

// =====================================================================
// VEŘEJNÉ API pro další rozšíření (např. vlastní přepínače vrstev, odkazy ze zařízení)
// =====================================================================
window.SitePlanViewer = {
    layers: () => D.layers.map(l => Object.assign({}, l, { on: state[l.key] })),
    isOn: key => !!state[key],
    setLayer: (key, on) => setLayer(key, on),
    setGroup: (group, on) => { D.layers.filter(l => l.group === group).forEach(l => setLayer(l.key, on, true)); saveState(); groupEls.forEach(g => g.sync()); },
    onLayerChange: fn => { if (typeof fn === 'function') listeners.push(fn); },
    setView: v => setView(v, true),
    getView: () => cv.slice(),
    findRoom: findRoom,
    reset: () => { store.del(STATE_KEY); D.layers.forEach(l => setLayer(l.key, !!l.visible, true)); groupEls.forEach(g => g.sync()); }
};
})();
