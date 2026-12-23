# nc-app-tooling

Geteilte Entwicklungswerkzeuge der Nextcloud-App-Flotte: **VertragsWerk**
(`contractmanager`), **WorkTime**, **RechnungsWerk**, **Vinarium**,
**ProjektWerk**.

## Warum es dieses Repo gibt

Die Apps teilen ihre Regeln über einen gemeinsamen Skill-Ordner — aber der liegt
außerhalb der Repos, und die CI sieht immer nur das eine App-Repo, das sie
auscheckt. Werkzeuge wurden deshalb kopiert, und Kopien laufen auseinander.

Beim l10n-Prüfer war der Stand im August 2026: **drei verschiedene Lösungen in
drei Apps, zwei Apps ganz ohne.** Und das Ergebnis war messbar — Apps mit
Prüfer hatten null Lücken, Apps ohne hatten 21 bis 37.

Eine Regel lässt sich als Text teilen. Ein Werkzeug nicht. Dafür ist dieses Repo
da: eine Fassung, versioniert, von allen Apps als Abhängigkeit gezogen.

## Design-System

Wie die Apps aussehen, wo Werkzeuge nicht reichen: Einstellungsseite,
Navigationsfuß, WerkPlus-Abschnitt, Neuerungen, Sprache.
[`docs/design-system.md`](docs/design-system.md). Neue Oberflächen werden gegen
dieses Dokument gebaut und geprüft.

## Einbinden

```bash
npm install --save-dev github:cpcMomentum/nc-app-tooling#v1.0.0
```

Auf einen Tag zeigen, nicht auf einen Branch — sonst ändert sich das Werkzeug
unter der App, ohne dass es jemand entscheidet.

```jsonc
// package.json der App
"scripts": {
    "l10n:check": "nc-l10n-check",
    "l10n:fix": "nc-l10n-check --fix"
}
```

## `nc-l10n-check`

Wächter gegen Drift zwischen Code und Übersetzungskatalogen.

```bash
npm run l10n:check    # prüfen, Exit 1 bei struktureller Drift
npm run l10n:fix      # Kataloge aus dem Code regenerieren
```

Läuft im Wurzelverzeichnis der App. **Es gibt nichts zu konfigurieren** — die
App-ID kommt aus `appinfo/info.xml`, die Sprachen aus den vorhandenen
`l10n/*.json`. Jeder Schalter wäre eine Stelle, an der die Apps wieder
auseinanderlaufen können.

Wahrheit ist der Code. Eingesammelt werden:

| Quelle | Aufrufe |
|---|---|
| `src/` (`.js`, `.ts`, `.vue`, ohne Tests) | `t('<app>', '…')`, `n('<app>', '…', '…')` |
| `lib/`, `templates/`, `appinfo/` (`.php`) | `->t('…')`, `->t("…")`, `->n('…', '…')` |

Geprüft wird gegen alle `l10n/<lang>.{js,json}`:

1. `.js` und `.json` tragen dieselben Schlüssel
2. … und dieselben Werte (fängt typografische Drift, etwa `…` gegen `...`)
3. Jeder Schlüssel aus dem Code steht im Katalog — fehlende blockieren
4. Jeder Schlüssel im Katalog kommt im Code vor — tote blockieren
5. Hinweis, nicht blockierend: Einträge, die noch dem Quelltext entsprechen

Pluralformen sind berücksichtigt: `n()` bildet den Nextcloud-Schlüssel
`_Singular_::_Plural_` mit dem Wert `[Singular, Plural]`. Ohne diese Erfassung
hielte der Prüfer genau diese Einträge für tot und `--fix` würde sie löschen.

### Quellsprache

Deutsch, in `src/` **und** `lib/`. In der Quellsprache gilt Wert == Schlüssel;
`--fix` setzt das durch. Ein englischer Quellstring in einer deutschen App sieht
übersetzt aus, ist es aber nicht — so standen in VertragsWerk 29 Meldungen fünf
Monate lang englisch in einer deutschen Oberfläche.

**Reihenfolge beachten:** Erst die Quellstrings richtigstellen, dann `--fix`.
Umgekehrt überschreibt der Fix vorhandene Übersetzungen mit dem Schlüssel.

### Regionale Varianten: `en_GB` und `de_DE`

Nextcloud nimmt die eingestellte Sprache nur, wenn die App für **genau diesen
Code** einen Katalog hat (`OC\L10N\Factory::findLanguage`). Einen Rückfall von
`en_GB` auf `en` gibt es nur für die Browsersprache. Ohne eigenen Katalog sieht
ein Nutzer mit „English (UK)“ und deutschem Browser die App deutsch
(worktime#814, nc-app-tooling#37).

| Katalog | Anrede | Pflege |
|---|---|---|
| `de` (Quelle) | du | Quelltext im Code, Wert == Schlüssel |
| `de_DE` | Sie | gepflegt; weicht nur bei Texten mit Anrede ab |
| `en_GB` | – | exakte Kopie von `en`, schreibt `--fix` |

Andere regionale Codes aus `core/l10n` haben bei uns keinen Grundkatalog.

```bash
npm run l10n:fix                  # legt en_GB an / hält es gleich mit en
npx nc-l10n-check --add-de_DE     # einmalig: de_DE als Kopie von de anlegen
npx nc-l10n-check --all           # Listen vollständig statt der ersten fünf
```

Eingeschaltet wird über die Datei, nicht über einen Schalter. Fehlt sie, gibt
es nur einen Hinweis. Ein Tooling-Bump bleibt so in jeder App grün, die
Umstellung passiert im eigenen PR der App.

Sobald `l10n/de_DE.json` existiert, prüft der Wächter die Anrede (nur
Pronomen, Imperative wie „Wähle“ / „Wählen Sie“ bleiben dem Review):

- du-Formen in `de_DE` blockieren.
- Sie-Formen mitten im Quelltext blockieren. Am Satzanfang kann „Sie“/„Ihr“
  auch 3. Person sein („Sie bleibt sichtbar“), dort gibt es nur einen Hinweis.
- Texte an **Dritte**, die bewusst siezen (etwa die vorbelegte Rechnungsmail an
  den Kunden des Nutzers), markiert man am Aufruf. Der Marker gehört in dieselbe
  Zeile oder in die Zeile direkt davor, die Kommentar-Syntax ist egal:

  ```js
  // TRANSLATORS: formal
  t('rechnungswerk', 'anbei erhalten Sie Ihre Rechnung.')
  ```

  In `de_DE` bleibt der Text dann ebenfalls beim „Sie“.
- **Imperative ohne Pronomen** („Lege … an“, „Bitte versuche es erneut“) gibt
  es nur als Hinweis, und nur solange der `de_DE`-Eintrag noch gleich der
  Quelle ist. Erkannt werden Verben aus einer festen Liste: am Satzanfang groß,
  mitten im Satz (nach „Bitte“, Komma, Gedankenstrich, „und/oder/dann“) klein.
  Großes „Versuche“ mitten im Satz ist ein Nomen. „Frage“, „Stelle“, „Lade“,
  „Suche“ und „Versuche“ am Satzanfang zählen nur, wenn ein Pronomen oder
  Artikel folgt („Stelle ihn … her“, nicht „Stelle gespeichert“). Im Pilot
  rechnungswerk waren 14 von 30 Anrede-Fällen reine Imperative.
- Deutsche Sie-Formen in einer **anderen Sprache** (`en`, `cs`, …) gibt es als
  Hinweis, wenn der Wert vom Quelltext abweicht. Das ist die Falle aus
  Schritt 3 unten.

Umstellung einer App, in dieser Reihenfolge:

1. `--add-de_DE` **zuerst**: so stehen die bisherigen Sie-Texte schon in `de_DE`.
2. Quelltexte mit Anrede im Code auf „du“ umstellen.
3. In **allen** Katalogen (`de_DE`, `en`, …) die alten Schlüssel auf die neuen
   umhängen, die Werte behalten. Erst danach `--fix`, sonst löscht er die alten
   Schlüssel samt Übersetzung als tot. **Falle:** War ein Eintrag noch
   unübersetzt (Wert == alter Sie-Schlüssel), wird der Wert zum neuen
   du-Schlüssel, nicht zum alten Text. Sonst steht der deutsche Sie-Text in
   `cs` und sieht übersetzt aus.
4. `npx nc-l10n-check` listet, was in `de_DE` noch duzt.

### Im Pre-Commit-Hook

Der Auslöser hängt am **Code**, nicht an den l10n-Dateien. Das ist der Punkt:
Wer den Katalogeintrag vergisst, fasst keine l10n-Datei an — ein Auslöser „bei
jeder l10n-Änderung" sieht genau den Fall nicht, den er finden soll.

```sh
L10N_RELEVANT=$(git diff --cached --name-only --diff-filter=ACM \
    | grep -E '^(src/|lib/|templates/|appinfo/|l10n/).*\.(js|ts|vue|php|json)$' || true)
if [ -n "$L10N_RELEVANT" ] && command -v node >/dev/null 2>&1; then
    npx --no-install nc-l10n-check || exit 1
fi
```

Steht ein Check dahinter, der bei „keine PHP-Dateien gestaged" mit `exit 0`
aussteigt, muss dieser Block **davor** — sonst erreicht eine reine
`.vue`-Änderung ihn nie.

### Im CI

```yaml
- name: l10n-Vollstaendigkeit
  run: npm run l10n:check
```

## `nc-bundle-fresh`

Prüft, ob das vorliegende Bundle zum Quellstand passt. Läuft im Release
zwischen Signieren und Packen.

```bash
npx nc-bundle-fresh          # im Wurzelverzeichnis der App
```

Der Release baut in Schritt 3.1, **packt** aber in Schritt 5.1 einfach, was im
Arbeitsbaum liegt. Dazwischen prüfte bis 08/2026 nichts, ob dieses Bundle zum
Quellstand passt — keiner der Tarball-Checks vergleicht Bundle gegen `src/`.
Ein veraltetes, aber vorhandenes Bundle bestand damit jede Prüfung (#2).

Verglichen wird genau das Paar, das beim Nutzer landet:

| | Quelle | wird |
|---|---|---|
| Quellen | `git archive HEAD` | neu gebaut (`npm ci && npm run build`) |
| Bundle | Arbeitsbaum | dagegen gehalten (SHA-256) |

Ein schmutziger Arbeitsbaum verfälscht das Urteil deshalb **nicht**: was nicht
committet ist, wird auch nicht ausgeliefert.

| Exit | Bedeutung |
|---|---|
| 0 | Bundle passt zum Quellstand |
| 1 | Inhalt weicht ab oder eine Bundle-Datei fehlt — **nicht releasen** |
| 2 | Der Vergleich war nicht möglich (Build kaputt, Lockfile fehlt) |

Überzählige Dateien im Arbeitsbaum werden genannt, blockieren aber nicht: das
ist Totgewicht, kein alter ausgelieferter Code — worauf es zeigen würde, ist die
Einstiegsdatei, und die wird byte-genau verglichen.

Nicht verglichen werden `*.map` und `*.LICENSE.txt` (stehen in den
Tarball-Excludes, erreichen nie einen Nutzer) und alles, was nicht kompiliert
ist. Letzteres hat einen konkreten Grund: contractmanager importiert
`css/main.scss` aus `src/main.ts` — in `css/` wohnt also nicht nur Ausgabe.

## `nc-schema-check`

Prüft Migrationen auf Schema-Portabilität über die von Nextcloud unterstützten
Datenbanken. Läuft im Pre-Commit und in der CI.

```bash
npx nc-schema-check          # im Wurzelverzeichnis der App
```

Anlass ist worktime v0.16.0: die Migration legte eine `Types::BOOLEAN`-Spalte
mit `'notnull' => true` an. Alle Tarball-Checks und der Upgrade-Test waren
grün, beim Nutzer brach das App-Update ab.

```
Column "oc_wt_employees"."vacation_transferred" is type Bool and also NotNull,
so it can not store "false".
```

Durchgerutscht ist das, weil Migrationen in der gesamten Pipeline **genau
einmal** ausgeführt werden: im Upgrade-Test des Release, gegen die lokale
Dev-Instanz. Die ist Postgres, und Postgres nimmt eine NOT-NULL-Boolean
klaglos. Die Unit-Tests laufen gegen die `nextcloud/ocp`-Stubs und führen gar
keine Migration aus (#7).

Geprüft wird gegen NCs eigene Regeln aus
`lib/private/DB/MigrationService.php` — nachgelesen in v32.0.0, v33.0.0 und
34.0.0, nicht aus der Dokumentation übernommen:

| Regel | Wirkung |
|---|---|
| `Types::BOOLEAN` mit `notnull => true` — oder ganz ohne die Option | blockiert |
| `notnull` mit `default => ''`, Spalte an bestehende Tabelle | blockiert |
| `Types::STRING` mit `length` über 4000 | blockiert |
| Tabellen-, Spalten-, Index- und Schlüsselnamen über dem Limit | blockiert |
| Tabelle über 65.535 Byte je Zeile auf MySQL/MariaDB | blockiert |

Die zweite Zeile der Tabelle liest sich harmlos und ist die unauffälligste
Falle: Doctrine setzt `Column::$_notnull` auf **true**, wenn die Option fehlt.
Wer `notnull` weglässt, bekommt NOT NULL — und bei einer Boolean-Spalte damit
denselben Abbruch wie der, der es hinschreibt.

### Zeilengröße auf MySQL/MariaDB

projektwerk ließ sich auf MariaDB 11 und MySQL 8.4 nicht installieren
(`1118 Row size too large`, projektwerk#510). Beide erlauben je Zeile 65.535
Byte. Der Prüfer führt jede Tabelle über alle Migrationen in Dateireihenfolge
fort (`addColumn`, `dropColumn`, `changeColumn`, `getColumn()->setType()` und
`setLength()`, `dropTable`) und bewertet sie nach jeder Migration. Dieselbe
Spalte hinter `hasColumn()` erneut angelegt zählt einmal.

Die Byte-Werte sind gegen `mariadb:11` und `mysql:8.4` gemessen, beide liefern
dieselben:

| Typ | Byte |
|---|---|
| `STRING` (VARCHAR, utf8mb4) | 4 je Zeichen + 1 Längenbyte, ab 64 Zeichen + 2; ohne `length` gilt 255 |
| `TEXT`, `BLOB`, `JSON` | 12 |
| `BIGINT` / `INTEGER` / `SMALLINT` / `BOOLEAN` | 8 / 4 / 2 / 1 |
| `DATETIME` / `DATE` / `TIME` | 5 / 3 / 3 |
| `FLOAT` / `DECIMAL(10,0)` | 8 / 5 |
| nullable Spalten | 1 Byte Null-Bitmap je angefangene 8 |

Vier `STRING`-Spalten mit 4.000 Zeichen allein passen (64.016 Byte mit `id`).
Gerissen hat es projektwerk erst mit den übrigen Spalten der Tabelle. Die
Regel greift, wenn `info.xml` `mysql` deklariert oder gar keine Datenbank
nennt. Spaltentypen, die erst zur Laufzeit feststehen, und `dropColumn($var)`
nennt der Prüfer, statt sie still zu übergehen.

### Die zwei Gültigkeitsbedingungen

Ohne sie meldet der Prüfer die halbe Flotte falsch rot — beides steht so im
Quelltext von Nextcloud:

1. **Die `<database>`-Deklaration.** `ensureOracleConstraints()` läuft nur, wenn
   `checkOracle` gesetzt ist, und das passiert, wenn `info.xml` **keine**
   `<database>`-Abhängigkeit nennt oder ausdrücklich `oci`. rechnungswerk und
   projektwerk deklarieren `sqlite`/`mysql`/`pgsql` und sind von den ersten drei
   Regeln ausgenommen; worktime, contractmanager und vinarium nicht.
2. **Die NC-Version.** In v32 wirft die NOT-NULL-Boolean, seit v33 wird sie auf
   Oracle still auf nullable gesetzt (nextcloud/server#55156). Die
   Namenslängen sind umgekehrt gewandert: v32 kannte die scharfen
   Oracle-Grenzen (30 für Spalten und Indizes, 27 für Tabellen, **22** wenn der
   Primärschlüssel keinen eigenen Namen bekommt), seit v33 gilt eine glatte 63
   für alle. Welche greifen, entscheidet `min-version` aus `info.xml`.

Die Flotte sitzt bei den Namen dicht an der Grenze: 29 Zeichen beim längsten
Index, 22 bei `contractmgr_categories`. Der nächste Name ist der, der sie reißt
— und contractmanager läuft ab NC 32.

### Was er nicht sieht

Bezeichner, die erst zur Laufzeit feststehen — vinarium legt zwei Spalten in
einer Schleife an (`addColumn($column, …)`). Typ und Optionen stehen trotzdem
im Quelltext und werden geprüft, die Länge nicht. Solche Stellen **nennt** er,
statt sie still zu überspringen: ein Grün, das über eine ungeprüfte Stelle
schweigt, liest sich wie eine Zusage, die der Prüfer nicht gibt.

Geprüft wird statisch. Der gründlichere Weg wäre, NCs eigenen Validator gegen
das erzeugte Schema laufen zu lassen — das braucht je App und je NC-Version
einen NC-Container samt Datenbank. Für vier klar umrissene Regeln, deren
Quelltext hier zeilengenau nachgelesen ist, steht das nicht im Verhältnis.

| Exit | Bedeutung |
|---|---|
| 0 | Schema ist portabel |
| 1 | Regelverstoß — **nicht mergen** |
| 2 | Kein App-Verzeichnis (`appinfo/info.xml` fehlt) |

### Im CI

```yaml
- name: Schema-Portabilitaet
  run: npx nc-schema-check
```

## `nc-notification-check`

Prüft, ob die Notifier der App die Setter-Verträge von Nextcloud einhalten.
Läuft im Pre-Commit und in der CI.

```bash
npx nc-notification-check          # im Wurzelverzeichnis der App
```

Anlass ist worktime auf NC 34: das Icon wurde mit einer **relativen** URL
gesetzt.

```php
$notification->setIcon($this->urlGenerator->imagePath('worktime', 'app-dark.svg'));
// => '/custom_apps/worktime/img/app-dark.svg'
```

`setIcon()` lässt nur absolute `http(s)`-URLs zu und wirft sonst
`InvalidValueException`. Die Folge war nicht „kein Icon": `prepare()` bricht an
der Stelle ab, und weil `setIcon` **vor** `setLink` stand, kam jede
Benachrichtigung ohne Icon **und** ohne Link an — bei jedem Subject,
unabhängig von den Daten. Dazu Log-Spam im Minutentakt (#8).

Gefangen hat es niemand, weil die Unit-Tests `INotification` mocken und die
Setter auf `willReturnSelf()` stubben. **Ein Mock kann einen ungültigen Wert
gar nicht ablehnen** — der Test prüft unsere Annahme über NC, nicht NCs
Verhalten. Der canary läuft gegen die `ocp`-Stubs, das sind leere
Methodenrümpfe. Und die Release-Checks rufen `Manager::prepare()` nie auf. In
der gesamten Pipeline geht keine einzige Benachrichtigung durch ein echtes
Nextcloud.

Geprüft wird gegen `lib/private/Notification/Notification.php` und
`Action.php`, nachgelesen in 34.0.0:

| Regel | Wirkung |
|---|---|
| `setIcon`/`setLink` mit nachweislich relativem Wert | blockiert |
| `setIcon`/`setLink` mit Leerwert | blockiert |
| `setApp`, `setUser`, `set*Subject`, `set*Message` mit Leerwert | blockiert |
| `Action::setLink` mit einer Anfrageart außerhalb GET/POST/PUT/DELETE/WEB | blockiert |

Die Trennung, um die sich alles dreht, steht in `IURLGenerator` und ist im
Quelltext acht Zeichen breit:

| liefert einen Pfad | liefert eine URL |
|---|---|
| `imagePath()`, `linkTo()`, `linkToRoute()` | `getAbsoluteURL()`, `linkToRouteAbsolute()`, `linkToOCSRouteAbsolute()`, `getBaseUrl()` |

`Action::setLink()` verlangt dasselbe wie `Notification::setLink()` — der
Riegel hängt deshalb am Setter, nicht am Empfänger.

### Was er nicht sieht

Er urteilt über den **Ausdruck** im Quelltext, nicht über den Wert zur
Laufzeit. Eine Hilfsmethode derselben Klasse löst er auf, samt Variablen und
ternären Zweigen — projektwerk baut seinen Deep-Link so, und ohne diesen
Schritt stünde dort ein Hinweis, der nie verschwindet. Kommt der Wert von
außerhalb der Datei, sagt er das und blockiert nicht.

Der vollständige Weg wäre, jedes Subject durch `Manager::prepare()` eines
echten Nextcloud zu schicken, in einer Versionsmatrix. Das braucht je App und
je NC-Version einen Container samt Datenbank. Für die Klasse von Fehlern, die
hier aufgetreten ist, steht das nicht im Verhältnis — und der Riegel greift
schon vor dem Commit statt erst in der CI.

| Exit | Bedeutung |
|---|---|
| 0 | Verträge eingehalten |
| 1 | Vertragsverletzung — **nicht mergen** |
| 2 | Kein App-Verzeichnis (`appinfo/info.xml` fehlt) |

### Im CI

```yaml
- name: Notification-Vertraege
  run: npx nc-notification-check
```

## `nc-appstore-token`

Löst den App-Store-Token **maschinell** auf — Datei zuerst, Env als Fallback,
lautes Scheitern statt still leer.

```bash
TOKEN="$(npx nc-appstore-token)" || exit 1
```

Anlass ist rechnungswerk v0.5.1 (19.08.2026): der Release wurde von Hand
deployt statt in den App Store geladen, weil die Umgebungsvariable
`NC_APPSTORE_TOKEN` leer war — und daraus falsch geschlossen wurde, der Token
liege „nicht auf dem Rechner". Tatsächlich lag er die ganze Zeit als Datei vor
(`~/.nextcloud/appstore-token`, mode 0600), dieselbe Quelle, aus der alle
Flotten-Apps ihren Upload speisen. Der Store-Upload ließ sich damit nachträglich
problemlos abschließen (#12).

Die Regel „Token = Datei, Env nur Fallback" stand bis dahin nur als Prosa im
Release-Skill — und Prosa erodiert: die Vorgänger-Fassung nannte sogar **nur**
die Env-Variable, genau der Fehlschluss, der zum Vorfall führte. Dieses Werkzeug
ist die eine Wahrheit über die Herkunft.

| Regel | Wirkung |
|---|---|
| Datei `~/.nextcloud/appstore-token` nicht leer | gewinnt, auch wenn die Env gesetzt ist |
| Datei fehlt/leer, `NC_APPSTORE_TOKEN` gesetzt | Env-Fallback |
| beide leer | **exit 1** mit klarer Meldung, statt einen Leerwert zu liefern |

Der Vertrag hält `TOKEN="$(npx nc-appstore-token)"` sauber: **nur** der Token
geht auf stdout, jede Diagnose auf stderr, und der Token-Wert selbst wird nie
geloggt (nur Herkunft und Länge). Ein lautes Scheitern hier ist besser als ein
stiller Hand-Deploy.

| Exit | Bedeutung |
|---|---|
| 0 | Token aufgelöst — steht auf stdout |
| 1 | Token weder in Datei noch in Env |

## `nc-compat-check`

Meldet, wenn ein neues Nextcloud-**Major** über der `max-version` der App
erschienen ist. Der Erkennungs-Schritt eines geplanten Workflows, der die
`max-version` nicht blind hebt, sondern **prüft**.

```bash
npx nc-compat-check          # im Wurzelverzeichnis der App
```

Nextcloud released 2×/Jahr ein neues Major. Die `max-version` von Hand
nachzuziehen ist leicht vergessen — und ein Bump ohne Test ist eine ungeprüfte
Zusage (nc-app-tooling#17, aus #13). Dieses Werkzeug sagt nur, **ob** ein neues
Major da ist und **welches**; der Workflow drumherum testet die App gegen dessen
`nextcloud/ocp`-Stubs und macht daraus einen **Branch mit Issue** (grün, hebt
`max-version`) oder ein **Issue** (rot, mit Log). So wird die Zusage geprüft,
nicht geraten.

Quelle der neuesten NC-Version sind die `nextcloud/ocp`-Releases auf Packagist —
genau das Paket, gegen dessen Stubs getestet wird. Stabile Releases sind
`vMAJOR.MINOR.PATCH`; `dev-stableXX`-Branches werden ignoriert. Für Tests und
manuelle Läufe lässt sich die Antwort per `NC_COMPAT_LATEST_MAJOR`
überschreiben.

Die Ausgabe ist auf den Workflow zugeschnitten — `key=value` auf stdout und,
in GitHub Actions, in `$GITHUB_OUTPUT`, sodass ein `if:` daran hängen kann:

```
neu=            (leer)   oder  neu=35
constraint=     (leer)   oder  constraint=^35.0
```

| Exit | Bedeutung |
|---|---|
| 0 | erkannt (auch „nichts zu tun" — ein neues Major ist kein Fehler) |
| 1 | Erkennung gescheitert (kein `info.xml`, keine `max-version`, Packagist nicht erreichbar) |

### Der Workflow drumherum

Der Ablauf liegt als wiederverwendbarer Workflow in diesem Repo
(`.github/workflows/nc-compat.yml`), genau wie `canary.yml`. Die App behält nur
Auslöser, Rechte und Concurrency:

```yaml
name: nc-compat

on:
  schedule:
    - cron: '17 6 * * 1'   # Montag früh (UTC)
  workflow_dispatch:
    inputs:
      simuliere_nc:
        description: 'Test: NC-Major erzwingen (z.B. 36). Leer = echt via Packagist.'
        required: false
        default: ''

permissions:
  contents: write
  issues: write

concurrency:
  group: nc-compat
  cancel-in-progress: false

jobs:
  compat:
    uses: cpcMomentum/nc-app-tooling/.github/workflows/nc-compat.yml@v1.21.0
    with:
      simuliere-nc: ${{ github.event.inputs.simuliere_nc }}
```

GitHub startet `schedule` nur vom **Default-Branch**. Echte Arbeit gibt es nur,
wenn `neu` gesetzt ist:

| Ausgang des Tests | Was der Lauf anlegt |
|---|---|
| grün | Branch `chore/nc-compat-N` (ändert nur `max-version` in `info.xml`) und ein Issue „max-version auf NC N heben (geprüft)" mit dem Link, der den PR öffnet |
| rot | Issue „Kompatibilitaet mit NC N pruefen" mit Verweis aufs Log |

Beides ist idempotent: Ein bestehender Branch wird nicht angefasst, ein offenes
Issue mit demselben Titel nicht doppelt angelegt. Der Commit auf dem Branch
trägt `Fixes #<Issue>`. Wer das Grün-Issue **schließt**, ohne zu mergen, lehnt
den Bump damit ab: Der Wächter legt dafür kein neues an.

**Warum grün keinen fertigen PR anlegt.** Die Organisation `cpcMomentum` erlaubt
GitHub Actions nicht, PRs zu erstellen (Org-Einstellung „Allow GitHub Actions to
create and approve pull requests" ist aus, auf Repo-Ebene nicht überschreibbar).
Bis v1.20.0 lag der Ablauf als Kopie in jeder App, rief im Grün-Zweig
`gh pr create` auf und scheiterte daran überall: Der Lauf wurde rot, obwohl der Test grün war (nc-app-tooling#33). Einen
Branch pushen und ein Issue anlegen darf das `GITHUB_TOKEN`. Den PR öffnet ein
Mensch über den Link im Issue. Das hat einen Vorteil: Für PRs des
`GITHUB_TOKEN` startet GitHub keine Folge-Workflows, für einen von Hand
geöffneten PR läuft `phpunit` normal an.

| Eingabe | Standard | |
|---|---|---|
| `simuliere-nc` | leer | NC-Major erzwingen, zum Testen des Wächters |
| `php-version` | `8.4` | PHP des Testlaufs |
| `base-branch` | Branch des Laufs | Branch, auf dem der Bump fußt und gegen den der PR-Link zeigt |

Der Aufrufer **muss** `contents: write` und `issues: write` vergeben. Ein
aufgerufener Workflow bekommt nie mehr Rechte als sein Aufrufer.

## `nc-whatsnew-check`

Prüft den **Aufbau** der `whatsnew/whatsnew.json` des „Was ist neu?"-Fensters
(Baustein 0b) — dieselben Regeln, die `nc-release-check` beim Release anlegt
(`bin/whatsnew-regeln.mjs`, nc-app-tooling#27).

```bash
npx nc-whatsnew-check          # im Wurzelverzeichnis der App
```

```jsonc
// package.json der App
"scripts": {
    "whatsnew:check": "nc-whatsnew-check"
}
```

Bis v1.16.0 lag diese Prüfung als PHPUnit-Test (`testDieAusgelieferteDateiIstGueltig`)
in jeder App einzeln. Geprüft wird universell:

- jeder Versionsschlüssel ist `x.y.z`
- jeder Eintrag hat `title` und `text`, je mit **`de` und `en`** (nicht leer)
- `where` ist optional, aber wenn da, dann zweisprachig
- `plus` ist optional (je App Pflicht **oder** verboten — vinarium etwa verbietet
  es); wenn vorhanden, muss es `true`/`false` sein

**Anrede: keine.** `whatsnew.json` kennt nur `de` und `en`, Nutzer mit
`de_DE` sehen denselben `de`-Text. Deshalb sprechen die Texte niemanden an:
„Abwesenheiten lassen sich jetzt stornieren“ statt „Sie können …“ oder
„Du kannst …“. Steht im `de`-Text von `title`, `text` oder `where` ein du- oder
Sie-Pronomen (Sie nur mitten im Satz), gibt `nc-whatsnew-check` einen Hinweis,
der nicht blockiert.

**Bewusst app-spezifisch und deshalb nicht hier:** die Icon-Whitelist (kennt nur
`WhatsNewDialog.vue`) und ob `plus` Pflicht oder verboten ist. Solche Regeln
bleiben als schlanke Prüfung in der App.

**Bewusst keine Versionsprüfung** („Schlüssel == Release-Version"): in der
App-CI wäre sie zwischen Feature-Merge und Version-Bump zwangsläufig rot — der
Eintrag wird ja *für* das kommende Release gepflegt. Diese Frage beantwortet
`nc-release-check` zum Release-Zeitpunkt, wenn die Version feststeht (Check 16):
Schlüssel für die Release-Version da → grün, keiner → Warnung mit Quittung, ein
Schlüssel **neuer** als das Release → Fehler (er könnte nie erscheinen).

| Exit | Bedeutung |
|---|---|
| 0 | gültig — oder keine `whatsnew/whatsnew.json` (nichts zu prüfen) |
| 1 | Schema-Fehler oder kaputtes JSON |

## `nc-dev-testkonten`

Stellt die **festen Testkonten der lokalen Dev-Instanz** her (`nextcloud-dev`,
`localhost:8080`). Alle Apps der Flotte testen gegen dieselbe Instanz. Solange
jede Session nach eigenem Gutdünken Konten anlegte und Passwörter setzte,
funktionierten Konten plötzlich nicht mehr, auf die sich andere verließen. Am
02.10.2026 wurde `admin` / `admin` abgewiesen, und niemand konnte sagen, wer
das Passwort geändert hatte (nc-app-tooling#36).

```bash
npx nc-dev-testkonten            # fehlende Konten anlegen, alle auf ihr festes Passwort setzen
npx nc-dev-testkonten --list     # Konten, Passwörter und Zweck zeigen, nichts ändern
```

Aus dem Flotten-Ordner geht es ohne Installation:
`node nc-app-tooling/bin/dev-testkonten.mjs`.

**Die Liste steht an genau einer Stelle:** `bin/dev-testkonten.json` (Konto,
Passwort, Anzeigename, Gruppen, Zweck). Fest gesetzt ist `admin` / `admin`. Die
Passwörter stehen dort im Klartext, und das ist Absicht: Es sind Wegwerf-Konten
einer lokalen Instanz, kein Geheimnis. Braucht eine App ein weiteres Konto,
kommt es per PR in diese Liste, nicht per Hand in die Instanz.

Was das Werkzeug tut und lässt:

- Fehlt ein Konto der Liste, legt es das an. Ist es da, aktiviert es das Konto
  (falls jemand es gesperrt hat) und setzt das Passwort auf den festen Wert.
  Ein zweiter Lauf ändert am Zustand nichts mehr.
- Es ordnet die Gruppen der Liste zu und legt eine fehlende Gruppe an.
- Konten, die nicht in der Liste stehen, fasst es **nie** an, und es löscht
  nichts.
- App-eigene Daten (etwa ein WorkTime-Mitarbeiterprofil) bleiben Sache der App.

Die Regel dazu: **Keine Session legt eigene Konten an oder ändert Passwörter.**
Klappt ein Login nicht, `nc-dev-testkonten` laufen lassen und es melden.

Der `occ`-Aufruf kommt aus `NC_OCC`, Standard ist
`docker exec -u www-data -e OC_PASS -i nextcloud-dev php occ`. Das Passwort
geht über `OC_PASS` in die Umgebung (`--password-from-env`), nicht in die
Prozessliste. Wer `NC_OCC` selbst setzt und `docker exec` nutzt, braucht
`-e OC_PASS` darin. `NC_OCC` wird an Leerzeichen getrennt, Pfade mit
Leerzeichen gehen darin nicht.

Nur für die **lokale** Instanz. Die Konten der e2e-Läufe in GitHub Actions legt
weiterhin das Provisionierungsskript der jeweiligen App an.

| Exit | Bedeutung |
|---|---|
| 0 | alle Konten der Liste stehen |
| 1 | `occ` nicht erreichbar, oder ein Schritt ist gescheitert (die übrigen Konten laufen trotzdem durch) |
| 2 | unbekanntes Argument |
## `nc-timezone-check`

Meldet Stellen, an denen aus „jetzt" ein **Kalendertag in UTC** wird.

```bash
npx nc-timezone-check          # im Wurzelverzeichnis der App
```

Nextcloud setzt die PHP-Laufzeitzone fest auf UTC, und `toISOString()` im
Browser liefert ebenfalls UTC. Für einen Zeitstempel (`createdAt`, Audit,
Token-Ablauf) ist das richtig. Für einen Kalendertag ist es zwischen 00:00 und
01:00 Uhr (Winterzeit) bzw. 02:00 Uhr (Sommerzeit) noch der **Vortag**.

worktime hatte diese Fehlerklasse dreimal (Feiertage um einen Tag verschoben,
„heute" in UTC, Stempeluhr bucht zwei Stunden zu früh). Der Audit der Flotte
(nc-app-tooling#35) fand sie danach in jeder weiteren App, am schwersten in
rechnungswerk: Rechnungsdatum, Nummernjahr und Fälligkeit kamen beim
Festschreiben aus UTC. Wer am 1.1. um 00:30 Uhr festschreibt, bekommt das Datum
31.12. und eine Nummer aus dem Kreis des Vorjahres.

**Die Regel.** Ein Muster kann Zeitstempel und Kalendertag nicht unterscheiden.
Deshalb muss jede „jetzt"-Stelle eines von dreien sein:

1. **erkennbar ein Zeitstempel:** Der Wert steht im Argument eines bekannten
   Zeitstempel-Setters (`setCreatedAt(new DateTime())`), von `setDateTime(`
   einer Benachrichtigung, eines `->set('updated_at', …)` oder eines
   `'exportedAt' =>`-Schlüssels. Bekannt ist eine feste Liste: Created, Updated,
   Modified, Deleted, Sent, Seen, Read, Processed, Approved, Submitted, Locked,
   Cancelled, Archived, Closed, Revoked, Added, Assigned, Done, Frozen,
   Committed, Exported, Imported, LastUsed, Status. Ein `setPurchasedAt(` oder
   `setDueAt(` zählt **nicht**: Hinter solchen Namen steckt oft ein Kalendertag
   (so gefunden in vinarium, wo `purchased_at` das Kaufdatum ist).
2. **mit Zeitzone gerechnet:** `new DateTime('now', $tz)`. Das ist der Weg für
   Kalendertage, Muster siehe worktime (`UserTimeZone`, `LocalDate::today()`).
3. **begründet:** ein Kommentar `tz-ok: <Grund>` in derselben Zeile oder in
   einer reinen Kommentarzeile direkt davor. Ohne Grund zählt die Marke nicht,
   in einer Zeichenkette auch nicht, und eine Marke am Zeilenende gilt nur für
   ihre eigene Zeile.

```php
// tz-ok: Zeitstempel fuer createdAt und updatedAt
$now = new DateTime();
```

Gemeldet wird in `lib/` (ohne `lib/Migration/`):

| Muster | Beispiel |
|---|---|
| `new DateTime()` ohne Argument, mit `null` oder `''` | `$now = new DateTime();` |
| `new DateTime('now'/'today'/'+1 day'/'next month' …)` ohne Zeitzone | `new DateTime('today')` |
| dasselbe mit fest verdrahtetem UTC | `new DateTime('now', new DateTimeZone('UTC'))` |
| `date_create()` und `date_create_immutable()` ebenso | `date_create('today')` |
| `date('…')`, `gmdate('…')`, `idate('…')` ohne Zeitpunkt oder mit `time()` | `(int)date('Y')`, `date('Y-m-d', time())` |
| `strtotime('today' …)` | |
| `getDateTime()` und `now()` der `ITimeFactory`, außer es folgt direkt `->setTimezone(` | `$this->time->getDateTime()->format('Y-m-d')` |

Und in `src/` (`.js`, `.ts`, `.jsx`, `.tsx`, `.mjs`, `.vue`, ohne `*.spec.*`,
`*.test.*` und `*.d.ts`):

| Muster | Beispiel |
|---|---|
| `toISOString()` oder `toJSON()` auf Tag, Monat oder Jahr gekürzt | `new Date().toISOString().substring(0, 10)` |

Kommentare sind kein Code, Zeichenketten schon. Eine Anweisung, die sich über
mehrere Zeilen zieht, wird nur an der ersten Zeile erkannt. Ordner
`node_modules`, `__tests__` und `__mocks__` werden nicht gelesen.

Nicht gemeldet wird, was ein gegebenes Datum nur umformt:
`new DateTime($eingabe)`, `date('d.m.Y', $timestamp)`,
`$entity->getUpdatedAt()->format('Y-m-d')`.

**Grenze des Werkzeugs.** Es findet Stellen, an denen „jetzt" entsteht. Was
erst über mehrere Zeilen zum Kalendertag wird, sieht es nur am Anfang. Nicht
erkannt werden fremde Bibliotheken (Carbon, moment), `mktime()` und
`getdate()`, zusammengesetzte Ausdrücke wie `new DateTime("+$n days")` und der
Inhalt von Heredocs. Ein `new DateTime(` mit offener Klammer am Zeilenende wird
immer gemeldet, weil das Argument in der Folgezeile steht.

**Einführen in einer App.** Der erste Lauf meldet je App 8 bis 22 Stellen
(gemessen am 11.11.2026). Jede einmal ansehen: Kalendertag beheben, Zeitstempel
begründen. Ist der Lauf grün, schaltet **ein Eintrag** beides ein:

```jsonc
// package.json der App
"scripts": {
    "timezone:check": "nc-timezone-check"
}
```

- **Pre-Commit:** `nc-pre-commit` ruft den Check auf, sobald dieses Skript
  existiert und der Commit PHP-Dateien unter `lib/` oder Code-Dateien unter
  `src/` anfasst. Ohne
  das Skript bleibt der Schritt aus, ein Tooling-Sprung blockiert also keine
  App, die ihren Bestand noch nicht durchgesehen hat.
- **CI:** `npm run timezone:check` als Schritt in den Workflow der App, der
  schon `npm run l10n:check` fährt.

Das Werkzeug ist mit Absicht streng statt schlau: Die schwerste Fundstelle der
Flotte war ein unscheinbares `$now = new DateTime();`.

| Exit | Bedeutung |
|---|---|
| 0 | keine Befunde |
| 1 | Befunde, oder kein App-Verzeichnis |
## `nc-design-check`

Prüft den Teil von [`docs/design-system.md`](docs/design-system.md), der sich
sicher am Code ablesen lässt. Das Dokument liegt im Paket und damit in der
Version des Tooling unter `node_modules/nc-app-tooling/docs/design-system.md`.

```bash
npx nc-design-check          # im Wurzelverzeichnis der App
```

```jsonc
// package.json der App
"scripts": {
    "design:check": "nc-design-check"
}
```

Geprüft wird (alles Fehler, `<app>` = Id aus `appinfo/info.xml`):

1. `src/App.vue` hat einen `NcAppNavigationItem` mit `:name="t('<app>', 'Neuerungen')"`.
2. Kein `NcAppNavigationItem` heißt „Meine Einstellungen“, „Mein Kontakt“,
   „Administration“ oder „Admin“. Die Meldung nennt den Ersatz: „Einstellungen“
   (persönlich) bzw. „Verwaltung“ (app-weit).
3. `img/app.svg` hat `fill="#fff"` am Wurzel-`svg`, `img/app-dark.svg` hat dort
   kein `fill`. Fehlt eine der Dateien, ist das ebenfalls ein Fehler.
4. Abgelöste Formulierungen in `t('<app>', '…')`-Texten unter `src/`:
   „installierten Werk-Apps“ (richtig: „aktivierten“). Die Liste ist die
   Konstante `ABGELOESTE_TEXTE` in `bin/design-check.mjs`.

**Bewusst nicht geprüft:** Layout und CSS-Werte (Breiten, Abstände, Raster),
Symbole in der Einstellungs-Navigation, Kartenoptik. Das lässt sich nicht ohne
Fehlalarme aus dem Code lesen und wird im Review gegen `docs/design-system.md`
beurteilt.

Freiwillig je App, **nicht** im `nc-pre-commit`: Jede App meldet ihre
Abweichungen (Bestandsaufnahme am Ende des Design-Dokuments), bis sie sie
behoben hat.

| Exit | Bedeutung |
|---|---|
| 0 | keine Fehler |
| 1 | mindestens ein Fehler, oder kein App-Verzeichnis |

## `nc-install-check`

Ersetzt die Release-Checks 8, 11 und 14 (Archive_Tar, Installation, Upgrade),
die bisher als Shell-Text im Release-Skill standen. Läuft in
**Wegwerf-Containern**, die Dev-Instanz wird nicht angefasst.

```bash
npx nc-install-check <app>-vX.Y.Z.tar.gz          # im Wurzelverzeichnis der App
npx nc-install-check <tarball> --image nextcloud:33
npx nc-install-check <tarball> --vorversion ../<app>-v1.2.2.tar.gz
npx nc-install-check <tarball> --ohne-upgrade     # nur beim ersten Release
npx nc-install-check <tarball> --keep             # Container bei Befund behalten
```

Ein Upgrade wird nie still übersprungen. Sind die Release-Tags von `origin`
nicht lesbar, gibt es keinen Tag unter der neuen Version oder ist die Version
nicht `X.Y.Z` (etwa `x.y.z.1`), bricht der Lauf mit Exit 2 ab. Dann
`--vorversion` angeben, beim ersten Release `--ohne-upgrade`; die Schlusszeile
sagt in dem Fall ausdrücklich, dass das Upgrade nicht geprüft wurde.
Ein Vorversions-Tarball, der nicht unter der neuen Version liegt, ist ein Befund.

Anlass (#51): Check 11 hat bei **jedem** Release „OK“ gemeldet, ohne zu prüfen.
`occ integrity:check-app` bricht ab, solange die Version im Ordner neuer ist als
die installierte, und meldet dabei mit **Exit 0**:

```
Nextcloud or one of the apps require upgrade - only a limited number of commands are available
```

Der Skill suchte nur nach Fehlerwörtern. Außerdem ist auf der Dev-Instanz
`/var/www/html` komplett vom Mac eingehängt; der Mount-Check auf
`custom_apps/<app>` fand das nicht, und `mv`/`rm` liefen auf der Dev-Kopie.

Ablauf, je Phase ein frischer Container aus dem Image von `nextcloud-dev`
(oder `--image`), SQLite, rund 10 Sekunden bis bereit:

1. **Frischinstallation.** Tarball wie der Core-Installer einspielen
   (`Installer::downloadApp` in NC 34: Archive_Tar, alten Ordner löschen,
   kopieren mit `FilenameValidator::isForbidden`). Genau ein Ordner, Dateizahl
   im Tarball gleich entpackt, nichts vom Filter entfernt. `occ app:enable`,
   `installed_version`, Integrität, `IAppManager::loadApp`, Startseite per HTTP.
2. **Upgrade.** Vorversion einspielen und aktivieren, neue drüber, `occ upgrade`,
   `occ status` mit `needsDbUpgrade: false`, `installed_version`, Integrität,
   Laden, Startseite. Die Vorversion ist der höchste Tag von `origin` unter der
   neuen Version (`git ls-remote`, also auch ohne vorheriges `git fetch`); der
   Tarball kommt aus `../<app>-vX.tar.gz` oder aus den GitHub-Releases des
   Repos hinter `origin`.
3. **Gegenprobe.** Eine signierte Datei unter `lib/` löschen, die
   Integritätsprüfung muss das melden. Sonst trägt das Grün oben nicht
   (Images mit Kanal `git` prüfen gar nicht).

Abbruch mit Strg-C, Terminal schließen oder `kill` hinterlässt keine
Container: ein abgekoppelter Wächter entfernt sie, sobald der Lauf endet.
Mit `--keep` bleiben sie bei einem Befund stehen; der nächste Lauf räumt sie
weg.

Die Integritätsprüfung gilt nur als bestanden bei Exit 0 **und** leerer
Ausgabe. Ein Startseiten-Status 4xx ist ein Hinweis (nicht jede App hat eine),
5xx ein Befund.

| Exit | Bedeutung |
|---|---|
| 0 | bestanden |
| 1 | Befund — **nicht veröffentlichen** |
| 2 | Aufruf- oder Umgebungsfehler (Docker, Image, Vorversion nicht ladbar) |

## `nc-mcp-sync`

Der MCP-Kern der Werk-Apps (Claude-Connector über OAuth, nc-app-tooling#58).
Anmeldung, JSON-RPC und Schutzregeln gibt es so nur einmal. Eine Lücke wird
einmal geschlossen, eine neue Fassung der MCP-Spezifikation erreicht alle Apps
zugleich.

```bash
npx nc-mcp-sync            # lib/Mcp/Core/ der App neu schreiben
npx nc-mcp-sync --check    # nur vergleichen, Exit 1 bei jeder Abweichung
```

Die Quelle liegt in `mcp/src/` im Namensraum `NcAppTooling\Mcp\Core`. Das
Werkzeug liest `<namespace>` aus `appinfo/info.xml`, kopiert jede Datei nach
`lib/Mcp/Core/` und ersetzt den Namensraum durch `OCA\<namespace>\Mcp\Core`.
Daneben schreibt es `mcp-kit.json` mit Kit-Version und SHA-256 je Datei. Die
Kopie wird in der App committet, zur Laufzeit hängt die App von nichts ab.

Kein Composer-Paket: Nextcloud lädt alle Apps in einen PHP-Prozess, dieselbe
Klasse in zwei Versionen würde kollidieren.

### Was im Kern liegt und was in der App

Im Kern: JSON-RPC (`JsonRpcDispatcher`), Anmeldung (`BearerAuthenticator`,
`OidcTokenValidator`), Ablauf des Endpunkts (`McpEndpoint`), RFC-9728-Metadaten,
Schalter `mcp_enabled`, `mcp_allowed_clients`, `mcp_resource_url`
(`McpSettings`), Budgets, Größengrenze der Anfrage (`RequestBody`, je App über
`McpRequestLimit`), Schema-Prüfung, Audit-Zeile, Setup-Diagnose als
Kennungen, Blätter-Cursor und strenge Datumsangaben.

Die Schema-Prüfung (`SchemaValidator`) kennt die Typen `object`, `array`,
`string`, `integer` und `boolean` mit `properties`, `required`,
`additionalProperties: false`, `enum`, `minLength`, `maxLength`, `minimum`,
`maximum` sowie für Listen `items`, `minItems` und `maxItems` (ab 1.29.0).
Ein unbekanntes Schlüsselwort wirft bei der Prüfung eines Werts; im Schema der
Listenelemente (`items`) auch bei leerer Liste. Listen sollten immer `maxItems` setzen,
sonst kommt je fehlerhaftem Element eine Meldung zurück.

In der App:

- eine Klasse für `McpApp`: Name, Server-Anweisungen, Lizenz (WerkPlus-Flag),
  wer verbinden darf;
- eine Klasse für `ToolProvider` mit den Werkzeugen. Rechte prüfen die
  Werkzeuge über dieselben Dienste wie die Oberfläche;
- zwei dünne Controller, die Routen, der Setup-Check mit eigenen Texten.

In `Application::register()`:

```php
$context->registerServiceAlias(McpApp::class, MeineAppMcp::class);
$context->registerServiceAlias(ToolProvider::class, MeineAppTools::class);
$context->registerServiceAlias(TokenValidator::class, OidcTokenValidator::class);
```

Der Controller reicht nur durch, trägt aber die Attribute, die der Kern nicht
erzwingen kann. `#[AnonRateLimit]` ist die einzige Bremse für Anfragen mit
erfundenen Tokens: Der Fehlerzähler des Kerns zählt je Token, und jedes neue
Token beginnt bei null.

```php
#[PublicPage]
#[NoCSRFRequired]
#[AnonRateLimit(limit: 600, period: 60)]
public function handle(): Response {
    $r = $this->endpoint->handle(
        $this->request->getHeader('Authorization'),
        $this->request->getHeader('Origin'),
        [
            'protocolVersion' => $this->request->getHeader('MCP-Protocol-Version'),
            'method' => $this->request->getHeader('Mcp-Method'),
            'name' => $this->request->getHeader('Mcp-Name'),
        ],
    );
    $response = $r->body === null ? new Response() : new JSONResponse($r->body);
    $response->setStatus($r->status);
    foreach ($r->headers as $name => $value) {
        $response->addHeader($name, $value);
    }
    return $response;
}
```

Dazu `methodNotAllowed()` für GET und DELETE (gleiche Attribute, `$this->endpoint->methodNotAllowed()`)
und ein Metadaten-Controller, der `ProtectedResourceMetadata::document()` ausgibt (null heißt 404).
Vorlage: `contractmanager/lib/Controller/Mcp*.php`.

Regeln: Nur in den Kern, was zwei Apps nutzen. Der Kern kennt keine Fachobjekte,
`mcp/tests/ArchitectureTest.php` lässt nur Importe aus `OCP`, `Psr\Log` und dem
Kern zu. Bricht eine Schnittstelle, steigt die Hauptversion.

### App-Schlüssel (optional)

Neben oidc-Tokens kann der Endpunkt App-Schlüssel annehmen (etwa für Clients ohne
OAuth). Den Kern dafür (Schlüssel, Sperrliste, „zuletzt benutzt“) bringt das Kit
mit, die App liefert nur Namen und Oberfläche:

1. Die `McpApp`-Klasse implementiert zusätzlich `McpCredentials`: `keyPrefix()`
   (etwa `pwmcp_`: 2 bis 10 Zeichen, Kleinbuchstaben und ein Unterstrich am Ende;
   sonst wirft der Speicher eine `\LogicException`), `keyTable()` und
   `accessTable()` (ohne `oc_`, höchstens 20 Zeichen). Der Kern prüft nur
   `$app instanceof McpCredentials`, ein weiterer Alias ist nicht nötig. Die
   Tabellennamen sind kurz, weil der Kern Indexnamen `<Tabelle>_<Suffix>` bildet
   (längstes Suffix `_prefix`), die höchstens 27 Zeichen lang sein dürfen.
2. Eine Migration der App ruft `McpKeySchema::ensure($schema, $keyTable, $accessTable)`
   mit denselben Namen auf, die die `McpApp`-Klasse liefert, und legt beide Tabellen
   an (gibt zurück, ob sich etwas geändert hat; Namen über 20 Zeichen werfen eine
   `\LogicException`):

   ```php
   public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
   	$schema = $schemaClosure();

   	return McpKeySchema::ensure($schema, 'pw_mcp_keys', 'pw_mcp_access') ? $schema : null;
   }
   ```
3. Die Controller der App-Oberfläche nutzen `McpKeyStore`: `create()` (liefert das
   Token genau einmal; wirft `McpKeyException` mit `LIMIT` oder `NAME`), `keysOf()`,
   `revoke()`, für die Administration `accesses()`, `block()`, `unblock()`,
   `keyDays()`, `setKeyDays()`. Lizenz und Rolle regelt die App wie bisher über
   `McpApp::licensed()` und `refusal()`. **Auflisten und Widerrufen hängen nur am
   eigenen Konto**, nicht an Rolle, Lizenz oder App-Zugriff: Wer den Zugriff verliert,
   muss seine Schlüssel noch loswerden, sonst gelten sie wieder, sobald er zurückkommt.
   Nur das Anlegen prüft beides. Ist die App für das Konto ganz gesperrt
   (Gruppenfreigabe), weist Nextcloud die Anfrage schon vorher ab; dann hilft die
   Sperre durch den Admin.
4. Beim Löschen eines Kontos ruft die App `McpKeyStore::deleteForUser()`.

Schlüssel kommen aus `McpKeyStore`: 256 Bit Zufall, gespeichert wird nur der
SHA-256, geprüft mit `hash_equals` nach Nachschlagen über die ersten Zeichen. Je
Person gibt es höchstens fünf gültige Schlüssel, die Laufzeit steht in der
Einstellung `mcp_key_days` der App (Standard 90, 1 bis 365 Tage). Anlegen,
Widerrufen, Sperren und Entsperren erscheinen im Audit-Log, nur mit Kennungen.

Hinweise für die App:

- Der Konstruktor von `BearerAuthenticator` ist nur für die Dependency Injection
  gedacht. Apps, deren eigene Tests ihn bauen, ergänzen `McpKeyStore` (für Apps ohne
  Schlüssel als Stub mit `expects(never())`). `IRequest` und `IThrottler` entfallen
  ab 1.33.0. Der `IUser`-Stub braucht dann `getUID()`, weil der Aufrufer die Kennung
  trägt, wie Nextcloud sie schreibt.
- `block()` sperrt ab 1.33.0 die Person hinter der Zeile, nicht nur diesen Zugang:
  alle ihre Schlüssel und OAuth-Clients, auch später angelegte. `unblock()` hebt das
  über jede ihrer Zeilen auf. Ein Widerruf löscht die Sperre nicht. Schon vorher
  gesperrte Einzelzugänge zählen nach dem Update als Sperre der Person. Die Oberfläche
  sollte das so benennen („Person sperren“); `blockedAt` steht an jeder ihrer Zeilen,
  Zeilen widerrufener Schlüssel bleiben bis zum Entsperren mit `keyName` null stehen.
  Sperren lässt sich nur, wer schon einmal zugegriffen hat; `block()` liefert `false`,
  wenn keine Zeile mehr da ist. Das Audit-Log nennt `user <Konto>` statt `access <id>`.
- `block()`, `unblock()`, `accesses()` und `setKeyDays()` prüfen keine Berechtigung;
  die App ruft sie nur hinter ihrer eigenen Admin-Prüfung auf.
- Abgelaufene Schlüssel stehen in `keysOf()` als `expired`, bis die Person sie
  widerruft; mit einem abgelaufenen Schlüssel erscheint 401.
- Das Limit von fünf Schlüsseln wird vor dem Einfügen geprüft; zwei gleichzeitige
  Anlegungen können es überschreiten, das ist harmlos.

Schlüssel überspringen die oidc-Prüfungen (Typ, Client, Audience, Ablauf, Scope,
`TokenValidator`), nicht aber die Konto-Prüfungen: Konto vorhanden und aktiv, App
für das Konto freigegeben, `McpApp::refusal()`, danach die Sperrliste. Für
Schlüssel gibt es ab 1.33.0 keine Fehlversuchsbremse: 256 Bit lassen sich nicht
erraten, und eine Bremse je Adresse sperrte gültige Schlüssel hinter demselben NAT
oder Proxy aus. Der Fehlzähler der oidc-Tokens bleibt unverändert (429 nach zehn
Versuchen). Ein oauth-Token auf einer solchen App durchläuft weiter alle
oidc-Prüfungen.

Der `AuthenticatedCaller` trägt `via` (`oauth` oder `key`), `readOnly` und bei
Schlüsseln `keyId`; der Schlüssel erscheint als `clientId` `key:<keyId>` in Log und
Budget. „Zuletzt benutzt“ schreibt der Speicher höchstens alle fünf Minuten je
Zugriff (`USED_INTERVAL`), nicht bei jedem Aufruf.

Bei `readOnly` blendet `tools/list` alle Werkzeuge ohne `readOnlyHint: true` aus
(streng `true`, fehlend oder ein String zählt als schreibend), und `tools/call`
darauf liefert ein Werkzeug-Ergebnis mit Fehler (kein Budgetverbrauch). Der
`readOnlyHint` gilt wie deklariert: ein Werkzeug mit `readOnlyHint: true` darf nie
schreiben. Mit Schlüsseln reicht für den Schalter `mcp_enabled` und die
Ressourcen-URL; zugelassene Clients und oidc werden nicht verlangt, und bei Apps
mit `McpCredentials` meldet die Diagnose fehlendes oidc und fehlende Clients nicht,
weil Schlüssel ohne sie laufen. Eine kurze oidc-Verlängerung (`refresh_expire_time`)
meldet sie dort nur, wenn OAuth genutzt wird, also oidc aktiv ist und Clients
zugelassen sind.

Apps ohne `McpCredentials` ändern sich nicht: ein schlüsselartiges Token wird
wie bisher als ungültiges oidc-Token mit 401 abgewiesen; der Speicher
wird dabei nicht angefasst.

`McpKeyRepository` (das SQL) hat im Kit keine Tests; es wird in der
Integrationssuite der ersten App (ProjektWerk) gegen eine echte Datenbank geprüft.

### Größere Anfragen (optional, ab 1.32.0)

Der Endpunkt liest den Rumpf einer Anfrage höchstens bis `RequestBody::MAX_BYTES`
(1 MiB) und antwortet darüber mit 413. Werkzeuge, die Dateien als Base64 annehmen,
brauchen mehr: Base64 macht eine Datei um ein Drittel größer, eine Datei von 10 MiB
wird zu 13 981 016 Zeichen. Eine App mit solchen Werkzeugen lässt ihre
`McpApp`-Klasse zusätzlich `McpRequestLimit` implementieren:

```php
public function maxRequestBytes(): int {
	return 16 * 1024 * 1024;
}
```

Der Wert muss zwischen `RequestBody::MAX_BYTES` (1 MiB) und
`RequestBody::CEILING_BYTES` (32 MiB) liegen. Ein Wert außerhalb wirft eine
`\LogicException`, wie ein falsches Schlüssel-Präfix. Jede Anfrage endet dann
mit 500 und einem Logeintrag, es sei denn, sie wird wegen einer zu groß
angegebenen Länge (`Content-Length` ab 19 Ziffern) schon vorher mit 413 abgewiesen. Apps ohne `McpRequestLimit` behalten 1 MiB.

16 MiB tragen eine Datei von 10 MiB auch im ungünstigsten Fall: Base64 mit
Zeilenumbruch nach 76 Zeichen (im JSON `\r\n`, +735 844), maskierte `/` (+218 453)
und 16 KiB für Umschlag und Dateinamen ergeben 14 951 697 Byte.

Hinweise für die App:

- Die Grenze greift erst nach Anmeldung und Lizenzprüfung; vorher begrenzen
  Webserver und PHP (`post_max_size`, `client_max_body_size`, `LimitRequestBody`,
  Reverse-Proxy). Ein 413 vom Webserver kommt beim Client ohne JSON-RPC-Fehler an.
- Vor dem Lesen vergleicht der Endpunkt den Header `Content-Length` mit der Grenze
  und antwortet bei Überschreitung sofort mit 413, ohne den Rumpf zu lesen. Das ist
  nur eine Vorprüfung: Fehlt der Header oder ist er nicht lesbar (etwa bei
  `Transfer-Encoding: chunked`), liest `read()` wie bisher höchstens ein Byte über
  der Grenze und lehnt dann ab.
- Die Budgets je Person zählen erst Werkzeug-Aufrufe, nicht Anfragen und nicht
  Bytes. Die harte Grenze für Größe und Menge der Anfragen setzen Webserver und
  PHP; wer eine hohe App-Grenze setzt, prüft dort die Werte.
- Rumpf, dekodierte Argumente und dekodierte Datei liegen kurz nebeneinander,
  grob das Vier- bis Fünffache der Rumpfgröße (bei 16 MiB etwa 70 bis 80 MB).
- Die Datei-Grenze eines Werkzeugs leitet die App aus ihrer eigenen Regel ab, nicht
  aus `RequestBody::MAX_BYTES`.

### Im CI

```yaml
- run: npx nc-mcp-sync --check
```

Rot bei Handänderung, fehlender oder überzähliger Datei und bei einer Kopie aus
einer anderen Kit-Version als der in `package.json` gepinnten. `--check` vergleicht Byte für
Byte. Wer mit `core.autocrlf` arbeitet, nimmt die Kopie davon aus:

```gitattributes
lib/Mcp/Core/** -text
```

### Tests des Kerns

```bash
cd mcp
docker run --rm -v "$PWD":/app -w /app composer:2 composer install
docker run --rm -v "$PWD":/app -w /app php:8.2-cli vendor/bin/phpunit
```

Sie laufen gegen eine Test-App in `mcp/tests/TestApp/`, ohne Nextcloud.

## `nc-ai-sync`

Der gemeinsame KI-Kern der Werk-Apps. Er spricht mit Claude,
mit einem OpenAI-kompatiblen Server oder mit dem Nextcloud-Assistenten. Anfragen,
Fehlerarten und Schutzregeln gibt es so nur einmal. Eine Lücke wird einmal
geschlossen, und jede App bekommt sie beim nächsten Sync.

```bash
npx nc-ai-sync            # lib/Ai/Core/ der App neu schreiben
npx nc-ai-sync --check    # nur vergleichen, Exit 1 bei jeder Abweichung
```

Die Quelle liegt in `ai/src/` im Namensraum `NcAppTooling\Ai\Core`. Das Werkzeug
liest `<namespace>` aus `appinfo/info.xml`, kopiert jede Datei nach `lib/Ai/Core/`
und ersetzt den Namensraum durch `OCA\<namespace>\Ai\Core`. Daneben schreibt es
`ai-kit.json` mit Kit-Version, Namensraum und SHA-256 je Datei. Die Kopie wird in
der App committet, zur Laufzeit hängt die App von nichts ab.

Kein Composer-Paket: Nextcloud lädt alle Apps in einen PHP-Prozess, dieselbe
Klasse in zwei Versionen würde kollidieren.

### Quellen

Die App gibt über `allowedSources()` vor, welche Quellen erlaubt sind. Welche davon
gilt, steht in der Einstellung `ai_source`.

- **Eigene Eintragung:** Claude oder ein OpenAI-kompatibler Server
  (`ClaudeSource`, `OpenAiCompatibleSource`). Eigene Server im LAN, etwa Ollama
  oder LM Studio, dürfen mit `http` laufen. Weiterleitungen sind dabei aus. Die
  Antwort kommt sofort.
- **Nextcloud-Assistent** (`AssistantSource`, Task Processing, mindestens
  Nextcloud 33). Synchrone Anbieter laufen sofort über `runTask()`. Asynchrone
  Anbieter reiht der Kern mit `scheduleTask()` ein, dann muss die App nachfragen.
  Bei einem Dokument ohne Text läuft zuerst die Texterkennung
  (`core:image2text:ocr`), danach die Analyse (`core:text2text`). Die Texterkennung
  über den Assistenten braucht Nextcloud 33; davor meldet der Kern sie als nicht verfügbar.

WerkPlus ist nicht im Kern. Freischaltungen, etwa per Flag, entscheidet die App.

### Einbau in eine App

Die App liefert eine Klasse, die `AiApp` implementiert:

```php
class MeineAppAi implements AiApp {
	public function appId(): string {
		return 'meineapp';
	}

	public function allowedSources(): array {
		return [AiSettings::SOURCE_OWN, AiSettings::SOURCE_ASSISTANT];
	}
}
```

In `Application::register()` bindet die App nur diese Klasse. Die übrigen Klassen
holt sich die Dependency Injection selbst:

```php
$context->registerServiceAlias(AiApp::class, MeineAppAi::class);
```

Der Dienst der App bekommt `AiClient` per Konstruktor. Eine Anfrage stellt er so:

```php
$result = $this->ai->submit(
	new AiRequest(
		instructions: 'Extrahiere die Vertragsdaten als JSON.',
		text: $vertragstext,
	),
	$userId,
);

if ($result->isDone()) {
	return $result->text;
}
// Der Assistent arbeitet noch: Aufgaben-ID an die Oberfläche geben.
return ['taskId' => $result->taskId];
```

Später fragt die Oberfläche mit `poll()` nach:

```php
$result = $this->ai->poll($taskId, $userId);
```

Liefert `poll()` wieder `pending`, ist `taskId` die Kennung für die nächste Abfrage.
Bei einer Texterkennung ist das die Analyse, die `poll()` selbst eingereiht hat.

Für ein Dokument bleibt `text` leer. Die eigene Eintragung braucht dann
`documentBase64` (PDF als Base64), der Assistent `documentFileId` (Datei-ID).
`AiRequest` hat zwei optionale Felder am Ende. `documentPrompt` ist der Text, der mit
dem Dokument gesendet wird; leer sendet keinen. `jsonOnly` bittet OpenAI-kompatible
Server um ein JSON-Objekt (`response_format`); Standard ist `false`. Bei
`api.openai.com` und regionalen Endpunkten wie `eu.api.openai.com` sendet die OpenAI-kompatible Quelle `max_completion_tokens` mit
`maxTokens`, weil die Reasoning-Modelle `max_tokens` ablehnen und ihre Denk-Tokens
mitzählen. An alle anderen Server geht fest `max_tokens` 2048, weil lokale Server
größere Werte ablehnen. Ohne eingetragenes Modell nimmt sie `gpt-6-luna`.
`JsonAnswer::parse()` liest JSON aus der Antwort, auch wenn sie in einem
Codeblock steht.

Fehler kommen als `AiException`. `$e->reason` ist eine dieser Konstanten. Die App
bildet sie auf eigene, übersetzte Meldungen ab. Die Nachricht der Exception ist nur
für das Log gedacht (englisch):

- `NOT_CONFIGURED`: nicht eingerichtet
- `SOURCE_NOT_ALLOWED`: Quelle für diese App nicht freigegeben
- `MODEL_UNKNOWN`: unbekanntes Modell
- `REFUSED`: Anbieter hat die Anfrage abgelehnt
- `TRUNCATED`: Antwort abgeschnitten
- `PROVIDER_ERROR`: Fehler beim Anbieter
- `ASSISTANT_UNAVAILABLE`: Assistent nicht verfügbar
- `OCR_UNAVAILABLE`: Texterkennung nicht verfügbar
- `TASK_FAILED`: Aufgabe fehlgeschlagen
- `TASK_NOT_FOUND`: Aufgabe nicht gefunden (auch bei fremder App oder fremdem Nutzer)

### Einstellungen

`AiSettings` liest, prüft und speichert die Einstellungen in der AppConfig der App.
Die Schlüssel sind die bisherigen von VertragsWerk. Bestandsinstallationen brauchen
keine Migration.

| Schlüssel | Bedeutung |
|---|---|
| `ai_source` | `own` oder `assistant`, Standard `own` |
| `ai_provider` | `claude` oder `openai_compatible` |
| `ai_api_url` | Adresse des Anbieters, leer nimmt den Standard des Anbieters |
| `ai_api_key` | API-Schlüssel, sensibel gespeichert (verschlüsselt, in Listings verborgen) |
| `ai_model` | Modell, leer nimmt den Standard des Anbieters |

Die Setter `setSource()`, `setProvider()` und `setApiUrl()` liefern `false` bei
ungültigen Werten und speichern dann nichts. Eine Adresse muss `http` oder `https`
sein. `setApiKey()` und `setModel()` prüfen nichts. Die Einstellungsseite baut die
App selbst.

Für die Einstellungsseite liefert `AiClient::status()` den Stand:

```php
[
	'source' => 'own',
	'configured' => true,
	'assistant' => ['text' => true, 'ocr' => false],
]
```

### Im CI

```yaml
- run: npx nc-ai-sync --check
```

Rot bei Handänderung, fehlender oder überzähliger Datei und bei einer Kopie aus
einer anderen Kit-Version als der in `package.json` gepinnten. `--check` vergleicht
Byte für Byte. Wer mit `core.autocrlf` arbeitet, nimmt die Kopie davon aus:

```gitattributes
lib/Ai/Core/** -text
```

### Tests des Kerns

```bash
cd ai
docker run --rm -v "$PWD":/app -w /app composer:2 composer install
docker run --rm -v "$PWD":/app -w /app php:8.2-cli vendor/bin/phpunit
docker run --rm -v "$PWD":/app -w /app php:8.4-cli vendor/bin/phpunit
```

Die CI-Stufe `ai-kit` läuft auf PHP 8.2 und 8.4. Die Tests nutzen Mocks und keine
laufende Nextcloud.

## `nc-vendor-build`

Baut `vendor/` für Apps, die ihre PHP-Bibliotheken mit
[Strauss](https://github.com/BrianHenryIE/strauss) in einen eigenen Namensraum
legen (`vendor/prefixed`). Ohne das rennen zwei Apps mit derselben Bibliothek in
verschiedenen Versionen im Autoloader gegeneinander: Nextcloud lädt die Klasse
aus der App, die zuerst startet (worktime#982, tcpdf).

```bash
npx nc-vendor-build   # im Wurzelverzeichnis der App, braucht Docker
```

Was es tut:

1. Strauss in fester Version holen und gegen die Prüfsumme prüfen. Der Download
   liegt danach in `~/.cache/nc-app-tooling/`.
2. Im gepinnten Composer-Container: `vendor/` löschen, `composer install
   --no-dev`, Strauss, das optionale App-Skript, `autoload_aliases.php` entfernen.
3. Prüfen: neben `vendor/prefixed` nur `autoload.php` und `composer/`, nur
   Runtime-Pakete in der Version aus `composer.lock`, jeder Namensraum und jede
   globale Klasse unter `vendor/prefixed` mit dem Prefix der App.

Konfiguration in der `composer.json` der App:

```jsonc
"extra": {
    "strauss": {
        "target_directory": "vendor/prefixed",
        "namespace_prefix": "OCA\\WorkTime\\Vendor\\",
        "classmap_prefix": "OCA_WorkTime_Vendor_",
        "constant_prefix": "WORKTIME_VENDOR_",
        "delete_vendor_packages": true
    },
    // optional: Nacharbeit, die nur eine Bibliothek betrifft
    "nc-vendor-build": { "post-build": "bin/prefix-fixups.php" }
}
```

Ein schlichtes `composer install` im Arbeitsbaum legt die ungescopten Pakete
wieder neben `vendor/prefixed`. `nc-pack` und `nc-release-check` (Check 17)
lassen ein solches Release scheitern.

### Gehört vendor/ ins Git?

Die Regel richtet sich danach, ob die App ihre Bibliotheken mit Strauss in einen
eigenen Namensraum legt:

| App | `vendor/` | Beispiele |
|---|---|---|
| mit Strauss (`extra.strauss` in `composer.json`) | im Git, gebaut mit `nc-vendor-build` | worktime, contractmanager |
| Bibliotheken ohne Strauss | nicht im Git, `nc-pack` baut es beim Release | rechnungswerk |
| `require` enthält nur `php` | nicht im Git, wird nicht ausgeliefert | projektwerk, vinarium |

Liegt `vendor/` im Git, gehört `npx nc-vendor-check` in die CI der App, und
`vendor` darf nicht in ihrer `.sync-exclude.lst` stehen, sonst fehlen die Dateien
auf dem anderen Rechner. Liegt es nicht im Git, gehört `vendor` in die
`.gitignore` und in die `.sync-exclude.lst`. Stellt eine App auf Strauss um,
kommt `vendor/` im selben PR ins Git, und beide Einträge fallen weg.

### vendor/ im Release

`nc-pack` holt `vendor/` nie aus dem Arbeitsbaum. Der ist per Nextcloud zwischen
Rechnern synchronisiert und veraltet, sobald sich `composer.lock` bewegt
(Dependabot, Abhängigkeits-PRs). Für jede App mit composer-Runtime braucht
`nc-pack` deshalb Docker und Netz.

- **`vendor/` im Git** (worktime, contractmanager): ausgeliefert wird der Stand
  aus `HEAD`, so wie er per PR geprüft wurde.
- **`vendor/` nicht im Git** (rechnungswerk): `nc-pack` baut es aus
  `HEAD:composer.json` und `HEAD:composer.lock` in einem Wegwerf-Ordner, mit
  `composer install --no-dev --optimize-autoloader` im gepinnten
  Composer-Container (dieselbe Härtung wie `nc-vendor-build`). Gescopte Apps
  (Strauss) müssen `vendor/` im Git führen. `vendor/bin` (Composers
  Programm-Verweise) wird nicht ausgeliefert, jeder andere Symlink im gebauten
  `vendor/` bricht das Packen ab.
- **Sicherheitshinweise:** Vorher läuft `composer audit --locked --no-dev`
  gegen den Lock aus `HEAD`, in beiden Fällen. Ein Paket mit bekannter Lücke
  bricht das Packen ab; `composer install` allein blockiert das nicht. Einzige
  erlaubte Ausnahme ist `config.policy.advisories.ignore-id` mit einer
  Begründung je Hinweis-ID (`{"PKSA-…": "Grund"}`); `nc-pack` gibt jede
  Ausnahme aus. Das Audit läuft gegen eine eigene, frisch erzeugte
  `composer.json` mit nur diesen Ausnahmen und ohne Skripte und Plugins:
  `config.audit.*`, `repositories`, `scripts` und alles Übrige aus der
  `composer.json` der App gelten für diese Prüfung nicht.

Danach prüfen dieselben Regeln (`bin/vendor-regeln.mjs`) das ausgelieferte
`vendor/`: keine Dev-Pakete, nichts außerhalb von `composer.lock`, jede
Runtime-Version wie im Lock. `nc-pack` bricht vor dem Signieren ab,
`nc-release-check` prüft den fertigen Tarball (Check 17, gegen den Lock aus
`HEAD`).

Apps, die `vendor/` im Git führen, prüfen es zusätzlich in der CI mit
`npx nc-vendor-check`: rot, sobald `vendor/` nicht zu `composer.lock` passt
(Dev-Pakete, fremde Pakete, abweichende Versionen, bei gescopten Apps auch die
Prefixe). So kann ein veraltetes `vendor/` gar nicht erst gemergt werden. Ohne
`vendor/` im Repo ist der Check grün, dann baut `nc-pack` es beim Release.

Test-Haken: `NC_TOOLING_DOCKER` ersetzt das `docker`-Programm (die Tests nutzen
damit `tests/fixtures/fake-docker.mjs`). `nc-pack` meldet es rot, wenn er gesetzt
ist; für echte Releases nie setzen.

## Verbreitung messen (`verbreitung.yml`)

Der Workflow `verbreitung` misst **quartalsweise** (1.1., 1.4., 1.7., 1.10.) die
Download-Zähler der Release-Tarballs aller Flotten-Apps und schreibt das
Ergebnis als Kommentar in nc-app-tooling#19. Von Hand: `gh workflow run
verbreitung.yml`, oder lokal ohne Posten `node .github/scripts/verbreitung.mjs`.

Der App Store nennt keine Installationszahlen. Die Store-Einträge verlinken aber
die Tarballs auf GitHub, und GitHub zählt jeden Abruf. Zwei Zahlen je App:

- **Downloads gesamt:** Installationen, Updates und Abrufe des Stores zusammen.
  Das ist **nicht** die Zahl der Instanzen.
- **Downloads des ausgerollten Release:** das jüngste Release, das mindestens
  21 Tage alt ist. Bis dahin haben die meisten Instanzen aktualisiert, die Zahl
  ist die Näherung für aktive Instanzen.

Jeder Kommentar trägt seine Messung maschinenlesbar in einem HTML-Kommentar.
Der nächste Lauf liest die jüngste davon und rechnet die Veränderung. Hat das
ausgerollte Release inzwischen gewechselt, wird nicht verrechnet, sondern der
alte Wert daneben genannt. Eine eigene Ablage braucht es nicht.

Das Issue ist öffentlich. Als Vormessung zählt deshalb nur ein Kommentar des
Workflows selbst, und nur in exakt der erwarteten Form. Ein Kommentar eines
Mitglieds der Organisation zählt nur bei einem Lauf mit persönlichem Token: Dem
Token des Workflows zeigt GitHub die Mitgliedschaft nicht, eine von Hand
gepostete Messung übergeht er. Sonst könnte ein Fremder dem nächsten Lauf Zahlen und Text
unterschieben.

„Jüngstes Release" heißt: zuletzt veröffentlicht. Ein nachgeschobener Patch auf
einer alten Linie würde deshalb nach 21 Tagen zum Maßstab. Das kam bisher nicht
vor, steht aber hier, damit ein Einbruch der Zahl richtig gelesen wird.

Der Workflow läuft mit dem `GITHUB_TOKEN` dieses Repos (`issues: write`). Die
App-Repos sind öffentlich, ihre Release-Zahlen sind ohne weitere Rechte lesbar.

## Composite Action `ocp-versionen`

Leitet die zu testenden `nextcloud/ocp`-Versionen aus `appinfo/info.xml` ab und
**filtert sie nach der PHP-Version des Jobs**. Ersetzt die ~25 Zeilen Bash, die
sonst je App in `phpunit.yml` kopiert würden (nc-app-tooling#28).

```yaml
      - uses: cpcMomentum/nc-app-tooling/.github/actions/ocp-versionen@v1.16.0
        id: derive
        with:
          php-version: ${{ matrix.php-version }}
      - env:
          OCP_VERSIONS: ${{ steps.derive.outputs.ocp }}
        run: |
          for ocp in $OCP_VERSIONS; do
            composer require --dev --no-update "nextcloud/ocp:$ocp"
            composer update --no-interaction --prefer-dist
            composer test
          done
```

**Warum es das braucht.** NC 35 lässt PHP 8.2 fallen (`nextcloud/ocp` v35
verlangt `~8.3 || ~8.4 || ~8.5`). Die Apps pinnen `config.platform.php` aber auf
ihre eigene Untergrenze (8.2), damit das ausgelieferte `vendor/` dort läuft. Der
Pin ist richtig — er gilt dem Release. Für den Testlauf ist er falsch: ohne
diesen Filter scheitert der Job „PHP 8.2" schon an der `composer`-Auflösung, und
genau diese Fehldiagnose meldete `nc-compat` als „API-Änderung in NC 35"
(contractmanager#414). Betrifft alle fünf Apps und kommt bei jedem neuen
NC-Major wieder.

Läuft mit dem auf dem Runner vorinstallierten Node (nur Builtins + `fetch`) —
**kein `setup-node`, kein `npm ci`**, damit die kurzen PHP-Jobs kurz bleiben.

| Ein-/Ausgabe | |
|---|---|
| Eingabe `php-version` | PHP-Version des Jobs, z. B. `8.2` |
| Ausgabe `ocp` | `^32.0 ^33.0 ^34.0` (leerzeichengetrennt, für die Schleife) |
| Ausgabe `uebersprungen` | `^35.0 (braucht PHP >= 8.3)`, fürs Protokoll |

`min`/`max` kommen aus `<nextcloud min-version max-version/>`; ein `max-version`-
Bump zieht die getesteten Versionen automatisch mit. Die PHP-Untergrenze je
`ocp`-Version wird aus deren `require.php` auf Packagist gelesen (kleinste
genannte `x.y`), nicht aus einer Tabelle. Verhalten in den Randfällen:

| Fall | Verhalten |
|---|---|
| `min`/`max` fehlt in `info.xml` | Exit 1 |
| Packagist nicht erreichbar | Exit 1 (ein stummer Netzfehler darf nicht als „alles grün" durchgehen) |
| Version im Bereich, aber auf Packagist **nicht gefunden** | Exit 1 („Tag-Schreibweise geändert?") — nicht als „keine Einschränkung" verkleiden, sonst fällt der Filter still auf ungefiltert zurück |
| Version gefunden, aber **ohne** `php`-Anforderung | eingeschlossen (läuft überall) |
| keine Version läuft auf diesem PHP | Exit 1 (Matrix und `info.xml` passen nicht zusammen) |

Für Tests liest die Action die Packagist-Antwort per `OCP_PACKAGIST_FILE` aus
einer lokalen Datei statt aus dem Netz — dieselbe Idee wie
`NC_COMPAT_LATEST_MAJOR` bei `nc-compat-check`.

### Die eine Zeile daneben (bewusst nicht in der Action)

Der Filter sagt nur, **welche** `ocp`-Versionen laufen. Damit `composer` sie auf
dem Job-PHP auch auflöst, muss der Platform-Pin für den Wegwerf-Testlauf weichen
— das ist je eine Zeile und bleibt im Workflow, nicht in der Action:

- **`phpunit.yml`**, vor dem Testlauf: `composer config platform.php "$MATRIX_PHP"`
  (nur im Arbeitsverzeichnis des Laufs, nichts davon wird committet).
- **`nc-compat.yml`**, vor dem Kompat-Test: `composer config --unset platform.php`,
  damit der Wächter beim nächsten Major wirklich testet.

## Geteilter Workflow `install-db`

Installiert die App frisch auf **MariaDB 11 und MySQL 8.4** und macht den Lauf
rot, wenn eine Migration dort scheitert. SQLite und Postgres verbergen Fehler
wie die Zeilengröße (projektwerk#510). `nc-schema-check` fängt die bekannten
Regeln statisch ab, dieser Lauf ist die Probe gegen die echte Datenbank.

```yaml
name: install-db

on:
  pull_request:
  push:
    branches: [main, develop]

concurrency:
  group: ${{ github.workflow }}-${{ github.ref }}
  cancel-in-progress: ${{ github.event_name == 'pull_request' }}

permissions:
  contents: read

jobs:
  install-db:
    uses: cpcMomentum/nc-app-tooling/.github/workflows/install-db.yml@v1.25.0
```

Ablauf je Datenbank: `nextcloud/server` auf `stable<min-version>` auschecken,
`composer install --no-dev` in der App (falls `composer.json`), Nextcloud mit
der Datenbank installieren, `occ app:enable`, danach muss
`installed_version` gesetzt sein. Im Fehlerfall steht `nextcloud.log` im Lauf.
`mariadb:11` enthält kein `mysqladmin` mehr, deshalb hat jede Datenbank ihren
eigenen Health-Check.

| Eingabe | Standard | |
|---|---|---|
| `php-version` | `8.4` | PHP des Servers |
| `server-branch` | leer | Zweig von `nextcloud/server`, leer = `stable<min-version>` |

Die Checks heißen `install-db / Installation (mariadb)` und
`install-db / Installation (mysql)`.

Grenzen: Eine Neuinstallation wendet nur das Endschema aller Migrationen an.
Scheitert ein Upgrade an einem Zwischenstand, sieht dieser Lauf das nicht; das
meldet `nc-schema-check`, der jede Migration einzeln bewertet. Kann der
abgeleitete Zweig `stable<min-version>` PHP 8.4 nicht, `php-version` oder
`server-branch` setzen.

## Geteilter Workflow `e2e`

Playwright-Klicktests gegen eine **echte, bedienbare Nextcloud**. Viele Fehler
zeigen sich nur beim Durchklicken: ein sichtbares, aber verdecktes Schließen-X,
eine Frist, die sich eintragen lässt und vom Server still verworfen wird.
Unit-Tests sehen so etwas prinzipbedingt nicht (nc-app-tooling#34).

Der Workflow baut die Instanz und startet die Tests. Die **Specs gehören der
App**: `playwright.config.ts`, `tests/e2e/*.spec.ts` und `@playwright/test` als
devDependency. Die App behält außerdem Auslöser und Concurrency:

```yaml
name: e2e

on:
  push:
    branches: [main, develop]
  pull_request:
  workflow_dispatch: {}

concurrency:
  group: ${{ github.workflow }}-${{ github.ref }}
  cancel-in-progress: ${{ github.event_name == 'pull_request' }}

permissions:
  contents: read

jobs:
  e2e:
    uses: cpcMomentum/nc-app-tooling/.github/workflows/e2e.yml@v1.21.0
```

Was der Lauf tut, in dieser Reihenfolge:

1. `nextcloud/server` auschecken, Zweig `stable<min-version>` aus `info.xml`
   (die Untergrenze, dort landet ein Bruch zuerst). Die App-ID kommt ebenfalls
   aus `info.xml`.
2. `composer install` in der App, falls sie eine `composer.json` hat.
   Nextcloud mit SQLite installieren, App aktivieren (fährt die Migrationen),
   `password_policy` abschalten, Hintergrundjobs auf System-Cron stellen.
3. Das Provisionierungsskript der App ausführen (Testkonten, Testdaten).
4. Nextcloud über `php -S` mit vier Arbeitern unter `http://localhost:8080`
   ausliefern. Ohne Rewrite, die App liegt also unter `/index.php/apps/<id>/`.
5. `npm ci`, Chromium installieren, `npx playwright test`.
6. Im Fehlerfall: Playwright-Bericht als Artefakt, dazu `php -S`-Protokoll und
   `nextcloud.log` im Lauf.

| Eingabe | Standard | |
|---|---|---|
| `php-version` | `8.4` | PHP des Servers |
| `node-version` | `24` | Node für Playwright |
| `server-branch` | leer | Zweig von `nextcloud/server`, leer = `stable<min-version>` |
| `provision` | `tests/e2e/provision.sh` | Pfad zum Skript der App für Testkonten (nur der Pfad, keine Argumente), leer = keins |
| `url-env` | `NC_E2E_URL` | Variable, in der die Tests die Adresse finden |
| `occ-env` | `NC_OCC` | Variable, in der das Provisionierungsskript den `occ`-Aufruf findet (`php occ`) |

Variablennamen bestehen aus Großbuchstaben, Ziffern und Unterstrich. Reservierte
Namen wie `PATH` oder `GITHUB_*` lehnt der Lauf ab.

Das Provisionierungsskript läuft im Serververzeichnis und muss ausführbar und
idempotent sein. Lokal bekommt es über dieselbe Variable den Container-Aufruf
(`docker exec -u www-data -i nextcloud-dev php occ`), damit es nicht zwei
Skripte gibt, die auseinanderlaufen.

**Zwei feste Regeln, die der Workflow durchsetzt:**

- **`npm ci`, nie `rm -f package-lock.json && npm install`.** Der alte Weg löste
  die Abhängigkeiten bei jedem Lauf live gegen die Registry auf. Am 28.09.2026
  ergab das drei rote Läufe, weil eine frisch veröffentlichte Version noch nicht
  verteilt war. Das Lockfile pinnte eine ältere, mit `npm ci` wäre der Lauf grün
  gewesen. In keinem Workflow wird die Lock-Datei gelöscht.
- **Kein `npm run build`.** Getestet wird das eingecheckte Bundle in `js/` und
  `css/`, denn das wird ausgeliefert. Ein Neubau im Lauf würde einen vergessenen
  Build verdecken.

Der Job heißt `E2E (Chromium)`. Als Statuscheck erscheint er in der App als
`<Job des Aufrufers> / E2E (Chromium)`, im Beispiel also `e2e / E2E (Chromium)`.
Wer ihn in ein Ruleset aufnimmt, muss genau diesen Namen eintragen.

## Abgelöst: `nc-bundle-check`

Gab es von v1.6.0 bis v1.10.0. Er fing vergessene Frontend-Builds über eine
Heuristik: „`src/` geändert, `js/` nicht → Build vergessen". Beides war ungenau.
Typangaben und Kommentare verschwinden beim Kompilieren, „Quelle geändert,
Bundle unverändert" ist also oft ein **korrekter** Zustand — und umgekehrt galt
jede beliebige Änderung unter `js/` als „mitgebaut", ein Bundle aus einem
fremden Stand bestand die Prüfung. Sein Ausweg `[skip bundle-check]` schaltete
ihn flottenweit ab.

Der naheliegende Byte-Diff galt als unmöglich, weil die CI das Lockfile wegwarf
(`rm -f package-lock.json`, mit Verweis auf npm/cli#4828). Das hielt der
Gegenprüfung nicht stand: der Fehler, der bei `npm ci` tatsächlich auftrat, war
ein Auflösungsfehler von npm 10 auf einem synchronen Lockfile. Mit npm 11 läuft
`npm ci` durch, und danach bauen alle fünf Apps unter Linux **byte-identisch**
zum eingecheckten Bundle.

Seit 08/2026 steht deshalb in der CI der Apps ein echter Vergleich:

```yaml
      - name: Produktions-Build
        run: npm run build

      - name: Bundle passt zum Quellstand
        run: git diff --exit-code -- js/ css/
```

Kein eigenes Werkzeug nötig — gebaut wurde ohnehin schon. Für den Release, wo
gegen HEAD statt gegen den Arbeitsbaum verglichen werden muss, gibt es
`nc-bundle-fresh`.

## App-Sperre im `nc-pre-commit`

Die Apps liegen in einem per Nextcloud synchronisierten Ordner, in dem zwei Macs arbeiten. Committen beide
gleichzeitig ins selbe Repo, kann `.git` beschädigt werden. Die Sperre pro App liegt deshalb im Parent-Ordner
(`../.claude/hooks/app-lock.mjs`, Regeln dort in `docs/20261123_zusammenarbeit-axel-sven-plan.md`).

`nc-pre-commit` ruft als Schritt 0 `node ../.claude/hooks/app-lock.mjs --check <repo>` auf, **sofern die Datei
existiert**. Exit 1 blockiert den Commit mit dem Grund (wer die App gerade bearbeitet). In CI und in einem eigenen
Klon fehlt die Datei, dann entfällt der Schritt. Claude-Sitzungen sperrt zusätzlich ein PreToolUse-Hook schon vor
dem ersten Schreibschritt; der Git-Hook fängt Commits ohne Claude ab (Terminal, IDE).

## Tests

```bash
npm test
```

Sie bauen sich eine Wegwerf-App mit eigenem Build-Skript, brauchen weder
Nextcloud noch eine der fünf Apps und laufen in Sekunden. In der CI gegen
Node 20 und 24.

Sechs Werkzeuge prüfen fünf Apps — und bis zum 15.08.2026 prüfte niemand die
Werkzeuge. Vier der Werkzeugfehler, die in den Apps aufgefallen sind, wären
hier aufgefallen. Der fünfte fiel beim Bau des Schema-Prüfers auf: er meldete
„Indexnname zu lang", weil sich aus „Index" und „Spalte" kein gemeinsames Wort
bilden lässt. Das hat der Test gefunden, nicht das Lesen.

## Beitragen

Änderungen wirken auf alle fünf Apps. Vor dem Tag gegen jede laufen lassen:

```bash
for a in worktime contractmanager rechnungswerk vinarium projektwerk; do
  ( cd ../$a && node ../nc-app-tooling/bin/l10n-check.mjs )
done
```

Für `nc-bundle-fresh` derselbe Lauf mit `bin/bundle-fresh.mjs`. Er dauert je App
6 bis 17 Sekunden, weil er wirklich installiert und baut. `nc-schema-check` und
`nc-notification-check` laufen in Millisekunden und müssen über alle fünf grün
sein, bevor sie ausgerollt werden — ein Fehlalarm im Pre-Commit blockiert sonst
flottenweit jeden Commit an einer Migration oder einem Notifier.

Dann Tag **und** `version` im selben Commit setzen, danach die Apps nachziehen.

Keine Laufzeit-Abhängigkeiten. Läuft mit dem Node, das ohnehin da ist.

## Lizenz

AGPL-3.0-or-later, wie die Apps.
