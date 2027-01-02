// Browser check for the NoxPoll language switch without reload: every translated text follows the switch and equals the
// server-rendered page of the target language, unsaved input survives, failures leave view and URL untouched, rapid
// switches end in one consistent language, and the plain language links still work without JavaScript.
//
//   NOXPOLL_BROWSER=/usr/bin/google-chrome node tests/language_browser.mjs
// working tree or in var/ is read or written.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const root = resolve(import.meta.dirname, '..');
const browserPath = process.env.NOXPOLL_BROWSER || process.env.EASYTIMER_BROWSER || 'google-chrome';
const work = await mkdtemp(join(tmpdir(), 'noxpoll-language-'));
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
        // Leave the page first so that URLs differing only by the hash still load a new document.
        await cdp('Page.navigate', { url: 'about:blank' });
        await wait("location.href==='about:blank'", 'blank page');
        const before = await evaluate('performance.timeOrigin');
        await cdp('Page.navigate', { url: `${origin}${path}` });
        await wait(`performance.timeOrigin!==${before}&&document.readyState==='complete'&&document.body&&document.querySelector('#menu-button')!==null`, `load ${path}`);
    }
    const key = async (name, code, windowsVirtualKeyCode, text) => {
        await cdp('Input.dispatchKeyEvent', { type: 'keyDown', key: name, code, windowsVirtualKeyCode, ...(text ? { text } : {}) });
        await cdp('Input.dispatchKeyEvent', { type: 'keyUp', key: name, code, windowsVirtualKeyCode });
    };
    const tab = () => key('Tab', 'Tab', 9);
    const active = () => evaluate("(() => { const e = document.activeElement; return e ? (e.id || e.className || e.tagName) + (e.dataset?.themeOption ? ':' + e.dataset.themeOption : '') : ''; })()");
    const visible = selector => evaluate(`(() => { const e = document.querySelector(${JSON.stringify(selector)}); if (!e) return false; const s = getComputedStyle(e); const r = e.getBoundingClientRect(); return s.display !== 'none' && s.visibility !== 'hidden' && r.width > 0 && r.height > 0; })()`);
    const menuOpen = () => evaluate("!document.querySelector('#menu').hidden");
    const openMenu = async () => { if (!await menuOpen()) await evaluate("document.querySelector('#menu-button').click()"); await wait("!document.querySelector('#menu').hidden"); };
    const status = () => evaluate("document.querySelector('#menu-status').textContent");
    const shownLanguage = () => evaluate("[document.documentElement.lang, document.body.dataset.lang, new URL(location.href).searchParams.get('lang') ?? location.pathname.split('/')[1]].join('|')");
    const clickLanguage = target => evaluate(`document.querySelector('[data-language-option="${target}"]').click()`);
    const settle = (target, label) => wait(`document.documentElement.lang==='${target}'&&document.querySelector('#menu').getAttribute('aria-busy')===null`, label || `language ${target} shown`);
    // Everything a reader or a screen reader gets: text nodes plus the localized attributes, minus form values and the status line.
    const snapshot = () => evaluate(`(() => {
        const out = [document.documentElement.lang, document.body.dataset.lang, document.title, document.querySelector('meta[name="description"]').content, 'C:' + document.querySelector('link[rel=canonical]')?.href];
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
        for (let node; (node = walker.nextNode());) {
            const parent = node.parentElement;
            if (parent.closest('script,style,#menu-status,#selected-dates,#calendar-grid,#cal-month,#create-status,.num') || !node.textContent.trim()) continue;
            out.push('T:' + node.textContent.trim().replace(/\\s+/g, ' '));
        }
        document.querySelectorAll('[aria-label],[title],[placeholder],[aria-current],[data-lang-href],[data-language-option],[lang]').forEach(el => {
            if (el.closest('#calendar-grid,#selected-dates')) return;
            const attributes = ['aria-label', 'title', 'placeholder', 'aria-current', 'lang'].map(name => name + '=' + el.getAttribute(name));
            out.push('A:' + el.tagName + (el.id ? '#' + el.id : '') + ' ' + attributes.join(' ') + (el.matches('a') ? ' href=' + el.getAttribute('href') : '') + ' active=' + el.classList.contains('active'));
        });
        out.push('M:' + document.querySelector('#cal-month')?.textContent);
        return out;
    })()`);
    const diff = (a, b) => a.map((line, index) => line === b[index] ? null : `${index}: ${JSON.stringify(line)} != ${JSON.stringify(b[index])}`).filter(Boolean).concat(a.length === b.length ? [] : [`length ${a.length} != ${b.length}`]).slice(0, 6);
    async function switchEquals(path, from, to, label) {
        await open(path.replace('LANG', from));
        await openMenu();
        await clickLanguage(to);
        await settle(to, `${label}: ${to} shown`);
        const switched = await snapshot();
        await open(path.replace('LANG', to));
        const fresh = await snapshot();
        assert.deepEqual(diff(switched, fresh), [], `${label}: ${from} -> ${to} equals the server-rendered page`);
    }

    // --- 1. Endpoint ------------------------------------------------------------------------------------------------------------
    const bad = await fetch(`${origin}/?i18n=1&lang=fr`);
    assert.equal(bad.status, 400, 'unsupported language is rejected');
    const good = await fetch(`${origin}/?i18n=1&lang=en`);
    assert.equal(good.status, 200);
    assert.match(good.headers.get('content-type'), /application\/json/);
    assert.match(good.headers.get('set-cookie') || '', /noxpoll_lang=en/, 'the endpoint stores the language');
    const payload = await good.json();
    assert.equal(payload.lang, 'en');
    assert.deepEqual(payload.dict.people, ['person', 'people']);
    assert.equal(payload.dict.shortDays.length, 7);
    assert.ok(!JSON.stringify(payload).includes('manage='), 'no host link or token in the response');
    pass('The endpoint returns the dictionary of one language, stores the language and rejects unknown ones');

    // --- 2. Poll fixture: host view, one voter, a second voter ---------------------------------------------------------------------
    await open('/de/');
    await evaluate(`(() => { document.querySelector('#title').value = 'Sprachtest'; document.querySelector('#description').value = 'Beschreibung'; const days = [...document.querySelectorAll('#calendar-grid button.day:not(:disabled)')]; days[0].click(); })()`);
    await evaluate("document.querySelector('#calendar-grid button.day:not(:disabled)[aria-pressed=false]').click()");
    await evaluate("document.querySelector('#create-button').click()");
    await wait("location.pathname.startsWith('/p/')&&location.search.includes('manage=')");
    const hostUrl = await evaluate('location.pathname + location.search');
    const pollPath = await evaluate('location.pathname');
    const vote = async name => {
        await open(`${pollPath}?lang=de`);
        await evaluate(`(() => { document.querySelector('#name').value = ${JSON.stringify(name)}; document.querySelectorAll('.vote-row').forEach((row, i) => row.querySelector(i ? '.answer.no input' : '.answer.yes input').click()); })()`);
        await evaluate("document.querySelector('#vote-form .primary').click()");
        await wait("location.search.includes('saved=1')&&document.readyState==='complete'"); // the page drops the sent draft while loading
        await cdp('Network.clearBrowserCookies');
    };
    await cdp('Network.enable');
    await vote('Ada');
    pass('Poll fixture created');

    // --- 3. Equivalence with the server-rendered page, both directions ---------------------------------------------------------------
    await switchEquals('/LANG/', 'de', 'en', 'home');
    await switchEquals('/LANG/', 'en', 'de', 'home');
    // Information pages carry one language; the switch is a plain link to the other address.
    for (const [page, from, to] of [['faq', 'de', 'en'], ['about', 'en', 'de'], ['imprint', 'de', 'en'], ['privacy', 'en', 'de'], ['unknown', 'de', 'en']]) {
        await open(`/${from}/${page}/`);
        await openMenu(); await clickLanguage(to);
        await wait(`location.pathname==='/${to}/${page === 'unknown' ? '' : page + '/'}'&&document.readyState==='complete'&&document.documentElement.lang==='${to}'`, `${page}: ${to}`);
        assert.equal(await evaluate("document.querySelectorAll('h1').length"), 1, `${page}: one heading`);
    }
    // Style sheet and scripts load below /de/faq/ too, and a way back stored by the previous version still works.
    await open('/de/');
    await evaluate("sessionStorage.setItem('noxpoll-back', JSON.stringify({ kind: 'create', url: '/?lang=de' }))");
    await open('/en/faq/');
    assert.deepEqual(await evaluate("[document.styleSheets[0].cssRules.length > 0, document.querySelector('#back-link').getAttribute('href')]"), [true, '/en/']);
    // The switch also updates what a browser shares.
    await open('/de/');
    await openMenu(); await clickLanguage('en'); await settle('en');
    assert.deepEqual(await evaluate("[location.pathname + location.search, document.querySelector('link[rel=canonical]').href, document.querySelector('meta[property=\"og:url\"]').content, document.querySelector('.brand').getAttribute('href')]"),
        ['/en/', `${origin}/en/`, `${origin}/en/`, '/en/']);
    // These answer 404; the dictionary comes from its own address, so the switch works the same.
    for (const path of ['/p/Unknown1?lang=LANG']) {
        assert.equal((await fetch(origin + path.replace('LANG', 'de'))).status, 404, `${path} is a 404`);
        await switchEquals(path, 'de', 'en', `not found ${path}`);
        await switchEquals(path, 'en', 'de', `not found ${path}`);
    }
    await switchEquals(`${pollPath}?lang=LANG`, 'de', 'en', 'poll (guest, one voter)');
    await switchEquals(`${pollPath}?lang=LANG`, 'en', 'de', 'poll (guest, one voter)');
    await switchEquals(`${hostUrl}&lang=LANG`.replace(/lang=[a-z]{2}&/, ''), 'de', 'en', 'poll (host)');
    await vote('Bob');
    await switchEquals(`${pollPath}?lang=LANG`, 'de', 'en', 'poll (guest, two voters)');
    await switchEquals(`${pollPath}?lang=LANG`, 'en', 'de', 'poll (guest, two voters)');
    await open(`${pollPath}?lang=en`);
    assert.match(await evaluate("document.querySelector('.meta').textContent"), /2 dates.*2 people/s, 'plural forms in English');
    await openMenu(); await clickLanguage('de'); await settle('de');
    assert.match(await evaluate("document.querySelector('.meta').textContent"), /2 Termine.*2 Personen/s, 'plural forms follow the switch');
    pass('Information pages switch by address; after an in-place switch every page (home, unknown poll, poll as guest and host, one and two voters) equals the server-rendered page of the target language, in both directions');

    // --- 4. Input, selection, focus, URL ------------------------------------------------------------------------------------------
    await open('/de/#kalender');
    await evaluate(`(() => { document.querySelector('#title').value = 'Halbfertig'; document.querySelector('#description').value = 'Notiz'; const days = [...document.querySelectorAll('#calendar-grid button.day:not(:disabled)')]; days[1].click(); })()`);
    await evaluate("document.querySelectorAll('#calendar-grid button.day:not(:disabled)')[3].click()");
    await openMenu();
    await evaluate("document.querySelector('[data-language-option=en]').focus()");
    await key('Enter', 'Enter', 13, '\r');
    await settle('en');
    const kept = await evaluate(`({ title: document.querySelector('#title').value, description: document.querySelector('#description').value, count: document.querySelector('#selected-count').textContent,
        chips: [...document.querySelectorAll('#selected-dates .chip-remove')].map(e => e.textContent), removeLabels: [...document.querySelectorAll('#selected-dates .chip-remove')].map(e => e.getAttribute('aria-label')),
        pressed: document.querySelectorAll('#calendar-grid button[aria-pressed=true]').length, menuOpen: !document.querySelector('#menu').hidden,
        focus: document.activeElement.dataset.languageOption, current: document.querySelector('[data-language-option=en]').getAttribute('aria-current'), url: location.pathname + location.search + location.hash,
        disabled: document.querySelector('#create-button').disabled, month: document.querySelector('#cal-month').textContent })`);
    assert.equal(kept.title, 'Halbfertig'); assert.equal(kept.description, 'Notiz'); assert.equal(kept.count, '2'); assert.equal(kept.pressed, 2);
    assert.equal(kept.menuOpen, true, 'menu stays open'); assert.equal(kept.focus, 'en', 'focus stays on the chosen language'); assert.equal(kept.current, 'true');
    assert.equal(kept.url, '/en/#kalender', 'lang changes after success only; hash kept'); assert.equal(kept.disabled, false);
    assert.ok(kept.chips.every(text => /^[A-Z][a-z]{2} \d{1,2}$/.test(text)), `chips use English dates (${kept.chips})`);
    assert.ok(kept.removeLabels.every(text => text.startsWith('Remove ')), 'remove buttons are announced in English');
    assert.match(kept.month, /^(January|February|March|April|May|June|July|August|September|October|November|December) \d{4}( – (January|February|March|April|May|June|July|August|September|October|November|December) \d{4})?$/);
    assert.equal(await status(), 'Language: English', 'a short localized status is announced');
    pass('A switch by keyboard keeps typed text, selected dates, the open menu and the focus; chips, labels and month follow; the address is updated and the hash kept afterwards');
    await openMenu(); await clickLanguage('de'); await settle('de');
    assert.equal(await status(), 'Sprache: Deutsch');
    assert.equal(await evaluate("document.querySelector('#title').value"), 'Halbfertig');
    assert.ok((await evaluate("document.querySelector('#selected-dates .chip-remove').getAttribute('aria-label')")).startsWith('Entfernen '));
    // Host route: the other parameters stay.
    await open(hostUrl);
    await openMenu(); await clickLanguage('en'); await settle('en');
    const hostQuery = await evaluate("Object.fromEntries(new URL(location.href).searchParams)");
    assert.equal(hostQuery.lang, 'en'); assert.ok(hostQuery.manage, 'manage parameter kept'); assert.equal(await evaluate('location.pathname'), pollPath);
    pass('Route and other parameters survive the URL update');

    // --- 5. Failure: view, inputs, focus and URL stay; the menu reports it ----------------------------------------------------------
    const failures = {
        'network error': "() => Promise.reject(new TypeError('offline'))",
        'HTTP 500': "() => Promise.resolve(new Response('boom', { status: 500 }))",
        'not JSON': "() => Promise.resolve(new Response('<html>', { status: 200 }))",
        'wrong language': "() => Promise.resolve(new Response(JSON.stringify({ lang: 'de', dict: {} }), { status: 200 }))",
        'incomplete dictionary': `async (url) => { const real = await window.__fetch(url); const body = await real.json(); delete body.dict.menuFaq; delete body.dict.copy; return new Response(JSON.stringify(body), { status: 200 }); }`,
        'wrong array size': `async (url) => { const real = await window.__fetch(url); const body = await real.json(); body.dict.months = body.dict.months.slice(1); return new Response(JSON.stringify(body), { status: 200 }); }`,
    };
    for (const [name, replacement] of Object.entries(failures)) {
        await open('/de/');
        await evaluate("window.__fetch = window.fetch.bind(window)");
        await evaluate(`window.fetch = (${replacement})`);
        await openMenu();
        await evaluate("document.querySelector('[data-language-option=en]').focus()");
        const before = await snapshot();
        await evaluate("document.querySelector('[data-language-option=en]').click()");
        await wait("document.querySelector('#menu-status').textContent!==''&&document.querySelector('#menu').getAttribute('aria-busy')===null", `${name}: error shown`);
        assert.equal(await status(), 'Die Sprache konnte nicht gewechselt werden. Bitte versuche es erneut.', `${name}: error in the visible language`);
        assert.equal(await evaluate("document.querySelector('#menu-status').dataset.state"), 'error');
        assert.deepEqual(diff(await snapshot(), before), [], `${name}: view unchanged`);
        assert.equal(await shownLanguage(), 'de|de|de', `${name}: language and URL unchanged`);
        assert.equal(await menuOpen(), true); assert.equal(await evaluate("document.activeElement.dataset.languageOption"), 'en', `${name}: focus kept`);
        await evaluate('window.fetch = window.__fetch');
        await clickLanguage('en'); await settle('en');
        assert.equal(await evaluate("document.querySelector('#menu-status').dataset.state === undefined"), true, `${name}: the error clears after a successful retry`);
    }
    pass('Network error, HTTP 500, invalid JSON, wrong language, missing keys and wrong array sizes leave view, inputs, focus, menu and URL untouched and report in the menu; a retry works');
    await open('/de/');
    await evaluate(`(() => { document.querySelector('#title').value = 'Bleibt'; window.fetch = () => Promise.reject(new Error('x')); })()`);
    await openMenu(); await clickLanguage('en');
    await wait("document.querySelector('#menu-status').textContent!==''");
    assert.equal(await evaluate("document.querySelector('#title').value"), 'Bleibt');
    pass('Typed input survives a failed switch');

    // --- 6. Rapid switching -----------------------------------------------------------------------------------------------------------
    const slowEnglish = "(() => { window.__requests = []; const real = window.fetch.bind(window); window.fetch = async (url, options) => { const target = new URL(url, location.href).searchParams.get('lang'); window.__requests.push(target); if (target === 'en') await new Promise(done => setTimeout(done, 700)); return real(url, options); }; })()";
    for (const sequence of [['en', 'de'], ['en', 'de', 'en'], ['en', 'de', 'en', 'de']]) {
        await open('/de/#h');
        await evaluate(slowEnglish);
        await evaluate("document.querySelector('#title').value = 'Eingabe'");
        await openMenu();
        for (const target of sequence) { await clickLanguage(target); await delay(60); }
        const finalLanguage = sequence.at(-1);
        await settle(finalLanguage, `rapid ${sequence.join('>')}`);
        await delay(300);
        assert.equal(await shownLanguage(), `${finalLanguage}|${finalLanguage}|${finalLanguage}`, `${sequence.join('>')}: visible language, html lang and address agree`);
        assert.equal(await evaluate('location.hash'), '#h');
        assert.equal(await evaluate("document.querySelector('#title').value"), 'Eingabe');
        const expected = await snapshot();
        // Reload without ?lang=: the stored language decides and must equal what was shown last.
        await open('/');
        assert.equal(await evaluate('document.documentElement.lang'), finalLanguage, `${sequence.join('>')}: after a reload the stored language is ${finalLanguage}`);
        await open(`/${finalLanguage}/#h`);
        assert.deepEqual(diff(expected, await snapshot()), [], `${sequence.join('>')}: shown page equals the final language page`);
    }
    // DE -> EN -> DE while EN still loads: the last click on DE must count although DE is still displayed.
    await open('/de/');
    await evaluate(slowEnglish);
    await openMenu(); await clickLanguage('en'); await delay(100);
    assert.equal(await evaluate('document.documentElement.lang'), 'de', 'EN still loading, DE displayed');
    await clickLanguage('de');
    await wait("window.__requests.length>=2&&document.querySelector('#menu').getAttribute('aria-busy')===null&&document.documentElement.lang==='de'", 'DE wins');
    assert.deepEqual(await evaluate('window.__requests'), ['en', 'de'], 'EN was loading, then DE was requested');
    await open('/');
    assert.equal(await evaluate('document.documentElement.lang'), 'de', 'stored language is DE');
    pass('Rapid switches (EN>DE, EN>DE>EN, EN>DE>EN>DE; DE>EN>DE while EN loads): the last click wins; visible language, html lang, address and the language after a reload agree');

    // --- 7. Without JavaScript the language links still navigate ------------------------------------------------------------------------
    await open('/de/faq/');
    const hrefs = await evaluate("[...document.querySelectorAll('[data-language-option]')].map(a => a.getAttribute('href'))");
    assert.deepEqual(hrefs, ['/de/faq/', '/en/faq/']);
    await cdp('Emulation.setScriptExecutionDisabled', { value: true });
    const before = await evaluate('performance.timeOrigin').catch(() => 0);
    await cdp('Page.navigate', { url: `${origin}${hrefs[1]}` });
    await delay(500);
    await cdp('Emulation.setScriptExecutionDisabled', { value: false });
    await wait("document.documentElement.lang==='en'&&location.pathname==='/en/faq/'", 'plain link navigation');
    assert.equal(await evaluate("document.querySelector('h1').textContent"), 'Frequently asked questions');
    pass('The plain language links navigate without JavaScript');
    // A modified click keeps the browser default (no interception).
    await open('/de/');
    assert.equal(await evaluate(`(() => { const link = document.querySelector('[data-language-option=en]'); const event = new MouseEvent('click', { bubbles: true, cancelable: true, ctrlKey: true, button: 0 }); link.dispatchEvent(event); return event.defaultPrevented; })()`), false, 'Ctrl+click is not intercepted');
    pass('Modified clicks are left to the browser');

    assert.deepEqual(exceptions, [], 'no uncaught page exceptions');
    pass('No uncaught page exceptions');
} finally {
    try { socket?.close(); } catch { /* ignore */ }
    for (const child of children.reverse()) { try { child.kill(); } catch { /* ignore */ } }
    await delay(200);
    await rm(work, { recursive: true, force: true }).catch(() => {});
}
process.exit(0);
