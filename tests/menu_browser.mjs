// Browser check for the NoxPoll application menu (menu pilot): language and appearance groups, information
// links, the "New poll" entry on both sides of the 720 px breakpoint, keyboard operation and focus return.
//
//   NOXPOLL_BROWSER=/usr/bin/google-chrome node tests/menu_browser.mjs
//
// A private PHP server with a temporary data file and a disposable browser profile are used; nothing in the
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
const work = await mkdtemp(join(tmpdir(), 'noxpoll-menu-'));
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
    const key = async (name, code, windowsVirtualKeyCode, text) => {
        await cdp('Input.dispatchKeyEvent', { type: 'keyDown', key: name, code, windowsVirtualKeyCode, ...(text ? { text } : {}) });
        await cdp('Input.dispatchKeyEvent', { type: 'keyUp', key: name, code, windowsVirtualKeyCode });
    };
    const tab = () => key('Tab', 'Tab', 9);
    const active = () => evaluate("(() => { const e = document.activeElement; return e ? (e.id || e.className || e.tagName) + (e.dataset?.themeOption ? ':' + e.dataset.themeOption : '') : ''; })()");
    const visible = selector => evaluate(`(() => { const e = document.querySelector(${JSON.stringify(selector)}); if (!e) return false; const s = getComputedStyle(e); const r = e.getBoundingClientRect(); return s.display !== 'none' && s.visibility !== 'hidden' && r.width > 0 && r.height > 0; })()`);
    const menuOpen = () => evaluate("!document.querySelector('#menu').hidden");
    const openMenu = async () => { if (!await menuOpen()) await evaluate("document.querySelector('#menu-button').click()"); await wait("!document.querySelector('#menu').hidden"); };
    const COPY = {
        de: { language: 'Sprache', appearance: 'Darstellung', info: 'Information', names: { de: 'Deutsch', en: 'Englisch' }, themes: { light: 'Hell', dark: 'Dunkel', system: 'System' }, about: 'Über', faq: 'FAQ', imprint: 'Impressum', privacy: 'Datenschutz', toggle: 'Menü', newPoll: 'Neue Umfrage' },
        en: { language: 'Language', appearance: 'Appearance', info: 'Information', names: { de: 'German', en: 'English' }, themes: { light: 'Light', dark: 'Dark', system: 'System' }, about: 'About', faq: 'FAQ', imprint: 'Imprint', privacy: 'Privacy', toggle: 'Menu', newPoll: 'New poll' },
    };

    // --- 1. The 720 px breakpoint: exactly one entry point, reachable by keyboard ------------------------------------------------
    for (const language of ['de', 'en']) {
        for (const width of [1280, 768, 722, 721, 720, 719, 375, 320]) {
            const narrow = width <= 720;
            await open(`/?lang=${language}`, width);
            assert.equal(await evaluate('innerWidth'), width, `viewport ${width}`);
            // Menu closed: the header link is visible exactly above the breakpoint; the menu row is never visible while closed.
            assert.equal(await visible('.nav-new'), !narrow, `${language} ${width}px: header "New poll" visible only above 720 px`);
            assert.equal(await visible('.menu-new'), false, `${language} ${width}px: the menu entry is not visible while the menu is closed`);
            // Menu open.
            await openMenu();
            assert.equal(await visible('.menu-new'), narrow, `${language} ${width}px: menu "New poll" visible only up to 720 px`);
            assert.equal(await visible('.nav-new'), !narrow, `${language} ${width}px: the header entry is independent of the menu state`);
            assert.equal(await evaluate("[...document.querySelectorAll('.nav-new, .menu-new')].filter(e => { const s = getComputedStyle(e), r = e.getBoundingClientRect(); return s.display !== 'none' && r.width > 0; }).length"), 1, `${language} ${width}px: exactly one visible entry`);
            // Keyboard reachability: tab from the top of the document through the header and the open menu.
            await evaluate("document.activeElement?.blur(); window.scrollTo(0, 0)");
            const stops = [];
            for (let step = 0; step < 14; step++) { await tab(); stops.push(await active()); }
            const reached = stops.filter(name => name === 'nav-new' || name === 'menu-new');
            assert.deepEqual(reached, [narrow ? 'menu-new' : 'nav-new'], `${language} ${width}px: only the intended entry is reachable by Tab (${stops.join(' > ')})`);
            assert.equal(await evaluate(`document.querySelector(${JSON.stringify(narrow ? '.menu-new' : '.nav-new')}).getAttribute('href')`), '/');
            assert.equal(await evaluate(`document.querySelector(${JSON.stringify(narrow ? '.menu-new' : '.nav-new')}).textContent.trim()`), COPY[language].newPoll);
        }
    }
    pass('"New poll" is visible exactly once and keyboard-reachable once at 1280, 768, 722, 721, 720, 719, 375 and 320 px in DE and EN (menu entry up to 720 px, header above)');
    // The entry leads to a fresh creation page.
    await open('/?lang=en', 720);
    await openMenu();
    await evaluate("document.querySelector('.menu-new').click()");
    await wait("location.pathname==='/'&&document.querySelector('#create-form')!==null");
    pass('The menu entry opens the poll creation page');

    // --- 2. Labels, groups and states in both languages --------------------------------------------------------------------------
    for (const language of ['de', 'en']) {
        const copy = COPY[language];
        await open(`/?lang=${language}`, 1280);
        assert.equal(await evaluate("document.querySelector('#menu-button').getAttribute('aria-label')"), copy.toggle);
        assert.equal(await evaluate("document.querySelector('#menu-button').getAttribute('aria-expanded')"), 'false');
        await openMenu();
        assert.equal(await evaluate("document.querySelector('#menu-button').getAttribute('aria-expanded')"), 'true');
        const groups = await evaluate("[...document.querySelectorAll('.menu-group')].map(g => ({ role: g.getAttribute('role'), label: document.getElementById(g.getAttribute('aria-labelledby')).textContent }))");
        assert.deepEqual(groups, [{ role: 'group', label: copy.language }, { role: 'group', label: copy.appearance }], `${language}: two labelled groups`);
        assert.equal(await evaluate("document.querySelector('.menu-info').getAttribute('aria-label')"), copy.info);
        const languages = await evaluate("[...document.querySelectorAll('.menu-group:first-child .menu-row a')].map(a => ({ text: a.textContent, lang: a.lang, label: a.getAttribute('aria-label'), title: a.title, current: a.getAttribute('aria-current'), href: a.getAttribute('href') }))");
        assert.deepEqual(languages.map(({ text, lang, label, title }) => ({ text, lang, label, title })), [
            { text: 'DE', lang: 'de', label: copy.names.de, title: copy.names.de }, { text: 'EN', lang: 'en', label: copy.names.en, title: copy.names.en }]);
        assert.deepEqual(languages.map(entry => entry.current), language === 'de' ? ['true', null] : [null, 'true'], `${language}: aria-current is rendered on the active language only, by the server`);
        assert.deepEqual(languages.map(entry => entry.href), ['/?lang=de', '/?lang=en']);
        const themes = await evaluate("[...document.querySelectorAll('[data-theme-option]')].map(b => ({ option: b.dataset.themeOption, label: b.getAttribute('aria-label'), title: b.title, text: b.textContent.trim(), icon: b.querySelector('svg') !== null }))");
        assert.deepEqual(themes, ['light', 'dark', 'system'].map(option => ({ option, label: copy.themes[option], title: copy.themes[option], text: '', icon: true })), `${language}: icon buttons carry localized names`);
        assert.equal(await evaluate("document.querySelectorAll('[data-theme-option][aria-pressed=true]').length"), 1);
        const info = await evaluate("[...document.querySelectorAll('.menu-info a')].map(a => ({ text: a.textContent, href: a.getAttribute('href'), current: a.getAttribute('aria-current') }))");
        assert.deepEqual(info, [{ text: copy.about, href: `/?page=about&lang=${language}`, current: null }, { text: copy.faq, href: `/?page=faq&lang=${language}`, current: null }, { text: copy.imprint, href: `/?page=imprint&lang=${language}`, current: null }, { text: copy.privacy, href: `/?page=privacy&lang=${language}`, current: null }], `${language}: information links keep the language`);
    }
    pass('Groups, localized names, aria-current (server-rendered) and information links are correct in DE and EN');

    // Information pages: aria-current="page", language switch stays on the page, links keep the language.
    for (const page of ['faq', 'about', 'imprint', 'privacy']) {
        for (const language of ['de', 'en']) {
            await open(`/?page=${page}&lang=${language}`, 1280);
            await openMenu();
            const state = await evaluate(`({ current: [...document.querySelectorAll('.menu-info a[aria-current=page]')].map(a => a.getAttribute('href')),
                switches: [...document.querySelectorAll('.menu-group:first-child .menu-row a')].map(a => a.getAttribute('href')) })`);
            assert.deepEqual(state.current, [`/?page=${page}&lang=${language}`], `${page} ${language}: the current page is marked`);
            assert.deepEqual(state.switches, [`/?page=${page}&lang=de`, `/?page=${page}&lang=en`], `${page} ${language}: the language links stay on the page`);
        }
    }
    // A language link keeps the page and switches the interface.
    await open('/?page=faq&lang=de', 1280);
    await openMenu();
    await evaluate("document.querySelector('.menu-group:first-child .menu-row a[lang=en]').click()");
    await wait("document.documentElement?.lang==='en'&&location.search.includes('page=faq')&&document.querySelector('h1')?.textContent==='Frequently asked questions'");
    await openMenu();
    assert.equal(await evaluate("document.querySelector('.menu-row a[aria-current=true]').lang"), 'en');
    pass('Information pages mark the current link; the language links stay on the page and switch the interface');

    // A poll page (host view) keeps its own route in the language links and uses the language in the information links.
    await open('/?lang=de', 1280);
    await evaluate(`(() => { document.querySelector('#title').value = 'Menü-Pilot'; document.querySelector('#calendar-grid button.day:not(:disabled)').click(); })()`);
    await evaluate("document.querySelector('#create-button').click()");
    await wait("location.pathname.startsWith('/p/')");
    await wait("document.querySelector('#menu-button')!==null");
    await openMenu();
    const pollPath = await evaluate('location.pathname');
    const pollState = await evaluate(`({ switches: [...document.querySelectorAll('.menu-group:first-child .menu-row a')].map(a => new URL(a.href).pathname + new URL(a.href).searchParams.get('lang')),
        info: [...document.querySelectorAll('.menu-info a')].map(a => a.getAttribute('href')) })`);
    assert.deepEqual(pollState.switches, [`${pollPath}de`, `${pollPath}en`], 'poll page: language links keep the poll route');
    assert.deepEqual(pollState.info, ['/?page=about&lang=de', '/?page=faq&lang=de', '/?page=imprint&lang=de', '/?page=privacy&lang=de']);
    pass('A poll page keeps its route in the language links and the language in the information links');

    // --- 3. Appearance: all three modes, persistence, system mode follows the emulated colour scheme ---------------------------------
    const background = () => evaluate("getComputedStyle(document.body).backgroundColor");
    const LIGHT = 'rgb(246, 248, 252)', DARK = 'rgb(16, 23, 34)';
    await open('/?lang=de', 1280);
    await evaluate("localStorage.removeItem('noxpoll-theme')");
    for (const emulated of ['light', 'dark']) {
        await scheme(emulated);
        await open('/?lang=de', 1280);
        assert.equal(await evaluate("document.documentElement.dataset.theme"), 'system', `default theme is system (${emulated})`);
        assert.equal(await evaluate("document.querySelector('[data-theme-option=system]').getAttribute('aria-pressed')"), 'true');
        assert.equal(await background(), emulated === 'dark' ? DARK : LIGHT, `system follows ${emulated}`);
        for (const mode of ['light', 'dark', 'system']) {
            await openMenu();
            await evaluate(`document.querySelector('[data-theme-option=${mode}]').click()`);
            const state = await evaluate(`({ attribute: document.documentElement.dataset.theme, stored: localStorage.getItem('noxpoll-theme'),
                pressed: [...document.querySelectorAll('[data-theme-option]')].filter(b => b.getAttribute('aria-pressed') === 'true').map(b => b.dataset.themeOption) })`);
            assert.deepEqual(state, { attribute: mode, stored: mode, pressed: [mode] }, `${mode} (emulated ${emulated})`);
            assert.equal(await background(), mode === 'system' ? (emulated === 'dark' ? DARK : LIGHT) : mode === 'dark' ? DARK : LIGHT, `${mode} background (emulated ${emulated})`);
            // Persistence across a real reload.
            await open('/?lang=en', 1280);
            const after = await evaluate("({ attribute: document.documentElement.dataset.theme, pressed: [...document.querySelectorAll('[data-theme-option][aria-pressed=true]')].map(b => b.dataset.themeOption) })");
            assert.deepEqual(after, { attribute: mode, pressed: [mode] }, `${mode} survives a reload and a language change (emulated ${emulated})`);
        }
    }
    await scheme('light');
    pass('Hell, Dunkel and System set, mark (aria-pressed), persist and follow the emulated colour scheme in System mode');

    // --- 4. Keyboard operation, Escape and focus return ----------------------------------------------------------------------------
    for (const width of [1280, 375]) {
        await open('/?lang=en', width);
        await evaluate("document.querySelector('#menu-button').focus()");
        await key('Enter', 'Enter', 13, '\r');
        await wait("!document.querySelector('#menu').hidden");
        assert.equal(await evaluate("document.querySelector('#menu-button').getAttribute('aria-expanded')"), 'true', `${width}px: Enter opens the menu`);
        await tab();
        assert.equal(await evaluate("document.activeElement.getAttribute('href')"), width <= 720 ? '/' : '/?lang=de', `${width}px: Tab moves to the first menu entry`);
        assert.equal(await evaluate("document.querySelector('#menu').contains(document.activeElement)"), true, `${width}px: focus is inside the menu`);
        await key('Escape', 'Escape', 27);
        assert.equal(await menuOpen(), false, `${width}px: Escape closes the menu`);
        assert.equal(await active(), 'menu-button', `${width}px: Escape returns focus to the menu button`);
        // Escape from a deep position (theme button) also returns to the button.
        await key('Enter', 'Enter', 13, '\r');
        await evaluate("document.querySelector('[data-theme-option=dark]').focus()");
        await key(' ', 'Space', 32, ' ');
        assert.equal(await evaluate("document.documentElement.dataset.theme"), 'dark', `${width}px: Space activates a theme button`);
        assert.equal(await evaluate("document.querySelector('[data-theme-option=dark]').getAttribute('aria-pressed')"), 'true');
        await key('Escape', 'Escape', 27);
        assert.equal(await active(), 'menu-button', `${width}px: Escape from a theme button returns focus to the menu button`);
        assert.equal(await evaluate("document.querySelector('#menu-button').getAttribute('aria-expanded')"), 'false');
        // A closed menu has no focusable content.
        await evaluate("document.activeElement.blur(); window.scrollTo(0, 0)");
        let focusedInMenu = false;
        for (let step = 0; step < 8; step++) { await tab(); focusedInMenu ||= await evaluate("document.querySelector('#menu').contains(document.activeElement)"); }
        assert.equal(focusedInMenu, false, `${width}px: no menu item is focusable while the menu is closed`);
        // Outside click closes.
        await openMenu();
        await evaluate("document.querySelector('main').click()");
        assert.equal(await menuOpen(), false, `${width}px: a click outside closes the menu`);
        // Enter on the language link switches the language.
        await openMenu();
        await evaluate("document.querySelector('.menu-row a[lang=de]').focus()");
        await key('Enter', 'Enter', 13, '\r');
        await wait("document.documentElement?.lang==='de'");
        assert.equal(await evaluate("document.querySelector('#menu-button').getAttribute('aria-label')"), 'Menü', `${width}px: Enter on a language link switches the interface`);
        await evaluate("localStorage.setItem('noxpoll-theme', 'system')");
    }
    pass('Enter and Space operate the menu, Escape closes it and returns focus to the button, outside click closes, language links work with Enter');

    // --- 5. Layout: nothing overflows, targets keep their minimum size, groups stack when they do not fit -------------------------------
    for (const language of ['de', 'en']) {
        for (const width of [1280, 721, 720, 375, 320, 280]) {
            await open(`/?lang=${language}`, width);
            await openMenu();
            const layout = await evaluate(`(() => {
                const menu = document.querySelector('#menu').getBoundingClientRect();
                const targets = [...document.querySelectorAll('#menu a, #menu button')].filter(e => e.getBoundingClientRect().width > 0).map(e => { const r = e.getBoundingClientRect(); return { width: r.width, height: r.height, name: e.textContent.trim() || e.getAttribute('aria-label') }; });
                const groups = [...document.querySelectorAll('.menu-group')].map(g => g.getBoundingClientRect());
                const m = document.querySelector('#menu');
                return { left: menu.left, right: menu.right, innerWidth, page: document.documentElement.scrollWidth - innerWidth, menuOverflow: m.scrollWidth - m.clientWidth,
                    small: targets.filter(t => t.height < 44 || t.width < 44), stacked: groups[1].top > groups[0].bottom - 1, groupsInside: groups.every(g => g.left >= menu.left && g.right <= menu.right) };
            })()`);
            assert.ok(layout.left >= 0 && layout.right <= layout.innerWidth, `${language} ${width}px: menu inside the viewport (${layout.left}..${layout.right})`);
            assert.ok(layout.page <= 0, `${language} ${width}px: no horizontal page overflow`);
            assert.equal(layout.menuOverflow, 0, `${language} ${width}px: no horizontal overflow inside the menu`);
            assert.deepEqual(layout.small, [], `${language} ${width}px: all menu targets are at least 44 x 44`);
            assert.equal(layout.groupsInside, true, `${language} ${width}px: both groups stay inside the menu`);
            if (width >= 375) assert.equal(layout.stacked, false, `${language} ${width}px: the groups fit side by side`);
            console.log(`INFO: ${language} ${width}px: groups ${layout.stacked ? 'stacked' : 'side by side'}`);
        }
    }
    pass('Menu stays inside the viewport without overflow at 1280 to 280 px; targets are at least 44 x 44; the two groups sit side by side from 375 px and stack when they do not fit');

    // --- 6. Legal pages without JavaScript -----------------------------------------------------------------------------------------
    for (const language of ['de', 'en']) {
        for (const [start, page] of [[`/?lang=${language}`, 'imprint'], [`${pollPath}?lang=${language}`, 'privacy']]) {
            await cdp('Emulation.setScriptExecutionDisabled', { value: true });
            await viewport(1280);
            await cdp('Page.navigate', { url: `${origin}${start}` });
            await delay(600);
            const target = `/?page=${page}&lang=${language}`;
            let reached = false;
            for (let step = 0; step < 80 && !reached; step++) { await tab(); reached = await evaluate(`document.activeElement.getAttribute('href') === ${JSON.stringify(target)}`); }
            assert.ok(reached, `${language}: ${page} is reachable by Tab from ${start} without scripts`);
            assert.equal(await visible('.tbx-legal'), true);
            await key('Enter', 'Enter', 13, '\r');
            await delay(600);
            assert.equal(await evaluate('location.pathname + location.search'), target, `${language}: Enter opens ${page}`);
            await cdp('Emulation.setScriptExecutionDisabled', { value: false });
        }
    }
    await open('/?lang=de');
    assert.equal(await visible('.tbx-legal'), true, 'the footer carries the legal links with and without scripts');
    const footerTabs = await evaluate("[...document.querySelectorAll('footer.tbx a[target=_blank]')].map(link => [link.href, link.relList.contains('noopener'), link.relList.contains('noreferrer')])");
    assert.deepEqual(footerTabs, [['https://easytimer.at/', true, true], ['https://planning-poker.at/', true, true], ['https://rolandseper.at/', true, true], ['https://rbsnet.at/', true, true]]);
    pass('Imprint and privacy are reachable by keyboard without JavaScript, in both languages, without a token; they stay visible with JavaScript');

    // --- 7. Poll page: open answers, attendance filter focus, comment notice -------------------------------------------------------
    await open('/?lang=de');
    await evaluate(`(() => { sessionStorage.removeItem('noxpoll-draft'); document.querySelector('#title').value = 'Offen'; })()`);
    await open('/?lang=de');
    await evaluate(`(() => { const title = document.querySelector('#title'); title.value = 'Offen'; const days = [...document.querySelectorAll('#calendar-grid button.day:not(:disabled)')]; days[0].click(); })()`);
    await evaluate("document.querySelector('#calendar-grid button.day:not(:disabled)[aria-pressed=false]').click()");
    await evaluate("document.querySelector('#create-button').click()");
    await wait("location.pathname.startsWith('/p/')&&document.querySelector('#vote-form')!==null");
    const openPoll = await evaluate('location.pathname');
    const openHost = await evaluate("location.pathname + '?manage=' + new URL(location.href).searchParams.get('manage')");
    await cdp('Network.enable');
    for (const name of ['Ada', 'Bob']) {
        await cdp('Network.clearBrowserCookies');
        await open(`${openPoll}?lang=de`);
        await evaluate(`(() => { document.querySelector('#name').value = '${name}'; document.querySelectorAll('.vote-row .answer.yes input').forEach(input => input.click()); })()`);
        await evaluate("document.querySelector('#save-button').click()");
        await wait("location.search.includes('saved=1')&&document.readyState==='complete'");
    }
    await cdp('Network.clearBrowserCookies');
    await open(`${openPoll}?lang=de`);
    const headline = () => evaluate("document.querySelector('.verdict-details p').textContent");
    // The visitor answers only the second date, so the first one has two acceptances and one open answer.
    await evaluate("document.querySelectorAll('.vote-row')[1].querySelector('.answer.no input').click()");
    assert.match(await headline(), /2 von 3 zugesagt\. 1 offen\./);
    assert.doesNotMatch(await headline(), /Alle|Nein/);
    assert.match(await evaluate("document.querySelector('.verdict-details ul').textContent"), /2\/3(?!,)/);
    assert.match(await evaluate("document.querySelector('.visibility-notice').textContent"), /Kommentar sehen alle mit dem \(weiterleitbaren\) Teilnahme-Link/);
    await openMenu();
    await evaluate("document.querySelector('[data-language-option=en]').click()");
    await wait("document.documentElement.lang==='en'&&document.querySelector('#menu').getAttribute('aria-busy')===null");
    assert.match(await headline(), /2 of 3 confirmed\. 1 open\./);
    assert.match(await evaluate("document.querySelector('.visibility-notice').textContent"), /comment are visible to anyone with the \(forwardable\) participant link/);
    await evaluate("document.querySelectorAll('.vote-row')[0].querySelector('.answer.yes input').click()");
    await evaluate("document.querySelectorAll('.vote-row')[1].querySelector('.answer.no input').click()");
    assert.match(await headline(), /All 3 can\./, '"All" returns once nobody included is open or declining');
    pass('The live preview separates open answers from "No" and the comment notice names the comment, in DE and EN');

    // A "No" is an answer: with one yes, one "No" and one open answer on the favourite, only one is open.
    await open('/?lang=de');
    await evaluate("sessionStorage.removeItem('noxpoll-draft')");
    await open('/?lang=de');
    await evaluate(`(() => { document.querySelector('#title').value = 'Absage'; document.querySelector('#calendar-grid button.day:not(:disabled)').click(); })()`);
    await evaluate("document.querySelector('#calendar-grid button.day:not(:disabled)[aria-pressed=false]').click()");
    await evaluate("document.querySelector('#create-button').click()");
    await wait("location.pathname.startsWith('/p/')&&document.querySelector('#vote-form')!==null");
    const mixedPoll = await evaluate('location.pathname');
    for (const [name, first] of [['Cleo', 'yes'], ['Dan', 'no']]) {
        await cdp('Network.clearBrowserCookies');
        await open(`${mixedPoll}?lang=de`);
        await evaluate(`(() => { document.querySelector('#name').value = '${name}'; const rows = document.querySelectorAll('.vote-row'); rows[0].querySelector('.answer.${first} input').click(); rows[1].querySelector('.answer.no input').click(); })()`);
        await evaluate("document.querySelector('#save-button').click()");
        await wait("location.search.includes('saved=1')&&document.readyState==='complete'");
    }
    await cdp('Network.clearBrowserCookies');
    await open(`${mixedPoll}?lang=de`);
    assert.match(await headline(), /1 von 2 können\./);
    assert.doesNotMatch(await headline(), /offen/, 'a fully answered poll with a "No" has no open answers');
    await evaluate("document.querySelectorAll('.vote-row')[1].querySelector('.answer.no input').click()");
    assert.match(await headline(), /1 von 3 zugesagt\. 1 offen\./);
    pass('A "No" is never counted as an open answer, saved or in the preview');

    // A tie names one favourite, the earliest, and says how many are equally good. Both dates of this poll have two acceptances.
    await open(`${openPoll}?lang=de`);
    await evaluate('sessionStorage.clear()'); // no draft from above
    await open(`${openPoll}?lang=de`);
    const result = () => evaluate("(()=>{const d=document.querySelector('.verdict-fold');return {open:d.open,favourite:d.querySelector('.verdict-headline').textContent,equal:d.querySelector('.verdict-equal')?.textContent??null,rest:d.querySelectorAll('li.equal').length,best:document.querySelectorAll('.vote-row.best').length,win:document.querySelectorAll('thead th.win').length}})()");
    const rendered = await result();
    assert.deepEqual([rendered.open, rendered.equal, rendered.rest, rendered.best, rendered.win], [false, '+1 gleichauf', 1, 1, 1]);
    assert.equal(await evaluate("document.querySelector('.vote-row.best')===document.querySelector('.vote-row')"), true, 'the earliest date is the favourite');
    const plain = value => value.replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').trim();
    const fromServer = await evaluate("fetch(location.href).then(r=>r.text()).then(t=>new DOMParser().parseFromString(t,'text/html').querySelector('#verdict').innerHTML)");
    assert.equal(plain(fromServer), plain(await evaluate("document.querySelector('#verdict').innerHTML")), 'server and browser render the same result');
    await evaluate("document.querySelector('.verdict-fold summary').focus()");
    await key('Enter', 'Enter', 13, '\r');
    await wait("document.querySelector('.verdict-fold').open", 'Enter opens the details');
    await delay(100);
    await evaluate("document.querySelectorAll('.vote-row')[0].querySelector('.answer.no input').click()");
    const answered = await result();
    assert.deepEqual([answered.open, answered.equal], [true, null], 'the details stay open while answering and the tie is gone');
    assert.notEqual(answered.favourite, rendered.favourite);
    pass('A tie shows the earliest favourite, the number of equal dates and the rest on request; server and browser agree');

    // Participants get no attendance filter.
    await open(`${openPoll}?lang=de`);
    assert.equal(await evaluate("document.querySelectorAll('#must-hint, #matrix button').length"), 0, 'no attendance filter for participants');
    // The host's filter changes the favourite, open and closed, without storing anything.
    await open('/?lang=de');
    await evaluate("sessionStorage.removeItem('noxpoll-draft')");
    await open('/?lang=de');
    await evaluate(`(() => { document.querySelector('#title').value = 'Pflicht'; document.querySelector('#calendar-grid button.day:not(:disabled)').click(); })()`);
    await evaluate("document.querySelector('#calendar-grid button.day:not(:disabled)[aria-pressed=false]').click()");
    await evaluate("document.querySelector('#create-button').click()");
    await wait("location.pathname.startsWith('/p/')&&document.querySelector('#vote-form')!==null");
    const filterPoll = await evaluate('location.pathname');
    const filterHost = await evaluate("location.pathname + '?manage=' + new URL(location.href).searchParams.get('manage')");
    for (const [name, first, second] of [['Ida', 'no', 'yes'], ['Jo', 'yes', 'no'], ['Kim', 'yes', 'no']]) {
        await cdp('Network.clearBrowserCookies');
        await open(`${filterPoll}?lang=de`);
        await evaluate(`(() => { document.querySelector('#name').value = '${name}'; const rows = document.querySelectorAll('.vote-row'); rows[0].querySelector('.answer.${first} input').click(); rows[1].querySelector('.answer.${second} input').click(); })()`);
        await evaluate("document.querySelector('#save-button').click()");
        await wait("location.search.includes('saved=1')&&document.readyState==='complete'");
    }
    await cdp('Network.clearBrowserCookies');
    const favourite = () => evaluate("document.querySelector('.verdict-headline strong').textContent");
    for (const state of ['open', 'closed']) {
        await open(`${filterHost}&lang=de`);
        const before = await favourite();
        await evaluate("document.querySelector('#matrix button[data-voter=\"0\"]').click()");
        await delay(400);
        assert.notEqual(await favourite(), before, `${state}: requiring a person changes the favourite`);
        await evaluate("document.querySelector('#matrix button[data-voter=\"0\"]').click()");
        await delay(400);
        assert.equal(await favourite(), before, `${state}: and taking it back restores it`);
        assert.equal(await evaluate("document.querySelector('#must-hint').hidden"), false);
        if (state === 'open') {
            await evaluate("document.querySelector('.manage-state').requestSubmit()");
            await wait("document.readyState==='complete'&&!!document.querySelector('.board.is-closed')", 'poll closed');
        }
    }
    await open(`${filterPoll}?lang=de`);
    assert.equal(await evaluate("document.querySelectorAll('#matrix button').length"), 0, 'closed: no filter for participants');
    pass('Only the host can try out who has to attend, while the poll is open and after closing');

    // The host of the first poll, for keyboard focus in the filter.
    await open(`${openHost}&lang=en`);
    await evaluate("document.querySelector('#menu').hidden || document.querySelector('#menu-button').click()");
    for (const [list, activation] of [['#matrix', ['Enter', 'Enter', 13, '\r']], ['#matrix', [' ', 'Space', 32, ' ']]]) {
        const selector = `${list} button[data-voter="1"]`;
        await evaluate(`document.querySelector('${selector}').focus()`);
        for (const pressed of ['true', 'false']) {
            await key(...activation);
            await wait(`document.activeElement===document.querySelector('${selector}')&&document.activeElement.getAttribute('aria-pressed')==='${pressed}'`, `${list}: focus stays on the same person (${pressed})`);
        }
        await evaluate(`document.querySelector('${list} button[data-voter="0"]').focus()`);
        await key(...activation);
        await wait(`document.activeElement===document.querySelector('${list} button[data-voter="0"]')&&document.activeElement.getAttribute('aria-pressed')==='true'`, `${list}: focus on the first person after the rebuild`);
        await tab();
        assert.equal(await evaluate(`document.activeElement===document.querySelector('${selector}')`), true, `${list}: Tab continues with the next person`);
        await evaluate(`document.querySelector('${list} button[data-voter="0"]').click()`);
        await delay(400);
    }
    pass('Toggling required attendance keeps the focus on that person, with Enter and with Space, and Tab continues from there');

    // Leaving the poll page keeps unsaved input, and the start page offers the way back.
    await cdp('Network.clearBrowserCookies');
    await open(`${openPoll}?lang=de`);
    await evaluate(`(() => { const name = document.querySelector('#name'); name.value = 'Eva'; name.dispatchEvent(new Event('input')); document.querySelector('.vote-row .answer.maybe input').click();
        const comment = document.querySelector('#comment'); comment.value = 'Bin später da'; comment.dispatchEvent(new Event('input')); })()`);
    await evaluate("document.querySelector('.brand').click()");
    await wait("location.pathname==='/'&&document.readyState==='complete'&&!!document.querySelector('#back-link')&&!document.querySelector('#back-link').hidden", 'back button on the start page');
    await evaluate("document.querySelector('#back-link').click()");
    await wait(`location.pathname===${JSON.stringify(openPoll)}&&document.readyState==='complete'&&!!document.querySelector('#name')`);
    assert.deepEqual(await evaluate("[document.querySelector('#name').value, document.querySelector('#comment').value, document.querySelector('.vote-row input[type=radio]:checked')?.value]"), ['Eva', 'Bin später da', 'maybe']);
    await evaluate("document.querySelectorAll('.vote-row')[1].querySelector('.answer.yes input').click()");
    await evaluate("document.querySelector('#save-button').click()");
    await wait("location.search.includes('saved=1')&&document.readyState==='complete'");
    assert.equal(await evaluate("sessionStorage.getItem('noxpoll-vote:' + location.pathname)"), null, 'the draft is dropped once saved');
    assert.equal(await evaluate("document.querySelector('.poll-title-row a')"), null, 'no information link next to the title');
    await open(`${openPoll}?lang=de`, 390);
    assert.equal(await evaluate("document.documentElement.scrollWidth <= innerWidth"), true);
    pass('Unsaved answers survive a visit to the start page, which leads back to the poll');

    // Drafts: only a fresh save drops them, and they never silently move to another identity or newer answer.
    const type = (selector, value) => evaluate(`(() => { const field = document.querySelector(${JSON.stringify(selector)}); field.value = ${JSON.stringify(value)}; field.dispatchEvent(new Event('input')); })()`);
    const value = selector => evaluate(`document.querySelector(${JSON.stringify(selector)}).value`);
    const offered = () => evaluate("!document.querySelector('#draft-offer').hidden");
    const reload = async () => { const before = await evaluate('performance.timeOrigin'); await cdp('Page.reload'); await wait(`performance.timeOrigin!==${before}&&document.readyState==='complete'&&!!document.querySelector('#name')`, 'reload'); };
    const save = async () => {
        const before = await evaluate('performance.timeOrigin');
        await evaluate("document.querySelector('#save-button').click()");
        await wait(`performance.timeOrigin!==${before}&&location.search.includes('saved=1')&&document.readyState==='complete'`, 'saved');
    };
    await cdp('Network.clearBrowserCookies');
    await open(`${openPoll}?lang=de`);
    await evaluate("sessionStorage.clear()");
    await reload();
    await type('#name', 'Alice');
    await evaluate("document.querySelectorAll('.vote-row .answer.yes input').forEach(input => input.click())");
    await save();
    await type('#comment', 'neuer Entwurf');
    await reload(); // the address still says saved=1
    assert.equal(await value('#comment'), 'neuer Entwurf', 'reloading the success address keeps the newer draft');
    assert.equal(await offered(), false);
    // A newer stored answer, as a second tab would leave it: the older draft is only offered.
    await evaluate(`fetch(location.pathname, { method: 'POST', body: (() => { const body = new FormData(document.querySelector('#vote-form')); body.set('comment', 'aus zweitem Tab'); return body; })() }).then(r => r.text())`);
    await reload();
    assert.equal(await value('#comment'), 'aus zweitem Tab', 'the newer stored answer is shown');
    assert.equal(await offered(), true);
    await evaluate("document.querySelector('#draft-restore').click()");
    assert.equal(await value('#comment'), 'neuer Entwurf');
    assert.equal(await offered(), false);
    // Another tab saves and even requests this poll before anything else: this tab's draft stays.
    await type('#comment', 'Entwurf in Tab B');
    await evaluate(`fetch(location.pathname, { method: 'POST', redirect: 'manual', body: (() => { const body = new FormData(document.querySelector('#vote-form')); body.set('comment', 'aus Tab A'); return body; })() }).then(() => fetch(location.pathname)).then(r => r.text())`);
    await reload();
    assert.equal(await value('#comment'), 'aus Tab A');
    assert.equal(await offered(), true, 'a competing save never consumes this draft');
    await evaluate("document.querySelector('#draft-restore').click()");
    assert.equal(await value('#comment'), 'Entwurf in Tab B');
    // The own save is confirmed even when the server tidies the text, so the draft differs from what is stored.
    await type('#comment', '  mit Leerzeichen  ');
    await save();
    assert.equal(await value('#comment'), 'mit Leerzeichen');
    assert.equal(await offered(), false);
    assert.equal(await evaluate("sessionStorage.getItem('noxpoll-vote:' + location.pathname)"), null);
    assert.equal(await evaluate("location.hash"), '');
    await type('#comment', 'neuer Entwurf');
    // Another identity in the same tab.
    await cdp('Network.clearBrowserCookies');
    await reload();
    assert.equal(await value('#name'), '', 'a lost vote cookie does not refill the form');
    assert.equal(await offered(), true);
    await evaluate("document.querySelector('#draft-discard').click()");
    await reload();
    assert.equal(await offered(), false);
    assert.equal(await value('#name'), '');
    // A rejected submission keeps what was typed.
    await type('#name', 'Fred');
    await evaluate("document.querySelectorAll('.vote-row .answer.no input').forEach(input => input.click())");
    await evaluate("document.querySelector('#vote-form [name=csrf]').value = 'wrong'");
    const rejected = await evaluate('performance.timeOrigin');
    await evaluate("document.querySelector('#save-button').click()");
    await wait(`performance.timeOrigin!==${rejected}&&!!document.querySelector('[role=alert]')&&document.readyState==='complete'`, 'rejected');
    assert.equal(await value('#name'), 'Fred');
    pass('Vote drafts survive reloads and rejected submissions and are only offered for another identity or a newer answer');

    // Deleting a poll removes its entries from the tab, and only those.
    await open(`${filterPoll}?lang=de`);
    await evaluate(`sessionStorage.setItem('noxpoll-vote:' + ${JSON.stringify(filterPoll)}, '{}')`); // closed polls have no form
    await evaluate("sessionStorage.setItem('noxpoll-vote:/p/otherpol', '{}')");
    await open(`${filterHost}&lang=de`);
    await evaluate(`(() => { document.querySelector('#delete-confirmation').value = 'DELETE'; document.querySelector('#delete-confirmation').form.requestSubmit(); })()`);
    await wait("location.pathname==='/'&&document.readyState==='complete'&&!!document.querySelector('.success[data-i18n=deleted]')", 'deleted');
    assert.deepEqual(await evaluate(`[sessionStorage.getItem('noxpoll-vote:' + ${JSON.stringify(filterPoll)}), sessionStorage.getItem('noxpoll-poll'), sessionStorage.getItem('noxpoll-vote:/p/otherpol')]`), [null, null, '{}']);
    assert.equal(await evaluate("document.querySelector('#back-link').hidden"), true);
    assert.equal(await evaluate('location.hash'), '');
    // An address alone, without this tab having deleted anything, removes nothing.
    await open('/?lang=de#removed=otherpol');
    assert.equal(await evaluate("sessionStorage.getItem('noxpoll-vote:/p/otherpol')"), '{}');
    pass('Deleting a poll drops its draft and way back, nothing else');

    // --- 8. Calendar paging keeps the focus on a usable control -------------------------------------------------------------------
    await open('/?lang=de');
    await evaluate("sessionStorage.removeItem('noxpoll-draft')");
    await open('/?lang=de');
    await evaluate("document.querySelector('#cal-next').click()");
    await evaluate("document.querySelector('#cal-prev').focus()");
    await key('Enter', 'Enter', 13, '\r');
    assert.equal(await evaluate("document.querySelector('#cal-prev').disabled"), true);
    assert.equal(await active(), 'cal-next', 'focus moves to Next when Previous becomes disabled');
    await key('Enter', 'Enter', 13, '\r');
    assert.equal(await evaluate("document.querySelector('#cal-prev').disabled"), false, 'the focused control works by keyboard');
    pass('Calendar paging by keyboard never leaves the focus on a disabled button');
    assert.equal(await evaluate("document.querySelector('#cal-today').disabled"), false);
    await evaluate("document.querySelector('#cal-next').click(); document.querySelector('#cal-today').focus()");
    await key('Enter', 'Enter', 13, '\r');
    assert.deepEqual(await evaluate("[document.querySelector('#cal-today').disabled, document.querySelector('#cal-prev').disabled, document.activeElement.classList.contains('today')]"), [true, true, true]);
    pass('"Today" jumps back to the current weeks and focuses today');

    assert.deepEqual(exceptions, [], 'no uncaught page exceptions');
    pass('No uncaught page exceptions');
} finally {
    try { socket?.close(); } catch { /* ignore */ }
    for (const child of children.reverse()) { try { child.kill(); } catch { /* ignore */ } }
    await delay(200);
    await rm(work, { recursive: true, force: true }).catch(() => {});
}
process.exit(0);
