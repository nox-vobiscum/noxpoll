<?php
declare(strict_types=1);

/**
 * Texts of the information pages (About, FAQ, Imprint, Privacy) in both languages. Keep them equivalent.
 * Static, trusted HTML: nothing from a request or a poll may ever be inserted here.
 */
function info_article(string $page, string $language): string {
    return NOXPOLL_INFO[$language][$page];
}

const NOXPOLL_INFO = [
'de' => [
'about' => <<<'HTML'
<h1>Über NoxPoll</h1>
<p class="info-lead">Finde mit anderen einen Termin. Kostenlos, ohne Konto und ohne Werbung.</p>
<h2>So geht es</h2>
<ol>
<li><b>Umfrage erstellen:</b> Gib einen Titel ein und wähle im Kalender die Tage, die infrage kommen.</li>
<li><b>Verwaltungslink sichern:</b> Nur mit diesem privaten Link kannst du die Umfrage später ändern, schließen oder löschen.</li>
<li><b>Teilnahme-Link verschicken:</b> Alle, die ihn haben, können abstimmen.</li>
<li><b>Ergebnis ansehen:</b> NoxPoll zeigt, welcher Tag am besten passt und wer wann kann.</li></ol>
<h2>Gut zu wissen</h2>
<ul>
<li>NoxPoll fragt ganze Tage ab, auf Wunsch auch Uhrzeiten.</li>
<li>Alle mit dem Teilnahme-Link sehen Namen, Antworten und Kommentare.</li>
<li>Umfragen werden automatisch gelöscht. <a href="/de/faq/#retention">Wann genau?</a></li></ul>
<h2>Wer dahintersteckt</h2>
<p>NoxPoll ist ein privates, nichtkommerzielles Projekt von Roland B. Seper.</p>
HTML,
'faq' => <<<'HTML'
<h1>Häufige Fragen</h1>
<h2>Abstimmen</h2>
<details><summary>Brauche ich ein Konto?</summary>
<div>
<p>Nein, weder zum Erstellen noch zum Abstimmen.</p></div>
</details>
<details><summary>Was bedeuten „Wenn nötig“ und „Online“?</summary>
<div>
<p>„Wenn nötig“ heißt: Der Tag passt dir nicht gut, du könntest aber. „Online“ heißt: Du kannst teilnehmen, aber nicht vor Ort. Beides gibt es nur, wenn die Umfrage es zulässt.</p></div>
</details>
<details><summary>Was bedeuten die Punkte beim Ergebnis?</summary>
<div>
<p>Jeder Punkt ist eine Person. Grün: kann. Gelb: wenn nötig. Roter Ring: kann nicht. Blauer Ring: nur online. Gelber Ring: wenn nötig, nur online. Wer zu diesem Tag noch nichts angegeben hat, bekommt keinen Punkt.</p>
<p>Oben steht immer nur ein Favorit. Sind mehrere Tage gleich gut, ist es der früheste, und daneben steht zum Beispiel „+2 gleichauf“. Ein Klick auf das Ergebnis zeigt alle anderen Tage.</p></div>
</details>
<details><summary>Kann ich meine Antwort ändern?</summary>
<div>
<p>Ja, solange die Umfrage offen ist. Öffne einfach wieder den Teilnahme-Link. Im selben Browser erkennt dich NoxPoll von selbst.</p>
<p>In einem anderen Browser oder auf einem anderen Gerät brauchst du deinen Teilnahme-Code. Du siehst ihn nach dem Abstimmen und später jederzeit im selben Browser. Notiere, fotografiere oder kopiere ihn. Gib ihn nicht weiter: Wer den Code hat, kann deine Antwort ändern oder löschen. Verlorene Codes kann niemand wiederherstellen.</p>
<p>Antworten, die vor der Einführung der Codes gespeichert wurden, haben keinen Code. Sie lassen sich nur im selben Browser ändern.</p></div>
</details>
<details><summary>Kann ich meine Antwort löschen?</summary>
<div>
<p>Ja, solange die Umfrage offen ist: mit „Meine Antwort löschen“ unter deiner Antwort. Auf einem anderen Gerät gibst du zuerst deinen Teilnahme-Code ein. Name, Antworten und Kommentar werden gelöscht. Alle sehen nur, dass eine Antwort zurückgezogen wurde, ohne Name und Zeitpunkt.</p>
<p>Ist die Umfrage geschlossen oder der Code verloren, schreib an <a href="mailto:kontakt@rbsnet.at">kontakt@rbsnet.at</a> und schick den Link zur Umfrage mit.</p></div>
</details>
<details><summary>Wer sieht, was ich eintrage?</summary>
<div>
<p>Alle, die den Teilnahme-Link haben, sehen deinen Namen, deine Antworten und deinen Kommentar. Der Link kann weitergeleitet werden. Ein Vorname oder Spitzname reicht.</p></div>
</details>
<h2>Eine Umfrage verwalten</h2>
<details><summary>Wozu dient der Verwaltungslink?</summary>
<div>
<p>Er ist dein Schlüssel zur Umfrage. Damit bearbeitest, schließt oder löschst du sie. Gib ihn nicht weiter: Wer ihn hat, kann dasselbe wie du.</p></div>
</details>
<details><summary>Ich habe den Verwaltungslink verloren. Was nun?</summary>
<div>
<p>Er lässt sich nicht wiederherstellen. Die Umfrage läuft weiter und wird automatisch gelöscht, du kannst sie aber nicht mehr ändern. Vielleicht findest du den Link noch im Verlauf deines Browsers.</p></div>
</details>
<details><summary>Was kann ich nachträglich ändern?</summary>
<div>
<p>Titel, Beschreibung und Ort. Die Termine lassen sich nicht mehr ändern. Dafür brauchst du eine neue Umfrage.</p></div>
</details>
<details><summary>Wie findet NoxPoll den besten Termin?</summary>
<div>
<p>Vorne liegt der Tag, an dem die wenigsten fehlen. Mit „Vor Ort bevorzugen“ zählen zwei Antworten „nur online“ so viel wie eine Absage. Bei Gleichstand steht der früheste Tag oben, die anderen siehst du mit einem Klick auf das Ergebnis. Die Entscheidung triffst du.</p></div>
</details>
<details><summary>Bekomme ich eine Nachricht, wenn jemand abstimmt?</summary>
<div>
<p>Nein. NoxPoll verschickt keine E-Mails. Öffne die Umfrage, um den aktuellen Stand zu sehen. Solange sie geöffnet ist, erscheinen neue Antworten nach wenigen Sekunden von selbst.</p></div>
</details>
<details><summary>Kann ich auch Uhrzeiten abfragen?</summary>
<div>
<p>Ja. Schalte beim Erstellen „Uhrzeiten abfragen“ ein und gib die Zeiten einmal für alle Tage ein. Das Ende ist optional, und einzelne Tage kannst du anpassen oder ohne feste Uhrzeit lassen.</p>
<p>Die Uhrzeiten gelten für die Zeitzone des Geräts, auf dem die Umfrage erstellt wurde. Steht ein Gerät beim Abstimmen auf einer anderen Zeitzone, zeigt NoxPoll einen Hinweis. Umgerechnet wird nichts.</p></div>
</details>
<details><summary>Wie viele Termine und Personen sind möglich?</summary>
<div>
<p>Bis zu 24 Tage und 100 Personen pro Umfrage. Mit Uhrzeiten sind es höchstens 40 Termine und 8 Uhrzeiten pro Tag.</p></div>
</details>
<h2>Ablauf und Löschung</h2>
<details open id="retention"><summary>Wie lange ist meine Umfrage verfügbar?</summary>
<div>
<ul>
<li>Eine offene Umfrage läuft <b>180 Tage</b> nach dem Erstellen ab.</li>
<li>Eine geschlossene Umfrage läuft <b>30 Tage</b> nach dem Schließen ab.</li>
<li>Öffnest du sie wieder, gilt die ursprüngliche Frist von 180 Tagen weiter.</li></ul>
<p>Bearbeiten verlängert die Frist nicht.</p></div>
</details>
<details><summary>Was passiert nach dem Ablauf?</summary>
<div>
<p>Die Umfrage ist sofort nicht mehr erreichbar. Kurz danach werden alle Daten vom Server gelöscht, meist innerhalb eines Tages. In Sicherungskopien können sie noch eine Zeit lang enthalten sein.</p></div>
</details>
<details><summary>Kann ich früher löschen?</summary>
<div>
<p>Ja, jederzeit über den Verwaltungslink. Umfrage und Antworten sind dann sofort weg.</p></div>
</details>
HTML,
'imprint' => <<<'HTML'
<h1>Impressum</h1>
<p class="info-lead">Offenlegung nach § 25 Mediengesetz (Österreich)</p>
<h2>Medieninhaber und Betreiber</h2>
<p>Roland B. Seper<br>2460 Bruckneudorf, Österreich</p>
<h2>Kontakt</h2>
<p><a href="mailto:kontakt@rbsnet.at">kontakt@rbsnet.at</a></p>
<h2>Zweck</h2>
<p>Kostenloses Werkzeug, um mit anderen einen Termin zu finden. NoxPoll ist ein privates Projekt ohne Gewinnabsicht.</p>
HTML,
'privacy' => <<<'HTML'
<h1>Datenschutz</h1>
<div class="info-note">
<h2>Kurz gesagt</h2>
<ul>
<li>NoxPoll speichert nur, was du in eine Umfrage einträgst.</li>
<li>Wer den Teilnahme-Link hat, sieht Namen, Antworten und Kommentare.</li>
<li>Umfragen werden automatisch gelöscht: nach 180 Tagen, geschlossene nach 30 Tagen.</li>
<li>Es gibt kein Konto, kein Tracking und keine Werbung.</li></ul>
</div>
<h2>Verantwortlich</h2>
<p>Roland B. Seper, 2460 Bruckneudorf, Österreich<br><a href="mailto:kontakt@rbsnet.at">kontakt@rbsnet.at</a></p>
<h2>Umfragen und Antworten</h2>
<dl>
<dt>Wenn du eine Umfrage erstellst</dt>
<dd>Titel, Beschreibung, Ort, Termine, Einstellungen, bei Umfragen mit Uhrzeiten die Zeitzone deines Geräts, Zeitpunkt des Erstellens und Schließens</dd>
<dt>Wenn du abstimmst</dt>
<dd>dein Name, deine Antworten, dein Kommentar, Zeitpunkt der letzten Änderung</dd></dl>
<p>Dazu kommen verschlüsselte Prüfwerte (Hashwerte). An ihnen erkennt NoxPoll den Verwaltungslink, deinen Browser und deinen Teilnahme-Code, ohne die Schlüssel oder den Code selbst zu speichern. Ziehst du deine Antwort zurück, bleibt nur die Anzahl der zurückgezogenen Antworten gespeichert.</p>
<p>Ich verarbeite diese Daten, um die Umfrage durchzuführen und das Ergebnis zu zeigen. Rechtsgrundlage ist das berechtigte Interesse, dir und den anderen Teilnehmenden genau diese Funktion anzubieten (Art. 6 Abs. 1 lit. f DSGVO).</p>
<p>Deine Angaben sind freiwillig. Ohne einen Namen kannst du aber nicht abstimmen. Es muss nicht dein echter Name sein. Trage bitte nichts Vertrauliches ein, zum Beispiel keine Angaben zur Gesundheit.</p>
<h2>Wer die Daten sieht</h2>
<p>Alle, die den Teilnahme-Link haben. Der Link kann weitergeleitet werden. Außerdem haben der Hosting-Anbieter und ich technisch Zugriff auf den Server.</p>
<h2>Wann gelöscht wird</h2>
<ul>
<li>Offene Umfragen laufen 180 Tage nach dem Erstellen ab, geschlossene 30 Tage nach dem Schließen.</li>
<li>Abgelaufene Umfragen sind sofort gesperrt. Gelöscht werden sie beim ersten Aufruf der Website am folgenden Tag.</li>
<li>Wer den Verwaltungslink hat, kann die Umfrage jederzeit löschen.</li>
<li>Deine eigene Antwort kannst du löschen, solange die Umfrage offen ist. Danach lösche ich sie auf Anfrage.</li></ul>
<p>In Sicherungskopien können gelöschte Daten noch enthalten sein, bis die Kopien überschrieben werden. Beim Hosting-Anbieter dauert das etwa vier Wochen. Ich verwende sie nur, um NoxPoll nach einem Ausfall wiederherzustellen.</p>
<h2>Cookies und Speicher im Browser</h2>
<dl>
<dt>PHPSESSID <small>Cookie, bis du den Browser schließt</small></dt>
<dd>schützt Formulare vor Missbrauch und merkt sich den Rückweg zur Umfrage</dd>
<dt>noxpoll_lang <small>Cookie, 1 Jahr</small></dt>
<dd>deine Sprache</dd>
<dt>noxpoll_v_… <small>Cookie, 1 Jahr</small></dt>
<dd>dein Teilnahme-Code, damit du deine Antwort später ändern oder löschen kannst</dd>
<dt>Darstellung <small>bleibt, bis du sie änderst</small></dt>
<dd>hell, dunkel oder System</dd>
<dt>Entwürfe und Rückweg <small>bis du den Tab schließt</small></dt>
<dd>nicht gespeicherte Eingaben und die zuletzt geöffnete Umfrage, beim Ersteller samt Verwaltungslink</dd></dl>
<p>All das ist nötig, damit NoxPoll funktioniert und sich deine Auswahl merkt. Eine Einwilligung ist dafür nicht erforderlich (§ 165 Abs. 3 TKG 2021). Du kannst alles in den Einstellungen deines Browsers löschen.</p>
<h2>Schutz vor Missbrauch</h2>
<p>Damit niemand massenhaft Umfragen oder Stimmen anlegt, zählt NoxPoll die Versuche pro Internetanschluss. Gespeichert wird nicht deine IP-Adresse, sondern ein daraus berechneter Prüfwert. Er gilt beim Erstellen eine Stunde, beim Abstimmen und bei der Eingabe eines Teilnahme-Codes zehn Minuten und wird danach bei der nächsten Zählung entfernt. Rechtsgrundlage ist das berechtigte Interesse am Schutz vor Missbrauch (Art. 6 Abs. 1 lit. f DSGVO).</p>
<h2>Aufruf der Website und Hosting</h2>
<p>Die Website liegt bei ALL-INKL.COM – Neue Medien Münnich in Deutschland. Damit eine Seite bei dir ankommt, verarbeitet der Anbieter technische Verbindungsdaten wie deine IP-Adresse. Solange du eine Umfrage geöffnet und im Blick hast, fragt die Seite alle paar Sekunden nach neuen Antworten, auch dabei fallen diese Daten an. Rechtsgrundlage ist das berechtigte Interesse an einem zuverlässigen und sicheren Betrieb (Art. 6 Abs. 1 lit. f DSGVO).</p>
<p>Tritt ein technischer Fehler auf, schreibt der Server eine Meldung in ein Fehlerprotokoll. Zugriffsprotokolle sind ausgeschaltet. Zur Abwehr von Angriffen kann der Anbieter trotzdem kurzfristig Verbindungsdaten festhalten. Mehr dazu in den <a href="https://all-inkl.com/datenschutzinformationen/" target="_blank" rel="noopener noreferrer">Datenschutzinformationen von ALL-INKL</a>.</p>
<h2>Wenn du mir schreibst</h2>
<p>Schickst du eine E-Mail, verwende ich deine Adresse und den Inhalt, um dir zu antworten. Rechtsgrundlage ist mein berechtigtes Interesse, Anfragen zu beantworten (Art. 6 Abs. 1 lit. f DSGVO). Ich lösche die Nachricht, sobald die Sache erledigt ist und keine gesetzliche Pflicht zur Aufbewahrung besteht.</p>
<p>Das Postfach liegt bei Google (Gmail). Dabei können Daten in die USA gelangen. Google stützt sich dafür auf das EU-US Data Privacy Framework und auf Standardvertragsklauseln der EU. Mehr dazu in der <a href="https://policies.google.com/privacy" target="_blank" rel="noopener noreferrer">Datenschutzerklärung von Google</a>.</p>
<h2>Kein Tracking, keine Werbung</h2>
<p>Es gibt keine Besucherstatistik, keine Werbung und keine eingebetteten Inhalte fremder Anbieter. Links zu anderen Websites werden erst aufgerufen, wenn du sie anklickst. Dort gilt deren Datenschutzerklärung.</p>
<h2>Deine Rechte</h2>
<p>Du kannst Auskunft über deine Daten verlangen, sie berichtigen, löschen oder einschränken lassen und sie in einem gängigen Format erhalten, soweit die gesetzlichen Voraussetzungen vorliegen. Schreib dafür an <a href="mailto:kontakt@rbsnet.at">kontakt@rbsnet.at</a>. Hilfreich ist der Link zur Umfrage, damit ich deine Antwort finde.</p>
<div class="info-note">
<h3>Widerspruchsrecht</h3>
<p>Verarbeitungen, die auf einem berechtigten Interesse beruhen, kannst du aus Gründen, die sich aus deiner besonderen Situation ergeben, jederzeit widersprechen. Eine formlose E-Mail genügt.</p></div>
<p>Wenn du meinst, dass deine Daten nicht richtig behandelt werden, kannst du dich bei der <a href="https://www.dsb.gv.at/" target="_blank" rel="noopener noreferrer">Österreichischen Datenschutzbehörde</a> beschweren (Barichgasse 40–42, 1030 Wien, dsb@dsb.gv.at) oder bei der Behörde deines Wohnorts.</p>
<p>Entscheidungen über dich trifft kein automatisiertes Verfahren, und es wird kein Profil erstellt.</p>
<p class="info-date">Stand: Jänner 2027</p>
HTML,
],
'en' => [
'about' => <<<'HTML'
<h1>About NoxPoll</h1>
<p class="info-lead">Find a date together with others. Free, without an account and without advertising.</p>
<h2>How it works</h2>
<ol>
<li><b>Create a poll:</b> Enter a title and pick the possible days in the calendar.</li>
<li><b>Save the host link:</b> Only this private link lets you edit, close or delete the poll later.</li>
<li><b>Send the participant link:</b> Everyone who has it can vote.</li>
<li><b>See the result:</b> NoxPoll shows which day suits best and who is available when.</li></ol>
<h2>Good to know</h2>
<ul>
<li>NoxPoll asks about whole days and, if you like, about times.</li>
<li>Everyone with the participant link sees names, answers and comments.</li>
<li>Polls are deleted automatically. <a href="/en/faq/#retention">When exactly?</a></li></ul>
<h2>Who is behind it</h2>
<p>NoxPoll is a private, non-commercial project by Roland B. Seper.</p>
HTML,
'faq' => <<<'HTML'
<h1>Frequently asked questions</h1>
<h2>Voting</h2>
<details><summary>Do I need an account?</summary>
<div>
<p>No, neither to create a poll nor to vote.</p></div>
</details>
<details><summary>What do “If needed” and “Online” mean?</summary>
<div>
<p>“If needed” means: the day does not suit you well, but you could make it. “Online” means: you can take part, but not on site. Both only appear if the poll allows them.</p></div>
</details>
<details><summary>What do the dots in the result mean?</summary>
<div>
<p>Each dot is one person. Green: can. Yellow: if needed. Red ring: cannot. Blue ring: online only. Yellow ring: if needed, online only. Anyone who has not answered for this day yet gets no dot.</p>
<p>The top always shows one favourite only. If several days are equally good, it is the earliest one, with a note such as “+2 equally good” next to it. Click the result to see all other days.</p></div>
</details>
<details><summary>Can I change my answer?</summary>
<div>
<p>Yes, as long as the poll is open. Simply open the participant link again. In the same browser NoxPoll recognises you automatically.</p>
<p>In another browser or on another device you need your participant code. You see it after voting and at any time later in the same browser. Write it down, photograph it or copy it. Do not pass it on: anyone who has the code can change or delete your answer. Nobody can restore a lost code.</p>
<p>Answers saved before codes were introduced have no code. They can only be changed in the same browser.</p></div>
</details>
<details><summary>Can I delete my answer?</summary>
<div>
<p>Yes, as long as the poll is open: with “Delete my answer” below your answer. On another device, enter your participant code first. Your name, answers and comment are deleted. Everyone only sees that an answer was withdrawn, without name or time.</p>
<p>If the poll is closed or the code is lost, write to <a href="mailto:kontakt@rbsnet.at">kontakt@rbsnet.at</a> and include the link to the poll.</p></div>
</details>
<details><summary>Who sees what I enter?</summary>
<div>
<p>Everyone who has the participant link sees your name, your answers and your comment. The link can be forwarded. A first name or nickname is enough.</p></div>
</details>
<h2>Managing a poll</h2>
<details><summary>What is the host link for?</summary>
<div>
<p>It is your key to the poll. You use it to edit, close or delete the poll. Do not pass it on: whoever has it can do the same as you.</p></div>
</details>
<details><summary>I lost the host link. What now?</summary>
<div>
<p>It cannot be restored. The poll keeps running and is deleted automatically, but you can no longer change it. You may still find the link in your browser history.</p></div>
</details>
<details><summary>What can I change afterwards?</summary>
<div>
<p>Title, description and location. The dates can no longer be changed. For that you need a new poll.</p></div>
</details>
<details><summary>How does NoxPoll find the best date?</summary>
<div>
<p>The day with the fewest people missing comes first. With “Prefer on site”, two “online only” answers weigh as much as one “No”. If there is a tie, the earliest day is at the top; click the result to see the others. The decision is yours.</p></div>
</details>
<details><summary>Do I get a message when someone votes?</summary>
<div>
<p>No. NoxPoll does not send emails. Open the poll to see where things stand. While it is open, new answers appear by themselves within a few seconds.</p></div>
</details>
<details><summary>Can I ask about times too?</summary>
<div>
<p>Yes. Switch on “Ask about times” when creating the poll and enter the times once for all days. The end is optional, and you can adjust single days or leave them without a set time.</p>
<p>Times are in the time zone of the device that created the poll. If a device is set to another time zone when voting, NoxPoll says so. Nothing is converted.</p></div>
</details>
<details><summary>How many dates and people are possible?</summary>
<div>
<p>Up to 24 days and 100 people per poll. With times, up to 40 dates and 8 times per day.</p></div>
</details>
<h2>Expiry and deletion</h2>
<details open id="retention"><summary>How long is my poll available?</summary>
<div>
<ul>
<li>An open poll expires <b>180 days</b> after it was created.</li>
<li>A closed poll expires <b>30 days</b> after it was closed.</li>
<li>If you reopen it, the original period of 180 days applies again.</li></ul>
<p>Editing does not extend the period.</p></div>
</details>
<details><summary>What happens after it expires?</summary>
<div>
<p>The poll can no longer be opened from that moment. Shortly afterwards all data is deleted from the server, usually within a day. It may remain in backup copies for some time.</p></div>
</details>
<details><summary>Can I delete it earlier?</summary>
<div>
<p>Yes, at any time with the host link. The poll and its answers are then gone immediately.</p></div>
</details>
HTML,
'imprint' => <<<'HTML'
<h1>Imprint</h1>
<p class="info-lead">Disclosure under section 25 of the Austrian Media Act</p>
<h2>Media owner and operator</h2>
<p>Roland B. Seper<br>2460 Bruckneudorf, Austria</p>
<h2>Contact</h2>
<p><a href="mailto:kontakt@rbsnet.at">kontakt@rbsnet.at</a></p>
<h2>Purpose</h2>
<p>A free tool for finding a date together with others. NoxPoll is a private, non-profit project.</p>
HTML,
'privacy' => <<<'HTML'
<h1>Privacy Policy</h1>
<div class="info-note">
<h2>In short</h2>
<ul>
<li>NoxPoll only stores what you enter in a poll.</li>
<li>Whoever has the participant link sees names, answers and comments.</li>
<li>Polls are deleted automatically: after 180 days, closed ones after 30 days.</li>
<li>There is no account, no tracking and no advertising.</li></ul>
</div>
<h2>Who is responsible</h2>
<p>Roland B. Seper, 2460 Bruckneudorf, Austria<br><a href="mailto:kontakt@rbsnet.at">kontakt@rbsnet.at</a></p>
<h2>Polls and answers</h2>
<dl>
<dt>When you create a poll</dt>
<dd>title, description, location, dates, settings, for polls with times the time zone of your device, time of creation and closing</dd>
<dt>When you vote</dt>
<dd>your name, your answers, your comment, time of the last change</dd></dl>
<p>In addition there are encrypted check values (hashes). They let NoxPoll recognise the host link, your browser and your participant code without storing the keys or the code themselves. If you withdraw your answer, only the number of withdrawn answers remains stored.</p>
<p>I process this data to run the poll and show the result. The legal basis is the legitimate interest in offering exactly this function to you and the other participants (Art. 6(1)(f) GDPR).</p>
<p>What you enter is voluntary. Without a name, however, you cannot vote. It does not have to be your real name. Please do not enter anything confidential, for example nothing about health.</p>
<h2>Who sees the data</h2>
<p>Everyone who has the participant link. The link can be forwarded. In addition, the hosting provider and I have technical access to the server.</p>
<h2>When data is deleted</h2>
<ul>
<li>Open polls expire 180 days after creation, closed ones 30 days after closing.</li>
<li>Expired polls are blocked immediately. They are deleted when the website is first visited on the following day.</li>
<li>Whoever has the host link can delete the poll at any time.</li>
<li>You can delete your own answer while the poll is open. After that I delete it on request.</li></ul>
<p>Deleted data may remain in backup copies until these are overwritten. At the hosting provider this takes about four weeks. I use them only to restore NoxPoll after a failure.</p>
<h2>Cookies and browser storage</h2>
<dl>
<dt>PHPSESSID <small>cookie, until you close the browser</small></dt>
<dd>protects forms against misuse and remembers the way back to the poll</dd>
<dt>noxpoll_lang <small>cookie, 1 year</small></dt>
<dd>your language</dd>
<dt>noxpoll_v_… <small>cookie, 1 year</small></dt>
<dd>your participant code, so that you can change or delete your answer later</dd>
<dt>Appearance <small>stays until you change it</small></dt>
<dd>light, dark or system</dd>
<dt>Drafts and way back <small>until you close the tab</small></dt>
<dd>unsaved input and the last poll you opened, including the host link for its creator</dd></dl>
<p>All of this is necessary for NoxPoll to work and to remember your choices. It does not require consent (section 165(3) of the Austrian Telecommunications Act 2021). You can delete everything in your browser settings.</p>
<h2>Protection against misuse</h2>
<p>To stop anyone from creating polls or votes in bulk, NoxPoll counts the attempts per internet connection. It does not store your IP address but a check value calculated from it. This value is valid for one hour when creating a poll and ten minutes when voting or entering a participant code, and is then removed at the next count. The legal basis is the legitimate interest in protection against misuse (Art. 6(1)(f) GDPR).</p>
<h2>Visiting the website and hosting</h2>
<p>The website is hosted by ALL-INKL.COM – Neue Medien Münnich in Germany. To deliver a page to you, the provider processes technical connection data such as your IP address. While you have a poll open and in view, the page asks for new answers every few seconds, which involves the same data. The legal basis is the legitimate interest in reliable and secure operation (Art. 6(1)(f) GDPR).</p>
<p>If a technical error occurs, the server writes a message to an error log. Access logs are switched off. To fend off attacks, the provider may still keep connection data for a short time. More in the <a href="https://all-inkl.com/datenschutzinformationen/" target="_blank" rel="noopener noreferrer">ALL-INKL privacy information</a> (in German).</p>
<h2>If you write to me</h2>
<p>If you send an email, I use your address and its content to reply to you. The legal basis is my legitimate interest in answering enquiries (Art. 6(1)(f) GDPR). I delete the message once the matter is settled and no law requires me to keep it.</p>
<p>The mailbox is hosted by Google (Gmail). Data may reach the USA in the process. For this, Google relies on the EU-US Data Privacy Framework and on the EU’s standard contractual clauses. More in <a href="https://policies.google.com/privacy" target="_blank" rel="noopener noreferrer">Google’s privacy policy</a>.</p>
<h2>No tracking, no advertising</h2>
<p>There are no visitor statistics, no advertising and no embedded content from other providers. Links to other websites are only opened when you click them. Their own privacy policies apply there.</p>
<h2>Your rights</h2>
<p>You can ask for access to your data, have it corrected, deleted or restricted, and receive it in a common format, as far as the legal conditions are met. To do so, write to <a href="mailto:kontakt@rbsnet.at">kontakt@rbsnet.at</a>. It helps to include the link to the poll so that I can find your answer.</p>
<div class="info-note">
<h3>Right to object</h3>
<p>You can object at any time, on grounds relating to your particular situation, to processing that is based on a legitimate interest. An informal email is enough.</p></div>
<p>If you believe your data is not being handled properly, you can complain to the <a href="https://www.dsb.gv.at/" target="_blank" rel="noopener noreferrer">Austrian Data Protection Authority</a> (Barichgasse 40–42, 1030 Vienna, dsb@dsb.gv.at) or to the authority where you live.</p>
<p>No automated process makes decisions about you, and no profile is created.</p>
<p class="info-date">Last updated: January 2027</p>
HTML,
],
];
