'use strict';
const root = document.documentElement;
const dictionaryElement = document.getElementById('ui-dictionary');
let copy = dictionaryElement ? JSON.parse(dictionaryElement.textContent) : {};
let lang = document.body.dataset.lang === 'en' ? 'en' : 'de';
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
  try { await navigator.clipboard.writeText(input.value); icon.textContent = '✓'; label.textContent = copy.copied; setTimeout(() => { icon.textContent = '⧉'; label.textContent = copy.copy; }, 2000); } catch { input.select(); }
}));

const picker = document.getElementById('calendar-grid');
if (picker) {
  const selected = new Set();
  const now = new Date();
  const today = `${now.getFullYear()}-${String(now.getMonth()+1).padStart(2,'0')}-${String(now.getDate()).padStart(2,'0')}`;
  let year = now.getFullYear(), month = now.getMonth();
  const selectedDates = document.getElementById('selected-dates');
  const input = document.getElementById('date-values');
  const create = document.getElementById('create-button');
  const previous = document.getElementById('cal-prev');
  const label = document.getElementById('cal-month');
  const makeFormat = () => new Intl.DateTimeFormat(lang === 'de' ? 'de-AT' : 'en-GB', { weekday:'short', day:'numeric', month:'short', year:'numeric' });
  let fmt = makeFormat();
  function toKey(y,m,d) { return `${y}-${String(m+1).padStart(2,'0')}-${String(d).padStart(2,'0')}`; }
  function updateSelected() {
    const sorted = [...selected].sort(); input.value = JSON.stringify(sorted); create.disabled = sorted.length === 0;
    document.getElementById('selected-count').textContent = String(sorted.length);
    document.getElementById('empty-dates').hidden = sorted.length !== 0;
    selectedDates.replaceChildren();
    sorted.forEach(key => { const chip = document.createElement('span'); chip.className='chip';
      const txt = document.createElement('span'); const [y,m,d] = key.split('-').map(Number); txt.textContent = fmt.format(new Date(y,m-1,d));
      const remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '×'; remove.setAttribute('aria-label', `${copy.remove} ${txt.textContent}`);
      remove.addEventListener('click', () => { selected.delete(key); updateSelected(); render(); }); chip.append(txt,remove); selectedDates.append(chip);
    });
  }
  function render() {
    label.textContent = `${copy.months[month]} ${year}`;
    previous.disabled = year === now.getFullYear() && month === now.getMonth();
    picker.replaceChildren();
    copy.weekdays.forEach(day => { const span = document.createElement('span'); span.className='weekday'; span.textContent=day; picker.append(span); });
    const first = (new Date(year,month,1).getDay() + 6) % 7;
    for(let i=0;i<first;i++) picker.append(document.createElement('span'));
    const days = new Date(year,month+1,0).getDate();
    for(let day=1;day<=days;day++) {
      const key = toKey(year,month,day);
      const button = document.createElement('button'); button.type='button'; button.className='day'+(key===today?' today':''); button.textContent=String(day); button.disabled=key<today;
      button.setAttribute('aria-pressed',String(selected.has(key)));
      button.setAttribute('aria-label',fmt.format(new Date(year,month,day)));
      button.addEventListener('click',()=>{ if(selected.has(key)) selected.delete(key); else if(selected.size<24) selected.add(key); updateSelected(); render(); });
      picker.append(button);
    }
  }
  previous.addEventListener('click', () => { month--; if(month<0){month=11;year--;} render(); });
  document.getElementById('cal-next').addEventListener('click', () => { month++; if(month>11){month=0;year++;} render(); });
  document.addEventListener('noxpoll:language', () => { fmt = makeFormat(); updateSelected(); render(); });
  updateSelected(); render();
}

// Language switch without reload. All texts come from the PHP dictionary through explicit targets.
const menuStatus = document.getElementById('menu-status');
const languageLinks = [...document.querySelectorAll('[data-language-option]')];
const ARRAY_SIZES = { months: 12, weekdays: 7, shortMonths: 12, shortDays: 7, people: 2, daysCount: 2 };
const REQUIRED_STRINGS = ['copy', 'copied', 'remove', 'noDates', 'languageDe', 'languageEn', 'languageStatus', 'languageError'];
const isText = value => typeof value === 'string' && value !== '';
function targetKeys() {
  const keys = new Set(REQUIRED_STRINGS);
  document.querySelectorAll('[data-i18n]').forEach(el => keys.add(el.dataset.i18n));
  document.querySelectorAll('[data-i18n-attr]').forEach(el => el.dataset.i18nAttr.split(';').forEach(pair => keys.add(pair.split(':')[1])));
  document.querySelectorAll('[data-date-suffix]').forEach(el => keys.add(el.dataset.dateSuffix));
  if (root.dataset.titleKey) keys.add(root.dataset.titleKey);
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
  const [y, m, d] = key.split('-').map(Number);
  return dict.shortDays[new Date(Date.UTC(y, m - 1, d, 12)).getUTCDay()] + ', ' + d + '. ' + dict.shortMonths[m - 1] + ' ' + y;
}
function withLanguage(href, target) {
  const url = new URL(href, location.href); url.searchParams.set('lang', target); return url.pathname + url.search + url.hash;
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
  root.lang = target; document.body.dataset.lang = target; lang = target; copy = dict;
  const url = new URL(location.href); url.searchParams.set('lang', target);
  history.replaceState(history.state, '', url.pathname + url.search + url.hash);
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
languageLinks.forEach(link => link.addEventListener('click', event => {
  if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || typeof fetch !== 'function') return;
  event.preventDefault(); requestLanguage(link.dataset.languageOption);
}));
