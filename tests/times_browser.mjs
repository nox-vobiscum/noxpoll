// Browser check for polls with times (NP-218): the switch, entering times, voting, views, table, languages and time zones.
//
//   NOXPOLL_BROWSER=/usr/bin/google-chrome node tests/times_browser.mjs [screenshot directory]
//
// A private PHP server with a temporary data file and a disposable browser profile are used.
import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const root = resolve(import.meta.dirname, '..');
const browserPath = process.env.NOXPOLL_BROWSER || process.env.EASYTIMER_BROWSER || 'google-chrome';
const work = await mkdtemp(join(tmpdir(), 'noxpoll-times-'));
const children = [];
const pass = message => console.log(`PASS: ${message}`);

async function freePort() {
    return new Promise((done, fail) => {
        const probe = createServer();
        probe.once('error', fail);
        probe.listen(0, '127.0.0.1', () => { const { port } = probe.address(); probe.close(() => done(port)); });
    });
}

let browser, socket;
try {
    // --- Disposable PHP server --------------------------------------------------------------------------------------------
    const storage = join(work, 'polls.json');
    await writeFile(storage, '[]', 'utf8');
    await mkdir(join(work, 'sessions'));
    const port = await freePort();
    const origin = `http://127.0.0.1:${port}`;
    const server = spawn('php', ['-d', 'display_errors=1', '-d', 'error_reporting=E_ALL', '-d', `session.save_path=${join(work, 'sessions')}`,
        '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/router.php'], { cwd: root, env: { ...process.env, NOXPOLL_DATA_PATH: storage }, stdio: 'ignore' });
    children.push(server);
    for (let attempt = 0; attempt < 100; attempt++) {
        try { if ((await fetch(`${origin}/`)).ok) break; } catch { /* not listening yet */ }
        await delay(50);
        assert.ok(attempt < 99, 'PHP server did not start');
    }

    // --- Browser ------------------------------------------------------------------------------------------------------------
    const profile = join(work, 'profile');
    browser = spawn(browserPath, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--remote-allow-origins=*',
        '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], { stdio: 'ignore' });
    children.push(browser);
    let debugPort;
    for (let attempt = 0; attempt < 100 && !debugPort; attempt++) {
        try { debugPort = Number((await readFile(join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0]); } catch { await delay(100); }
    }
    assert.ok(debugPort, 'Browser must expose a debugging port');
    const targets = await (await fetch(`http://127.0.0.1:${debugPort}/json`)).json();
    socket = new WebSocket(targets.find(target => target.type === 'page').webSocketDebuggerUrl);
    await new Promise((done, fail) => { socket.onopen = done; socket.onerror = fail; });
    let nextId = 0;
    const pending = new Map();
    const exceptions = [];
    socket.onmessage = ({ data }) => {
        const message = JSON.parse(data);
        if (message.method === 'Runtime.exceptionThrown') exceptions.push(message.params.exceptionDetails.exception?.description || message.params.exceptionDetails.text);
        const request = pending.get(message.id);
        if (request) { pending.delete(message.id); message.error ? request.reject(new Error(JSON.stringify(message.error))) : request.resolve(message.result); }
    };
    const cdp = (method, params = {}) => new Promise((resolveCommand, reject) => {
        const id = ++nextId;
        pending.set(id, { resolve: resolveCommand, reject });
        socket.send(JSON.stringify({ id, method, params }));
    });
    const evaluate = async expression => {
        const { result, exceptionDetails } = await cdp('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
        if (exceptionDetails) throw new Error(exceptionDetails.exception?.description || exceptionDetails.text);
        return result.value;
    };
    const wait = async (expression, label = expression) => {
        for (let attempt = 0; attempt < 100; attempt++) {
            const ok = await evaluate(expression).catch(error => { if (/navigated or closed|context was destroyed/.test(String(error.message))) return false; throw error; });
            if (ok) return;
            await delay(50);
        }
        assert.fail(`Timeout: ${label}`);
    };
    await cdp('Page.enable');
    await cdp('Runtime.enable');
    const viewport = (width, height = 800) => cdp('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
    const scheme = value => cdp('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value }] });
    async function open(path, width = 1280) {
        await viewport(width);
        const before = await evaluate('performance.timeOrigin');
        await cdp('Page.navigate', { url: `${origin}${path}` });
        await wait(`performance.timeOrigin!==${before}&&document.readyState==='complete'&&document.body&&document.querySelector('#menu-button')!==null`, `load ${path}`);
    }
    const shots = process.argv[2];
    const shot = async name => {
        if (!shots) return;
        const { data } = await cdp('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
        await writeFile(join(shots, `${name}.png`), Buffer.from(data, 'base64'));
    };
    // Follow a click that submits a form until the next page is ready.
    const submit = async selector => {
        const before = await evaluate('performance.timeOrigin');
        await evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`);
        await wait(`performance.timeOrigin!==${before}&&document.readyState==='complete'`, `submit ${selector}`);
    };
    const text = selector => evaluate(`document.querySelector(${JSON.stringify(selector)})?.innerText??null`);
    const fits = () => evaluate('document.documentElement.scrollWidth<=innerWidth');
    // With NOXPOLL_DATABASE_CONFIG the same scenario runs against MariaDB.
    const bridge = (mode, input) => execFileSync('php', ['tests/database_bridge.php', mode], { cwd: root, input, encoding: 'utf8' });
    const store = async json => process.env.NOXPOLL_DATABASE_CONFIG ? bridge('load', json) : writeFile(storage, json);
    const readStored = async () => process.env.NOXPOLL_DATABASE_CONFIG ? bridge('dump') : readFile(storage, 'utf8');
    const one = selector => `document.querySelector(${JSON.stringify(selector)})`;
    const click = selector => evaluate(`${one(selector)}.click()`);
    const count = selector => evaluate(`document.querySelectorAll(${JSON.stringify(selector)}).length`);
    const all = selector => evaluate(`[...document.querySelectorAll(${JSON.stringify(selector)})].map(e=>e.textContent.trim())`);
    const add = async (box, from, to = '') => { await evaluate(`(()=>{const [a,b]=document.querySelectorAll(${JSON.stringify(box + ' input')});a.value='${from}';b.value='${to}'})()`); await click(`${box} .time-editor>button`); };
    const status = () => text('#create-status small');

    // --- Create -----------------------------------------------------------------------------------------------------------
    await cdp('Emulation.setTimezoneOverride', { timezoneId: 'Europe/Vienna' });
    await open('/?lang=de', 390);
    await evaluate(`${one('#title')}.value='Spieleabend';${one('#title')}.dispatchEvent(new Event('input',{bubbles:true}))`);
    await click('#cal-next');
    const picked = await evaluate("(()=>{const b=[...document.querySelectorAll('.day')].slice(0,3);b.forEach(e=>e.click());return b.map(e=>e.dataset.day)})()");
    assert.equal(await evaluate("document.querySelector('#use-times').checked"), false, 'times are off by default');
    assert.equal(await evaluate("document.querySelector('#times-block').hidden"), true);
    assert.equal(await status(), '3 Termine · jede Person gibt 3 Antworten');
    assert.deepEqual(JSON.parse(await evaluate("document.querySelector('#date-values').value")), picked, 'off means whole days');

    await click('#use-times');
    assert.equal(await evaluate("document.querySelector('#create-button').disabled"), true, 'a poll with times needs a time');
    assert.match(await text('#create-status'), /mindestens eine Uhrzeit/);
    await add('#common-editor', '19:00', '18:00');
    assert.match(await text('#common-editor .time-error'), /nach dem Beginn/);
    await add('#common-editor', '19:00');
    await add('#common-editor', '19:00');
    assert.match(await text('#common-editor .time-error'), /gibt es schon/);
    await add('#common-editor', '14:00', '18:00');
    assert.deepEqual(await all('#common-times .time-chip'), ['14–18 Uhr×', 'ab 19 Uhr×'], 'common times in order');
    assert.equal(await status(), '3 Tage, 6 Termine · jede Person gibt 6 Antworten');
    assert.match(await text('#time-zone-tip'), /Wien/);
    const day = index => `[data-time-day="${picked[index]}"]`;
    await click(`${day(1)} .time-chip button`);
    assert.equal(await evaluate('document.activeElement.className'), 'link-button time-more', 'the focus stays in the row');
    await click(`${day(1)} .time-chip button`);
    assert.match(await text(day(1)), /ohne feste Uhrzeit/);
    await click(`${day(2)} .time-more`);
    await add(day(2), '20:30');
    assert.equal(await status(), '3 Tage, 6 Termine · jede Person gibt 6 Antworten', 'two, none and three times');
    await click('#use-times');
    assert.deepEqual(JSON.parse(await evaluate("document.querySelector('#date-values').value")), picked, 'switched off again: whole days');
    await click('#use-times');
    assert.equal(await count(`${day(2)} .time-chip`), 3, 'typed times are kept');
    await evaluate("location.reload()"); await delay(300); await wait("document.readyState==='complete'&&document.querySelectorAll('.time-day').length===3", 'draft after reload');
    assert.equal(await status(), '3 Tage, 6 Termine · jede Person gibt 6 Antworten', 'a reload keeps the times');
    await click('[data-language-option=en]');
    await wait("document.documentElement.lang==='en'");
    assert.deepEqual(await all(`${day(0)} .time-chip`), ['14:00–18:00×', 'from 19:00×']);
    assert.match(await text('#common-editor'), /Start[\s\S]*End \(optional\)[\s\S]*Add/);
    await click('[data-language-option=de]');
    await wait("document.documentElement.lang==='de'");
    await shot('create');
    for (const width of [320, 390, 768, 1280]) { await viewport(width); assert.equal(await fits(), true, `create form fits ${width}px`); }
    // A typed time that was not added stops the form once, instead of being lost.
    await evaluate(`${one('#common-editor input')}.value='08:00'`);
    await click('#create-button'); await delay(150);
    assert.match(await text('#common-editor .time-error'), /noch nicht hinzugefügt/);
    await evaluate(`${one('#common-editor input')}.value=''`);
    await submit('#create-button');
    const created = await evaluate("location.pathname.split('/')[2]");
    const expected = [`${picked[0]}T14:00/18:00`, `${picked[0]}T19:00`, picked[1], `${picked[2]}T14:00/18:00`, `${picked[2]}T19:00`, `${picked[2]}T20:30`];
    const record = JSON.parse(await readStored())[created];
    assert.deepEqual(record.dates, expected);
    assert.equal(record.timeZone, 'Europe/Vienna');
    pass('The switch is off by default and means whole days; times for all days, single days, draft, language and storage work');

    // --- Vote ---------------------------------------------------------------------------------------------------------------
    await open(`/p/${created}?lang=de`, 390);
    assert.equal(await evaluate("document.querySelector('#zone-note').hidden"), true, 'no hint in the same time zone');
    assert.equal(await count('.day-head'), 2, 'only days with several times have a heading');
    assert.ok(await evaluate("[...document.querySelectorAll('.bulk')].every(e=>e.getAttribute('aria-label')&&e.getBoundingClientRect().height>=36)"));
    await click('.day-head .bulk.yes');
    assert.deepEqual(await evaluate("[...document.querySelectorAll('.vote-row input:checked')].map(e=>e.name+e.value)"), expected.slice(0, 2).map(date => `vote[${date}]yes`), 'one click answers the whole day');
    assert.equal(await evaluate("document.querySelector('.bulk.yes').getAttribute('aria-pressed')"), 'true');
    await click('.day-head .bulk.yes');
    assert.equal(await count('.vote-row input:checked'), 0, 'a second click takes it back');
    await click('.day-head .bulk.yes');
    await evaluate("document.querySelectorAll('.vote-row')[1].querySelector('.maybe input').click()");
    assert.equal(await evaluate("document.querySelector('.bulk.yes').getAttribute('aria-pressed')"), 'false', 'mixed answers of a day');
    await evaluate(`${one('#name')}.value='Zoe'`);
    await click('#fill-no');
    await shot('vote');
    await submit('#save-button');
    await evaluate("document.querySelector('#code-dialog')?.close()");
    assert.match(await text('.verdict-headline'), /, 14–18 Uhr$/, 'the result names the time');
    assert.deepEqual(Object.values(JSON.parse(await readStored())[created].voters[0].votes), ['yes', 'maybe', 'no', 'no', 'no', 'no']);
    await open(`/p/${created}?lang=de`, 390);
    assert.equal(await count('.vote-row input:checked'), 6, 'the stored answer comes back');
    await click('[data-view=best]');
    await wait("document.querySelectorAll('#vote-rows .day-head').length===0");
    assert.equal(await count('.vote-row.flat'), 6, 'best first lists single dates');
    await click('[data-view=cal]');
    await wait("document.querySelectorAll('[data-calendar]').length===3");
    await click(`[data-calendar="${picked[2]}"]`);
    assert.equal(await evaluate("[...document.querySelectorAll('.vote-row')].filter(e=>e.getClientRects().length).length"), 3, 'the calendar shows the times of one day');
    assert.equal(await evaluate('document.activeElement.dataset.calendar'), picked[2]);
    await shot('calendar');
    await click('[data-view=date]');
    await wait("document.querySelectorAll('#vote-rows .day-head').length===2");
    await click('[data-language-option=en]');
    await wait("document.documentElement.lang==='en'");
    assert.match(await text('.verdict-headline'), /, 14:00–18:00$/);
    assert.deepEqual(await all('.row-date .t'), ['14:00–18:00', 'from 19:00', 'no set time', '14:00–18:00', 'from 19:00', 'from 20:30']);
    const page = await (await fetch(`${origin}/p/${created}?lang=en`)).text();
    assert.deepEqual([...page.matchAll(/class="t" data-time="[^"]*">([^<]*)</g)].map(m => m[1]), await all('.row-date .t'), 'server and browser write times alike');
    assert.deepEqual([...page.matchAll(/<legend[^>]*>([^<]*)</g)].map(m => m[1]), await evaluate("[...document.querySelectorAll('.vote-row legend')].map(e=>e.textContent)"), 'also in the names of the rows');
    pass('Day buttons, stored answers, best first, calendar, result and both languages work with times');

    // --- Time zones -----------------------------------------------------------------------------------------------------------
    for (const [zone, hint] of [['Europe/Berlin', null], ['Europe/London', 'Alle Uhrzeiten gelten für Wien. Dein Gerät ist auf London eingestellt.'], ['America/New_York', 'Alle Uhrzeiten gelten für Wien. Dein Gerät ist auf New York eingestellt.']]) {
        await cdp('Emulation.setTimezoneOverride', { timezoneId: zone });
        await open(`/p/${created}?lang=de`, 390);
        assert.equal(await evaluate("(e=>e.hidden?null:e.innerText)(document.querySelector('#zone-note'))"), hint, zone);
        assert.equal(await text('.row-date .t'), '14–18 Uhr', 'times are never converted');
    }
    await cdp('Emulation.setTimezoneOverride', { timezoneId: 'Europe/Vienna' });
    pass('A hint appears only if the clocks differ, and times stay as entered');

    // --- Many dates, online answers, all widths -------------------------------------------------------------------------------
    const stored = JSON.parse(await readStored());
    const many = Array.from({ length: 13 }, (_, i) => `2030-06-${String(i + 3).padStart(2, '0')}`).flatMap(date => ['10:00/13:00', '14:30/18:00', '19:30'].map(time => `${date}T${time}`)).concat('2030-06-16');
    stored.ManyTime = { ...record, id: 'ManyTime', dates: many, allowOnline: true, onlineDays: many.slice(0, 3), voters: Array.from({ length: 5 }, (_, i) => ({ name: `Person ${i + 1}`, proofHash: String(i).repeat(64), updatedAt: '2029-01-01T00:00:00+00:00',
        votes: Object.fromEntries(many.map((date, n) => [date, ['yes', 'maybe', 'no'][(i * n + n) % 3]])) })) };
    const plain = ['2030-06-05', '2030-06-06', '2030-06-07'];
    stored.OnlyDays = { ...stored.ManyTime, id: 'OnlyDays', dates: plain, onlineDays: [], timeZone: undefined, voters: stored.ManyTime.voters.map(v => ({ ...v, votes: Object.fromEntries(plain.map((date, n) => [date, n ? 'yes' : 'no'])) })) };
    stored.DoneTime = { ...stored.ManyTime, id: 'DoneTime', closed: true, closedAt: new Date().toISOString().slice(0, 19) + '+00:00' };
    await store(JSON.stringify(stored));
    await open('/p/ManyTime?lang=de', 1280);
    assert.equal(await count('.results-matrix thead th'), 7, 'the table starts with the six best');
    assert.equal(await count('.results-matrix thead .win'), 1);
    await evaluate("document.querySelector('#matrix-more button').focus()");
    await click('#matrix-more button');
    assert.equal(await count('.results-matrix thead th'), 41);
    assert.equal(await evaluate("document.activeElement.getAttribute('aria-expanded')"), 'true', 'the focus stays on the button');
    await click('.verdict-fold summary');
    assert.match(await text('.verdict-details ul'), /und 34 weitere/);
    for (const [name, language] of [['ManyTime', 'de'], ['ManyTime', 'en'], ['OnlyDays', 'de']]) for (const width of [320, 360, 390, 560, 561, 700, 1000, 1100, 1280, 1920]) {
        await open(`/p/${name}?lang=${language}`, width);
        await click('.verdict-fold summary');
        const problems = await evaluate(`(()=>{const out=[],box=e=>e.getBoundingClientRect(),words=e=>{const r=document.createRange();r.selectNodeContents(e);return r.getBoundingClientRect()};
            if(document.documentElement.scrollWidth>innerWidth)out.push('sideways');
            const lanes=[...document.querySelectorAll('.vote-row:not(.net) .answer:not(.online)>span')].slice(0,3).map(box);
            document.querySelectorAll('.day-head').forEach(h=>{[...h.querySelectorAll('.bulk')].forEach((b,i)=>{const r=box(b);if(Math.abs(r.left+r.right-lanes[i].left-lanes[i].right)>2)out.push('button beside its column')});
                if(words(h.querySelector('b')).right>box(h.querySelector('.answers')).left)out.push('day under buttons')});
            document.querySelectorAll('.vote-row').forEach(r=>{if(box(r.querySelector('.answers')).right>box(document.querySelector('#vote-rows')).right+1)out.push('answers outside the card');const t=words(r.querySelector('.row-date')),c=words(r.querySelector('.count'));if(t.right>c.left&&t.bottom>c.top+3&&c.bottom>t.top+3)out.push('time over count: '+r.innerText)});
            return [...new Set(out)]})()`);
        assert.deepEqual(problems, [], `${name} ${width}px ${language}`);
    }
    await open('/p/DoneTime?lang=de', 390);
    assert.equal(await count('.results-matrix thead th'), 7);
    assert.match(await text('.verdict-headline'), /Uhr$/);
    pass('Forty dates: six best first, all on request, no overlap from 320 to 1920 pixels, also closed');
    assert.deepEqual(exceptions, [], 'no script errors');
} finally {
    socket?.close();
    children.reverse().forEach(child => child.kill());
    await delay(200);
    await rm(work, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
process.exit(0);
