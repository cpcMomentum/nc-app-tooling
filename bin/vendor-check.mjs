#!/usr/bin/env node
// nc-vendor-check: fails when the committed vendor/ does not match composer.lock (CI gate for apps that track vendor/).
import { existsSync, readFileSync, realpathSync } from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'

import { brauchtVendor } from './release-regeln.mjs'
import { leseStraussConfig, pruefeBau, pruefeVendor } from './vendor-regeln.mjs'

const red = (s) => `\x1b[31m${s}\x1b[0m`
const green = (s) => `\x1b[32m${s}\x1b[0m`
const dim = (s) => `\x1b[2m${s}\x1b[0m`

export function main({ appDir = process.cwd(), log = console.log, logFehler = console.error } = {}) {
	const pfad = (rel) => join(appDir, rel)
	if (!existsSync(pfad('composer.json'))) {
		log(green('✓ nc-vendor-check: keine composer.json, keine composer-Runtime'))
		return 0
	}
	let composerJson
	let liefert
	try {
		composerJson = readFileSync(pfad('composer.json'), 'utf8')
		liefert = brauchtVendor(composerJson)
	} catch (e) {
		logFehler(red(`nc-vendor-check: composer.json nicht lesbar: ${e.message}`))
		return 1
	}
	if (!liefert) {
		log(green('✓ nc-vendor-check: keine composer-Runtime, kein vendor/ auszuliefern'))
		return 0
	}
	if (!existsSync(pfad('vendor'))) {
		log(green('✓ nc-vendor-check: vendor/ liegt nicht im Repo, nc-pack baut es beim Release aus composer.lock'))
		return 0
	}
	const lock = existsSync(pfad('composer.lock')) ? readFileSync(pfad('composer.lock'), 'utf8') : null
	let ergebnis
	try {
		ergebnis = JSON.parse(composerJson).extra?.strauss
			? pruefeBau(pfad('vendor'), lock, leseStraussConfig(composerJson).strauss)
			: pruefeVendor(pfad('vendor'), lock)
	} catch (e) {
		logFehler(red(`nc-vendor-check: ${e.message}`))
		return 1
	}
	if (ergebnis.fehler.length) {
		logFehler(red(`✗ nc-vendor-check: vendor/ passt nicht zu composer.lock (${ergebnis.fehler.length} Befund(e)):`))
		ergebnis.fehler.slice(0, 30).forEach((f) => logFehler(dim(`    • ${f}`)))
		if (ergebnis.fehler.length > 30) logFehler(dim(`    … und ${ergebnis.fehler.length - 30} weitere`))
		logFehler(dim('    → vendor/ neu bauen (npm run vendor:build bzw. composer install --no-dev) und committen.'))
		return 1
	}
	const n = ergebnis.pakete.length
	log(green(`✓ nc-vendor-check: vendor/ passt zu composer.lock (${n} Paket${n === 1 ? '' : 'e'})`))
	return 0
}

if (process.argv[1] && realpathSync(process.argv[1]) === realpathSync(fileURLToPath(import.meta.url))) {
	process.exitCode = main()
}
