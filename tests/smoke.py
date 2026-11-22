"""Isolated HTTP integration smoke test for the scheduling POC.

Requires PHP 8.1+ and Python 3. Uses a temporary data file; never deletes
the developer's actual var/polls.json.
"""
import http.cookiejar
import html
import os
import re
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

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

def open_url(c, request, path, method, timeout=HTTP_TIMEOUT):
    try:
        with c.open(request, timeout=timeout) as response:
            return response.read().decode(),response.geturl()
    except urllib.error.HTTPError as error:
        raise RuntimeError(f'HTTP {method} {safe_path(path)} returned status {error.code}') from None
    except (urllib.error.URLError, TimeoutError, OSError) as error:
        reason = error.reason if isinstance(error, urllib.error.URLError) else error
        detail = 'timed out' if isinstance(reason, TimeoutError) else f'failed ({type(reason).__name__})'
        raise RuntimeError(f'HTTP {method} {safe_path(path)} {detail}') from None

def get(c, path='/', timeout=HTTP_TIMEOUT):
    return open_url(c,URL+path,path,'GET',timeout)

def poll_path(poll_id):
    return '/p/'+poll_id

def poll_url(poll_id, **query):
    path = poll_path(poll_id)
    return path+('?' + urllib.parse.urlencode(query) if query else '')

def post(c, path, payload):
    request = urllib.request.Request(URL+path, data=urllib.parse.urlencode(payload).encode(), method='POST')
    return open_url(c,request,path,'POST')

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

def assert_contains(text, term):
    assert term in text, f'Expected {term!r}'

def assert_matrix_row(page, name, choices):
    row = f'<tr><th scope="row">{html.escape(name, quote=True)}</th>'
    row += ''.join(f'<td>{choice}</td>' for choice in choices)
    row += '</tr>'
    assert_contains(page, row)

if __name__ == '__main__':
    directory = tempfile.TemporaryDirectory(prefix='noxpoll-test-')
    storage = Path(directory.name)/'polls.json'
    environment = os.environ.copy()
    environment['NOXPOLL_DATA_PATH'] = str(storage)
    server_log=tempfile.TemporaryFile()
    server=None
    try:
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{PORT}','-t','public','public/router.php'],cwd=BASE,env=environment,stdout=server_log,stderr=server_log)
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
        assert 'RewriteRule ^p(/.*)?$ index.php [L]' in apache_rules
        host=client(); page,_=get(host)
        assert_contains(page,'Umfrage erstellen')
        missing_de,_=get(client(),'/p/missing-poll?lang=de')
        assert_contains(missing_de,'Die Umfrage wurde nicht gefunden.')
        assert_contains(missing_de,'Neue Umfrage erstellen')
        assert 'Warning:' not in missing_de and 'Notice:' not in missing_de
        assert 'Undefined array key "back"' not in missing_de
        missing_en,_=get(client(),'/p/missing-poll?lang=en')
        assert_contains(missing_en,'Poll not found.')
        assert_contains(missing_en,'Create a new poll')
        assert 'Warning:' not in missing_en and 'Notice:' not in missing_en
        assert 'Undefined array key "back"' not in missing_en
        bare_poll_page,_=get(client(),'/p?lang=en')
        assert_contains(bare_poll_page,'Poll not found.')
        assert_contains(bare_poll_page,'Create a new poll')
        assert 'Warning:' not in bare_poll_page and 'Notice:' not in bare_poll_page
        for invalid_path in ['/p/','/p/short','/p/invalid%20id']:
            invalid_page,_=get(client(),invalid_path)
            assert_contains(invalid_page,'Die Umfrage wurde nicht gefunden.')
            assert 'Warning:' not in invalid_page and 'Notice:' not in invalid_page
        # Invalid calendar dates must fail without redirecting to a new poll.
        page, url = post(host, '/', {'csrf':csrf(page),'action':'create','title':'Invalid leap day','dates':'["2030-02-29"]'})
        assert_contains(page, 'Invalid calendar date.')
        assert urllib.parse.urlsplit(url).path == '/'
        page, url = post(host, '/', {'csrf':csrf(page),'action':'create','title':'Past day','dates':'["2020-01-01"]'})
        assert_contains(page, 'Dates must be in the future.')
        assert urllib.parse.urlsplit(url).path == '/'
        page, url = post(host, '/', {'csrf':csrf(page),'action':'create','title':'Empty dates','dates':'[]'})
        assert_contains(page, 'Please choose 1–24 dates.')
        assert urllib.parse.urlsplit(url).path == '/'
        page,url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Test meeting','description':'Bring snacks','dates':'["2030-06-05","2030-06-07"]'})
        assert_contains(page,'Test meeting')
        assert_contains(page,'Privater Verwaltungslink')
        query=urllib.parse.parse_qs(urllib.parse.urlsplit(url).query)
        pid=urllib.parse.urlsplit(url).path.split('/')[-1]; token=query['manage'][0]
        assert re.fullmatch(r'[A-Za-z0-9_-]{8}',pid)
        assert urllib.parse.urlsplit(url).path==poll_path(pid)
        assert query['created']==['1'] and len(token)==48 and re.fullmatch(r'[a-f0-9]{48}',token)
        share_section=re.search(r'<section class="surface host-links">(.*?)</section>',page,re.DOTALL)
        assert share_section
        share_fields=re.findall(r'<input readonly value="([^"]+)"',share_section.group(1))
        share_urls=[html.unescape(field) for field in share_fields]
        assert len(share_urls)==2
        participant_share=urllib.parse.urlsplit(share_urls[0])
        management_share=urllib.parse.urlsplit(share_urls[1])
        assert participant_share.path==poll_path(pid) and not participant_share.query
        assert token not in share_urls[0]
        assert management_share.path==poll_path(pid)
        assert urllib.parse.parse_qs(management_share.query)=={'manage':[token]}
        assert f'href="{poll_url(pid)}"' in page
        assert f'href="{poll_path(pid)}?manage={token}&amp;created=1&amp;lang=en"' in page
        guest1=client(); page,_=get(guest1,poll_path(pid))
        assert_contains(page,'Test meeting')
        assert token not in page
        votes={'vote[2030-06-05]':'yes','vote[2030-06-07]':'no'}
        page,saved_url=post(guest1,poll_path(pid),{'csrf':csrf(page),'action':'vote','name':'Julia',**votes})
        assert urllib.parse.urlsplit(saved_url).path==poll_path(pid)
        assert urllib.parse.parse_qs(urllib.parse.urlsplit(saved_url).query)['saved']==['1']
        assert_contains(page,'Deine Antworten wurden gespeichert.')
        assert f'href="{poll_path(pid)}?saved=1&amp;lang=en"' in page
        assert_contains(page, '<p class="visibility-notice">')
        assert_contains(page, 'Dein Name und deine Antworten sind für alle sichtbar')
        assert page.index('visibility-notice') < page.index('<form method="post">', page.index('visibility-notice'))
        assert_contains(page, '<th scope="col">Teilnehmende</th>')
        first_date_header = '<th scope="col">Mi, 5. Jun 2030</th>'
        second_date_header = '<th scope="col">Fr, 7. Jun 2030</th>'
        assert page.index(first_date_header) < page.index(second_date_header)
        assert_matrix_row(page, 'Julia', ['Ja', 'Nein'])
        assert_contains(page, '<span>Ja: 1</span> <span>Wenn nötig: 0</span> <span>Nein: 0</span>')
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
        assert_contains(page, '<span>Ja: 1</span> <span>Wenn nötig: 1</span> <span>Nein: 0</span>')
        assert_contains(page, '<span>Ja: 1</span> <span>Wenn nötig: 0</span> <span>Nein: 1</span>')
        page,_=get(host,poll_url(pid,manage=token))
        assert_matrix_row(page, 'Julia', ['Ja', 'Nein'])
        assert_matrix_row(page, unsafe_name, ['Wenn nötig', 'Ja'])
        page,_=get(guest2,poll_url(pid,lang='en'))
        assert f'href="{poll_path(pid)}?lang=de"' in page
        assert f'href="{poll_path(pid)}?lang=en"' in page
        assert_contains(page, 'If needed')
        assert 'Maybe' not in page
        assert_contains(page, 'Your name and answers will be visible to anyone with the participant link')
        assert_matrix_row(page, 'Julia', ['Yes', 'No'])
        page,_=get(guest1,poll_path(pid))
        assert_contains(page,'value="Julia"')
        page,_=post(guest1,poll_path(pid),{'csrf':csrf(page),'action':'vote','name':'Julia','vote[2030-06-05]':'no','vote[2030-06-07]':'yes'})
        assert_contains(page,'2 Personen')
        assert_matrix_row(page, 'Julia', ['Nein', 'Ja'])
        assert_matrix_row(page, unsafe_name, ['Wenn nötig', 'Ja'])
        assert_contains(page, '<span>Ja: 0</span> <span>Wenn nötig: 1</span> <span>Nein: 1</span>')
        assert_contains(page, '<span>Ja: 2</span> <span>Wenn nötig: 0</span> <span>Nein: 0</span>')
        # Invalid choices must not change saved votes.
        page,_=get(guest2,poll_path(pid))
        page,_=post(guest2,poll_path(pid),{'csrf':csrf(page),'action':'vote','name':'Max','vote[2030-06-05]':'invalid','vote[2030-06-07]':'yes'})
        assert_contains(page,'Please answer each date.')
        page,_=get(guest2,poll_path(pid))
        assert_contains(page,'2 people')
        guest2_csrf = csrf(page)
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
        assert_contains(page,'This poll is closed.')
        page,_=get(guest2,poll_url(pid,manage='0'*48))
        assert 'Host controls' not in page
        page,_=get(host,poll_url(pid,manage=token))
        page,_=post(host,poll_url(pid,manage=token),{'csrf':csrf(page),'action':'close','closed':'0'})
        assert_contains(page,'Umfrage schließen')
        conflict_page,_=get(client(),poll_url('notfound')+'?poll='+pid+'&lang=de')
        assert_contains(conflict_page,'Die Umfrage wurde nicht gefunden.')
        assert_contains(conflict_page,'Neue Umfrage erstellen')
        page,_=get(host, '/')
        page,empty_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Empty results','dates':'["2030-06-05"]'})
        empty_id=urllib.parse.urlsplit(empty_url).path.split('/')[-1]
        assert re.fullmatch(r'[A-Za-z0-9_-]{8}',empty_id)
        assert empty_id!=pid
        empty_guest=client(); empty_page,_=get(empty_guest,poll_path(empty_id))
        assert_contains(empty_page, 'Noch keine Stimmen')
        assert 'results-matrix' not in empty_page
        assert_contains(empty_page, 'Wenn nötig')
        print('PASS: date bounds, create, named matrix, separate participant visibility, escaped names, DE/EN labels, edit without duplicate, aggregate totals, invalid votes, closed results/writes, host close/reopen, empty results, invalid host token')
    finally:
        try:
            if server is not None:
                stop_server(server)
        finally:
            server_log.close()
            directory.cleanup()
