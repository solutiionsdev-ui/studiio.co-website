/*
 * STUDIIO client pages: the sign sheet (the onboarding design).
 *
 * The page arrives with a plain sign form (full name, "I agree", Sign & send; the typed name is the
 * signature). This script turns it into a bottom sheet: a bar says "Awaiting your signature", Add
 * signature opens a summary of the document, then "Your signature" with a pad to draw on (or the typed
 * name), and Sign & send writes "Signed" before the form is sent.
 *
 * The drawing goes to the server as pen strokes in a 1000 × 400 box: JSON [[x, y, x, y, …], …] in the
 * hidden "sig" field. The server (admin/lib/crm-sign.php) checks every number, so nothing here is
 * trusted. The page's Content-Security-Policy allows this file and nothing inline, so all styling is
 * done with classes (client/client.css) and the CSSOM.
 */
(() => {
  'use strict';
  const root = document.querySelector('[data-sign]');
  if (!root) return;
  const $ = (s) => root.querySelector(s);
  const $$ = (s) => [...root.querySelectorAll(s)];
  const form = $('[data-sign-form]');
  const track = $('[data-track]');
  const pages = $$('[data-page]');
  const pad = $('[data-pad]');
  const canvas = $('[data-canvas]');
  const hint = $('[data-pad-hint]');
  const typed = $('[data-pad-typed]');
  const undo = $('[data-undo]');
  const nameIn = $('[data-sig-name]');
  const agree = $('[data-sig-agree]');
  const send = $('[data-sheet-send]');
  const back = $('[data-sheet-back]');
  if (!form || !track || !canvas || !send) return;

  const W = 1000, H = 400;          // the box the server expects
  const MAX_STROKES = 80, MAX_NUMS = 3000;
  let mode = 'drawn';
  let strokes = [];
  let cur = null;
  let page = 1;
  let busy = false;
  let lastFocus = null;

  // Scripts are on: show the sheet's parts, hide the plain-form wording.
  root.classList.add('js');
  document.documentElement.classList.add('has-sign');
  $$('[data-js-only]').forEach((e) => { e.hidden = false; });
  $$('[data-js-text]').forEach((e) => { e.textContent = e.dataset.jsText; });
  pages[0].hidden = false;
  back.hidden = false;
  $('[data-sign-bar]').hidden = false;

  /* ---------- open, close, pages ---------- */
  const fit = () => { track.style.height = pages[page - 1].offsetHeight + 'px'; };
  const go = (n) => {
    page = n;
    track.classList.toggle('p2', n === 2);
    pages.forEach((p, i) => { p.inert = i !== n - 1; });
    fit();
    if (n === 2) requestAnimationFrame(size);
  };
  const open = (n = 1) => {
    if (root.classList.contains('open')) return;
    lastFocus = document.activeElement;
    go(n);
    root.classList.add('open');
    document.body.classList.add('sheet-on');
    setTimeout(() => (n === 1 ? $('[data-sheet-next]') : nameIn).focus({ preventScroll: true }), 350);
  };
  const close = () => {
    if (busy) return;
    root.classList.remove('open');
    document.body.classList.remove('sheet-on');
    if (lastFocus && lastFocus.focus) lastFocus.focus({ preventScroll: true });
  };
  $('[data-sheet-open]').addEventListener('click', () => open(1));
  $$('[data-sheet-close]').forEach((b) => b.addEventListener('click', close));
  back.addEventListener('click', close);
  $('[data-sheet-next]').addEventListener('click', () => go(2));
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && root.classList.contains('open')) close(); });
  window.addEventListener('resize', () => { if (root.classList.contains('open')) { fit(); size(); } });

  /* ---------- the pad ---------- */
  const ctx = canvas.getContext('2d');
  function size() {
    const r = canvas.getBoundingClientRect();
    if (!r.width) return;
    const d = window.devicePixelRatio || 1;
    canvas.width = Math.round(r.width * d);
    canvas.height = Math.round(r.height * d);
    draw();
  }
  const line = (s, kx, ky) => {
    const n = s.length / 2;
    ctx.beginPath();
    ctx.moveTo(s[0] * kx, s[1] * ky);
    if (n === 1) ctx.lineTo(s[0] * kx + 0.5, s[1] * ky);
    for (let i = 1; i < n - 1; i++) {
      ctx.quadraticCurveTo(s[2 * i] * kx, s[2 * i + 1] * ky, (s[2 * i] + s[2 * i + 2]) / 2 * kx, (s[2 * i + 1] + s[2 * i + 3]) / 2 * ky);
    }
    if (n > 1) ctx.lineTo(s[2 * n - 2] * kx, s[2 * n - 1] * ky);
    ctx.stroke();
  };
  function draw() {
    const kx = canvas.width / W, ky = canvas.height / H;
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = '#111';
    ctx.lineWidth = 9 * kx;
    strokes.forEach((s) => line(s, kx, ky));
  }
  const at = (e) => {
    const r = canvas.getBoundingClientRect();
    return [Math.round(Math.max(0, Math.min(W, (e.clientX - r.left) / r.width * W))), Math.round(Math.max(0, Math.min(H, (e.clientY - r.top) / r.height * H)))];
  };
  // Enough ink to count as a signature (the server checks the same).
  const inked = () => {
    let ink = 0, x0 = W, x1 = 0, y0 = H, y1 = 0;
    strokes.forEach((s) => {
      for (let i = 0; i < s.length; i += 2) {
        x0 = Math.min(x0, s[i]); x1 = Math.max(x1, s[i]); y0 = Math.min(y0, s[i + 1]); y1 = Math.max(y1, s[i + 1]);
        if (i) ink += Math.hypot(s[i] - s[i - 2], s[i + 1] - s[i - 1]);
      }
    });
    return ink >= 150 && (x1 - x0 >= 60 || y1 - y0 >= 60);
  };
  canvas.addEventListener('pointerdown', (e) => {
    if (mode !== 'drawn' || strokes.length >= MAX_STROKES || busy) return;
    e.preventDefault();
    canvas.setPointerCapture(e.pointerId);
    cur = at(e);
    strokes.push(cur);
    draw();
    changed();
  });
  canvas.addEventListener('pointermove', (e) => {
    if (!cur) return;
    const evs = e.getCoalescedEvents ? e.getCoalescedEvents() : [e];
    for (const ev of evs.length ? evs : [e]) {
      if (cur.length >= MAX_NUMS) break;
      const [x, y] = at(ev);
      if (Math.hypot(x - cur[cur.length - 2], y - cur[cur.length - 1]) >= 3) cur.push(x, y);
    }
    draw();
  });
  const end = () => { if (cur) { cur = null; changed(); } };
  ['pointerup', 'pointercancel', 'lostpointercapture'].forEach((t) => canvas.addEventListener(t, end));
  undo.addEventListener('click', () => { strokes.pop(); draw(); changed(); });

  /* ---------- draw or type ---------- */
  $$('[data-tab]').forEach((b) => b.addEventListener('click', () => {
    mode = b.dataset.tab === 'typed' ? 'typed' : 'drawn';
    $$('[data-tab]').forEach((x) => x.setAttribute('aria-selected', String(x === b)));
    pad.classList.toggle('typing', mode === 'typed');
    changed();
  }));
  nameIn.addEventListener('input', changed);
  agree.addEventListener('change', changed);

  const ready = () => nameIn.value.trim().length >= 2 && agree.checked && (mode === 'typed' || inked());
  function changed() {
    undo.hidden = mode !== 'drawn' || !strokes.length;
    hint.hidden = mode !== 'drawn' || strokes.length > 0;
    canvas.hidden = mode !== 'drawn';
    typed.hidden = mode !== 'typed';
    typed.textContent = nameIn.value.trim();
    send.classList.toggle('off', !ready());
  }
  changed();

  /* ---------- Sign & send ---------- */
  const nudge = (el) => { el.classList.remove('nudge'); void el.offsetWidth; el.classList.add('nudge'); };
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    if (busy) return;
    if (mode === 'drawn' && !inked()) { nudge(pad); return; }
    if (nameIn.value.trim().length < 2) { nameIn.focus(); nudge(nameIn); return; }
    if (!agree.checked) { agree.focus(); nudge(agree.closest('label') || agree); return; }
    busy = true;
    $('[data-sig-kind]').value = mode;
    $('[data-sig-data]').value = mode === 'drawn' ? JSON.stringify(strokes) : '';
    send.classList.add('done');   // the label goes, "Signed" writes itself in (client.css)
    setTimeout(() => form.submit(), 950);
  });

  // Back from the server with a problem: open the sheet where it was.
  if ($('[data-sign-error]')) open(2);
})();
