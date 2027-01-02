"""Isolated HTTP integration smoke test for the scheduling POC.

Requires PHP 8.1+ and Python 3. Uses a temporary data file; never deletes
the developer's actual var/polls.json.
"""
import http.cookiejar
import http.client
import http.cookies
import hashlib
import html
import json
import os
import re
import socket
import subprocess
import tempfile
import time
from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from xml.etree import ElementTree

BASE = Path(__file__).resolve().parents[1]
with socket.socket() as sock:
    sock.bind(('127.0.0.1', 0))
    PORT = sock.getsockname()[1]
URL = f'http://127.0.0.1:{PORT}'
HTTP_TIMEOUT = 10

def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def safe_path(path):
    return re.sub(r'(?i)([?&]manage=)[^&#\s]*',r'\1[redacted]',path)

def assert_robots(headers, url):
    """NP-224: poll pages and addresses with a host token carry noindex, every other page stays indexable."""
    parts=urllib.parse.urlsplit(url)
    private=parts.path=='/p' or parts.path.startswith('/p/') or 'manage' in urllib.parse.parse_qs(parts.query,keep_blank_values=True)
    assert headers.get_all('X-Robots-Tag',[])==(['noindex'] if private else []), f'Unexpected X-Robots-Tag for {safe_path(url)}'

def open_url(c, request, path, method, timeout=HTTP_TIMEOUT, expect=200):
    try:
        with c.open(request, timeout=timeout) as response:
            assert response.status==expect, f'HTTP {method} {safe_path(path)}: expected {expect}, got {response.status}'
            assert_robots(response.headers,response.geturl())
            return response.read().decode(),response.geturl()
    except urllib.error.HTTPError as error:
        if error.code==expect:
            assert_robots(error.headers,error.geturl())
            return error.read().decode(),error.geturl()
        raise RuntimeError(f'HTTP {method} {safe_path(path)} returned status {error.code}') from None
    except (urllib.error.URLError, TimeoutError, OSError) as error:
        reason = error.reason if isinstance(error, urllib.error.URLError) else error
        detail = 'timed out' if isinstance(reason, TimeoutError) else f'failed ({type(reason).__name__})'
        raise RuntimeError(f'HTTP {method} {safe_path(path)} {detail}') from None

def get(c, path='/', timeout=HTTP_TIMEOUT, expect=200):
    return open_url(c,URL+path,path,'GET',timeout,expect)

def get_response(c, path):
    """GET that returns status and body, including 4xx/5xx."""
    try:
        with c.open(URL+path,timeout=HTTP_TIMEOUT) as response:
            return response.status,response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code,error.read().decode()
    except (urllib.error.URLError,TimeoutError,OSError) as error:
        reason=error.reason if isinstance(error,urllib.error.URLError) else error
        detail='timed out' if isinstance(reason,TimeoutError) else f'failed ({type(reason).__name__})'
        raise RuntimeError(f'HTTP GET {safe_path(path)} {detail}') from None

def security_response(path='/', method='GET', headers=None, body=None):
    """Direct loopback request; permits explicit or missing Host, never redirects."""
    connection=http.client.HTTPConnection('127.0.0.1',PORT,timeout=HTTP_TIMEOUT)
    try:
        connection.putrequest(method,path,skip_host=True,skip_accept_encoding=True)
        for name,value in (headers or {}).items():
            connection.putheader(name,value)
        if body is not None:
            connection.putheader('Content-Type','application/x-www-form-urlencoded')
            connection.putheader('Content-Length',str(len(body)))
        connection.endheaders(body)
        with connection.getresponse() as response:
            return response.status,response.headers,response.read().decode('utf-8')
    finally:
        connection.close()

def assert_http_cookie(headers, name):
    """Require exactly one named cookie with the local HTTP security policy."""
    matches=[]
    for header in headers.get_all('Set-Cookie',[]):
        parsed=http.cookies.SimpleCookie()
        parsed.load(header)
        if name in parsed:
            matches.append(parsed[name])
    assert len(matches)==1, f'Expected exactly one Set-Cookie for {name}'
    cookie=matches[0]
    assert cookie['httponly'], f'{name}: HttpOnly must be present'
    assert cookie['samesite'].lower()=='lax', f'{name}: SameSite must be Lax'
    assert not cookie['secure'], f'{name}: Secure must be absent on local HTTP'
    assert cookie['path']=='/', f'{name}: expected cookie path /'

def share_fields_of(page):
    """Participant link from the title row, private host link from the host drawer."""
    participant=re.findall(r'<details class="copy-link main-action">.*?<input readonly value="([^"]+)"',page,re.DOTALL)
    section=re.search(r'<section class="host-links">(.*?)</section>',page,re.DOTALL)
    assert section and len(participant)==1, 'Expected participant link and host share section'
    host_link=re.findall(r'<input readonly value="([^"]+)"',section.group(1))
    assert len(host_link)==1, 'Expected one private host link field'
    return [html.unescape(participant[0]),html.unescape(host_link[0])]

def assert_share_origin(page, origin, poll_id, token):
    """Check the actual two absolute share fields, not relative navigation links."""
    fields=share_fields_of(page)
    expected=origin+poll_path(poll_id)
    assert fields[0]==expected, 'Participant share URL must have the exact expected origin and path'
    assert fields[1]==expected+'?'+urllib.parse.urlencode({'manage':token}), 'Management share URL must have the exact expected origin, path and token'

def poll_path(poll_id):
    return '/p/'+poll_id

def poll_url(poll_id, **query):
    path = poll_path(poll_id)
    return path+('?' + urllib.parse.urlencode(query) if query else '')

def post(c, path, payload, expect=200):
    request = urllib.request.Request(URL+path, data=urllib.parse.urlencode(payload).encode(), method='POST')
    return open_url(c,request,path,'POST',expect=expect)

class NoRedirectHandler(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, response, code, message, headers, new_url):
        return None

def post_without_redirect(c, path, payload):
    cookie_handlers=[handler for handler in c.handlers if isinstance(handler,urllib.request.HTTPCookieProcessor)]
    opener=urllib.request.build_opener(*cookie_handlers,NoRedirectHandler())
    request=urllib.request.Request(URL+path,data=urllib.parse.urlencode(payload).encode(),method='POST')
    try:
        with opener.open(request,timeout=HTTP_TIMEOUT) as response:
            return response.status,response.headers.get('Location')
    except urllib.error.HTTPError as error:
        if error.code==303:
            return error.code,error.headers.get('Location')
        raise RuntimeError(f'HTTP POST {safe_path(path)} returned status {error.code}') from None
    except (urllib.error.URLError,TimeoutError,OSError) as error:
        reason=error.reason if isinstance(error,urllib.error.URLError) else error
        detail='timed out' if isinstance(reason,TimeoutError) else f'failed ({type(reason).__name__})'
        raise RuntimeError(f'HTTP POST {safe_path(path)} {detail}') from None

def post_response(c, path, payload, headers=None):
    """POST without following redirects; returns status, headers and body, including 4xx/5xx."""
    cookie_handlers=[handler for handler in c.handlers if isinstance(handler,urllib.request.HTTPCookieProcessor)]
    opener=urllib.request.build_opener(*cookie_handlers,NoRedirectHandler())
    request=urllib.request.Request(URL+path,data=urllib.parse.urlencode(payload).encode(),headers=headers or {},method='POST')
    try:
        with opener.open(request,timeout=HTTP_TIMEOUT) as response:
            assert_robots(response.headers,URL+path)
            return response.status,response.headers,response.read().decode()
    except urllib.error.HTTPError as error:
        assert_robots(error.headers,URL+path)
        return error.code,error.headers,error.read().decode()
    except (urllib.error.URLError,TimeoutError,OSError) as error:
        reason=error.reason if isinstance(error,urllib.error.URLError) else error
        detail='timed out' if isinstance(reason,TimeoutError) else f'failed ({type(reason).__name__})'
        raise RuntimeError(f'HTTP POST {safe_path(path)} {detail}') from None

def server_log_text(log):
    log.flush()
    log.seek(0)
    text=log.read().decode('utf-8',errors='replace')
    return re.sub(r'(?i)([?&]manage=)[^&\s"\']*',r'\1[redacted]',text)

def stop_server(server):
    if server.poll() is None:
        try:
            server.terminate()
        except ProcessLookupError:
            pass
    try:
        server.wait(timeout=3)
    except subprocess.TimeoutExpired:
        server.kill()
        try:
            server.wait(timeout=3)
        except subprocess.TimeoutExpired:
            raise RuntimeError('PHP development server could not be reaped after termination.') from None

def csrf(page):
    return html.unescape(re.search(r'name="csrf" value="([^"]+)"',page).group(1))

REQUEST_ERRORS={
    'sessionExpired':('Deine Sitzung ist abgelaufen. Bitte lade die Seite neu.','Session expired; reload the page.'),
    'notAuthorized':('Dafür brauchst du den Host-Link dieser Umfrage.','Not authorized.'),
    'notFound':('Die Umfrage wurde nicht gefunden.','Poll not found.'),
    'expired':('Diese Umfrage ist abgelaufen.','Poll expired.'),
    'titleMissing':('Bitte gib einen Titel ein.','Please enter a title.'),
    'nameMissing':('Bitte gib deinen Namen ein.','Please enter your name.'),
    'answersMissing':('Bitte gib für jeden Termin eine Antwort.','Please answer each date.'),
    'timesCount':('Möglich sind höchstens 40 Termine pro Umfrage und 8 Uhrzeiten pro Tag.','A poll can have up to 40 dates and 8 times per day.'),
    'datesCount':('Bitte wähle 1 bis 24 Termine aus.','Please choose 1–24 dates.'),
    'dateInvalid':('Mindestens ein Termin ist ungültig.','At least one date is invalid.'),
    'pastDate':('Termine dürfen nicht in der Vergangenheit liegen.','Dates must not be in the past.'),
    'deleteInvalid':('Gib DELETE ein, um die Löschung zu bestätigen.','Type DELETE to confirm deletion.'),
    'codeUnknown':('Zu diesem Code gibt es in dieser Umfrage keine Antwort. Bitte prüfe die Eingabe.','No answer in this poll has this code. Please check what you entered.'),
    'answerGone':('Diese Antwort gibt es nicht mehr.','This answer no longer exists.'),
    'closed':('Diese Umfrage ist geschlossen.','This poll is closed.'),
    'error':('Das hat leider nicht geklappt.','Something went wrong.'),
}

def assert_alert(page, key, language=None):
    """The alert is localized, follows a language switch and shows no text of the other language (NP-306)."""
    page_language=re.search(r'<html lang="(de|en)"',page).group(1)
    language=language or page_language
    assert page_language==language, f'Expected a {language} page'
    german,english=REQUEST_ERRORS[key]
    shown,other=(german,english) if language=='de' else (english,german)
    alerts=re.findall(r'<(?:div|p)\b[^>]*role="alert"[^>]*>.*?</(?:div|p)>',page,re.S)
    expected=f'data-i18n="{key}">{html.escape(shown)}</'
    assert alerts and all(expected in alert for alert in alerts), f'Expected {language} alert {key!r}, got {alerts!r}'
    assert other not in page, f'{language} page must not contain {other!r}'

def assert_contains(text, term):
    assert term in text, f'Expected {term!r}'

def assert_matrix_row(page, name, choices):
    cells = {'Ja': ('yes', '✓'), 'Yes': ('yes', '✓'), 'Wenn nötig': ('maybe', '?'), 'If needed': ('maybe', '?'), 'Nein': ('no', '×'), 'No': ('no', '×')}
    row = f'<tr><th scope="row">{html.escape(name, quote=True)}</th>'
    pattern = re.escape(row) + ''.join(
        r'<td(?: class="win")?><span class="tile ' + cells[c][0] + '"><span aria-hidden="true">' + re.escape(cells[c][1]) +
        r'</span><span class="sr-only" data-i18n="' + cells[c][0] + '">' + re.escape(c) + '</span></span></td>' for c in choices) + '</tr>'
    assert re.search(pattern, page), f'Expected matrix row {name!r} {choices!r}'

def assert_counts(page, *expected):
    """Result counts per date ("can attend/answered"); the rows are rendered chronologically."""
    pairs = re.findall(r'<span class="count" data-count-for="([^"]+)">([^<]+)</span>', page)
    assert [date for date, _ in pairs] == sorted(date for date, _ in pairs), pairs
    assert re.findall(r'data-view="(\w+)" aria-pressed="(\w+)"', page) in ([], [('date', 'true'), ('best', 'false'), ('cal', 'false')])
    found = dict(pairs)
    assert [found[date] for date in sorted(found)] == list(expected), found

class DatabaseStorage:
    """Stands in for polls.json when the same scenarios run against MariaDB (tests/test_database.py)."""
    def __init__(self, path, config): self.path=path; self.config=config; self.original=config.read_text(encoding='utf-8')
    def __str__(self): return str(self.path)
    def bridge(self, *arguments, data=None):
        result=subprocess.run(['php','tests/database_bridge.php',*arguments],cwd=BASE,input=data,capture_output=True,env={**os.environ,'NOXPOLL_DATABASE_CONFIG':str(self.config)})
        if result.returncode: raise RuntimeError(result.stderr.decode()+result.stdout.decode())
        return result.stdout
    def read_bytes(self): return self.bridge('dump')
    def read_text(self, encoding='utf-8'): return self.read_bytes().decode(encoding)
    def write_text(self, text, encoding='utf-8'): self.bridge('load',data=text.encode(encoding))
    def exists(self): return True

class DatabaseCleanupMarker:
    def __init__(self, storage): self.storage=storage
    def read_bytes(self): return self.storage.bridge('state')
    def read_text(self, encoding='utf-8'): return self.read_bytes().decode(encoding)
    def write_text(self, text, encoding='utf-8'): self.storage.bridge('state',text.strip())
    def exists(self): return True
    def unlink(self, missing_ok=False): self.write_text('')
    def mkdir(self): self.write_text('-')
    def rmdir(self): self.write_text('')
    def is_dir(self): return self.read_bytes()==b''
    def is_file(self): return self.read_bytes()==datetime.now(timezone.utc).strftime('%Y-%m-%d').encode()

if __name__ == '__main__':
    directory = tempfile.TemporaryDirectory(prefix='noxpoll-test-')
    storage = Path(directory.name)/'polls.json'
    session_directory = Path(directory.name)/'sessions'
    session_directory.mkdir()
    database_config=os.environ.get('NOXPOLL_DATABASE_CONFIG')
    environment = os.environ.copy()
    if database_config:
        config=Path(directory.name)/'database.conf'
        config.write_text(Path(database_config).read_text(encoding='utf-8'),encoding='utf-8')
        environment.pop('NOXPOLL_DATABASE_CONFIG')
        storage=DatabaseStorage(storage,config)
    storage.write_text('[]',encoding='utf-8')  # documented explicit first installation
    environment['NOXPOLL_DATA_PATH'] = str(storage)
    rate_limit_state = Path(str(storage)+'.ratelimit.json')
    def reset_rate_limits():
        # Independent scenarios start a fresh limiter window; enforcement is never disabled.
        rate_limit_state.unlink(missing_ok=True)
    server_log=tempfile.TemporaryFile()
    server=None
    try:
        server=subprocess.Popen(['php','-d','display_errors=1','-d','error_reporting=E_ALL','-d',f'session.save_path={session_directory}','-S',f'127.0.0.1:{PORT}','-t','public','public/router.php'],cwd=BASE,env=environment,stdout=server_log,stderr=server_log)
        deadline=time.monotonic()+5
        while time.monotonic()<deadline:
            if server.poll() is not None:
                raise RuntimeError(f'PHP development server exited during startup (exit code {server.returncode}).\n{server_log_text(server_log)}')
            try:
                get(client(),'/',timeout=0.25)
                break
            except RuntimeError:
                time.sleep(0.1)
        else:
            raise RuntimeError(f'PHP development server did not become ready within 5 seconds.\n{server_log_text(server_log)}')
        apache_rules=(BASE/'public'/'.htaccess').read_text(encoding='utf-8')
        assert 'RewriteRule ^p(/.*)?$ index.php [L]' in apache_rules and 'RewriteRule ^(de|en)(/.*)?$ index.php [L]' in apache_rules
        host=client(); page,_=get(host)
        assert_contains(page,'Umfrage erstellen')
        assert_contains(page,'Anonyme Umfragen laufen nach 180 Tagen ab')
        assert 'href="/de/faq/#retention"' in page
        home_en,_=get(client(),'/en/')
        assert_contains(home_en,'Create poll')
        assert_contains(home_en,'Anonymous polls expire after 180 days')
        assert 'href="/en/faq/#retention"' in home_en
        faq_de,_=get(client(),'/de/faq/')
        assert_contains(faq_de,'Häufige Fragen')
        assert re.search(r'<a id="back-link" href="/de/" data-lang-href>.*?>Zur Startseite</span>',faq_de), 'Nothing viewed yet, so the way back is the start page'
        for phrase in ('<b>180 Tage</b> nach dem Erstellen','<b>30 Tage</b> nach dem Schließen','gilt die ursprüngliche Frist von 180 Tagen weiter','Bearbeiten verlängert die Frist nicht','über den Verwaltungslink','sofort nicht mehr erreichbar','meist innerhalb eines Tages','Sicherungskopien'):
            assert_contains(faq_de,phrase)
        faq_en,_=get(client(),'/en/faq/')
        assert_contains(faq_en,'Frequently asked questions')
        for phrase in ('<b>180 days</b> after it was created','<b>30 days</b> after it was closed','original period of 180 days applies again','Editing does not extend the period','with the host link','can no longer be opened from that moment','usually within a day','backup copies'):
            assert_contains(faq_en,phrase)
        assert 'href="/de/faq/"' in faq_de and 'href="/en/faq/"' in faq_de
        # Menu pilot: server-rendered language state and information links that keep the language.
        assert 'lang="de" aria-label="Deutsch" title="Deutsch" class="active" aria-current="true"' in faq_de
        assert 'lang="en" aria-label="English" title="English" class="active" aria-current="true"' in faq_en
        assert '<a href="/de/faq/" data-lang-href data-i18n="menuFaq" aria-current="page">FAQ</a>' in faq_de
        assert '<a href="/de/about/" data-lang-href data-i18n="menuAbout">Über</a>' in faq_de and '<a href="/en/about/" data-lang-href data-i18n="menuAbout">About</a>' in faq_en
        assert 'aria-label="Menü"' in faq_de and 'aria-label="Menu"' in faq_en
        # Language switch: parity of both dictionaries, targets that exist in both languages, and the endpoint.
        assert 'id="retention"' in faq_de, 'The help links of the application lead there'
        targets=set(re.findall(r'data-i18n="(\w+)"',faq_de))|{k for pair in re.findall(r'data-i18n-attr="([^"]+)"',faq_de) for k in (x.split(':')[1] for x in pair.split(';'))}
        assert targets
        for code in ('de','en'):
            served,_=get(client(),f'/?i18n=1&lang={code}')
            dictionary=json.loads(served)['dict']
            assert all(isinstance(dictionary.get(k),str) and dictionary[k] for k in targets), code
        i18n_page,_=get(client(),'/?i18n=1&lang=en')
        assert '"lang":"en"' in i18n_page and '"people":["person","people"]' in i18n_page
        faq_switch_en=html.unescape(re.search(r'href="([^"]+)" lang="en"',faq_de).group(1))
        faq_switch_page,_=get(client(),faq_switch_en)
        assert_contains(faq_switch_page,'Frequently asked questions')
        faq_switch_de=html.unescape(re.search(r'href="([^"]+)" lang="de"',faq_en).group(1))
        faq_switch_page,_=get(client(),faq_switch_de)
        assert_contains(faq_switch_page,'Häufige Fragen')
        for page_name,lang,terms in [
            ('imprint','de',['Impressum','Medieninhaber und Betreiber','§ 25 Mediengesetz','Bruckneudorf, Österreich','NoxPoll']),
            ('imprint','en',['Imprint','Media owner and operator','Austrian Media Act','Bruckneudorf, Austria','finding a date']),
            ('privacy','de',['Datenschutz','180 Tage','30 Tage','PHPSESSID','noxpoll_lang','noxpoll_v_','IP-Adresse','ALL-INKL','Art. 6 Abs. 1 lit. f DSGVO','Standardvertragsklauseln','Widerspruchsrecht','Datenschutzbehörde','freiwillig']),
            ('privacy','en',['Privacy Policy','180 days','30 days','PHPSESSID','noxpoll_lang','noxpoll_v_','IP address','ALL-INKL','Art. 6(1)(f) GDPR','standard contractual clauses','Right to object','Data Protection Authority','voluntary'])]:
            legal,_=get(client(),f'/{lang}/{page_name}/')
            shown=re.search(r'<article class="info-article" lang="'+lang+r'">.*?</article>',legal,re.S).group(0)
            for term in terms: assert_contains(shown,term)
            assert '<meta name="robots" content="noindex">' in legal
            assert f'href="/de/{page_name}/"' in legal and f'href="/en/{page_name}/"' in legal
            assert 'id="back-link"' in legal
            footer=re.search(r'<footer class="tbx">.*?</footer>',legal,re.S).group(0)
            assert re.search(r'© (\d{4})</span>',footer).group(1)==datetime.now(ZoneInfo('Europe/Vienna')).strftime('%Y')
            assert f'href="/{lang}/imprint/"' in footer and f'href="/{lang}/privacy/"' in footer
            assert 'easyTimer' not in re.search(r'<main.*?</main>',legal,re.S).group(0), 'Legal texts are adapted to NoxPoll'
        about_de,_=get(client(),'/de/about/')
        for phrase in ('Finde mit anderen einen Termin','Verwaltungslink sichern','Alle mit dem Teilnahme-Link sehen Namen','Umfragen werden automatisch gelöscht'): assert_contains(about_de,phrase)
        assert 'href="/de/faq/#retention"' in about_de
        about_en,_=get(client(),'/en/about/')
        for phrase in ('Find a date together with others','Save the host link','Everyone with the participant link sees names','Polls are deleted automatically'): assert_contains(about_en,phrase)
        # Both languages say the same: equal structure on every information page, links in the same order as in the menu.
        tags=lambda text: [t for t in re.findall(r'<(\w+)',text) if t not in ('b','br')]
        for page_name in ('about','faq','imprint','privacy'):
            served,_=get(client(),f'/de/{page_name}/'); translated,_=get(client(),f'/en/{page_name}/')
            article=lambda text,code: re.findall(r'<article class="info-article" lang="'+code+r'">(.*?)</article>',text,re.S)
            visible,other=article(served,'de'),article(translated,'en')
            assert len(visible)==len(other)==1 and tags(visible[0])==tags(other[0]), f'{page_name}: German and English differ in structure'
            assert served.count('<h1')==translated.count('<h1')==1 and '<template' not in served, 'One language per page'
            links=re.findall(r'href="/de/(\w+)/"',re.search(r'<nav class="info-links".*?</nav>',served,re.S).group(0))
            assert links==['about','faq','imprint','privacy']
        assert 'href="/en/faq/#retention"' in about_en
        assert 'href="/de/about/"' in about_de and 'href="/en/about/"' in about_de
        about_switch_en=html.unescape(re.search(r'href="([^"]+)" lang="en"',about_de).group(1))
        about_switch_page,_=get(client(),about_switch_en)
        assert_contains(about_switch_page,'About NoxPoll')
        missing_de,_=get(client(),'/p/missing-poll?lang=de',expect=404)
        assert_contains(missing_de,'Die Umfrage wurde nicht gefunden.')
        assert_contains(missing_de,'Neue Umfrage erstellen')
        assert 'Warning:' not in missing_de and '\nNotice: ' not in missing_de and '<b>Notice</b>' not in missing_de
        assert 'Undefined array key "back"' not in missing_de
        missing_en,_=get(client(),'/p/missing-poll?lang=en',expect=404)
        assert_contains(missing_en,'Poll not found.')
        assert_contains(missing_en,'Create a new poll')
        assert 'Warning:' not in missing_en and '\nNotice: ' not in missing_en and '<b>Notice</b>' not in missing_en
        assert 'Undefined array key "back"' not in missing_en
        bare_poll_page,_=get(client(),'/p?lang=en',expect=404)
        assert_contains(bare_poll_page,'Poll not found.')
        assert_contains(bare_poll_page,'Create a new poll')
        assert 'Warning:' not in bare_poll_page and '\nNotice: ' not in bare_poll_page and '<b>Notice</b>' not in bare_poll_page
        for invalid_path in ['/p/','/p/short','/p/invalid%20id']:
            invalid_page,_=get(client(),invalid_path,expect=404)
            assert_contains(invalid_page,'Die Umfrage wurde nicht gefunden.')
            assert 'Warning:' not in invalid_page and '\nNotice: ' not in invalid_page and '<b>Notice</b>' not in invalid_page
        # Invalid calendar dates must fail without redirecting to a new poll.
        page, url = post(host, '/', {'csrf':csrf(page),'action':'create','title':'Invalid leap day','dates':'["2030-02-29"]'})
        assert_alert(page,'dateInvalid','de')
        assert urllib.parse.urlsplit(url).path == '/'
        # Times (NP-218): refused combinations, then a stored poll in chronological order.
        days=[f'2030-06-{day:02}' for day in range(1,26)]
        reset_rate_limits()
        for dates,key in [(['2030-06-05T24:00'],'dateInvalid'),(['2030-06-05T9:00'],'dateInvalid'),(['2030-06-05T18:00/14:00'],'dateInvalid'),(['2030-06-05T18:00/18:00'],'dateInvalid'),
                (['2030-06-05','2030-06-05T18:00'],'dateInvalid')]:
            page, url = post(host, '/de/', {'csrf':csrf(page),'action':'create','title':'Times','dates':json.dumps(dates)})
            assert_alert(page,key,'de'); assert urllib.parse.urlsplit(url).path == '/de/'
        reset_rate_limits()
        for dates,key in [(days,'datesCount'),([day+'T18:00' for day in days],'datesCount'),([f'2030-06-05T1{n}:00' for n in range(9)],'timesCount'),
                ([f'{day}T1{n}:00' for day in days[:14] for n in range(3)],'timesCount')]:
            page, url = post(host, '/en/', {'csrf':csrf(page),'action':'create','title':'Times','dates':json.dumps(dates)})
            assert_alert(page,key,'en'); assert urllib.parse.urlsplit(url).path == '/en/'
        reset_rate_limits()
        for zone,stored_zone in [('Europe/Vienna','Europe/Vienna'),('Europe/Nowhere',None),('<b>',None)]:
            page,_=get(host,'/de/')
            page, url = post(host, '/de/', {'csrf':csrf(page),'action':'create','settings':'1','allow_maybe':'on','title':'Times','time_zone':zone,'online_days':'["2030-06-06"]',
                'dates':'["2030-06-07","2030-06-06T19:30","2030-06-06T14:00/18:00","2030-06-05T09:15/10:00","2030-06-06T19:30"]'})
            timed=urllib.parse.urlsplit(url).path.rsplit('/',1)[1]
            record=json.loads(storage.read_text(encoding='utf-8'))[timed]
            assert record['dates']==['2030-06-05T09:15/10:00','2030-06-06T14:00/18:00','2030-06-06T19:30','2030-06-07'], record['dates']
            assert record['onlineDays']==['2030-06-06T14:00/18:00','2030-06-06T19:30'] and record.get('timeZone')==stored_zone
        for text in ('9:15–10:00 Uhr','14–18 Uhr','ab 19:30 Uhr','ohne feste Uhrzeit'): assert_contains(page,text)
        assert page.count('class="day-head"')==1 and page.count('<fieldset class="vote-row')==4
        answer={'csrf':csrf(page),'action':'vote','name':'Zoe',**{f'vote[{date}]':choice for date,choice in zip(record['dates'],['no','maybe','yes','no'])}}
        page,_=post(host,f'/p/{timed}?lang=en',answer)
        assert re.search(r'<strong>Thursday, 6\. June, <span class="when">from 19:30</span></strong>',page), 'The result names the time'
        assert json.loads(storage.read_text(encoding='utf-8'))[timed]['voters'][0]['votes']==dict(zip(record['dates'],['no','maybe','yes','no']))
        # A day alone does not answer its times.
        fresh=client(); page,_=get(fresh,f'/p/{timed}?lang=de')
        page,_=post(fresh,f'/p/{timed}?lang=de',{'csrf':csrf(page),'action':'vote','name':'Max','vote[2030-06-05]':'yes','vote[2030-06-06]':'yes','vote[2030-06-07]':'yes','vote[x]':'no'})
        assert_alert(page,'answersMissing','de')
        reset_rate_limits(); page,_=get(host,'/de/')
        page, url = post(host, '/', {'csrf':csrf(page),'action':'create','title':'Past day','dates':'["2020-01-01"]'})
        assert_contains(page, 'Termine dürfen nicht in der Vergangenheit liegen.')
        assert urllib.parse.urlsplit(url).path == '/'
        # The creator's device date counts, but only within one day of the server's UTC date.
        utc_today = datetime.now(timezone.utc).date()
        yesterday, two_days_ago = str(utc_today-timedelta(days=1)), str(utc_today-timedelta(days=2))
        reset_rate_limits()
        for device, day in [(None, yesterday), (two_days_ago, two_days_ago), ('not-a-date', yesterday)]:
            fields = {'csrf':csrf(page),'action':'create','title':'Past day','dates':json.dumps([day])}
            if device: fields['today'] = device
            page, url = post(host, '/en/', fields)
            assert_contains(page, 'Dates must not be in the past.')
            assert urllib.parse.urlsplit(url).path == '/en/'
        page, url = post(host, '/de/', {'csrf':csrf(page),'action':'create','title':'West of UTC','today':yesterday,'dates':json.dumps([yesterday])})
        assert urllib.parse.urlsplit(url).path.startswith('/p/'), 'device date one day behind UTC is accepted'
        # A "No" is an answer: a fully answered poll reports no open answers in the server-rendered result.
        reset_rate_limits()
        author=client(); form,_=get(author,'/')
        _,answered_url=post(author,'/',{'csrf':csrf(form),'action':'create','title':'Vollständig','dates':'["2030-06-05","2030-06-07"]'})
        answered_path=urllib.parse.urlsplit(answered_url).path
        for voter_name,first in [('Ada','yes'),('Bob','no')]:
            guest=client(); form,_=get(guest,answered_path)
            post(guest,answered_path,{'csrf':csrf(form),'action':'vote','name':voter_name,'vote[2030-06-05]':first,'vote[2030-06-07]':'no'})
        for code,expected,open_word in [('de','1 von 2 können.','offen'),('en','1 of 2 can.','open')]:
            result_page,_=get(client(),f'{answered_path}?lang={code}')
            verdict=re.search(r'<section class="surface verdict".*?</section>',result_page,re.S).group(0)
            assert_contains(verdict,expected)
            assert open_word not in re.sub(r'<[^>]*>','',verdict), verdict
        page, _ = get(host)
        reset_rate_limits()
        page, url = post(host, '/', {'csrf':csrf(page),'action':'create','title':'Empty dates','dates':'[]'})
        assert_alert(page,'datesCount')
        assert urllib.parse.urlsplit(url).path == '/'
        page,url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Test meeting','description':'Bring snacks','dates':'["2030-06-05","2030-06-07"]'})
        assert_contains(page,'Test meeting')
        assert_contains(page,'Privater Verwaltungslink')
        query=urllib.parse.parse_qs(urllib.parse.urlsplit(url).query)
        pid=urllib.parse.urlsplit(url).path.split('/')[-1]; token=query['manage'][0]
        assert re.fullmatch(r'[A-Za-z0-9_-]{8}',pid)
        assert urllib.parse.urlsplit(url).path==poll_path(pid)
        assert query['created']==['1'] and len(token)==48 and re.fullmatch(r'[a-f0-9]{48}',token)
        share_urls=share_fields_of(page)
        assert len(share_urls)==2
        participant_share=urllib.parse.urlsplit(share_urls[0])
        management_share=urllib.parse.urlsplit(share_urls[1])
        assert participant_share.path==poll_path(pid) and not participant_share.query
        assert token not in share_urls[0]
        assert management_share.path==poll_path(pid)
        assert urllib.parse.parse_qs(management_share.query)=={'manage':[token]}
        assert f'href="{poll_url(pid)}"' in page
        assert f'href="{poll_path(pid)}?manage={token}&amp;created=1&amp;lang=en"' in page
        assert 'class="retention-info-link"' in page
        # Info pages lead back to the last viewed poll; the server-side fallback never carries the manage token.
        back_page,_=get(host,'/de/faq/')
        assert f'id="back-link" href="{poll_path(pid)}?lang=de"' in back_page and token not in back_page
        assert 'aria-label="Informationen zur Aufbewahrungsdauer"' in page
        info_destinations=re.findall(r'<a class="retention-info-link"[^>]*href="([^"]+)"',page)
        assert info_destinations
        assert '/de/faq/#retention' in page
        assert all(token not in html.unescape(destination) for destination in info_destinations)
        invalid_info,_=get(client(),f'/?page=internal&poll={pid}&manage={token}',expect=404)
        assert_contains(invalid_info,'Die Umfrage wurde nicht gefunden.')
        assert 'Test meeting' not in invalid_info and token not in invalid_info
        assert f'page=internal' not in invalid_info
        assert 'Warning:' not in invalid_info and '\nNotice: ' not in invalid_info and '<b>Notice</b>' not in invalid_info
        guest1=client(); page,_=get(guest1,poll_path(pid)); guest1_csrf=csrf(page)
        assert_contains(page,'Test meeting')
        assert 'class="retention-info-link"' in page
        assert 'aria-label="Informationen zur Aufbewahrungsdauer"' in page
        info_destinations=re.findall(r'<a class="retention-info-link"[^>]*href="([^"]+)"',page)
        footer_nav=re.search(r'<footer class="tbx">.*?</footer>',page,re.DOTALL)
        assert footer_nav
        info_destinations += re.findall(r'<a href="([^"]+)"',footer_nav.group(0))
        assert info_destinations
        assert all(token not in html.unescape(destination) for destination in info_destinations)
        assert '/de/faq/#retention' in page
        assert token not in page
        votes={'vote[2030-06-05]':'yes','vote[2030-06-07]':'no'}
        page,saved_url=post(guest1,poll_path(pid),{'csrf':csrf(page),'action':'vote','name':'Julia',**votes})
        assert urllib.parse.urlsplit(saved_url).path==poll_path(pid)
        assert urllib.parse.parse_qs(urllib.parse.urlsplit(saved_url).query)['saved']==['1']
        assert_contains(page,'Deine Antworten wurden gespeichert.')
        assert f'href="{poll_path(pid)}?saved=1&amp;lang=en"' in page
        assert_contains(page, '<p class="visibility-notice" data-i18n="visibilityNotice">')
        assert_contains(page, 'Name, Antworten und Kommentar sehen alle mit dem (weiterleitbaren) Teilnahme-Link.</p>')
        assert page.index('id="save-button"') < page.index('visibility-notice') < page.index('id="results-title"'), 'The notice closes the voting card'
        assert_contains(page, '<th scope="col" data-i18n="participants">Teilnehmende</th>')
        first_date_header = re.search(r'<th scope="col" data-short-date="2030-06-05"(?: class="win")?>Mi, 5\. Jun</th>', page)
        second_date_header = re.search(r'<th scope="col" data-short-date="2030-06-07"(?: class="win")?>Fr, 7\. Jun</th>', page)
        assert first_date_header.start() < second_date_header.start()
        assert_matrix_row(page, 'Julia', ['Ja', 'Nein'])
        assert_counts(page, '1/1', '0/1')
        guest2=client(); page,_=get(guest2,poll_path(pid))
        assert_matrix_row(page, 'Julia', ['Ja', 'Nein'])
        assert token not in page
        unsafe_name = 'Max <script>alert(1)</script>'
        page,_=post(guest2,poll_path(pid),{'csrf':csrf(page),'action':'vote','name':unsafe_name,'vote[2030-06-05]':'maybe','vote[2030-06-07]':'yes'})
        assert_contains(page,'2 Personen')
        assert_matrix_row(page, 'Julia', ['Ja', 'Nein'])
        assert_matrix_row(page, unsafe_name, ['Wenn nötig', 'Ja'])
        assert_contains(page, 'Max &lt;script&gt;alert(1)&lt;/script&gt;')
        assert '<script>alert(1)</script>' not in page
        assert_counts(page, '2/2', '1/2')
        page,_=get(host,poll_url(pid,manage=token))
        assert_matrix_row(page, 'Julia', ['Ja', 'Nein'])
        assert_matrix_row(page, unsafe_name, ['Wenn nötig', 'Ja'])
        host_info_links=re.findall(r'<a class="retention-info-link"[^>]*href="([^"]+)"',page)
        host_footer=re.search(r'<footer class="tbx">.*?</footer>',page,re.DOTALL)
        assert host_footer
        host_info_links += re.findall(r'<a href="([^"]+)"',host_footer.group(0))
        assert host_info_links and all(token not in html.unescape(destination) for destination in host_info_links)
        assert '/de/faq/#retention' in page
        page,_=get(guest2,poll_url(pid,lang='en'))
        assert f'href="{poll_path(pid)}?lang=de"' in page
        assert f'href="{poll_path(pid)}?lang=en"' in page
        assert_contains(page, 'If needed')
        assert 'Maybe' not in re.sub(r'<script.*?</script>','',page,flags=re.DOTALL)  # visible wording; data keys may say maybe
        assert_contains(page, 'Your name, answers and comment are visible to anyone with the (forwardable) participant link.</p>')
        footer=re.search(r'<footer class="tbx">.*?</footer>',page,re.S).group(0)
        assert 'manage' not in footer and token not in footer
        assert_matrix_row(page, 'Julia', ['Yes', 'No'])
        page,_=get(guest1,poll_path(pid))
        assert_contains(page,'value="Julia"')
        page,_=post(guest1,poll_path(pid),{'csrf':csrf(page),'action':'vote','name':'Julia','vote[2030-06-05]':'no','vote[2030-06-07]':'yes'})
        assert_contains(page,'2 Personen')
        assert_matrix_row(page, 'Julia', ['Nein', 'Ja'])
        assert_matrix_row(page, unsafe_name, ['Wenn nötig', 'Ja'])
        assert_counts(page, '1/2', '2/2')
        # Invalid choices must not change saved votes.
        page,_=get(guest2,poll_path(pid))
        page,_=post(guest2,poll_path(pid),{'csrf':csrf(page),'action':'vote','name':'Max','vote[2030-06-05]':'invalid','vote[2030-06-07]':'yes'})
        assert_alert(page,'answersMissing')
        page,_=get(guest2,poll_path(pid))
        assert_contains(page,'2 people')
        assert_contains(page,'▦ <span data-count="2" data-forms="daysCount">2 dates</span></span>')
        guest2_csrf = csrf(page)
        # NP-012/NP-013: a German participant keeps a stale form (on a stale saved=1 URL) open while the host closes.
        stale_page,_=get(guest1,poll_url(pid,saved='1'))
        assert_contains(stale_page,'Deine Antworten wurden gespeichert.')
        assert_contains(stale_page,'▦ <span data-count="2" data-forms="daysCount">2 Termine</span></span>')
        stale_csrf=csrf(stale_page)
        page,_=get(host,poll_url(pid,manage=token,saved='1'))
        page,close_url=post(host,poll_url(pid,manage=token,saved='1'),{'csrf':csrf(page),'action':'close','closed':'1'})
        assert 'saved' not in urllib.parse.parse_qs(urllib.parse.urlsplit(close_url).query)
        assert 'Deine Antworten wurden gespeichert.' not in page
        before_stale=storage.read_bytes()
        page,_=post(guest1,poll_url(pid,saved='1'),{'csrf':stale_csrf,'action':'vote','name':'Julia','vote[2030-06-05]':'yes','vote[2030-06-07]':'yes'})
        assert_contains(page,'<div role="alert" class="alert" data-i18n="closed">Diese Umfrage ist geschlossen.</div>')
        assert 'This poll is closed.' not in page
        assert 'Deine Antworten wurden gespeichert.' not in page
        assert storage.read_bytes()==before_stale, 'Rejected stale vote must not change storage'
        page,_=get(guest1,poll_url(pid,saved='1'))
        assert 'Deine Antworten wurden gespeichert.' not in page
        assert_contains(page,'2 Personen')
        page,_=get(guest2,poll_url(pid,saved='1',lang='en'))
        assert 'Your responses were saved.' not in page
        page,_=get(host,poll_url(pid,manage=token))
        page,close_url=post(host,poll_url(pid,manage=token),{'csrf':csrf(page),'action':'close','closed':'1'})
        assert urllib.parse.urlsplit(close_url).path==poll_path(pid)
        assert urllib.parse.parse_qs(urllib.parse.urlsplit(close_url).query)['manage']==[token]
        assert_contains(page,'Wieder öffnen')
        page,_=get(guest1,poll_path(pid))
        assert_contains(page,'Diese Umfrage ist geschlossen.')
        assert_matrix_row(page, 'Julia', ['Nein', 'Ja'])
        assert_matrix_row(page, unsafe_name, ['Wenn nötig', 'Ja'])
        # The closed poll must also reject forged POST requests.
        page,_=post(guest2,poll_path(pid),{'csrf':guest2_csrf,'action':'vote','name':'Max','vote[2030-06-05]':'yes','vote[2030-06-07]':'yes'})
        assert_contains(page,'<div role="alert" class="alert" data-i18n="closed">This poll is closed.</div>')
        assert 'Your responses were saved.' not in page
        page,_=get(guest2,poll_url(pid,manage='0'*48))
        assert 'Host controls' not in page
        page,_=get(host,poll_url(pid,manage=token))
        page,_=post(host,poll_url(pid,manage=token),{'csrf':csrf(page),'action':'close','closed':'0'})
        assert_contains(page,'Umfrage schließen')
        # Reopening restores normal voting/editing without duplicating participants.
        page,_=get(guest1,poll_path(pid))
        page,reopened_url=post(guest1,poll_path(pid),{'csrf':csrf(page),'action':'vote','name':'Julia','vote[2030-06-05]':'no','vote[2030-06-07]':'yes'})
        assert urllib.parse.parse_qs(urllib.parse.urlsplit(reopened_url).query)['saved']==['1']
        assert_contains(page,'Deine Antworten wurden gespeichert.')
        assert_contains(page,'◎ <span data-count="2" data-forms="people">2 Personen</span></span>')
        assert_matrix_row(page, 'Julia', ['Nein', 'Ja'])
        assert len(json.loads(storage.read_text(encoding='utf-8'))[pid]['voters'])==2
        reset_rate_limits()
        page,_=get(host,'/')
        page,hybrid_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Hybrid','settings':'1','location':'Office <b>','allow_online':'on',
            'prefer_onsite':'on','online_days':'["2030-06-07","2031-01-01"]','dates':'["2030-06-05","2030-06-07"]'})
        hybrid_id=urllib.parse.urlsplit(hybrid_url).path.split('/')[-1]
        stored=json.loads(storage.read_text(encoding='utf-8'))[hybrid_id]
        assert (stored['location'],stored['allowMaybe'],stored['allowOnline'],stored['preferOnsite'],stored['onlineDays'])==('Office <b>',False,True,True,['2030-06-07'])
        member=client(); page,_=get(member,poll_path(hybrid_id))
        assert 'Office &lt;b&gt;' in page and 'value="maybe"' not in page and 'name="online[2030-06-05]"' in page and 'name="online[2030-06-07]"' not in page
        page,_=post(member,poll_path(hybrid_id),{'csrf':csrf(page),'action':'vote','name':'Kim','vote[2030-06-05]':'maybe','vote[2030-06-07]':'yes'})
        assert_alert(page,'answersMissing')
        page,_=get(member,poll_path(hybrid_id))
        page,_=post(member,poll_path(hybrid_id),{'csrf':csrf(page),'action':'vote','name':'Kim','vote[2030-06-05]':'yes','vote[2030-06-07]':'yes',
            'online[2030-06-05]':'1','online[2030-06-07]':'1','comment':'Late </script> '+'ä'*300})
        voter=json.loads(storage.read_text(encoding='utf-8'))[hybrid_id]['voters'][0]
        assert voter['online']==['2030-06-05'] and len(voter['comment'])==200 and voter['comment'].startswith('Late </script> ää')
        assert '</script> ä' not in page and 'class="tile yes-online"' in page and 'Ja, nur online' in page
        blob=re.search(r'<script type="application/json" id="poll-data">(.*?)</script>',page,re.DOTALL).group(1)
        assert 'proofHash' not in blob and 'ownerHash' not in blob and json.loads(blob)['voters'][0]['own'] is True
        page,_=post(member,poll_path(hybrid_id),{'csrf':csrf(page),'action':'vote','name':'Kim','vote[2030-06-05]':'no','vote[2030-06-07]':'no','online[2030-06-05]':'1'})
        voter=json.loads(storage.read_text(encoding='utf-8'))[hybrid_id]['voters'][0]
        assert 'online' not in voter and 'comment' not in voter

        # Link previews: absolute image, escaped title and never the management token.
        for path,title,text in ((poll_url(hybrid_id),'Hybrid','Welcher Termin passt dir? Einfach abstimmen, ohne Anmeldung.'),
                ('/de/','Terminumfrage erstellen: kostenlos, ohne Anmeldung · NoxPoll','Termine im Kalender auswählen, Link teilen und gemeinsam abstimmen. Kostenlos, ohne Konto, ohne Werbung und ohne Tracking.'),
                ('/de/faq/','Häufige Fragen zur Terminumfrage · NoxPoll','Antworten zu NoxPoll: abstimmen, Antworten ändern oder löschen, Umfragen verwalten und wann sie automatisch gelöscht werden.')):
            preview,_=get(client(),path)
            meta=dict(re.findall(r'<meta property="og:([a-z:_]+)" content="([^"]*)">',preview))
            assert (meta['title'],meta['description'])==(title,text), meta
            assert meta['image']==f'http://127.0.0.1:{PORT}/assets/share.png?v=2' and html.unescape(meta['url'])==URL+path
        with urllib.request.urlopen(meta['image'],timeout=HTTP_TIMEOUT) as response:
            assert response.headers['Content-Type']=='image/png' and len(response.read())<300_000, 'Messengers skip large images'
        host_view,_=get(host,poll_url(pid,manage=token))
        assert token not in host_view.split('</head>')[0], 'The head never contains the management token'

        # NP-224/NP-228: fixed addresses only on pages meant for search engines, a 404 for everything that does not exist.
        def search_links(page):
            head=page.split('</head>')[0]
            return ([html.unescape(u) for u in re.findall(r'<link rel="canonical" href="([^"]+)">',head)],
                {code:html.unescape(u) for code,u in re.findall(r'<link rel="alternate" hreflang="([^"]+)" href="([^"]+)">',head)},
                html.unescape(re.search(r'<meta property="og:url" content="([^"]+)">',head).group(1)))
        indexable=[]
        for name,base in (('','/?'),('about/','/?page=about&'),('faq/','/?page=faq&')):
            address={code:f'{URL}/{code}/{name}' for code in ('de','en')}
            indexable+=address.values()
            english=client(); get(english,'/en/')
            plain=base.rstrip('?&')
            for visitor,path,code in ((client(),base+'lang=de','de'),(client(),base+'lang=en','en'),(client(),base+'lang=fr','de'),
                    (client(),plain,'de'),(english,plain,'en'),(client(),base+'lang=en&created=1','en'),
                    (client(),'/de/'+name,'de'),(client(),'/en/'+name,'en'),(english,'/de/'+name+'?utm=x','de')):
                served,final=get(visitor,path)
                assert search_links(served)==([address[code]],{**address,'x-default':address['de'] if name else URL+'/'},address[code]), path
                assert final.split('?')[0]==address[code], path
        # Addresses used until January 2027, and spellings without the slash, lead to the one address. Only a stored language makes the target vary.
        def redirect(path,method='GET',cookie=None):
            status,headers,_=security_response(path,method,{'Host':f'127.0.0.1:{PORT}',**({'Cookie':cookie} if cookie else {})})
            assert 'no-store' in headers['Cache-Control'], path
            return status,headers.get('Location'),headers.get('Vary')
        for path,target in (('/?lang=de','/de/'),('/?lang=en','/en/'),('/index.php?lang=en','/en/'),('/de','/de/'),('/en/faq','/en/faq/'),('/de/?lang=en','/en/'),('/en/privacy/?lang=de','/de/privacy/'),
                *((f'/?page={page}&lang={code}',f'/{code}/{page}/') for page in ('faq','about','imprint','privacy') for code in ('de','en'))):
            for method in ('GET','HEAD'): assert redirect(path,method,'noxpoll_lang=en')==(301,target,None), path
        for path,target in (('/','/'),('/index.php','/'),('/?fbclid=x:80','/'),('/?page=faq','/faq/'),('/?manage=x','/')):
            assert redirect(path)==(302,'/de'+target,'Cookie') and redirect(path,cookie='noxpoll_lang=en')==(302,'/en'+target,'Cookie'), path
        for path in ('/de/','/en/faq/',poll_path(pid),poll_path(pid)+'?lang=en'): assert redirect(path)[:2]==(200,None), path
        for path in ('/foo','/de/foo/','/en/foo','/de/faq/more/','/de//','/fr/','/DE/','/de/p/'+pid,'/?page=internal&lang=en'): assert redirect(path)[:2]==(404,None), path
        # The language is stored only when an address differs from it, so a German first visit sets no language cookie.
        for path,cookie,stored in (('/de/',None,None),('/en/',None,'en'),('/en/','noxpoll_lang=en',None),('/de/','noxpoll_lang=en','de'),('/',None,None)):
            headers=security_response(path,headers={'Host':f'127.0.0.1:{PORT}',**({'Cookie':cookie} if cookie else {})})[1]
            assert re.findall(r'noxpoll_lang=(\w+)',' '.join(headers.get_all('Set-Cookie',[])))==([stored] if stored else []), (path,cookie)
        # An open form of the previous version still posts to an old address: answered there, never redirected away.
        for path,heading in (('/','Terminumfrage erstellen'),('/?lang=en','Create a date poll'),('/de/','Terminumfrage erstellen')):
            status,headers,body=security_response(path,'POST',{'Host':f'127.0.0.1:{PORT}'},b'action=create')
            assert status==200 and headers.get('Location') is None and heading in body, path
        # A poll created on a language page opens in that language, without a parameter in its address.
        reset_rate_limits(); visitor=client(); form,_=get(visitor,'/en/')
        created_page,created_url=post(visitor,'/en/',{'csrf':csrf(form),'action':'create','title':'English form','dates':'["2030-06-05"]'})
        assert '<html lang="en"' in created_page and 'lang=' not in created_url
        for path,expect in (('/de/imprint/',200),('/en/privacy/',200),('/de/?manage=x',200),('/de/?manage[]=x',200),('/en/faq/?manage=x',200),('/foo',404),('/de/foo/',404),
                (poll_url(pid),200),(poll_url(pid,manage=token),200),('/p/Unknown1',404),('/p/Unknown1?manage=x',404),('/?page=internal',404),('/?page=',404),('/?page[]=faq',404)):
            if '[]' in path:
                status,headers,served=security_response(path,headers={'Host':f'127.0.0.1:{PORT}'})
                assert status==expect and headers['X-Robots-Tag']==('noindex' if 'manage' in path else None), path
            else: served,_=get(client(),path,expect=expect)
            assert search_links(served)[:2]==([],{}), path
            assert 'og:image' in served, 'Link previews stay'
        page,_=get(host,'/')
        assert search_links(post(host,'/',{'csrf':csrf(page),'action':'create','title':' '})[0])[:2]==([],{}), 'No canonical on an error page'
        # Every other spelling of a poll address and every early exit carry the header as well.
        for path in ('/%70/'+pid,'//p/'+pid,'/p/'+pid+':80','/p?i18n=1&lang=en','/p/x?i18n=1&lang=fr','/?i18n=1&lang=de&manage=x'):
            assert security_response(path,headers={'Host':f'127.0.0.1:{PORT}'})[1].get_all('X-Robots-Tag')==['noindex'], path
        for path,value in ((poll_path(pid),['noindex']),('/',None)):
            status,headers,_=security_response(path,'POST',{'Host':f'127.0.0.1:{PORT}'},b'x'*65537)
            assert status==413 and headers.get_all('X-Robots-Tag')==value, path
            status,headers,_=security_response(path,headers={'Host':'other.example'})
            assert status==400 and headers.get_all('X-Robots-Tag')==value, path
        status,headers,body=security_response('/robots.txt',headers={'Host':f'127.0.0.1:{PORT}'})
        assert status==200 and headers['Content-Type'].startswith('text/plain')
        rules=[line for line in body.splitlines() if line and not line.startswith('#')]
        assert rules==['User-agent: *','Disallow:','Sitemap: https://noxpoll.at/sitemap.xml'], 'Blocking /p/ would hide its noindex from crawlers'
        status,headers,body=security_response('/sitemap.xml',headers={'Host':f'127.0.0.1:{PORT}'})
        assert status==200 and 'xml' in headers['Content-Type']
        listed=[node.text for node in ElementTree.fromstring(body).iter('{http://www.sitemaps.org/schemas/sitemap/0.9}loc')]
        assert listed==[url.replace(URL,'https://noxpoll.at') for url in indexable], 'The sitemap lists exactly the canonical addresses'
        # NP-225: own title and description per page and language, both reachable for the in-place switch.
        seen=set()
        for lang in ('de','en'):
            dictionary=json.loads(get(client(),f'/?i18n=1&lang={lang}')[0])['dict']
            for name,title_key,text_key in (('','pageTitle','homeDescription'),('faq/','faqTitle','faqDescription'),('about/','aboutTitle','aboutDescription')):
                served,_=get(client(),f'/{lang}/{name}')
                title=html.unescape(re.search('<title>(.*?)</title>',served).group(1)); text=html.unescape(re.search('<meta name="description" content="([^"]*)">',served).group(1))
                assert (title,text)==(dictionary[title_key],dictionary[text_key]) and 'NoxPoll' in title and len(title)<=65 and len(text)<=160, (title,text)
                assert f'data-title-key="{title_key}"' in served and f'data-description-key="{text_key}"' in served
                seen|={title,text}
        assert len(seen)==12, 'Every page and language has its own title and description'
        # NP-226: one heading with the search term, the slogan as the large claim, the explanation after the complete form.
        for lang,heading,step,faq_link in (('de','Terminumfrage erstellen','Link verschicken','Alle Fragen und Antworten'),('en','Create a date poll','Send the link','All questions and answers')):
            served,_=get(client(),f'/{lang}/')
            assert re.findall('<h1[^>]*>(.*?)</h1>',served)==[heading]
            assert_contains(served,'<p class="slogan">Great minds think alike.</p><p>Calendars don’t.</p>')
            intro=served.split('</form>')[1].split('</main>')[0]
            assert 'class="intro"' in intro and step in intro and intro.count('<details>')==4
            assert re.search(r'href="/'+lang+r'/faq/" data-lang-href[^>]*>'+faq_link,intro)
        for path in ('/de/faq/',poll_url(hybrid_id)): assert 'class="intro"' not in get(client(),path)[0], 'Start page only'

        # NP-222/NP-220: change and withdraw an answer on another device with the participant code.
        reset_rate_limits()
        page,_=get(host,'/')
        page,code_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Codes','settings':'1','allow_maybe':'on','dates':'["2030-06-05"]'})
        code_path=urllib.parse.urlsplit(code_url).path
        code_id=code_path.split('/')[-1]
        code_manage=urllib.parse.parse_qs(urllib.parse.urlsplit(code_url).query)['manage'][0]
        def code_poll(): return json.loads(storage.read_text(encoding='utf-8'))[code_id]
        laptop=client(); page,_=get(laptop,code_path)
        assert 'class="enter-code"' not in page and 'class="withdraw"' not in page, 'Nothing to open or delete before the first answer'
        page,_=post(laptop,code_path,{'csrf':csrf(page),'action':'vote','name':'Ada','comment':'Secret remark','vote[2030-06-05]':'yes'})
        code=re.search(r'<div class="own-code fresh">.*?id="own-code" translate="no" value="([A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4})">',page,re.S).group(1)
        assert_contains(page,'In einem anderen Browser oder auf einem anderen Gerät brauchst du dafür diesen Code.')
        page,_=get(laptop,code_path+'?lang=en')
        assert_contains(page,'<div class="own-code">'); assert_contains(page,code)
        assert_contains(page,'In another browser or on another device you need this code to do so.')
        # NP-227: the invitation follows an own answer, below the form, and never appears in the host view.
        assert page.index('class="own-poll"')>page.index('id="save-button"') and 'Create your own poll</a>' in page
        assert 'class="own-poll"' not in get(laptop,poll_url(code_id,manage=code_manage))[0], 'Not for the host, even with an own answer'
        phone=client(); page,_=get(phone,code_path)
        assert 'class="own-poll"' not in page, 'Not before an own answer'
        assert code not in page and code.replace('-','') not in page and 'class="withdraw"' not in page, 'Nobody else sees the code'
        host_page,_=get(host,poll_url(code_id,manage=code_manage)); assert code not in host_page, 'The host does not see the code either'
        # Neither the code as a cookie nor a wrong code opens the answer.
        for forged in (code,code.replace('-',''),code.replace('-','')+'.'+'0'*64):
            request=urllib.request.Request(URL+code_path,headers={'Cookie':'noxpoll_v_'+code_id+'='+forged})
            assert 'value="Ada"' not in urllib.request.urlopen(request,timeout=HTTP_TIMEOUT).read().decode()
        phone_csrf=csrf(page)
        page,_=post(phone,code_path,{'csrf':phone_csrf,'action':'code','code':'AAAA-<b>'})
        assert_alert(page,'codeUnknown'); assert_contains(page,'<details class="enter-code" open>'); assert_contains(page,'value="AAAA-&lt;b&gt;"')
        page,_=post(phone,code_path,{'csrf':'wrong','action':'code','code':code}); assert_alert(page,'sessionExpired')
        page,opened_url=post(phone,code_path,{'csrf':phone_csrf,'action':'code','code':code.lower().replace('-',' ')})
        assert urllib.parse.urlsplit(opened_url).query=='' and code not in opened_url
        assert_contains(page,'value="Ada"'); assert_contains(page,code); assert 'class="enter-code"' not in page
        page,_=post(phone,code_path,{'csrf':csrf(page),'action':'vote','name':'Ada','comment':'Secret remark','vote[2030-06-05]':'no'})
        assert len(code_poll()['voters'])==1 and code_poll()['voters'][0]['votes']=={'2030-06-05':'no'}
        page,_=get(laptop,code_path); assert_contains(page,'value="Ada"')
        laptop_csrf=csrf(page)
        host_page,_=get(host,poll_url(code_id,manage=code_manage))
        post(host,poll_url(code_id,manage=code_manage),{'csrf':csrf(host_page),'action':'close','closed':'1'})
        before_closed=storage.read_bytes()
        for payload in ({'action':'withdraw'},{'action':'code','code':code}):
            page,_=post(phone,code_path,{'csrf':phone_csrf,**payload}); assert_alert(page,'closed')
            assert code not in page and 'class="withdraw"' not in page
        assert storage.read_bytes()==before_closed
        host_page,_=get(host,poll_url(code_id,manage=code_manage))
        post(host,poll_url(code_id,manage=code_manage),{'csrf':csrf(host_page),'action':'close','closed':'0'})
        page,_=post(phone,code_path+'?saved=1',{'csrf':phone_csrf,'action':'withdraw'})
        assert_contains(page,'Deine Antwort wurde gelöscht.'); assert_contains(page,'>1 Antwort wurde zurückgezogen</p>')
        assert 'Ada' not in page and 'Secret remark' not in page and code not in page
        assert code_poll()['voters']==[] and code_poll()['withdrawn']==1 and 'Secret remark' not in storage.read_text(encoding='utf-8')
        page,_=get(phone,code_path); assert 'Deine Antwort wurde gelöscht.' not in page, 'The confirmation appears once'
        page,_=get(client(),code_path+'?lang=en'); assert_contains(page,'>1 answer was withdrawn</p>')
        page,_=post(laptop,code_path,{'csrf':laptop_csrf,'action':'withdraw'}); assert_alert(page,'answerGone')
        assert code_poll()['withdrawn']==1
        # Guessing is limited apart from voting.
        reset_rate_limits()
        guesser=client(); page,_=get(guesser,code_path); guess={'csrf':csrf(page),'action':'code','code':'AAAA-AAAA'}
        assert [post_response(guesser,code_path,guess)[0] for _ in range(21)]==[200]*20+[429]
        page,_=post(guesser,code_path,{'csrf':guess['csrf'],'action':'vote','name':'Eve','vote[2030-06-05]':'yes'})
        assert_contains(page,'Deine Antworten wurden gespeichert.')
        reset_rate_limits()

        conflict_page,_=get(client(),poll_url('notfound')+'?poll='+pid+'&lang=de',expect=404)
        assert_contains(conflict_page,'Die Umfrage wurde nicht gefunden.')
        assert_contains(conflict_page,'Neue Umfrage erstellen')
        page,_=get(host, '/')
        page,empty_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Empty results','dates':'["2030-06-05"]'})
        empty_id=urllib.parse.urlsplit(empty_url).path.split('/')[-1]
        assert re.fullmatch(r'[A-Za-z0-9_-]{8}',empty_id)
        assert empty_id!=pid
        empty_guest=client(); empty_page,_=get(empty_guest,poll_path(empty_id))
        assert_contains(empty_page, 'Noch keine Stimmen')
        assert '<table class="results-matrix"' not in empty_page
        assert_contains(empty_page, 'Wenn nötig')
        # NP-011: singular/plural counts for 0 participants and 1 date in both languages.
        assert_contains(empty_page, '▦ <span data-count="1" data-forms="daysCount">1 Termin</span></span>')
        assert_contains(empty_page, '◎ <span data-count="0" data-forms="people">0 Personen</span></span>')
        empty_page_en,_=get(client(),poll_url(empty_id,lang='en'))
        assert_contains(empty_page_en, '▦ <span data-count="1" data-forms="daysCount">1 date</span></span>')
        assert_contains(empty_page_en, '◎ <span data-count="0" data-forms="people">0 people</span></span>')
        # NP-011: 0 dates cannot be created via HTTP (1–24 required); inject a synthetic record into isolated storage only.
        before_zero=storage.read_text(encoding='utf-8')
        zero_polls=json.loads(before_zero)
        zero_polls['ZeroDate']={**zero_polls[empty_id],'id':'ZeroDate','dates':[],'voters':[]}
        storage.write_text(json.dumps(zero_polls),encoding='utf-8')
        zero_page,_=get(client(),poll_url('ZeroDate',lang='de'))
        assert_contains(zero_page, '▦ <span data-count="0" data-forms="daysCount">0 Termine</span></span>')
        assert_contains(zero_page, '◎ <span data-count="0" data-forms="people">0 Personen</span></span>')
        zero_page_en,_=get(client(),poll_url('ZeroDate',lang='en'))
        assert_contains(zero_page_en, '▦ <span data-count="0" data-forms="daysCount">0 dates</span></span>')
        assert_contains(zero_page_en, '◎ <span data-count="0" data-forms="people">0 people</span></span>')
        storage.write_text(before_zero,encoding='utf-8')

        page,_=get(host,'/')
        page,survivor_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Survivor poll','dates':'["2030-06-05"]'})
        survivor_id=urllib.parse.urlsplit(survivor_url).path.split('/')[-1]
        survivor_guest=client(); survivor_page,_=get(survivor_guest,poll_path(survivor_id))
        survivor_page,_=post(survivor_guest,poll_path(survivor_id),{'csrf':csrf(survivor_page),'action':'vote','name':'Casey','vote[2030-06-05]':'yes'})
        # NP-011: exactly one participant uses the singular form in both languages.
        assert_contains(survivor_page, '◎ <span data-count="1" data-forms="people">1 Person</span></span>')
        survivor_page_en,_=get(client(),poll_url(survivor_id,lang='en'))
        assert_contains(survivor_page_en, '◎ <span data-count="1" data-forms="people">1 person</span></span>')
        assert '1 people' not in survivor_page_en and '1 Personen' not in survivor_page

        host_poll_url=poll_url(pid,manage=token,lang='de')
        page,_=get(host,host_poll_url)
        assert_contains(page,'Umfrage löschen')
        assert_contains(page,'Die Umfrage und alle abgegebenen Antworten werden aus dem aktiven Speicher entfernt.')
        assert_contains(page,'name="confirmation" required pattern="DELETE"')
        participant_page,_=get(guest2,poll_path(pid))
        assert 'Umfrage löschen' not in participant_page and 'Delete poll' not in participant_page
        storage_before_rejected_deletes=storage.read_bytes()

        page,_=get(host,poll_url(pid,manage='0'*48,lang='en'))
        assert 'Delete poll' not in page
        page,_=post(host,poll_url(pid,manage='0'*48,lang='en'),{'csrf':csrf(page),'action':'delete','confirmation':'DELETE'})
        assert_alert(page,'notAuthorized')
        page,_=post(host,host_poll_url,{'action':'delete','confirmation':'DELETE'})
        assert_alert(page,'sessionExpired')
        page,_=post(host,host_poll_url,{'csrf':'invalid','action':'delete','confirmation':'DELETE'})
        assert_alert(page,'sessionExpired')
        page,_=get(host,host_poll_url)
        page,_=post(host,host_poll_url,{'csrf':csrf(page),'action':'delete'})
        assert_contains(page,'Gib DELETE ein, um die Löschung zu bestätigen.')
        page,_=get(host,host_poll_url)
        page,_=post(host,host_poll_url,{'csrf':csrf(page),'action':'delete','confirmation':'delete'})
        assert_contains(page,'Gib DELETE ein, um die Löschung zu bestätigen.')
        page,_=post(guest2,poll_path(pid),{'csrf':csrf(participant_page),'action':'delete','confirmation':'DELETE'})
        assert_alert(page,'notAuthorized')
        page,_=get(host,'/')
        page,_=post(host,poll_url('notfound',manage=token,lang='de'),{'csrf':csrf(page),'action':'delete','confirmation':'DELETE'},expect=404)
        assert_alert(page,'notFound','de')
        assert storage.read_bytes()==storage_before_rejected_deletes

        # User text is cut by characters, like maxlength, and never inside a UTF-8 sequence.
        reset_rate_limits()
        writer=client()
        long_texts={'title':'a'+'ö'*109,'description':'Zeile\r\n'+'é'*794,'location':'x'+'ü'*159}
        home,_=get(writer,'/')
        page,long_url=post(writer,'/',dict(long_texts,csrf=csrf(home),action='create',dates='["2030-06-05"]',settings='1'))
        long_id=urllib.parse.urlsplit(long_url).path.split('/')[-1]
        saved=json.loads(storage.read_bytes()).get(long_id)
        assert saved, 'A title at the limit with multibyte characters creates the poll'
        assert saved['title']==long_texts['title'] and saved['location']==long_texts['location']
        assert saved['description']=='Zeile\n'+'é'*794, 'A line break counts as one character'
        voter=client()
        ballot,_=get(voter,poll_path(long_id))
        page,_=post(voter,poll_path(long_id),{'csrf':csrf(ballot),'action':'vote','name':'N'+'ß'*70,'comment':'c'+'😀'*250,'vote[2030-06-05]':'yes'})
        one=json.loads(storage.read_bytes())[long_id]['voters'][0]
        assert one['name']=='N'+'ß'*59 and one['comment']=='c'+'😀'*199
        ballot,_=get(voter,poll_path(long_id))
        post(voter,poll_path(long_id),{'csrf':csrf(ballot),'action':'vote','name':b'Bad \xff\xc3 name','comment':b'\xc3(','vote[2030-06-05]':'yes'})
        one=json.loads(storage.read_bytes())[long_id]['voters'][0]
        assert one['name']=='Bad \ufffd\ufffd name' and one['comment']=='\ufffd(', 'Invalid bytes are replaced, the rest is kept'
        manage_long=urllib.parse.parse_qs(urllib.parse.urlsplit(long_url).query)['manage'][0]
        page,_=get(writer,poll_url(long_id,manage=manage_long))
        post(writer,poll_url(long_id,manage=manage_long),{'csrf':csrf(page),'action':'delete','confirmation':'DELETE'})
        reset_rate_limits()

        # NP-306: every rejected request is explained in the interface language and changes nothing.
        for language in ('de','en'):
            reset_rate_limits()
            errors=client()
            home,_=get(errors,f'/{language}/')
            poll_page,_=get(errors,poll_path(pid))
            assert f'<html lang="{language}"' in poll_page
            # The language switch without reload takes the alert text from this dictionary.
            dictionary=json.loads(get(client(),'/?i18n=1&lang='+language)[0])['dict']
            for key,texts in REQUEST_ERRORS.items():
                assert dictionary[key]==texts[language=='en'], f'{language} dictionary: {key}'
            before_errors=storage.read_bytes()
            token_field={'csrf':csrf(home)}
            create=dict(token_field,action='create',title='Error texts',dates='["2030-06-05"]')
            vote=dict(token_field,action='vote',name='Kim',**{'vote[2030-06-05]':'yes','vote[2030-06-07]':'yes'})
            participant,host_view,wrong_host=poll_path(pid),poll_url(pid,manage=token),poll_url(pid,manage='0'*48)
            cases=[
                ('/',dict(create,csrf='invalid'),'sessionExpired'),
                ('/',dict(create,title=' '),'titleMissing'),
                ('/',{key:value for key,value in create.items() if key!='dates'},'datesCount'),
                ('/',dict(create,dates='[]'),'datesCount'),
                ('/',dict(create,dates='["tomorrow"]'),'dateInvalid'),
                ('/',dict(create,dates='["2030-02-29"]'),'dateInvalid'),
                ('/',dict(create,dates='["2020-01-01"]'),'pastDate'),
                (poll_path('Unknown1'),vote,'notFound'),
                (participant,dict(vote,name=' '),'nameMissing'),
                (participant,{key:value for key,value in vote.items() if key!='vote[2030-06-07]'},'answersMissing'),
                (participant,dict(vote,**{'vote[2030-06-05]':'invalid'}),'answersMissing'),
                (participant,dict(token_field,action='nonsense'),'error'),
                (wrong_host,dict(token_field,action='close',closed='1'),'notAuthorized'),
                (wrong_host,dict(token_field,action='edit',title='Renamed'),'notAuthorized'),
                (wrong_host,dict(token_field,action='delete',confirmation='DELETE'),'notAuthorized'),
                (host_view,dict(token_field,action='edit',title=' '),'titleMissing'),
                (host_view,dict(token_field,action='delete',confirmation='delete'),'deleteInvalid'),
            ]
            for path,fields,key in cases:
                reset_rate_limits()
                status,_,body=post_response(errors,path,fields)
                assert status==(404 if key=='notFound' else 200), f'{language} {key}: status {status}'
                assert_alert(body,key,language)
                assert 'Request rejected' not in body and 'Exception' not in body, 'Internal messages stay internal'
            assert storage.read_bytes()==before_errors, 'Rejected requests must not change storage'
        reset_rate_limits()

        # Host edit of title, description and location.
        edit={'action':'edit','title':'Renamed meeting','description':'New <b>text</b>','location':'Room 4'}
        before_edit=storage.read_bytes()
        page,_=post(guest2,poll_path(pid),dict(edit,csrf=csrf(participant_page)))
        assert_alert(page,'notAuthorized')
        page,_=post(host,poll_url(pid,manage='0'*48,lang='en'),dict(edit,csrf=csrf(get(host,host_poll_url)[0])))
        assert_alert(page,'notAuthorized')
        page,_=post(host,host_poll_url,dict(edit,csrf='invalid'))
        assert_alert(page,'sessionExpired')
        assert_contains(page,'value="Renamed meeting"')
        page,_=get(host,host_poll_url)
        page,_=post(host,host_poll_url,dict(edit,csrf=csrf(page),title='   '))
        assert_contains(page,'Bitte gib einen Titel ein.')
        assert_contains(page,'data-open="1"')
        assert_contains(page,'<details class="edit-poll" open>')
        assert_contains(page,'New &lt;b&gt;text&lt;/b&gt;</textarea>')
        assert storage.read_bytes()==before_edit
        page,edited_url=post(host,host_poll_url,dict(edit,csrf=csrf(page)))
        assert urllib.parse.parse_qs(urllib.parse.urlsplit(edited_url).query)['edited']==['1']
        assert_contains(page,'Änderungen gespeichert')
        assert_contains(page,'<h1>Renamed meeting</h1>')
        assert 'New <b>text</b>' not in page
        stored=json.loads(storage.read_bytes())[pid]; original=json.loads(before_edit)[pid]
        assert stored['location']=='Room 4' and {k:v for k,v in stored.items() if k not in ('title','description','location')}=={k:v for k,v in original.items() if k not in ('title','description','location')}
        page,_=post(host,host_poll_url,{'csrf':csrf(page),'action':'edit','title':original['title'],'description':original['description'],'location':original.get('location','')})

        page,_=get(host,host_poll_url)
        page,_=post(host,host_poll_url,{'csrf':csrf(page),'action':'close','closed':'1'})
        page,_=post(host,host_poll_url,{'csrf':csrf(page),'action':'edit','title':original['title'],'description':'Edited while closed','location':''})
        assert_contains(page,'Edited while closed')
        host_poll_en=poll_url(pid,manage=token,lang='en')
        page,_=get(host,host_poll_en)
        assert_contains(page,'Delete poll')
        assert_contains(page,'The poll and all submitted answers will be removed from active storage.')
        assert_contains(page,'Type DELETE to confirm.')
        status,location=post_without_redirect(host,host_poll_en,{'csrf':csrf(page),'action':'delete','confirmation':'DELETE'})
        assert status==303
        assert location and urllib.parse.urlsplit(location).path=='/en/'
        deleted_query=urllib.parse.parse_qs(urllib.parse.urlsplit(location).query)
        assert deleted_query=={}
        assert token not in location
        assert not {'deleted','manage','created','saved'} & set(deleted_query)
        other_session=client()
        forged_other_home,_=get(other_session,'/?deleted=1&lang=en')
        assert 'The poll and its answers have been deleted from active storage.' not in forged_other_home
        assert 'Die Umfrage und ihre Antworten wurden aus dem aktiven Speicher gelöscht.' not in forged_other_home
        other_home,_=get(other_session,'/en/')
        assert 'The poll and its answers have been deleted from active storage.' not in other_home
        assert 'Die Umfrage und ihre Antworten wurden aus dem aktiven Speicher gelöscht.' not in other_home

        home_page,home_url=get(host,location)
        assert_contains(home_page,'The poll and its answers have been deleted from active storage.')
        assert token not in home_url
        home_reload,_=get(host,location)
        assert 'The poll and its answers have been deleted from active storage.' not in home_reload
        assert 'Die Umfrage und ihre Antworten wurden aus dem aktiven Speicher gelöscht.' not in home_reload
        forged_home,_=get(host,'/?deleted=1&lang=en')
        assert 'The poll and its answers have been deleted from active storage.' not in forged_home
        assert 'Die Umfrage und ihre Antworten wurden aus dem aktiven Speicher gelöscht.' not in forged_home

        deleted_participant_en,_=get(guest1,poll_url(pid,lang='en'),expect=404)
        assert_contains(deleted_participant_en,'Poll not found.')
        deleted_participant_de,_=get(guest1,poll_url(pid,lang='de'),expect=404)
        assert_contains(deleted_participant_de,'Die Umfrage wurde nicht gefunden.')
        assert 'Test meeting' not in deleted_participant_en and 'Test meeting' not in deleted_participant_de
        stale_post,_=post(guest1,poll_url(pid,lang='en'),{'csrf':guest1_csrf,'action':'vote','name':'Julia','vote[2030-06-05]':'yes','vote[2030-06-07]':'yes'},expect=404)
        assert_contains(stale_post,'Poll not found.')
        deleted_host,_=get(host,poll_url(pid,manage=token),expect=404)
        assert_contains(deleted_host,'Poll not found.')
        survivor_after_delete_en,_=get(survivor_guest,poll_url(survivor_id,lang='en'))
        assert_contains(survivor_after_delete_en,'Survivor poll')
        assert_matrix_row(survivor_after_delete_en,'Casey',['Yes'])
        survivor_after_delete_de,_=get(survivor_guest,poll_url(survivor_id,lang='de'))
        assert_contains(survivor_after_delete_de,'Survivor poll')
        assert_matrix_row(survivor_after_delete_de,'Casey',['Ja'])

        reset_rate_limits()
        page,_=get(host,'/')
        page,german_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'German deletion','dates':'["2030-06-05"]'})
        german_id=urllib.parse.urlsplit(german_url).path.split('/')[-1]
        german_token=urllib.parse.parse_qs(urllib.parse.urlsplit(german_url).query)['manage'][0]
        german_manage_url=poll_url(german_id,manage=german_token,lang='de')
        page,_=get(host,german_manage_url)
        assert_contains(page,'Umfrage löschen')
        status,german_location=post_without_redirect(host,german_manage_url,{'csrf':csrf(page),'action':'delete','confirmation':'DELETE'})
        assert status==303 and german_location=='/de/#removed='+german_id
        assert german_token not in german_location
        german_home,_=get(host,german_location)
        assert_contains(german_home,'Die Umfrage und ihre Antworten wurden aus dem aktiven Speicher gelöscht.')
        german_reload,_=get(host,german_location)
        assert 'Die Umfrage und ihre Antworten wurden aus dem aktiven Speicher gelöscht.' not in german_reload

        page,_=get(host,'/')
        page,expired_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Expired open poll','dates':'["2030-06-05"]','retentionPolicy':'account_persistent_v1'})
        expired_id=urllib.parse.urlsplit(expired_url).path.split('/')[-1]
        expired_token=urllib.parse.parse_qs(urllib.parse.urlsplit(expired_url).query)['manage'][0]
        expired_host_url=poll_url(expired_id,manage=expired_token,lang='en')
        expired_host_page,_=get(host,expired_host_url)
        expired_csrf=csrf(expired_host_page)
        expired_guest=client()
        expired_guest_page,_=get(expired_guest,poll_url(expired_id,lang='en'))
        assert_contains(expired_guest_page,'Expired open poll')
        expired_guest_csrf=csrf(expired_guest_page)
        polls=json.loads(storage.read_text(encoding='utf-8'))
        assert polls[expired_id]['retentionPolicy']=='anonymous_v1'
        polls[expired_id]['createdAt']=(datetime.now(timezone.utc)-timedelta(days=181)).isoformat(timespec='seconds')
        polls[expired_id]['voters']=[{
            'name':'Expired Secret Participant',
            'votes':{'2030-06-05':'yes'},
            'proofHash':'0'*64,
            'updatedAt':'2026-01-01T00:00:00+00:00'
        }]
        survivor_before_expired_delete=polls[survivor_id].copy()
        storage.write_text(json.dumps(polls),encoding='utf-8')
        expired_storage_before_rejection=storage.read_bytes()
        expired_guest_page,_=get(expired_guest,poll_url(expired_id,lang='en'),expect=404)
        assert_contains(expired_guest_page,'Poll not found.')
        assert 'Expired Secret Participant' not in expired_guest_page
        assert 'class="results"' not in expired_guest_page
        assert 'name="action" value="vote"' not in expired_guest_page
        assert storage.read_bytes()==expired_storage_before_rejection
        expired_vote,_=post(expired_guest,poll_url(expired_id,lang='en'),{'csrf':expired_guest_csrf,'action':'vote','name':'Morgan','vote[2030-06-05]':'yes'},expect=404)
        assert_contains(expired_vote,'Poll not found.')
        assert storage.read_bytes()==expired_storage_before_rejection
        expired_host_page,_=get(host,expired_host_url)
        assert_contains(expired_host_page,'Delete poll')
        assert_contains(expired_host_page,'Type DELETE to confirm.')
        assert 'Expired open poll' not in expired_host_page
        assert 'Expired Secret Participant' not in expired_host_page
        assert 'class="results"' not in expired_host_page
        assert 'name="action" value="delete"' in expired_host_page
        assert 'name="action" value="vote"' not in expired_host_page
        assert 'name="action" value="close"' not in expired_host_page
        assert len(re.findall(r'<form\b',expired_host_page))==1
        expired_not_owner,_=get(host,poll_url(expired_id,manage='0'*48,lang='en'),expect=404)
        assert_contains(expired_not_owner,'Poll not found.')
        assert 'Delete poll' not in expired_not_owner
        assert 'name="action" value="delete"' not in expired_not_owner
        assert 'Expired Secret Participant' not in expired_not_owner
        expired_unauthorized_delete,_=post(host,poll_url(expired_id,manage='0'*48,lang='en'),{'csrf':expired_csrf,'action':'delete','confirmation':'DELETE'},expect=404)
        assert_contains(expired_unauthorized_delete,'Poll not found.')
        assert storage.read_bytes()==expired_storage_before_rejection
        expired_close,_=post(host,expired_host_url,{'csrf':expired_csrf,'action':'close','closed':'1'})
        assert_contains(expired_close,'Poll not found.')
        assert storage.read_bytes()==expired_storage_before_rejection
        expired_reopen,_=post(host,expired_host_url,{'csrf':expired_csrf,'action':'close','closed':'0'})
        assert_contains(expired_reopen,'Poll not found.')
        assert storage.read_bytes()==expired_storage_before_rejection
        expired_bad_csrf,_=post(host,expired_host_url,{'csrf':'invalid','action':'delete','confirmation':'DELETE'})
        assert_alert(expired_bad_csrf,'sessionExpired')
        assert storage.read_bytes()==expired_storage_before_rejection
        expired_missing_confirmation,_=post(host,expired_host_url,{'csrf':expired_csrf,'action':'delete'})
        assert_contains(expired_missing_confirmation,'Type DELETE to confirm deletion.')
        assert storage.read_bytes()==expired_storage_before_rejection
        expired_wrong_confirmation,_=post(host,expired_host_url,{'csrf':expired_csrf,'action':'delete','confirmation':'delete'})
        assert_contains(expired_wrong_confirmation,'Type DELETE to confirm deletion.')
        assert storage.read_bytes()==expired_storage_before_rejection
        expired_status,expired_location=post_without_redirect(host,expired_host_url,{'csrf':expired_csrf,'action':'delete','confirmation':'DELETE'})
        assert expired_status==303
        assert expired_location and urllib.parse.urlsplit(expired_location).path=='/en/'
        expired_query=urllib.parse.parse_qs(urllib.parse.urlsplit(expired_location).query)
        assert expired_query=={}
        assert expired_token not in expired_location
        assert not {'deleted','manage','created','saved'} & set(expired_query)
        expired_other_session=client()
        expired_other_home,_=get(expired_other_session,expired_location)
        assert 'The poll and its answers have been deleted from active storage.' not in expired_other_home
        expired_home,_=get(host,expired_location)
        assert_contains(expired_home,'The poll and its answers have been deleted from active storage.')
        expired_home_reload,_=get(host,expired_location)
        assert 'The poll and its answers have been deleted from active storage.' not in expired_home_reload
        polls_after_expiry=json.loads(storage.read_text(encoding='utf-8'))
        assert expired_id not in polls_after_expiry
        assert polls_after_expiry[survivor_id]==survivor_before_expired_delete

        page,_=get(host,'/')
        page,unknown_policy_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Unknown future policy','dates':'["2030-06-05"]'})
        unknown_policy_id=urllib.parse.urlsplit(unknown_policy_url).path.split('/')[-1]
        unknown_policy_token=urllib.parse.parse_qs(urllib.parse.urlsplit(unknown_policy_url).query)['manage'][0]
        unknown_policy_manage_url=poll_url(unknown_policy_id,manage=unknown_policy_token,lang='en')
        unknown_polls=json.loads(storage.read_text(encoding='utf-8'))
        unknown_polls[unknown_policy_id].update({'retentionPolicy':'account_persistent_v1','createdAt':'2020-01-01T00:00:00Z'})
        storage.write_text(json.dumps(unknown_polls),encoding='utf-8')
        unknown_guest_page,_=get(client(),poll_url(unknown_policy_id,lang='en'))
        assert_contains(unknown_guest_page,'Unknown future policy')
        assert 'name="action" value="vote"' in unknown_guest_page
        unknown_host_page,_=get(host,unknown_policy_manage_url)
        unknown_closed_page,_=post(host,unknown_policy_manage_url,{'csrf':csrf(unknown_host_page),'action':'close','closed':'1'})
        assert_contains(unknown_closed_page,'This poll is closed.')
        unknown_polls_after=json.loads(storage.read_text(encoding='utf-8'))
        assert unknown_polls_after[unknown_policy_id]['retentionPolicy']=='account_persistent_v1'
        assert unknown_polls_after[unknown_policy_id]['closed'] is True

        page,_=get(host,'/')
        page,late_reopen_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Late reopen poll','dates':'["2030-06-05"]'})
        late_reopen_id=urllib.parse.urlsplit(late_reopen_url).path.split('/')[-1]
        late_reopen_token=urllib.parse.parse_qs(urllib.parse.urlsplit(late_reopen_url).query)['manage'][0]
        late_reopen_manage_url=poll_url(late_reopen_id,manage=late_reopen_token,lang='en')
        page,_=get(host,late_reopen_manage_url)
        original_created=(datetime.now(timezone.utc)-timedelta(days=181)).isoformat(timespec='seconds')
        recent_closed=(datetime.now(timezone.utc)-timedelta(days=1)).isoformat(timespec='seconds')
        polls=json.loads(storage.read_text(encoding='utf-8'))
        polls[late_reopen_id].update({'retentionPolicy':'anonymous_v1','createdAt':original_created,'closed':True,'closedAt':recent_closed})
        storage.write_text(json.dumps(polls),encoding='utf-8')
        late_reopen_storage_before=storage.read_bytes()
        late_reopen_page,_=post(host,late_reopen_manage_url,{'csrf':csrf(page),'action':'close','closed':'0'})
        assert_alert(late_reopen_page,'expired','en')
        assert_contains(late_reopen_page,'This poll is closed.')
        late_reopen_page,_=post(host,poll_url(late_reopen_id,manage=late_reopen_token,lang='de'),{'csrf':csrf(page),'action':'close','closed':'0'})
        assert_alert(late_reopen_page,'expired','de')
        get(host,'/en/')
        assert storage.read_bytes()==late_reopen_storage_before

        page,_=get(host,'/')
        page,traffic_cleanup_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Traffic-trigger cleanup','dates':'["2030-06-05"]'})
        traffic_cleanup_id=urllib.parse.urlsplit(traffic_cleanup_url).path.split('/')[-1]
        polls=json.loads(storage.read_text(encoding='utf-8'))
        polls[traffic_cleanup_id].update({
            'createdAt':(datetime.now(timezone.utc)-timedelta(days=181)).isoformat(timespec='seconds'),
            'voters':[{'name':'Expired cleanup response','votes':{'2030-06-05':'yes'},'proofHash':'1'*64,'updatedAt':'2026-01-01T00:00:00+00:00'}]
        })
        storage.write_text(json.dumps(polls),encoding='utf-8')
        cleanup_marker=DatabaseCleanupMarker(storage) if database_config else Path(str(storage)+'.retention-cleanup-date')
        cleanup_marker.write_text((datetime.now(timezone.utc).date()-timedelta(days=1)).isoformat()+'\n',encoding='utf-8')
        cleanup_home,_=get(host,'/')
        assert_contains(cleanup_home,'Create poll')
        polls_after_traffic_cleanup=json.loads(storage.read_text(encoding='utf-8'))
        assert traffic_cleanup_id not in polls_after_traffic_cleanup
        assert unknown_policy_id in polls_after_traffic_cleanup
        assert late_reopen_id in polls_after_traffic_cleanup

        reset_rate_limits()
        page,_=get(host,'/')
        page,failure_probe_poll_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Cleanup failure survivor','dates':'["2030-06-05"]'})
        failure_probe_id=urllib.parse.urlsplit(failure_probe_poll_url).path.split('/')[-1]
        page,failed_cleanup_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Retry after maintenance failure','dates':'["2030-06-05"]'})
        failed_cleanup_id=urllib.parse.urlsplit(failed_cleanup_url).path.split('/')[-1]
        polls=json.loads(storage.read_text(encoding='utf-8'))
        polls[failure_probe_id]['voters']=[{
            'name':'Retained response',
            'votes':{'2030-06-05':'maybe'},
            'proofHash':'2'*64,
            'updatedAt':'2026-01-01T00:00:00+00:00'
        }]
        polls[failed_cleanup_id].update({
            'createdAt':(datetime.now(timezone.utc)-timedelta(days=181)).isoformat(timespec='seconds'),
            'voters':[{
                'name':'Expired response',
                'votes':{'2030-06-05':'yes'},
                'proofHash':'4'*64,
                'updatedAt':'2026-01-01T00:00:00+00:00'
            }]
        })
        storage.write_text(json.dumps(polls),encoding='utf-8')
        cleanup_marker.unlink()
        cleanup_marker.mkdir()
        failure_snapshot=storage.read_bytes()
        maintenance_failure_page,_=get(host,poll_url(failure_probe_id,lang='en'))
        assert_contains(maintenance_failure_page,'Cleanup failure survivor')
        assert_matrix_row(maintenance_failure_page,'Retained response',['If needed'])
        assert 'Invalid retention cleanup marker.' not in maintenance_failure_page
        assert str(storage) not in maintenance_failure_page
        assert storage.read_bytes()==failure_snapshot
        assert cleanup_marker.is_dir()
        assert 'NoxPoll automatic retention cleanup failed.' in server_log_text(server_log)
        preserved_polls=json.loads(storage.read_text(encoding='utf-8'))
        assert preserved_polls[failure_probe_id]['voters'][0]['name']=='Retained response'
        assert preserved_polls[failed_cleanup_id]['voters'][0]['name']=='Expired response'
        cleanup_marker.rmdir()
        retry_page,_=get(host,'/')
        assert_contains(retry_page,'Create poll')
        retried_polls=json.loads(storage.read_text(encoding='utf-8'))
        assert failed_cleanup_id not in retried_polls
        assert retried_polls[failure_probe_id]['voters'][0]['name']=='Retained response'
        assert cleanup_marker.is_file()
        poll_limit_records={}
        for index in range(2000):
            poll_id=f'{index:08d}'
            poll_limit_records[poll_id]={
                'id':poll_id,'title':'Capacity fixture','description':'','dates':['2030-06-05'],
                'ownerHash':f'{index:064x}','closed':False,'createdAt':'2026-01-01T00:00:00+00:00',
                'retentionPolicy':'account_persistent_v1','voters':[]
            }
        storage.write_text(json.dumps(poll_limit_records),encoding='utf-8')
        poll_limit_snapshot=storage.read_bytes()
        for language,message in (
            ('de','Die maximale Anzahl gespeicherter Umfragen ist erreicht.'),
            ('en','The maximum number of stored polls has been reached.')
        ):
            capacity_client=client()
            home,_=get(capacity_client,f'/{language}/')
            rejected_create,_=post(capacity_client,'/',{
                'csrf':csrf(home),'action':'create','title':'Over capacity','dates':'["2030-06-05"]'
            })
            assert_contains(rejected_create,message)
            assert str(storage) not in rejected_create
            assert 'Capacity fixture' not in rejected_create
            assert storage.read_bytes()==poll_limit_snapshot

        participant_poll_id='CapLim01'
        participant_limit_poll={
            'id':participant_poll_id,'title':'Participant capacity fixture','description':'','dates':['2030-06-05'],
            'ownerHash':'a'*64,'closed':False,'createdAt':datetime.now(timezone.utc).isoformat(timespec='seconds'),
            'retentionPolicy':'anonymous_v1','voters':[
                {
                    'name':f'Existing {index}','votes':{'2030-06-05':'yes'},
                    'proofHash':f'{index+1:064x}','updatedAt':'2026-01-01T00:00:00+00:00'
                } for index in range(100)
            ]
        }
        storage.write_text(json.dumps({participant_poll_id:participant_limit_poll}),encoding='utf-8')
        participant_limit_snapshot=storage.read_bytes()
        for language,message in (
            ('de','Diese Umfrage hat die maximale Zahl von 100 Teilnehmenden erreicht.'),
            ('en','This poll has reached its limit of 100 participants.')
        ):
            capacity_client=client()
            home,_=get(capacity_client,f'/{language}/')
            poll_page,_=get(capacity_client,poll_path(participant_poll_id)+f'?lang={language}')
            rejected_vote,_=post(capacity_client,poll_path(participant_poll_id),{
                'csrf':csrf(poll_page),'action':'vote','name':'New participant','vote[2030-06-05]':'no'
            })
            assert_contains(rejected_vote,message)
            assert str(storage) not in rejected_vote
            assert storage.read_bytes()==participant_limit_snapshot

        # Rate limits: isolated limiter window and poll fixture; production thresholds stay in force.
        reset_rate_limits()
        rate_token='c'*48
        rate_poll_id='RateLim1'
        storage.write_text(json.dumps({rate_poll_id:{
            'id':rate_poll_id,'title':'Rate limit fixture','description':'','dates':['2030-06-05'],
            'ownerHash':hashlib.sha256(rate_token.encode()).hexdigest(),'closed':False,
            'createdAt':datetime.now(timezone.utc).isoformat(timespec='seconds'),'retentionPolicy':'anonymous_v1','voters':[]
        }}),encoding='utf-8')
        rate_snapshot=storage.read_bytes()
        rate_client=client()
        home,_=get(rate_client,'/en/')
        rate_csrf=csrf(home)
        for attempt in range(6):
            status,_,body=post_response(rate_client,'/',{'csrf':rate_csrf,'action':'create','title':'','dates':'[]'})
            assert status==200 and 'Please enter a title.' in body, f'Invalid create attempt {attempt+1} must be counted, not blocked'
        assert storage.read_bytes()==rate_snapshot
        rate_key=Path(str(storage)+'.ratelimit.key').read_text(encoding='utf-8').strip()
        state_text=rate_limit_state.read_text(encoding='utf-8')
        assert '127.0.0.1' not in state_text and rate_key not in state_text
        forged={'X-Forwarded-For':'203.0.113.77','Forwarded':'for=203.0.113.77','X-Real-IP':'203.0.113.77','Client-IP':'203.0.113.77'}
        status,headers,body=post_response(rate_client,'/',{'csrf':rate_csrf,'action':'create','title':'Blocked create','dates':'["2030-06-05"]'},forged)
        assert status==429, f'Forged proxy headers must not bypass the create limit (status {status})'
        retry_after=headers.get('Retry-After')
        assert retry_after and retry_after.isdigit() and 1<=int(retry_after)<=3600
        assert_contains(body,'Too many attempts in a short time.')
        assert storage.read_bytes()==rate_snapshot
        blocked_state=rate_limit_state.read_bytes()
        shared_ip_client=client()
        home_de,_=get(shared_ip_client,'/de/')
        status,headers,body_de=post_response(shared_ip_client,'/',{'csrf':csrf(home_de),'action':'create','title':'Gesperrt','dates':'["2030-06-05"]'})
        assert status==429 and headers.get('Retry-After','').isdigit()
        assert_contains(body_de,'Zu viele Versuche in kurzer Zeit.')
        for rate_page in (body,body_de):
            rate_page=rate_page.replace(URL+'/','/')  # the link preview names the site's own address, here 127.0.0.1
            for sensitive in ('127.0.0.1','203.0.113.77',str(storage),'ratelimit',rate_key,rate_token,'RateLimit'):
                assert sensitive not in rate_page, 'Rate-limit response must not expose internal details'
        assert rate_limit_state.read_bytes()==blocked_state, 'Blocked requests must not extend or change the window'
        status,_,body=post_response(rate_client,'/',{'csrf':'invalid','action':'create','title':'Forged','dates':'["2030-06-05"]'})
        assert status==200 and 'Session expired; reload the page.' in body
        assert storage.read_bytes()==rate_snapshot and rate_limit_state.read_bytes()==blocked_state

        assert_contains(get(rate_client,'/en/')[0],'Create poll')
        assert_contains(get(rate_client,'/en/faq/')[0],'Frequently asked questions')
        rate_guest=client()
        guest_page,_=get(rate_guest,poll_url(rate_poll_id,lang='en'))
        assert_contains(guest_page,'Rate limit fixture')
        status,headers,_=post_response(rate_guest,poll_url(rate_poll_id,lang='en'),{'csrf':csrf(guest_page),'action':'vote','name':'Riley','vote[2030-06-05]':'yes'})
        assert status==303 and 'saved=1' in headers.get('Location',''), 'Vote counter is independent of the exhausted create counter'
        rate_state=json.loads(rate_limit_state.read_text(encoding='utf-8'))
        for entry in rate_state['entries'].values():
            if entry['action']=='vote': entry['count']=150
        rate_limit_state.write_text(json.dumps(rate_state),encoding='utf-8')
        vote_snapshot=storage.read_bytes()
        status,headers,body=post_response(rate_guest,poll_url(rate_poll_id,lang='en'),{'csrf':csrf(guest_page),'action':'vote','name':'Riley edited','vote[2030-06-05]':'no'})
        assert status==429 and 1<=int(headers['Retry-After'])<=600, 'Existing participant edits count toward the vote limit'
        assert_contains(body,'Too many attempts in a short time.')
        new_guest=client()
        new_guest_page,_=get(new_guest,poll_url(rate_poll_id,lang='de'))
        status,_,body=post_response(new_guest,poll_url(rate_poll_id,lang='de'),{'csrf':csrf(new_guest_page),'action':'vote','name':'Neu','vote[2030-06-05]':'yes'})
        assert status==429 and 'Zu viele Versuche in kurzer Zeit.' in body
        assert storage.read_bytes()==vote_snapshot
        assert json.loads(storage.read_text(encoding='utf-8'))[rate_poll_id]['voters'][0]['name']=='Riley'

        rate_host=client()
        rate_manage_url=poll_url(rate_poll_id,manage=rate_token,lang='en')
        host_page,_=get(rate_host,rate_manage_url)
        status,_,_=post_response(rate_host,rate_manage_url,{'csrf':csrf(host_page),'action':'close','closed':'1'})
        assert status==303 and json.loads(storage.read_text(encoding='utf-8'))[rate_poll_id]['closed'] is True
        status,_,_=post_response(rate_host,rate_manage_url,{'csrf':csrf(host_page),'action':'close','closed':'0'})
        assert status==303 and json.loads(storage.read_text(encoding='utf-8'))[rate_poll_id]['closed'] is False
        polls=json.loads(storage.read_text(encoding='utf-8'))
        polls['RateExp1']={
            'id':'RateExp1','title':'Expired while limited','description':'','dates':['2030-06-05'],'ownerHash':'d'*64,'closed':False,
            'createdAt':(datetime.now(timezone.utc)-timedelta(days=181)).isoformat(timespec='seconds'),'retentionPolicy':'anonymous_v1','voters':[]
        }
        storage.write_text(json.dumps(polls),encoding='utf-8')
        cleanup_marker.write_text((datetime.now(timezone.utc).date()-timedelta(days=1)).isoformat()+'\n',encoding='utf-8')
        get(client(),'/')
        assert 'RateExp1' not in json.loads(storage.read_text(encoding='utf-8')), 'Automatic cleanup runs while rate limits are exhausted'

        exhausted_state=rate_limit_state.read_bytes()
        rate_key_path=Path(str(storage)+'.ratelimit.key')
        original_rate_key=rate_key_path.read_bytes()
        rate_key_path.unlink()
        missing_key_snapshot=storage.read_bytes()
        status,_,body=post_response(rate_client,'/',{'csrf':rate_csrf,'action':'create','title':'Key missing','dates':'["2030-06-05"]'})
        assert status==503 and 'Something went wrong.' in body, 'Missing key with existing state fails closed for creation'
        status,_,body_vote=post_response(new_guest,poll_url(rate_poll_id,lang='en'),{'csrf':csrf(new_guest_page),'action':'vote','name':'Key missing','vote[2030-06-05]':'yes'})
        assert status==503 and 'Something went wrong.' in body_vote, 'Missing key with existing state fails closed for voting'
        for failure_page in (body,body_vote):
            assert_contains(failure_page,'<div role="alert" class="alert" data-i18n="error">Something went wrong.</div>')
            failure_without_public_poll_link=failure_page.replace(URL+poll_path(rate_poll_id),'').replace(URL+'/','/')
            for sensitive in ('127.0.0.1',str(storage),'ratelimit',rate_key,rate_token,'RateLimit','Missing rate-limit key'):
                assert sensitive not in failure_without_public_poll_link, f'Missing-key response must not expose internal details: {sensitive!r}'
        assert not rate_key_path.exists(), 'Missing key must not be regenerated while state exists'
        assert rate_limit_state.read_bytes()==exhausted_state and storage.read_bytes()==missing_key_snapshot
        assert_contains(get(rate_client,'/en/')[0],'Create poll')
        host_page,_=get(rate_host,rate_manage_url)
        for closed in ('1','0'):
            status,_,_=post_response(rate_host,rate_manage_url,{'csrf':csrf(host_page),'action':'close','closed':closed})
            assert status==303, 'Host close/reopen remains available with a missing limiter key'
        rate_key_path.write_bytes(original_rate_key)
        status,headers,_=post_response(rate_client,'/',{'csrf':rate_csrf,'action':'create','title':'Key restored','dates':'["2030-06-05"]'})
        assert status==429 and 1<=int(headers['Retry-After'])<=3600, 'Original create counter remains effective after key restoration'
        status,headers,_=post_response(new_guest,poll_url(rate_poll_id,lang='en'),{'csrf':csrf(new_guest_page),'action':'vote','name':'Key restored','vote[2030-06-05]':'yes'})
        assert status==429 and 1<=int(headers['Retry-After'])<=600, 'Original vote counter remains effective after key restoration'
        assert rate_limit_state.read_bytes()==exhausted_state
        assert storage.read_bytes()==missing_key_snapshot
        rate_limit_state.write_text('not json',encoding='utf-8')
        unavailable_snapshot=storage.read_bytes()
        status,_,body=post_response(rate_client,'/',{'csrf':rate_csrf,'action':'create','title':'Limiter down','dates':'["2030-06-05"]'})
        assert status==503 and 'Something went wrong.' in body, 'Corrupt limiter state fails closed for creation'
        status,_,body_vote=post_response(new_guest,poll_url(rate_poll_id,lang='en'),{'csrf':csrf(new_guest_page),'action':'vote','name':'Down','vote[2030-06-05]':'yes'})
        assert status==503 and 'Something went wrong.' in body_vote, 'Corrupt limiter state fails closed for voting'
        for failure_page in (body,body_vote):
            assert str(storage) not in failure_page and 'ratelimit' not in failure_page and 'Syntax error' not in failure_page
        assert storage.read_bytes()==unavailable_snapshot
        assert rate_limit_state.read_text(encoding='utf-8')=='not json'
        assert 'NoxPoll rate limiter unavailable' in server_log_text(server_log)
        assert_contains(get(rate_client,'/en/')[0],'Create poll')
        host_page,_=get(rate_host,rate_manage_url)
        status,_,_=post_response(rate_host,rate_manage_url,{'csrf':csrf(host_page),'action':'close','closed':'1'})
        assert status==303, 'Host close remains available while the limiter is unavailable'

        rate_state=json.loads(exhausted_state)
        for entry in rate_state['entries'].values():
            entry['expires']=int(time.time())-1
        rate_limit_state.write_text(json.dumps(rate_state),encoding='utf-8')
        status,headers,_=post_response(rate_client,'/',{'csrf':rate_csrf,'action':'create','title':'Next window','dates':'["2030-06-05"]'})
        assert status==303 and urllib.parse.urlsplit(headers.get('Location','')).path.startswith('/p/'), 'Creation works again in the next window'

        rate_state=json.loads(rate_limit_state.read_text(encoding='utf-8'))
        for entry in rate_state['entries'].values():
            entry['count']=6 if entry['action']=='create' else 150
        rate_limit_state.write_text(json.dumps(rate_state),encoding='utf-8')
        host_page,_=get(rate_host,rate_manage_url)
        status,headers,_=post_response(rate_host,rate_manage_url,{'csrf':csrf(host_page),'action':'delete','confirmation':'DELETE'})
        assert status==303 and headers.get('Location')=='/en/#removed='+rate_poll_id, 'Host deletion remains available while rate limits are exhausted'
        assert rate_poll_id not in json.loads(storage.read_text(encoding='utf-8'))

        # SEC-01/02/03/05: local application security regressions.
        # Production FPM, actual HTTPS and Apache enforcement require target-host acceptance.
        reset_rate_limits()
        local_host=f'127.0.0.1:{PORT}'
        localhost_host=f'localhost:{PORT}'
        forwarded={'X-Forwarded-Host':'attacker.invalid','X-Forwarded-Proto':'https',
                   'Forwarded':'host=attacker.invalid;proto=https'}

        # Fresh requests verify actual session and language cookie attributes,
        # including when untrusted forwarded headers claim HTTPS.
        for accepted_host in (local_host,localhost_host,'localhost','127.0.0.1',
                              'localhost:1','127.0.0.1:65535'):
            status,headers,body=security_response('/en/',headers={'Host':accepted_host,**forwarded})
            assert status==200, f'Valid local Host must be accepted: {accepted_host}'
            assert_contains(body,'Create poll')
            assert_http_cookie(headers,'PHPSESSID')
            assert_http_cookie(headers,'noxpoll_lang')

        # Create a real poll and inspect its absolute share URLs with both local hostnames.
        sec_host=client()
        home,_=get(sec_host,'/')
        sec_page,sec_url=post(sec_host,'/',{
            'csrf':csrf(home),'action':'create','title':'SEC origin test','dates':'["2030-06-05"]'
        })
        sec_location=urllib.parse.urlsplit(sec_url)
        sec_id=sec_location.path.split('/')[-1]
        assert re.fullmatch(r'[A-Za-z0-9_-]{8}',sec_id)
        sec_token=urllib.parse.parse_qs(sec_location.query)['manage'][0]
        assert re.fullmatch(r'[a-f0-9]{48}',sec_token)
        assert_share_origin(sec_page,URL,sec_id,sec_token)
        share_path=poll_url(sec_id,manage=sec_token,created='1',lang='en')
        for accepted_host in (local_host,localhost_host):
            status,headers,body=security_response(share_path,headers={'Host':accepted_host,**forwarded})
            assert status==200, 'Valid Host with forwarded headers must succeed'
            assert_share_origin(body,'http://'+accepted_host,sec_id,sec_token)
            assert_http_cookie(headers,'PHPSESSID')
            assert_http_cookie(headers,'noxpoll_lang')

        # An independent participant votes and edits using the same identity cookie.
        sec_guest=client()
        sec_path=poll_url(sec_id,lang='en')
        guest_page,_=get(sec_guest,sec_path)
        vote_payload={'csrf':csrf(guest_page),'action':'vote','name':'Security voter',
                      'vote[2030-06-05]':'yes'}
        status,headers,_=post_response(sec_guest,sec_path,vote_payload,forwarded)
        assert status==303, 'Vote must succeed with forwarded headers ignored'
        assert_http_cookie(headers,'noxpoll_v_'+sec_id)
        guest_page,_=get(sec_guest,sec_path)
        assert_matrix_row(guest_page,'Security voter',['Yes'])
        vote_payload.update({'csrf':csrf(guest_page),'vote[2030-06-05]':'no'})
        status,headers,_=post_response(sec_guest,sec_path,vote_payload,forwarded)
        assert status==303, 'Vote edit must succeed'
        assert_http_cookie(headers,'noxpoll_v_'+sec_id)
        guest_page,_=get(sec_guest,sec_path)
        assert_matrix_row(guest_page,'Security voter',['No'])
        voters=json.loads(storage.read_text(encoding='utf-8'))[sec_id]['voters']
        assert len(voters)==1 and voters[0]['name']=='Security voter'
        assert voters[0]['votes']=={'2030-06-05':'no'}, 'Vote edit must not duplicate the participant'
        print('PASS: local Host acceptance, exact absolute share origins, forwarded-header isolation, all three HTTP cookie policies and vote identity')

        # Build real URL-encoded bodies; harmless extra form data supplies exact padding.
        def padded_form(payload,target):
            fields={**payload,'padding':''}
            base=urllib.parse.urlencode(fields).encode('ascii')
            assert len(base)<=target
            fields['padding']='x'*(target-len(base))
            encoded=urllib.parse.urlencode(fields).encode('ascii')
            assert len(encoded)==target, 'Incorrect encoded request-body length'
            return fields,encoded

        # At and below the boundary, valid creation must actually succeed.
        size_client=client()
        for size in (65535,65536):
            home,_=get(size_client,'/')
            fields,encoded=padded_form({
                'csrf':csrf(home),'action':'create','title':f'Security size {size}',
                'dates':'["2030-06-05"]'
            },size)
            before_ids=set(json.loads(storage.read_text(encoding='utf-8')))
            status,headers,_=post_response(size_client,'/',fields)
            assert status==303, f'{len(encoded)} bytes: expected successful creation (303), got {status}'
            location=headers.get('Location','')
            created_id=urllib.parse.urlsplit(location).path.split('/')[-1]
            after_ids=set(json.loads(storage.read_text(encoding='utf-8')))
            assert after_ids==before_ids|{created_id} and created_id not in before_ids
            print(f'PASS: {len(encoded)} encoded request bytes -> HTTP {status}, poll created')

        # Make retention cleanup due, so a misplaced guard cannot pass just because
        # the ordinary daily cleanup would otherwise be a no-op.
        size_home,_=get(size_client,'/')
        oversized_fields,oversized_body=padded_form({
            'csrf':csrf(size_home),'action':'create','title':'Must not be stored',
            'dates':'["2030-06-05"]'
        },65537)
        cleanup_marker.write_text((datetime.now(timezone.utc).date()-timedelta(days=1)).isoformat()+'\n',encoding='utf-8')
        protected_paths=(storage,rate_limit_state,rate_key_path,cleanup_marker)
        def security_snapshot():
            return (
                tuple(path.read_bytes() if path.exists() else None for path in protected_paths),
                {path.name:path.read_bytes() for path in session_directory.iterdir() if path.is_file()}
            )
        def assert_rejected(status,headers,before,expected):
            assert status==expected, f'Expected HTTP {expected}, got {status}'
            assert not headers.get_all('Set-Cookie',[]), 'Rejected request must not issue cookies'
            assert security_snapshot()==before, 'Rejected request must not change poll, limiter, retention or session state'

        # Unauthenticated malformed hosts, including missing Host and invalid ports.
        # An invalid Host must not be rescued by a valid-looking forwarded Host.
        for invalid_host in (None,'','attacker.invalid','noxpoll.at','www.noxpoll.at',
                             'localhost:0','127.0.0.1:65536','localhost:abc','localhost:'):
            headers={'X-Forwarded-Host':local_host,'X-Forwarded-Proto':'http'}
            if invalid_host is not None:
                headers['Host']=invalid_host
            before=security_snapshot()
            status,response_headers,_=security_response(headers=headers)
            assert_rejected(status,response_headers,before,400)

        # An invalid Host must also reject a mutation with a valid session/CSRF.
        before=security_snapshot()
        status,headers,_=post_response(size_client,'/',{
            'csrf':csrf(size_home),'action':'create','title':'Invalid Host mutation',
            'dates':'["2030-06-05"]'
        },{'Host':'attacker.invalid','X-Forwarded-Host':local_host})
        assert_rejected(status,headers,before,400)
        print('PASS: invalid/missing local Host and invalid ports rejected; forwarded Host cannot rescue requests; no cookies or state changes')

        # Fresh connection: no prior GET, no cookies and no session.
        # The body is identical to the authenticated oversized request below.
        before=security_snapshot()
        too_large={'de':'Deine Eingaben sind zu groß und wurden nicht gespeichert.','en':'Your input is too large and was not saved.'}
        for language,path,extra in (('de','/',{}),('en','/en/',{}),('en','/',{'Cookie':'noxpoll_lang=en'})):
            status,headers,body=security_response(path,'POST',{'Host':local_host,**extra},oversized_body)
            assert_rejected(status,headers,before,413)
            assert_contains(body,too_large[language])
            assert headers['Content-Type'].lower()=='text/plain; charset=utf-8'

        # Authenticated request with valid CSRF: proves rejection is not merely CSRF failure.
        before=security_snapshot()
        status,headers,_=post_response(size_client,'/',oversized_fields)
        assert_rejected(status,headers,before,413)
        print(f'PASS: {len(oversized_body)} encoded request bytes -> HTTP 413 with and without session; no cookies or state changes')

        # Positive control: an ordinary valid request now performs due cleanup.
        status,_,_=security_response('/de/',headers={'Host':local_host})
        assert status==200
        assert cleanup_marker.read_text(encoding='utf-8').strip()==datetime.now(timezone.utc).date().isoformat()
        print('PASS: due retention cleanup runs on a valid request, not rejected requests')

        # Missing poll storage fails closed with 503; it is never replaced by an empty database.
        reset_rate_limits()
        lost_token='e'*48
        lost_poll_id='LostSto1'
        storage.write_text(json.dumps({lost_poll_id:{
            'id':lost_poll_id,'title':'Restorable poll','description':'','dates':['2030-06-05'],
            'ownerHash':hashlib.sha256(lost_token.encode()).hexdigest(),'closed':False,
            'createdAt':datetime.now(timezone.utc).isoformat(timespec='seconds'),'retentionPolicy':'anonymous_v1',
            'voters':[{'name':'Restored voter','votes':{'2030-06-05':'yes'},'proofHash':'f'*64,'updatedAt':'2030-01-01T00:00:00+00:00'}]
        }}),encoding='utf-8')
        lost_backup=storage.read_bytes()
        lost_client=client()
        lost_home,_=get(lost_client,'/en/')
        lost_csrf=csrf(lost_home)
        lost_manage_url=poll_url(lost_poll_id,manage=lost_token)
        storage_aside=Path(directory.name)/'polls.json.restore-test'
        if database_config: config.write_text(storage.original.replace('password = ','password = wrong-'),encoding='utf-8')
        else:
            storage.rename(storage_aside)
            cleanup_marker.unlink(missing_ok=True)
        unavailable={'de':'Die Umfragedaten sind derzeit nicht verfügbar. Bitte versuche es später erneut.','en':'Poll data is currently unavailable. Please try again later.'}
        leak_terms=['noxpoll_test','database.conf','SQLSTATE',directory.name,str(storage),'polls.json','Exception','Stack trace','Fatal error','Warning:',lost_token]
        def assert_no_leak(body):
            for term in leak_terms:
                assert term not in body, f'Storage failure response must not leak {term!r}'
        for path in ['/','/en/','/de/faq/','/en/faq/','/de/about/','/en/about/','/de/imprint/','/en/privacy/']:
            status,body=get_response(client(),path)
            assert status==200, f'Informational page {path} remains available without poll storage'
            assert unavailable['de'] not in body and unavailable['en'] not in body
        for lang in ['de','en']:
            for path in [poll_url(lost_poll_id,lang=lang),poll_url(lost_poll_id,manage=lost_token,lang=lang),poll_url('Unknown9',lang=lang)]:
                status,body=get_response(client(),path)
                assert status==503, f'Poll route returns 503 without poll storage ({lang})'
                assert_contains(body,unavailable[lang])
                assert 'Restorable poll' not in body and 'Restored voter' not in body
                assert_no_leak(body)
        status,_,body=post_response(lost_client,'/',{'csrf':lost_csrf,'action':'create','title':'Must not be stored','dates':'["2030-06-05"]'})
        assert status==503, 'Poll creation fails with 503 without poll storage'
        assert_contains(body,unavailable['en'])
        assert_no_leak(body)
        status,_,body=post_response(lost_client,poll_path(lost_poll_id)+'?lang=en',{'csrf':lost_csrf,'action':'vote','name':'Late voter','vote[2030-06-05]':'yes'})
        assert status==503, 'Voting fails with 503 without poll storage'
        assert_contains(body,unavailable['en'])
        assert_no_leak(body)
        status,_,body=post_response(lost_client,lost_manage_url,{'csrf':lost_csrf,'action':'close'})
        assert status==503, 'Host close fails with 503 without poll storage'
        assert_no_leak(body)
        if not database_config:
            assert not storage.exists(), 'Missing poll storage must not be recreated by HTTP requests'
            assert not cleanup_marker.exists(), 'Failed automatic cleanup must not record a successful marker'
        assert list(Path(directory.name).glob('.polls-*'))==[], 'Failed storage access leaves no temporary replacement file'
        server_text=server_log_text(server_log)
        assert 'NoxPoll poll storage unavailable' in server_text and 'Stack trace' not in server_text, 'Storage failures are logged generically'
        if database_config:
            assert 'Access denied' not in server_text and 'noxpoll_test' not in server_text, 'The log names neither server nor user'
            config.write_text(storage.original,encoding='utf-8')
        else: storage_aside.rename(storage)
        assert storage.read_bytes()==lost_backup, 'Restored storage keeps original bytes'
        status,body=get_response(client(),poll_url(lost_poll_id,lang='en'))
        assert status==200 and 'Restorable poll' in body and 'Restored voter' in body, 'Restored poll and votes are served again'
        status,body=get_response(client(),poll_url('Unknown9',lang='en'))
        assert status==404 and 'Poll not found.' in body and unavailable['en'] not in body, 'Unknown poll ID behaves normally with healthy storage'
        # Live updates: same access rules as the page, no session, no cleanup; the browser suite covers the rest.
        status,body=get_response(client(),poll_path(lost_poll_id)+'?live='); state=json.loads(body); assert status==200 and state['voters'][0]['name']=='Restored voter' and state['base']==''
        assert not re.search('hash|salt|updatedAt',body,re.IGNORECASE) and get_response(client(),poll_path(lost_poll_id)+'?live='+state['version'])==(204,'')
        status,body=get_response(client(),poll_path('Unknown9')+'?live='); assert status==404 and json.loads(body)=={'deleted':True}
        assert storage.read_bytes()==lost_backup, 'Reads after restore do not modify restored storage'

        # An unopenable lock (path occupied by a directory) must not leak native PHP warnings.
        # With the database, unreadable settings must not fall back to the file.
        lock_path=config if database_config else Path(str(storage)+'.lock')
        lock_path.unlink(missing_ok=True)
        lock_path.mkdir()
        try:
            for lang in ['de','en']:
                for path in [poll_url(lost_poll_id,lang=lang),poll_url(lost_poll_id,manage=lost_token,lang=lang)]:
                    status,body=get_response(client(),path)
                    assert status==503, f'Unopenable storage lock returns controlled 503 ({lang})'
                    assert_contains(body,unavailable[lang])
                    assert_no_leak(body)
                    for term in ('fopen','Failed to open','<b>Warning</b>','.lock',str(BASE)):
                        assert term not in body, f'Lock failure must not leak native warning detail {term!r}'
            if not database_config: assert storage.read_bytes()==lost_backup, 'Lock failure leaves poll data unchanged'
        finally:
            lock_path.rmdir()
            if database_config: config.write_text(storage.original,encoding='utf-8')
        status,body=get_response(client(),poll_url(lost_poll_id,lang='en'))
        assert status==200 and 'Restorable poll' in body, 'Normal operation resumes after the lock path is restored'
        assert storage.read_bytes()==lost_backup
        # Maintenance: everybody gets the 503 page, only the browser that opened the key address may check the site.
        maintenance=Path(directory.name)/'maintenance'; key='check-before-opening-1'
        maintenance.write_text(key+'\n',encoding='utf-8')
        status,body=get_response(client(),poll_url(lost_poll_id,lang='en')); assert status==503 and unavailable['en'] in body
        assert get_response(client(),poll_path(lost_poll_id)+'?live=')==(503,'{}'), 'Open pages slow down during maintenance, they do not report a deletion'
        status,body=get_response(client(),'/de/faq/'); assert status==200 and unavailable['de'] not in body
        wrong=client(); get_response(wrong,'/?maintenance=wrong-key-wrong-key')
        status,_=get_response(wrong,poll_url(lost_poll_id,lang='en')); assert status==503
        owner=client(); get(owner,'/?maintenance='+key)
        status,body=get_response(owner,poll_url(lost_poll_id,lang='en')); assert status==200 and 'Restorable poll' in body and key not in body
        status,_=get_response(client(),poll_url(lost_poll_id,lang='en')); assert status==503, 'Other browsers stay out'
        maintenance.unlink()
        status,_=get_response(client(),poll_url(lost_poll_id,lang='en')); assert status==200
        print('PASS: missing poll storage returns DE/EN 503 without leaks or replacement storage, informational pages stay available, restore preserves polls and votes')
        print('PASS: creation, poll/participant capacity and DE/EN feedback, rate limits with 429/Retry-After and fail-closed limiter, vote editing/totals, close/reopen, retention expiry/cleanup and host-only deletion, authorization/CSRF/confirmation, secret-free redirects, unrelated-data preservation and DE/EN FAQ/About')
    finally:
        try:
            if server is not None:
                stop_server(server)
        finally:
            server_log.close()
            directory.cleanup()
