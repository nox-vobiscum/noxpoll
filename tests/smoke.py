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
import urllib.parse
import urllib.request
from pathlib import Path

BASE = Path(__file__).resolve().parents[1]
with socket.socket() as sock:
    sock.bind(('127.0.0.1', 0))
    PORT = sock.getsockname()[1]
URL = f'http://127.0.0.1:{PORT}'

def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def get(c, path='/'):
    with c.open(URL+path) as r: return r.read().decode(),r.geturl()

def post(c, path, payload):
    request = urllib.request.Request(URL+path, data=urllib.parse.urlencode(payload).encode(), method='POST')
    with c.open(request) as r: return r.read().decode(),r.geturl()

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
    server=subprocess.Popen(['php','-S',f'127.0.0.1:{PORT}','-t','public','public/router.php'],cwd=BASE,env=environment,stdout=subprocess.DEVNULL,stderr=subprocess.PIPE)
    try:
        for _ in range(40):
            try: get(client()); break
            except Exception: time.sleep(.1)
        else: raise RuntimeError('Server not ready')
        host=client(); page,_=get(host)
        assert_contains(page,'Umfrage erstellen')
        missing_de,_=get(client(),'/?poll=missing-poll&lang=de')
        assert_contains(missing_de,'Die Umfrage wurde nicht gefunden.')
        assert_contains(missing_de,'Neue Umfrage erstellen')
        assert 'Warning:' not in missing_de and 'Notice:' not in missing_de
        assert 'Undefined array key "back"' not in missing_de
        missing_en,_=get(client(),'/?poll=missing-poll&lang=en')
        assert_contains(missing_en,'Poll not found.')
        assert_contains(missing_en,'Create a new poll')
        assert 'Warning:' not in missing_en and 'Notice:' not in missing_en
        assert 'Undefined array key "back"' not in missing_en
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
        pid=query['poll'][0]; token=query['manage'][0]
        assert len(pid)==24 and len(token)==48
        guest1=client(); page,_=get(guest1,'/?poll='+pid)
        assert_contains(page,'Test meeting')
        votes={'vote[2030-06-05]':'yes','vote[2030-06-07]':'no'}
        page,_=post(guest1,'/?poll='+pid,{'csrf':csrf(page),'action':'vote','name':'Julia',**votes})
        assert_contains(page, '<p class="visibility-notice">')
        assert_contains(page, 'Dein Name und deine Antworten sind für alle sichtbar')
        assert page.index('visibility-notice') < page.index('<form method="post">', page.index('visibility-notice'))
        assert_contains(page, '<th scope="col">Teilnehmende</th>')
        first_date_header = '<th scope="col">Mi, 5. Jun 2030</th>'
        second_date_header = '<th scope="col">Fr, 7. Jun 2030</th>'
        assert page.index(first_date_header) < page.index(second_date_header)
        assert_matrix_row(page, 'Julia', ['Ja', 'Nein'])
        assert_contains(page, '<span>Ja: 1</span> <span>Wenn nötig: 0</span> <span>Nein: 0</span>')
        guest2=client(); page,_=get(guest2,'/?poll='+pid)
        assert_matrix_row(page, 'Julia', ['Ja', 'Nein'])
        assert token not in page
        unsafe_name = 'Max <script>alert(1)</script>'
        page,_=post(guest2,'/?poll='+pid,{'csrf':csrf(page),'action':'vote','name':unsafe_name,'vote[2030-06-05]':'maybe','vote[2030-06-07]':'yes'})
        assert_contains(page,'2 Personen')
        assert_matrix_row(page, 'Julia', ['Ja', 'Nein'])
        assert_matrix_row(page, unsafe_name, ['Wenn nötig', 'Ja'])
        assert_contains(page, 'Max &lt;script&gt;alert(1)&lt;/script&gt;')
        assert '<script>alert(1)</script>' not in page
        assert_contains(page, '<span>Ja: 1</span> <span>Wenn nötig: 1</span> <span>Nein: 0</span>')
        assert_contains(page, '<span>Ja: 1</span> <span>Wenn nötig: 0</span> <span>Nein: 1</span>')
        page,_=get(host,'/?poll='+pid+'&manage='+token)
        assert_matrix_row(page, 'Julia', ['Ja', 'Nein'])
        assert_matrix_row(page, unsafe_name, ['Wenn nötig', 'Ja'])
        page,_=get(guest2,'/?poll='+pid+'&lang=en')
        assert_contains(page, 'If needed')
        assert 'Maybe' not in page
        assert_contains(page, 'Your name and answers will be visible to anyone with the participant link')
        assert_matrix_row(page, 'Julia', ['Yes', 'No'])
        page,_=get(guest1,'/?poll='+pid)
        assert_contains(page,'value="Julia"')
        page,_=post(guest1,'/?poll='+pid,{'csrf':csrf(page),'action':'vote','name':'Julia','vote[2030-06-05]':'no','vote[2030-06-07]':'yes'})
        assert_contains(page,'2 Personen')
        assert_matrix_row(page, 'Julia', ['Nein', 'Ja'])
        assert_matrix_row(page, unsafe_name, ['Wenn nötig', 'Ja'])
        assert_contains(page, '<span>Ja: 0</span> <span>Wenn nötig: 1</span> <span>Nein: 1</span>')
        assert_contains(page, '<span>Ja: 2</span> <span>Wenn nötig: 0</span> <span>Nein: 0</span>')
        # Invalid choices must not change saved votes.
        page,_=get(guest2,'/?poll='+pid)
        page,_=post(guest2,'/?poll='+pid,{'csrf':csrf(page),'action':'vote','name':'Max','vote[2030-06-05]':'invalid','vote[2030-06-07]':'yes'})
        assert_contains(page,'Please answer each date.')
        page,_=get(guest2,'/?poll='+pid)
        assert_contains(page,'2 people')
        guest2_csrf = csrf(page)
        page,_=get(host,'/?poll='+pid+'&manage='+token)
        page,_=post(host,'/?poll='+pid+'&manage='+token,{'csrf':csrf(page),'action':'close','closed':'1'})
        assert_contains(page,'Wieder öffnen')
        page,_=get(guest1,'/?poll='+pid)
        assert_contains(page,'Diese Umfrage ist geschlossen.')
        assert_matrix_row(page, 'Julia', ['Nein', 'Ja'])
        assert_matrix_row(page, unsafe_name, ['Wenn nötig', 'Ja'])
        # The closed poll must also reject forged POST requests.
        page,_=post(guest2,'/?poll='+pid,{'csrf':guest2_csrf,'action':'vote','name':'Max','vote[2030-06-05]':'yes','vote[2030-06-07]':'yes'})
        assert_contains(page,'This poll is closed.')
        page,_=get(guest2,'/?poll='+pid+'&manage='+'0'*48)
        assert 'Host controls' not in page
        page,_=get(host,'/?poll='+pid+'&manage='+token)
        page,_=post(host,'/?poll='+pid+'&manage='+token,{'csrf':csrf(page),'action':'close','closed':'0'})
        assert_contains(page,'Umfrage schließen')
        page,_=get(host, '/')
        page,empty_url=post(host,'/',{'csrf':csrf(page),'action':'create','title':'Empty results','dates':'["2030-06-05"]'})
        empty_id=urllib.parse.parse_qs(urllib.parse.urlsplit(empty_url).query)['poll'][0]
        empty_guest=client(); empty_page,_=get(empty_guest,'/?poll='+empty_id)
        assert_contains(empty_page, 'Noch keine Stimmen')
        assert 'results-matrix' not in empty_page
        assert_contains(empty_page, 'Wenn nötig')
        print('PASS: date bounds, create, named matrix, separate participant visibility, escaped names, DE/EN labels, edit without duplicate, aggregate totals, invalid votes, closed results/writes, host close/reopen, empty results, invalid host token')
    finally:
        server.terminate()
        try: server.communicate(timeout=3)
        except subprocess.TimeoutExpired: server.kill()
        directory.cleanup()
