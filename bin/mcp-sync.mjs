#!/usr/bin/env node
/**
 * nc-mcp-sync — kopiert den MCP-Kern aus nc-app-tooling in die App (nc-app-tooling#58).
 *
 *   npx nc-mcp-sync            # im Wurzelverzeichnis der App: lib/Mcp/Core/ neu schreiben
 *   npx nc-mcp-sync --check    # nur vergleichen, Exit 1 bei jeder Abweichung (CI)
 *
 * Kein Composer-Paket, weil Nextcloud alle Apps in einen PHP-Prozess laedt und
 * gleiche Klassen in verschiedenen Versionen kollidieren wuerden. Jede App
 * bekommt den Kern als Kopie im eigenen Namensraum OCA\<namespace>\Mcp\Core.
 */

import { createHash } from 'node:crypto'
import { existsSync, mkdirSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const red = (s) => `\x1b[31m${s}\x1b[0m`
const green = (s) => `\x1b[32m${s}\x1b[0m`

const KIT = join(dirname(fileURLToPath(import.meta.url)), '..', 'mcp', 'src')
const KIT_NAMESPACE = 'NcAppTooling\\Mcp\\Core'
const ZIEL = 'lib/Mcp/Core'
const MANIFEST = 'mcp-kit.json'

const check = process.argv.includes('--check')

function abbruch(text) {
	console.error(red(`nc-mcp-sync: ${text}`))
	process.exit(1)
}

if (!existsSync('appinfo/info.xml')) abbruch('appinfo/info.xml nicht gefunden, im Wurzelverzeichnis der App ausfuehren.')
const info = readFileSync('appinfo/info.xml', 'utf8').replace(/<!--[\s\S]*?-->/g, '')
const treffer = [...info.matchAll(/<namespace>\s*([^<]*?)\s*<\/namespace>/g)].map((m) => m[1])
if (treffer.length > 1) abbruch(`mehrere <namespace> in appinfo/info.xml (${treffer.join(', ')}), eindeutig machen.`)
const namespace = /^[A-Za-z_][A-Za-z0-9_]*$/.test(treffer[0] ?? '') ? treffer[0] : null
if (!namespace) abbruch('keine gueltige <namespace> in appinfo/info.xml.')

const kitVersion = JSON.parse(readFileSync(join(KIT, '..', '..', 'package.json'), 'utf8')).version
const zielNamespace = `OCA\\${namespace}\\Mcp\\Core`

const sha256 = (text) => createHash('sha256').update(text).digest('hex')
// macOS legt .DS_Store und ._* an; die gehoeren weder ins Kit noch in die Pruefung.
const sichtbar = (name) => !name.startsWith('.')

/** Erwarteter Inhalt je Datei: Kit-Quelle mit dem Namensraum der App. */
const erwartet = new Map(
	readdirSync(KIT).filter((f) => f.endsWith('.php') && sichtbar(f)).sort()
		.map((f) => [f, readFileSync(join(KIT, f), 'utf8').replaceAll(KIT_NAMESPACE, zielNamespace)]),
)
if (erwartet.size === 0) abbruch(`keine Kern-Dateien unter ${KIT} gefunden.`)

const manifest = JSON.stringify({
	kit: 'nc-app-tooling',
	version: kitVersion,
	namespace: zielNamespace,
	files: Object.fromEntries([...erwartet].map(([f, inhalt]) => [f, sha256(inhalt)])),
}, null, '\t') + '\n'

if (check) {
	const befunde = []
	if (!existsSync(ZIEL)) {
		abbruch(`${ZIEL}/ fehlt, nc-mcp-sync ist noch nie gelaufen.`)
	}
	if (!statSync(ZIEL).isDirectory()) abbruch(`${ZIEL} ist kein Verzeichnis.`)
	const eintraege = readdirSync(ZIEL, { withFileTypes: true }).filter((e) => sichtbar(e.name) && e.name !== MANIFEST)
	for (const e of eintraege.filter((x) => x.isDirectory())) befunde.push(`${e.name}/ ist ein Verzeichnis, das nicht zum Kit gehoert`)
	const vorhanden = eintraege.filter((e) => !e.isDirectory()).map((e) => e.name)
	for (const [datei, inhalt] of erwartet) {
		const pfad = join(ZIEL, datei)
		if (!existsSync(pfad)) befunde.push(`${datei} fehlt`)
		else if (readFileSync(pfad, 'utf8') !== inhalt) befunde.push(`${datei} weicht vom Kit ab (Handaenderung oder vergessener Sync)`)
	}
	for (const datei of vorhanden) {
		if (!erwartet.has(datei)) befunde.push(`${datei} gehoert nicht zum Kit`)
	}
	const manifestPfad = join(ZIEL, MANIFEST)
	if (!existsSync(manifestPfad)) befunde.push(`${MANIFEST} fehlt`)
	else if (readFileSync(manifestPfad, 'utf8') !== manifest) {
		const alt = (() => {
			try {
				return JSON.parse(readFileSync(manifestPfad, 'utf8')).version
			} catch {
				return '?'
			}
		})()
		befunde.push(`${MANIFEST} passt nicht zum Kit (Kopie ${alt}, Kit ${kitVersion})`)
	}

	if (befunde.length) {
		console.error(red(`✗ nc-mcp-sync --check: ${ZIEL}/ entspricht nicht Kit ${kitVersion}:`))
		befunde.forEach((b) => console.error(red(`  • ${b}`)))
		console.error('  Beheben: npx nc-mcp-sync ausfuehren. Aenderungen am Kern nur per PR in nc-app-tooling.')
		process.exit(1)
	}
	console.log(green(`✓ nc-mcp-sync --check: ${erwartet.size} Dateien entsprechen Kit ${kitVersion}.`))
	process.exit(0)
}

if (existsSync(ZIEL) && !statSync(ZIEL).isDirectory()) abbruch(`${ZIEL} ist kein Verzeichnis.`)
mkdirSync(ZIEL, { recursive: true })
for (const e of readdirSync(ZIEL, { withFileTypes: true })) {
	if (sichtbar(e.name) && e.name !== MANIFEST && !erwartet.has(e.name)) rmSync(join(ZIEL, e.name), { recursive: true })
}
for (const [datei, inhalt] of erwartet) writeFileSync(join(ZIEL, datei), inhalt)
writeFileSync(join(ZIEL, MANIFEST), manifest)
console.log(green(`✓ nc-mcp-sync: ${erwartet.size} Dateien aus Kit ${kitVersion} nach ${ZIEL}/ (${zielNamespace}).`))
