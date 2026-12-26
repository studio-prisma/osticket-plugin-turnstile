<?php
$PLUGIN = getenv('PLUGIN_DIR') ?: dirname(__DIR__);
define('INCLUDE_DIR', __DIR__ . '/stubs/');
define('OSTICKET_VERSION', '1.18.4');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/open.php';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

$PASS=0; $FAIL=0; $GROUP='';
function grp($n){ global $GROUP; $GROUP=$n; echo "\n== $n ==\n"; }
function ok($cond,$name,$extra=''){ global $PASS,$FAIL;
  if($cond){ $PASS++; echo "  PASS  $name\n"; }
  else { $FAIL++; echo "  FAIL  $name" . ($extra!==''?"  -> $extra":"") . "\n"; } }
function eq($a,$b,$name){ ok($a===$b,$name, "erwartet=".var_export($b,true)." bekommen=".var_export($a,true)); }

// ---------- T1: Laden ohne Fatal ----------
grp('T1 Laden / Signatur-Kompatibilität (PHP '.PHP_VERSION.')');
require_once $PLUGIN . '/class.TurnstilePlugin.php';
ok(class_exists('TurnstilePlugin'),'TurnstilePlugin geladen');
ok(class_exists('TurnstileConfig'),'TurnstileConfig geladen');
ok(class_exists('TurnstileFormField'),'TurnstileFormField geladen');
ok(class_exists('TurnstileFieldWidget'),'TurnstileFieldWidget geladen');
ok(class_exists('TurnstileVerifier'),'TurnstileVerifier geladen');
ok(class_exists('TurnstileLoginGate'),'TurnstileLoginGate geladen');
$manifest = include $PLUGIN . '/plugin.php';
eq($manifest['plugin'],'class.TurnstilePlugin.php:TurnstilePlugin','Manifest zeigt auf existierende Klasse');
$f = new TurnstileFormField(); $w = new TurnstileFieldWidget($f);
ok($f instanceof FormField && $w instanceof Widget,'Instanziierung Field+Widget ohne Fatal');
$r = new ReflectionMethod('TurnstileFieldWidget','render');
eq($r->getNumberOfParameters(),2,'Widget::render nimmt 2 Parameter (wie TextboxWidget)');

// ---------- T2: Config ----------
grp('T2 Config');
$cfg = new TurnstileConfig();
$opts = $cfg->getOptions();
foreach (['cf_site_key','cf_secret_key','cf_hostname','protect_ticket','protect_client_register',
          'protect_client_login','protect_staff_login','protect_pwreset','fail_mode','timeout','theme','size','log_failures'] as $k)
  ok(isset($opts[$k]), "Option vorhanden: $k");
$e=[]; $c=['cf_site_key'=>'','cf_secret_key'=>'x','protect_ticket'=>1];
eq($cfg->pre_save($c,$e),false,'pre_save lehnt leeren Site Key ab');
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'b','cf_hostname'=>'evil.com/../x','protect_ticket'=>1];
eq($cfg->pre_save($c,$e),false,'pre_save lehnt ungültigen Hostname ab');
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'b','cf_hostname'=>'Service.EXAMPLE.COM','protect_ticket'=>1];
ok($cfg->pre_save($c,$e)===true && $c['cf_hostname']==='service.example.com','pre_save normalisiert Hostname auf lowercase');
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'b','cf_hostname'=>'support.example.com','protect_staff_login'=>1,'fail_mode'=>'closed'];
$r=$cfg->pre_save($c,$e);
// osTicket bricht das Speichern bei count($errors)!==0 ab (class.plugin.php store()).
// Eine Warnung in $errors würde die Config also unspeicherbar machen.
ok($r===true && $e===[],'pre_save gibt Warnungen NICHT über $errors aus (Config bleibt speicherbar)',var_export($e,true));
ok(count(TurnstileConfig::$lastWarnings)>=1,'pre_save warnt bei Staff-Login + fail closed');
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'b','protect_ticket'=>1];
ok($cfg->pre_save($c,$e)===false && strpos($e['err']??'','Hostname')!==false,
   'T2: pre_save rejects an active area without hostname',var_export($e,true));
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'b','cf_hostname'=>''];
ok($cfg->pre_save($c,$e)===true && $e===[],'no active area: savable without hostname');
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'1x0000000000000000000000000000000AA','protect_ticket'=>1];
ok($cfg->pre_save($c,$e)===true && $e===[] && strpos(implode(TurnstileConfig::$lastWarnings),'Testschlüssel')!==false,
   'test keys: savable without hostname, but with a warning',var_export($e,true));
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'b','cf_hostname'=>' Support.example.com, help.example.org ','protect_ticket'=>1];
ok($cfg->pre_save($c,$e)===true && $c['cf_hostname']==='support.example.com,help.example.org','several hostnames, normalised',$c['cf_hostname']);
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'b','cf_hostname'=>'support.example.com,https://x.example.com','protect_ticket'=>1];
eq($cfg->pre_save($c,$e),false,'one invalid entry in the list is rejected');
$_SERVER['HTTP_HOST']='support.example.com:8443';
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'b','cf_hostname'=>'suport.example.com','protect_ticket'=>1];
ok($cfg->pre_save($c,$e)===true && count(TurnstileConfig::$lastWarnings)===1 && strpos(TurnstileConfig::$lastWarnings[0],'support.example.com')!==false,
   'typo in the hostname: warning names the current address',var_export(TurnstileConfig::$lastWarnings,true));
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'b','protect_ticket'=>1]; $cfg->pre_save($c,$e);
ok(strpos($e['err'],'support.example.com')!==false && strpos($e['err'],'8443')===false,'error suggests the current host without port',$e['err']);
unset($_SERVER['HTTP_HOST']);
$e=[]; $c=['cf_site_key'=>'a','cf_secret_key'=>'b','cf_hostname'=>'support.example.com','protect_ticket'=>1];
ok($cfg->pre_save($c,$e)===true && TurnstileConfig::$lastWarnings===[],'mit Hostname + Schutz: keine Warnung',var_export(TurnstileConfig::$lastWarnings,true));

// ---------- T3: Settings ----------
grp('T3 Settings');
TurnstileSettings::load([
  'cf_site_key'=>'1x00000000000000000000AA','cf_secret_key'=>'sec','cf_hostname'=>'',
  'fail_mode'=>'closed','timeout'=>5,'theme'=>'dark','size'=>'compact','log_failures'=>false,
  'protect_ticket'=>1,'protect_client_register'=>0,'protect_client_login'=>1,'protect_staff_login'=>0,
]);
ok(TurnstileSettings::isLoaded(),'isLoaded');
eq(TurnstileSettings::protects('ticket'),true,'protects(ticket)');
eq(TurnstileSettings::protects('register'),false,'protects(register) aus');
eq(TurnstileSettings::protects('staff'),false,'protects(staff) aus');
eq(TurnstileSettings::protects('unsinn'),false,'unbekannter Bereich = false');
// T1: protect_pwreset fehlt (Installation von vor 1.2.0) -> Schutz an.
eq(TurnstileSettings::protects('pwreset'),true,'protects(pwreset) ohne gespeicherten Wert = an (Update schliesst T1)');
TurnstileSettings::load(['cf_secret_key'=>'sec','protect_pwreset'=>null]);
eq(TurnstileSettings::protects('pwreset'),true,'protect_pwreset=null = an');
TurnstileSettings::load(['cf_secret_key'=>'sec','protect_pwreset'=>0]);
eq(TurnstileSettings::protects('pwreset'),false,'protect_pwreset=0 (bewusst abgeschaltet) bleibt aus');
TurnstileSettings::load(['cf_secret_key'=>'sec','protect_pwreset'=>false]);
eq(TurnstileSettings::protects('pwreset'),false,'protect_pwreset=false bleibt aus');
TurnstileSettings::load(['cf_secret_key'=>'sec','protect_pwreset'=>'1']);
eq(TurnstileSettings::protects('pwreset'),true,'protect_pwreset=1 an');
TurnstileSettings::load([
  'cf_site_key'=>'1x00000000000000000000AA','cf_secret_key'=>'sec','cf_hostname'=>'',
  'fail_mode'=>'closed','timeout'=>5,'theme'=>'dark','size'=>'compact','log_failures'=>false,
  'protect_ticket'=>1,'protect_client_register'=>0,'protect_client_login'=>1,'protect_staff_login'=>0,
]);
$vo = TurnstileSettings::verifierOptions('ticket');
eq($vo['fail_mode'],'closed','verifierOptions fail_mode');
$_SERVER['SCRIPT_NAME']='/account.php'; eq(TurnstileSettings::currentArea(),'register','currentArea account.php');
$_SERVER['SCRIPT_NAME']='/open.php';    eq(TurnstileSettings::currentArea(),'ticket','currentArea open.php');

// Erzwingungs-Allowlist. Alles ausserhalb kann kein Token mitliefern; dort darf
// validateEntry() nicht anschlagen. api/cron.php ist der wichtige Fall: laeuft
// dort ein Fehler auf, scheitert jeder Ticket-Import aus dem Postfach.
$areaCases = [
  ['/open.php',            'ticket',   'Gast-Ticketformular'],
  ['/account.php',         'register', 'Client-Registrierung'],
  ['/support/open.php',    'ticket',   'Unterverzeichnis-Installation'],
  ['\\account.php',        'register', 'Backslash-Pfad wird normalisiert'],
  ['/api/cron.php',        '',         'Mail-Abruf per Cron'],
  ['/api/http.php',        '',         'JSON-API'],
  ['/ajax.php',            '',         'AJAX-Endpoint'],
  ['/scp/tickets.php',     '',         'Agent legt Ticket an'],
  ['/login.php',           '',         'Client-Login (deckt der LoginGate ab)'],
  ['/scp/login.php',       '',         'Staff-Login (deckt der LoginGate ab)'],
  ['/pwreset.php',         '',         'Passwort vergessen (deckt der LoginGate ab)'],
  ['/tickets.php',         '',         'Client-Ticketansicht'],
  ['/',                    '',         'Verzeichnis ohne Skript'],
  ['',                     '',         'leerer SCRIPT_NAME (CLI ohne Kontext)'],
];
foreach ($areaCases as $c) {
  eq(TurnstileSettings::areaForScript($c[0]), $c[1], "areaForScript('{$c[0]}') = '{$c[1]}' — {$c[2]}");
}
$ra = new ReflectionMethod('TurnstileSettings','areaForScript');
ok($ra->isStatic() && $ra->isPublic(),'areaForScript() ist public static (ohne Webserver testbar)');
$_SERVER['SCRIPT_NAME']='/open.php';

// ---------- T4: Markup / XSS ----------
grp('T4 Markup');
TurnstileMarkup::reset();
$html = TurnstileMarkup::render(['sitekey'=>'ab"><script>alert(1)</script>','theme'=>'dark','size'=>'compact','action'=>'ticket']);
ok(strpos($html,'<script>alert(1)')===false,'Sitekey-XSS wird escaped');
ok(strpos($html,'&quot;&gt;&lt;script&gt;')!==false,'Escaping tatsächlich angewendet');
ok(substr_count($html,'challenges.cloudflare.com/turnstile/v0/api.js')===1,'api.js genau einmal');
ok(strpos($html,'render=explicit')!==false,'expliziter Render-Modus');
$html2 = TurnstileMarkup::render(['sitekey'=>'k']);
eq($html2,'','zweiter render() liefert nichts: ein Widget pro Request');
ok(strpos(TurnstileMarkup::bootstrap(),'ostTurnstileRender()')!==false,'bootstrap() allein triggert nur Re-Render');
ok(strpos(TurnstileMarkup::bootstrap(),'api.js')===false,'bootstrap() lädt api.js nicht erneut');
ok(strpos($html,'setInterval')!==false,'Poller-Sicherheitsnetz im Bootstrap-JS');
TurnstileMarkup::reset();
$h3 = TurnstileMarkup::container(['sitekey'=>'k','theme'=>'HACK','size'=>'HACK']);
ok(strpos($h3,'data-theme="auto"')!==false && strpos($h3,'data-size="normal"')!==false,'ungültige theme/size fallen auf Default');
eq(TurnstileMarkup::container(['sitekey'=>'']),'','ohne Sitekey kein Container');

// ---------- T5: Verifier Guards (ohne Netz) ----------
grp('T5 Verifier Guards');
$base = ['secret'=>'1x0000000000000000000000000000000AA','timeout'=>5,'hostname'=>'','fail_mode'=>'closed','log'=>false,'area'=>'test'];
TurnstileVerifier::resetCache();
$t0=microtime(true); $r1=TurnstileVerifier::verify('',$base); $d1=microtime(true)-$t0;
eq($r1['reason'],'missing','leeres Token -> missing');
ok($d1<0.05,'leeres Token macht keinen Netzaufruf',sprintf('%.3fs',$d1));
$t0=microtime(true); $r2=TurnstileVerifier::verify(str_repeat('A',2049),$base); $d2=microtime(true)-$t0;
eq($r2['reason'],'too_long','2049 Zeichen -> too_long');
ok($d2<0.05,'überlanges Token macht keinen Netzaufruf',sprintf('%.3fs',$d2));
$r3=TurnstileVerifier::verify('XXXX.DUMMY.TOKEN.XXXX',array_merge($base,['secret'=>'']));
eq($r3['reason'],'misconfigured','leeres Secret -> misconfigured, kein stiller Pass');
eq($r3['ok'],false,'leeres Secret lässt nicht durch');
$r4=TurnstileVerifier::verify(['array'],$base);
eq($r4['reason'],'missing','Nicht-String-Token -> missing');
ok(strpos($r3['message'],'secret')===false && strpos($r3['message'],'Secret')===false,'Fehlermeldung nennt kein Secret');

// ---------- T6: echte siteverify-Calls ----------
grp('T6 siteverify (echte Calls, Cloudflare-Testkeys)');
$DUMMY='XXXX.DUMMY.TOKEN.XXXX';
TurnstileVerifier::resetCache();
$pass=TurnstileVerifier::verify($DUMMY, array_merge($base,['secret'=>'1x0000000000000000000000000000000AA']));
eq($pass['ok'],true,'always-pass Secret -> ok');
eq($pass['reason'],'ok','reason=ok');
TurnstileVerifier::resetCache();
$fail=TurnstileVerifier::verify($DUMMY, array_merge($base,['secret'=>'2x0000000000000000000000000000000AA']));
eq($fail['ok'],false,'always-fail Secret -> abgelehnt');
eq($fail['reason'],'rejected','reason=rejected');
TurnstileVerifier::resetCache();
$spent=TurnstileVerifier::verify($DUMMY, array_merge($base,['secret'=>'3x0000000000000000000000000000000AA']));
eq($spent['ok'],false,'"token already spent" Secret -> abgelehnt');
ok(in_array('timeout-or-duplicate',$spent['codes'],true),'Replay-Fehlercode timeout-or-duplicate',implode(',',$spent['codes']));
ok(strpos($spent['message'],'timeout-or-duplicate')===false,'Cloudflare-Fehlercode leakt NICHT an den Nutzer',$spent['message']);
ok(strpos($fail['message'],'invalid-input')===false,'kein Fehlercode-Leak (always-fail)',$fail['message']);

// Hostname-Gegenprüfung
TurnstileVerifier::resetCache();
$hostBad=TurnstileVerifier::verify($DUMMY, array_merge($base,['secret'=>'1x0000000000000000000000000000000AA','hostname'=>'nicht-meine-domain.invalid']));
eq($hostBad['ok'],false,'falscher erwarteter Hostname -> abgelehnt');

// ---------- T7: Request-Cache / Replay ----------
grp('T7 Request-Cache');
TurnstileVerifier::resetCache();
$a=TurnstileVerifier::verify($DUMMY, array_merge($base,['secret'=>'1x0000000000000000000000000000000AA']));
$b=TurnstileVerifier::verify($DUMMY, array_merge($base,['secret'=>'2x0000000000000000000000000000000AA']));
ok($a['ok']===true && $b['ok']===true,'2. Aufruf desselben Tokens kommt aus dem Cache (kein 2. HTTP-Call)');
TurnstileVerifier::resetCache();
$c1=TurnstileVerifier::verify($DUMMY, array_merge($base,['secret'=>'2x0000000000000000000000000000000AA']));
eq($c1['ok'],false,'nach resetCache greift wieder der echte Call');

// ---------- T8: LoginGate ----------
grp('T8 LoginGate');
// detectArea() bekommt den Pfad übergeben statt ihn selbst aus $_SERVER zu
// lesen. Einzige Stelle, die noch auf $_SERVER zugreift, ist scriptName().
$rm=new ReflectionMethod('TurnstileLoginGate','detectArea'); $rm->setAccessible(true);
eq($rm->invoke(null,'/scp/login.php'),'staff','detectArea scp/login.php');
eq($rm->invoke(null,'/login.php'),'login','detectArea login.php');
eq($rm->invoke(null,'/open.php'),'','detectArea open.php = kein Login');
eq($rm->invoke(null,'/support/scp/login.php'),'staff','detectArea im Unterverzeichnis');
eq($rm->invoke(null,''),'','detectArea ohne SCRIPT_NAME');
// Regression: secure.inc.php bindet login.php per require ein, SCRIPT_NAME
// bleibt das aufrufende Skript. Ein Login-POST an tickets.php lief am Gate vorbei.
$lp=['luser'=>'a','lpasswd'=>'b'];
eq($rm->invoke(null,'/tickets.php'),'login','detectArea tickets.php (Login inline)');
eq($rm->invoke(null,'/profile.php'),'login','detectArea profile.php (Login inline)');
eq($rm->invoke(null,'/tickets.php',$lp),'login','Login-POST an tickets.php wird geprüft');
eq($rm->invoke(null,'/view.php',$lp),'login','Login-POST an beliebiges Client-Skript wird geprüft');
eq($rm->invoke(null,'/support/open.php',['lpasswd'=>'b']),'login','lpasswd allein reicht');
eq($rm->invoke(null,'/open.php',['email'=>'a@b.de']),'','Ticket-POST ohne Login-Felder bleibt unberührt');
eq($rm->invoke(null,'/scp/tickets.php',$lp),'','scp/ bleibt Staff-Sache');
eq($rm->invoke(null,'/api/http.php',$lp),'','api/ wird nie als Login gewertet');
eq($rm->invoke(null,'/view.php','kein-array'),'login','view.php ist Login-Bereich (Zugangslink-Formular)');
eq($rm->invoke(null,'/open.php','kein-array'),'','POST ohne Array wird ignoriert');
// Zugangslink: lemail + lticket, die Ticketnummer wirkt wie ein Passwort.
eq($rm->invoke(null,'/open.php',['lemail'=>'a@b.de','lticket'=>'123456']),'login','Zugangslink-POST an beliebiges Client-Skript wird geprüft');
eq($rm->invoke(null,'/scp/index.php',['lticket'=>'1']),'','lticket in scp/ zählt nicht');
// T1: Passwort vergessen, Client und Staff.
eq($rm->invoke(null,'/pwreset.php'),'pwreset','detectArea pwreset.php (Client)');
eq($rm->invoke(null,'/scp/pwreset.php'),'pwreset','detectArea scp/pwreset.php (Staff)');
eq($rm->invoke(null,'/support/scp/pwreset.php'),'pwreset','detectArea scp/pwreset.php im Unterverzeichnis');
eq($rm->invoke(null,'/pwreset.php',['do'=>'sendmail','userid'=>'']),'pwreset','pwreset auch mit leerem userid');
eq($rm->invoke(null,'/api/pwreset.php'),'','api/ wird nie als Reset gewertet');
eq($rm->invoke(null,'/scp/staff.php',['userid'=>'x']),'','userid in anderem scp/-Skript zählt nicht');
eq(TurnstileSettings::actionForArea('pwreset'),'password-reset','Widget-Action pwreset');
eq(TurnstileSettings::actionForArea('staff'),'staff-login','Widget-Action staff');
eq(TurnstileSettings::actionForArea('login'),'client-login','Widget-Action login');

$sn=new ReflectionMethod('TurnstileLoginGate','scriptName'); $sn->setAccessible(true);
$_SERVER['SCRIPT_NAME']='\\scp\\login.php';
eq($sn->invoke(null),'/scp/login.php','scriptName normalisiert Backslashes');
eq($rm->invoke(null,$sn->invoke(null)),'staff','detectArea auf normalisiertem Windows-Pfad');
$_SERVER['SCRIPT_NAME']='/open.php';

$lk=new ReflectionMethod('TurnstileLoginGate','looksLikeLogin'); $lk->setAccessible(true);
$_POST=[]; eq($lk->invoke(null),false,'leerer POST ist kein Login');
$_POST=['luser'=>'a','lpasswd'=>'b']; eq($lk->invoke(null),true,'Client-Login erkannt');
$_POST=['username'=>'a','passwd'=>'b']; eq($lk->invoke(null),true,'Staff-Login erkannt');
$_POST=['email'=>'a@b.de']; eq($lk->invoke(null),false,'Passwort-vergessen ist kein Login');
$_POST=['lemail'=>'a@b.de','lticket'=>'123456']; eq($lk->invoke(null),true,'Zugangslink erkannt');
$_POST=['lemail'=>'a@b.de']; eq($lk->invoke(null),false,'lemail allein ist kein Login');
$_POST=[];

$inj=new ReflectionMethod('TurnstileLoginGate','injectIntoLoginForm'); $inj->setAccessible(true);
$M='[WIDGET]';
$page='<html><body><form action="/search"><input type="text" name="q"></form>'
    . '<form method="post" action="login.php"><input type="text" name="luser">'
    . '<input type="password" name="lpasswd"><input type="submit"></form></body></html>';
$out=$inj->invoke(null,$page,$M);
eq(substr_count($out,$M),1,'Widget genau einmal injiziert');
ok(strpos($out,'<input type="submit"></form>')===false,'Widget sitzt vor </form>');
$loginForm=substr($out,strpos($out,'login.php'));
ok(strpos($loginForm,$M)!==false,'Widget landet im Login-Formular');
$searchForm=substr($out,0,strpos($out,'login.php'));
ok(strpos($searchForm,$M)===false,'Suchformular bleibt unberührt');
$noPw='<form><input type="text"></form>';
eq($inj->invoke(null,$noPw,$M),$noPw,'Seite ohne Passwortfeld bleibt unverändert');
$sq="<form><input type='password' name='p'></form>";
ok(strpos($inj->invoke(null,$sq,$M),$M)!==false,'einfache Anführungszeichen werden erkannt');
$uq='<form><input type=password name=p></form>';
ok(strpos($inj->invoke(null,$uq,$M),$M)!==false,'Attribut ohne Anführungszeichen wird erkannt');
// Client-Bereich: nur das Formular mit lpasswd, nicht das Passwort-ändern-Formular.
$prof='<form action="profile.php"><input type="password" name="cpasswd"></form>';
eq($inj->invoke(null,$prof,$M,'lpasswd'),$prof,'Passwort-ändern-Formular bekommt kein Widget');
$both=$prof.'<form action="login.php"><input type="password" name="lpasswd"></form>';
$out=$inj->invoke(null,$both,$M,'lpasswd');
eq(substr_count($out,$M),1,'mit Feldfilter genau einmal injiziert');
ok(strpos(substr($out,strpos($out,'login.php')),$M)!==false,'Widget landet im Login-Formular, nicht im Profil');
$npw='<form><input type="password" name="lpasswd2"></form>';
eq($inj->invoke(null,$npw,$M,'lpasswd'),$npw,'Feldfilter matcht den Namen exakt');
// Zugangslink-Formular (accesslink.inc.php): kein Passwortfeld, aber lticket.
$acc='<form action="login.php" method="post" id="clientLogin"><input type="text" name="lemail">'
    . '<input id="ticketno" type="text" name="lticket"><input type="submit"></form>';
$CF=['lpasswd','lticket'];
ok(strpos($inj->invoke(null,$acc,$M,$CF),$M)!==false,'Zugangslink-Formular bekommt das Widget');
ok(strpos($inj->invoke(null,$page,$M,$CF),$M)!==false,'Passwort-Login weiterhin mit Feldliste');
eq($inj->invoke(null,$prof,$M,$CF),$prof,'Profil-Formular auch mit Feldliste ohne Widget');
eq(substr_count($inj->invoke(null,$acc.$acc,$M,$CF),$M),1,'auch mit Feldliste nur einmal injiziert');
eq($inj->invoke(null,$acc,$M),$acc,'ohne Feldliste (Staff) braucht es ein Passwortfeld');

// ---------- T9: CSP ----------
grp('T9 CSP-Rewrite');
$orig = "frame-ancestors 'self'; img-src 'self' data:; script-src 'self' 'unsafe-inline'; object-src 'none'";
$new  = TurnstileLoginGate::rewriteCspValue($orig);
ok(strpos($new,"script-src 'self' 'unsafe-inline' https://challenges.cloudflare.com")!==false,'script-src erweitert');
ok(strpos($new,'frame-src')===false,'kein frame-src hinzugefügt (würde sonst einschränken)');
ok(substr_count($new,'object-src')===1 && substr_count($new,'img-src')===1,'andere Direktiven unverändert');
eq(TurnstileLoginGate::rewriteCspValue($new),$new,'idempotent: zweiter Durchlauf ändert nichts');
$noScript="frame-ancestors 'self'; object-src 'none'";
ok(strpos(TurnstileLoginGate::rewriteCspValue($noScript),"script-src 'self' 'unsafe-inline' https://challenges.cloudflare.com")!==false,'fehlende script-src wird ergänzt');
$staff="frame-ancestors 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; object-src 'none'";
ok(strpos(TurnstileLoginGate::rewriteCspValue($staff),"'unsafe-eval' https://challenges.cloudflare.com")!==false,'Staff-CSP mit unsafe-eval bleibt erhalten');

// ---------- T10: FormField-Integration ----------
grp('T10 FormField');
$_SERVER['SCRIPT_NAME']='/open.php'; $_SERVER['REQUEST_METHOD']='POST';
TurnstileSettings::load(['cf_site_key'=>'k','cf_secret_key'=>'1x0000000000000000000000000000000AA',
  'fail_mode'=>'closed','timeout'=>5,'log_failures'=>false,'protect_ticket'=>1]);
TurnstileVerifier::resetCache();
$f1=new TurnstileFormField(); $f1->validateEntry('');
ok(count($f1->errors())>0,'fehlendes Token -> Fehler am Feld');
TurnstileVerifier::resetCache();
$f2=new TurnstileFormField(); $f2->validateEntry($DUMMY);
eq(count($f2->errors()),0,'gültiges Token -> kein Fehler');
eq($f2->to_database('secret-token-wert'),'','Token wird nicht in die DB geschrieben');
eq($f2->toString('x'),'','toString leer');
$_POST=['cf-turnstile-response'=>$DUMMY];
$w2=new TurnstileFieldWidget(new TurnstileFormField());
eq($w2->getValue(),$DUMMY,'Widget liest cf-turnstile-response aus dem POST');
// Break-Glass
TurnstileSettings::load(['cf_site_key'=>'k','cf_secret_key'=>'2x0000000000000000000000000000000AA','protect_ticket'=>0]);
TurnstileVerifier::resetCache();
$f3=new TurnstileFormField(); $f3->validateEntry('kaputt');
eq(count($f3->errors()),0,'Break-Glass: Schutz aus -> keine Erzwingung');
$_POST=[];

// ---------- T10b: Regression Mail-Import ----------
// FormField::addError() schreibt per Seiteneffekt in die Fehlerliste des
// Formulars. Form::isValid() gibt !$this->_errors zurueck, also wirkt osTickets
// origin='email'-Filter NICHT — ein Fehler von hier laesst jeden Ticket-Import
// aus dem Postfach scheitern. Auf nicht-erzwingbaren Skripten darf deshalb
// kein einziger addError() fallen, auch bei aktivem Schutz und leerem Token.
grp('T10b Regression: kein Fehler ausserhalb der Widget-Skripte');
TurnstileSettings::load(['cf_site_key'=>'k','cf_secret_key'=>'2x0000000000000000000000000000000AA',
  'fail_mode'=>'closed','timeout'=>5,'log_failures'=>false,
  'protect_ticket'=>1,'protect_client_register'=>1]);
$saveScript=$_SERVER['SCRIPT_NAME']; $saveMethod=$_SERVER['REQUEST_METHOD'];
foreach (['/api/cron.php','/api/http.php','/ajax.php','/scp/tickets.php','/login.php',''] as $script) {
  $_SERVER['SCRIPT_NAME']=$script;
  $_SERVER['REQUEST_METHOD']='GET';
  TurnstileVerifier::resetCache();
  $fx=new TurnstileFormField(); $fx->validateEntry('');
  eq(count($fx->errors()),0,"kein Fehler auf '$script' trotz protect_ticket=1",implode(' | ',$fx->errors()));
}
// Gegenprobe: auf open.php muss es weiterhin greifen, sonst waere der Fix
// eine stille Abschaltung des Captchas.
$_SERVER['SCRIPT_NAME']='/open.php'; $_SERVER['REQUEST_METHOD']='POST';
TurnstileVerifier::resetCache();
$fy=new TurnstileFormField(); $fy->validateEntry('');
ok(count($fy->errors())>0,'Gegenprobe: auf open.php wird weiterhin erzwungen');
$_SERVER['SCRIPT_NAME']=$saveScript; $_SERVER['REQUEST_METHOD']=$saveMethod;

// ---------- T11: Plugin-Bootstrap ----------
grp('T11 Plugin-Bootstrap');
$pc = new TurnstileConfig();
foreach (['cf_site_key'=>'1x00000000000000000000AA','cf_secret_key'=>'1x0000000000000000000000000000000AA',
          'protect_ticket'=>1,'fail_mode'=>'closed','timeout'=>5,'theme'=>'auto','size'=>'normal'] as $k=>$v) $pc->set($k,$v);
Plugin::$testConfig = $pc;
$p = new TurnstilePlugin();
eq($p->isMultiInstance(),false,'isMultiInstance = false');
eq($p->isCompatible(),true,'isCompatible auf PHP '.PHP_VERSION.' / osTicket '.OSTICKET_VERSION);
$_SERVER['SCRIPT_NAME']='/open.php'; $_SERVER['REQUEST_METHOD']='GET';
$before=ob_get_level();
ob_start(); $p->bootstrap(); $lvl=ob_get_level();
while (ob_get_level()>$before) ob_end_clean();
// PHP_SAPI==='cli' -> attach() steigt bewusst aus (Cron-Schutz), also KEIN zusätzlicher Buffer.
// Der Web-Pfad wird von itest.py gegen einen laufenden Server geprüft.
ok($lvl===$before+1,'CLI: LoginGate registriert korrekt KEINEN Output-Buffer',"vorher=$before nachher=$lvl");
$ra=new ReflectionMethod('TurnstileLoginGate','attach');
ok($ra->isStatic() && $ra->isPublic(),'attach() ist public static');
$types = FormField::allTypes();
ok(isset($types['turnstile']) && $types['turnstile'][1]==='TurnstileFormField','Feldtyp "turnstile" registriert');
eq(TurnstileSettings::get('site_key'),'1x00000000000000000000AA','Settings aus Config übernommen');

// ---------- T12: Buffer-Allowlist ----------
// ob_start() mit Callback puffert die gesamte Ausgabe im Speicher. Auf
// Skripten ohne Widget (allen voran Attachment-Downloads) darf deshalb
// gar kein Buffer entstehen.
grp('T12 Buffer-Allowlist');
$bufCases = [
  ['/login.php',            true,  'Client-Login'],
  ['/scp/login.php',        true,  'Staff-Login'],
  ['/open.php',             true,  'Gast-Ticketformular'],
  ['/account.php',          true,  'Client-Registrierung'],
  ['/support/open.php',     true,  'Unterverzeichnis-Installation'],
  ['\\scp\\login.php',      true,  'Backslash-Pfad wird normalisiert'],
  ['/file.php',             false, 'Attachment-Download Client'],
  ['/scp/file.php',         false, 'Attachment-Download Staff'],
  ['/ajax.php',             false, 'AJAX-Endpoint'],
  ['/scp/index.php',        false, 'Staff-Dashboard'],
  ['/tickets.php',          true,  'Client-Ticketansicht (Login inline)'],
  ['/profile.php',          true,  'Client-Profil (Login inline)'],
  ['/scp/tickets.php',      false, 'Staff-Ticketansicht: in scp/ nur login.php'],
  ['/scp/profile.php',      false, 'Staff-Profil'],
  ['/view.php',             true,  'Zugangslink-Formular'],
  ['/pwreset.php',          true,  'Passwort vergessen Client'],
  ['/scp/pwreset.php',      true,  'Passwort vergessen Staff'],
  ['/',                     false, 'Verzeichnis ohne Skript'],
  ['',                      false, 'leerer SCRIPT_NAME'],
];
foreach ($bufCases as $c) {
  eq(TurnstileLoginGate::needsBuffer($c[0]), $c[1], "needsBuffer('{$c[0]}') = ".var_export($c[1],true)." — {$c[2]}");
}
$rb = new ReflectionMethod('TurnstileLoginGate','needsBuffer');
ok($rb->isStatic() && $rb->isPublic(),'needsBuffer() ist public static (ohne Webserver testbar)');
// Kein Widget-Skript -> attach() darf keinen Buffer aufmachen. Der CLI-Guard
// greift hier vorher, deshalb wird nur die Entscheidung selbst geprüft.
ok(!TurnstileLoginGate::needsBuffer('/file.php'),'Attachment-Download bekommt keinen Output-Buffer');

// ---------- T13: Kill-Switch meldet den Feldtyp NICHT ab ----------
// Ein bootstrap(), das vor addFieldTypes() aussteigt, macht den Typ 'turnstile'
// unaufloesbar. Sobald eine Formularzeile dieses Typs in ost_form_field liegt,
// stirbt danach jede Formular-Instanziierung in FormField::getImpl() — der
// dokumentierte Notausgang wuerde die ganze Instanz lahmlegen.
grp('T13 Kill-Switch (DISABLED-Datei)');
$disabledFile = $PLUGIN . '/DISABLED';
ok(!file_exists($disabledFile),'Vorbedingung: keine DISABLED-Datei im Repo');
try {
    file_put_contents($disabledFile, '');
    $_SERVER['SCRIPT_NAME']='/open.php'; $_SERVER['REQUEST_METHOD']='POST';
    $pk = new TurnstilePlugin();
    $before=ob_get_level();
    ob_start(); $pk->bootstrap();
    while (ob_get_level()>$before) ob_end_clean();

    $types = FormField::allTypes();
    ok(isset($types['turnstile']) && $types['turnstile'][1]==='TurnstileFormField',
       'Feldtyp bleibt trotz DISABLED registriert (sonst Fatal in getImpl)');
    ok(TurnstileSettings::isKilled(),'isKilled() nach DISABLED-Datei');

    TurnstileVerifier::resetCache();
    $fk=new TurnstileFormField(); $fk->validateEntry('');
    eq(count($fk->errors()),0,'DISABLED: keine Erzwingung trotz protect_ticket=1',implode(' | ',$fk->errors()));

    ob_start(); (new TurnstileFieldWidget(new TurnstileFormField()))->render(); $out=ob_get_clean();
    eq($out,'','DISABLED: Widget rendert nichts');
} finally {
    if (file_exists($disabledFile)) { unlink($disabledFile); }
}
ok(!file_exists($disabledFile),'DISABLED-Datei nach dem Test wieder entfernt');
// Ohne die Datei ist der Kill-Switch zurueckgenommen.
$before=ob_get_level();
ob_start(); (new TurnstilePlugin())->bootstrap();
while (ob_get_level()>$before) ob_end_clean();
ok(!TurnstileSettings::isKilled(),'ohne DISABLED-Datei ist der Kill-Switch wieder aus');

// ---------- T14: action and hostname of the siteverify response ----------
grp('T14 Origin of the token (audit T2)');
$org=function($hostname,$action,array $o=[]) {
  $b=['success'=>true,'hostname'=>$hostname]; if ($action!==null) $b['action']=$action;
  return TurnstileVerifier::checkOrigin($b,$o+['secret'=>'live','action'=>'client-login','hostname'=>'support.example.com']);
};
eq($org('support.example.com','client-login')['ok'],true,'right hostname and action');
eq($org('support.example.com','ticket')['reason'],'action_mismatch','token of the ticket form is not valid for the login');
eq($org('support.example.com',null)['reason'],'action_mismatch','missing action is rejected');
eq($org('support.example.com',['client-login'])['reason'],'action_mismatch','non-string action is rejected');
eq($org('shop.example.net','client-login')['reason'],'hostname_mismatch','foreign hostname');
eq($org('help.example.org','client-login',['hostname'=>'support.example.com,help.example.org'])['ok'],true,'second configured hostname');
eq($org('example.com','client-login')['reason'],'hostname_mismatch','parent domain does not match');

// No hostname configured: installations from before the field was mandatory.
$own=['hostname'=>'','helpdesk_host'=>'support.example.com','request_host'=>'support.example.com'];
eq($org('support.example.com','client-login',$own)['ok'],true,'empty hostname: own site keeps working');
eq($org('shop.example.net','client-login',$own)['reason'],'hostname_mismatch','empty hostname: foreign domain is rejected');
eq($org('help.example.org','client-login',['request_host'=>'help.example.org']+$own)['ok'],true,'empty hostname: alias domain keeps working');
eq($org('support.example.com','client-login',['request_host'=>'backend.example.net']+$own)['ok'],true,'empty hostname: proxy rewrites Host, helpdesk URL matches');
foreach (['osticket','127.0.0.1','app.internal','[::1]'] as $h) {
  $r=$org('help.example.org','client-login',['request_host'=>$h]+$own);
  ok($r['ok']===true && $r['reason']==='hostname_unverified',"empty hostname: internal Host '$h' lets through, but logs",var_export($r,true));
}
eq($org('shop.example.net','client-login',['request_host'=>'']+$own)['ok'],false,'empty hostname: missing Host header does not bypass');
eq($org('help.example.org','client-login',['hostname'=>'support.example.com','request_host'=>'osticket'])['ok'],false,'configured hostname: internal Host changes nothing');
eq($org('support.example.com','ticket',$own)['reason'],'action_mismatch','empty hostname: action is still checked');

// Cloudflare test keys return example.com and no action.
$test=['secret'=>'1x0000000000000000000000000000000AA'];
eq($org('example.com',null,$test+$own)['ok'],true,'test keys work without configured hostname');
eq($org('example.com',null,$test)['ok'],false,'test keys: a configured hostname is still enforced');

foreach (['Support.Example.com:8443'=>'support.example.com','support.example.com.'=>'support.example.com',
          '[::1]:80'=>'[::1]','a b'=>'',"x.example.com\nfoo"=>'','evil.com/x'=>'',''=>''] as $in=>$want)
  eq(TurnstileVerifier::normalizeHost($in),$want,'normalizeHost '.json_encode($in));

// Every area renders the action that is checked afterwards.
foreach (['/open.php'=>'ticket','/account.php'=>'register'] as $s=>$area)
  eq(TurnstileSettings::actionForRender($s),TurnstileSettings::actionForArea($area),"render action on $s");
foreach (['/ajax.php','/support/ajax.php','/ajax.php/form/help-topic/1',''] as $s)
  eq(TurnstileSettings::actionForRender($s),TurnstileSettings::actionForArea('ticket'),"ticket form rendered by '$s' carries the ticket action");
foreach (['ticket','register','login','staff','pwreset'] as $area) {
  $o=TurnstileSettings::verifierOptions($area);
  ok($o['action']!=='' && preg_match('/^[a-z0-9_-]{1,32}\z/',$o['action'])===1,"area $area checks an action Cloudflare accepts",$o['action']);
}

// Helpdesk URL: from $cfg, or from the core config while $cfg does not exist yet.
eq(TurnstileSettings::helpdeskHost(),'','no osTicket config available');
require_once __DIR__ . '/stubs/class.osticketconfig.php';
eq(TurnstileSettings::helpdeskHost(),'support.example.com','helpdesk host during plugin bootstrap');
$cfg=new class { function getUrl() { return 'help.example.org/x'; } };
eq(TurnstileSettings::helpdeskHost(),'help.example.org','helpdesk host from $cfg, URL without scheme');
$cfg=null;

// ---------- Fehlercode -> Nutzermeldung ----------
grp('Fehlercode -> Nutzermeldung');
$um = new ReflectionMethod('TurnstileVerifier','userMessage');
$um->setAccessible(true);
$expired = 'Die Sicherheitsprüfung ist abgelaufen. Bitte laden Sie die Seite neu und versuchen Sie es erneut.';
$config  = 'Die Sicherheitsprüfung ist nicht korrekt konfiguriert. Bitte wenden Sie sich an den Betreiber.';
$default = 'Die Sicherheitsprüfung war nicht erfolgreich. Bitte versuchen Sie es erneut.';
eq($um->invoke(null,['timeout-or-duplicate']),$expired,'timeout-or-duplicate -> abgelaufen');
eq($um->invoke(null,['invalid-input-response']),$expired,'invalid-input-response -> abgelaufen');
eq($um->invoke(null,['missing-input-response']),'Bitte bestätigen Sie die Sicherheitsprüfung.','missing-input-response -> bestätigen');
foreach (['missing-input-secret','invalid-input-secret','bad-request'] as $c)
  eq($um->invoke(null,[$c]),$config,"$c -> Konfigurationsfehler");
eq($um->invoke(null,['internal-error','bad-request']),$config,'erster bekannter Code gewinnt');
eq($um->invoke(null,[]),$default,'keine Codes -> Standardmeldung');
eq($um->invoke(null,['unbekannt',42,null]),$default,'unbekannte/fremde Werte -> Standardmeldung');

echo "\n".str_repeat('-',52)."\n";
printf("PHP %s   PASS: %d   FAIL: %d\n", PHP_VERSION, $PASS, $FAIL);
exit($FAIL>0?1:0);
