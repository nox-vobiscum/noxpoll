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

if __name__ == '__main__':
    directory = tempfile.TemporaryDirectory(prefix='easypoll-test-')
    storage = Path(directory.name)/'polls.json'
    environment = os.environ.copy()
    environment['EASYPOLL_DATA_PATH'] = str(storage)
    server=subprocess.Popen(['php','-S',f'127.0.0.1:{PORT}','-t','public','public/router.php'],cwd=BASE,env=environment,stdout=subprocess.DEVNULL,stderr=subprocess.PIPE)
    try:
        for _ in range(40):
            try: get(client()); break
            except Exception: time.sleep(.1)
        else: raise RuntimeError('Server not ready')
        host=client(); page,_=get(host)
        assert_contains(page,'Umfrage erstellen')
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
        assert_contains(page,'<strong>1</strong> Ja')
        guest2=client(); page,_=get(guest2,'/?poll='+pid)
        page,_=post(guest2,'/?poll='+pid,{'csrf':csrf(page),'action':'vote','name':'Max','vote[2030-06-05]':'maybe','vote[2030-06-07]':'yes'})
        assert_contains(page,'2 Personen')
        page,_=get(guest1,'/?poll='+pid)
        assert_contains(page,'value="Julia"')
        page,_=post(guest1,'/?poll='+pid,{'csrf':csrf(page),'action':'vote','name':'Julia','vote[2030-06-05]':'no','vote[2030-06-07]':'yes'})
        assert_contains(page,'2 Personen')
        assert_contains(page,'<strong>2</strong> Ja')
        # Invalid choices must not change saved votes.
        page,_=get(guest2,'/?poll='+pid)
        page,_=post(guest2,'/?poll='+pid,{'csrf':csrf(page),'action':'vote','name':'Max','vote[2030-06-05]':'invalid','vote[2030-06-07]':'yes'})
        assert_contains(page,'Please answer each date.')
        page,_=get(guest2,'/?poll='+pid)
        assert_contains(page,'2 Personen')
        guest2_csrf = csrf(page)
        page,_=get(host,'/?poll='+pid+'&manage='+token)
        page,_=post(host,'/?poll='+pid+'&manage='+token,{'csrf':csrf(page),'action':'close','closed':'1'})
        assert_contains(page,'Wieder öffnen')
        page,_=get(guest1,'/?poll='+pid)
        assert_contains(page,'Diese Umfrage ist geschlossen.')
        # The closed poll must also reject forged POST requests.
        page,_=post(guest2,'/?poll='+pid,{'csrf':guest2_csrf,'action':'vote','name':'Max','vote[2030-06-05]':'yes','vote[2030-06-07]':'yes'})
        assert_contains(page,'This poll is closed.')
        page,_=get(guest2,'/?poll='+pid+'&manage='+'0'*48)
        assert 'Host-Verwaltung' not in page
        page,_=get(host,'/?poll='+pid+'&manage='+token)
        page,_=post(host,'/?poll='+pid+'&manage='+token,{'csrf':csrf(page),'action':'close','closed':'0'})
        assert_contains(page,'Umfrage schließen')
        print('PASS: date bounds, create, distinct links, 2 participants, edit without duplicate, totals, invalid votes, closed writes, host close/reopen, invalid host token')
    finally:
        server.terminate()
        try: server.communicate(timeout=3)
        except subprocess.TimeoutExpired: server.kill()
        directory.cleanup()
