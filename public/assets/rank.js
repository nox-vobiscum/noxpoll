'use strict';
// Ranking rule of docs/UI_DESIGN.md for the live preview. It mirrors rank_dates() in src/store.php;
// tests/test_ranking.py keeps both identical.
function answerKind(voter, date, settings) {
  const choice = voter.votes[date] || '';
  if (choice !== 'yes' && choice !== 'maybe') return choice === 'no' ? 'no' : '';
  const online = settings.onlineDays.includes(date) || (settings.allowOnline && (voter.online || []).includes(date));
  return online ? choice + '-online' : choice;
}

function rankDates(dates, voters, settings, required) {
  const days = dates.map((date, index) => {
    const names = { yes: [], 'yes-online': [], maybe: [], 'maybe-online': [], no: [] };
    let missing = 0;
    voters.forEach((voter, voterIndex) => {
      const kind = answerKind(voter, date, settings);
      if (!kind) return;
      names[kind].push(voter.name);
      if (kind === 'no' && required.includes(voterIndex)) missing++;
    });
    const day = { date, index, names, missing, net: settings.onlineDays.includes(date) };
    day.yes = names.yes.length; day.yesOnline = names['yes-online'].length;
    day.maybe = names.maybe.length + names['maybe-online'].length; day.no = names.no.length;
    day.online = day.yesOnline + names['maybe-online'].length;
    day.can = day.yes + day.yesOnline + day.maybe; day.total = day.can + day.no;
    // Doubled so that "two online only answers weigh as much as one No" stays in integers.
    day.weight = 2 * day.no + (settings.preferOnsite && !day.net ? day.online : 0);
    return day;
  });
  if (settings.preferOnsite) {
    const onsite = days.filter(day => !day.net);
    days.filter(day => day.net).forEach(day => onsite.forEach(other => {
      if (other.missing === day.missing && other.can >= day.can) day.weight = Math.max(day.weight, other.weight);
    }));
  }
  const key = day => [day.missing, day.weight, settings.preferOnsite && day.net ? 1 : 0, day.no, -day.yes, -day.yesOnline];
  const compare = (a, b) => { const x = key(a), y = key(b); for (let i = 0; i < x.length; i++) if (x[i] !== y[i]) return x[i] - y[i]; return 0; };
  const ranked = [...days].sort((a, b) => compare(a, b) || a.index - b.index);
  return { days, ranked, winners: ranked.filter(day => compare(day, ranked[0]) === 0).map(day => day.date) };
}

if (typeof module !== 'undefined') module.exports = { answerKind, rankDates };
