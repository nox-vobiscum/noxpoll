'use strict';
// Poll page enhancement. The server renders a working form and results; this adds the live preview, views,
// attendance filter and table interaction. Uses `copy` and `lang` from app.js and rankDates() from rank.js.
(() => {
  const dataElement = document.getElementById('poll-data');
  if (!dataElement) return;
  const data = JSON.parse(dataElement.textContent);
  const { dates, settings, closed } = data;
  const $ = id => document.getElementById(id);
  const form = $('vote-form');
  const board = document.querySelector('.board');
  const rows = new Map([...document.querySelectorAll('.vote-row')].map(row => [row.dataset.day, row]));
  const own = data.voters.find(voter => voter.own) || null;
  const others = data.voters.filter(voter => !voter.own);
  // Host only: a way to try out who has to attend. Never stored, never seen by anyone else.
  // While the host can still answer, their own row is the live draft and not selectable.
  const candidates = !data.host ? [] : form ? others : data.voters;
  const required = new Set();
  let view = 'date';
  const el = (tag, attrs = {}, ...kids) => {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs)) if (value !== null && value !== false) node.setAttribute(key, value === true ? '' : value);
    node.append(...kids.filter(kid => kid !== null && kid !== false && kid !== ''));
    return node;
  };
  const sprintf = (text, ...values) => values.reduce((out, value) => out.replace('%s', () => value), text);
  const counted = (count, forms) => count + ' ' + forms[count === 1 ? 0 : 1];
  const joined = items => items.length < 2 ? (items[0] || '') : items.slice(0, -1).join(', ') + ' ' + copy.and + ' ' + items[items.length - 1];
  const parts = key => { const [y, m, d] = key.split('-').map(Number); return { y, m, d, w: new Date(Date.UTC(y, m - 1, d, 12)).getUTCDay() }; };
  const shortDate = key => { const p = parts(key); return `${copy.shortDays[p.w]}, ${p.d}. ${copy.shortMonths[p.m - 1]}`; };
  const longDate = key => { const p = parts(key); return `${copy.longDays[p.w]}, ${p.d}. ${copy.months[p.m - 1]}`; };
  const SIGNS = { yes: '✓', 'yes-online': '○', maybe: '?', 'maybe-online': '○?', no: '×', '': '·' };
  const KEYS = { yes: 'yes', 'yes-online': 'yesOnline', maybe: 'maybe', 'maybe-online': 'maybeOnline', no: 'no', '': 'openAnswer' };
  const isNet = date => settings.onlineDays.includes(date);

  // --- The visitor's own selection lives in the form itself ---
  const radios = date => [...rows.get(date).querySelectorAll('input[type=radio]')];
  const onlineBox = date => rows.get(date).querySelector('input[name^="online["]');
  const choice = date => radios(date).find(input => input.checked)?.value || '';
  function draft() {
    if (!form) return own;
    const votes = {}, online = [];
    dates.forEach(date => { votes[date] = choice(date); if (onlineBox(date)?.checked) online.push(date); });
    return { name: $('name').value || copy.you, votes, online, comment: $('comment').value.trim(), own: true };
  }
  const answered = () => form ? dates.filter(date => choice(date)).length : 0;
  function isSaved() {
    if (!own) return false;
    const mine = draft();
    return $('name').value === own.name && mine.comment === own.comment
      && dates.every(date => mine.votes[date] === (own.votes[date] || '') && mine.online.includes(date) === (own.online.includes(date) && !isNet(date) && settings.allowOnline));
  }
  const dirty = () => !!form && (own ? !isSaved() : answered() > 0);
  const currentVoters = () => dirty() ? [...others, draft()] : data.voters;
  const rank = voters => rankDates(dates, voters, settings, voters.map((voter, i) => required.has(voter) ? i : -1).filter(i => i >= 0));

  function renderVerdict(voters, result) {
    const box = $('verdict');
    if (!voters.length) {
      box.dataset.tone = ''; box.classList.remove('draft');
      box.replaceChildren(closed ? el('p', { class: 'verdict-note' }, copy.closedShort) : '', el('p', { class: 'verdict-empty' }, copy.none));
      return;
    }
    const top = result.ranked[0], tie = result.winners.length > 1, gap = top.no > 0, preview = dirty();
    // Open answers are neither a yes nor a "No". Equal favourites can differ in yes and in open answers.
    const favourites = result.ranked.slice(0, result.winners.length);
    const confirmed = favourites.map(day => day.can), unanswered = favourites.map(day => voters.length - day.total);
    const least = Math.min(...confirmed), open = Math.max(...unanswered);
    let text = gap && !result.ranked.some(day => !day.no) ? copy.noneFits + ' ' : '';
    if (open) text += sprintf(least !== Math.max(...confirmed) ? copy.confirmedMin : copy.confirmed, least, voters.length);
    else text += gap ? sprintf(copy.canSome, top.can, voters.length) : sprintf(copy.canAll, voters.length);
    text += !tie && top.net ? copy.netResult : !tie && top.online ? sprintf(copy.ofOnline, top.online) : '.';
    if (open) text += ' ' + sprintf(Math.min(...unanswered) !== open ? copy.openMax : copy.openShort, open) + '.';
    const lead = closed ? copy.closedShort : tie ? copy.tie : copy.leading;
    const dots = tie ? null : el('span', { class: 'dots', 'aria-hidden': 'true' }, ...voters.map(voter => {
      const kind = answerKind(voter, top.date, settings);
      return kind ? el('i', { class: kind, title: `${voter.name}: ${copy[KEYS[kind]]}` }) : null;
    }));
    const extra = [];
    if (!tie && gap) extra.push(sprintf(copy.cannot, joined(top.names.no)));
    const rest = result.ranked.filter(day => !result.winners.includes(day.date)).slice(0, 2);
    if (rest.length) extra.push(sprintf(copy.otherwise, rest.map(day => `${shortDate(day.date)} ${day.can}/${voters.length}` + (voters.length > day.total ? ', ' + sprintf(copy.openShort, voters.length - day.total) : '')).join(' · ')));
    const comments = voters.filter(voter => voter.comment).length;
    box.dataset.tone = gap ? 'gap' : 'fits';
    box.classList.toggle('draft', preview);
    box.replaceChildren(
      el('p', { class: 'verdict-note' }, `${lead} · ${preview ? copy.previewNote : counted(data.voters.length, copy.responses)}`),
      el('p', { class: 'verdict-headline' }, el('strong', {}, tie ? joined(result.winners.map(shortDate)) : longDate(top.date)), ' ', el('span', {}, text), dots ? ' ' : '', dots),
      el('p', { class: 'verdict-sub' }, extra.join(' '), comments ? el('strong', {}, ` · ${counted(comments, copy.commentNotes)}`) : null));
  }

  function renderRows(result) {
    if (!form) return;
    const mine = draft(), preview = dirty();
    result.days.forEach(day => {
      const row = rows.get(day.date);
      row.classList.toggle('best', result.winners.includes(day.date) && day.total > 0);
      row.classList.toggle('out', day.missing > 0);
      row.querySelector('.count').textContent = `${day.can}/${day.total}`;
      const ownKind = answerKind(mine, day.date, settings).replace('maybe-online', 'maybe');
      row.querySelector('.bar').replaceChildren(...[['yes', day.yes], ['yes-online', day.yesOnline], ['maybe', day.maybe], ['no', day.no]].filter(([, n]) => n).map(([kind, n]) => {
        const segment = el('span', { class: kind + (preview && ownKind === kind ? ' mine' : '') });
        segment.style.flex = `${n} 0 0`;
        return segment;
      }));
    });
  }

  // Rows keep their place while answering; they are re-ordered on view or filter changes.
  function orderRows() {
    if (!form) return;
    const order = view === 'best' ? rank(data.voters).ranked.map(day => day.date) : dates;
    order.forEach(date => $('vote-rows').append(rows.get(date)));
  }

  function renderMatrix(result) {
    const list = form ? [draft(), ...others] : data.voters;
    if (!list.length) return;
    const win = date => result.winners.includes(date) && result.days.some(day => day.total) ? 'win' : null;
    const head = el('tr', {}, el('th', { scope: 'col' }, el('span', { class: 'sr-only' }, copy.participants)), ...dates.map(date => {
      const p = parts(date);
      return el('th', { scope: 'col', 'data-day': date, class: win(date) }, copy.shortDays[p.w], el('small', {}, `${p.d}.${p.m}.${isNet(date) ? ' ○' : ''}`));
    }));
    const body = list.map(voter => {
      const me = form && voter.own;
      let name = me ? copy.you : voter.name;
      if (!me && data.host) {
        name = el('button', { type: 'button', 'data-voter': candidates.indexOf(voter), 'aria-pressed': String(required.has(voter)), title: `${voter.name} – ${copy.mustAttend}` }, (required.has(voter) ? '★ ' : '') + voter.name);
        name.addEventListener('click', () => toggleRequired(voter));
      }
      return el('tr', { class: me ? 'me' : required.has(voter) ? 'required' : null }, el('th', { scope: 'row', title: me ? null : voter.name }, name), ...dates.map(date => {
        const kind = answerKind(voter, date, settings);
        return el('td', { 'data-day': date, class: win(date) }, el('span', { class: `tile ${kind}`, title: `${me ? copy.you : voter.name}, ${shortDate(date)}: ${copy[KEYS[kind]]}` },
          el('span', { 'aria-hidden': 'true' }, SIGNS[kind]), el('span', { class: 'sr-only' }, copy[KEYS[kind]])));
      }));
    });
    const matrix = $('matrix'), left = matrix.scrollLeft, top = matrix.scrollTop;
    matrix.hidden = false;
    matrix.replaceChildren(el('table', { class: 'results-matrix' },
      el('caption', { class: 'sr-only' }, `${copy.results} — ${document.querySelector('.poll-title-row h1').textContent}`),
      el('thead', {}, head), el('tbody', {}, ...body)));
    matrix.scrollLeft = left; matrix.scrollTop = top;
  }

  function renderComments() {
    const list = (form ? [draft(), ...others] : data.voters).filter(voter => voter.comment);
    $('comments').replaceChildren(...list.map(voter => el('p', {}, el('b', {}, form && voter.own ? copy.you : voter.name), ' ' + voter.comment)));
  }

  function renderRequired() {
    if (!form) return;
    if (!data.host) return;
    $('required-chips').replaceChildren(...candidates.map(voter => {
      const chip = el('button', { type: 'button', 'data-voter': candidates.indexOf(voter), 'aria-pressed': String(required.has(voter)) }, voter.name);
      chip.addEventListener('click', () => toggleRequired(voter));
      return chip;
    }));
  }

  // --- Calendar view ---
  function cycle(date) {
    const steps = ['', 'yes', ...(settings.allowOnline && !isNet(date) ? ['online'] : []), ...(settings.allowMaybe ? ['maybe'] : []), 'no'];
    const current = onlineBox(date)?.checked && choice(date) === 'yes' ? 'online' : choice(date);
    const next = steps[(steps.indexOf(current) + 1) % steps.length];
    radios(date).forEach(input => { input.checked = input.value === (next === 'online' ? 'yes' : next); });
    if (onlineBox(date)) onlineBox(date).checked = next === 'online';
    changed();
  }
  function renderCalendar(result) {
    const calendar = $('vote-calendar');
    if (!form || view !== 'cal') return;
    const monday = key => { const p = parts(key); return Date.UTC(p.y, p.m - 1, p.d - (p.w + 6) % 7, 12); };
    const grid = el('div', { class: 'poll-calendar' }, ...copy.weekdays.map(day => el('span', {}, day)));
    [...new Set(dates.map(monday))].forEach(start => {
      for (let n = 0; n < 7; n++) {
        const day = new Date(start + n * 86400000), date = day.toISOString().slice(0, 10);
        const info = result.days.find(entry => entry.date === date);
        if (!info) { grid.append(el('span', {}, String(day.getUTCDate()))); continue; }
        const kind = answerKind(draft(), date, settings);
        const button = el('button', { type: 'button', 'data-day': date, class: `${kind}${result.winners.includes(date) ? ' best' : ''}`, 'aria-label': `${shortDate(date)}: ${info.can}/${info.total}, ${copy[KEYS[kind]]}` },
          `${day.getUTCDate()}.${day.getUTCMonth() + 1}.${isNet(date) ? ' ○' : ''}`, el('b', {}, `${info.can}/${info.total} ${kind ? SIGNS[kind] : ''}`));
        button.addEventListener('click', () => { cycle(date); $('vote-calendar').querySelector(`button[data-day="${date}"]`).focus(); });
        grid.append(button);
      }
    });
    calendar.replaceChildren(grid, el('p', { class: 'tip' }, copy.calHint));
  }

  function renderActions() {
    if (!form) return;
    const done = answered(), open = dates.length - done, fill = $('fill-no');
    fill.hidden = done === 0 || open === 0;
    fill.textContent = open === 1 ? copy.fillNoOne : sprintf(copy.fillNoMany, open);
    $('save-button').querySelector('span').textContent = own ? (isSaved() ? copy.savedState : copy.update) : copy.save;
    $('vote-rows').title = copy.keysHint;
    document.querySelectorAll('[data-short-date]').forEach(node => { node.textContent = shortDate(node.dataset.shortDate); });
  }

  function render() {
    const voters = currentVoters(), result = rank(voters);
    renderVerdict(voters, result); renderRows(result); renderMatrix(result); renderComments(); renderRequired(); renderCalendar(result); renderActions();
    if (!form) document.querySelectorAll('[data-short-date]').forEach(node => { node.textContent = shortDate(node.dataset.shortDate); });
  }
  // What is typed but not saved yet stays in this tab, so leaving the page does not lose it.
  const draftKey = 'noxpoll-vote:' + location.pathname;
  const fields = () => ({ name: $('name').value, comment: $('comment').value,
    votes: dates.map(choice), online: dates.map(date => !!onlineBox(date) && !onlineBox(date).disabled && onlineBox(date).checked) });
  let loaded = '';
  function keep() {
    if (!form) return;
    $('draft-offer').hidden = true; // editing on replaces an older draft that was only offered
    const now = fields();
    if (JSON.stringify(now) === loaded) session.remove(draftKey); else session.set(draftKey, { base: data.base, dates, ...now });
  }
  function apply(stored) {
    if (typeof stored.name === 'string') $('name').value = stored.name;
    if (typeof stored.comment === 'string') $('comment').value = stored.comment;
    dates.forEach((date, i) => {
      radios(date).forEach(input => { input.checked = input.value === stored.votes?.[i]; });
      const box = onlineBox(date);
      if (box && !box.disabled) box.checked = stored.online?.[i] === true;
    });
  }
  function restore() {
    if (!form) return;
    loaded = JSON.stringify(fields());
    // Drop the draft only if this tab sent it and the redirect of that submission confirms it.
    if (location.hash === '#stored') {
      if (session.get(draftKey)?.sent) session.remove(draftKey);
      history.replaceState(history.state, '', location.pathname + location.search);
    }
    const stored = session.get(draftKey);
    if (!stored || JSON.stringify(stored.dates) !== JSON.stringify(dates)) return;
    const { base, sent, dates: _, ...values } = stored;
    if (JSON.stringify(values) === loaded) { session.remove(draftKey); return; }
    if (base === data.base) { apply(stored); return; }
    // Another voter identity or a newer stored answer: the server's values stay until the visitor decides.
    $('draft-offer').hidden = false;
    $('draft-restore').addEventListener('click', () => { apply(stored); changed(); $('name').focus(); });
    $('draft-discard').addEventListener('click', () => { session.remove(draftKey); $('draft-offer').hidden = true; $('name').focus(); });
  }
  const remember = () => form?.querySelectorAll('input[type=radio]').forEach(input => { input.dataset.was = input.checked ? '1' : ''; });
  function changed() { remember(); render(); keep(); }
  function reorder(after) {
    const apply = () => { orderRows(); render(); after?.(); };
    if (!document.startViewTransition || !form) return apply();
    rows.forEach((row, date) => { row.style.viewTransitionName = 'day-' + date; });
    const transition = document.startViewTransition(apply);
    transition.ready.catch(() => {}); // a newer change skips the running animation; the update still happens
    transition.finished.finally(() => rows.forEach(row => { row.style.viewTransitionName = ''; }));
  }
  function toggleRequired(voter) {
    const list = document.activeElement?.closest('#required-chips, #matrix')?.id;
    required.has(voter) ? required.delete(voter) : required.add(voter);
    reorder(list && (() => $(list).querySelector(`[data-voter="${candidates.indexOf(voter)}"]`)?.focus({ preventScroll: true })));
  }

  if (form) {
    // "Online only" says how, "If needed" says whether: they combine, "No" excludes it.
    rows.forEach((row, date) => {
      radios(date).forEach(input => input.addEventListener('click', () => {
        if (input.dataset.was) input.checked = false; // a second click takes the answer back
        const box = onlineBox(date);
        if (box && !['yes', 'maybe'].includes(choice(date))) box.checked = false;
        changed();
      }));
      onlineBox(date)?.addEventListener('change', event => {
        if (event.target.checked && !['yes', 'maybe'].includes(choice(date))) radios(date).forEach(input => { input.checked = input.value === 'yes'; });
        changed();
      });
    });
    $('vote-rows').addEventListener('keydown', event => {
      const value = { j: 'yes', w: 'maybe', n: 'no', o: 'online' }[event.key.toLowerCase()], row = event.target.closest('.vote-row');
      if (!value || !row || event.ctrlKey || event.metaKey || event.altKey) return;
      const date = row.dataset.day;
      if (value === 'online') { if (onlineBox(date)) { event.preventDefault(); onlineBox(date).click(); } return; }
      const input = radios(date).find(radio => radio.value === value);
      if (!input) return;
      event.preventDefault();
      if (!input.checked) input.click();
      row.nextElementSibling?.querySelector('input[type=radio]')?.focus();
    });
    $('name').addEventListener('input', () => { render(); keep(); });
    $('comment').addEventListener('input', () => { render(); keep(); });
    form.addEventListener('submit', () => {
      const stored = session.get(draftKey);
      if (!stored) return;
      const { base, sent, dates: _, ...values } = stored; // an offered older draft is not what is being sent
      if (JSON.stringify(values) === JSON.stringify(fields())) session.set(draftKey, { ...stored, sent: true });
    });
    $('fill-no').addEventListener('click', () => { dates.forEach(date => { if (!choice(date)) radios(date).forEach(input => { input.checked = input.value === 'no'; }); }); changed(); });
    const setView = next => {
      view = next;
      document.querySelectorAll('[data-view]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.view === view)));
      $('vote-rows').hidden = view === 'cal'; form.querySelector('.answer-head').hidden = view === 'cal'; $('vote-calendar').hidden = view !== 'cal';
      orderRows(); render();
    };
    document.querySelectorAll('[data-view]').forEach(button => button.addEventListener('click', () => setView(button.dataset.view)));
    // Required radios cannot be focused while the calendar hides them.
    $('save-button').addEventListener('click', () => { if (view === 'cal' && answered() < dates.length) setView('date'); });
    $('views').hidden = false;
    if (candidates.length) {
      $('required-toggle').hidden = false;
      $('required-toggle').addEventListener('click', () => {
        const open = $('required-chips').hidden;
        $('required-chips').hidden = !open;
        $('required-toggle').setAttribute('aria-expanded', String(open));
        $('required-toggle').lastElementChild.textContent = open ? '▴' : '▾';
      });
    }
  }

  // Without JavaScript the same code stands in the box above the form.
  $('code-dialog')?.showModal();

  // A withdrawn answer must not come back as an offered draft.
  document.querySelector('.withdraw form')?.addEventListener('submit', () => session.remove(draftKey));

  if (candidates.length) $('must-hint').hidden = false; // also after closing, when there is no form

  // Pointing at a date lights it up in the list and in the table.
  const light = date => board.querySelectorAll('.vote-row[data-day], td[data-day], th[data-day]').forEach(node => node.classList.toggle('hot', node.dataset.day === date));
  board.addEventListener('pointerover', event => { const at = event.target.closest('[data-day]'); if (at) light(at.dataset.day); });
  board.addEventListener('pointerleave', () => light(null));

  document.addEventListener('noxpoll:language', render);
  restore();
  remember();
  render();
})();
