<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/store.php';

const NOXPOLL_STAGING_HOST = 'np.rbsnet.at';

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

$staging = staging_enabled();
validate_host($staging);

if (!empty($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > 65536) {
    http_response_code(413);
    header('Content-Type: text/plain');
    exit("Payload Too Large: Request body exceeds 64 KiB limit.\n");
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
    define('NOXPOLL_STAGING_DATA_PATH', $polls);
    session_name('NOXPOLLSTAGINGSESSID');
    $sessionOptions += ['save_handler'=>'files','save_path'=>$sessions,'cookie_domain'=>'','cookie_path'=>'/'];
    if (!@session_start($sessionOptions)) staging_unavailable();
    header('X-Robots-Tag: noindex, nofollow');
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
    if (!is_string($submitted)) throw new DomainException('No dates supplied.');
    $dates = json_decode($submitted,true);
    if (!is_array($dates) || count($dates)<1 || count($dates)>24) throw new DomainException('Please choose 1–24 dates.');
    $unique=[];
    foreach ($dates as $date) {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)) throw new DomainException('Invalid date.');
        [$y,$m,$d]=array_map('intval',explode('-',$date));
        if (!checkdate($m,$d,$y)) throw new DomainException('Invalid calendar date.');
        if ($date < $earliest) throw new PastDateException('Date in the past.');
        $unique[$date]=true;
    }
    $result=array_keys($unique); sort($result); return $result;
}
/** Online-only days must be a subset of the offered dates; anything else is ignored. */
function valid_online_days(mixed $submitted, array $dates): array {
    $days = is_string($submitted) ? json_decode($submitted, true) : null;
    return is_array($days) ? array_values(array_filter($dates, static fn(string $date): bool => in_array($date, $days, true))) : [];
}
function locale(): string { return ($_GET['lang']??$_COOKIE['noxpoll_lang']??'de')==='en'?'en':'de'; }
if (isset($_GET['i18n']) && !in_array($_GET['lang']??null,['de','en'],true)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Unsupported language.\n");
}
$language=locale();
if (isset($_GET['lang'])) setcookie('noxpoll_lang',$language,['expires'=>time()+31536000,'path'=>'/','httponly'=>true,'secure'=>is_https(),'samesite'=>'Lax']);
$copy=[
 'de'=>['brand'=>'NoxPoll','new'=>'Neue Umfrage','pageTitle'=>'Finde einen Termin. Ganz einfach.','lead'=>'Termine auswählen, Link teilen, gemeinsam abstimmen. Ohne Anmeldung.','create'=>'Umfrage erstellen','title'=>'Worum geht es?','titlePlaceholder'=>'Zum Beispiel: Unser nächstes Treffen','description'=>'Beschreibung (optional)','descriptionPlaceholder'=>'Wichtige Infos für die Teilnehmenden','dates'=>'Welche Tage kommen infrage?','picked'=>'Ausgewählte Termine','pickHint'=>'Wähle im Kalender einen oder mehrere Tage aus.','noDates'=>'Noch keine Termine ausgewählt','prev'=>'Vorheriger Monat','next'=>'Nächster Monat','formCreate'=>'Umfrage erstellen','participant'=>'Teilnahme-Link','manage'=>'Privater Verwaltungslink','saveLinks'=>'Bewahre den Verwaltungslink sicher auf. Wer ihn kennt, kann die Umfrage schließen.','copy'=>'Kopieren','copied'=>'Kopiert','openPoll'=>'Zur Abstimmung','back'=>'Neue Umfrage erstellen','name'=>'Dein Name','namePlaceholder'=>'Zum Beispiel: Julia','vote'=>'Deine Verfügbarkeit','yes'=>'Ja','maybe'=>'Wenn nötig','no'=>'Nein','save'=>'Stimmen speichern','update'=>'Antworten aktualisieren','saved'=>'Deine Antworten wurden gespeichert. Du kannst sie hier später ändern, solange du diesen Browser verwendest.','results'=>'Zwischenergebnis','voters'=>'Teilnehmende','participants'=>'Teilnehmende','totals'=>'Gesamt','most'=>'Meiste Zusagen','none'=>'Noch keine Stimmen','change'=>'Deine Stimmen sind auf diesem Gerät wieder aufrufbar.','closed'=>'Diese Umfrage ist geschlossen.','close'=>'Umfrage schließen','reopen'=>'Wieder öffnen','manageLabel'=>'Host-Verwaltung','share'=>'Link teilen','notFound'=>'Die Umfrage wurde nicht gefunden.','error'=>'Das hat leider nicht geklappt.','secret'=>'Privater Host-Zugang','visibilityNotice'=>'Hinweis: Dein Name und deine Antworten sind für alle sichtbar, die den Teilnahme-Link haben. Der Link kann weitergeleitet werden.','months'=>['Jänner','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'],'weekdays'=>['Mo','Di','Mi','Do','Fr','Sa','So'],'how'=>'Jede Person gibt pro Termin an: Ja, Wenn nötig oder Nein.','people'=>['Person','Personen'],'daysCount'=>['Termin','Termine']],
 'en'=>['brand'=>'NoxPoll','new'=>'New poll','pageTitle'=>'Find a date. Without the hassle.','lead'=>'Pick dates, share a link, find a time together. No account needed.','create'=>'Create poll','title'=>'What are you planning?','titlePlaceholder'=>'For example: Our next meetup','description'=>'Description (optional)','descriptionPlaceholder'=>'Anything participants should know','dates'=>'Which dates work?','picked'=>'Selected dates','pickHint'=>'Pick one or more dates in the calendar.','noDates'=>'No dates selected yet','prev'=>'Previous month','next'=>'Next month','formCreate'=>'Create poll','participant'=>'Participant link','manage'=>'Private host link','saveLinks'=>'Keep your host link safe. Anyone with it can close the poll.','copy'=>'Copy','copied'=>'Copied','openPoll'=>'Open poll','name'=>'Your name','namePlaceholder'=>'For example: Julia','vote'=>'Your availability','yes'=>'Yes','maybe'=>'If needed','no'=>'No','save'=>'Save votes','update'=>'Update responses','saved'=>'Your responses were saved. You can edit them later in this browser.','results'=>'Current results','voters'=>'Participants','participants'=>'Participants','totals'=>'Totals','most'=>'Most yes votes','none'=>'No responses yet','change'=>'You can revisit your responses on this device.','closed'=>'This poll is closed.','close'=>'Close poll','reopen'=>'Reopen poll','manageLabel'=>'Host controls','share'=>'Share link','notFound'=>'Poll not found.','back'=>'Create a new poll','error'=>'Something went wrong.','secret'=>'Private host access','visibilityNotice'=>'Notice: Your name and answers will be visible to anyone with the participant link. The link can be forwarded.','months'=>['January','February','March','April','May','June','July','August','September','October','November','December'],'weekdays'=>['Mon','Tue','Wed','Thu','Fri','Sat','Sun'],'how'=>'Each person answers Yes, If needed or No for every date.','people'=>['person','people'],'daysCount'=>['date','dates']]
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
$copy['de'] += [
 'faq'=>'Häufige Fragen','about'=>'Über NoxPoll','retentionNote'=>'Anonyme Umfragen laufen nach 180 Tagen ab; geschlossene Umfragen 30 Tage nach dem Schließen.','learnMore'=>'Mehr erfahren.',
 'retentionLink'=>'Informationen zur Aufbewahrungsdauer','faqTitle'=>'Häufige Fragen','aboutTitle'=>'Über NoxPoll',
 'faqRetentionTitle'=>'Wie lange ist meine Umfrage verfügbar?','faqExpiryOpen'=>'Neue anonyme Umfragen laufen 180 Tage nach ihrer Erstellung ab, solange sie geöffnet sind.','faqExpiryClosed'=>'Wird eine Umfrage geschlossen, läuft sie 30 Tage nach dem Schließen ab.','faqRepeatedClose'=>'Mehrfaches Schließen verlängert die Frist nicht.','faqReopen'=>'Vor Ablauf der ursprünglichen 180 Tage kannst du eine noch zugängliche Umfrage wieder öffnen. Das Wiederöffnen setzt die ursprüngliche Frist nicht zurück.','faqManualDelete'=>'Als Host kannst du deine Umfrage und alle abgegebenen Antworten schon vorher über deinen vertraulichen Verwaltungslink löschen.','faqInaccessible'=>'Mit Ablauf wird die Umfrage sofort unzugänglich.','faqPhysicalDelete'=>'Die Daten werden beim nächsten fälligen täglichen Aufräumen aus dem aktiven Speicher entfernt. Ein normaler Website-Aufruf nach Mitternacht nach UTC (Weltzeit) stößt es an.','faqNoMidnight'=>'Es läuft nicht garantiert genau um Mitternacht und ohne Besucher erfolgt kein Aufruf.','faqBackups'=>'Die Entfernung aus dem aktiven Speicher bedeutet nicht, dass vorhandene Sicherungskopien sofort gelöscht werden. Wie lange diese aufbewahrt werden, ist noch festzulegen.',
 'aboutIntro'=>'NoxPoll ist ein kostenloses, leichtes Werkzeug für Termin-Umfragen.','aboutWorkflow'=>'Erstelle eine Umfrage, teile den Link, stimme ab und vergleiche die Ergebnisse mit Namen.','aboutVisibility'=>'Namen und Antworten sind für alle sichtbar, die den teilbaren Teilnahme-Link besitzen.','aboutRetention'=>'Neue anonyme Umfragen laufen nach 180 Tagen ab; geschlossene nach 30 Tagen.','aboutFaqLink'=>'Mehr zu Ablauf und Löschung in den häufigen Fragen.'
];
$copy['en'] += [
 'faq'=>'FAQ','about'=>'About','retentionNote'=>'Anonymous polls expire after 180 days; closed polls 30 days after closing.','learnMore'=>'Learn more.',
 'retentionLink'=>'Retention information','faqTitle'=>'Frequently asked questions','aboutTitle'=>'About NoxPoll',
 'faqRetentionTitle'=>'How long is my poll available?','faqExpiryOpen'=>'New anonymous polls expire 180 days after creation while they remain open.','faqExpiryClosed'=>'When a poll is closed, it expires 30 days after closing.','faqRepeatedClose'=>'Closing it repeatedly does not extend the deadline.','faqReopen'=>'You can reopen a poll that is still accessible before its original 180-day deadline. Reopening does not reset that original deadline.','faqManualDelete'=>'As the host, you can delete your poll and all submitted answers earlier using your confidential management link.','faqInaccessible'=>'When a poll expires, it becomes inaccessible immediately.','faqPhysicalDelete'=>'Its data is removed from active storage during the next due daily cleanup. A normal website request after midnight UTC triggers that cleanup.','faqNoMidnight'=>'It is not guaranteed to run exactly at midnight, and without visitors there is no request to trigger it.','faqBackups'=>'Removal from active storage does not mean existing backups are deleted immediately. How long backups are kept has not yet been decided.',
 'aboutIntro'=>'NoxPoll is a free, lightweight tool for scheduling polls.','aboutWorkflow'=>'Create a poll, share its link, vote, and review the named results.','aboutVisibility'=>'Participant names and answers are visible to anyone who has the shareable participant link.','aboutRetention'=>'New anonymous polls expire after 180 days; closed polls after 30 days.','aboutFaqLink'=>'Read more about expiry and deletion in the FAQ.'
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
 'leading'=>'Bisher vorne','tie'=>'Gleichstand','closedShort'=>'Umfrage geschlossen','previewNote'=>'Vorschau mit deiner Auswahl, noch nicht gespeichert',
 'responses'=>['Antwort','Antworten'],'noneFits'=>'Kein Termin passt allen.','canAll'=>'Alle %s können','canSome'=>'%s von %s können',
 'ofOnline'=>', %s davon nur online.','confirmed'=>'%s von %s zugesagt','confirmedMin'=>'Mindestens %s von %s zugesagt','openShort'=>'%s offen','openMax'=>'Bis zu %s offen','netResult'=>', der Termin ist nur online.','cannot'=>'Kann nicht: %s.','otherwise'=>'Sonst: %s',
 'commentNotes'=>['Kommentar beachten','Kommentare beachten'],'and'=>'und',
 'voteNow'=>'Jetzt abstimmen','whoAttends'=>'Wer muss dabei sein?','view'=>'Ansicht','viewBest'=>'Beste zuerst','viewDate'=>'Chronologisch','viewCal'=>'Kalender',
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
 'leading'=>'In the lead','tie'=>'Tie','closedShort'=>'Poll closed','previewNote'=>'Preview with your selection, not saved yet',
 'responses'=>['response','responses'],'noneFits'=>'No date suits everyone.','canAll'=>'All %s can','canSome'=>'%s of %s can',
 'ofOnline'=>', %s of them online only.','confirmed'=>'%s of %s confirmed','confirmedMin'=>'At least %s of %s confirmed','openShort'=>'%s open','openMax'=>'Up to %s open','netResult'=>', this date is online only.','cannot'=>'Cannot: %s.','otherwise'=>'Next: %s',
 'commentNotes'=>['comment to consider','comments to consider'],'and'=>'and',
 'voteNow'=>'Vote now','whoAttends'=>'Who has to attend?','view'=>'View','viewBest'=>'Best first','viewDate'=>'By date','viewCal'=>'Calendar',
 'yourAnswer'=>'Your answer','online'=>'Online','onlyOnline'=>'Online only','comment'=>'Comment','commentPlaceholder'=>'Comment (visible to everyone)','comments'=>'Comments',
 'fillNoOne'=>'× Set the open date to “No”','fillNoMany'=>'× Set %s open to “No”','savedState'=>'Saved ✓',
 'whoWhen'=>'Who can when','mustHint'=>'Click a name: has to attend (your view only)','mustAttend'=>'Has to attend','you'=>'You','openAnswer'=>'open',
 'yesOnline'=>'Yes, online only','maybeOnline'=>'If needed, online only',
 'calHint'=>'Click a day to change your answer.','keysHint'=>'Keys: J = yes, W = if needed, N = no, O = online only',
 'longDays'=>['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'],
];
$copy['de'] = array_replace($copy['de'], [
 'laneIfNeeded'=>'Notfalls','copyLink'=>'Teilnahme-Link kopieren','saveHostHint'=>'Jetzt Host-Link sichern','closeDrawer'=>'Schließen','manageShort'=>'Verwalten','createdState'=>'Umfrage erstellt','backToPoll'=>'← Zurück zur Umfrage','backToCreate'=>'← Zurück zur neuen Umfrage',
 'saved'=>'Deine Antworten wurden gespeichert. In diesem Browser kannst du sie ändern.',
 'visibilityNotice'=>'Name, Antworten und Kommentar sehen alle mit dem (weiterleitbaren) Teilnahme-Link.',
]);
$copy['en'] = array_replace($copy['en'], [
 'laneIfNeeded'=>'If needed','copyLink'=>'Copy participant link','saveHostHint'=>'Save your host link now','closeDrawer'=>'Close','manageShort'=>'Manage','createdState'=>'Poll created','backToPoll'=>'← Back to the poll','backToCreate'=>'← Back to your new poll',
 'saved'=>'Your responses were saved. You can change them in this browser.',
 'visibilityNotice'=>'Your name, answers and comment are visible to anyone with the (forwardable) participant link.',
]);
$copy['de'] += [
 'menuImprint'=>'Impressum',
 'menuPrivacy'=>'Datenschutz',
 'imprintTitle'=>'Impressum',
 'privacyTitle'=>'Datenschutz',
 'imprintOperatorHead'=>'Betreiber und Medieninhaber',
 'imprintOperator'=>'Roland B. Seper · 2460 Bruckneudorf, Österreich',
 'contactHead'=>'Kontakt',
 'purposeHead'=>'Zweck',
 'imprintPurpose'=>'Entwicklung und kostenlose Bereitstellung von NoxPoll, einem nichtkommerziellen Browser-Werkzeug für Termin-Umfragen.',
 'imprintUseHead'=>'Nutzung und Verfügbarkeit',
 'imprintUse'=>'NoxPoll wird mit Sorgfalt entwickelt. Eine ununterbrochene Verfügbarkeit, fehlerfreie Ergebnisse oder dauerhafte Speicherung können jedoch nicht garantiert werden. Zwingende gesetzliche Rechte bleiben unberührt.',
 'privacyControllerHead'=>'Verantwortlicher und Kontakt',
 'privacyController'=>'Roland B. Seper, 2460 Bruckneudorf, Österreich.',
 'privacyPollHead'=>'Umfragen und Antworten',
 'privacyPollData'=>'Beim Erstellen einer Umfrage werden auf dem Server gespeichert: Titel, optionale Beschreibung und Ort, die Termine, die Einstellungen der Umfrage, der Zeitpunkt des Erstellens und Schließens sowie ein Hashwert des privaten Verwaltungslinks. Titel, Beschreibung und Ort kann nachträglich ändern, wer den Verwaltungslink hat; frühere Fassungen werden im aktiven Speicher nicht aufbewahrt.',
 'privacyVoteData'=>'Beim Abstimmen werden gespeichert: der angegebene Name, die Antworten je Termin einschließlich „nur online“, ein optionaler Kommentar, der Zeitpunkt der letzten Änderung sowie ein Hashwert, mit dem dein Browser die Antwort später ändern kann.',
 'privacyVisibility'=>'Titel, Beschreibung, Ort, Namen, Antworten und Kommentare sind für alle sichtbar, die den Teilnahme-Link haben. Der Link kann weitergeleitet werden. Trage keine vertraulichen oder unnötigen persönlichen Angaben ein.',
 'privacyPollPurpose'=>'Die Daten werden verarbeitet, um die von dir genutzte Termin-Umfrage durchzuführen und die Ergebnisse anzuzeigen.',
 'privacyRetentionHead'=>'Speicherdauer und Löschung',
 'privacyRetention'=>'Neue anonyme Umfragen laufen 180 Tage nach dem Erstellen ab, geschlossene Umfragen 30 Tage nach dem Schließen. Abgelaufene Umfragen sind nicht mehr zugänglich und werden beim nächsten fälligen täglichen Aufräumen, angestoßen durch einen Website-Aufruf nach Mitternacht (UTC), aus dem aktiven Speicher entfernt.',
 'privacyDeletion'=>'Wer den Verwaltungslink hat, kann die Umfrage mit allen Antworten jederzeit früher aus dem aktiven Speicher löschen. Deine eigene Antwort kannst du im selben Browser ändern, aber nicht selbst löschen; wende dich dafür an die Kontaktadresse.',
 'privacyCookiesHead'=>'Cookies',
 'privacyCookiesIntro'=>'NoxPoll setzt nur Cookies, die für die Funktion oder deine Sprachwahl gebraucht werden:',
 'privacyCookieSession'=>'PHPSESSID: Sitzungscookie. Schützt Formulare und merkt sich serverseitig den Rückweg zur zuletzt angesehenen Umfrage.',
 'privacyCookieLang'=>'noxpoll_lang: deine Sprachwahl, ein Jahr. Jede Anfrage mit Sprachangabe in der Adresse setzt oder verlängert es, auch ein gewöhnlicher Aufruf, etwa einer Informationsseite.',
 'privacyCookieVote'=>'noxpoll_v_<Umfrage-Kennung>: nach dem Abstimmen, ein Jahr. Damit kannst du deine Antwort ändern.',
 'privacyStorageHead'=>'Browserspeicherung',
 'privacyStorageLocal'=>'localStorage enthält die gewählte Darstellung (hell, dunkel oder System).',
 'privacyStorageSession'=>'sessionStorage enthält den Entwurf einer neuen Umfrage, bis sie erstellt ist, noch nicht gespeicherte Eingaben beim Abstimmen (Name, Antworten, Kommentar) und die Adresse der zuletzt angesehenen Umfrage für den Zurück-Knopf, beim Ersteller einschließlich des privaten Verwaltungslinks. Diese Daten gelten für den jeweiligen Tab. Du kannst alle Browserdaten über die Website-Dateneinstellungen löschen.',
 'privacyLimitHead'=>'Schutz vor Missbrauch',
 'privacyLimit'=>'Um das Erstellen und Abstimmen zu begrenzen, wird deine IP-Adresse verarbeitet. Gespeichert wird nicht die Adresse selbst, sondern ein mit einem geheimen Schlüssel gebildeter Hashwert aus Aktion und IPv4-Adresse beziehungsweise IPv6-/64-Netz, zusammen mit Zähler und Ablaufzeit. Das Zeitfenster beträgt eine Stunde beim Erstellen und zehn Minuten beim Abstimmen; abgelaufene Einträge werden bei einer späteren Anfrage dieser Art entfernt.',
 'privacyHostingHead'=>'Website-Aufruf und Hosting',
 'privacyHosting'=>'Diese Website wird bei ALL-INKL.COM – Neue Medien Münnich, Deutschland, gehostet. Zur Auslieferung und zum sicheren Betrieb werden technische Verbindungsdaten einschließlich IP-Adressen verarbeitet (Art. 6 Abs. 1 lit. f DSGVO; berechtigtes Interesse am zuverlässigen und sicheren Betrieb). Die Erstellung regulärer Zugriffslogdateien ist in den Hosting-Einstellungen deaktiviert. Das schließt technisch notwendige Verbindungs- oder sicherheitsbezogene Verarbeitung beim Hoster nicht aus. Technische Fehlermeldungen der Anwendung werden in das PHP-Fehlerprotokoll des Servers geschrieben.',
 'privacyHosterLink'=>'Datenschutzinformationen des Hosters',
 'privacyEmailHead'=>'Externe Dienste und E-Mail',
 'privacyEmail'=>'Die Anwendung verwendet lokale Assets und Systemschriften. Eine Integration von Google Account, Google Drive oder Google Analytics findet nicht statt. Bei Kontaktaufnahme per E-Mail werden deine E-Mail-Adresse, Nachricht und zugehörige Kommunikationsdaten zur Bearbeitung und Beantwortung verarbeitet (Art. 6 Abs. 1 lit. f DSGVO, berechtigtes Interesse an Kommunikation). Das Kontaktpostfach wird über Google Gmail bereitgestellt. Google kann Kommunikationsdaten auch außerhalb des Europäischen Wirtschaftsraums unter den jeweils geltenden Schutzmechanismen verarbeiten.',
 'privacyGoogleLink'=>'Datenschutzerklärung von Google',
 'privacyLinksHead'=>'Externe Links und Nutzungsanalyse',
 'privacyLinks'=>'Externe Links werden erst beim Anklicken aufgerufen; für die Zielseiten gelten deren eigene Datenschutzhinweise. NoxPoll setzt derzeit weder Google Analytics noch andere besucherbezogene Analysetools auf Anwendungsebene ein. Eine spätere Einführung würde eine Anpassung dieser Erklärung und gegebenenfalls eine vorherige Einwilligung erfordern.',
 'privacyMailHead'=>'Speicherdauer von Kontaktanfragen',
 'privacyMail'=>'Kontaktkorrespondenz wird so lange aufbewahrt, wie dies zur Bearbeitung der Anfrage und zur Erfüllung etwaiger rechtlicher Pflichten erforderlich ist.',
 'privacyRightsHead'=>'Deine Rechte und Aufsicht',
 'privacyRights'=>'Nach Maßgabe der gesetzlichen Voraussetzungen kannst du Auskunft, Berichtigung, Löschung, Einschränkung und Datenübertragbarkeit verlangen sowie der Verarbeitung widersprechen. Beruht eine Verarbeitung auf Einwilligung, kannst du diese widerrufen. Wende dich dazu an die oben genannte Kontaktadresse. Du kannst außerdem Beschwerde bei der Aufsichtsbehörde einlegen.',
 'privacyAuthorityLink'=>'Österreichische Datenschutzbehörde',
];
$copy['en'] += [
 'menuImprint'=>'Imprint',
 'menuPrivacy'=>'Privacy',
 'imprintTitle'=>'Imprint',
 'privacyTitle'=>'Privacy Policy',
 'imprintOperatorHead'=>'Operator and media owner',
 'imprintOperator'=>'Roland B. Seper · 2460 Bruckneudorf, Austria',
 'contactHead'=>'Contact',
 'purposeHead'=>'Purpose',
 'imprintPurpose'=>'Development and free provision of NoxPoll, a noncommercial browser-based tool for scheduling polls.',
 'imprintUseHead'=>'Use and availability',
 'imprintUse'=>'NoxPoll is developed with care, but uninterrupted availability, error-free results and permanent storage cannot be guaranteed. Mandatory statutory rights remain unaffected.',
 'privacyControllerHead'=>'Controller and contact',
 'privacyController'=>'Roland B. Seper, 2460 Bruckneudorf, Austria.',
 'privacyPollHead'=>'Polls and answers',
 'privacyPollData'=>'Creating a poll stores on the server: title, optional description and location, the dates, the poll settings, the time of creation and closing, and a hash of the private host link. Whoever has the host link can change title, description and location later; earlier versions are not kept in active storage.',
 'privacyVoteData'=>'Voting stores: the name you enter, your answer for each date including “online only”, an optional comment, the time of the last change and a hash that lets your browser change the answer later.',
 'privacyVisibility'=>'Title, description, location, names, answers and comments are visible to anyone who has the participant link. The link can be forwarded. Do not enter confidential or unnecessary personal information.',
 'privacyPollPurpose'=>'The data is processed to run the scheduling poll you use and to show its results.',
 'privacyRetentionHead'=>'Retention and deletion',
 'privacyRetention'=>'New anonymous polls expire 180 days after creation, closed polls 30 days after closing. Expired polls are no longer accessible and are removed from active storage during the next due daily cleanup, triggered by a website request after midnight UTC.',
 'privacyDeletion'=>'Whoever has the host link can delete the poll with all answers from active storage at any time. You can change your own answer in the same browser but cannot delete it yourself; use the contact address for that.',
 'privacyCookiesHead'=>'Cookies',
 'privacyCookiesIntro'=>'NoxPoll only sets cookies needed to work or to remember your language:',
 'privacyCookieSession'=>'PHPSESSID: session cookie. Protects forms and lets the server remember the way back to the last viewed poll.',
 'privacyCookieLang'=>'noxpoll_lang: your language choice, one year. Any request with a language in its address sets or renews it, including ordinary navigation such as opening an information page.',
 'privacyCookieVote'=>'noxpoll_v_<poll ID>: set after voting, one year. It lets you change your answer.',
 'privacyStorageHead'=>'Browser storage',
 'privacyStorageLocal'=>'localStorage holds the chosen appearance (light, dark or system).',
 'privacyStorageSession'=>'sessionStorage holds the draft of a new poll until it is created, what you have entered in a poll but not saved yet (name, answers, comment), and the address of the last viewed poll for the back button, which for a host includes the private host link. This data belongs to the tab. You can remove all browser data through your browser’s site-data settings.',
 'privacyLimitHead'=>'Abuse protection',
 'privacyLimit'=>'To limit poll creation and voting, your IP address is processed. The address itself is not stored: a hash keyed with a secret is formed from the action and the IPv4 address or IPv6 /64 network and kept with a counter and expiry time. The window is one hour for creating and ten minutes for voting; expired entries are removed on a later request of this kind.',
 'privacyHostingHead'=>'Website access and hosting',
 'privacyHosting'=>'The website is hosted by ALL-INKL.COM – Neue Medien Münnich, Germany. Technical connection data, including IP addresses, are processed to deliver the website and help keep it secure (Art. 6(1)(f) GDPR, legitimate interest in reliable and secure operation). The hosting setting for regular access-log files is disabled; this does not rule out necessary connection processing or security-related processing by the host. Technical error messages of the application are written to the server’s PHP error log.',
 'privacyHosterLink'=>'Hosting provider’s privacy information',
 'privacyEmailHead'=>'External services and email',
 'privacyEmail'=>'The application uses local assets and system fonts. It does not integrate Google Account, Google Drive or Google Analytics. If you contact the operator by email, your email address, message and associated communication data are processed to handle and respond to your request (Art. 6(1)(f) GDPR, legitimate interest in communication). The contact mailbox is provided through Google Gmail. Google may process the communication data, including outside the European Economic Area, under its applicable safeguards.',
 'privacyGoogleLink'=>'Google’s privacy policy',
 'privacyLinksHead'=>'External links and analytics',
 'privacyLinks'=>'External links open only when selected and are subject to their destinations’ own privacy notices. NoxPoll does not currently deploy Google Analytics or other application-level visitor analytics. Any future analytics integration would require an updated privacy notice and, where necessary, prior consent.',
 'privacyMailHead'=>'Retention of contact messages',
 'privacyMail'=>'Contact correspondence is kept for as long as needed to handle the inquiry and for any applicable legal obligations.',
 'privacyRightsHead'=>'Your rights and supervision',
 'privacyRights'=>'Subject to the applicable legal conditions, you may request access, rectification, erasure, restriction, data portability and object to processing. Where processing relies on consent, you may withdraw it. Contact the controller using the email address above. You may also lodge a complaint with the supervisory authority.',
 'privacyAuthorityLink'=>'Austrian Data Protection Authority',
];
$copy['de'] += ['draftFound'=>'Es gibt nicht gespeicherte Eingaben zu einem anderen Stand dieser Antwort.','draftRestore'=>'Übernehmen','draftDiscard'=>'Verwerfen'];
$copy['en'] += ['draftFound'=>'There is unsaved input that belongs to a different state of this answer.','draftRestore'=>'Use it','draftDiscard'=>'Discard'];
$copy['de'] += ['todayButton'=>'Heute'];
$copy['en'] += ['todayButton'=>'Today'];
$copy['de'] += ['pastDate'=>'Termine dürfen nicht in der Vergangenheit liegen.'];
$copy['en'] += ['pastDate'=>'Dates must not be in the past.'];
$copy['de'] += ['editDetails'=>'Angaben bearbeiten','saveChanges'=>'Änderungen speichern','changesSaved'=>'Änderungen gespeichert','titleMissing'=>'Bitte gib einen Titel ein.',
 'faqEdit'=>'Wer die Umfrage verwaltet, kann Titel, Beschreibung und Ort ändern. Das verlängert die Frist nicht.'];
$copy['en'] += ['editDetails'=>'Edit details','saveChanges'=>'Save changes','changesSaved'=>'Changes saved','titleMissing'=>'Please enter a title.',
 'faqEdit'=>'The host can change title, description and location. This does not extend the deadline.'];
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
$pollPath=$pollId!==''?poll_path($pollId):'/';
$infoPage=''; $invalidInfoPage=false; $requestedPage=$pollId==='' && array_key_exists('page',$_GET);
if ($pollId==='' && isset($_GET['page'])) {
    if (is_string($_GET['page']) && in_array($_GET['page'],['faq','about','imprint','privacy'],true)) $infoPage=$_GET['page'];
    else $invalidInfoPage=true;
}
$deLanguageUrl=$requestedPage?($infoPage!==''?'/?page='.rawurlencode($infoPage).'&lang=de':'/?lang=de'):$pollPath.'?'.http_build_query(route_query(['lang'=>'de']));
$enLanguageUrl=$requestedPage?($infoPage!==''?'/?page='.rawurlencode($infoPage).'&lang=en':'/?lang=en'):$pollPath.'?'.http_build_query(route_query(['lang'=>'en']));
$faqUrl='/?page=faq&lang='.$language;
$aboutUrl='/?page=about&lang='.$language;
$imprintUrl='/?page=imprint&lang='.$language;
$privacyUrl='/?page=privacy&lang='.$language;
$manage=is_string($_GET['manage']??null)?$_GET['manage']:'';
function poll_storage_unavailable(PollStorageUnavailableException $error): bool {
    error_log('NoxPoll poll storage unavailable ('.$error->getMessage().').');
    return true;
}
$poll=null; $expiredHost=false; $storageUnavailable=false;
try {
    $poll=find_poll($pollId);
    if (!$poll && valid_poll_id($pollId) && $manage!=='') {
        $expiredHost=with_polls(function ($polls) use ($pollId,$manage): bool {
            $stored=$polls[$pollId]??null;
            return is_array($stored)
                && is_string($stored['ownerHash']??null)
                && hash_equals($stored['ownerHash'],token_hash($manage))
                && poll_expired($stored,new DateTimeImmutable('now',new DateTimeZone('UTC')));
        });
    }
} catch (PollStorageUnavailableException $e) { $storageUnavailable=poll_storage_unavailable($e); }
$isHost=($poll && $manage && hash_equals($poll['ownerHash'],token_hash($manage))) || $expiredHost;
$proof=$poll ? ($_COOKIE['noxpoll_v_'.$pollId]??null) : null;
$error='';$errorKey='';$created=null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if ($storageUnavailable) throw new PollStorageUnavailableException('Poll storage unavailable before request.');
        if (!csrf_ok()) throw new DomainException('Session expired; reload the page.');
        $action=$_POST['action']??'';
        if ($action==='create' || $action==='vote') enforce_rate_limit($action);
        if ($action==='create') {
            $title=clean_text($_POST['title']??'',110);
            $description=clean_text($_POST['description']??'',800);
            if ($title==='') throw new DomainException('Please enter a title.');
            $dates=valid_dates($_POST['dates']??null,earliest_poll_date($_POST['today']??null,new DateTimeImmutable('now')));
            // A form without the settings marker (older open tab) keeps the defaults.
            $options=!isset($_POST['settings'])?[]:[
                'location'=>is_string($_POST['location']??null)?$_POST['location']:'',
                'allowMaybe'=>isset($_POST['allow_maybe']),
                'allowOnline'=>isset($_POST['allow_online']),
                'preferOnsite'=>isset($_POST['prefer_onsite']),
                'onlineDays'=>valid_online_days($_POST['online_days']??null,$dates),
            ];
            [$id,$admin]=create_poll($title,$description,$dates,NOXPOLL_MAX_STORAGE_BYTES,$options);
            move(poll_url($id,route_query(['manage'=>$admin,'created'=>'1'])));
        }
        if (!$poll && !($action==='delete' && $expiredHost)) throw new DomainException('Poll not found.');
        if ($action==='vote') {
            $name=clean_text($_POST['name']??'',60);
            if ($name==='') throw new DomainException('Please enter your name.');
            $votes=$_POST['vote']??[];
            if (!is_array($votes) || count($votes)!==count($poll['dates'])) throw new DomainException('Please answer each date.');
            $choices=poll_settings($poll)['allowMaybe']?['yes','maybe','no']:['yes','no'];
            $validated=[];
            foreach ($poll['dates'] as $date) {
                if (!isset($votes[$date]) || !in_array($votes[$date],$choices,true)) throw new DomainException('Please answer each date.');
                $validated[$date]=$votes[$date];
            }
            $online=is_array($_POST['online']??null)?array_map('strval',array_keys($_POST['online'])):[];
            $comment=is_string($_POST['comment']??null)?$_POST['comment']:'';
            $newProof=record_vote($pollId,$name,$validated,is_string($proof)?$proof:null,null,NOXPOLL_MAX_STORAGE_BYTES,$online,$comment);
            setcookie('noxpoll_v_'.$pollId,$newProof,['expires'=>time()+31536000,'path'=>'/','httponly'=>true,'secure'=>is_https(),'samesite'=>'Lax']);
            // The fragment reaches only the tab that sent this vote; its script may then drop the draft.
            move(poll_url($pollId,route_query(['saved'=>'1'])).'#stored');
        }
        if ($action==='close') {
            if (!$isHost) throw new DomainException('Not authorized.');
            set_closed($pollId,$manage,($_POST['closed']??'')==='1');
            move(poll_url($pollId,array_diff_key(route_query(),['saved'=>true])));
        }
        if ($action==='edit') {
            if (!$isHost) throw new DomainException('Not authorized.');
            $title=clean_text($_POST['title']??'',110);
            if ($title==='') throw new DomainException($t['titleMissing']);
            update_poll_info($pollId,$manage,$title,clean_text($_POST['description']??'',800),is_string($_POST['location']??null)?$_POST['location']:'');
            move(poll_url($pollId,array_diff_key(route_query(['edited'=>'1']),['saved'=>true,'created'=>true])));
        }
        if ($action==='delete') {
            if (!$isHost) throw new DomainException('Not authorized.');
            if (!is_string($_POST['confirmation']??null) || $_POST['confirmation']!=='DELETE') {
                throw new DomainException($t['deleteInvalid']);
            }
            delete_poll($pollId,$manage);
            unset($_SESSION['back']);
            $_SESSION['deleted_flash']=$language;
            move(($language==='en'?'/?lang=en':'/').'#removed='.$pollId);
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
    } catch (Throwable $e) {
        $error=$e instanceof DomainException?$e->getMessage():$t['error'];
        // Only messages that come from the dictionary can follow a language switch; store errors stay as rendered.
        $errorKey=$error===$t['error']?'error':($error===$t['deleteInvalid']?'deleteInvalid':($error===$t['titleMissing']?'titleMissing':''));
    }
    if ($pollId && !$storageUnavailable) {
        try { $poll=find_poll($pollId); } catch (PollStorageUnavailableException $e) { $storageUnavailable=poll_storage_unavailable($e); }
    }
}
$existing=null;
if ($poll && is_string($proof)) foreach ($poll['voters'] as $voter) if (hash_equals($voter['proofHash'],token_hash($proof))) {$existing=$voter;break;}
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
$counts=$poll?tally($poll):[];
// `saved` is only a redirect hint; never confirm saving on closed polls or alongside a rejected submission.
$showSaved=$poll && !$poll['closed'] && $error==='' && $_SERVER['REQUEST_METHOD']==='GET' && isset($_GET['saved']);
function ti(string $key): string { return ' data-i18n="'.h($key).'"'; }
function counted(int $count, array $forms): string { return $count.' '.($count===1?$forms[0]:$forms[1]); }
function date_label(string $date, array $t): string {
    $dt=new DateTimeImmutable($date.' 12:00:00',new DateTimeZone('UTC'));
    return $t['shortDays'][(int)$dt->format('w')].', '.(int)$dt->format('j').'. '.$t['shortMonths'][(int)$dt->format('n')-1].' '.$dt->format('Y');
}
/** "Fr, 5. Jun" without the year, for the compact rows and table heads. */
function date_short(string $date, array $t): string {
    $dt=new DateTimeImmutable($date.' 12:00:00',new DateTimeZone('UTC'));
    return $t['shortDays'][(int)$dt->format('w')].', '.(int)$dt->format('j').'. '.$t['shortMonths'][(int)$dt->format('n')-1];
}
function date_long(string $date, array $t): string {
    $dt=new DateTimeImmutable($date.' 12:00:00',new DateTimeZone('UTC'));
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
    $top=$ranking['ranked'][0]; $winners=$ranking['winners']; $tie=count($winners)>1;
    $note=($poll['closed']?$t['closedShort']:($tie?$t['tie']:$t['leading'])).' · '.counted($count,$t['responses']);
    $headline=$tie?joined(array_map(static fn(string $d): string=>date_short($d,$t),$winners),$t['and']):date_long($top['date'],$t);
    $gap=$top['no']>0;
    // Open answers are neither a yes nor a "No". Equal favourites can differ in yes and in open answers.
    $favourites=array_slice($ranking['ranked'],0,count($winners));
    $confirmed=array_column($favourites,'can');
    $unanswered=array_map(static fn(array $d): int=>$count-$d['total'],$favourites);
    $open=max($unanswered);
    $anyFull=(bool)array_filter($ranking['ranked'],static fn(array $d): bool=>$d['no']===0);
    $text=$gap&&!$anyFull?$t['noneFits'].' ':'';
    if ($open>0) $text.=sprintf($t[min($confirmed)!==max($confirmed)?'confirmedMin':'confirmed'],min($confirmed),$count);
    else $text.=$gap?sprintf($t['canSome'],$top['can'],$count):sprintf($t['canAll'],$count);
    $text.=!$tie&&$top['net']?$t['netResult']:(!$tie&&$top['online']>0?sprintf($t['ofOnline'],$top['online']):'.');
    if ($open>0) $text.=' '.sprintf($t[min($unanswered)!==$open?'openMax':'openShort'],$open).'.';
    echo '<section class="surface verdict" id="verdict" aria-live="polite" data-tone="'.($gap?'gap':'fits').'">';
    echo '<p class="verdict-note">'.h($note).'</p><p class="verdict-headline"><strong>'.h($headline).'</strong> <span>'.h($text).'</span>';
    if (!$tie) {
        echo ' <span class="dots" aria-hidden="true">';
        foreach ($voters as $voter) { $kind=answer_kind($voter,$top['date'],$settings); if ($kind!=='') echo '<i class="'.h($kind).'" title="'.h($voter['name'].': '.$t[NOXPOLL_KIND_KEYS[$kind]]).'"></i>'; }
        echo '</span>';
    }
    $parts=[];
    if (!$tie&&$gap) {
        $names=[]; foreach ($voters as $voter) if (answer_kind($voter,$top['date'],$settings)==='no') $names[]=$voter['name'];
        $parts[]=sprintf($t['cannot'],joined($names,$t['and']));
    }
    $rest=array_slice(array_values(array_filter($ranking['ranked'],static fn(array $d): bool=>!in_array($d['date'],$winners,true))),0,2);
    if ($rest) $parts[]=sprintf($t['otherwise'],implode(' · ',array_map(static fn(array $d): string=>date_short($d['date'],$t).' '.$d['can'].'/'.$count.($count>$d['total']?', '.sprintf($t['openShort'],$count-$d['total']):''),$rest)));
    echo '</p><p class="verdict-sub">'.h(implode(' ',$parts));
    $comments=count(array_filter($voters,static fn(array $v): bool=>($v['comment']??'')!==''));
    if ($comments) echo ' <strong>· '.h(counted($comments,$t['commentNotes'])).'</strong>';
    echo '</p></section>';
}
/** Data for the live preview. Never includes proof or owner hashes. */
function poll_data(array $poll, array $settings, ?array $existing, bool $saved, bool $host): string {
    $voters=array_map(static fn(array $v): array=>[
        'name'=>$v['name'],'votes'=>(object)$v['votes'],'online'=>$v['online']??[],'comment'=>$v['comment']??'',
        'own'=>$existing!==null&&$v['proofHash']===$existing['proofHash'],
    ],$poll['voters']);
    // Says which stored answer in which state the form shows, without exposing its proof hash.
    $base=$existing===null?'':substr(hash('sha256',json_encode([$poll['id']??'',$existing['proofHash'],$existing['name'],$existing['votes'],$existing['online']??[],$existing['comment']??''],JSON_THROW_ON_ERROR)),0,24);
    return json_encode(['base'=>$base,'dates'=>$poll['dates'],'closed'=>$poll['closed'],'voters'=>$voters,'justSaved'=>$saved,'host'=>$host,
        'settings'=>['allowMaybe'=>$settings['allowMaybe'],'allowOnline'=>$settings['allowOnline'],'preferOnsite'=>$settings['preferOnsite'],'onlineDays'=>$settings['onlineDays']]],
        JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
$settings=$poll?poll_settings($poll):null;
$ranking=$poll&&$poll['dates']?rank_dates($poll):null;
$wide=(!$pollId&&$infoPage===''&&!$invalidInfoPage)||$poll!==null;
// Info pages lead back to the last viewed poll or to the create page. This fallback without JavaScript never holds a manage token.
if ($_SERVER['REQUEST_METHOD']==='GET' && $infoPage==='' && !$invalidInfoPage) {
    if ($poll) $_SESSION['back']=['kind'=>'poll','url'=>poll_path($pollId)];
    elseif ($pollId==='') $_SESSION['back']=['kind'=>'create','url'=>'/'];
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
$titleKey=$poll?'':($infoPage==='faq'?'faqTitle':($infoPage==='about'?'aboutTitle':($infoPage==='imprint'?'imprintTitle':($infoPage==='privacy'?'privacyTitle':'pageTitle'))));
$titlePrefix=($staging?'[STAGING] ':'').($titleKey==='pageTitle'?'NoxPoll — ':'');
?>
<!doctype html>
<html lang="<?=h($language)?>" data-theme="system"<?=$titleKey!==''?' data-title-key="'.h($titleKey).'" data-title-prefix="'.h($titlePrefix).'"':''?>>
<head>
<meta charset="utf-8"><?php if($infoPage==='imprint'||$infoPage==='privacy'): ?><meta name="robots" content="noindex"><?php endif; ?><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=h($poll?($staging?'[STAGING] ':'').$poll['title'].' · NoxPoll':$titlePrefix.$t[$titleKey])?></title>
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml"><link rel="icon" href="/assets/favicon-32.png" type="image/png" sizes="32x32"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"><link rel="stylesheet" href="/assets/styles.css"><script defer src="/assets/app.js"></script><?php if($poll): ?><script defer src="/assets/rank.js"></script><script defer src="/assets/poll.js"></script><?php endif; ?>
</head>
<body data-lang="<?=h($language)?>"<?=$isHost&&$poll?' class="has-manage"':''?>>
<a class="skip" href="#main"<?=ti('skip')?>><?=h($t['skip'])?></a>
<header class="header"><a href="/" class="brand" aria-label="<?=h($t['homeLabel'])?>" data-i18n-attr="aria-label:homeLabel"><span class="brand-icon" aria-hidden="true"><svg viewBox="0 0 72 72" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round"><rect x="7" y="12" width="58" height="53" rx="9"/><path d="M8 26H64M21 6V17M51 6V17"/><path stroke="var(--yes)" d="M15 54V49M21 54V42M27 54V35"/><path stroke-width="6" stroke-linejoin="round" d="M34 45L42 53L55 37"/></svg></span>NoxPoll<span class="brand-dot">.</span></a><div class="nav">
<a class="nav-new" href="/"<?=ti('new')?>><?=h($t['new'])?></a>
<?php if($isHost && $poll): ?><button type="button" class="icon-btn manage-button" data-open-manage aria-haspopup="dialog" aria-expanded="false" aria-controls="manage-drawer" aria-label="<?=h($t['manageShort'])?>" title="<?=h($t['manageShort'])?>" data-i18n-attr="aria-label:manageShort;title:manageShort" hidden><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h9m4 0h3M4 17h3m4 0h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/></svg></button><?php endif; ?>
<div class="menu-wrap">
<button id="menu-button" class="icon-btn" aria-expanded="false" aria-controls="menu" aria-label="<?=h($t['menuToggle'])?>" data-i18n-attr="aria-label:menuToggle"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
<div id="menu" class="menu" hidden>
<a class="menu-new" href="/"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><span<?=ti('menuNew')?>><?=h($t['menuNew'])?></span></a>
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
<main id="main" class="main<?=$wide?' wide':''?>">
<?php if($error): ?><div role="alert" class="alert"<?=$errorKey!==''?ti($errorKey):''?>><?=h($error)?></div><?php endif; ?>
<?php if($infoPage!==''): $back=is_array($_SESSION['back']??null)?$_SESSION['back']:null; $backKey=($back['kind']??'poll')==='create'?'backToCreate':'backToPoll'; ?>
<p class="back-row"><a class="primary link-btn" id="back-link" href="<?=h(($back['url']??'/').'?lang='.$language)?>" data-lang-href<?=ti($backKey)?><?=$back?'':' hidden'?>><?=h($t[$backKey])?></a></p>
<?php endif; ?>
<?php if($infoPage==='faq'): ?>
<article class="surface info-page"><h1<?=ti('faqTitle')?>><?=h($t['faqTitle'])?></h1><section id="retention"><h2<?=ti('faqRetentionTitle')?>><?=h($t['faqRetentionTitle'])?></h2><ul><li<?=ti('faqExpiryOpen')?>><?=h($t['faqExpiryOpen'])?></li><li<?=ti('faqExpiryClosed')?>><?=h($t['faqExpiryClosed'])?></li><li<?=ti('faqRepeatedClose')?>><?=h($t['faqRepeatedClose'])?></li><li<?=ti('faqEdit')?>><?=h($t['faqEdit'])?></li><li<?=ti('faqReopen')?>><?=h($t['faqReopen'])?></li><li<?=ti('faqManualDelete')?>><?=h($t['faqManualDelete'])?></li><li<?=ti('faqInaccessible')?>><?=h($t['faqInaccessible'])?></li><li<?=ti('faqPhysicalDelete')?>><?=h($t['faqPhysicalDelete'])?></li><li<?=ti('faqNoMidnight')?>><?=h($t['faqNoMidnight'])?></li><li<?=ti('faqBackups')?>><?=h($t['faqBackups'])?></li></ul></section></article>
<?php elseif($infoPage==='about'): ?>
<article class="surface info-page"><h1<?=ti('aboutTitle')?>><?=h($t['aboutTitle'])?></h1><p<?=ti('aboutIntro')?>><?=h($t['aboutIntro'])?></p><p<?=ti('aboutWorkflow')?>><?=h($t['aboutWorkflow'])?></p><p<?=ti('aboutVisibility')?>><?=h($t['aboutVisibility'])?></p><p><span<?=ti('aboutRetention')?>><?=h($t['aboutRetention'])?></span> <a<?=ti('aboutFaqLink')?> href="<?=h($faqUrl.'#retention')?>" data-lang-href><?=h($t['aboutFaqLink'])?></a></p></article>
<?php elseif($infoPage==='imprint'): ?>
<article class="surface info-page"><h1<?=ti('imprintTitle')?>><?=h($t['imprintTitle'])?></h1>
<h2<?=ti('imprintOperatorHead')?>><?=h($t['imprintOperatorHead'])?></h2><p<?=ti('imprintOperator')?>><?=h($t['imprintOperator'])?></p>
<h2<?=ti('contactHead')?>><?=h($t['contactHead'])?></h2><p><a href="mailto:noxvobiscum@gmail.at">noxvobiscum@gmail.at</a></p>
<h2<?=ti('purposeHead')?>><?=h($t['purposeHead'])?></h2><p<?=ti('imprintPurpose')?>><?=h($t['imprintPurpose'])?></p>
<h2<?=ti('imprintUseHead')?>><?=h($t['imprintUseHead'])?></h2><p<?=ti('imprintUse')?>><?=h($t['imprintUse'])?></p>
</article>
<?php elseif($infoPage==='privacy'): ?>
<article class="surface info-page"><h1<?=ti('privacyTitle')?>><?=h($t['privacyTitle'])?></h1>
<h2<?=ti('privacyControllerHead')?>><?=h($t['privacyControllerHead'])?></h2><p<?=ti('privacyController')?>><?=h($t['privacyController'])?></p><p><a href="mailto:noxvobiscum@gmail.at">noxvobiscum@gmail.at</a></p>
<h2<?=ti('privacyPollHead')?>><?=h($t['privacyPollHead'])?></h2><p<?=ti('privacyPollData')?>><?=h($t['privacyPollData'])?></p><p<?=ti('privacyVoteData')?>><?=h($t['privacyVoteData'])?></p><p<?=ti('privacyVisibility')?>><?=h($t['privacyVisibility'])?></p><p<?=ti('privacyPollPurpose')?>><?=h($t['privacyPollPurpose'])?></p>
<h2<?=ti('privacyRetentionHead')?>><?=h($t['privacyRetentionHead'])?></h2><p<?=ti('privacyRetention')?>><?=h($t['privacyRetention'])?></p><p<?=ti('privacyDeletion')?>><?=h($t['privacyDeletion'])?></p><p<?=ti('faqBackups')?>><?=h($t['faqBackups'])?></p>
<h2<?=ti('privacyCookiesHead')?>><?=h($t['privacyCookiesHead'])?></h2><p<?=ti('privacyCookiesIntro')?>><?=h($t['privacyCookiesIntro'])?></p><ul><li<?=ti('privacyCookieSession')?>><?=h($t['privacyCookieSession'])?></li><li<?=ti('privacyCookieLang')?>><?=h($t['privacyCookieLang'])?></li><li<?=ti('privacyCookieVote')?>><?=h($t['privacyCookieVote'])?></li></ul>
<h2<?=ti('privacyStorageHead')?>><?=h($t['privacyStorageHead'])?></h2><p<?=ti('privacyStorageLocal')?>><?=h($t['privacyStorageLocal'])?></p><p<?=ti('privacyStorageSession')?>><?=h($t['privacyStorageSession'])?></p>
<h2<?=ti('privacyLimitHead')?>><?=h($t['privacyLimitHead'])?></h2><p<?=ti('privacyLimit')?>><?=h($t['privacyLimit'])?></p>
<h2<?=ti('privacyHostingHead')?>><?=h($t['privacyHostingHead'])?></h2><p<?=ti('privacyHosting')?>><?=h($t['privacyHosting'])?></p><p><a href="https://all-inkl.com/datenschutzinformationen/" target="_blank" rel="noopener noreferrer"<?=ti('privacyHosterLink')?>><?=h($t['privacyHosterLink'])?></a></p>
<h2<?=ti('privacyEmailHead')?>><?=h($t['privacyEmailHead'])?></h2><p<?=ti('privacyEmail')?>><?=h($t['privacyEmail'])?></p><p><a href="https://policies.google.com/privacy" target="_blank" rel="noopener noreferrer"<?=ti('privacyGoogleLink')?>><?=h($t['privacyGoogleLink'])?></a></p>
<h2<?=ti('privacyLinksHead')?>><?=h($t['privacyLinksHead'])?></h2><p<?=ti('privacyLinks')?>><?=h($t['privacyLinks'])?></p>
<h2<?=ti('privacyMailHead')?>><?=h($t['privacyMailHead'])?></h2><p<?=ti('privacyMail')?>><?=h($t['privacyMail'])?></p>
<h2<?=ti('privacyRightsHead')?>><?=h($t['privacyRightsHead'])?></h2><p<?=ti('privacyRights')?>><?=h($t['privacyRights'])?></p><p><a href="https://www.dsb.gv.at/" target="_blank" rel="noopener noreferrer"<?=ti('privacyAuthorityLink')?>><?=h($t['privacyAuthorityLink'])?></a></p>
</article>
<?php elseif($invalidInfoPage): ?><section class="surface center"><h1<?=ti('notFound')?>><?=h($t['notFound'])?></h1><a href="/" class="primary link-btn"<?=ti('back')?>><?=h($t['back'])?></a></section>
<?php elseif(!$pollId): ?>
<?php if($deletedMessage!==null): ?><div class="success" role="status"<?=ti('deleted')?>><?=h($deletedMessage)?></div><?php endif; ?>
<p class="back-row create-back"><a class="secondary link-btn" id="back-link" href="/" data-lang-href<?=ti('backToPoll')?> hidden><?=h($t['backToPoll'])?></a></p>
<section class="hero" lang="en"><h1>Great minds think alike.</h1><p>Calendars don’t.</p></section>
<form method="post" id="create-form" class="surface create"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="create"><input type="hidden" name="settings" value="1"><input type="hidden" name="today" value=""><input type="hidden" name="dates" id="date-values" value="[]"><input type="hidden" name="online_days" id="online-values" value="[]">
<p class="create-lead"<?=ti('lead')?>><?=h($t['lead'])?></p>
<section class="create-col" aria-labelledby="create-what"><h2 id="create-what"><span class="num" id="step-what" data-number="1">1</span><span<?=ti('title')?>><?=h($t['title'])?></span></h2>
<input class="quiet title-field" id="title" name="title" required maxlength="110" placeholder="<?=h($t['titlePlaceholder'])?>" aria-labelledby="create-what" data-i18n-attr="placeholder:titlePlaceholder">
<textarea class="quiet" id="description" name="description" rows="2" maxlength="800" placeholder="<?=h($t['description'])?>" aria-label="<?=h($t['description'])?>" data-i18n-attr="placeholder:description;aria-label:description"></textarea>
<input class="quiet" id="location" name="location" maxlength="160" placeholder="<?=h($t['location'])?>" aria-label="<?=h($t['location'])?>" data-i18n-attr="placeholder:location;aria-label:location">
<label class="switch"><input type="checkbox" role="switch" name="allow_maybe" checked> <span<?=ti('allowMaybe')?>><?=h($t['allowMaybe'])?></span></label>
<label class="switch"><input type="checkbox" role="switch" name="allow_online" id="allow-online"> <span<?=ti('allowOnline')?>><?=h($t['allowOnline'])?></span></label>
<div class="sub-option" id="prefer-row"><label class="switch"><input type="checkbox" role="switch" name="prefer_onsite"> <span<?=ti('preferOnsite')?>><?=h($t['preferOnsite'])?></span></label><button type="button" class="info-button" id="prefer-info" aria-expanded="false" aria-controls="prefer-help" aria-label="<?=h($t['preferInfo'])?>" data-i18n-attr="aria-label:preferInfo">i</button></div>
<p class="help" id="prefer-help" hidden<?=ti('preferHelp')?>><?=h($t['preferHelp'])?></p>
<p class="retention-note"><span<?=ti('retentionNote')?>><?=h($t['retentionNote'])?></span> <a<?=ti('learnMore')?> href="<?=h($faqUrl.'#retention')?>" data-lang-href><?=h($t['learnMore'])?></a></p></section>
<section class="create-col" aria-labelledby="create-when"><h2 id="create-when"><span class="num" id="step-when" data-number="2">2</span><span<?=ti('dates')?>><?=h($t['dates'])?></span></h2>
<div class="cal-head"><button type="button" class="cal-nav" id="cal-prev" aria-label="<?=h($t['prev'])?>" data-i18n-attr="aria-label:prev">‹</button><h3 id="cal-month" aria-live="polite"></h3><button type="button" class="cal-nav" id="cal-next" aria-label="<?=h($t['next'])?>" data-i18n-attr="aria-label:next">›</button><button type="button" class="cal-today" id="cal-today" disabled<?=ti('todayButton')?>><?=h($t['todayButton'])?></button></div>
<div class="calendar-grid" id="calendar-grid" role="group" aria-label="<?=h($t['dates'])?>" data-i18n-attr="aria-label:dates"></div>
<p class="tip"><span<?=ti('pickHint')?>><?=h($t['pickHint'])?></span> <span<?=ti('netHint')?>><?=h($t['netHint'])?></span></p>
<div class="picked"><h3 class="sr-only"><span<?=ti('picked')?>><?=h($t['picked'])?></span> <span id="selected-count">0</span></h3><p id="empty-dates" class="tip"<?=ti('noDates')?>><?=h($t['noDates'])?></p><div id="selected-dates"></div></div></section>
<div class="create-footer"><p id="create-status" role="status"></p><button class="primary" type="submit" id="create-button" disabled><span<?=ti('formCreate')?>><?=h($t['formCreate'])?></span> <span aria-hidden="true">→</span></button></div></form>
<?php elseif($storageUnavailable): ?><section class="surface center"><h1<?=ti('storageUnavailable')?>><?=h($t['storageUnavailable'])?></h1><a href="/" class="primary link-btn"<?=ti('back')?>><?=h($t['back'])?></a></section>
<?php elseif($expiredHost): ?><section class="surface center"><h1<?=ti('delete')?>><?=h($t['delete'])?></h1><p class="alert"<?=ti('deleteWarning')?>><?=h($t['deleteWarning'])?></p><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="delete"><div class="fields"><label for="delete-confirmation"<?=ti('deleteType')?>><?=h($t['deleteType'])?></label><input id="delete-confirmation" name="confirmation" required pattern="DELETE" autocomplete="off"></div><button type="submit" class="secondary"<?=ti('deleteConfirm')?>><?=h($t['deleteConfirm'])?></button></form></section>
<?php elseif(!$poll): ?><section class="surface center"><h1<?=ti('notFound')?>><?=h($t['notFound'])?></h1><a href="/" class="primary link-btn"<?=ti('back')?>><?=h($t['back'])?></a></section>
<?php else: ?>
<div class="poll-heading"><div class="poll-intro"><div class="poll-title-row"><h1><?=h($poll['title'])?></h1><div class="meta"><?php if($settings['location']!==''): ?><span>⌖ <?=h($settings['location'])?></span><?php endif; ?><span>▦ <span data-count="<?=count($poll['dates'])?>" data-forms="daysCount"><?=h(counted(count($poll['dates']),$t['daysCount']))?></span></span><span>◎ <span data-count="<?=count($poll['voters'])?>" data-forms="people"><?=h(counted(count($poll['voters']),$t['people']))?></span></span></div></div><?php if($poll['description']): ?><p><?=nl2br(h($poll['description']))?></p><?php endif; ?></div>
<?php $participantUrl=rtrim(current_url($staging),'/').poll_path($pollId); $hostUrl=$isHost?rtrim(current_url($staging),'/').poll_url($pollId,['manage'=>$manage]):''; ?>
<div class="poll-tools"><?php if(isset($_GET['edited']) && $isHost && $error==='' && $_SERVER['REQUEST_METHOD']==='GET'): ?><p class="saved-note edited-note" role="status">✓ <span<?=ti('changesSaved')?>><?=h($t['changesSaved'])?></span></p><?php endif; ?><?php if(isset($_GET['created']) && $isHost): ?><a class="created-hint" href="#manage-drawer" data-open-manage><span>✓ <span<?=ti('createdState')?>><?=h($t['createdState'])?></span></span> <strong><span<?=ti('saveHostHint')?>><?=h($t['saveHostHint'])?></span> →</strong></a><?php endif; ?>
<details class="copy-link main-action"><summary><span<?=ti('copyLink')?>><?=h($t['copyLink'])?></span></summary><input readonly value="<?=h($participantUrl)?>" aria-label="<?=h($t['participant'])?>" data-i18n-attr="aria-label:participant"></details>
</div></div>
<?php render_verdict($poll,$settings,$ranking??['ranked'=>[],'winners'=>[]],$t); ?>
<div class="board<?=$settings['allowOnline']?' with-online':''?><?=$poll['closed']?' is-closed':''?>">
<section class="surface votes" aria-labelledby="vote-title"><div class="card-head"><h2 id="vote-title" class="invite"><span aria-hidden="true">✎</span> <span<?=ti($poll['closed']?'closed':'voteNow')?>><?=h($poll['closed']?$t['closed']:$t['voteNow'])?></span></h2><div class="segmented" id="views" role="group" aria-label="<?=h($t['view'])?>" data-i18n-attr="aria-label:view" hidden><button type="button" data-view="date" aria-pressed="true"<?=ti('viewDate')?>><?=h($t['viewDate'])?></button><button type="button" data-view="best" aria-pressed="false"<?=ti('viewBest')?>><?=h($t['viewBest'])?></button><button type="button" data-view="cal" aria-pressed="false"<?=ti('viewCal')?>><?=h($t['viewCal'])?></button></div></div>
<?php if($showSaved): ?><p class="saved-note" role="status">✓ <span<?=ti('saved')?>><?=h($t['saved'])?></span></p><?php endif; ?>
<?php if(!$poll['closed']): ?>
<p class="visibility-notice" data-i18n="visibilityNotice"><?=h($t['visibilityNotice'])?></p>
<form method="post" id="vote-form"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="action" value="vote">
<div class="draft-offer" id="draft-offer" role="status" hidden><span<?=ti('draftFound')?>><?=h($t['draftFound'])?></span> <button type="button" class="link-button" id="draft-restore"<?=ti('draftRestore')?>><?=h($t['draftRestore'])?></button> <button type="button" class="link-button" id="draft-discard"<?=ti('draftDiscard')?>><?=h($t['draftDiscard'])?></button></div>
<div class="name-row"><input id="name" name="name" maxlength="60" required placeholder="<?=h($t['name'])?>" aria-label="<?=h($t['name'])?>" value="<?=h($existing['name']??'')?>" data-i18n-attr="placeholder:name;aria-label:name"><?php if($isHost): ?><button type="button" class="link-button" id="required-toggle" aria-expanded="false" hidden><span<?=ti('whoAttends')?>><?=h($t['whoAttends'])?></span> <span aria-hidden="true">▾</span></button><?php endif; ?></div>
<?php if($isHost): ?><div class="required-chips" id="required-chips" hidden></div><?php endif; ?>
<div class="answer-head" aria-hidden="true"><b><span<?=ti('yourAnswer')?>><?=h($t['yourAnswer'])?></span> →</b><div><span<?=ti('yes')?>><?=h($t['yes'])?></span><?php if($settings['allowMaybe']): ?><span<?=ti('laneIfNeeded')?>><?=h($t['laneIfNeeded'])?></span><?php endif; ?><span<?=ti('no')?>><?=h($t['no'])?></span><?php if($settings['allowOnline']||$settings['onlineDays']): ?><span class="online-label"<?=ti('online')?>><?=h($t['online'])?></span><?php endif; ?></div></div>
<div id="vote-rows">
<?php $signs=['yes'=>'✓','maybe'=>'?','no'=>'×']; $kinds=$settings['allowMaybe']?['yes','maybe','no']:['yes','no'];
$days=array_column($ranking['ranked']??[],null,'date');
foreach($poll['dates'] as $date): $day=$days[$date]; $net=$day['net']; $own=$existing['votes'][$date]??''; $ownOnline=$net||in_array($date,$existing['online']??[],true); ?>
<fieldset class="vote-row<?=$net?' net':''?><?=in_array($date,$ranking['winners'],true)&&count($poll['voters'])?' best':''?>" data-day="<?=h($date)?>"><legend class="sr-only" data-date="<?=h($date)?>"><?=h(date_label($date,$t))?></legend><span class="row-date"><span data-short-date="<?=h($date)?>"><?=h(date_short($date,$t))?></span><?php if($net): ?> <span title="<?=h($t['netDay'])?>" data-i18n-attr="title:netDay">○</span><?php endif; ?></span><span class="bar" aria-hidden="true"></span><span class="count" data-count-for="<?=h($date)?>"><?=$day['can'].'/'.$day['total']?></span><span class="answers">
<?php foreach($kinds as $kind): ?><label class="answer <?=$kind?>"><input aria-label="<?=h(date_label($date,$t).' · '.$t[$kind])?>" data-date="<?=h($date)?>" data-date-attr="aria-label" data-date-suffix="<?=$kind?>" type="radio" name="vote[<?=h($date)?>]" value="<?=$kind?>" <?=$own===$kind?'checked':''?> required><span aria-hidden="true"><?=$signs[$kind]?></span></label><?php endforeach; ?>
<?php if($net): ?><label class="answer online fixed" title="<?=h($t['netDay'])?>" data-i18n-attr="title:netDay"><input type="checkbox" checked disabled aria-label="<?=h(date_label($date,$t).' · '.$t['onlyOnline'])?>" data-date="<?=h($date)?>" data-date-attr="aria-label" data-date-suffix="onlyOnline"><span aria-hidden="true">○</span></label><?php elseif($settings['allowOnline']): ?><label class="answer online" title="<?=h($t['onlyOnline'])?>" data-i18n-attr="title:onlyOnline"><input type="checkbox" name="online[<?=h($date)?>]" value="1" aria-label="<?=h(date_label($date,$t).' · '.$t['onlyOnline'])?>" data-date="<?=h($date)?>" data-date-attr="aria-label" data-date-suffix="onlyOnline" <?=$own!==''&&$own!=='no'&&$ownOnline?'checked':''?>><span aria-hidden="true">○</span></label><?php elseif($settings['onlineDays']): ?><span class="answer spacer"></span><?php endif; ?>
</span></fieldset>
<?php endforeach; ?>
</div>
<div id="vote-calendar" hidden></div>
<div class="vote-footer"><input id="comment" name="comment" maxlength="200" placeholder="<?=h($t['commentPlaceholder'])?>" aria-label="<?=h($t['comment'])?>" value="<?=h($existing['comment']??'')?>" data-i18n-attr="placeholder:commentPlaceholder;aria-label:comment"><button type="button" id="fill-no" class="fill-no" hidden></button><button type="submit" class="primary" id="save-button"><span<?=ti($existing?'update':'save')?>><?=h($existing?$t['update']:$t['save'])?></span></button></div></form>
<?php endif; ?></section>
<section class="surface results" aria-labelledby="results-title"><div class="card-head"><h2 id="results-title"<?=ti('whoWhen')?>><?=h($t['whoWhen'])?></h2><?php if($isHost): ?><p id="must-hint" hidden<?=ti('mustHint')?>><?=h($t['mustHint'])?></p><?php endif; ?></div>
<?php if(count($poll['voters'])===0): ?><p class="muted" id="no-votes"<?=ti('none')?>><?=h($t['none'])?></p><?php endif; ?>
<div class="matrix-scroll" id="matrix" role="region" aria-label="<?=h($t['whoWhen'])?>" tabindex="0" data-i18n-attr="aria-label:whoWhen"<?=count($poll['voters'])===0?' hidden':''?>><?php if(count($poll['voters'])): ?><table class="results-matrix"><caption class="sr-only"><span<?=ti('results')?>><?=h($t['results'])?></span> — <?=h($poll['title'])?></caption><thead><tr><th scope="col"<?=ti('participants')?>><?=h($t['participants'])?></th><?php foreach($poll['dates'] as $date): ?><th scope="col" data-short-date="<?=h($date)?>"<?=in_array($date,$ranking['winners'],true)?' class="win"':''?>><?=h(date_short($date,$t))?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($poll['voters'] as $voter): ?><tr><th scope="row"><?=h($voter['name'])?></th><?php foreach($poll['dates'] as $date): $kind=answer_kind($voter,$date,$settings); ?><td<?=in_array($date,$ranking['winners'],true)?' class="win"':''?>><span class="tile <?=h($kind)?>"><span aria-hidden="true"><?=NOXPOLL_SIGNS[$kind]?></span><span class="sr-only"<?=ti(NOXPOLL_KIND_KEYS[$kind])?>><?=h($t[NOXPOLL_KIND_KEYS[$kind]])?></span></span></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table><?php endif; ?></div>
<div class="comments" id="comments"><?php foreach($poll['voters'] as $voter): if(($voter['comment']??'')!==''): ?><p><b><?=h($voter['name'])?></b> <?=h($voter['comment'])?></p><?php endif; endforeach; ?></div></section>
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
<?php endif; ?></main><footer class="tbx"><nav class="tbx-tools" aria-label="Toolbox"><span class="tbx-label">Toolbox:</span><a class="tbx-app" href="https://easytimer.at/" target="_blank" rel="noopener noreferrer"><img src="/assets/toolbox-easytimer.ico" alt="" width="14" height="14">easyTimer</a><a class="tbx-app tbx-here" href="/"><img src="/assets/favicon.svg" alt="" width="14" height="14">NoxPoll</a><a class="tbx-app" href="https://planning-poker.at/" target="_blank" rel="noopener noreferrer"><img src="/assets/toolbox-planning-poker.png" alt="" width="14" height="14">Planning Poker</a></nav><div class="tbx-meta"><span>Crafted with <span class="footer-heart" role="img" aria-label="love">&#x2665;&#xFE0E;</span> by <a href="https://rolandseper.at" target="_blank" rel="noopener noreferrer">Roland B. Seper</a> | <a href="https://rbsnet.at" target="_blank" rel="noopener noreferrer">rbsnet.at</a> © 2026</span><span class="tbx-legal"><a href="<?=h($imprintUrl)?>" data-lang-href<?=ti('menuImprint')?>><?=h($t['menuImprint'])?></a><a href="<?=h($privacyUrl)?>" data-lang-href<?=ti('menuPrivacy')?>><?=h($t['menuPrivacy'])?></a></span></div></footer>
<script type="application/json" id="ui-dictionary"><?=json_encode(array_intersect_key($t,array_flip(['copy','copied','remove','months','weekdays','shortMonths','shortDays','longDays','languageError','daysCount','answersCount','responses','commentNotes','netDay','allSet','stillOpen','missingTitle','missingDate','costDates','netCount','noDates','leading','tie','closedShort','previewNote','noneFits','canAll','canSome','ofOnline','confirmed','confirmedMin','openShort','openMax','netResult','cannot','otherwise','and','fillNoOne','fillNoMany','savedState','mustAttend','you','openAnswer','yesOnline','maybeOnline','yes','maybe','no','calHint','keysHint','none','results','participants','save','update','copyLink','backToPoll','backToCreate'])), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE)?></script>
</body></html>
