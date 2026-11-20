'use strict';
const root = document.documentElement;
const dictionaryElement = document.getElementById('ui-dictionary');
const copy = dictionaryElement ? JSON.parse(dictionaryElement.textContent) : {};
const lang = document.body.dataset.lang === 'en' ? 'en' : 'de';
const menuButton = document.getElementById('menu-button');
const menu = document.getElementById('menu');
function setMenu(open) { menu.hidden = !open; menuButton.setAttribute('aria-expanded', String(open)); if (!open && menu.contains(document.activeElement)) menuButton.focus(); }
menuButton.addEventListener('click', () => setMenu(menu.hidden));
document.addEventListener('click', (e) => { if (!menu.hidden && !e.target.closest('.menu-wrap')) setMenu(false); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !menu.hidden) { setMenu(false); menuButton.focus(); } });
const allowedThemes = ['system', 'light', 'dark'];
function setTheme(theme) { if (!allowedThemes.includes(theme)) return; root.dataset.theme = theme; localStorage.setItem('noxpoll-theme', theme); document.querySelectorAll('[data-theme-option]').forEach(el => el.classList.toggle('active', el.dataset.themeOption === theme)); }
setTheme(allowedThemes.includes(localStorage.getItem('noxpoll-theme')) ? localStorage.getItem('noxpoll-theme') : 'system');
document.querySelectorAll('[data-theme-option]').forEach(btn => btn.addEventListener('click', () => setTheme(btn.dataset.themeOption)));
document.querySelectorAll('.menu-row a').forEach(a => a.classList.toggle('active', a.lang === lang));
document.querySelectorAll('.copy-btn').forEach(button => button.addEventListener('click', async () => { const input = button.parentElement.querySelector('input'); try { await navigator.clipboard.writeText(input.value); button.textContent = '✓ ' + copy.copied; setTimeout(() => { button.textContent = '⧉ ' + (lang === 'de' ? 'Kopieren' : 'Copy'); }, 2000); } catch { input.select(); } }));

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
  const fmt = new Intl.DateTimeFormat(lang === 'de' ? 'de-AT' : 'en-GB', { weekday:'short', day:'numeric', month:'short', year:'numeric' });
  function toKey(y,m,d) { return `${y}-${String(m+1).padStart(2,'0')}-${String(d).padStart(2,'0')}`; }
  function updateSelected() {
    const sorted = [...selected].sort(); input.value = JSON.stringify(sorted); create.disabled = sorted.length === 0;
    document.getElementById('selected-count').textContent = String(sorted.length);
    document.getElementById('empty-dates').hidden = sorted.length !== 0;
    selectedDates.replaceChildren();
    sorted.forEach(key => { const chip = document.createElement('span'); chip.className='chip';
      const txt = document.createElement('span'); const [y,m,d] = key.split('-').map(Number); txt.textContent = fmt.format(new Date(y,m-1,d));
      const remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '×'; remove.setAttribute('aria-label', `${lang === 'de' ? 'Entfernen' : 'Remove'} ${txt.textContent}`);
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
  updateSelected(); render();
}
