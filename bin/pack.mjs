#!/usr/bin/env node
/**
 * nc-pack — erzeugt den Release-Baum (Sign-Tree = Tarball-Tree) aus EINER Quelle.
 *
 *   npx nc-pack [--out <dir>] [--verbose]
 *
 * Im Wurzelverzeichnis der App ausfuehren. Ergebnis: <out>/<app>/ —
 * signierfertig. Ohne --out ein frisches Temp-Verzeichnis; der Pfad steht als
 * letzte Zeile der Ausgabe.
 *
 * WARUM (nc-app-tooling#20): Die Exclude-Menge lag an drei Stellen im
 * /release-Skill (rm-Liste in 4.1, find-delete in 4.2, tar --exclude in 5.1)
 * plus der Whitelist in nc-release-check. Vier Quellen, die drifteten — .nvmrc,
 * *.crt, spike/ rutschten wiederholt durch, und Check 9 schlug erst NACH dem
 * kompletten Signier- und Packlauf an. Prosa als Regelquelle hat keinen
 * Fehlerfall; ein Werkzeug schon.
 *
 * WIE:
 *   1. `git archive HEAD` — alle Quellen aus HEAD, respektiert die App-
 *      `.gitattributes export-ignore` (nc-app-tooling#21). So kann kein
 *      uncommitteter Feature-Code in den signierten Baum geraten.
 *      Eine eingecheckte appinfo/signature.json faellt weg, sie gehoert zur
 *      letzten Version.
 *   2. Build-Ausgabe js/ css/ aus dem Arbeitsbaum darueberlegen — die
 *      entsteht erst beim Bauen, liegt also nicht in HEAD. (Dass js/ zu HEAD
 *      passt, sichert nc-bundle-fresh im Schritt davor.) vendor/ kommt aus
 *      HEAD, wenn es im Git liegt; sonst baut nc-pack es aus HEAD:composer.lock
 *      in einem Wegwerf-Ordner (composer install --no-dev im gepinnten
 *      Container), nach einem composer audit gegen den Lock. Das vendor/ im
 *      Arbeitsbaum fasst nc-pack nie an.
 *   3. Die NC-/Store-Strips raus (istNcStrip) — *.crt, .htaccess, *.map …
 *   4. Selbst-Check gegen die Whitelist — fail-fast VOR dem Signieren.
 *
 * Die Regeln (WHITELIST, istNcStrip, brauchtVendor) stehen in release-regeln.mjs
 * und werden von nc-release-check GEGEN den fertigen Tarball geprueft. Eine
 * Quelle fuer Bauen und Pruefen.
 */

import { execFileSync, spawnSync } from 'node:child_process'
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs'
import { join, relative, sep } from 'node:path'
import { tmpdir } from 'node:os'

import { APPINFO_ERLAUBT, BUILD_OVERLAY, WHITELIST, appId, brauchtVendor, istNcStrip } from './release-regeln.mjs'
import { COMPOSER_IMAGE, dockerArgs, pruefeVendor } from './vendor-regeln.mjs'

const red = (s) => `\x1b[31m${s}\x1b[0m`
const green = (s) => `\x1b[32m${s}\x1b[0m`
const dim = (s) => `\x1b[2m${s}\x1b[0m`

const argv = process.argv.slice(2)
const AUSFUEHRLICH = argv.includes('--verbose')
const outArg = (() => {
	const i = argv.indexOf('--out')
	return i >= 0 ? argv[i + 1] : null
})()

if (!existsSync('appinfo/info.xml')) {
	console.error(red('nc-pack: appinfo/info.xml nicht gefunden — im Wurzelverzeichnis der App ausfuehren.'))
	process.exit(2)
}
const APP = appId(readFileSync('appinfo/info.xml', 'utf8'))
if (!APP) {
	console.error(red('nc-pack: appinfo/info.xml enthaelt kein <id>-Element'))
	process.exit(2)
}

const HEAD = execFileSync('git', ['rev-parse', '--short', 'HEAD'], { encoding: 'utf8' }).trim()
console.log(`${APP} — Release-Baum aus HEAD ${HEAD}\n`)

const out = outArg ?? mkdtempSync(join(tmpdir(), 'nc-pack-'))
const bau = join(out, APP)
rmSync(bau, { recursive: true, force: true })
mkdirSync(bau, { recursive: true })

const schritt = (text) => process.stdout.write(dim(`  ${text} … `))
const fertig = () => console.log(green('ok'))

// 1. Quellen aus HEAD (export-ignore-gefiltert).
schritt('git archive HEAD')
execFileSync('bash', ['-c', `git archive HEAD | tar -x -C '${bau}'`],
	{ stdio: AUSFUEHRLICH ? 'inherit' : ['ignore', 'ignore', 'inherit'] })
// Eingecheckt ist die Signatur der letzten Version; ohne sie meldet nc-release-check ein vergessenes Signieren.
rmSync(join(bau, 'appinfo/signature.json'), { force: true })
fertig()

// 2. Build-Ausgabe js/ css/ aus dem Arbeitsbaum darueberlegen, vendor/ nur, wenn die
//    App eine Runtime ausliefert (dasselbe Kriterium wie nc-release-check).
const wegwerfOrdner = []
process.on('exit', () => wegwerfOrdner.forEach((p) => rmSync(p, { recursive: true, force: true })))
const abbruch = (text) => {
	console.log('\n' + red(`✗ ${text}`))
	wegwerfOrdner.forEach((p) => rmSync(p, { recursive: true, force: true }))
	if (!outArg) rmSync(out, { recursive: true, force: true })
	process.exit(2)
}
const ausHead = (datei) => {
	if (spawnSync('git', ['cat-file', '-e', `HEAD:./${datei}`]).status !== 0) return null
	const r = spawnSync('git', ['show', `HEAD:./${datei}`], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 })
	if (r.status !== 0) abbruch(`git show HEAD:./${datei} fehlgeschlagen: ${(r.stderr || r.error?.message || '').trim()}`)
	return r.stdout
}
const composerJson = ausHead('composer.json')
const liefertVendor = composerJson !== null && brauchtVendor(composerJson)
const lockAusHead = ausHead('composer.lock')
const vendorImGit = execFileSync('git', ['ls-tree', '-r', '--name-only', 'HEAD', '--', 'vendor'], { encoding: 'utf8' }).trim() !== ''

schritt('Build-Ausgabe js/ css/')
for (const ordner of BUILD_OVERLAY) {
	if (!existsSync(ordner)) continue
	rmSync(join(bau, ordner), { recursive: true, force: true })
	cpSync(ordner, join(bau, ordner), { recursive: true })
}
fertig()

const DOCKER = process.env.NC_TOOLING_DOCKER || 'docker'
const TIMEOUT_MS = 15 * 60 * 1000

/** Built from scratch: any other key of the repo's composer.json (repositories, scripts, config.audit …) could silence the audit. */
function auditComposerJson() {
	const ids = JSON.parse(composerJson).config?.policy?.advisories?.['ignore-id']
	if (ids === undefined) return { json: JSON.stringify({ name: 'nc-pack/audit' }), ausgenommen: {} }
	const begruendet = ids && typeof ids === 'object' && !Array.isArray(ids)
		&& Object.values(ids).every((grund) => typeof grund === 'string' && grund.trim() !== '')
	if (!begruendet) abbruch('config.policy.advisories.ignore-id braucht je Hinweis-ID eine Begruendung ({"ID": "Grund"}).')
	return { json: JSON.stringify({ name: 'nc-pack/audit', config: { policy: { advisories: { 'ignore-id': ids } } } }), ausgenommen: ids }
}

function stagingAnlegen() {
	const basis = tmpdir()
	// --mount takes comma-separated key=value pairs, so these characters would change the mount.
	if (/[,:"\n]/.test(basis)) abbruch(`Pfad mit Komma, Doppelpunkt oder Anfuehrungszeichen wird nicht gemountet: ${basis}`)
	const staging = mkdtempSync(join(basis, 'nc-pack-vendor-'))
	wegwerfOrdner.push(staging)
	const audit = auditComposerJson()
	writeFileSync(join(staging, 'composer.json'), composerJson)
	writeFileSync(join(staging, 'composer.lock'), lockAusHead)
	writeFileSync(join(staging, 'composer.audit.json'), audit.json)
	writeFileSync(join(staging, 'composer.audit.lock'), lockAusHead)
	if (existsSync(join(bau, 'lib'))) cpSync(join(bau, 'lib'), join(staging, 'lib'), { recursive: true })
	return { staging, ausgenommen: audit.ausgenommen }
}

function imContainer(staging, befehl, was) {
	const benutzer = typeof process.getuid === 'function' ? `${process.getuid()}:${process.getgid()}` : null
	const lauf = spawnSync(DOCKER,
		dockerArgs({ image: COMPOSER_IMAGE, appDir: staging, schritte: [befehl], netz: true, benutzer }),
		{ encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 64 * 1024 * 1024, timeout: TIMEOUT_MS })
	const ausgabe = `${lauf.stdout ?? ''}${lauf.stderr ?? ''}`
	if (AUSFUEHRLICH) process.stdout.write(ausgabe)
	if (lauf.error?.code === 'ETIMEDOUT') abbruch(`${was}: Timeout nach ${TIMEOUT_MS / 60000} min.`)
	if (lauf.error) abbruch(`docker nicht startbar: ${lauf.error.message}`)
	if (lauf.status === 0) return
	console.log('\n' + ausgabe.trim())
	if (/security vulnerability advisor/i.test(ausgabe)) {
		abbruch('composer.lock enthaelt Pakete mit Sicherheitshinweis — Paket aktualisieren oder den Hinweis in composer.json begruendet ausnehmen (config.policy.advisories.ignore-id).')
	}
	abbruch(`${was} im Container fehlgeschlagen (Exit ${lauf.status}).`)
}

function symlinksUnter(wurzel, rel = '') {
	const gefunden = []
	for (const eintrag of readdirSync(join(wurzel, rel), { withFileTypes: true })) {
		const p = rel ? `${rel}/${eintrag.name}` : eintrag.name
		if (eintrag.isSymbolicLink()) gefunden.push(p)
		else if (eintrag.isDirectory()) gefunden.push(...symlinksUnter(wurzel, p))
	}
	return gefunden
}

const AUDIT = 'COMPOSER=composer.audit.json composer audit --locked --no-dev --abandoned=report --no-interaction --no-scripts --no-plugins'
const INSTALL = 'composer install --no-dev --no-interaction --no-progress --no-scripts --no-plugins --optimize-autoloader --ignore-platform-req=\'ext-*\''

if (!liefertVendor) {
	rmSync(join(bau, 'vendor'), { recursive: true, force: true })
} else {
	if (lockAusHead === null) abbruch('composer.lock fehlt in HEAD — vendor/ laesst sich nicht pruefen und nicht reproduzierbar bauen.')
	if (process.env.NC_TOOLING_DOCKER) console.log(red(`  NC_TOOLING_DOCKER aktiv: ${DOCKER} statt docker`))
	const scoped = Boolean(JSON.parse(composerJson).extra?.strauss)
	if (!vendorImGit && scoped) {
		abbruch('gescoptes vendor/prefixed gehoert ins Git: npm run vendor:build ausfuehren und vendor/ committen.')
	}
	schritt(vendorImGit ? 'vendor/ aus HEAD, Sicherheitshinweise pruefen (Docker)' : 'vendor/ aus composer.lock bauen (Docker)')
	const { staging, ausgenommen } = stagingAnlegen()
	imContainer(staging, AUDIT, 'composer audit')
	if (!vendorImGit) {
		imContainer(staging, INSTALL, 'composer install')
		if (!existsSync(join(staging, 'vendor'))) abbruch('composer install im Container fehlgeschlagen (kein vendor/ entstanden).')
		// Composer's bin proxies are symlinks into the throwaway folder and nothing a Nextcloud app runs.
		rmSync(join(staging, 'vendor', 'bin'), { recursive: true, force: true })
		const links = symlinksUnter(join(staging, 'vendor'))
		if (links.length) abbruch(`Symlink im gebauten vendor/ — wird nicht ausgeliefert: ${links.map((p) => `vendor/${p}`).join(', ')}`)
		rmSync(join(bau, 'vendor'), { recursive: true, force: true })
		cpSync(join(staging, 'vendor'), join(bau, 'vendor'), { recursive: true })
	}
	rmSync(staging, { recursive: true, force: true })
	fertig()
	for (const [id, grund] of Object.entries(ausgenommen)) console.log(dim(`    ausgenommener Sicherheitshinweis ${id}: ${grund}`))
	if (!existsSync(join(bau, 'vendor', 'autoload.php'))) {
		abbruch('vendor/ fehlt im Release-Baum (export-ignore in .gitattributes?) — die App liefert eine composer-Runtime aus.')
	}
}

/** Alle Dateien unterhalb <wurzel>, relativ zu <wurzel>, POSIX-Trenner. */
function dateienUnter(wurzel) {
	const gefunden = []
	const ab = (verzeichnis) => {
		for (const eintrag of readdirSync(verzeichnis, { withFileTypes: true })) {
			const p = join(verzeichnis, eintrag.name)
			if (eintrag.isDirectory()) ab(p)
			else gefunden.push(relative(wurzel, p).split(sep).join('/'))
		}
	}
	ab(wurzel)
	return gefunden
}

// 3. NC-/Store-Strips raus.
schritt('NC-/Store-Strips')
let entfernt = 0
for (const rel of dateienUnter(bau)) {
	if (istNcStrip(rel)) { rmSync(join(bau, rel), { force: true }); entfernt++ }
}
console.log(green(`ok`) + dim(` (${entfernt} entfernt)`))

// 4. Selbst-Check gegen die Whitelist — dieselben Regeln wie nc-release-check.
const befunde = []
const top = [...new Set(readdirSync(bau, { withFileTypes: true }).map((e) => e.name))]
const fremd = top.filter((e) => !WHITELIST.has(e))
if (fremd.length) befunde.push(['unerwartete Eintraege oben im Baum', fremd])

const appinfoFremd = existsSync(join(bau, 'appinfo'))
	? dateienUnter(join(bau, 'appinfo')).filter((rel) => !APPINFO_ERLAUBT.has(rel))
	: []
if (appinfoFremd.length) befunde.push(['nur info.xml, routes.php, signature.json gehoeren nach appinfo/', appinfoFremd])

const RAT_WHITELIST = 'in die App-.gitattributes (export-ignore) oder in istNcStrip (release-regeln.mjs).'
const whitelistVerletzt = befunde.length > 0
if (liefertVendor) {
	const vendor = pruefeVendor(join(bau, 'vendor'), lockAusHead)
	if (vendor.fehler.length) {
		befunde.push(['vendor/ enthaelt mehr oder anderes als die Runtime aus composer.lock', vendor.fehler,
			vendor.scoped ? 'npm run vendor:build, committen, erneut packen.' : 'composer.lock in HEAD pruefen, erneut packen.'])
	}
}

if (befunde.length) {
	console.log('')
	console.log(red(whitelistVerletzt
		? '✗ Release-Baum verletzt die Whitelist — nicht signieren.'
		: '✗ vendor/ im Release-Baum ist nicht sauber — nicht signieren.') + '\n')
	for (const [text, treffer, rat = RAT_WHITELIST] of befunde) {
		console.log(`  ${text}:`)
		treffer.slice(0, 12).forEach((t) => console.log(dim(`    • ${t}`)))
		if (treffer.length > 12) console.log(dim(`    … und ${treffer.length - 12} weitere`))
		console.log(dim(`    → ${rat}`))
	}
	// Der halbfertige Baum ist wertlos — nicht liegen lassen, wenn wir ihn selbst
	// angelegt haben.
	if (!outArg) rmSync(out, { recursive: true, force: true })
	process.exit(2)
}

const anzahl = dateienUnter(bau).length
console.log('\n' + green(`✓ Release-Baum bereit (${anzahl} Datei(en)) — signierfertig.`))
console.log(bau)
