'use strict';
const root = document.documentElement;
const dictionaryElement = document.getElementById('ui-dictionary');
let copy = dictionaryElement ? JSON.parse(dictionaryElement.textContent) : {};
let lang = document.body.dataset.lang === 'en' ? 'en' : 'de';
// "14–18 Uhr", "ab 18:30 Uhr" or "ohne feste Uhrzeit"; time_text() in public/index.php writes the same.
function timeText(time, short = false, dict = copy) {
  if (!time) return short ? dict.noTimeShort : dict.noTime;
  const ends = time.split('/'), whole = ends.every(end => end.endsWith(':00'));
  const texts = ends.map(end => whole ? dict.hour.replace('%s', Number(end.slice(0, 2))) : Number(end.slice(0, 2)) + end.slice(2));
  return texts.reduce((out, text) => out.replace('%s', text), dict[(ends.length > 1 ? 'timeRange' : 'timeFrom') + (short ? 'Short' : '')]);
}
const deviceZone = () => Intl.DateTimeFormat().resolvedOptions().timeZone || '';
const zoneName = zone => copy.cities?.[zone] || zone.split('/').pop().replaceAll('_', ' ');
const menuButton = document.getElementById('menu-button');
const menu = document.getElementById('menu');
function setMenu(open) { menu.hidden = !open; menuButton.setAttribute('aria-expanded', String(open)); if (!open && menu.contains(document.activeElement)) menuButton.focus(); }
menuButton.addEventListener('click', () => setMenu(menu.hidden));
document.addEventListener('click', (e) => { if (!menu.hidden && !e.target.closest('.menu-wrap')) setMenu(false); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !menu.hidden) { setMenu(false); menuButton.focus(); } });
const allowedThemes = ['system', 'light', 'dark'];
function setTheme(theme) { if (!allowedThemes.includes(theme)) return; root.dataset.theme = theme; localStorage.setItem('noxpoll-theme', theme); document.querySelectorAll('[data-theme-option]').forEach(el => el.setAttribute('aria-pressed', String(el.dataset.themeOption === theme))); }
setTheme(allowedThemes.includes(localStorage.getItem('noxpoll-theme')) ? localStorage.getItem('noxpoll-theme') : 'system');
document.querySelectorAll('[data-theme-option]').forEach(btn => btn.addEventListener('click', () => setTheme(btn.dataset.themeOption)));
document.querySelectorAll('.copy-btn').forEach(button => button.addEventListener('click', async () => {
  const input = button.parentElement.querySelector('input'); const icon = button.querySelector('.copy-icon'); const label = button.querySelector('[data-i18n]');
  try { await navigator.clipboard.writeText(input.value); icon.textContent = '✓'; label.textContent = copy.copied; setTimeout(() => { icon.textContent = '⧉'; label.textContent = copy[label.dataset.i18n]; }, 2000); } catch { input.select(); }
}));

// The participant link: phones open the share sheet of the system, everything else copies with one click.
// Without JavaScript, or if the clipboard refuses, the disclosure opens and shows the link.
document.querySelectorAll('details.copy-link').forEach(box => box.querySelector('summary').addEventListener('click', async event => {
  if (box.open) return;
  event.preventDefault();
  const input = box.querySelector('input'), labels = [...box.querySelectorAll('[data-i18n]')];
  if (navigator.share && matchMedia('(max-width:560px)').matches) {
    try { await navigator.share({ title: document.querySelector('h1').textContent, url: input.value }); return; }
    catch (error) { if (error.name === 'AbortError') return; } // closed by the visitor; any other failure falls back to copying
  }
  try {
    await navigator.clipboard.writeText(input.value);
    box.classList.add('done'); labels.forEach(label => { label.textContent = '✓ ' + copy.copied; });
    setTimeout(() => { box.classList.remove('done'); labels.forEach(label => { label.textContent = copy[label.dataset.i18n]; }); }, 2000);
  } catch { box.open = true; input.select(); }
}));
// One explanation at a time next to each other, also where the name attribute of details is unknown.
document.querySelectorAll('.own-actions details').forEach(box => box.addEventListener('toggle', () => {
  if (box.open) box.parentElement.querySelectorAll('details').forEach(other => { if (other !== box) other.open = false; });
}));
// Host drawer. Without JavaScript the same controls sit in the page below the board.
const drawer = document.getElementById('manage-drawer');
if (drawer) {
  const panel = drawer.querySelector('.manage-panel'), closer = drawer.querySelector('.manage-close');
  const openers = [...document.querySelectorAll('[data-open-manage]')];
  const rest = () => [...document.body.children].filter(node => node !== drawer && node.tagName !== 'SCRIPT');
  let origin = null;
  const setOpen = (open, from) => {
    drawer.hidden = !open;
    rest().forEach(node => { node.inert = open; });
    openers.forEach(opener => opener.hasAttribute('aria-expanded') && opener.setAttribute('aria-expanded', String(open)));
    if (open) { origin = from || null; closer.focus(); return; }
    const back = origin && origin.getClientRects().length ? origin : openers.find(opener => opener.getClientRects().length);
    back?.focus();
  };
  document.body.append(drawer);
  drawer.classList.add('is-drawer'); drawer.hidden = true;
  panel.setAttribute('role', 'dialog'); panel.setAttribute('aria-modal', 'true');
  closer.hidden = false;
  openers.forEach(opener => { opener.hidden = false; opener.addEventListener('click', event => { event.preventDefault(); setOpen(true, opener); }); });
  closer.addEventListener('click', () => setOpen(false));
  drawer.querySelector('.manage-scrim').addEventListener('click', () => setOpen(false));
  document.addEventListener('keydown', event => { if (event.key === 'Escape' && !drawer.hidden) setOpen(false); });
  if (drawer.dataset.open) setOpen(true);
}

// Back from the info pages. sessionStorage keeps the full address (a host keeps host rights) in this
// tab only, so a manage link never appears in server-rendered info pages.
const session = {
  get(key) { try { return JSON.parse(sessionStorage.getItem(key)); } catch { return null; } },
  set(key, value) { try { sessionStorage.setItem(key, JSON.stringify(value)); } catch {} },
  remove(key) { try { sessionStorage.removeItem(key); } catch {} }
};
// A deleted poll leaves nothing behind in the tab that deleted it; entries of other polls stay.
// The tab notes what it sends, and only the redirect of a successful deletion confirms it.
document.querySelectorAll('input[name="action"][value="delete"]').forEach(field => field.form.addEventListener('submit', () => session.set('noxpoll-deleting', location.pathname)));
if (location.hash.startsWith('#removed=')) {
  const path = '/p/' + location.hash.slice('#removed='.length);
  if (session.get('noxpoll-deleting') === path) {
    session.remove('noxpoll-deleting');
    session.remove('noxpoll-vote:' + path);
    ['noxpoll-poll', 'noxpoll-back'].forEach(key => { if (String(session.get(key)?.url).split('?')[0] === path) session.remove(key); });
  }
  history.replaceState(history.state, '', location.pathname + location.search);
}
function isPollPath(path) { return /^\/p(?:\/|$)/.test(path); }
const viewing = document.querySelector('.poll-heading') ? 'poll' : document.getElementById('create-form') ? 'create' : null;
if (viewing) {
  const url = new URL(location.href);
  if (url.searchParams.has('created')) session.remove('noxpoll-draft'); // the poll exists now
  ['created', 'saved', 'edited'].forEach(key => url.searchParams.delete(key));
  session.set('noxpoll-back', { kind: viewing, url: url.pathname + url.search });
  if (viewing === 'poll') session.set('noxpoll-poll', { kind: 'poll', url: url.pathname + url.search });
}
const backLink = document.getElementById('back-link');
// The create page leads back to the poll seen last in this tab, info pages to whatever was seen last.
const back = backLink && session.get(viewing === 'create' ? 'noxpoll-poll' : 'noxpoll-back');
if (back && typeof back.url === 'string' && /^\/(?!\/)/.test(back.url)) {
  const label = backLink.querySelector('[data-i18n]');
  label.dataset.i18n = back.kind === 'create' ? 'backToCreate' : 'backToPoll';
  label.textContent = copy[label.dataset.i18n];
  backLink.setAttribute('href', withLanguage(back.url, lang));
  backLink.hidden = false;
}

const picker = document.getElementById('calendar-grid');
if (picker) {
  const byId = id => document.getElementById(id);
  const selected = new Set(), onlineDays = new Set();
  const now = new Date(); now.setHours(12, 0, 0, 0);
  const toKey = d => `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;
  const fromKey = key => new Date(key + 'T12:00:00');
  const today = toKey(now);
  let page = 0, paint = null; // paint: the state set while dragging with mouse or pen
  const makeFormat = () => new Intl.DateTimeFormat(lang === 'de' ? 'de-AT' : 'en-GB', { weekday:'short', day:'numeric', month:'short', year:'numeric' });
  let fmt = makeFormat();
  const create = byId('create-button'), previous = byId('cal-prev'), title = byId('title');
  const make = (tag, props = {}, ...kids) => { const node = document.createElement(tag); for (const [key, value] of Object.entries(props)) key in node ? node[key] = value : node.setAttribute(key, value); node.append(...kids); return node; };
  const sprintf = (text, ...values) => values.reduce((out, value) => out.replace('%s', () => value), text);
  const counted = (n, forms) => n + ' ' + forms[n === 1 ? 0 : 1];
  addEventListener('pointerup', () => { paint = null; });
  function choose(key, on) {
    if (on && (key < today || (!selected.has(key) && selected.size >= 24))) return;
    if (on) selected.add(key); else { selected.delete(key); onlineDays.delete(key); own.delete(key); }
    update();
  }
  function render() {
    const start = new Date(now); start.setDate(start.getDate() - (start.getDay() + 6) % 7 + page * 35);
    const last = new Date(start); last.setDate(last.getDate() + 34);
    const monthName = d => copy.months[d.getMonth()] + ' ' + d.getFullYear();
    byId('cal-month').textContent = monthName(start) === monthName(last) ? monthName(start) : `${monthName(start)} – ${monthName(last)}`;
    previous.disabled = page === 0;
    byId('cal-today').disabled = page === 0; // the first page is the one with today
    picker.replaceChildren();
    copy.weekdays.forEach((name, column) => {
      const head = make('button', { type: 'button', className: 'weekday' }, name);
      head.addEventListener('click', () => {
        const days = [...picker.querySelectorAll('.day:not(:disabled)')].filter(button => (fromKey(button.dataset.day).getDay() + 6) % 7 === column).map(button => button.dataset.day);
        const on = !days.every(day => selected.has(day));
        days.forEach(day => choose(day, on));
      });
      picker.append(head);
    });
    for (let i = 0; i < 35; i++) {
      const date = new Date(start); date.setDate(date.getDate() + i);
      const key = toKey(date);
      const button = make('button', { type: 'button', className: 'day' + (i % 7 > 4 ? ' weekend' : '') + (key === today ? ' today' : ''), disabled: key < today }, String(date.getDate()));
      button.dataset.day = key;
      button.setAttribute('aria-label', fmt.format(date));
      if (date.getDate() === 1 || i === 0) button.append(make('small', {}, copy.shortMonths[date.getMonth()]));
      let dragged = false;
      button.addEventListener('pointerdown', event => { if (event.pointerType === 'touch' || event.button) return; event.preventDefault(); button.focus(); dragged = true; paint = !selected.has(key); choose(key, paint); });
      button.addEventListener('pointerenter', () => { if (paint !== null) choose(key, paint); });
      button.addEventListener('click', event => { const handled = dragged && event.detail; dragged = false; if (!handled) choose(key, !selected.has(key)); });
      picker.append(button);
    }
    mark();
  }
  function mark() {
    const cells = [...picker.querySelectorAll('.day')];
    cells.forEach((button, i) => {
      const on = selected.has(button.dataset.day);
      button.setAttribute('aria-pressed', String(on));
      button.classList.toggle('net', onlineDays.has(button.dataset.day));
      button.classList.toggle('join-left', on && i % 7 > 0 && selected.has(cells[i-1].dataset.day));
      button.classList.toggle('join-right', on && i % 7 < 6 && !!cells[i+1] && selected.has(cells[i+1].dataset.day));
    });
  }
  function chip(key) {
    const date = fromKey(key), full = fmt.format(date), net = onlineDays.has(key);
    const name = make('button', { type: 'button', className: 'chip-remove' }, `${copy.shortDays[date.getDay()]} ${date.getDate()}`);
    name.setAttribute('aria-label', `${copy.remove} ${full}`);
    name.addEventListener('click', () => choose(key, false));
    const ring = make('button', { type: 'button', className: 'chip-ring', title: copy.netDay }, '○');
    ring.dataset.net = key; ring.setAttribute('aria-pressed', String(net)); ring.setAttribute('aria-label', `${full}: ${copy.netDay}`);
    ring.addEventListener('click', () => { net ? onlineDays.delete(key) : onlineDays.add(key); update(); document.querySelector(`[data-net="${key}"]`).focus(); });
    return make('span', { className: 'chip' + (net ? ' net' : '') }, name, ring);
  }

  // --- Times (NP-218): entered once for all days, `own` holds the days that differ. Switched off, nothing of it counts. ---
  const useTimes = byId('use-times'), common = [], own = new Map();
  let openDay = null, dayEditor = null;
  const timesOf = key => own.get(key) || common;
  const optionsOf = key => useTimes.checked && timesOf(key).length ? timesOf(key).map(time => key + 'T' + time) : [key];
  const allOptions = () => [...selected].sort().flatMap(optionsOf);
  const missingTime = () => useTimes.checked && !(selected.size ? [...selected].some(key => timesOf(key).length) : common.length);
  const tooMany = () => useTimes.checked && allOptions().length > 40;
  const translated = (tag, key, props = {}) => { const node = make(tag, props, copy[key]); node.dataset.i18n = key; return node; };
  // A time input without label text in the DOM order would be unusable, so each sits inside its label.
  function timeEditor(list, done) {
    const from = make('input', { type: 'time' }), to = make('input', { type: 'time' }), error = make('p', { className: 'time-error', role: 'alert' });
    const problem = key => { error.textContent = key ? copy[key] : ''; if (key) error.dataset.i18n = key; else delete error.dataset.i18n; return !!key; };
    const add = () => {
      const time = from.value + (to.value ? '/' + to.value : '');
      if (problem(!from.value ? 'timeNoStart' : to.value && to.value <= from.value ? 'timeOrder' : list().includes(time) ? 'timeTwice' : list().length >= 8 ? 'timeTooMany' : '')) { from.focus(); return; }
      from.value = ''; to.value = '';
      done([...list(), time].sort());
    };
    const button = make('button', { type: 'button', className: 'secondary' }, '+', translated('span', 'timeAdd'));
    button.addEventListener('click', add);
    [from, to].forEach(input => {
      input.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); add(); } });
      input.addEventListener('input', () => problem(''));
    });
    const box = make('div', { className: 'time-editor' }, make('label', {}, translated('span', 'timeStart'), from), make('label', {}, translated('span', 'timeEnd'), to), button, error);
    box.addEventListener('pending', () => { problem('timePending'); button.focus(); });
    return box;
  }
  function timeChip(time, where, remove) {
    const cross = make('button', { type: 'button' }, '×');
    cross.setAttribute('aria-label', sprintf(copy.timeRemove, where, timeText(time)));
    cross.addEventListener('click', remove);
    return make('span', { className: 'time-chip' }, timeText(time), cross);
  }
  const setCommon = list => { common.splice(0, common.length, ...list); showCommon(); update(); };
  function showCommon() {
    const on = useTimes.checked, editor = byId('common-editor');
    if (!editor.firstChild) editor.append(timeEditor(() => common, setCommon));
    byId('times-block').hidden = !on;
    editor.querySelectorAll('input').forEach(input => { input.disabled = !on; }); // a hidden half-typed time must not block the form
    byId('common-times').replaceChildren(...common.map(time => timeChip(time, copy.allDays, () => { setCommon(common.filter(other => other !== time)); editor.querySelector('button').focus(); })));
    byId('time-zone-tip').textContent = sprintf(copy.timeZoneTip, zoneName(deviceZone()));
  }
  function dayRow(key) {
    const name = fmt.format(fromKey(key)), list = timesOf(key), open = openDay === key;
    const focusRow = () => document.querySelector(`[data-time-day="${key}"] .time-more`)?.focus();
    const setOwn = next => { if (next.join() === common.join()) own.delete(key); else own.set(key, next); update(); };
    const more = make('button', { type: 'button', className: 'link-button time-more' }, open ? copy.timeDone : copy.timeMore);
    more.setAttribute('aria-label', `${name}: ${more.textContent}`); more.setAttribute('aria-expanded', String(open));
    more.addEventListener('click', () => {
      openDay = open ? null : key; dayEditor = open ? null : timeEditor(() => timesOf(key), setOwn);
      update(); if (open) focusRow(); else dayEditor.querySelector('input').focus();
    });
    const row = make('div', { className: 'time-day' }, chip(key), ...(list.length ? list.map(time => timeChip(time, name, () => { setOwn(list.filter(other => other !== time)); focusRow(); })) : [make('span', { className: 'none' }, copy.noTime)]), more);
    row.dataset.timeDay = key;
    if (own.has(key)) {
      const reset = make('button', { type: 'button', className: 'link-button' }, copy.timeReset);
      reset.setAttribute('aria-label', `${name}: ${copy.timeReset}`);
      reset.addEventListener('click', () => { own.delete(key); update(); focusRow(); });
      row.append(reset);
    }
    if (open) row.append(dayEditor);
    return row;
  }
  useTimes.addEventListener('change', () => { showCommon(); update(); });
  function status() {
    const n = selected.size;
    const missing = [title.value.trim() ? '' : copy.missingTitle, n ? '' : copy.missingDate, missingTime() ? copy.missingTime : ''].filter(Boolean);
    const many = allOptions().length;
    const head = missing.length ? sprintf(copy.stillOpen, [missing.slice(0, -1).join(', '), ...missing.slice(-1)].filter(Boolean).join(` ${copy.and} `)) : copy.allSet;
    const dates = (useTimes.checked ? counted(n, copy.plainDays) + ', ' : '') + counted(many, copy.daysCount) + (onlineDays.size ? ', ' + sprintf(copy.netCount, String(onlineDays.size)) : '');
    byId('create-status').replaceChildren(head, make('small', {}, n ? sprintf(copy.costDates, dates, counted(many, copy.answersCount)) + (tooMany() ? ' · ' + copy.tooManyDates : '') : copy.noDates));
    [[byId('step-what'), !!title.value.trim()], [byId('step-when'), n > 0]].forEach(([step, done]) => { step.classList.toggle('done', done); step.textContent = done ? '✓' : step.dataset.number; });
  }
  function update() {
    const sorted = [...selected].sort();
    byId('date-values').value = JSON.stringify(allOptions());
    byId('online-values').value = JSON.stringify(sorted.filter(key => onlineDays.has(key)));
    create.disabled = sorted.length === 0 || missingTime() || tooMany();
    byId('selected-count').textContent = String(sorted.length);
    byId('empty-dates').hidden = sorted.length !== 0;
    const months = sorted.reduce((map, key) => map.set(key.slice(0, 7), [...(map.get(key.slice(0, 7)) || []), key]), new Map());
    if (!useTimes.checked || !selected.has(openDay)) { openDay = null; dayEditor = null; }
    const focused = dayEditor?.contains(document.activeElement) ? document.activeElement : null; // the editor moves into the new row
    byId('selected-dates').replaceChildren(...[...months.values()].map(keys => useTimes.checked
      ? make('div', {}, make('p', { className: 'times-month' }, copy.months[fromKey(keys[0]).getMonth()]), ...keys.map(dayRow))
      : make('div', { className: 'month-row' },
      make('b', {}, copy.shortMonths[fromKey(keys[0]).getMonth()]), make('div', {}, ...keys.map(chip)))));
    focused?.focus();
    mark(); status(); saveDraft();
  }
  const form = byId('create-form');
  const TEXTS = ['title', 'description', 'location'], SWITCHES = ['allow_maybe', 'allow_online', 'prefer_onsite', 'allow_times'];
  function saveDraft() {
    session.set('noxpoll-draft', {
      texts: Object.fromEntries(TEXTS.map(name => [name, form.elements[name].value])),
      switches: Object.fromEntries(SWITCHES.map(name => [name, form.elements[name].checked])),
      dates: [...selected], online: [...onlineDays], times: common, ownTimes: Object.fromEntries(own), page
    });
  }
  function restoreDraft() {
    const draft = session.get('noxpoll-draft');
    if (!draft) return;
    TEXTS.forEach(name => { if (typeof draft.texts?.[name] === 'string') form.elements[name].value = draft.texts[name]; });
    SWITCHES.forEach(name => { if (typeof draft.switches?.[name] === 'boolean') form.elements[name].checked = draft.switches[name]; });
    (Array.isArray(draft.dates) ? draft.dates : []).filter(key => key >= today).slice(0, 24).forEach(key => selected.add(key));
    (Array.isArray(draft.online) ? draft.online : []).filter(key => selected.has(key)).forEach(key => onlineDays.add(key));
    const times = list => Array.isArray(list) ? list.filter(time => /^\d{2}:\d{2}(\/\d{2}:\d{2})?$/.test(time)).slice(0, 8) : [];
    common.push(...times(draft.times));
    Object.entries(draft.ownTimes || {}).forEach(([key, list]) => { if (selected.has(key)) own.set(key, times(list)); });
    if (Number.isInteger(draft.page) && draft.page > 0) page = draft.page;
  }
  // The server accepts days from this device's current date on; read at submit time, the page may be open for days.
  form.addEventListener('submit', event => {
    // A typed time that was never added would be lost without a word.
    const pending = [...form.querySelectorAll('.time-editor')].find(box => [...box.querySelectorAll('input:not(:disabled)')].some(input => input.value));
    if (pending) { event.preventDefault(); pending.dispatchEvent(new Event('pending')); return; }
    form.elements.today.value = toKey(new Date());
    form.elements.time_zone.value = useTimes.checked ? deviceZone() : '';
  });
  form.addEventListener('input', saveDraft);
  form.addEventListener('change', saveDraft);
  const online = byId('allow-online'), preferRow = byId('prefer-row'), info = byId('prefer-info'), help = byId('prefer-help');
  const showPrefer = () => { preferRow.hidden = !online.checked; if (!online.checked) { help.hidden = true; info.setAttribute('aria-expanded', 'false'); } };
  online.addEventListener('change', showPrefer);
  info.addEventListener('click', () => { help.hidden = !help.hidden; info.setAttribute('aria-expanded', String(!help.hidden)); });
  title.addEventListener('input', status);
  previous.addEventListener('click', () => { page--; render(); if (previous.disabled) byId('cal-next').focus(); saveDraft(); });
  byId('cal-today').addEventListener('click', () => { page = 0; render(); picker.querySelector('.day.today').focus(); saveDraft(); });
  byId('cal-next').addEventListener('click', () => { page++; render(); saveDraft(); });
  document.addEventListener('noxpoll:language', () => { fmt = makeFormat(); render(); showCommon(); update(); });
  restoreDraft(); showPrefer(); render(); showCommon(); update();
}

// Language switch without reload. All texts come from the PHP dictionary through explicit targets.
const menuStatus = document.getElementById('menu-status');
const languageLinks = [...document.querySelectorAll('[data-language-option]')];
const ARRAY_SIZES = { months: 12, weekdays: 7, shortMonths: 12, shortDays: 7, longDays: 7, people: 2, daysCount: 2, answersCount: 2, responses: 2, commentNotes: 2, plainDays: 2, withdrawnCount: 2, newAnswers: 2 };
const REQUIRED_STRINGS = ['copy', 'copied', 'remove', 'noDates', 'languageDe', 'languageEn', 'languageStatus', 'languageError',
  'netDay', 'allSet', 'stillOpen', 'missingTitle', 'missingDate', 'costDates', 'netCount', 'leading', 'tiedMore', 'closedShort', 'previewNote',
  'noneFits', 'canAll', 'canSome', 'ofOnline', 'confirmed', 'openShort', 'netResult', 'cannot', 'otherwise', 'and', 'fillNoOne', 'fillNoMany', 'savedState',
  'mustAttend', 'you', 'openAnswer', 'yesOnline', 'maybeOnline', 'calHint', 'keysHint', 'none', 'results', 'participants', 'yes', 'maybe', 'no', 'save', 'update',
  'hour', 'timeRange', 'timeFrom', 'timeRangeShort', 'timeFromShort', 'noTime', 'noTimeShort', 'timeStart', 'timeEnd', 'timeAdd', 'timeZoneTip', 'timeMore', 'timeDone', 'timeReset',
  'timeRemove', 'allDays', 'missingTime', 'tooManyDates', 'timeNoStart', 'timeOrder', 'timeTooMany', 'timeTwice', 'timePending', 'allTimes', 'allTimesShort', 'allTimesOf', 'zoneNote',
  'bestSix', 'bestSixOnly', 'showAllDates', 'allDates', 'moreDates', 'calTimesHint', 'bestTime', 'liveClosed', 'liveReopened', 'liveDeleted', 'liveOwn', 'reload'];
const isText = value => typeof value === 'string' && value !== '';
function targetKeys() {
  const keys = new Set(REQUIRED_STRINGS);
  document.querySelectorAll('[data-i18n]').forEach(el => keys.add(el.dataset.i18n));
  document.querySelectorAll('[data-i18n-attr]').forEach(el => el.dataset.i18nAttr.split(';').forEach(pair => keys.add(pair.split(':')[1])));
  document.querySelectorAll('[data-date-suffix]').forEach(el => keys.add(el.dataset.dateSuffix));
  if (root.dataset.titleKey) keys.add(root.dataset.titleKey);
  keys.add(root.dataset.descriptionKey);
  return keys;
}
function validate(payload, target) {
  if (!payload || typeof payload !== 'object' || payload.lang !== target || !payload.dict || typeof payload.dict !== 'object') throw new Error('invalid response');
  const dict = payload.dict;
  for (const [key, size] of Object.entries(ARRAY_SIZES)) if (!Array.isArray(dict[key]) || dict[key].length !== size || !dict[key].every(isText)) throw new Error('invalid ' + key);
  for (const key of targetKeys()) if (!(key in ARRAY_SIZES) && !isText(dict[key])) throw new Error('missing ' + key);
  if (!dict.languageStatus.includes('%s')) throw new Error('invalid languageStatus');
  return dict;
}
async function fetchDictionary(target) {
  const controller = new AbortController(); const timer = setTimeout(() => controller.abort(), 8000);
  try {
    const response = await fetch('/?i18n=1&lang=' + target, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
    if (!response.ok) throw new Error('HTTP ' + response.status);
    return validate(await response.json(), target);
  } finally { clearTimeout(timer); }
}
const formatCount = (n, forms) => n + ' ' + (n === 1 ? forms[0] : forms[1]);
function formatDate(key, dict) {
  const [y, m, d] = key.slice(0, 10).split('-').map(Number);
  return dict.shortDays[new Date(Date.UTC(y, m - 1, d, 12)).getUTCDay()] + ', ' + d + '. ' + dict.shortMonths[m - 1] + ' ' + y + (document.querySelector('.with-times') ? ', ' + timeText(key.slice(11), false, dict) : '');
}
function withLanguage(href, target) {
  const url = new URL(href, location.href);
  // Poll links carry the language as a parameter, every other page has one address per language.
  if (isPollPath(url.pathname)) url.searchParams.set('lang', target);
  else { url.pathname = url.pathname.replace(/^\/(?:(?:de|en)(?:\/|$))?/, `/${target}/`); url.searchParams.delete('lang'); }
  return url.pathname + url.search + url.hash;
}
function applyLanguage(dict, target) {
  document.querySelectorAll('[data-i18n]').forEach(el => { el.textContent = dict[el.dataset.i18n]; });
  document.querySelectorAll('[data-i18n-attr]').forEach(el => el.dataset.i18nAttr.split(';').forEach(pair => { const [attr, key] = pair.split(':'); el.setAttribute(attr, dict[key]); }));
  document.querySelectorAll('[data-count]').forEach(el => { el.textContent = formatCount(Number(el.dataset.count), dict[el.dataset.forms]); });
  document.querySelectorAll('[data-date]').forEach(el => {
    const label = formatDate(el.dataset.date, dict);
    if (el.dataset.dateAttr) el.setAttribute(el.dataset.dateAttr, label + ' · ' + dict[el.dataset.dateSuffix]); else el.textContent = label;
  });
  document.querySelectorAll('[data-lang-href]').forEach(el => el.setAttribute('href', withLanguage(el.getAttribute('href'), target)));
  languageLinks.forEach(link => { const active = link.dataset.languageOption === target; link.classList.toggle('active', active); if (active) link.setAttribute('aria-current', 'true'); else link.removeAttribute('aria-current'); });
  if (root.dataset.titleKey) document.title = root.dataset.titlePrefix + dict[root.dataset.titleKey];
  document.querySelector('meta[name="description"]').content = dict[root.dataset.descriptionKey];
  root.lang = target; document.body.dataset.lang = target; lang = target; copy = dict;
  // Browsers share the canonical address instead of the one in the address bar.
  const canonical = document.querySelector('link[rel=canonical]'), address = document.querySelector(`link[hreflang=${target}]`);
  if (canonical && address) canonical.href = document.querySelector('meta[property="og:url"]').content = address.href;
  history.replaceState(history.state, '', withLanguage(location.href, target));
  document.dispatchEvent(new CustomEvent('noxpoll:language'));
  setStatus(dict.languageStatus.replace('%s', dict[target === 'de' ? 'languageDe' : 'languageEn']), false);
}
function setStatus(text, isError) { menuStatus.textContent = text; if (isError) menuStatus.dataset.state = 'error'; else delete menuStatus.dataset.state; }
let wantedLang = lang, switching = false;
async function requestLanguage(target) {
  wantedLang = target;
  if (switching) return;
  switching = true; menu.setAttribute('aria-busy', 'true');
  try {
    // Requests run one after another so the server stores the language that is shown last.
    while (wantedLang !== lang) {
      const target = wantedLang;
      try { applyLanguage(await fetchDictionary(target), target); }
      catch { wantedLang = lang; setStatus(copy.languageError, true); }
    }
  } finally { switching = false; menu.removeAttribute('aria-busy'); }
}
// Only pages with unsaved input switch in place; information and error pages follow the plain link.
if (viewing === 'create' || isPollPath(location.pathname)) languageLinks.forEach(link => link.addEventListener('click', event => {
  if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || typeof fetch !== 'function') return;
  event.preventDefault(); requestLanguage(link.dataset.languageOption);
}));
