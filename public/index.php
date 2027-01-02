<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/store.php';
require dirname(__DIR__).'/src/info.php';

const NOXPOLL_STAGING_HOST = 'np.rbsnet.at';
const NOXPOLL_INFO_PAGES = ['faq', 'about', 'imprint', 'privacy'];

function is_https(): bool {
    return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
}

function is_local_development(): bool {
    return PHP_SAPI === 'cli-server';
}

function staging_unavailable(): never {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit("Staging is unavailable.\n");
}

function staging_enabled(): bool {
    $marker = dirname(__DIR__).'/var/environment';
    if (is_link($marker)) staging_unavailable();
    if (!file_exists($marker)) return false;
    $value = is_file($marker) ? @file_get_contents($marker, false, null, 0, 33) : false;
    if ($value === false || strlen($value) > 32 || trim($value) !== 'staging') {
        staging_unavailable();
    }
    return true;
}

function validate_host(bool $staging): void {
    $host = $_SERVER['HTTP_HOST'] ?? '';

    if ($staging) {
        if ($host === NOXPOLL_STAGING_HOST && is_https()) return;
    } elseif (is_local_development()) {
        // Local development: accept localhost or 127.0.0.1 with optional port 1-65535
        if (preg_match('/^(localhost|127\.0\.0\.1)(?::(\d+))?$/D', $host, $matches)) {
            if (isset($matches[2])) {
                $port = (int)$matches[2];
                if ($port >= 1 && $port <= 65535) {
                    return;
                }
            } else {
                // Default port (implicit 80 for HTTP)
                return;
            }
        }
    } else {
        // Production: exact hostname match
        if ($host === 'noxpoll.at') {
            return;
        }
    }

    http_response_code(400);
    header('Content-Type: text/plain');
    exit("Bad Request: Invalid Host header.\n");
}

/** Poll pages and addresses with a host token stay out of search engines, whatever the answer is. */
function private_address(): bool {
    $path = rawurldecode(explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0]);
    return preg_match('~^(?:https?://[^/]*)?/+p(?:/|$)~i', $path) === 1 || array_key_exists('manage', $_GET);
}

$staging = staging_enabled();
// Sent before anything can end the request, so that early errors carry it too.
$robots = $staging ? 'noindex, nofollow' : (private_address() ? 'noindex' : '');
if ($robots !== '') header('X-Robots-Tag: '.$robots);
validate_host($staging);

if (!empty($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > 65536) {
    http_response_code(413);
    header('Content-Type: text/plain; charset=utf-8');
    exit(locale()==='en'
        ?"Your input is too large and was not saved. Please shorten it and try again.\n"
        :"Deine Eingaben sind zu groß und wurden nicht gespeichert. Bitte kürze sie und versuche es erneut.\n");
}

$sessionOptions = ['cookie_httponly'=>true,'cookie_samesite'=>'Lax','cookie_secure'=>is_https(),'use_strict_mode'=>true];
if ($staging) {
    $storage = dirname(__DIR__).'/var/staging';
    $sessions = $storage.'/sessions';
    if (realpath($storage) !== $storage || realpath($sessions) !== $sessions
        || !is_dir($storage) || !is_dir($sessions) || !is_writable($storage) || !is_writable($sessions)) {
        staging_unavailable();
    }

    $polls = $storage.'/polls.json';
    foreach (['', '.lock', '.retention-cleanup-date', '.ratelimit.json', '.ratelimit.json.lock', '.ratelimit.key'] as $suffix) {
        if (is_link($polls.$suffix)) staging_unavailable();
    }
    foreach (['/database.conf', '/maintenance', '/live-off'] as $name) {
        if (is_link($storage.$name)) staging_unavailable();
    }
    define('NOXPOLL_STAGING_DATA_PATH', $polls);
}
// Open poll pages ask every few seconds (NP-109). That needs neither the session, which would block other requests of
// this visitor, nor the daily cleanup.
if (isset($_GET['live']) && in_array($_SERVER['REQUEST_METHOD'], ['GET','HEAD'], true)) send_live_state();
if ($staging) {
    session_name('NOXPOLLSTAGINGSESSID');
    $sessionOptions += ['save_handler'=>'files','save_path'=>$sessions,'cookie_domain'=>'','cookie_path'=>'/'];
    if (!@session_start($sessionOptions)) staging_unavailable();
}

// Lets the owner check the site during maintenance: the key from var/maintenance, kept in a session cookie.
if (isset($_GET['maintenance']) && maintenance_key_matches($_GET['maintenance'])) {
    setcookie('noxpoll_maintenance', $_GET['maintenance'], ['path'=>'/','secure'=>is_https(),'httponly'=>true,'samesite'=>'Lax']);
    header('Location: /', true, 303);
    exit;
}
try {
    run_daily_retention_cleanup(new DateTimeImmutable('now', new DateTimeZone('UTC')));
} catch (Throwable $error) {
    error_log('NoxPoll automatic retention cleanup failed.');
}
header('Content-Type: text/html; charset=utf-8');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
if (!$staging) session_start($sessionOptions);
if (!isset($_SESSION['csrf'])) $_SESSION['csrf'] = new_token();
function h(string $str): string { return htmlspecialchars($str, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function current_url(bool $staging): string {
    if ($staging) return 'https://'.NOXPOLL_STAGING_HOST.'/';
    if (is_local_development()) {
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return 'http://'.$host.'/';
    }
    return 'https://noxpoll.at/';
}
/** 204: nothing new. 404: the poll is gone. 410: live updates are switched off. The page tells them from server errors by the JSON. */
function send_live_state(): never {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    if (live_seconds()===0) { http_response_code(410); exit('{"live":false}'); }
    $id=preg_match('~^/p/([^/]+)$~D',request_path(),$match)?rawurldecode($match[1]):'';
    try { $poll=find_poll($id); }
    catch (PollStorageUnavailableException $error) {
        poll_storage_unavailable($error);
        http_response_code(503);
        header('Retry-After: 60');
        exit('{}');
    }
    if ($poll===null) { http_response_code(404); exit('{"deleted":true}'); }
    $state=poll_state($poll,own_answer($poll,$_COOKIE['noxpoll_v_'.$id]??null));
    if ($_GET['live']===$state['version']) { http_response_code(204); exit; }
    exit(json_encode($state,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}
function move(string $to): never { header('Location: '.$to, true, 303); exit; }
function poll_path(string $id): string { return '/p/'.rawurlencode($id); }
function poll_url(string $id, array $query = []): string {
    $path = poll_path($id);
    return $query ? $path.'?'.http_build_query($query) : $path;
}
function route_query(array $overrides = []): array {
    $query = [];
    foreach (['lang','manage','created','saved'] as $key) {
        if (isset($_GET[$key]) && is_string($_GET[$key])) $query[$key] = $_GET[$key];
    }
    return array_merge($query, $overrides);
}
/** Null removes the cookie. */
function set_answer_cookie(string $pollId, ?string $proof): void {
    setcookie('noxpoll_v_'.$pollId,$proof??'',['expires'=>$proof===null?1:time()+31536000,'path'=>'/','httponly'=>true,'secure'=>is_https(),'samesite'=>'Lax']);
}
function csrf_ok(): bool { return isset($_POST['csrf']) && is_string($_POST['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf']); }
function enforce_rate_limit(string $action): void {
    $remoteAddr=is_string($_SERVER['REMOTE_ADDR']??null)?$_SERVER['REMOTE_ADDR']:'';
    try {
        $retryAfter=consume_rate_limit($action,$remoteAddr);
    } catch (Throwable $error) {
        error_log('NoxPoll rate limiter unavailable ('.get_class($error).': '.$error->getMessage().').');
        throw new RateLimitUnavailableException();
    }
    if ($retryAfter>0) throw new RateLimitExceededException($retryAfter);
}
function valid_dates(mixed $submitted, string $earliest): array {
    $dates = is_string($submitted) ? json_decode($submitted,true) : null;
    if (!is_array($dates) || !$dates) throw new PollRequestException('datesCount');
    $unique=[]; $perDay=[]; $timed=false;
    foreach ($dates as $date) {
        if (!valid_date_option($date)) throw new PollRequestException('dateInvalid');
        if (date_day($date) < $earliest) throw new PastDateException('Date in the past.');
        if (isset($unique[$date])) continue;
        $unique[$date]=true;
        $timed=$timed || date_time($date)!=='';
        $perDay[date_day($date)]=($perDay[date_day($date)]??0)+1;
    }
    if (count($perDay)>NOXPOLL_MAX_DAYS) throw new PollRequestException('datesCount');
    if ($timed && (count($unique)>NOXPOLL_MAX_DATES || max($perDay)>NOXPOLL_MAX_TIMES_PER_DAY)) throw new PollRequestException('timesCount');
    // A day has times or "no set time", never both.
    foreach ($perDay as $day=>$count) if ($count>1 && isset($unique[$day])) throw new PollRequestException('dateInvalid');
    $result=array_keys($unique); sort($result); return $result;
}
/** Online-only applies to whole days, so to every time of that day. Days that are not offered are ignored. */
function valid_online_days(mixed $submitted, array $dates): array {
    $days = is_string($submitted) ? json_decode($submitted, true) : null;
    return is_array($days) ? array_values(array_filter($dates, static fn(string $date): bool => in_array(date_day($date), $days, true))) : [];
}
function request_path(): string {
    return preg_replace('~^https?://[^/]*~i','',explode('?',$_SERVER['REQUEST_URI']??'/',2)[0])?:'/';
}
/** Language of an address below /de/ or /en/, otherwise an empty string. */
function path_language(): string { return preg_match('~^/(de|en)(?:/|$)~D',request_path(),$match)?$match[1]:''; }
/** Fixed address of the start page or an information page in one language. */
function page_url(string $page, string $language): string { return '/'.$language.'/'.($page!==''?$page.'/':''); }
// An explicit choice wins, then the address, then the stored language.
function locale(): string {
    $chosen=$_GET['lang']??null;
    if (in_array($chosen,['de','en'],true)) return $chosen;
    return path_language()?:(($chosen??$_COOKIE['noxpoll_lang']??'de')==='en'?'en':'de');
}
if (isset($_GET['i18n']) && !in_array($_GET['lang']??null,['de','en'],true)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Unsupported language.\n");
}
$language=locale();
// A language address is stored only when it changes something: poll pages opened from here then keep the language.
$storedLanguage=($_COOKIE['noxpoll_lang']??'de')==='en'?'en':'de';
if (isset($_GET['lang']) || (path_language()!=='' && $storedLanguage!==$language)) setcookie('noxpoll_lang',$language,['expires'=>time()+31536000,'path'=>'/','httponly'=>true,'secure'=>is_https(),'samesite'=>'Lax']);
$copy=[
 'de'=>['brand'=>'NoxPoll','new'=>'Neue Umfrage','pageTitle'=>'Terminumfrage erstellen: kostenlos, ohne Anmeldung · NoxPoll','lead'=>'Termine auswählen, Link teilen, gemeinsam abstimmen. Ohne Anmeldung.','create'=>'Umfrage erstellen','title'=>'Worum geht es?','titlePlaceholder'=>'Zum Beispiel: Unser nächstes Treffen','description'=>'Beschreibung (optional)','descriptionPlaceholder'=>'Wichtige Infos für die Teilnehmenden','dates'=>'Welche Tage kommen infrage?','picked'=>'Ausgewählte Termine','pickHint'=>'Wähle im Kalender einen oder mehrere Tage aus.','noDates'=>'Noch keine Termine ausgewählt','prev'=>'Vorheriger Monat','next'=>'Nächster Monat','formCreate'=>'Umfrage erstellen','participant'=>'Teilnahme-Link','manage'=>'Privater Verwaltungslink','saveLinks'=>'Bewahre den Verwaltungslink sicher auf. Wer ihn kennt, kann die Umfrage schließen.','copy'=>'Kopieren','copied'=>'Kopiert','openPoll'=>'Zur Abstimmung','back'=>'Neue Umfrage erstellen','name'=>'Dein Name','namePlaceholder'=>'Zum Beispiel: Julia','vote'=>'Deine Verfügbarkeit','yes'=>'Ja','maybe'=>'Wenn nötig','no'=>'Nein','save'=>'Stimmen speichern','update'=>'Antworten aktualisieren','saved'=>'Deine Antworten wurden gespeichert. Du kannst sie hier später ändern, solange du diesen Browser verwendest.','results'=>'Zwischenergebnis','voters'=>'Teilnehmende','participants'=>'Teilnehmende','totals'=>'Gesamt','most'=>'Meiste Zusagen','none'=>'Noch keine Stimmen','change'=>'Deine Stimmen sind auf diesem Gerät wieder aufrufbar.','closed'=>'Diese Umfrage ist geschlossen.','close'=>'Umfrage schließen','reopen'=>'Wieder öffnen','manageLabel'=>'Host-Verwaltung','share'=>'Link teilen','notFound'=>'Die Umfrage wurde nicht gefunden.','error'=>'Das hat leider nicht geklappt.','secret'=>'Privater Host-Zugang','visibilityNotice'=>'Hinweis: Dein Name und deine Antworten sind für alle sichtbar, die den Teilnahme-Link haben. Der Link kann weitergeleitet werden.','months'=>['Jänner','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'],'weekdays'=>['Mo','Di','Mi','Do','Fr','Sa','So'],'how'=>'Jede Person gibt pro Termin an: Ja, Wenn nötig oder Nein.','people'=>['Person','Personen'],'daysCount'=>['Termin','Termine']],
 'en'=>['brand'=>'NoxPoll','new'=>'New poll','pageTitle'=>'Create a date poll: free, no account needed · NoxPoll','lead'=>'Pick dates, share a link, find a time together. No account needed.','create'=>'Create poll','title'=>'What are you planning?','titlePlaceholder'=>'For example: Our next meetup','description'=>'Description (optional)','descriptionPlaceholder'=>'Anything participants should know','dates'=>'Which dates work?','picked'=>'Selected dates','pickHint'=>'Pick one or more dates in the calendar.','noDates'=>'No dates selected yet','prev'=>'Previous month','next'=>'Next month','formCreate'=>'Create poll','participant'=>'Participant link','manage'=>'Private host link','saveLinks'=>'Keep your host link safe. Anyone with it can close the poll.','copy'=>'Copy','copied'=>'Copied','openPoll'=>'Open poll','name'=>'Your name','namePlaceholder'=>'For example: Julia','vote'=>'Your availability','yes'=>'Yes','maybe'=>'If needed','no'=>'No','save'=>'Save votes','update'=>'Update responses','saved'=>'Your responses were saved. You can edit them later in this browser.','results'=>'Current results','voters'=>'Participants','participants'=>'Participants','totals'=>'Totals','most'=>'Most yes votes','none'=>'No responses yet','change'=>'You can revisit your responses on this device.','closed'=>'This poll is closed.','close'=>'Close poll','reopen'=>'Reopen poll','manageLabel'=>'Host controls','share'=>'Share link','notFound'=>'Poll not found.','back'=>'Create a new poll','error'=>'Something went wrong.','secret'=>'Private host access','visibilityNotice'=>'Notice: Your name and answers will be visible to anyone with the participant link. The link can be forwarded.','months'=>['January','February','March','April','May','June','July','August','September','October','November','December'],'weekdays'=>['Mon','Tue','Wed','Thu','Fri','Sat','Sun'],'how'=>'Each person answers Yes, If needed or No for every date.','people'=>['person','people'],'daysCount'=>['date','dates']]
];
$copy['de'] += ['delete'=>'Umfrage löschen','deleteWarning'=>'Die Umfrage und alle abgegebenen Antworten werden aus dem aktiven Speicher entfernt. Diese Aktion kann nicht rückgängig gemacht werden.','deleteType'=>'Zur Bestätigung DELETE eingeben.','deleteConfirm'=>'Endgültig löschen','deleteInvalid'=>'Gib DELETE ein, um die Löschung zu bestätigen.','deleted'=>'Die Umfrage und ihre Antworten wurden aus dem aktiven Speicher gelöscht.'];
$copy['en'] += ['delete'=>'Delete poll','deleteWarning'=>'The poll and all submitted answers will be removed from active storage. This action cannot be undone.','deleteType'=>'Type DELETE to confirm.','deleteConfirm'=>'Permanently delete','deleteInvalid'=>'Type DELETE to confirm deletion.','deleted'=>'The poll and its answers have been deleted from active storage.'];
$copy['de'] += [
 'pollLimit'=>'Die maximale Anzahl gespeicherter Umfragen ist erreicht. Es können derzeit keine neuen Umfragen erstellt werden.',
 'participantLimit'=>'Diese Umfrage hat die maximale Zahl von 100 Teilnehmenden erreicht.',
 'storageLimit'=>'Der verfügbare Speicherplatz ist ausgeschöpft. Bitte versuche es später erneut.',
 'rateLimited'=>'Zu viele Versuche in kurzer Zeit. Bitte warte etwas und versuche es dann erneut.',
 'storageUnavailable'=>'Die Umfragedaten sind derzeit nicht verfügbar. Bitte versuche es später erneut.'
];
$copy['en'] += [
 'pollLimit'=>'The maximum number of stored polls has been reached. No new polls can be created right now.',
 'participantLimit'=>'This poll has reached its limit of 100 participants.',
 'storageLimit'=>'The available storage capacity has been reached. Please try again later.',
 'rateLimited'=>'Too many attempts in a short time. Please wait a while and try again.',
 'storageUnavailable'=>'Poll data is currently unavailable. Please try again later.'
];
$copy['de'] += ['retentionNote'=>'Anonyme Umfragen laufen nach 180 Tagen ab; geschlossene Umfragen 30 Tage nach dem Schließen.','learnMore'=>'Mehr erfahren.',
 'retentionLink'=>'Informationen zur Aufbewahrungsdauer','faqTitle'=>'Häufige Fragen zur Terminumfrage · NoxPoll','aboutTitle'=>'Über NoxPoll: Terminumfrage ohne Konto und Werbung',
];
$copy['en'] += ['retentionNote'=>'Anonymous polls expire after 180 days; closed polls 30 days after closing.','learnMore'=>'Learn more.',
 'retentionLink'=>'Retention information','faqTitle'=>'Date poll: frequently asked questions · NoxPoll','aboutTitle'=>'About NoxPoll: date polls without an account or ads',
];
$copy['de'] += [
 'menuToggle'=>'Menü','menuNew'=>'Neue Umfrage','menuLanguage'=>'Sprache','menuAppearance'=>'Darstellung','menuInformation'=>'Information',
 'languageDe'=>'Deutsch','languageEn'=>'Englisch','themeLight'=>'Hell','themeDark'=>'Dunkel','themeSystem'=>'System','menuAbout'=>'Über','menuFaq'=>'FAQ',
];
$copy['en'] += [
 'menuToggle'=>'Menu','menuNew'=>'New poll','menuLanguage'=>'Language','menuAppearance'=>'Appearance','menuInformation'=>'Information',
 'languageDe'=>'German','languageEn'=>'English','themeLight'=>'Light','themeDark'=>'Dark','themeSystem'=>'System','menuAbout'=>'About','menuFaq'=>'FAQ',
];
$copy['de'] += [
 'skip'=>'Zum Inhalt springen','homeLabel'=>'NoxPoll Startseite','stagingNotice'=>'Testumgebung','remove'=>'Entfernen',
 'shortDays'=>['So','Mo','Di','Mi','Do','Fr','Sa'],'shortMonths'=>['Jän','Feb','Mär','Apr','Mai','Jun','Jul','Aug','Sep','Okt','Nov','Dez'],
 'languageStatus'=>'Sprache: %s','languageError'=>'Die Sprache konnte nicht gewechselt werden. Bitte versuche es erneut.',
];
$copy['en'] += [
 'skip'=>'Skip to content','homeLabel'=>'NoxPoll home','stagingNotice'=>'Test environment','remove'=>'Remove',
 'shortDays'=>['Sun','Mon','Tue','Wed','Thu','Fri','Sat'],'shortMonths'=>['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'],
 'languageStatus'=>'Language: %s','languageError'=>'The language could not be changed. Please try again.',
];
$copy['de']['pickHint'] = 'Ziehen wählt mehrere Tage, ein Wochentag die ganze Spalte.';
$copy['en']['pickHint'] = 'Drag to pick several days, or a weekday for the whole column.';
$copy['de'] += [
 'location'=>'Ort (optional)','locationPlaceholder'=>'Zum Beispiel: Büro Wien oder online','locationLabel'=>'Ort',
 'allowMaybe'=>'„Wenn nötig“ als Antwort erlauben','allowOnline'=>'Teilnehmende dürfen „nur online“ antworten',
 'preferOnsite'=>'Vor Ort bevorzugen','preferInfo'=>'Was bewirkt „Vor Ort bevorzugen“?',
 'preferHelp'=>'Beim Vergleich der Termine zählen zwei „nur online“ so viel wie eine Absage. Ohne diese Option zählt „nur online“ als Zusage, und vor Ort entscheidet nur bei Gleichstand. Ein reiner Online-Tag liegt erst vorne, wenn vor Ort mehr Leute fehlen würden.',
 'netHint'=>'○ macht aus einem gewählten Tag einen reinen Online-Tag.','netDay'=>'Termin findet nur online statt',
 'allSet'=>'Alles bereit','stillOpen'=>'Noch offen: %s','missingTitle'=>'ein Titel','missingDate'=>'mindestens ein Tag',
 'costDates'=>'%s · jede Person gibt %s','netCount'=>'davon %s nur online','answersCount'=>['Antwort','Antworten'],
 'leading'=>'Bisher vorne','tiedMore'=>'+%s gleichauf','closedShort'=>'Umfrage geschlossen','previewNote'=>'Vorschau mit deiner Auswahl, noch nicht gespeichert',
 'responses'=>['Antwort','Antworten'],'noneFits'=>'Kein Termin passt allen.','canAll'=>'Alle %s können','canSome'=>'%s von %s können',
 'ofOnline'=>', %s davon nur online.','confirmed'=>'%s von %s zugesagt','openShort'=>'%s offen','netResult'=>', der Termin ist nur online.','cannot'=>'Kann nicht: %s.','otherwise'=>'Sonst',
 'commentNotes'=>['Kommentar beachten','Kommentare beachten'],'and'=>'und',
 'voteNow'=>'Jetzt abstimmen','view'=>'Ansicht','viewBest'=>'Beste zuerst','viewDate'=>'Chronologisch','viewCal'=>'Kalender',
 'yourAnswer'=>'Deine Antwort','online'=>'Online','onlyOnline'=>'Nur online','comment'=>'Kommentar','commentPlaceholder'=>'Kommentar (für alle sichtbar)','comments'=>'Kommentare',
 'fillNoOne'=>'× Offenen Termin auf „Nein“','fillNoMany'=>'× %s offene auf „Nein“','savedState'=>'Gespeichert ✓',
 'whoWhen'=>'Wer kann wann','mustHint'=>'Name anklicken: muss dabei sein (nur deine Ansicht)','mustAttend'=>'Muss dabei sein','you'=>'Du','openAnswer'=>'offen',
 'yesOnline'=>'Ja, nur online','maybeOnline'=>'Wenn nötig, nur online',
 'calHint'=>'Tag anklicken wechselt deine Antwort.','keysHint'=>'Tasten: J = Ja, W = Wenn nötig, N = Nein, O = nur online',
 'longDays'=>['Sonntag','Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag'],
];
$copy['en'] += [
 'location'=>'Location (optional)','locationPlaceholder'=>'For example: Vienna office or online','locationLabel'=>'Location',
 'allowMaybe'=>'Allow “If needed” as an answer','allowOnline'=>'Participants may answer “online only”',
 'preferOnsite'=>'Prefer on site','preferInfo'=>'What does “Prefer on site” do?',
 'preferHelp'=>'When dates are compared, two “online only” answers weigh as much as one “No”. Without this option “online only” counts as a yes, and on site only breaks ties. An online-only day comes first only when more people would be missing on site.',
 'netHint'=>'○ turns a selected day into an online-only day.','netDay'=>'Takes place online only',
 'allSet'=>'All set','stillOpen'=>'Still needed: %s','missingTitle'=>'a title','missingDate'=>'at least one date',
 'costDates'=>'%s · everyone gives %s','netCount'=>'%s online only','answersCount'=>['answer','answers'],
 'leading'=>'In the lead','tiedMore'=>'+%s equally good','closedShort'=>'Poll closed','previewNote'=>'Preview with your selection, not saved yet',
 'responses'=>['response','responses'],'noneFits'=>'No date suits everyone.','canAll'=>'All %s can','canSome'=>'%s of %s can',
 'ofOnline'=>', %s of them online only.','confirmed'=>'%s of %s confirmed','openShort'=>'%s open','netResult'=>', this date is online only.','cannot'=>'Cannot: %s.','otherwise'=>'Other dates',
 'commentNotes'=>['comment to consider','comments to consider'],'and'=>'and',
 'voteNow'=>'Vote now','view'=>'View','viewBest'=>'Best first','viewDate'=>'By date','viewCal'=>'Calendar',
 'yourAnswer'=>'Your answer','online'=>'Online','onlyOnline'=>'Online only','comment'=>'Comment','commentPlaceholder'=>'Comment (visible to everyone)','comments'=>'Comments',
 'fillNoOne'=>'× Set the open date to “No”','fillNoMany'=>'× Set %s open to “No”','savedState'=>'Saved ✓',
 'whoWhen'=>'Who can when','mustHint'=>'Click a name: has to attend (your view only)','mustAttend'=>'Has to attend','you'=>'You','openAnswer'=>'open',
 'yesOnline'=>'Yes, online only','maybeOnline'=>'If needed, online only',
 'calHint'=>'Click a day to change your answer.','keysHint'=>'Keys: J = yes, W = if needed, N = no, O = online only',
 'longDays'=>['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'],
];
$copy['de'] = array_replace($copy['de'], [
 'laneIfNeeded'=>'Notfalls','copyLink'=>'Teilnahme-Link kopieren','shareLink'=>'Teilnahme-Link teilen','saveHostHint'=>'Jetzt Host-Link sichern','closeDrawer'=>'Schließen','manageShort'=>'Verwalten','createdState'=>'Umfrage erstellt','backToPoll'=>'Zurück zur Umfrage','backToCreate'=>'Zurück zur neuen Umfrage','backToHome'=>'Zur Startseite',
 'saved'=>'Deine Antworten wurden gespeichert. In diesem Browser kannst du sie ändern.',
 'visibilityNotice'=>'Name, Antworten und Kommentar sehen alle mit dem (weiterleitbaren) Teilnahme-Link.',
]);
$copy['en'] = array_replace($copy['en'], [
 'laneIfNeeded'=>'If needed','copyLink'=>'Copy participant link','shareLink'=>'Share participant link','saveHostHint'=>'Save your host link now','closeDrawer'=>'Close','manageShort'=>'Manage','createdState'=>'Poll created','backToPoll'=>'Back to the poll','backToCreate'=>'Back to your new poll','backToHome'=>'Go to the start page',
 'saved'=>'Your responses were saved. You can change them in this browser.',
 'visibilityNotice'=>'Your name, answers and comment are visible to anyone with the (forwardable) participant link.',
]);
$copy['de'] += [
 'menuImprint'=>'Impressum',
 'menuPrivacy'=>'Datenschutz',
 'imprintTitle'=>'Impressum',
 'privacyTitle'=>'Datenschutz',
];
$copy['en'] += [
 'menuImprint'=>'Imprint',
 'menuPrivacy'=>'Privacy',
 'imprintTitle'=>'Imprint',
 'privacyTitle'=>'Privacy Policy',
];
$copy['de'] += ['draftFound'=>'Es gibt nicht gespeicherte Eingaben zu einem anderen Stand dieser Antwort.','draftRestore'=>'Übernehmen','draftDiscard'=>'Verwerfen'];
$copy['en'] += ['draftFound'=>'There is unsaved input that belongs to a different state of this answer.','draftRestore'=>'Use it','draftDiscard'=>'Discard'];
$copy['de'] += ['todayButton'=>'Heute'];
$copy['en'] += ['todayButton'=>'Today'];
$copy['de'] += ['pastDate'=>'Termine dürfen nicht in der Vergangenheit liegen.'];
$copy['en'] += ['pastDate'=>'Dates must not be in the past.'];
$copy['de'] += ['editDetails'=>'Angaben bearbeiten','saveChanges'=>'Änderungen speichern','changesSaved'=>'Änderungen gespeichert','titleMissing'=>'Bitte gib einen Titel ein.',];
$copy['en'] += ['editDetails'=>'Edit details','saveChanges'=>'Save changes','changesSaved'=>'Changes saved','titleMissing'=>'Please enter a title.',];
$copy['de'] += [
 'savedShort'=>'Deine Antworten wurden gespeichert.','codeLabel'=>'Dein Teilnahme-Code:',
 'codeHelp'=>'In diesem Browser kannst du deine Angaben jederzeit ändern oder löschen, solange die Umfrage läuft. In einem anderen Browser oder auf einem anderen Gerät brauchst du dafür diesen Code.',
 'codeWhy'=>'Wofür ist der Code?','codeEnter'=>'Schon abgestimmt? Code eingeben','codeField'=>'Teilnahme-Code','codeOpen'=>'Antwort öffnen',
 'withdraw'=>'Meine Antwort löschen','withdrawWarning'=>'Dein Name, deine Antworten und dein Kommentar werden gelöscht. Alle sehen, dass eine Antwort zurückgezogen wurde, aber nicht, von wem.',
 'withdrawConfirm'=>'Endgültig löschen','withdrawDone'=>'Deine Antwort wurde gelöscht.',
 'withdrawnCount'=>['Antwort wurde zurückgezogen','Antworten wurden zurückgezogen'],
];
$copy['en'] += [
 'savedShort'=>'Your responses were saved.','codeLabel'=>'Your participant code:',
 'codeHelp'=>'In this browser you can change or delete your answer at any time while the poll is open. In another browser or on another device you need this code to do so.',
 'codeWhy'=>'What is the code for?','codeEnter'=>'Already voted? Enter your code','codeField'=>'Participant code','codeOpen'=>'Open answer',
 'withdraw'=>'Delete my answer','withdrawWarning'=>'Your name, answers and comment will be deleted. Everyone sees that an answer was withdrawn, but not whose.',
 'withdrawConfirm'=>'Permanently delete','withdrawDone'=>'Your answer was deleted.',
 'withdrawnCount'=>['answer was withdrawn','answers were withdrawn'],
];
// Live updates of an open poll page (NP-109).
$copy['de'] += [
 'newAnswers'=>['neue Antwort','neue Antworten'],'liveClosed'=>'Die Umfrage wurde geschlossen.','liveReopened'=>'Die Umfrage ist wieder geöffnet.',
 'liveDeleted'=>'Diese Umfrage gibt es nicht mehr.','liveOwn'=>'Deine Antwort wurde in einem anderen Fenster oder auf einem anderen Gerät geändert.','reload'=>'Neu laden',
];
$copy['en'] += [
 'newAnswers'=>['new answer','new answers'],'liveClosed'=>'The poll was closed.','liveReopened'=>'The poll is open again.',
 'liveDeleted'=>'This poll no longer exists.','liveOwn'=>'Your answer was changed in another window or on another device.','reload'=>'Reload',
];
$copy['de'] += ['shareText'=>'Welcher Termin passt dir? Einfach abstimmen, ohne Anmeldung.'];
$copy['en'] += ['shareText'=>'Which date suits you? Just vote, no account needed.'];
// Start page: heading, search result texts and the section below the form. Claims match src/info.php.
$copy['de'] += [
 'heroTitle'=>'Terminumfrage erstellen',
 'homeDescription'=>'Termine im Kalender auswählen, Link teilen und gemeinsam abstimmen. Kostenlos, ohne Konto, ohne Werbung und ohne Tracking.',
 'faqDescription'=>'Antworten zu NoxPoll: abstimmen, Antworten ändern oder löschen, Umfragen verwalten und wann sie automatisch gelöscht werden.',
 'aboutDescription'=>'So geht es mit NoxPoll: Umfrage erstellen, Link verschicken, den passenden Tag finden. Ein privates, nichtkommerzielles Projekt aus Österreich.',
 'introSteps'=>'So geht es',
 'introStep1'=>'Umfrage erstellen','introStep1Text'=>'Gib oben einen Titel ein und wähle im Kalender die Tage, die infrage kommen.',
 'introStep2'=>'Link verschicken','introStep2Text'=>'Alle, die den Teilnahme-Link haben, können abstimmen. Den privaten Verwaltungslink behältst du für dich.',
 'introStep3'=>'Ergebnis ansehen','introStep3Text'=>'NoxPoll zeigt, welcher Tag am besten passt und wer wann kann.',
 'introGood'=>'Gut zu wissen',
 'introGood1'=>'Kostenlos und ohne Konto, auch für alle, die abstimmen.',
 'introGood2'=>'Keine Werbung und kein Tracking.',
 'introGood3'=>'Auf Wunsch gibt es neben Ja und Nein auch „Wenn nötig“ und „nur online“.',
 'introGood4'=>'Umfragen werden automatisch gelöscht: offene laufen 180 Tage nach dem Erstellen ab, geschlossene 30 Tage nach dem Schließen.',
 'introFaq'=>'Häufige Fragen',
 'introAsk1'=>'Kann ich auch Uhrzeiten abfragen?','introAnswer1'=>'Ja. Schalte beim Erstellen „Uhrzeiten abfragen“ ein und gib die Zeiten einmal für alle Tage ein. Einzelne Tage lassen sich anpassen.',
 'introAsk2'=>'Kann ich meine Antwort ändern?','introAnswer2'=>'Ja, solange die Umfrage offen ist. Öffne einfach wieder den Teilnahme-Link. In einem anderen Browser oder auf einem anderen Gerät brauchst du deinen Teilnahme-Code.',
 'introAsk3'=>'Wer sieht, was ich eintrage?','introAnswer3'=>'Alle, die den Teilnahme-Link haben, sehen Namen, Antworten und Kommentare. Ein Vorname oder Spitzname reicht.',
 'introAsk4'=>'Wie viele Termine und Personen sind möglich?','introAnswer4'=>'Bis zu 24 Tage und 100 Personen pro Umfrage, mit Uhrzeiten bis zu 40 Termine.',
 'introMore'=>'Alle Fragen und Antworten',
 'ownPoll'=>'Eigene Umfrage erstellen',
];
$copy['en'] += [
 'heroTitle'=>'Create a date poll',
 'homeDescription'=>'Pick dates in the calendar, share the link and vote together. Free, without an account, without ads and without tracking.',
 'faqDescription'=>'Answers about NoxPoll: voting, changing or deleting your answer, managing polls and when they are deleted automatically.',
 'aboutDescription'=>'How NoxPoll works: create a poll, send the link, find the day that suits. A private, non-commercial project from Austria.',
 'introSteps'=>'How it works',
 'introStep1'=>'Create a poll','introStep1Text'=>'Enter a title above and pick the possible days in the calendar.',
 'introStep2'=>'Send the link','introStep2Text'=>'Everyone who has the participant link can vote. Keep the private host link to yourself.',
 'introStep3'=>'See the result','introStep3Text'=>'NoxPoll shows which day suits best and who is available when.',
 'introGood'=>'Good to know',
 'introGood1'=>'Free and without an account, also for everyone who votes.',
 'introGood2'=>'No advertising and no tracking.',
 'introGood3'=>'If you like, people can also answer “If needed” and “online only”, not just Yes and No.',
 'introGood4'=>'Polls are deleted automatically: open ones expire 180 days after creation, closed ones 30 days after closing.',
 'introFaq'=>'Common questions',
 'introAsk1'=>'Can I ask about times as well?','introAnswer1'=>'Yes. Switch on “Ask about times” when creating the poll and enter the times once for all days. Single days can be adjusted.',
 'introAsk2'=>'Can I change my answer?','introAnswer2'=>'Yes, as long as the poll is open. Simply open the participant link again. In another browser or on another device you need your participant code.',
 'introAsk3'=>'Who sees what I enter?','introAnswer3'=>'Everyone who has the participant link sees names, answers and comments. A first name or nickname is enough.',
 'introAsk4'=>'How many dates and people are possible?','introAnswer4'=>'Up to 24 days and 100 people per poll, with times up to 40 dates.',
 'introMore'=>'All questions and answers',
 'ownPoll'=>'Create your own poll',
];
// Keys are the reasons of PollRequestException.
$copy['de'] += [
 'codeUnknown'=>'Zu diesem Code gibt es in dieser Umfrage keine Antwort. Bitte prüfe die Eingabe.',
 'answerGone'=>'Diese Antwort gibt es nicht mehr.',
 'sessionExpired'=>'Deine Sitzung ist abgelaufen. Bitte lade die Seite neu.',
 'notAuthorized'=>'Dafür brauchst du den Host-Link dieser Umfrage.',
 'expired'=>'Diese Umfrage ist abgelaufen.',
 'nameMissing'=>'Bitte gib deinen Namen ein.',
 'answersMissing'=>'Bitte gib für jeden Termin eine Antwort.',
 'datesCount'=>'Bitte wähle 1 bis 24 Termine aus.',
 'dateInvalid'=>'Mindestens ein Termin ist ungültig.',
 'timesCount'=>'Möglich sind höchstens 40 Termine pro Umfrage und 8 Uhrzeiten pro Tag.',
];
$copy['en'] += [
 'codeUnknown'=>'No answer in this poll has this code. Please check what you entered.',
 'answerGone'=>'This answer no longer exists.',
 'sessionExpired'=>'Session expired; reload the page.',
 'notAuthorized'=>'Not authorized.',
 'expired'=>'Poll expired.',
 'nameMissing'=>'Please enter your name.',
 'answersMissing'=>'Please answer each date.',
 'datesCount'=>'Please choose 1–24 dates.',
 'dateInvalid'=>'At least one date is invalid.',
 'timesCount'=>'A poll can have up to 40 dates and 8 times per day.',
];
// Times (NP-218). A poll asks about them only if its creator switches them on.
$copy['de'] += [
 'allowTimes'=>'Uhrzeiten abfragen','timesTitle'=>'Uhrzeiten für alle Tage','timeStart'=>'Beginn','timeEnd'=>'Ende (optional)','timeAdd'=>'Hinzufügen',
 'timeTip'=>'Einzelne Tage kannst du unten anpassen.','timeZoneTip'=>'Die Uhrzeiten gelten für %s.',
 'hour'=>'%s','timeRange'=>'%s–%s Uhr','timeFrom'=>'ab %s Uhr','timeRangeShort'=>'%s–%s','timeFromShort'=>'ab %s','noTime'=>'ohne feste Uhrzeit','noTimeShort'=>'ohne Zeit',
 'timeMore'=>'+ Uhrzeit','timeDone'=>'Fertig','timeReset'=>'↺ wie alle Tage','timeRemove'=>'%s: %s entfernen','allDays'=>'Alle Tage',
 'missingTime'=>'mindestens eine Uhrzeit','plainDays'=>['Tag','Tage'],'tooManyDates'=>'Zu viele: höchstens 40 Termine',
 'timeNoStart'=>'Bitte gib einen Beginn ein.','timeOrder'=>'Das Ende muss nach dem Beginn liegen. Geht es über Mitternacht, lass das Ende weg.','timeTooMany'=>'Höchstens 8 Uhrzeiten pro Tag.','timeTwice'=>'Diese Uhrzeit gibt es schon.','timePending'=>'Diese Uhrzeit ist noch nicht hinzugefügt.',
 'allTimes'=>'alle Zeiten','allTimesShort'=>'alle','allTimesOf'=>'%s, alle Uhrzeiten','zoneNote'=>'Alle Uhrzeiten gelten für %s. Dein Gerät ist auf %s eingestellt.',
 'bestSix'=>'Die 6 besten von %s Terminen','bestSixOnly'=>'Nur die 6 besten','showAllDates'=>'Alle %s zeigen','allDates'=>'Alle %s Termine','moreDates'=>'und %s weitere',
 'calTimesHint'=>'Jeder Tag zeigt seine beste Uhrzeit. Ein Klick auf den Tag zeigt alle seine Uhrzeiten.','bestTime'=>'beste Uhrzeit: %s',
 'cities'=>['Europe/Vienna'=>'Wien','Europe/Zurich'=>'Zürich','Europe/Rome'=>'Rom','Europe/Prague'=>'Prag','Europe/Warsaw'=>'Warschau','Europe/Brussels'=>'Brüssel','Europe/Copenhagen'=>'Kopenhagen','Europe/Lisbon'=>'Lissabon','Europe/Athens'=>'Athen','Europe/Bucharest'=>'Bukarest','Europe/Belgrade'=>'Belgrad','Europe/Luxembourg'=>'Luxemburg','Asia/Tokyo'=>'Tokio','Asia/Singapore'=>'Singapur'],
];
$copy['en'] += [
 'allowTimes'=>'Ask about times','timesTitle'=>'Times for all days','timeStart'=>'Start','timeEnd'=>'End (optional)','timeAdd'=>'Add',
 'timeTip'=>'You can adjust single days below.','timeZoneTip'=>'Times are in %s time.',
 'hour'=>'%s:00','timeRange'=>'%s–%s','timeFrom'=>'from %s','timeRangeShort'=>'%s–%s','timeFromShort'=>'from %s','noTime'=>'no set time','noTimeShort'=>'no time',
 'timeMore'=>'+ Time','timeDone'=>'Done','timeReset'=>'↺ same as all days','timeRemove'=>'%s: remove %s','allDays'=>'All days',
 'missingTime'=>'at least one time','plainDays'=>['day','days'],'tooManyDates'=>'Too many: 40 dates at most',
 'timeNoStart'=>'Please enter a start time.','timeOrder'=>'The end must be after the start. If it goes past midnight, leave the end empty.','timeTooMany'=>'Up to 8 times per day.','timeTwice'=>'This time is already there.','timePending'=>'This time has not been added yet.',
 'allTimes'=>'all times','allTimesShort'=>'all','allTimesOf'=>'%s, all times','zoneNote'=>'All times are in %s time. Your device is set to %s.',
 'bestSix'=>'The 6 best of %s dates','bestSixOnly'=>'Only the 6 best','showAllDates'=>'Show all %s','allDates'=>'All %s dates','moreDates'=>'and %s more',
 'calTimesHint'=>'Each day shows its best time. Click a day to see all its times.','bestTime'=>'best time: %s',
 'cities'=>['Europe/Vienna'=>'Vienna'],
];
if (isset($_GET['i18n'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['lang'=>$language,'dict'=>$copy[$language]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    exit;
}
$t=$copy[$language];
$requestPath=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
$pollId='';
if (is_string($requestPath) && preg_match('~^/p(?:/(.*))?$~D',$requestPath,$routeMatch)) {
    $pollId=rawurldecode($routeMatch[1]??'');
    if ($pollId==='') $pollId='!';
}
$infoPage=''; $invalidPage=false;
if ($pollId==='') {
    $path=request_path();
    if (preg_match('~^/(?:de|en)(?:/(?:([^/]+)/?)?)?$~D',$path,$routeMatch)) $infoPage=$routeMatch[1]??'';
    elseif (in_array($path,['/','/index.php'],true)) $infoPage=$_GET['page']??null; // addresses used until January 2027
    else $invalidPage=true;
    if ($infoPage===null) $infoPage='';
    elseif ($infoPage!=='' || (isset($_GET['page']) && path_language()==='')) {
        if (!in_array($infoPage,NOXPOLL_INFO_PAGES,true)) { $infoPage=''; $invalidPage=true; }
    }
    // Every page has one address per language. A submitted form is never redirected, its input would be lost.
    // `no-store` keeps browsers from remembering even the permanent ones, so there is a way back.
    if (!$invalidPage && $_SERVER['REQUEST_METHOD']!=='POST' && ($path!==page_url($infoPage,$language) || isset($_GET['lang']))) {
        $fixed=path_language()!=='' || in_array($_GET['lang']??null,['de','en'],true);
        if (!$fixed) header('Vary: Cookie');
        header('Location: '.page_url($infoPage,$language),true,$fixed?301:302);
        exit;
    }
}
$homeUrl=page_url('',$language);
$deLanguageUrl=$pollId!==''?poll_url($pollId,route_query(['lang'=>'de'])):page_url($infoPage,'de');
$enLanguageUrl=$pollId!==''?poll_url($pollId,route_query(['lang'=>'en'])):page_url($infoPage,'en');
$faqUrl=page_url('faq',$language);
$aboutUrl=page_url('about',$language);
$imprintUrl=page_url('imprint',$language);
$privacyUrl=page_url('privacy',$language);
$manage=is_string($_GET['manage']??null)?$_GET['manage']:'';
function poll_storage_unavailable(PollStorageUnavailableException $error): bool {
    error_log('NoxPoll poll storage unavailable ('.$error->getMessage().').');
    return true;
}
$poll=null; $expiredHost=false; $storageUnavailable=false;
try {
    $poll=find_poll($pollId);
    if (!$poll && valid_poll_id($pollId) && $manage!=='') {
        $expiredHost=is_expired_poll_of($pollId,$manage);
    }
} catch (PollStorageUnavailableException $e) { $storageUnavailable=poll_storage_unavailable($e); }
$isHost=($poll && $manage && hash_equals($poll['ownerHash'],token_hash($manage))) || $expiredHost;
$proof=$poll ? ($_COOKIE['noxpoll_v_'.$pollId]??null) : null;
$error='';$errorKey='';$created=null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if ($storageUnavailable) throw new PollStorageUnavailableException('Poll storage unavailable before request.');
        if (!csrf_ok()) throw new PollRequestException('sessionExpired');
        $action=$_POST['action']??'';
        if ($action==='create' || $action==='vote' || $action==='code') enforce_rate_limit($action);
        if ($action==='create') {
            $title=clean_text($_POST['title']??'',110);
            $description=clean_text($_POST['description']??'',800);
            if ($title==='') throw new PollRequestException('titleMissing');
            $dates=valid_dates($_POST['dates']??null,earliest_poll_date($_POST['today']??null,new DateTimeImmutable('now')));
            // A form without the settings marker (older open tab) keeps the defaults.
            $options=!isset($_POST['settings'])?[]:[
                'location'=>is_string($_POST['location']??null)?$_POST['location']:'',
                'allowMaybe'=>isset($_POST['allow_maybe']),
                'allowOnline'=>isset($_POST['allow_online']),
                'preferOnsite'=>isset($_POST['prefer_onsite']),
                'onlineDays'=>valid_online_days($_POST['online_days']??null,$dates),
                'timeZone'=>$_POST['time_zone']??null,
            ];
            [$id,$admin]=create_poll($title,$description,$dates,NOXPOLL_MAX_STORAGE_BYTES,$options);
            move(poll_url($id,route_query(['manage'=>$admin,'created'=>'1'])));
        }
        if (!$poll && !($action==='delete' && $expiredHost)) throw new PollRequestException('notFound');
        if ($action==='vote') {
            $name=clean_text($_POST['name']??'',60);
            if ($name==='') throw new PollRequestException('nameMissing');
            $votes=$_POST['vote']??[];
            if (!is_array($votes) || count($votes)!==count($poll['dates'])) throw new PollRequestException('answersMissing');
            $choices=poll_settings($poll)['allowMaybe']?['yes','maybe','no']:['yes','no'];
            $validated=[];
            foreach ($poll['dates'] as $date) {
                if (!isset($votes[$date]) || !in_array($votes[$date],$choices,true)) throw new PollRequestException('answersMissing');
                $validated[$date]=$votes[$date];
            }
            $online=is_array($_POST['online']??null)?array_map('strval',array_keys($_POST['online'])):[];
            $comment=is_string($_POST['comment']??null)?$_POST['comment']:'';
            $newProof=record_vote($pollId,$name,$validated,is_string($proof)?$proof:null,null,NOXPOLL_MAX_STORAGE_BYTES,$online,$comment);
            set_answer_cookie($pollId,$newProof);
            // Only a newly issued code opens the overlay; later edits keep the quiet box.
            if ($newProof!==$proof) $_SESSION['code_flash']=$pollId;
            // The fragment reaches only the tab that sent this vote; its script may then drop the draft.
            move(poll_url($pollId,route_query(['saved'=>'1'])).'#stored');
        }
        if ($action==='code') {
            set_answer_cookie($pollId,redeem_participant_code($pollId,$_POST['code']??null));
            move(poll_url($pollId,array_diff_key(route_query(),['saved'=>true,'created'=>true])));
        }
        if ($action==='withdraw') {
            withdraw_vote($pollId,is_string($proof)?$proof:null);
            set_answer_cookie($pollId,null);
            $_SESSION['withdrawn_flash']=$pollId;
            move(poll_url($pollId,array_diff_key(route_query(),['saved'=>true,'created'=>true])));
        }
        if ($action==='close') {
            if (!$isHost) throw new PollRequestException('notAuthorized');
            set_closed($pollId,$manage,($_POST['closed']??'')==='1');
            move(poll_url($pollId,array_diff_key(route_query(),['saved'=>true])));
        }
        if ($action==='edit') {
            if (!$isHost) throw new PollRequestException('notAuthorized');
            $title=clean_text($_POST['title']??'',110);
            if ($title==='') throw new PollRequestException('titleMissing');
            update_poll_info($pollId,$manage,$title,clean_text($_POST['description']??'',800),is_string($_POST['location']??null)?$_POST['location']:'');
            move(poll_url($pollId,array_diff_key(route_query(['edited'=>'1']),['saved'=>true,'created'=>true])));
        }
        if ($action==='delete') {
            if (!$isHost) throw new PollRequestException('notAuthorized');
            if (!is_string($_POST['confirmation']??null) || $_POST['confirmation']!=='DELETE') {
                throw new PollRequestException('deleteInvalid');
            }
            delete_poll($pollId,$manage);
            unset($_SESSION['back']);
            $_SESSION['deleted_flash']=$language;
            move($homeUrl.'#removed='.$pollId);
        }
        throw new DomainException('Unknown action.');
    } catch (RateLimitExceededException $e) {
        http_response_code(429);
        header('Retry-After: '.$e->retryAfter);
        $error=$t['rateLimited']; $errorKey='rateLimited';
    } catch (RateLimitUnavailableException $e) {
        http_response_code(503);
        $error=$t['error']; $errorKey='error';
    } catch (PollStorageUnavailableException $e) {
        if (!$storageUnavailable) $storageUnavailable=poll_storage_unavailable($e);
    } catch (PastDateException $e) {
        $error=$t['pastDate']; $errorKey='pastDate';
    } catch (PollClosedException $e) {
        $error=$t['closed']; $errorKey='closed';
    } catch (CapacityLimitException $e) {
        $errorKey=match ($e->limit) {
            'polls'=>'pollLimit',
            'participants'=>'participantLimit',
            'storage'=>'storageLimit',
            default=>'error'
        };
        $error=$t[$errorKey];
    } catch (PollRequestException $e) {
        $errorKey=isset($t[$e->reason])?$e->reason:'error';
        $error=$t[$errorKey];
    } catch (Throwable $e) {
        // Exception messages are internal; users only ever see localized copy.
        $error=$t['error']; $errorKey='error';
    }
    if ($pollId && !$storageUnavailable) {
        try { $poll=find_poll($pollId); } catch (PollStorageUnavailableException $e) { $storageUnavailable=poll_storage_unavailable($e); }
    }
}
$existing=$poll?own_answer($poll,$proof):null;
if ($storageUnavailable) {
    http_response_code(503);
    $poll=null; $expiredHost=false; $isHost=false;
    if ($pollId==='') { $error=$t['storageUnavailable']; $errorKey='storageUnavailable'; }
    // Host authority is unverified without storage, so error pages never echo the management token.
    else {
        $deLanguageUrl=poll_url($pollId,['lang'=>'de']);
        $enLanguageUrl=poll_url($pollId,['lang'=>'en']);
    }
}
// An expired poll still exists for its host, who can delete it. Errors such as 429 or 503 keep their status.
if (($invalidPage || ($pollId!=='' && !$poll && !$expiredHost)) && http_response_code()===200) http_response_code(404);
$counts=$poll?tally($poll):[];
// `saved` is only a redirect hint; never confirm saving on closed polls or alongside a rejected submission.
$showSaved=$poll && !$poll['closed'] && $error==='' && $_SERVER['REQUEST_METHOD']==='GET' && isset($_GET['saved']);
$participantCode=$existing!==null&&!$poll['closed']?proof_code($proof):null;
$announceCode=false;
if ($poll && $_SERVER['REQUEST_METHOD']==='GET' && isset($_SESSION['code_flash'])) {
    $announceCode=$_SESSION['code_flash']===$pollId && $participantCode!==null && $showSaved;
    unset($_SESSION['code_flash']);
}
$showWithdrawn=false;
if ($poll && $_SERVER['REQUEST_METHOD']==='GET' && isset($_SESSION['withdrawn_flash'])) {
    $showWithdrawn=$_SESSION['withdrawn_flash']===$pollId && $existing===null;
    unset($_SESSION['withdrawn_flash']);
}
function ti(string $key): string { return ' data-i18n="'.h($key).'"'; }
function counted(int $count, array $forms): string { return $count.' '.($count===1?$forms[0]:$forms[1]); }
/** "14–18 Uhr", "ab 18:30 Uhr" or "ohne feste Uhrzeit"; timeText() in assets/app.js writes the same. */
function time_text(string $time, array $t): string {
    if ($time==='') return $t['noTime'];
    $parts=explode('/',$time);
    $whole=!array_filter($parts,static fn(string $part): bool=>!str_ends_with($part,':00'));
    $parts=array_map(static fn(string $part): string=>$whole?sprintf($t['hour'],(int)$part):(int)$part.substr($part,2),$parts);
    return sprintf($t[count($parts)===2?'timeRange':'timeFrom'],...$parts);
}
/** In a poll with times every date names its time, also "no set time". */
function time_suffix(string $date, array $t, bool $timed): string { return $timed?', '.time_text(date_time($date),$t):''; }
function date_label(string $date, array $t, bool $timed = false): string {
    $dt=new DateTimeImmutable(date_day($date).' 12:00:00',new DateTimeZone('UTC'));
    return $t['shortDays'][(int)$dt->format('w')].', '.(int)$dt->format('j').'. '.$t['shortMonths'][(int)$dt->format('n')-1].' '.$dt->format('Y').time_suffix($date,$t,$timed);
}
/** "Fr, 5. Jun" without the year, for the compact rows and table heads. */
function date_short(string $date, array $t, bool $timed = false): string {
    $dt=new DateTimeImmutable(date_day($date).' 12:00:00',new DateTimeZone('UTC'));
    return $t['shortDays'][(int)$dt->format('w')].', '.(int)$dt->format('j').'. '.$t['shortMonths'][(int)$dt->format('n')-1].time_suffix($date,$t,$timed);
}
function date_long(string $date, array $t): string {
    $dt=new DateTimeImmutable(date_day($date).' 12:00:00',new DateTimeZone('UTC'));
    return $t['longDays'][(int)$dt->format('w')].', '.(int)$dt->format('j').'. '.$t['months'][(int)$dt->format('n')-1];
}
function joined(array $items, string $and): string {
    if (count($items)<2) return $items[0]??'';
    return implode(', ',array_slice($items,0,-1)).' '.$and.' '.$items[count($items)-1];
}
const NOXPOLL_SIGNS = ['yes'=>'✓','yes-online'=>'○','maybe'=>'?','maybe-online'=>'○?','no'=>'×',''=>'·'];
const NOXPOLL_KIND_KEYS = ['yes'=>'yes','yes-online'=>'yesOnline','maybe'=>'maybe','maybe-online'=>'maybeOnline','no'=>'no',''=>'openAnswer'];
/** Server-rendered result field; assets/poll.js renders the same structure for the live preview. */
function render_verdict(array $poll, array $settings, array $ranking, array $t): void {
    $voters=$poll['voters']; $count=count($voters);
    if ($count===0) {
        echo '<section class="surface verdict" id="verdict" aria-live="polite" data-tone="">';
        if ($poll['closed']) echo '<p class="verdict-note"'.ti('closedShort').'>'.h($t['closedShort']).'</p>';
        echo '<p class="verdict-empty"'.ti('none').'>'.h($t['none']).'</p></section>';
        return;
    }
    // One favourite only, on a tie the earliest. How many are equally good stays visible next to the dots.
    $timed=poll_has_times($poll); $top=$ranking['ranked'][0]; $equal=count($ranking['winners'])-1; $gap=$top['no']>0; $open=$count-$top['total'];
    $note=($poll['closed']?$t['closedShort']:$t['leading']).' · '.counted($count,$t['responses']);
    // Open answers are neither a yes nor a "No".
    $anyFull=(bool)array_filter($ranking['ranked'],static fn(array $d): bool=>$d['no']===0);
    $text=$gap&&!$anyFull?$t['noneFits'].' ':'';
    if ($open>0) $text.=sprintf($t['confirmed'],$top['can'],$count);
    else $text.=$gap?sprintf($t['canSome'],$top['can'],$count):sprintf($t['canAll'],$count);
    $text.=$top['net']?$t['netResult']:($top['online']>0?sprintf($t['ofOnline'],$top['online']):'.');
    if ($open>0) $text.=' '.sprintf($t['openShort'],$open).'.';
    $dots=''; $names=[];
    foreach ($voters as $voter) {
        $kind=answer_kind($voter,$top['date'],$settings);
        if ($kind!=='') $dots.='<i class="'.h($kind).'" title="'.h($voter['name'].': '.$t[NOXPOLL_KIND_KEYS[$kind]]).'"></i>';
        if ($kind==='no') $names[]=$voter['name'];
    }
    if ($gap) $text.=' '.sprintf($t['cannot'],joined($names,$t['and']));
    echo '<section class="surface verdict" id="verdict" aria-live="polite" data-tone="'.($gap?'gap':'fits').'"><details class="verdict-fold"><summary>';
    echo '<span class="verdict-note">'.h($note).'</span><span class="verdict-headline"><strong>'.h(date_long($top['date'],$t)).($timed?', <span class="when">'.h(time_text(date_time($top['date']),$t)).'</span>':'').'</strong></span>';
    echo '<span class="verdict-dots"><span class="dots" aria-hidden="true">'.$dots.'</span><span class="sr-only">'.h($text).'</span>'.($equal>0?'<span class="verdict-equal">'.h(sprintf($t['tiedMore'],$equal)).'</span>':'').'</span>';
    echo '<span class="verdict-chevron" aria-hidden="true"></span></summary><div class="verdict-details"><p>'.h($text).'</p>';
    $comments=count(array_filter($voters,static fn(array $v): bool=>($v['comment']??'')!==''));
    if ($comments) echo '<p class="verdict-comments">'.h(counted($comments,$t['commentNotes'])).'</p>';
    $rest=array_slice($ranking['ranked'],1); $more=$timed&&count($poll['dates'])>10?count($rest)-5:0;
    if ($more>0) $rest=array_slice($rest,0,5);
    if ($rest) {
        echo '<p class="verdict-rest">'.h($t['otherwise']).'</p><ul>';
        foreach ($rest as $i=>$day) echo '<li'.($i<$equal?' class="equal"':'').'><span>'.h(date_short($day['date'],$t,$timed)).'</span> <b>'.$day['can'].'/'.$count.($count>$day['total']?', '.h(sprintf($t['openShort'],$count-$day['total'])):'').'</b></li>';
        if ($more>0) echo '<li>'.h(sprintf($t['moreDates'],$more)).'</li>';
        echo '</ul>';
    }
    echo '</div></details></section>';
}
/** Prominent with its explanation right after saving; on later visits one line below the form. */
function render_own_code(string $code, bool $explain, array $t): void {
    echo '<div class="own-code'.($explain?' fresh':'').'"><div class="own-code-row"><label for="own-code"'.ti('codeLabel').'>'.h($t['codeLabel']).'</label> <input readonly id="own-code" translate="no" value="'.h($code).'">'
        .'<button type="button" class="copy-btn"><span class="copy-icon" aria-hidden="true">⧉</span> <span'.ti('copy').'>'.h($t['copy']).'</span></button></div>';
    if ($explain) echo '<details class="code-why"><summary'.ti('codeWhy').'>'.h($t['codeWhy']).'</summary><p'.ti('codeHelp').'>'.h($t['codeHelp']).'</p></details>';
    echo '</div>';
}
/** Data for the live preview. Never includes proof or owner hashes. */
function poll_data(array $poll, array $settings, ?array $existing, bool $saved, bool $host): string {
    return json_encode(poll_state($poll,$existing)+['live'=>live_seconds(),'dates'=>$poll['dates'],'timeZone'=>$poll['timeZone']??null,'justSaved'=>$saved,'host'=>$host,
        'settings'=>['allowMaybe'=>$settings['allowMaybe'],'allowOnline'=>$settings['allowOnline'],'preferOnsite'=>$settings['preferOnsite'],'onlineDays'=>$settings['onlineDays']]],
        JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
$settings=$poll?poll_settings($poll):null;
$ranking=$poll&&$poll['dates']?rank_dates($poll):null;
$timed=$poll&&poll_has_times($poll);
$wide=(!$pollId&&$infoPage===''&&!$invalidPage)||$poll!==null;
// Info pages lead back to the last viewed poll or to the create page. This fallback without JavaScript never holds a manage token.
if ($_SERVER['REQUEST_METHOD']==='GET' && $infoPage==='' && !$invalidPage) {
    if ($poll) $_SESSION['back']=['kind'=>'poll','url'=>poll_path($pollId)];
    elseif ($pollId==='') $_SESSION['back']=['kind'=>'create'];
}
$deletedMessage=null;
if ($pollId==='' && $_SERVER['REQUEST_METHOD']==='GET' && isset($_SESSION['deleted_flash'])) {
    $flashLanguage=$_SESSION['deleted_flash'];
    unset($_SESSION['deleted_flash']);
    if (is_string($flashLanguage) && isset($copy[$flashLanguage]['deleted'])) {
        $deletedMessage=$copy[$flashLanguage]['deleted'];
    }
}
?>
<?php
// Pages without own search texts (unknown poll, invalid address) only carry the brand.
$isStart=$pollId===''&&$infoPage===''&&!$invalidPage;
$titleKey=$poll?'':($infoPage!==''?$infoPage.'Title':($isStart?'pageTitle':'brand'));
$descriptionKey=$poll?'shareText':($infoPage==='faq'||$infoPage==='about'?$infoPage.'Description':($isStart?'homeDescription':'lead'));
$titlePrefix=$staging?'[STAGING] ':'';
// Link previews in messengers. The address never contains the request's query, so a management token cannot end up in it.
$siteUrl=rtrim(current_url($staging),'/');
$shareUrl=$siteUrl.($poll?poll_path($pollId):page_url($infoPage,$language));
// Only pages meant for search engines name the addresses of both languages. `/` leads to the visitor's language.
$languageUrls=[];
if ($robots==='' && $pollId==='' && in_array($infoPage,['','about','faq'],true) && $_SERVER['REQUEST_METHOD']!=='POST' && (http_response_code()?:200)===200) {
    foreach (['de','en'] as $code) $languageUrls[$code]=$siteUrl.page_url($infoPage,$code);
    $languageUrls['x-default']=$infoPage===''?$siteUrl.'/':$languageUrls['de'];
}
$shareTitle=$poll?($staging?'[STAGING] ':'').$poll['title']:$titlePrefix.$t[$titleKey];
$shareText=$t[$descriptionKey];
?>
<!doctype html>
<html lang="<?=h($language)?>" data-theme="system"<?=$titleKey!==''?' data-title-key="'.h($titleKey).'" data-title-prefix="'.h($titlePrefix).'"':''?> data-description-key="<?=h($descriptionKey)?>">
<head>
<meta charset="utf-8"><?php if($infoPage==='imprint'||$infoPage==='privacy'): ?><meta name="robots" content="noindex"><?php endif; ?><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=h($poll?($staging?'[STAGING] ':'').$poll['title'].' · NoxPoll':$titlePrefix.$t[$titleKey])?></title>
<meta name="description" content="<?=h($shareText)?>"><meta property="og:type" content="website"><meta property="og:site_name" content="NoxPoll"><meta property="og:title" content="<?=h($shareTitle)?>"><meta property="og:description" content="<?=h($shareText)?>"><meta property="og:url" content="<?=h($shareUrl)?>"><meta property="og:image" content="<?=h($siteUrl)?>/assets/share.png?v=2"><meta property="og:image:type" content="image/png"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:alt" content="NoxPoll"><meta name="twitter:card" content="summary_large_image">
<?php if($languageUrls): ?><link rel="canonical" href="<?=h($languageUrls[$language])?>"><link rel="alternate" hreflang="de" href="<?=h($languageUrls['de'])?>"><link rel="alternate" hreflang="en" href="<?=h($languageUrls['en'])?>"><link rel="alternate" hreflang="x-default" href="<?=h($languageUrls['x-default'])?>">
<?php endif; ?>
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml"><link rel="icon" href="/assets/favicon-32.png" type="image/png" sizes="32x32"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"><link rel="stylesheet" href="/assets/styles.css"><script defer src="/assets/app.js"></script><?php if($poll): ?><script defer src="/assets/rank.js"></script><script defer src="/assets/poll.js"></script><?php endif; ?>
</head>
<body data-lang="<?=h($language)?>"<?=$isHost&&$poll?' class="has-manage"':''?>>
<a class="skip" href="#main"<?=ti('skip')?>><?=h($t['skip'])?></a>
<header class="header"><a href="<?=h($homeUrl)?>" data-lang-href class="brand" aria-label="<?=h($t['homeLabel'])?>" data-i18n-attr="aria-label:homeLabel"><span class="brand-icon" aria-hidden="true"><svg viewBox="0 0 72 72" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round"><rect x="7" y="12" width="58" height="53" rx="9"/><path d="M8 26H64M21 6V17M51 6V17"/><path stroke="var(--yes)" d="M15 54V49M21 54V42M27 54V35"/><path stroke-width="6" stroke-linejoin="round" d="M34 45L42 53L55 37"/></svg></span>NoxPoll<span class="brand-dot">.</span></a><div class="nav">
<a class="nav-new" href="<?=h($homeUrl)?>" data-lang-href<?=ti('new')?>><?=h($t['new'])?></a>
<?php if($isHost && $poll): ?><button type="button" class="icon-btn manage-button" data-open-manage aria-haspopup="dialog" aria-expanded="false" aria-controls="manage-drawer" aria-label="<?=h($t['manageShort'])?>" title="<?=h($t['manageShort'])?>" data-i18n-attr="aria-label:manageShort;title:manageShort" hidden><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h9m4 0h3M4 17h3m4 0h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/></svg></button><?php endif; ?>
<div class="menu-wrap">
<button id="menu-button" class="icon-btn" aria-expanded="false" aria-controls="menu" aria-label="<?=h($t['menuToggle'])?>" data-i18n-attr="aria-label:menuToggle"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
<div id="menu" class="menu" hidden>
<a class="menu-new" href="<?=h($homeUrl)?>" data-lang-href><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><span<?=ti('menuNew')?>><?=h($t['menuNew'])?></span></a>
<div class="menu-groups">
<div class="menu-group" role="group" aria-labelledby="menu-language-label">
<div class="menu-label" id="menu-language-label"<?=ti('menuLanguage')?>><?=h($t['menuLanguage'])?></div>
<div class="menu-row">
<a href="<?=h($deLanguageUrl)?>" lang="de" aria-label="<?=h($t['languageDe'])?>" title="<?=h($t['languageDe'])?>"<?=$language==='de'?' class="active" aria-current="true"':''?> data-language-option="de" data-i18n-attr="aria-label:languageDe;title:languageDe">DE</a>
<a href="<?=h($enLanguageUrl)?>" lang="en" aria-label="<?=h($t['languageEn'])?>" title="<?=h($t['languageEn'])?>"<?=$language==='en'?' class="active" aria-current="true"':''?> data-language-option="en" data-i18n-attr="aria-label:languageEn;title:languageEn">EN</a>
</div>
</div>
<div class="menu-group" role="group" aria-labelledby="menu-theme-label">
<div class="menu-label" id="menu-theme-label"<?=ti('menuAppearance')?>><?=h($t['menuAppearance'])?></div>
<div class="menu-row">
<button type="button" data-theme-option="light" aria-pressed="false" aria-label="<?=h($t['themeLight'])?>" title="<?=h($t['themeLight'])?>" data-i18n-attr="aria-label:themeLight;title:themeLight"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3.5"/><path d="M12 2v2m0 16v2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M2 12h2m16 0h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg></button>
<button type="button" data-theme-option="dark" aria-pressed="false" aria-label="<?=h($t['themeDark'])?>" title="<?=h($t['themeDark'])?>" data-i18n-attr="aria-label:themeDark;title:themeDark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.5 15.1A8.5 8.5 0 0 1 8.9 3.5 8.5 8.5 0 1 0 20.5 15.1Z"/></svg></button>
<button type="button" data-theme-option="system" aria-pressed="false" aria-label="<?=h($t['themeSystem'])?>" title="<?=h($t['themeSystem'])?>" data-i18n-attr="aria-label:themeSystem;title:themeSystem"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="13" rx="2"/><path d="M8 21h8m-4-4v4"/></svg></button>
</div>
</div>
</div>
<div class="menu-status" id="menu-status" role="status" aria-live="polite"></div>
<nav class="menu-info" aria-label="<?=h($t['menuInformation'])?>" data-i18n-attr="aria-label:menuInformation">
<a href="<?=h($aboutUrl)?>" data-lang-href<?=ti('menuAbout')?><?=$infoPage==='about'?' aria-current="page"':''?>><?=h($t['menuAbout'])?></a>
<a href="<?=h($faqUrl)?>" data-lang-href<?=ti('menuFaq')?><?=$infoPage==='faq'?' aria-current="page"':''?>><?=h($t['menuFaq'])?></a>
<a href="<?=h($imprintUrl)?>" data-lang-href<?=ti('menuImprint')?><?=$infoPage==='imprint'?' aria-current="page"':''?>><?=h($t['menuImprint'])?></a>
<a href="<?=h($privacyUrl)?>" data-lang-href<?=ti('menuPrivacy')?><?=$infoPage==='privacy'?' aria-current="page"':''?>><?=h($t['menuPrivacy'])?></a>
</nav>
</div>
</div>
</div>
</header>
<?php if($staging): ?><div class="staging-notice"><strong>STAGING</strong> · <span<?=ti('stagingNotice')?>><?=h($t['stagingNotice'])?></span></div><?php endif; ?>
<?php $backArrow='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5m6-6-6 6 6 6"/></svg>'; ?>
<main id="main" class="<?=$infoPage!==''?'info-main':'main'.($wide?' wide':'')?>">
<?php if($error): ?><div role="alert" class="alert"<?=$errorKey!==''?ti($errorKey):''?>><?=h($error)?></div><?php endif; ?>
<?php if($infoPage!==''): $back=is_array($_SESSION['back']??null)?$_SESSION['back']:null; $backKey=$back===null?'backToHome':(($back['kind']??'poll')==='create'?'backToCreate':'backToPoll'); ?>
<div class="info-return"><a id="back-link" href="<?=h(isset($back['url'])&&$back['kind']==='poll'?$back['url'].'?lang='.$language:$homeUrl)?>" data-lang-href><?=$backArrow?><span<?=ti($backKey)?>><?=h($t[$backKey])?></span></a></div>
<article class="info-article" lang="<?=$language?>"><?=info_article($infoPage,$language)?></article>
<?php elseif($invalidPage): ?><section class="surface center"><h1<?=ti('notFound')?>><?=h($t['notFound'])?></h1><a href="<?=h($homeUrl)?>" data-lang-href class="primary link-btn"<?=ti('back')?>><?=h($t['back'])?></a></section>
<?php elseif(!$pollId): ?>
<?php if($deletedMessage!==null): ?><div class="success" role="status"<?=ti('deleted')?>><?=h($deletedMessage)?></div><?php endif; ?>
<p class="back-row create-back"><a class="secondary link-btn" id="back-link" href="<?=h($homeUrl)?>" data-lang-href hidden><?=$backArrow?><span<?=ti('backToPoll')?>><?=h($t['backToPoll'])?></span></a></p>
<section class="hero" lang="en"><p class="slogan">Great minds think alike.</p><p>Calendars don’t.</p></section>
<form method="post" id="create-form" class="surface create"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="create"><input type="hidden" name="settings" value="1"><input type="hidden" name="today" value=""><input type="hidden" name="time_zone" value=""><input type="hidden" name="dates" id="date-values" value="[]"><input type="hidden" name="online_days" id="online-values" value="[]">
<div class="create-lead"><h1<?=ti('heroTitle')?>><?=h($t['heroTitle'])?></h1> <p<?=ti('lead')?>><?=h($t['lead'])?></p></div>
<section class="create-col" aria-labelledby="create-what"><h2 id="create-what"><span class="num" id="step-what" data-number="1">1</span><span<?=ti('title')?>><?=h($t['title'])?></span></h2>
<input class="quiet title-field" id="title" name="title" required maxlength="110" placeholder="<?=h($t['titlePlaceholder'])?>" aria-labelledby="create-what" data-i18n-attr="placeholder:titlePlaceholder">
<textarea class="quiet" id="description" name="description" rows="2" maxlength="800" placeholder="<?=h($t['description'])?>" aria-label="<?=h($t['description'])?>" data-i18n-attr="placeholder:description;aria-label:description"></textarea>
<input class="quiet" id="location" name="location" maxlength="160" placeholder="<?=h($t['location'])?>" aria-label="<?=h($t['location'])?>" data-i18n-attr="placeholder:location;aria-label:location">
<label class="switch"><input type="checkbox" role="switch" name="allow_maybe" checked> <span<?=ti('allowMaybe')?>><?=h($t['allowMaybe'])?></span></label>
<label class="switch"><input type="checkbox" role="switch" name="allow_online" id="allow-online"> <span<?=ti('allowOnline')?>><?=h($t['allowOnline'])?></span></label>
<div class="sub-option" id="prefer-row"><label class="switch"><input type="checkbox" role="switch" name="prefer_onsite"> <span<?=ti('preferOnsite')?>><?=h($t['preferOnsite'])?></span></label><button type="button" class="info-button" id="prefer-info" aria-expanded="false" aria-controls="prefer-help" aria-label="<?=h($t['preferInfo'])?>" data-i18n-attr="aria-label:preferInfo">i</button></div>
<p class="help" id="prefer-help" hidden<?=ti('preferHelp')?>><?=h($t['preferHelp'])?></p>
<label class="switch"><input type="checkbox" role="switch" name="allow_times" id="use-times"> <span<?=ti('allowTimes')?>><?=h($t['allowTimes'])?></span></label>
<p class="retention-note"><span<?=ti('retentionNote')?>><?=h($t['retentionNote'])?></span> <a<?=ti('learnMore')?> href="<?=h($faqUrl.'#retention')?>" data-lang-href><?=h($t['learnMore'])?></a></p></section>
<section class="create-col" aria-labelledby="create-when"><h2 id="create-when"><span class="num" id="step-when" data-number="2">2</span><span<?=ti('dates')?>><?=h($t['dates'])?></span></h2>
<div class="cal-head"><button type="button" class="cal-nav" id="cal-prev" aria-label="<?=h($t['prev'])?>" data-i18n-attr="aria-label:prev">‹</button><h3 id="cal-month" aria-live="polite"></h3><button type="button" class="cal-nav" id="cal-next" aria-label="<?=h($t['next'])?>" data-i18n-attr="aria-label:next">›</button><button type="button" class="cal-today" id="cal-today" disabled<?=ti('todayButton')?>><?=h($t['todayButton'])?></button></div>
<div class="calendar-grid" id="calendar-grid" role="group" aria-label="<?=h($t['dates'])?>" data-i18n-attr="aria-label:dates"></div>
<p class="tip"><span<?=ti('pickHint')?>><?=h($t['pickHint'])?></span> <span<?=ti('netHint')?>><?=h($t['netHint'])?></span></p>
<div class="times-block" id="times-block" role="group" aria-labelledby="times-title" hidden><h3 id="times-title"<?=ti('timesTitle')?>><?=h($t['timesTitle'])?></h3><div class="time-list" id="common-times"></div><div id="common-editor"></div><p class="tip"><span<?=ti('timeTip')?>><?=h($t['timeTip'])?></span> <span id="time-zone-tip"></span></p></div>
<div class="picked"><h3 class="sr-only"><span<?=ti('picked')?>><?=h($t['picked'])?></span> <span id="selected-count">0</span></h3><p id="empty-dates" class="tip"<?=ti('noDates')?>><?=h($t['noDates'])?></p><div id="selected-dates"></div></div></section>
<div class="create-footer"><p id="create-status" role="status"></p><button class="primary" type="submit" id="create-button" disabled><span<?=ti('formCreate')?>><?=h($t['formCreate'])?></span> <span aria-hidden="true">→</span></button></div></form>
<div class="intro">
<section aria-labelledby="intro-steps"><h2 id="intro-steps"<?=ti('introSteps')?>><?=h($t['introSteps'])?></h2><ol class="intro-steps">
<?php foreach([1,2,3] as $n): ?><li><h3<?=ti("introStep$n")?>><?=h($t["introStep$n"])?></h3><p<?=ti("introStep{$n}Text")?>><?=h($t["introStep{$n}Text"])?></p></li>
<?php endforeach; ?></ol></section>
<section aria-labelledby="intro-good"><h2 id="intro-good"<?=ti('introGood')?>><?=h($t['introGood'])?></h2><ul>
<?php foreach([1,2,3,4] as $n): ?><li<?=ti("introGood$n")?>><?=h($t["introGood$n"])?></li>
<?php endforeach; ?></ul></section>
<section aria-labelledby="intro-faq"><h2 id="intro-faq"<?=ti('introFaq')?>><?=h($t['introFaq'])?></h2>
<?php foreach([1,2,3,4] as $n): ?><details><summary<?=ti("introAsk$n")?>><?=h($t["introAsk$n"])?></summary><p<?=ti("introAnswer$n")?>><?=h($t["introAnswer$n"])?></p></details>
<?php endforeach; ?><a class="intro-more" href="<?=h($faqUrl)?>" data-lang-href<?=ti('introMore')?>><?=h($t['introMore'])?></a></section>
</div>
<?php elseif($storageUnavailable): ?><section class="surface center"><h1<?=ti('storageUnavailable')?>><?=h($t['storageUnavailable'])?></h1><a href="<?=h($homeUrl)?>" data-lang-href class="primary link-btn"<?=ti('back')?>><?=h($t['back'])?></a></section>
<?php elseif($expiredHost): ?><section class="surface center"><h1<?=ti('delete')?>><?=h($t['delete'])?></h1><p class="alert"<?=ti('deleteWarning')?>><?=h($t['deleteWarning'])?></p><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="delete"><div class="fields"><label for="delete-confirmation"<?=ti('deleteType')?>><?=h($t['deleteType'])?></label><input id="delete-confirmation" name="confirmation" required pattern="DELETE" autocomplete="off"></div><button type="submit" class="secondary"<?=ti('deleteConfirm')?>><?=h($t['deleteConfirm'])?></button></form></section>
<?php elseif(!$poll): ?><section class="surface center"><h1<?=ti('notFound')?>><?=h($t['notFound'])?></h1><a href="<?=h($homeUrl)?>" data-lang-href class="primary link-btn"<?=ti('back')?>><?=h($t['back'])?></a></section>
<?php else: ?>
<div class="poll-heading"><div class="poll-intro"><div class="poll-title-row"><h1><?=h($poll['title'])?></h1><div class="meta"><?php if($settings['location']!==''): ?><span>⌖ <?=h($settings['location'])?></span><?php endif; ?><span>▦ <span data-count="<?=count($poll['dates'])?>" data-forms="daysCount"><?=h(counted(count($poll['dates']),$t['daysCount']))?></span></span><span>◎ <span data-count="<?=count($poll['voters'])?>" data-forms="people"><?=h(counted(count($poll['voters']),$t['people']))?></span></span></div></div><?php if($poll['description']): ?><p><?=nl2br(h($poll['description']))?></p><?php endif; ?></div>
<?php $participantUrl=rtrim(current_url($staging),'/').poll_path($pollId); $hostUrl=$isHost?rtrim(current_url($staging),'/').poll_url($pollId,['manage'=>$manage]):''; ?>
<div class="poll-tools"><?php if(isset($_GET['edited']) && $isHost && $error==='' && $_SERVER['REQUEST_METHOD']==='GET'): ?><p class="saved-note edited-note" role="status">✓ <span<?=ti('changesSaved')?>><?=h($t['changesSaved'])?></span></p><?php endif; ?><?php if(isset($_GET['created']) && $isHost): ?><a class="created-hint" href="#manage-drawer" data-open-manage><span>✓ <span<?=ti('createdState')?>><?=h($t['createdState'])?></span></span> <strong><span<?=ti('saveHostHint')?>><?=h($t['saveHostHint'])?></span> →</strong></a><?php endif; ?>
<details class="copy-link main-action"><summary><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8.6 10.8 6.8-3.9M8.6 13.2l6.8 3.9" fill="none" stroke="currentColor" stroke-width="2"/><g fill="currentColor"><circle cx="6" cy="12" r="3"/><circle cx="18" cy="5.5" r="3"/><circle cx="18" cy="18.5" r="3"/></g></svg><span class="copy-label"<?=ti('copyLink')?>><?=h($t['copyLink'])?></span><span class="share-label sr-only"<?=ti('shareLink')?>><?=h($t['shareLink'])?></span></summary><input readonly value="<?=h($participantUrl)?>" aria-label="<?=h($t['participant'])?>" data-i18n-attr="aria-label:participant"></details>
</div></div>
<?php $favourite=$ranking['winners'][0]??null; render_verdict($poll,$settings,$ranking??['ranked'=>[],'winners'=>[]],$t); ?>
<div class="board<?=$settings['allowOnline']?' with-online':''?><?=$timed?' with-times':''?><?=$poll['closed']?' is-closed':''?>">
<section class="surface votes" aria-labelledby="vote-title"><div class="card-head"><h2 id="vote-title" class="invite"><span aria-hidden="true">✎</span> <span<?=ti($poll['closed']?'closed':'voteNow')?>><?=h($poll['closed']?$t['closed']:$t['voteNow'])?></span></h2><?php if($showSaved): $savedKey=$participantCode!==null?'savedShort':'saved'; ?><p class="saved-note" role="status">✓ <span<?=ti($savedKey)?>><?=h($t[$savedKey])?></span></p><?php endif; ?><?php if($showWithdrawn): ?><p class="saved-note" role="status">✓ <span<?=ti('withdrawDone')?>><?=h($t['withdrawDone'])?></span></p><?php endif; ?></div>
<?php if($participantCode!==null && $showSaved) render_own_code($participantCode,true,$t); ?>
<?php if($announceCode): ?><dialog class="code-dialog" id="code-dialog" aria-labelledby="code-dialog-title" aria-describedby="code-dialog-help"><p class="saved-note">✓ <span<?=ti('savedShort')?>><?=h($t['savedShort'])?></span></p><h2 id="code-dialog-title"<?=ti('codeLabel')?>><?=h($t['codeLabel'])?></h2><div class="code-dialog-code"><input readonly translate="no" value="<?=h($participantCode)?>" aria-labelledby="code-dialog-title"><button type="button" class="copy-btn primary" autofocus><span class="copy-icon" aria-hidden="true">⧉</span> <span<?=ti('copy')?>><?=h($t['copy'])?></span></button></div><p id="code-dialog-help"<?=ti('codeHelp')?>><?=h($t['codeHelp'])?></p><form method="dialog"><button type="submit" class="secondary"<?=ti('closeDrawer')?>><?=h($t['closeDrawer'])?></button></form></dialog><?php endif; ?>
<?php if($canEnterCode=$existing===null && !$poll['closed'] && $poll['voters']): ?><form method="post" id="code-form"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="code"></form><?php endif; ?>
<?php if(!$poll['closed']): ?>
<form method="post" id="vote-form"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="vote">
<div class="draft-offer" id="draft-offer" role="status" hidden><span<?=ti('draftFound')?>><?=h($t['draftFound'])?></span> <button type="button" class="link-button" id="draft-restore"<?=ti('draftRestore')?>><?=h($t['draftRestore'])?></button> <button type="button" class="link-button" id="draft-discard"<?=ti('draftDiscard')?>><?=h($t['draftDiscard'])?></button></div>
<div class="name-row"><input id="name" name="name" maxlength="60" required placeholder="<?=h($t['name'])?>" aria-label="<?=h($t['name'])?>" value="<?=h($existing['name']??'')?>" data-i18n-attr="placeholder:name;aria-label:name"><?php if($canEnterCode): $codeFailed=$_SERVER['REQUEST_METHOD']==='POST'&&$error!==''&&($_POST['action']??'')==='code'; ?><details class="enter-code"<?=$codeFailed?' open':''?>><summary<?=ti('codeEnter')?>><?=h($t['codeEnter'])?></summary><div><input form="code-form" name="code" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="XXXX-YYYY" aria-label="<?=h($t['codeField'])?>" data-i18n-attr="aria-label:codeField" value="<?=h($codeFailed&&is_string($_POST['code']??null)?$_POST['code']:'')?>"><button form="code-form" type="submit" class="secondary"<?=ti('codeOpen')?>><?=h($t['codeOpen'])?></button></div></details><?php endif; ?><div class="segmented" id="views" role="group" aria-label="<?=h($t['view'])?>" data-i18n-attr="aria-label:view" hidden><button type="button" data-view="date" aria-pressed="true"<?=ti('viewDate')?>><?=h($t['viewDate'])?></button><button type="button" data-view="best" aria-pressed="false"<?=ti('viewBest')?>><?=h($t['viewBest'])?></button><button type="button" data-view="cal" aria-pressed="false"<?=ti('viewCal')?>><?=h($t['viewCal'])?></button></div></div>
<?php if($timed): ?><p class="zone-note" id="zone-note" hidden></p><?php endif; ?><div class="answer-head" aria-hidden="true"><b><span<?=ti('yourAnswer')?>><?=h($t['yourAnswer'])?></span> →</b><div><span<?=ti('yes')?>><?=h($t['yes'])?></span><?php if($settings['allowMaybe']): ?><span<?=ti('laneIfNeeded')?>><?=h($t['laneIfNeeded'])?></span><?php endif; ?><span<?=ti('no')?>><?=h($t['no'])?></span><?php if($settings['allowOnline']||$settings['onlineDays']): ?><span class="online-label"<?=ti('online')?>><?=h($t['online'])?></span><?php endif; ?></div></div>
<div id="vote-rows">
<?php $signs=['yes'=>'✓','maybe'=>'?','no'=>'×']; $kinds=$settings['allowMaybe']?['yes','maybe','no']:['yes','no'];
$days=array_column($ranking['ranked']??[],null,'date'); $perDay=array_count_values(array_map('date_day',$poll['dates'])); $head='';
foreach($poll['dates'] as $date):
// A day with several times gets a heading; its buttons answer all times of the day at once and need JavaScript.
if($timed && $perDay[date_day($date)]>1 && $head!==date_day($date)): $head=date_day($date); ?>
<div class="day-head" data-group="<?=h($head)?>" role="group"><b data-short-date="<?=h($head)?>"><?=h(date_short($head,$t))?></b></div>
<?php endif; $day=$days[$date]; $net=$day['net']; $own=$existing['votes'][$date]??''; $ownOnline=$net||in_array($date,$existing['online']??[],true); ?>
<fieldset class="vote-row<?=$net?' net':''?><?=$date===$favourite&&count($poll['voters'])?' best':''?><?=$timed&&$perDay[date_day($date)]===1?' flat':''?>" data-day="<?=h($date)?>"><legend class="sr-only" data-date="<?=h($date)?>"><?=h(date_label($date,$t,$timed))?></legend><span class="row-date"><?php if($timed): ?><span class="d" data-short-date="<?=h(date_day($date))?>"><?=h(date_short($date,$t))?></span><span class="t" data-time="<?=h(date_time($date))?>"><?=h(time_text(date_time($date),$t))?></span><?php else: ?><span data-short-date="<?=h($date)?>"><?=h(date_short($date,$t))?></span><?php endif; ?><?php if($net): ?> <span title="<?=h($t['netDay'])?>" data-i18n-attr="title:netDay">○</span><?php endif; ?></span><span class="bar" aria-hidden="true"></span><span class="count" data-count-for="<?=h($date)?>"><?=$day['can'].'/'.$day['total']?></span><span class="answers">
<?php foreach($kinds as $kind): ?><label class="answer <?=$kind?>"><input aria-label="<?=h(date_label($date,$t,$timed).' · '.$t[$kind])?>" data-date="<?=h($date)?>" data-date-attr="aria-label" data-date-suffix="<?=$kind?>" type="radio" name="vote[<?=h($date)?>]" value="<?=$kind?>" <?=$own===$kind?'checked':''?> required><span aria-hidden="true"><?=$signs[$kind]?></span></label><?php endforeach; ?>
<?php if($net): ?><label class="answer online fixed" title="<?=h($t['netDay'])?>" data-i18n-attr="title:netDay"><input type="checkbox" checked disabled aria-label="<?=h(date_label($date,$t,$timed).' · '.$t['onlyOnline'])?>" data-date="<?=h($date)?>" data-date-attr="aria-label" data-date-suffix="onlyOnline"><span aria-hidden="true">○</span></label><?php elseif($settings['allowOnline']): ?><label class="answer online" title="<?=h($t['onlyOnline'])?>" data-i18n-attr="title:onlyOnline"><input type="checkbox" name="online[<?=h($date)?>]" value="1" aria-label="<?=h(date_label($date,$t,$timed).' · '.$t['onlyOnline'])?>" data-date="<?=h($date)?>" data-date-attr="aria-label" data-date-suffix="onlyOnline" <?=$own!==''&&$own!=='no'&&$ownOnline?'checked':''?>><span aria-hidden="true">○</span></label><?php elseif($settings['onlineDays']): ?><span class="answer spacer"></span><?php endif; ?>
</span></fieldset>
<?php endforeach; ?>
</div>
<div id="vote-calendar" hidden></div>
<div class="vote-footer"><input id="comment" name="comment" maxlength="200" placeholder="<?=h($t['commentPlaceholder'])?>" aria-label="<?=h($t['comment'])?>" value="<?=h($existing['comment']??'')?>" data-i18n-attr="placeholder:commentPlaceholder;aria-label:comment"><button type="button" id="fill-no" class="fill-no" hidden></button><button type="submit" class="primary" id="save-button"><span<?=ti($existing?'update':'save')?>><?=h($existing?$t['update']:$t['save'])?></span></button></div></form>
<?php if($participantCode!==null && !$showSaved) render_own_code($participantCode,false,$t); ?>
<?php if($existing!==null): $pair=$participantCode!==null && !$showSaved; ?><div class="own-actions<?=$pair?' pair':''?>"><?php if($pair): ?><details name="own-action"><summary<?=ti('codeWhy')?>><?=h($t['codeWhy'])?></summary><p<?=ti('codeHelp')?>><?=h($t['codeHelp'])?></p></details><?php endif; ?><details class="withdraw" name="own-action"><summary<?=ti('withdraw')?>><?=h($t['withdraw'])?></summary><p<?=ti('withdrawWarning')?>><?=h($t['withdrawWarning'])?></p><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="withdraw"><button type="submit" class="secondary"<?=ti('withdrawConfirm')?>><?=h($t['withdrawConfirm'])?></button></form></details></div><?php endif; ?>
<?php if($existing!==null && !$isHost): ?><p class="own-poll"><a href="<?=h($homeUrl)?>" data-lang-href<?=ti('ownPoll')?>><?=h($t['ownPoll'])?></a></p><?php endif; ?>
<p class="visibility-notice" data-i18n="visibilityNotice"><?=h($t['visibilityNotice'])?></p>
<?php elseif($timed): ?><p class="zone-note" id="zone-note" hidden></p>
<?php endif; ?></section>
<section class="surface results" aria-labelledby="results-title"><div class="card-head"><h2 id="results-title"<?=ti('whoWhen')?>><?=h($t['whoWhen'])?></h2><?php if($isHost): ?><p id="must-hint" hidden<?=ti('mustHint')?>><?=h($t['mustHint'])?></p><?php endif; ?></div>
<?php if(count($poll['voters'])===0): ?><p class="muted" id="no-votes"<?=ti('none')?>><?=h($t['none'])?></p><?php endif; ?>
<div class="matrix-scroll" id="matrix" role="region" aria-label="<?=h($t['whoWhen'])?>" tabindex="0" data-i18n-attr="aria-label:whoWhen"<?=count($poll['voters'])===0?' hidden':''?>><?php if(count($poll['voters'])): ?><table class="results-matrix"><caption class="sr-only"><span<?=ti('results')?>><?=h($t['results'])?></span> — <?=h($poll['title'])?></caption><thead><tr><th scope="col"<?=ti('participants')?>><?=h($t['participants'])?></th><?php foreach($poll['dates'] as $date): ?><th scope="col" data-short-date="<?=h($date)?>"<?=$date===$favourite?' class="win"':''?>><?=h(date_short($date,$t,$timed))?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($poll['voters'] as $voter): ?><tr><th scope="row"><?=h($voter['name'])?></th><?php foreach($poll['dates'] as $date): $kind=answer_kind($voter,$date,$settings); ?><td<?=$date===$favourite?' class="win"':''?>><span class="tile <?=h($kind)?>"><span aria-hidden="true"><?=NOXPOLL_SIGNS[$kind]?></span><span class="sr-only"<?=ti(NOXPOLL_KIND_KEYS[$kind])?>><?=h($t[NOXPOLL_KIND_KEYS[$kind]])?></span></span></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table><?php endif; ?></div>
<div class="comments" id="comments"><?php foreach($poll['voters'] as $voter): if(($voter['comment']??'')!==''): ?><p><b><?=h($voter['name'])?></b> <?=h($voter['comment'])?></p><?php endif; endforeach; ?></div><?php if(($withdrawn=withdrawn_count($poll))>0): ?><p class="withdrawn-note" data-count="<?=$withdrawn?>" data-forms="withdrawnCount"><?=h(counted($withdrawn,$t['withdrawnCount']))?></p><?php endif; ?></section>
</div>
<p class="poll-retention"><span<?=ti('retentionNote')?>><?=h($t['retentionNote'])?></span> <a class="retention-info-link" href="<?=h($faqUrl.'#retention')?>" data-lang-href aria-label="<?=h($t['retentionLink'])?>" data-i18n-attr="aria-label:retentionLink"<?=ti('retentionLink')?>><?=h($t['retentionLink'])?></a></p>
<?php if($isHost): $icon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h9m4 0h3M4 17h3m4 0h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/></svg>'; ?>
<button type="button" class="manage-tab" data-open-manage aria-haspopup="dialog" aria-expanded="false" aria-controls="manage-drawer" hidden><?=$icon?><span<?=ti('manageShort')?>><?=h($t['manageShort'])?></span></button>
<div class="manage-drawer" id="manage-drawer"<?=$_SERVER['REQUEST_METHOD']==='POST'&&$error!==''&&in_array($_POST['action']??'',['close','delete','edit'],true)?' data-open="1"':''?>><div class="manage-scrim"></div><section class="manage-panel" aria-labelledby="manage-heading">
<div class="manage-head"><h2 id="manage-heading"><?=$icon?> <span<?=ti('manageLabel')?>><?=h($t['manageLabel'])?></span></h2><button type="button" class="manage-close" aria-label="<?=h($t['closeDrawer'])?>" data-i18n-attr="aria-label:closeDrawer" hidden>×</button></div>
<?php if($error!==''): ?><p class="alert manage-error" role="alert"<?=$errorKey!==''?ti($errorKey):''?>><?=h($error)?></p><?php endif; ?>
<section class="host-links"><label<?=ti('manage')?> for="host-url"><?=h($t['manage'])?></label><p class="keep-safe"<?=ti('saveLinks')?>><?=h($t['saveLinks'])?></p><div class="share-row"><input readonly value="<?=h($hostUrl)?>" id="host-url" data-copy-source><button type="button" class="copy-btn"><span class="copy-icon" aria-hidden="true">⧉</span> <span<?=ti('copy')?>><?=h($t['copy'])?></span></button></div><a class="minor-link" href="<?=h(poll_url($pollId))?>"><span<?=ti('openPoll')?>><?=h($t['openPoll'])?></span> →</a></section>
<?php $editFailed=$_SERVER['REQUEST_METHOD']==='POST'&&$error!==''&&($_POST['action']??'')==='edit';
$field=static fn(string $name, string $stored): string => $editFailed&&is_string($_POST[$name]??null)?$_POST[$name]:$stored; ?>
<details class="edit-poll"<?=$editFailed?' open':''?>><summary<?=ti('editDetails')?>><?=h($t['editDetails'])?></summary><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="edit">
<div class="fields"><label for="edit-title"<?=ti('title')?>><?=h($t['title'])?></label><input id="edit-title" name="title" required maxlength="110" value="<?=h($field('title',$poll['title']))?>">
<label for="edit-description"<?=ti('description')?>><?=h($t['description'])?></label><textarea id="edit-description" name="description" rows="3" maxlength="800"><?=h($field('description',$poll['description']))?></textarea>
<label for="edit-location"<?=ti('location')?>><?=h($t['location'])?></label><input id="edit-location" name="location" maxlength="160" value="<?=h($field('location',$settings['location']))?>"></div>
<button type="submit" class="primary"<?=ti('saveChanges')?>><?=h($t['saveChanges'])?></button></form></details>
<form method="post" class="manage-state"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="close"><input type="hidden" name="closed" value="<?=$poll['closed']?'0':'1'?>"><button type="submit" class="secondary"<?=ti($poll['closed']?'reopen':'close')?>><?=h($poll['closed']?$t['reopen']:$t['close'])?></button></form>
<details class="delete-poll"<?=$_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='delete'?' open':''?>><summary<?=ti('delete')?>><?=h($t['delete'])?></summary><p class="alert"<?=ti('deleteWarning')?>><?=h($t['deleteWarning'])?></p><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="delete"><div class="fields"><label for="delete-confirmation"<?=ti('deleteType')?>><?=h($t['deleteType'])?></label><input id="delete-confirmation" name="confirmation" required pattern="DELETE" autocomplete="off"></div><button type="submit" class="secondary"<?=ti('deleteConfirm')?>><?=h($t['deleteConfirm'])?></button></form></details>
</section></div>
<?php endif; ?>
<script type="application/json" id="poll-data"><?=poll_data($poll,$settings,$existing,(bool)$showSaved,(bool)$isHost)?></script>
<?php endif; ?></main>
<?php if($infoPage!==''): ?><nav class="info-links" aria-label="<?=h($t['menuInformation'])?>" data-i18n-attr="aria-label:menuInformation">
<?php foreach(['about'=>['menuAbout',$aboutUrl],'faq'=>['menuFaq',$faqUrl],'imprint'=>['menuImprint',$imprintUrl],'privacy'=>['menuPrivacy',$privacyUrl]] as $page=>[$key,$url]): ?><a href="<?=h($url)?>" data-lang-href<?=ti($key)?><?=$infoPage===$page?' aria-current="page"':''?>><?=h($t[$key])?></a>
<?php endforeach; ?></nav><?php endif; ?>
<footer class="tbx"><nav class="tbx-tools" aria-label="Toolbox"><span class="tbx-label">Toolbox:</span><a class="tbx-app" href="https://easytimer.at/" target="_blank" rel="noopener noreferrer"><img src="/assets/toolbox-easytimer.ico" alt="" width="14" height="14">easyTimer</a><a class="tbx-app tbx-here" href="<?=h($homeUrl)?>" data-lang-href><img src="/assets/favicon.svg" alt="" width="14" height="14">NoxPoll</a><a class="tbx-app" href="https://planning-poker.at/" target="_blank" rel="noopener noreferrer"><img src="/assets/toolbox-planning-poker.png" alt="" width="14" height="14">Planning Poker</a></nav><div class="tbx-meta"><span>Crafted with <span class="footer-heart" role="img" aria-label="love">&#x2665;&#xFE0E;</span> by <a href="https://rolandseper.at" target="_blank" rel="noopener noreferrer">Roland B. Seper</a> | <a href="https://rbsnet.at" target="_blank" rel="noopener noreferrer">rbsnet.at</a> © <?=(new DateTimeImmutable('now',new DateTimeZone('Europe/Vienna')))->format('Y')?></span><span class="tbx-legal"><a href="<?=h($imprintUrl)?>" data-lang-href<?=ti('menuImprint')?>><?=h($t['menuImprint'])?></a><a href="<?=h($privacyUrl)?>" data-lang-href<?=ti('menuPrivacy')?>><?=h($t['menuPrivacy'])?></a></span></div></footer>
<script type="application/json" id="ui-dictionary"><?=json_encode(array_intersect_key($t,array_flip(['copy','copied','remove','months','weekdays','shortMonths','shortDays','longDays','languageError','daysCount','answersCount','responses','commentNotes','netDay','allSet','stillOpen','missingTitle','missingDate','costDates','netCount','noDates','leading','tiedMore','closedShort','previewNote','noneFits','canAll','canSome','ofOnline','confirmed','openShort','netResult','cannot','otherwise','and','fillNoOne','fillNoMany','savedState','mustAttend','you','openAnswer','yesOnline','maybeOnline','yes','maybe','no','calHint','keysHint','none','results','participants','save','update','copyLink','shareLink','backToPoll','backToCreate','backToHome','hour','timeRange','timeFrom','timeRangeShort','timeFromShort','noTime','noTimeShort','timeStart','timeEnd','timeAdd','timeZoneTip','timeMore','timeDone','timeReset','timeRemove','allDays','missingTime','plainDays','tooManyDates','timeNoStart','timeOrder','timeTooMany','timeTwice','timePending','allTimes','allTimesShort','allTimesOf','zoneNote','bestSix','bestSixOnly','showAllDates','allDates','moreDates','calTimesHint','bestTime','cities','people','withdrawnCount','newAnswers','liveClosed','liveReopened','liveDeleted','liveOwn','reload'])), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE)?></script>
</body></html>
