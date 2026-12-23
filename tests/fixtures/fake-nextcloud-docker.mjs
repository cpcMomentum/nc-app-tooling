#!/usr/bin/env node
// Stands in for docker (and, linked as `curl`, for the GitHub download) in nc-install-check; state lives in FAKE_STATE.
import { copyFileSync, existsSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { basename, join } from 'node:path'
import { gunzipSync, gzipSync } from 'node:zlib'

const args = process.argv.slice(2)
const zustand = (name) => join(process.env.FAKE_STATE, name)
const lies = (name) => (existsSync(zustand(name)) ? readFileSync(zustand(name), 'utf8') : '')
const ende = (text = '', code = 0) => { process.stdout.write(text); process.exit(code) }

if (basename(process.argv[1]) === 'curl') {
	const version = args.at(-1).match(/\/v([^/]+)\//)[1]
	writeFileSync(args[args.indexOf('-o') + 1], gzipSync(version))
	ende()
}
const zeile = args.join(' ')
if (args[0] === 'cp') {
	if (!existsSync(args[1])) { console.error(`lstat ${args[1]}: no such file or directory`); process.exit(1) }
	copyFileSync(args[1], zustand('tarball'))
	ende()
}
// Ein neuer Container beginnt leer.
if (args[0] === 'run') { ['tarball', 'dateien', 'installiert', 'geloescht'].forEach((n) => rmSync(zustand(n), { force: true })); ende() }
if (args[0] === 'inspect') ende('true\n')
if (args[0] === 'exec') {
	if (zeile.includes('grep -q entrypoint')) ende('', 1)
	if (zeile.includes('ic-helfer.php einspielen')) {
		const version = existsSync(zustand('tarball')) ? gunzipSync(readFileSync(zustand('tarball'))).toString() : ''
		writeFileSync(zustand('dateien'), version)
		ende(JSON.stringify({ entpacktOk: true, id: 'testapp', top: ['testapp'], imTar: 1, entpackt: 1, kopiert: 1, gefiltert: [], version }))
	}
	if (/app:enable|occ upgrade/.test(zeile)) { writeFileSync(zustand('installiert'), lies('dateien')); ende() }
	if (zeile.includes('installed_version')) ende(lies('installiert'))
	if (zeile.includes('occ status')) ende('{"needsDbUpgrade":false}')
	if (zeile.includes('ic-helfer.php gegenprobe')) { writeFileSync(zustand('geloescht'), '1'); ende('lib/A.php') }
	if (zeile.includes('integrity:check-app')) ende('', lies('geloescht') ? 1 : 0)
	if (zeile.includes('%{http_code}')) ende('200 ')
}
ende()
