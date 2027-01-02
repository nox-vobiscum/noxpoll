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
  let others = data.voters.filter(voter => !voter.own);
  // Host only: a way to try out who has to attend. Never stored, never seen by anyone else.
  // While the host can still answer, their own row is the live draft and not selectable.
  const candidatesNow = () => !data.host ? [] : form ? others : data.voters;
  let candidates = candidatesNow();
  const required = new Set();
  let view = 'date';
  // A date is a day or, in a poll with times, a day with its time; a plain day then means "no set time".
  const times = dates.some(key => key.length > 10), dayOf = key => key.slice(0, 10), timeOf = key => key.slice(11);
  const days = [...new Set(dates.map(dayOf))], datesOf = day => dates.filter(key => dayOf(key) === day);
  let calendarDay = null, allColumns = false;
  const el = (tag, attrs = {}, ...kids) => {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs)) if (value !== null && value !== false) node.setAttribute(key, value === true ? '' : value);
    node.append(...kids.filter(kid => kid !== null && kid !== false && kid !== ''));
    return node;
  };
  const sprintf = (text, ...values) => values.reduce((out, value) => out.replace('%s', () => value), text);
  const counted = (count, forms) => count + ' ' + forms[count === 1 ? 0 : 1];
  const joined = items => items.length < 2 ? (items[0] || '') : items.slice(0, -1).join(', ') + ' ' + copy.and + ' ' + items[items.length - 1];
  const parts = key => { const [y, m, d] = key.slice(0, 10).split('-').map(Number); return { y, m, d, w: new Date(Date.UTC(y, m - 1, d, 12)).getUTCDay() }; };
  const shortDay = key => { const p = parts(key); return `${copy.shortDays[p.w]}, ${p.d}. ${copy.shortMonths[p.m - 1]}`; };
  const shortDate = key => shortDay(key) + (times ? ', ' + timeText(timeOf(key)) : '');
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

  // One favourite only, on a tie the earliest; details behind the chevron stay open while answering.
  let opened = false;
  function renderVerdict(voters, result) {
    const box = $('verdict');
    if (!voters.length) {
      box.dataset.tone = ''; box.classList.remove('draft');
      box.replaceChildren(closed ? el('p', { class: 'verdict-note' }, copy.closedShort) : '', el('p', { class: 'verdict-empty' }, copy.none));
      return;
    }
    const top = result.ranked[0], gap = top.no > 0, preview = dirty(), open = voters.length - top.total, equal = result.winners.length - 1;
    // Open answers are neither a yes nor a "No".
    let text = gap && !result.ranked.some(day => !day.no) ? copy.noneFits + ' ' : '';
    text += open ? sprintf(copy.confirmed, top.can, voters.length) : gap ? sprintf(copy.canSome, top.can, voters.length) : sprintf(copy.canAll, voters.length);
    text += top.net ? copy.netResult : top.online ? sprintf(copy.ofOnline, top.online) : '.';
    if (open) text += ' ' + sprintf(copy.openShort, open) + '.';
    if (gap) text += ' ' + sprintf(copy.cannot, joined(top.names.no));
    const dots = el('span', { class: 'dots', 'aria-hidden': 'true' }, ...voters.map(voter => {
      const kind = answerKind(voter, top.date, settings);
      return kind ? el('i', { class: kind, title: `${voter.name}: ${copy[KEYS[kind]]}` }) : null;
    }));
    const later = result.ranked.slice(1), rest = times && dates.length > 10 ? later.slice(0, 5) : later, comments = voters.filter(voter => voter.comment).length;
    const item = day => el('li', { class: result.winners.includes(day.date) && 'equal' }, el('span', {}, shortDate(day.date)), ' ',
      el('b', {}, `${day.can}/${voters.length}` + (voters.length > day.total ? ', ' + sprintf(copy.openShort, voters.length - day.total) : '')));
    box.dataset.tone = gap ? 'gap' : 'fits';
    box.classList.toggle('draft', preview);
    const details = el('details', { class: 'verdict-fold', open: opened },
      el('summary', {},
        el('span', { class: 'verdict-note' }, `${closed ? copy.closedShort : copy.leading} · ${preview ? copy.previewNote : counted(data.voters.length, copy.responses)}`),
        el('span', { class: 'verdict-headline' }, el('strong', {}, longDate(top.date) + (times ? ', ' : ''), times ? el('span', { class: 'when' }, timeText(timeOf(top.date))) : null)),
        el('span', { class: 'verdict-dots' }, dots, el('span', { class: 'sr-only' }, text), equal ? el('span', { class: 'verdict-equal' }, sprintf(copy.tiedMore, equal)) : null),
        el('span', { class: 'verdict-chevron', 'aria-hidden': 'true' })),
      el('div', { class: 'verdict-details' }, el('p', {}, text),
        comments ? el('p', { class: 'verdict-comments' }, counted(comments, copy.commentNotes)) : null,
        rest.length ? el('p', { class: 'verdict-rest' }, copy.otherwise) : null, rest.length ? el('ul', {}, ...rest.map(item), later.length > rest.length ? el('li', {}, sprintf(copy.moreDates, later.length - rest.length)) : null) : null));
    details.addEventListener('toggle', () => { opened = details.open; });
    box.replaceChildren(details);
  }

  function renderRows(result) {
    if (!form) return;
    const mine = draft(), preview = dirty();
    result.days.forEach(day => {
      const row = rows.get(day.date);
      row.classList.toggle('best', result.winners[0] === day.date && day.total > 0);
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

  // --- Times ---
  // A day with several times has a heading whose buttons answer all of them at once.
  const heads = new Map([...document.querySelectorAll('.day-head')].map(head => [head.dataset.group, head]));
  heads.forEach((head, day) => {
    const spacer = settings.allowOnline || settings.onlineDays.length ? el('span', { class: 'answer spacer' }) : null;
    head.append(el('span', { class: 'all', 'aria-hidden': 'true' }, el('span', { class: 'wide' }), el('span', { class: 'narrow' })),
      el('span', { class: 'answers' }, ...['yes', ...(settings.allowMaybe ? ['maybe'] : []), 'no'].map(kind => {
        const button = el('button', { type: 'button', class: 'bulk ' + kind, 'data-kind': kind }, SIGNS[kind]);
        button.addEventListener('click', () => {
          const undo = datesOf(day).every(date => choice(date) === kind); // a second click takes the answers back
          datesOf(day).forEach(date => {
            radios(date).forEach(input => { input.checked = !undo && input.value === kind; });
            if ((undo || kind === 'no') && onlineBox(date)) onlineBox(date).checked = isNet(date);
          });
          changed();
        });
        return el('span', { class: 'answer' }, button);
      }), spacer));
  });
  function renderTimes() {
    if (!times) return;
    document.querySelectorAll('.row-date [data-time]').forEach(node => { node.textContent = timeText(node.dataset.time); });
    heads.forEach((head, day) => {
      const all = sprintf(copy.allTimesOf, shortDay(day));
      head.setAttribute('aria-label', all);
      head.querySelector('.wide').textContent = copy.allTimes + ' →'; head.querySelector('.narrow').textContent = copy.allTimesShort + ' →';
      head.querySelectorAll('.bulk').forEach(button => {
        const label = `${all} · ${copy[button.dataset.kind]}`;
        button.setAttribute('aria-label', label); button.title = label;
        button.setAttribute('aria-pressed', String(datesOf(day).every(date => choice(date) === button.dataset.kind)));
      });
    });
    const note = $('zone-note');
    note.hidden = sameClock();
    if (!note.hidden) note.textContent = sprintf(copy.zoneNote, zoneName(data.timeZone), zoneName(deviceZone()));
  }
  // Vienna and Berlin need no hint: what counts is whether the clocks agree on the days of this poll.
  function sameClock() {
    if (!data.timeZone) return true;
    try {
      const clock = timeZone => new Intl.DateTimeFormat('en-GB', { timeZone, dateStyle: 'short', timeStyle: 'short' });
      const there = clock(data.timeZone), here = clock(deviceZone());
      return days.every(day => { const noon = new Date(day + 'T12:00:00Z'); return there.format(noon) === here.format(noon); });
    } catch { return true; }
  }
  function orderTimes() {
    const box = $('vote-rows'), place = (date, flat) => { const row = rows.get(date); row.classList.toggle('flat', flat); row.hidden = false; return row; };
    if (view === 'best') { box.replaceChildren(...rank(data.voters).ranked.map(entry => place(entry.date, true))); return; }
    box.replaceChildren(...days.flatMap(day => heads.has(day) ? [heads.get(day), ...datesOf(day).map(date => place(date, false))] : datesOf(day).map(date => place(date, true))));
    heads.forEach((head, day) => { head.hidden = view === 'cal' && day !== calendarDay; });
    if (view === 'cal') rows.forEach((row, date) => { row.hidden = dayOf(date) !== calendarDay; });
  }
  // With more than ten dates the table starts with the six best; they do not change while answering.
  function matrixColumns(result) {
    if (!times || dates.length <= 10) return dates;
    const note = $('matrix-more') || el('p', { class: 'matrix-more', id: 'matrix-more' }), focused = note.contains(document.activeElement);
    const toggle = el('button', { type: 'button', class: 'link-button', 'aria-expanded': String(allColumns) }, allColumns ? copy.bestSixOnly : sprintf(copy.showAllDates, dates.length));
    toggle.addEventListener('click', () => { allColumns = !allColumns; render(); });
    note.replaceChildren(sprintf(allColumns ? copy.allDates : copy.bestSix, dates.length), ' ', toggle);
    if (!note.isConnected) $('matrix').before(note);
    if (focused) toggle.focus();
    if (allColumns) return dates;
    const best = [...new Set([result.winners[0], ...rank(data.voters).ranked.map(entry => entry.date)])].slice(0, 6);
    return dates.filter(date => best.includes(date));
  }
  function calendarTimes(result, calendar, monday) {
    const mine = draft(), grid = el('div', { class: 'poll-calendar' }, ...copy.weekdays.map(day => el('span', {}, day)));
    [...new Set(days.map(monday))].forEach(start => {
      for (let n = 0; n < 7; n++) {
        const at = new Date(start + n * 86400000), day = at.toISOString().slice(0, 10), own = datesOf(day);
        if (!own.length) { grid.append(el('span', {}, String(at.getUTCDate()))); continue; }
        const info = result.ranked.find(entry => dayOf(entry.date) === day), kinds = new Set(own.map(date => answerKind(mine, date, settings))), time = timeOf(info.date);
        const button = el('button', { type: 'button', 'data-calendar': day, 'aria-pressed': String(day === calendarDay), class: `${kinds.size === 1 ? [...kinds][0] : ''}${dayOf(result.winners[0]) === day ? ' best' : ''}`,
          'aria-label': `${shortDay(day)}: ${sprintf(copy.bestTime, timeText(time))}, ${info.can}/${info.total}` },
          `${at.getUTCDate()}.${at.getUTCMonth() + 1}.${isNet(info.date) ? ' ○' : ''}`, el('b', {}, `${info.can}/${info.total}`), el('small', {}, !time ? '–' : time.includes('/') ? timeText(time, true) : Number(time.slice(0, 2)) + time.slice(2)));
        button.addEventListener('click', () => { calendarDay = day; orderRows(); render(); $('vote-calendar').querySelector(`[data-calendar="${day}"]`).focus(); });
        grid.append(button);
      }
    });
    calendar.replaceChildren(grid, el('p', { class: 'tip' }, copy.calTimesHint));
  }

  // Rows keep their place while answering; they are re-ordered on view or filter changes.
  function orderRows() {
    if (!form) return;
    if (times) return orderTimes();
    const order = view === 'best' ? rank(data.voters).ranked.map(day => day.date) : dates;
    order.forEach(date => $('vote-rows').append(rows.get(date)));
  }

  function renderMatrix(result) {
    const list = form ? [draft(), ...others] : data.voters;
    if (!list.length) { $('matrix').hidden = true; return; }
    const columns = matrixColumns(result);
    const win = date => result.winners[0] === date && result.days.some(day => day.total) ? 'win' : null;
    const head = el('tr', {}, el('th', { scope: 'col' }, el('span', { class: 'sr-only' }, copy.participants)), ...columns.map(date => {
      const p = parts(date);
      return el('th', { scope: 'col', 'data-day': date, class: win(date) }, copy.shortDays[p.w], el('small', {}, `${p.d}.${p.m}.${isNet(date) ? ' ○' : ''}`), times ? el('small', { class: 't' }, timeText(timeOf(date), true)) : '');
    }));
    const body = list.map(voter => {
      const me = form && voter.own;
      let name = me ? copy.you : voter.name;
      if (!me && data.host) {
        name = el('button', { type: 'button', 'data-voter': candidates.indexOf(voter), 'aria-pressed': String(required.has(voter)), title: `${voter.name} – ${copy.mustAttend}` }, (required.has(voter) ? '★ ' : '') + voter.name);
        name.addEventListener('click', () => toggleRequired(voter));
      }
      return el('tr', { 'data-key': voter.key || null, class: me ? 'me' : required.has(voter) ? 'required' : null }, el('th', { scope: 'row', title: me ? null : voter.name }, name), ...columns.map(date => {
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
    markFresh(list);
  }

  function renderComments() {
    const list = (form ? [draft(), ...others] : data.voters).filter(voter => voter.comment);
    $('comments').replaceChildren(...list.map(voter => el('p', {}, el('b', {}, form && voter.own ? copy.you : voter.name), ' ' + voter.comment)));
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
    if (times) return calendarTimes(result, calendar, monday);
    const grid = el('div', { class: 'poll-calendar' }, ...copy.weekdays.map(day => el('span', {}, day)));
    [...new Set(dates.map(monday))].forEach(start => {
      for (let n = 0; n < 7; n++) {
        const day = new Date(start + n * 86400000), date = day.toISOString().slice(0, 10);
        const info = result.days.find(entry => entry.date === date);
        if (!info) { grid.append(el('span', {}, String(day.getUTCDate()))); continue; }
        const kind = answerKind(draft(), date, settings);
        const button = el('button', { type: 'button', 'data-day': date, class: `${kind}${result.winners[0] === date ? ' best' : ''}`, 'aria-label': `${shortDate(date)}: ${info.can}/${info.total}, ${copy[KEYS[kind]]}` },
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
    document.querySelectorAll('[data-short-date]').forEach(node => { node.textContent = shortDay(node.dataset.shortDate); });
  }

  function render() {
    const voters = currentVoters(), result = rank(voters);
    renderVerdict(voters, result); renderRows(result); renderMatrix(result); renderComments(); renderCalendar(result); renderActions(); renderTimes();
    if (!form) document.querySelectorAll('[data-short-date]').forEach(node => { node.textContent = shortDay(node.dataset.shortDate); });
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
    rows.forEach((row, date) => { row.style.viewTransitionName = 'day-' + date.replace(/\W/g, ''); });
    const transition = document.startViewTransition(apply);
    transition.ready.catch(() => {}); // a newer change skips the running animation; the update still happens
    transition.finished.finally(() => rows.forEach(row => { row.style.viewTransitionName = ''; }));
  }
  function toggleRequired(voter) {
    const focused = $('matrix').contains(document.activeElement);
    required.has(voter) ? required.delete(voter) : required.add(voter);
    reorder(focused ? () => $('matrix').querySelector(`[data-voter="${candidates.indexOf(voter)}"]`)?.focus({ preventScroll: true }) : null);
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
      const visible = [...$('vote-rows').querySelectorAll('.vote-row:not([hidden])')];
      visible[visible.indexOf(row) + 1]?.querySelector('input[type=radio]')?.focus();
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
      const head = form.querySelector('.answer-head');
      $('vote-rows').hidden = head.hidden = view === 'cal' && !times;
      // With times the calendar picks the day, and the rows below it show the times of that day.
      if (times && view === 'cal') { calendarDay ||= dayOf(rank(currentVoters()).winners[0]); head.before($('vote-calendar')); } $('vote-calendar').hidden = view !== 'cal';
      orderRows(); render();
    };
    document.querySelectorAll('[data-view]').forEach(button => button.addEventListener('click', () => setView(button.dataset.view)));
    // Required radios cannot be focused while the calendar hides them.
    $('save-button').addEventListener('click', () => { if (view === 'cal' && answered() < dates.length) setView('date'); });
    $('views').hidden = false;
    // Wider screens: the code entry moves up beside the heading, so the choice of view fits beside the name.
    const phone = matchMedia('(max-width:560px)'), entry = form.querySelector('.enter-code');
    const placeEntry = () => phone.matches ? $('name').after(entry) : document.querySelector('.votes .card-head').append(entry);
    if (entry) { phone.addEventListener('change', placeEntry); placeEntry(); }
  }

  // Without JavaScript the same code stands in the box above the form.
  $('code-dialog')?.showModal();

  // --- Live updates (NP-109) ---
  // New data while the page is open. The form is never touched, and what the visitor looks at stays where it is.
  const GLOW = 3000, TOAST = 4000;
  const fresh = new Map(); // key -> when the row appeared; redrawing continues its glow instead of restarting it
  const toast = el('div', { class: 'live-toast', 'aria-hidden': 'true' }), notice = el('div', { class: 'live-notice', hidden: true });
  const spoken = el('p', { class: 'sr-only', role: 'status' }); // screen readers need a region that is never hidden
  let toastTimer = 0, announced = 0;
  function markFresh(list) {
    [...$('matrix').querySelectorAll('tbody tr')].forEach((row, i) => {
      const since = fresh.get(list[i].key);
      if (since === undefined) return;
      row.classList.add('fresh');
      row.style.setProperty('--since', `${Math.round(since - performance.now())}ms`);
    });
  }
  function announce(count) {
    announced += count; // answers arriving while the toast is visible are added up
    toast.replaceChildren(el('i'), counted(announced, copy.newAnswers));
    spoken.textContent = toast.textContent;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { toast.classList.remove('show'); announced = 0; }, TOAST);
  }
  // Stays until the page is loaded again or the reason is gone.
  function showNotice(key) {
    if ($('save-button')) $('save-button').disabled = key === 'liveClosed' || key === 'liveDeleted';
    if ((notice.dataset.reason || '') === key) return;
    notice.dataset.reason = key;
    notice.hidden = !key;
    spoken.textContent = key ? copy[key] : '';
    if (!key) return notice.replaceChildren();
    toast.classList.remove('show'); announced = 0;
    const reload = key === 'liveDeleted' ? null : el('button', { type: 'button', class: 'primary', 'data-i18n': 'reload' }, copy.reload);
    reload?.addEventListener('click', () => {
      const url = new URL(location.href);
      ['saved', 'created', 'edited'].forEach(name => url.searchParams.delete(name));
      url.hash = ''; // an address with a fragment would only scroll
      location.replace(url.href.replace(/#$/, ''));
    });
    notice.replaceChildren(el('b', { 'data-i18n': key }, copy[key]), reload || '');
  }
  function setCount(node, count) { node.dataset.count = count; node.textContent = counted(count, copy[node.dataset.forms]); }
  // Redraws and puts keyboard focus and scroll position back.
  function renderInPlace() {
    const active = document.activeElement, seen = node => { const box = node.getBoundingClientRect(); return box.bottom > 0 && box.top < innerHeight; };
    const place = active.closest('#verdict summary') ? '#verdict summary' : active.dataset.calendar ? `[data-calendar="${active.dataset.calendar}"]`
      : active.closest('#vote-calendar') ? `#vote-calendar [data-day="${active.dataset.day}"]` : null;
    const person = active.closest('#matrix') && active.closest('tr')?.dataset.key;
    const anchor = form?.contains(active) && seen(active) && !place ? active
      : scrollY > 0 ? [...document.querySelectorAll('.vote-row, .vote-footer, .results .card-head, #matrix, #comments')].find(seen) : null;
    const top = anchor?.getBoundingClientRect().top, page = document.documentElement;
    page.style.overflowAnchor = 'none'; // the browser's own correction would come on top
    render();
    if (anchor) scrollBy({ top: anchor.getBoundingClientRect().top - top, behavior: 'instant' });
    requestAnimationFrame(() => requestAnimationFrame(() => { page.style.overflowAnchor = ''; }));
    const back = person ? $('matrix').querySelector(`[data-key="${person}"] button`) : place && document.querySelector(place);
    back?.focus({ preventScroll: true });
  }
  function receive(next) {
    const known = new Set(others.map(voter => voter.key)), must = new Set([...required].map(voter => voter.key));
    // The own answer stays as this page knows it: the form and its draft are compared with it.
    const list = next.voters.map(voter => voter.own && own ? own : voter);
    if (own && !list.includes(own)) list.push(own);
    data.voters = list;
    others = list.filter(voter => !voter.own);
    candidates = candidatesNow();
    required.clear();
    candidates.forEach(voter => { if (must.has(voter.key)) required.add(voter); });
    const added = others.filter(voter => !known.has(voter.key)), now = performance.now();
    added.forEach(voter => fresh.set(voter.key, now));
    if (added.length) setTimeout(() => {
      added.forEach(voter => fresh.delete(voter.key));
      document.querySelectorAll('#matrix .fresh').forEach(row => { if (!fresh.has(row.dataset.key)) row.classList.remove('fresh'); });
    }, GLOW);
    if (list.length) $('no-votes')?.remove();
    if ($('must-hint')) $('must-hint').hidden = !candidates.length;
    setCount(document.querySelector('.poll-heading [data-forms="people"]'), next.voters.length);
    let withdrawn = document.querySelector('.withdrawn-note');
    if (next.withdrawn) {
      if (!withdrawn) { withdrawn = el('p', { class: 'withdrawn-note', 'data-forms': 'withdrawnCount' }); $('comments').after(withdrawn); }
      setCount(withdrawn, next.withdrawn);
    }
    renderInPlace();
    showNotice(next.closed !== closed ? (next.closed ? 'liveClosed' : 'liveReopened') : next.base !== data.base ? 'liveOwn' : '');
    if (added.length && !notice.dataset.reason) announce(added.length);
  }
  function startLive() {
    if (!data.live) return;
    document.body.append(spoken, toast, notice);
    const wait = () => data.live * 1000 * (.8 + Math.random() * .4); // open tabs do not all ask at the same moment
    let version = data.version, timer = 0, busy = false, stopped = false, failures = 0, last = Date.now(), notBefore = 0;
    const plan = delay => { clearTimeout(timer); if (!stopped && !document.hidden) timer = setTimeout(check, delay); };
    async function check() {
      if (busy || stopped || document.hidden) return;
      clearTimeout(timer);
      busy = true; last = Date.now();
      let delay = wait();
      const controller = new AbortController(), limit = setTimeout(() => controller.abort(), 8000);
      try {
        const response = await fetch(`${location.pathname}?live=${version}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
        if (response.status === 200) {
          const next = await response.json();
          if (!Array.isArray(next.voters) || typeof next.version !== 'string') throw new Error('invalid response');
          if (Date.now() >= notBefore) { version = next.version; receive(next); }
        } else if (response.status === 404 || response.status === 410) {
          const gone = await response.json(); // an error page of the web server is no JSON and counts as a failure
          if (gone.deleted === true) { stopped = true; showNotice('liveDeleted'); }
          else if (gone.live === false) stopped = true;
          else throw new Error('invalid response');
        } else if (response.status !== 204) {
          notBefore = Date.now() + 1000 * Math.min(600, Number(response.headers.get('Retry-After')) || 0);
          throw new Error('HTTP ' + response.status);
        }
        failures = 0;
      } catch { delay = Math.max(notBefore - Date.now(), 30000 * 2 ** Math.min(failures++, 2)); } // silently: 30, 60, 120 seconds
      finally { clearTimeout(limit); busy = false; }
      plan(delay);
    }
    // Back in the tab or online again: ask at once, but not twice for one return.
    const wake = () => { if (document.hidden) clearTimeout(timer); else if (Date.now() >= notBefore && Date.now() - last > 1000) check(); else if (!busy) plan(Math.max(wait(), notBefore - Date.now())); };
    document.addEventListener('visibilitychange', wake);
    ['focus', 'online', 'pageshow'].forEach(name => addEventListener(name, wake));
    // A submitted form loads a new page; an answer arriving in between would only flash up.
    document.addEventListener('submit', event => { if (!event.defaultPrevented) { notBefore = Date.now() + 10000; plan(10000); } });
    plan(wait());
  }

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
  startLive();
})();
