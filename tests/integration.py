import subprocess,time,urllib.request,urllib.parse,os,sys,signal,shutil,tempfile
P=int(os.environ.get('PORT','8123')); BASE=f'http://127.0.0.1:{P}'
DUMMY='XXXX.DUMMY.TOKEN.XXXX'
PASS_SEC='1x0000000000000000000000000000000AA'
FAIL_SEC='2x0000000000000000000000000000000AA'
ok_n=fail_n=0
def script_sources(csp):
    """Sources of the script-src directive, one list entry per source."""
    for directive in csp.split(';'):
        parts = directive.split()
        if parts and parts[0] == 'script-src':
            return parts[1:]
    return []


def allows_script_from(csp, origin):
    """True if origin is one of the script-src sources, compared exactly."""
    return any(src == origin for src in script_sources(csp))

def chk(c,name,extra=''):
    global ok_n,fail_n
    if c: ok_n+=1; print(f'  PASS  {name}')
    else: fail_n+=1; print(f'  FAIL  {name}'+(f'  -> {extra}' if extra else ''))
def serve(secret,failmode='closed',**extra):
    env=dict(os.environ,CF_SECRET=secret,FAIL_MODE=failmode,STUB_DIR=os.path.abspath('stubs')+'/')
    env.update(extra)
    p=subprocess.Popen([os.environ.get('PHP_BIN','php'),'-S',f'127.0.0.1:{P}','-t','www'],env=env,
                       stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    for _ in range(60):
        try: urllib.request.urlopen(BASE+'/login.php',timeout=2); return p
        except Exception: time.sleep(0.25)
    p.kill(); raise RuntimeError('server not up')
def req(path,data=None,timeout=20,host=None):
    body=urllib.parse.urlencode(data).encode() if data else None
    r=urllib.request.Request(BASE+path,data=body,headers={'Host':host} if host else {})
    try:
        resp=urllib.request.urlopen(r,timeout=timeout)
        t=resp.read().decode('utf8','replace')
        assert 'Fatal error' not in t and 'Warning:' not in t and 'Parse error' not in t, 'PHP-Fehler: '+t[:400]
        return resp.status,dict(resp.headers),t
    except urllib.error.HTTPError as e:
        t=e.read().decode('utf8','replace')
        assert 'Fatal error' not in t and 'Parse error' not in t, 'PHP-Fehler: '+t[:400]
        return e.code,dict(e.headers),t

print('\n== I1 GET Client-Login: Injektion + CSP ==')
srv=serve(PASS_SEC)
try:
    st,h,b=req('/login.php')
    chk(st==200,'GET liefert 200',st)
    chk(b.count('cf-turnstile')>=1,'Widget-Container injiziert')
    import re as _re
    _tags=_re.findall(r'<script[^>]+src="[^"]*api\.js', b)
    chk(len(_tags)==1,'genau ein api.js-Script-Tag',len(_tags))
    chk(b.count('class="cf-turnstile"')==1,'genau ein Widget-Container',b.count('class="cf-turnstile"'))
    li=b.find('action="login.php"'); si=b.find('action="/search.php"')
    wi=b.find('class="cf-turnstile"')
    chk(li<wi,'Widget steht im Login-Formular, nicht im Suchformular',f'login@{li} widget@{wi} search@{si}')
    chk(b.find('</form>',wi)>wi,'Widget vor dem schließenden </form>')
    csp=h.get('Content-Security-Policy','')
    chk(allows_script_from(csp, 'https://challenges.cloudflare.com'),'CSP-Header enthält Cloudflare-Origin in script-src',csp)
    chk("script-src 'self' 'unsafe-inline' https://challenges.cloudflare.com" in csp,'genau in script-src',csp)
    chk('frame-src' not in csp,'kein frame-src hinzugefügt')
    chk(csp.count('Content-Security-Policy')==0 and 'object-src' in csp,'übrige Direktiven erhalten',csp)

    print('\n== I2 POST ohne Token -> blockiert ==')
    st,h,b=req('/login.php',{'luser':'a','lpasswd':'b'})
    chk(st==403,'HTTP 403',st)
    chk('MARKER-AUTH-REACHED' not in b,'Auth-Pfad wurde NICHT erreicht')
    chk('Sicherheitsprüfung' in b,'Fehlerseite ausgeliefert')

    print('\n== I3 POST mit gültigem Token -> durchgelassen ==')
    st,h,b=req('/login.php',{'luser':'a','lpasswd':'b','cf-turnstile-response':DUMMY})
    chk(st==200,'HTTP 200',st)
    chk('MARKER-AUTH-REACHED' in b,'Auth-Pfad erreicht')

    print('\n== I4 Nicht-Login-POST (Passwort vergessen) ==')
    st,h,b=req('/login.php',{'email':'a@b.de'})
    chk(st==200 and 'MARKER-AUTH-REACHED' in b,'wird nicht fälschlich blockiert',st)

    print('\n== I5 Staff-Login (scp/login.php) ==')
    st,h,b=req('/scp/login.php')
    chk('cf-turnstile' in b,'Widget auch auf scp/login.php')
    st,h,b=req('/scp/login.php',{'username':'a','passwd':'b'})
    chk(st==403,'Staff-POST ohne Token blockiert',st)

    print('\n== I7 Skript ohne Widget: kein Buffer, kein CSP-Eingriff ==')
    st,h,b=req('/file.php')
    chk(st==200,'GET liefert 200',st)
    head=b.split('\n')[0] if b else ''
    lv=dict(p.split('=',1) for p in head.split(' ') if '=' in p)
    chk('OB-BEFORE' in lv and lv['OB-BEFORE']==lv.get('OB-AFTER'),
        'bootstrap() öffnet auf file.php keinen Output-Buffer',head)
    csp=h.get('Content-Security-Policy','')
    chk('challenges.cloudflare.com' not in csp,'CSP-Header unangetastet',csp)
    chk('MARKER-PAYLOAD' in b and 'cf-turnstile' not in b,'Body unverändert, kein Widget injiziert')

    print('\n== I8 Passwort vergessen (pwreset.php, scp/pwreset.php) ==')
    for path in ('/pwreset.php','/scp/pwreset.php'):
        st,h,b=req(path)
        chk(st==200,f'{path}: GET liefert 200',st)
        chk(b.count('class="cf-turnstile"')==1,f'{path}: genau ein Widget',b.count('class="cf-turnstile"'))
        wi=b.find('class="cf-turnstile"'); fi=b.find('action="pwreset.php"')
        chk(fi!=-1 and fi<wi<b.find('</form>',fi)+1,f'{path}: Widget steht im Reset-Formular',f'form@{fi} widget@{wi}')
        chk('data-action="password-reset"' in b,f'{path}: eigene Widget-Action')
        chk(allows_script_from(h.get('Content-Security-Policy',''),'https://challenges.cloudflare.com'),
            f'{path}: CSP erlaubt Cloudflare')
        st,h,b=req(path,{'do':'sendmail','userid':'victim@example.com'})
        chk(st==403,f'{path}: POST ohne Token blockiert (kein Reset-Mail-Versand)',st)
        chk('MARKER-RESET-REACHED' not in b,f'{path}: Reset-Logik NICHT erreicht')
        st,h,b=req(path,{'do':'sendmail','userid':''})
        chk(st==403,f'{path}: auch mit leerem userid blockiert',st)
        st,h,b=req(path,{'do':'sendmail','userid':'victim@example.com','cf-turnstile-response':DUMMY})
        chk(st==200 and 'MARKER-RESET-REACHED' in b,f'{path}: mit gültigem Token durchgelassen',st)
finally:
    srv.terminate(); srv.wait()

print('\n== I6 Ungültiges Token (always-fail Secret) ==')
srv=serve(FAIL_SEC)
try:
    st,h,b=req('/login.php',{'luser':'a','lpasswd':'b','cf-turnstile-response':DUMMY})
    chk(st==403,'HTTP 403',st)
    chk('MARKER-AUTH-REACHED' not in b,'Auth-Pfad nicht erreicht')
    for code in ['invalid-input-response','timeout-or-duplicate','bad-request','curl']:
        chk(code not in b,f'kein Leak von "{code}" an den Client')
    chk('/sessions/' not in b and '.php' not in b.replace('login.php',''),'kein Pfad-Leak in der Fehlerseite')
finally:
    srv.terminate(); srv.wait()

print('\n== I9 Token of another form or domain (audit T2, local siteverify) ==')
# Same plugin, only the endpoint constant points at tests/fake/siteverify.php.
tmp=tempfile.mkdtemp(prefix='turnstile-')
fake=subprocess.Popen([os.environ.get('PHP_BIN','php'),'-S',f'127.0.0.1:{P+1}','fake/siteverify.php'],
                      stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
try:
    root=os.environ.get('PLUGIN_DIR') or os.path.abspath('..')
    for name in ('class.TurnstilePlugin.php','config.php','plugin.php'): shutil.copy(os.path.join(root,name),tmp)
    shutil.copytree(os.path.join(root,'src'),os.path.join(tmp,'src'))
    vf=os.path.join(tmp,'src','TurnstileVerifier.php')
    with open(vf,encoding='utf8') as fh: code=fh.read()
    live="'https://challenges.cloudflare.com/turnstile/v0/siteverify'"
    assert code.count(live)==1
    with open(vf,'w',encoding='utf8') as fh: fh.write(code.replace(live,f"'http://127.0.0.1:{P+1}/'"))
    OWN='support.example.com'
    forms=[('/login.php',{'luser':'a','lpasswd':'b'},'client-login','MARKER-AUTH-REACHED'),
           ('/scp/login.php',{'username':'a','passwd':'b'},'staff-login','MARKER-AUTH-REACHED'),
           ('/pwreset.php',{'do':'sendmail','userid':'a'},'password-reset','MARKER-RESET-REACHED'),
           ('/open.php',{},'ticket','MARKER-TICKET-CREATED')]
    for configured in ('',OWN):
        srv=serve('live-like-secret',CF_HOSTNAME=configured,PLUGIN_DIR=tmp)
        label='hostname set' if configured else 'hostname empty'
        try:
            for path,data,action,marker in forms:
                st,h,b=req(path)
                chk(f'data-action="{action}"' in b,f'{label}, {path}: renders action {action}')
                def reached(token,host=OWN):
                    return marker in req(path,dict(data,**{'cf-turnstile-response':token}),host=host)[2]
                chk(reached(f'{OWN}|{action}'),f'{label}, {path}: own token accepted')
                chk(not reached(f'{OWN}|other-form'),f'{label}, {path}: token of another form rejected')
                chk(not reached(f'{OWN}|'),f'{label}, {path}: token without action rejected')
                chk(not reached(f'shop.example.net|{action}'),f'{label}, {path}: token of another domain rejected')
                alias=reached(f'help.example.org|{action}',host='help.example.org')
                chk(alias==(not configured),f'{label}, {path}: alias domain '+('rejected' if configured else 'accepted'))
            st,h,b=req('/ajax.php/form/help-topic/1')
            chk('data-action="ticket"' in b,f'{label}: ticket form loaded through ajax.php renders the ticket action',b[:200])
        finally:
            srv.terminate(); srv.wait()
finally:
    fake.terminate(); fake.wait()
    shutil.rmtree(tmp,ignore_errors=True)

print(f'\n{"-"*52}\nIntegration  PASS: {ok_n}  FAIL: {fail_n}')
sys.exit(1 if fail_n else 0)
