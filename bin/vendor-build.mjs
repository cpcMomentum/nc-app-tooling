#!/usr/bin/env node
// nc-vendor-build: builds vendor/prefixed with Strauss in a pinned Composer container, then checks it.
import { spawnSync } from 'node:child_process'
import { existsSync, readFileSync, realpathSync } from 'node:fs'
import { basename, isAbsolute, join } from 'node:path'
import { homedir } from 'node:os'
import { fileURLToPath } from 'node:url'

import { STRAUSS_SHA256, STRAUSS_VERSION, dockerArgs, holeStrauss, leseStraussConfig, pruefeBau } from './vendor-regeln.mjs'

const IMAGE = 'composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f'

const red = (s) => `\x1b[31m${s}\x1b[0m`
const green = (s) => `\x1b[32m${s}\x1b[0m`
const dim = (s) => `\x1b[2m${s}\x1b[0m`

export async function main({
	appDir = process.cwd(),
	env = process.env,
	laden,
	pin = { version: STRAUSS_VERSION, sha256: STRAUSS_SHA256 },
	docker = (args) => spawnSync('docker', args, { stdio: 'inherit' }),
	log = console.log,
	logFehler = console.error,
} = {}) {
	const abbruch = (text, code = 2) => {
		logFehler(red(`nc-vendor-build: ${text}`))
		return code
	}
	const pfad = (rel) => join(appDir, rel)

	for (const datei of ['appinfo/info.xml', 'composer.json', 'composer.lock']) {
		if (!existsSync(pfad(datei))) return abbruch(`${datei} nicht gefunden — im Wurzelverzeichnis der App ausfuehren.`)
	}

	let config
	try {
		config = leseStraussConfig(readFileSync(pfad('composer.json'), 'utf8'))
	} catch (e) {
		return abbruch(e.message)
	}
	const { strauss, nacharbeit } = config
	if (nacharbeit && !existsSync(pfad(nacharbeit))) return abbruch(`post-build-Skript ${nacharbeit} fehlt`)

	const xdg = env.XDG_CACHE_HOME
	const cacheDir = join(xdg && isAbsolute(xdg) ? xdg : join(homedir(), '.cache'), 'nc-app-tooling')
	// --mount takes comma-separated key=value pairs, so these characters would change the mount.
	for (const p of [appDir, cacheDir]) {
		if (/[,:\n]/.test(p)) return abbruch(`Pfad mit Komma oder Doppelpunkt wird nicht gemountet: ${p}`)
	}

	let phar
	try {
		phar = await holeStrauss({ cacheDir, ...pin, ...(laden ? { laden } : {}) })
	} catch (e) {
		return abbruch(e.message)
	}
	const pharImContainer = `/strauss/${basename(phar)}`
	const benutzer = typeof process.getuid === 'function' ? `${process.getuid()}:${process.getgid()}` : null

	const laeufe = [
		{ netz: true, schritte: ['rm -rf vendor', 'composer install --no-dev --no-interaction --no-progress --no-scripts --no-plugins'] },
		{ netz: false, schritte: [
			`echo "${pin.sha256}  ${pharImContainer}" | sha256sum -c -`,
			`php ${pharImContainer}`,
			...(nacharbeit ? [`php ./${nacharbeit}`] : []),
			'rm -f vendor/composer/autoload_aliases.php',
		] },
	]
	for (const { netz, schritte } of laeufe) {
		log(dim(`  ${IMAGE.split('@')[0]}${netz ? '' : ' (ohne Netz)'}: ${schritte.join(' && ')}`))
		const lauf = docker(dockerArgs({ image: IMAGE, appDir, cacheDir, schritte, netz, benutzer, gitSchreibschutz: existsSync(pfad('.git')) }))
		if (lauf.error) return abbruch(`docker nicht startbar: ${lauf.error.message}`)
		if (lauf.status !== 0) {
			return abbruch(`Bau im Container fehlgeschlagen (Exit ${lauf.status}). vendor/ ist geloescht oder halb gebaut: git checkout -- vendor`, 1)
		}
	}

	const { pakete, fehler } = pruefeBau(pfad('vendor'), readFileSync(pfad('composer.lock'), 'utf8'), strauss)
	if (fehler.length) {
		log(red(`✗ vendor/ nicht sauber (${fehler.length} Befund(e)):`))
		fehler.slice(0, 20).forEach((f) => log(dim(`    • ${f}`)))
		if (fehler.length > 20) log(dim(`    … und ${fehler.length - 20} weitere`))
		return 1
	}
	log(green(`✓ vendor/prefixed gebaut und geprueft (${pakete.length} Pakete, Prefix ${strauss.namespace_prefix})`))
	return 0
}

if (process.argv[1] && realpathSync(process.argv[1]) === realpathSync(fileURLToPath(import.meta.url))) {
	process.exitCode = await main()
}
