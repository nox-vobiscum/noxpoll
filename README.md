# EasyPoll (working title)

**Simple polls. Thoughtful decisions.**

EasyPoll ist der vorläufige Arbeitstitel eines unabhängigen, kostenlosen Abstimmungstools im Umfeld der **Facilitator Toolbox**. Die Anwendung soll gemeinschaftliche Entscheidungen möglichst einfach machen – ohne Werbung, künstliche Premium-Grenzen oder eine grundsätzliche Anmeldepflicht.

> **Projektstatus:** Konzeptphase. Es gibt noch keine veröffentlichte Anwendung und keine festgelegte technische Architektur. Produktname und Branding sind vorläufig.

## Vision

Eine Poll soll sich spontan in wenigen Schritten erstellen und per Link teilen lassen. Gleichzeitig soll das fachliche Konzept später unterschiedliche Fragen und Antwortmechaniken innerhalb derselben Poll unterstützen – ohne die einfache Nutzung zu verlieren.

**Leitgedanke:** *Best of all worlds, sharply consolidated.* Dies ist eine interne Produktmaxime, kein Anspruch, sämtliche Funktionen anderer Plattformen abzubilden.

## Erstes MVP: Terminfindung

Der erste vollständig nutzbare Anwendungsfall ist eine klassische, asynchrone Terminabstimmung:

- Ein Host erstellt eine Poll mit möglichen Terminen bzw. Zeitfenstern und teilt einen Teilnahme-Link.
- Teilnehmende stimmen ohne Login mit **Ja / Nein / Vielleicht** ab und können ihre eigenen Antworten später ändern.
- Der Host behält die Verwaltungshoheit und bestimmt, ob Teilnehmende zusätzliche Optionen vorschlagen dürfen: **nicht erlaubt**, **sofort übernehmen** oder **erst nach Freigabe**.
- Der Host steuert die Sichtbarkeit von Zwischenergebnissen, verwaltet die Poll und kann sie abschließen.
- Ergebnisse machen die gemeinsame Terminentscheidung nachvollziehbar.

Dies ist ein **geplanter Funktionsumfang**, keine Aussage über bereits implementierte Features. Detailregeln und MVP-Grenzen werden vor der Umsetzung weiter geklärt.

## Erweiterungsrichtung

Die Architektur soll Erweiterungen ermöglichen, ohne sie vorzeitig vollständig zu implementieren:

- **Mehrere Fragen in einer Poll**, auch mit unterschiedlichen Abstimmungsformen (z. B. Termin, Ort und Musikwunsch).
- **Weitere Antwortmechaniken:** Einzel-/Mehrfachauswahl, Skalen, Freitext, Zahlen, Bewertungen, kumulative Punktevergabe (Dot Voting) und gegebenenfalls Rankings.
- **Conditional Polling:** Frühere Antworten beeinflussen individuell die Verfügbarkeit späterer Optionen oder Fragen. Nicht verfügbare Elemente bleiben sichtbar, aber deaktiviert und begründet; frühere Antworten bleiben änderbar.
- **Live Polling:** Später facilitator-gesteuerte Fragen und Ergebnisdarstellungen für Veranstaltungen, neben der asynchronen Nutzung.
- **Optionale Anmeldung:** Zusätzlicher Komfort und geräteübergreifende Verwaltung, wenn Authentifizierung einen spürbaren Mehrwert bietet; Google Auth ist eine mögliche spätere Integration.

## Produktprinzipien

1. **Anonymous first:** So viel wie sinnvoll möglich ohne Konto oder Login.
2. **Host owns, participants contribute:** Der Ersteller kontrolliert die Poll; Beteiligungsmöglichkeiten sind konfigurierbar.
3. **Einfachheit vor Funktionsfülle:** Wenige Schritte für Standardaufgaben, erweiterte Einstellungen bei Bedarf.
4. **Eigenständig und kostenlos:** Keine Werbung, keine künstlichen Premium-Schranken; Betrieb möglichst mit bestehender, kostenarmer Infrastruktur.
5. **Modular, aber nicht überentwickelt:** Gemeinsame fachliche Konzepte, spezialisierte Regeln und Auswertungen; Erweiterbarkeit ohne Architekturmonster.
6. **Gute UX:** Mobil nutzbar, barrierearm, tastaturbedienbar, mit Deutsch/Englisch als Ziel.
7. **Eigenständige Umsetzung:** Andere Tools dienen der funktionalen Orientierung, nicht als Quelle für zu kopierenden Code, Inhalte oder Gestaltung.

## Facilitator Toolbox

EasyPoll soll unabhängig funktionieren – spontan und live ebenso wie langfristig geplant und asynchron. Gleichzeitig soll es sich in eine Familie eigenständiger Werkzeuge einfügen:

- **[EasyTimer](https://easytimer.at/):** Workshop-Rundowns, Timeboxes und Facilitator-Notizen.
- **[RBS' Planning Poker](https://planning-poker.at/):** Gemeinsame Aufwandsschätzung.
- **EasyPoll (working title):** Abstimmungen und gemeinschaftliche Entscheidungen.

Zunächst reicht die Verbindung über normale Links, etwa von einer EasyTimer-Phase zu einer Poll. **Später** könnten Ergebnisse per Schnittstelle oder Datenaustausch in EasyTimer angezeigt oder in Workshop-Notizen übernommen werden. Polls behalten ihren eigenen Lebenszyklus; der Timer läuft unabhängig weiter.

Für die Gestaltung ist eine gemeinsame Designsprache mit EasyTimer vorgesehen: minimalistische Oberfläche und Icons, verwandte Typografie, Navigation und Themes; eine subtil grünliche Akzentfarbe steht zur Diskussion. Eine gemeinsame Codebasis ist nicht vorausgesetzt.

## Entwicklungsstand

- **Jetzt:** Produktkonzept und Anforderungen konsolidieren, offene Fragen klären.
- **Als Nächstes:** MVP-Nutzerabläufe und fachliche Regeln präzisieren; Architektur erst anschließend festlegen.
- **Noch nicht umgesetzt:** Poll-Erstellung, Backend, Authentifizierung, Live-Funktionalität und Integrationen.

Die Umsetzung erfolgt iterativ mit kleinen, überprüfbaren Änderungen, Tests und Reviews. Implementierungsschritte brauchen ein ausdrückliches GO.

---

*EasyPoll ist ein vorläufiger Projektname. Das Projekt ist eigenständig und nicht mit anderen Diensten ähnlichen Namens verbunden.*
