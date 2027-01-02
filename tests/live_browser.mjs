// Browser check for live updates of an open poll page (NP-109): new, changed and withdrawn answers, drafts, closing, deletion and failures.
//
//   NOXPOLL_BROWSER=/usr/bin/google-chrome node tests/live_browser.mjs [screenshot directory]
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
const work = await mkdtemp(join(tmpdir(), 'noxpoll-live-'));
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
    // --- Other people, each with an own cookie jar ---------------------------------------------------------------------------
    const person = () => {
        const jar = {};
        const call = async (path, form) => {
            const response = await fetch(origin + path, { redirect: 'manual', method: form ? 'POST' : 'GET', body: form && new URLSearchParams(form),
                headers: { cookie: Object.entries(jar).map(([k, v]) => `${k}=${v}`).join('; ') } });
            for (const cookie of response.headers.getSetCookie()) { const [k, ...v] = cookie.split(';')[0].split('='); jar[k] = v.join('='); }
            return response;
        };
        const send = async (path, form) => {
            const csrf = (await (await call(path)).text()).match(/name="csrf" value="([^"]+)/)[1];
            const response = await call(path, { csrf, ...form });
            assert.equal(response.status, 303, `${form.action} must succeed`);
            return response.headers.get('location');
        };
        return { jar, call, send };
    };
    const dates = ['2030-06-05', '2030-06-06', '2030-06-07'];
    const vote = (who, name, answers, comment = '') => who.send(path, { action: 'vote', name, comment, ...Object.fromEntries(dates.map((d, i) => [`vote[${d}]`, { y: 'yes', m: 'maybe', n: 'no' }[answers[i]]])) });
    const host = person(), anna = person(), ben = person();
    const hostPath = (await host.send('/de/', { action: 'create', title: 'Live', dates: JSON.stringify(dates), settings: '1', allow_maybe: '1' })).split('&created')[0];
    const path = hostPath.split('?')[0], live = version => anna.call(`${path}?live=${version}`);
    // A return to the tab asks at once. It counts one second after the last question.
    const wake = async () => { await delay(1050); await evaluate("dispatchEvent(new Event('focus'))"); };
    const names = () => all('.results-matrix tbody th');
    const toast = () => evaluate("document.querySelector('.live-toast.show')?.textContent??''");
    const people = () => text('.poll-heading [data-forms="people"]');

    // --- Endpoint ------------------------------------------------------------------------------------------------------------
    await vote(anna, 'Anna', 'yyn', 'Gern abends.');
    let answer = await live(''), state = await answer.json();
    assert.equal(answer.headers.get('cache-control'), 'no-store');
    assert.deepEqual(answer.headers.getSetCookie(), [], 'asking starts no session');
    assert.ok(state.voters[0].own && state.base && /^[a-f0-9]{12}$/.test(state.voters[0].key));
    assert.ok(!/hash|salt|updatedAt/i.test(JSON.stringify(state)), 'no secrets');
    answer = await live(state.version);
    assert.equal(answer.status, 204); assert.equal(await answer.text(), '');
    assert.equal((await fetch(`${origin}/p/Unknown9?live=x`)).status, 404);
    pass('the endpoint answers 204, data or 404 without a session');

    // --- New answers by themselves ---------------------------------------------------------------------------------------------
    await open(path + '?lang=de');
    assert.deepEqual(await names(), ['Du', 'Anna']);
    await evaluate(`${one('#name')}.value='Clara';${one('#name')}.dispatchEvent(new Event('input',{bubbles:true}));${one('#comment')}.value='Entwurf';${one('#comment')}.dispatchEvent(new Event('input',{bubbles:true}))`);
    await click(`[data-day="${dates[0]}"] input[value=yes]`);
    await evaluate(`${one('#comment')}.focus();${one('#comment')}.setSelectionRange(2,4)`);
    await vote(ben, 'Ben <b>', 'nyy', 'Ich bringe Kuchen.');
    for (let i = 0; i < 180 && !await toast(); i++) await delay(50); // 5.6 to 8.4 seconds without any help
    assert.equal(await toast(), '1 neue Antwort');
    await shot('new-answer');
    assert.deepEqual(await names(), ['Du', 'Anna', 'Ben <b>']);
    assert.equal(await people(), '2 Personen');
    assert.match(await text('#comments'), /Ich bringe Kuchen/);
    assert.deepEqual(await all('.results-matrix tr.fresh th'), ['Ben <b>']);
    assert.deepEqual(await evaluate(`[${one('#name')}.value,${one('#comment')}.value,document.activeElement.id,document.activeElement.selectionStart,${one(`[data-day="${dates[0]}"] input[value=yes]`)}.checked]`),
        ['Clara', 'Entwurf', 'comment', 2, true], 'the draft and the cursor stay');
    await wait("!document.querySelector('.fresh')", 'the glow ends');
    await wait("!document.querySelector('.live-toast.show')", 'the toast ends');
    pass('a new answer appears by itself with toast and glow, the draft stays');

    // --- Changed and withdrawn -----------------------------------------------------------------------------------------------
    await vote(anna, 'Anna', 'nnn');
    await wake();
    await wait(`document.querySelectorAll('.results-matrix tbody tr')[1].querySelectorAll('.tile.no').length===3`, 'changed answer');
    assert.equal(await toast(), '', 'changes are silent');
    await ben.send(path, { action: 'withdraw' });
    await wake();
    await wait("document.querySelector('.withdrawn-note')!==null", 'withdrawn note');
    assert.equal(await text('.withdrawn-note'), '1 Antwort wurde zurückgezogen');
    assert.deepEqual(await names(), ['Du', 'Anna']);
    await click('[data-language-option=en]');
    await wait("document.documentElement.lang==='en'", 'English');
    assert.equal(await text('.withdrawn-note'), '1 answer was withdrawn');
    assert.equal(await people(), '1 person');
    pass('changed and withdrawn answers update silently, also after switching the language');

    // --- Hidden tabs ask nothing ----------------------------------------------------------------------------------------------
    await evaluate("window.asked=0;window.realFetch=fetch;window.fetch=(...a)=>{asked++;return realFetch(...a)};Object.defineProperty(document,'hidden',{configurable:true,get:()=>window.away});window.away=true;document.dispatchEvent(new Event('visibilitychange'))");
    for (const [name, answers] of [['Dora', 'yyy'], ['Emil', 'yny']]) await vote(person(), name, answers);
    await delay(8600);
    assert.equal(await evaluate('asked'), 0, 'a hidden tab asks nothing');
    await evaluate("window.away=false;document.dispatchEvent(new Event('visibilitychange'))");
    await wait("document.querySelector('.live-toast.show')!==null", 'toast after returning');
    assert.equal(await toast(), '2 new answers');
    pass('a hidden tab pauses and catches up with one toast');

    // --- Errors stay silent, error pages are no deletion ------------------------------------------------------------------------
    await evaluate("window.fetch=async()=>{asked++;return new Response('<h1>Not found</h1>',{status:404})}");
    await wake();
    await delay(200);
    assert.equal(await evaluate("document.querySelector('.live-notice').hidden"), true, 'a 404 page of the web server is a failure');
    await evaluate('asked=0'); await delay(2000);
    assert.equal(await evaluate('asked'), 0, 'failures slow down');
    await evaluate('window.fetch=realFetch');

    // --- Closing and reopening --------------------------------------------------------------------------------------------------
    await host.send(hostPath, { action: 'close', closed: '1' });
    await wake();
    await wait("!document.querySelector('.live-notice').hidden", 'closed notice');
    assert.match(await text('.live-notice'), /The poll was closed\./);
    assert.equal(await evaluate("document.querySelector('#save-button').disabled"), true);
    assert.equal(await evaluate("document.querySelector('#name').value"), 'Clara');
    await shot('closed');
    await host.send(hostPath, { action: 'close', closed: '0' });
    await wake();
    await wait("document.querySelector('.live-notice').hidden", 'notice disappears');
    assert.equal(await evaluate("document.querySelector('#save-button').disabled"), false);
    await host.send(hostPath, { action: 'close', closed: '1' });
    await wake();
    await wait("!document.querySelector('.live-notice').hidden", 'closed again');
    await submit('.live-notice button');
    assert.equal(await evaluate("document.querySelector('#vote-form')"), null, 'reloaded as closed');
    await host.send(hostPath, { action: 'close', closed: '0' });
    await wake();
    await wait("!document.querySelector('.live-notice').hidden", 'reopened notice');
    assert.match(await text('.live-notice'), /The poll is open again\./);
    await submit('.live-notice button');
    assert.equal(await evaluate("document.querySelector('#name').value"), 'Clara', 'the draft survives closing and reopening');
    pass('closing and reopening show a notice and keep the draft');

    // --- Own answer, changed elsewhere ------------------------------------------------------------------------------------------
    await evaluate(`${JSON.stringify(dates)}.forEach((d,i)=>document.querySelector('[data-day="'+d+'"] input[value='+['yes','maybe','no'][i]+']').checked=true)`);
    await submit('#save-button');
    await evaluate("document.querySelector('#code-dialog').close()");
    assert.equal(await evaluate("document.querySelector('.live-notice').hidden"), true);
    const clara = person();
    for (const { name, value } of (await cdp('Network.getCookies', { urls: [origin] })).cookies) if (name.startsWith('noxpoll_v_')) clara.jar[name] = value;
    await vote(clara, 'Clara', 'nnn');
    await wake();
    await wait("!document.querySelector('.live-notice').hidden", 'own answer notice');
    assert.match(await text('.live-notice'), /changed in another window/);
    assert.equal(await evaluate(`${one(`[data-day="${dates[0]}"] input[value=yes]`)}.checked`), true, 'the form is not overwritten');
    await submit('.live-notice button');
    assert.equal(await evaluate("location.search.includes('saved')"), false);
    assert.equal(await evaluate(`${one(`[data-day="${dates[0]}"] input[value=no]`)}.checked`), true);
    pass('an own answer changed elsewhere is announced, not overwritten');

    // --- Host: trying out who has to attend --------------------------------------------------------------------------------------
    await open(hostPath + '&lang=de', 390);
    await evaluate("[...document.querySelectorAll('[data-voter]')].find(b=>b.textContent==='Emil').click()");
    await wait("document.querySelector('tr.required')!==null&&!document.querySelector('.vote-row').style.viewTransitionName", 'selection drawn');
    await evaluate("[...document.querySelectorAll('[data-voter]')].find(b=>b.textContent.includes('Emil')).focus({preventScroll:true});document.querySelector('#matrix').scrollIntoView({block:'center',behavior:'instant'})");
    const place = () => evaluate("document.querySelector('#results-title').getBoundingClientRect().top");
    const before = await place();
    await anna.send(path, { action: 'withdraw' });
    for (const name of ['Emil', 'Fritz']) await vote(person(), name, 'yyy');
    await wake();
    await wait("document.querySelector('.live-toast.show')!==null", 'host toast');
    assert.equal(await toast(), '2 neue Antworten', 'the same name is another person');
    assert.deepEqual(await all('tr.required th'), ['★ Emil']);
    assert.equal(await evaluate('document.activeElement.textContent.slice(0,20)'), '★ Emil', 'keyboard focus stays');
    assert.ok(Math.abs(await place() - before) <= 1, 'the page does not move');
    assert.ok(await fits());
    assert.ok(await evaluate("document.querySelector('.live-toast').offsetHeight") < 50, 'the toast fits on one line');
    await shot('host-phone');
    pass('the host keeps selection, focus and scroll position');

    // --- Switched off, and deleted ------------------------------------------------------------------------------------------------
    await writeFile(join(work, 'live-off'), '');
    assert.equal((await live('')).status, 410);
    await rm(join(work, 'live-off'));
    await host.send(hostPath, { action: 'delete', confirmation: 'DELETE' });
    await wake();
    await wait("!document.querySelector('.live-notice').hidden", 'deleted notice');
    assert.match(await text('.live-notice'), /gibt es nicht mehr/);
    assert.equal(await count('.live-notice button'), 0);
    assert.deepEqual(exceptions, []);
    pass('the switch file works, a deleted poll ends the updates');
} finally {
    socket?.close();
    children.reverse().forEach(child => child.kill());
    await delay(200);
    await rm(work, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
process.exit(0);
