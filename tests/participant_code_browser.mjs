// Browser check for the participant code: saving, copying, opening and withdrawing an answer.
//
//   NOXPOLL_BROWSER=/usr/bin/google-chrome node tests/participant_code_browser.mjs [screenshot directory]
//
// A private PHP server with a temporary data file and a disposable browser profile are used.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const root = resolve(import.meta.dirname, '..');
const browserPath = process.env.NOXPOLL_BROWSER || process.env.EASYTIMER_BROWSER || 'google-chrome';
const work = await mkdtemp(join(tmpdir(), 'noxpoll-code-'));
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
    const id = 'CodeTest', dates = ['2030-06-05', '2030-06-06', '2030-06-07'];
    const voter = (name, choices, comment) => ({ name, votes: Object.fromEntries(dates.map((date, i) => [date, choices[i]])), proofHash: '0'.repeat(64), updatedAt: '2029-01-01T00:00:00+00:00', ...(comment ? { comment } : {}) });
    await writeFile(storage, JSON.stringify({ [id]: { id, title: 'Team-Essen', description: '', dates, ownerHash: '1'.repeat(64), closed: false,
        createdAt: new Date().toISOString().slice(0, 19) + '+00:00', retentionPolicy: 'anonymous_v1', voters: [voter('Max', ['yes', 'maybe', 'no']), voter('Kim', ['no', 'yes', 'yes'], 'Lieber mittags')] } }));

    // The code entry must not push the save button down.
    const ten = Array.from({ length: 10 }, (_, i) => `2030-06-${String(i + 3).padStart(2, '0')}`);
    const stored = JSON.parse(await readFile(storage, 'utf8'));
    stored.TenDates = { ...stored[id], id: 'TenDates', dates: ten, location: 'Wien', description: 'Eine Zeile', voters: Array.from({ length: 12 }, (_, i) => ({ name: `Person ${i + 1}`,
        votes: Object.fromEntries(ten.map((date, n) => [date, ['yes', 'maybe', 'no'][(i + n) % 3]])), proofHash: '0'.repeat(64), updatedAt: '2029-01-01T00:00:00+00:00', ...(i < 2 ? { comment: 'Kommentar' } : {}) })) };
    await writeFile(storage, JSON.stringify(stored));
    for (const language of ['de', 'en']) {
        await open(`/p/TenDates?lang=${language}`, 1366);
        await viewport(1366, 650);
        const bottom = await evaluate("document.querySelector('#save-button').getBoundingClientRect().bottom+scrollY");
        const without = await evaluate("(()=>{const e=document.querySelector('.enter-code');e.hidden=true;e.style.display='none';const y=document.querySelector('#save-button').getBoundingClientRect().bottom+scrollY;e.style.display='';return y})()");
        assert.equal(bottom, without, `the code entry takes no height of its own (${language})`);
        console.log(`INFO: ten dates, save button ends at ${Math.round(bottom)}px in a 650px window (${language})`);
    }

    await open(`/p/${id}?lang=de`, 390);
    assert.equal(await evaluate("document.querySelector('.enter-code').open"), false);
    const order = () => evaluate("(()=>{const y=s=>document.querySelector(s).getBoundingClientRect().top;return y('#name')<y('#views')&&y('#views')<y('.answer-head')})()");
    assert.equal(await order(), true, 'phones: name, view, dates');
    await viewport(1366, 800);
    assert.equal(await evaluate("document.querySelector('#views').parentElement.matches('.card-head')"), true, 'the desktop keeps the view next to the heading');
    await viewport(390);
    assert.equal(await order(), true, 'and back');
    await shot('1-before-voting-390');
    await evaluate(`document.querySelector('#name').value='Julia';document.querySelector('#name').dispatchEvent(new Event('input'));
        document.querySelectorAll('.vote-row input[value=yes]').forEach(input=>input.click())`);
    await submit('#save-button');
    const code = await evaluate("document.querySelector('#own-code').value");
    assert.equal(await evaluate("document.querySelector('#code-dialog').matches(':modal')&&document.querySelector('#code-dialog input').value"), code);
    assert.equal(await evaluate("document.activeElement.matches('#code-dialog .copy-btn')"), true);
    assert.ok(await evaluate("(()=>{const d=document.querySelector('#code-dialog'),i=d.querySelector('input');return d.scrollWidth<=d.clientWidth&&i.scrollWidth<=i.clientWidth})()"), 'the code fits the overlay');
    await shot('2a-overlay-390');
    await viewport(320, 640);
    assert.ok(await evaluate("(()=>{const i=document.querySelector('#code-dialog input');return i.scrollWidth<=i.clientWidth})()"), 'the code fits at 320');
    await shot('2a-overlay-320');
    await viewport(1366, 650);
    await shot('2a-overlay-1366');
    await viewport(390);
    await evaluate("document.querySelector('#code-dialog form button').click()");
    assert.equal(await evaluate("document.querySelector('#code-dialog').open"), false);
    pass('The first save opens the code in an overlay that can be closed');
    assert.match(code, /^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/);
    assert.ok(await evaluate("document.querySelector('.own-code').matches('.fresh')&&document.querySelector('.own-code').getBoundingClientRect().top<document.querySelector('#vote-form').getBoundingClientRect().top"));
    assert.ok(await fits());
    await evaluate("document.querySelector('.own-code').scrollIntoView({block:'center'})");
    await shot('2-saved-390');
    await evaluate("Object.defineProperty(navigator,'clipboard',{value:{writeText:async value=>{window.copied=value}},configurable:true});document.querySelector('.own-code .copy-btn').click()");
    await wait(`window.copied===${JSON.stringify(code)}`, 'copy code');
    pass('Saving shows the code, and the button copies it');

    await evaluate("document.querySelector('[data-language-option=en]').click()");
    await wait("document.documentElement.lang==='en'");
    assert.match(await text('.own-code'), /Your participant code:[\s\S]*In another browser/);
    assert.equal(await evaluate("document.querySelector('#own-code').value"), code);
    for (const width of [320, 1366]) {
        await open(`/p/${id}?lang=de&saved=1`, width);
        assert.ok(await fits(), `no sideways scrolling at ${width}`);
        await shot(`3-saved-${width}`);
    }
    await evaluate("document.querySelector('[data-theme-option=dark]').click()");
    await shot('3-saved-1366-dark');
    await evaluate("document.querySelector('[data-theme-option=light]').click()");
    await open(`/p/${id}?lang=de`, 1366);
    assert.ok(await evaluate("document.querySelector('.own-code').getBoundingClientRect().top>document.querySelector('#save-button').getBoundingClientRect().top"), 'below the form on later visits');
    await shot('4-later-visit-1366');
    pass('The code follows a language switch and moves below the form on later visits');

    // Another device: no participant cookie.
    await cdp('Network.enable');
    await cdp('Network.clearBrowserCookies');
    await open(`/p/${id}?lang=de`, 390);
    assert.equal(await evaluate("document.querySelector('.own-code')"), null);
    const enter = async value => {
        await evaluate(`document.querySelector('.enter-code').open=true;document.querySelector('.enter-code input[name=code]').value=${JSON.stringify(value)}`);
        await submit('.enter-code button');
    };
    await enter('AAAA-AAAA');
    assert.equal(await evaluate("document.querySelector('.enter-code').open"), true);
    assert.ok(await fits());
    await shot('5-wrong-code-390');
    await enter(code.toLowerCase().replace('-', ''));
    assert.equal(await evaluate("document.querySelector('#name').value"), 'Julia');
    assert.equal(await evaluate("document.querySelector('#own-code').value"), code);
    pass('The code opens the answer on another device');

    assert.ok(await fits());
    await evaluate("document.querySelector('.own-code').scrollIntoView({block:'center'})");
    await shot('5b-opened-390');

    await evaluate("document.querySelector('.vote-row input[value=no]').click()");
    await submit('#save-button');
    assert.equal(await evaluate("document.querySelector('#code-dialog')"), null, 'a later change does not open the overlay again');
    await open(`/p/${id}?lang=de`, 390);

    // An unsaved change must not come back after the answer is gone.
    await evaluate("document.querySelector('#comment').value='draft';document.querySelector('#comment').dispatchEvent(new Event('input'));document.querySelector('.withdraw').open=true;");
    await evaluate("scrollTo({top:document.querySelector('.withdraw').getBoundingClientRect().top+scrollY-500,behavior:'instant'})");
    await shot('6-withdraw-390');
    await submit('.withdraw button');
    assert.equal(await evaluate("document.querySelector('#name').value+document.querySelector('#comment').value"), '');
    assert.equal(await evaluate("document.querySelector('#draft-offer').hidden"), true);
    assert.equal(await text('.withdrawn-note'), '1 Antwort wurde zurückgezogen');
    assert.ok(!(await text('main')).includes('Julia'));
    await shot('7-withdrawn-390');
    await evaluate("scrollTo({top:document.querySelector('.withdrawn-note').getBoundingClientRect().top+scrollY-500,behavior:'instant'})");
    await shot('8-withdrawn-note-390');
    await evaluate("document.querySelector('[data-language-option=en]').click()");
    await wait("document.querySelector('.withdrawn-note').textContent==='1 answer was withdrawn'");
    assert.deepEqual(exceptions, []);
    pass('Withdrawing removes the answer and leaves only the counter');
} finally {
    try { socket?.close(); } catch { /* ignore */ }
    for (const child of children.reverse()) { try { child.kill(); } catch { /* ignore */ } }
    await delay(200);
    await rm(work, { recursive: true, force: true }).catch(() => {});
}
process.exit(0);
