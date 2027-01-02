"""Rehearse the staging upload without network: simulated FTPS, real PHP server with the baseline and then the candidate.

  python3 tools/deploy/staging-template/dry_run.py tools/deploy/redesign-staging-upload.py PACKAGE_DIRECTORY .

PACKAGE_DIRECTORY comes from tools/deploy/verify-staging.sh. Apache itself and the database are not covered.
"""
import http.client,hashlib,importlib.util,os,shutil,socket,subprocess,sys,tempfile,time
from pathlib import Path
sys.dont_write_bytecode=True
script,pkg,repo=sys.argv[1:4]
spec=importlib.util.spec_from_file_location('u',script); u=importlib.util.module_from_spec(spec); spec.loader.exec_module(u)
show=lambda p:subprocess.check_output(['git','-C',repo,'show',u.BASELINE+':'+p])
root=Path(tempfile.mkdtemp()); stored=[]
for p in u.RUNTIME_FILES:
    (root/p).parent.mkdir(parents=True,exist_ok=True); (root/p).write_bytes(show(p))
(root/'var/staging/sessions').mkdir(parents=True); (root/'var/environment').write_text('staging\n'); (root/'var/staging/polls.json').write_text('[]\n')
(root/'pre.php').write_text("<?php $_SERVER['HTTPS']='on';")
u.subprocess=type('S',(),{'check_output':staticmethod(lambda a:show(a[-1].split(':',1)[1]))})
class FTP:
    def __init__(s,**k):pass
    def __enter__(s):return s
    def __exit__(s,*a):pass
    def mlsd(s,p):return [('database.conf',{'type':'file'})]   # the run itself uses the file storage
    def __getattr__(s,n):return lambda *a:None
    def retrbinary(s,c,w):w((root/c[6:]).read_bytes())
    def storbinary(s,c,f):(root/c[6:]).write_bytes(f.read());stored.append(c[6:])
u.ftplib.FTP_TLS=FTP
u.socket=type('N',(),{'AF_INET':2,'getaddrinfo':staticmethod(lambda *a,**k:[(0,0,0,0,('192.0.2.1',0))])})
u.hashlib=type('X',(),{'sha256':staticmethod(lambda b:type('H',(),{'hexdigest':lambda s:'f5942c1a536a6b4919c402a5f25c26a691afebcd93bc4fb3a321492889a29f4c'})())})
s=socket.socket(); s.bind(('127.0.0.1',0)); port=s.getsockname()[1]; s.close()
srv=subprocess.Popen(['php','-d',f'auto_prepend_file={root}/pre.php','-S',f'127.0.0.1:{port}','-t','public','public/router.php'],cwd=root,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
def get(path,limit=0,data=None):
    c=http.client.HTTPConnection('127.0.0.1',port,timeout=10)
    h={'Host':'np.rbsnet.at'}
    if data: h['Content-Type']='application/x-www-form-urlencoded'
    c.request('POST' if data else 'GET',path,body=data,headers=h); r=c.getresponse(); b=r.read()
    print('  ',r.status,path,r.headers.get('Location') or '')
    return r.status,r.headers,(b[:limit] if r.status<300 else b'')
u.get=get
try:
    time.sleep(1); os.environ.update(FTPS_HOST='np.rbsnet.at',FTPS_USER='x',FTPS_PASSWORD='x'); sys.argv=['u',pkg]
    u.main(); print('uploaded in order:',stored)
finally: srv.terminate(); srv.wait(); shutil.rmtree(root)
