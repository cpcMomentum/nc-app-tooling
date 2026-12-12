#!/usr/bin/env node
// Stands in for `docker run … composer install`: logs the call and writes vendor/ from the mounted composer.lock.
import { appendFileSync, mkdirSync, readFileSync, symlinkSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const args = process.argv.slice(2)
function appVon(argv) {
	const mount = argv.find((a) => a.startsWith('type=bind,') && a.endsWith(',dst=/app'))
	return mount.slice('type=bind,src='.length, -',dst=/app'.length)
}
if (process.env.FAKE_DOCKER_LOG) appendFileSync(process.env.FAKE_DOCKER_LOG, JSON.stringify(args) + '\n')

const befehl = args.at(-1)
if (befehl.includes('composer audit') && process.env.FAKE_AUDIT_JSON_LOG) {
	const name = (befehl.match(/COMPOSER=(\S+)/) ?? [])[1] ?? 'composer.json'
	appendFileSync(process.env.FAKE_AUDIT_JSON_LOG, readFileSync(join(appVon(args), name), 'utf8') + '\n')
}
if (befehl.includes('composer audit') && process.env.FAKE_AUDIT_NETZ) {
	console.error('curl error 6: Could not resolve host: packagist.org')
	process.exit(100)
}
if (befehl.includes('composer audit') && process.env.FAKE_AUDIT_FAIL) {
	console.log('Found 1 security vulnerability advisory affecting 1 package: acme/mail')
	process.exit(1)
}
if (!befehl.includes('composer install')) process.exit(0)
if (process.env.FAKE_DOCKER_FAIL) process.exit(3)

const app = appVon(args)
const lock = JSON.parse(readFileSync(join(app, 'composer.lock'), 'utf8'))
const pakete = [...(lock.packages ?? []), ...(process.env.FAKE_DOCKER_DEV ? lock['packages-dev'] ?? [] : [])]
mkdirSync(join(app, 'vendor/composer'), { recursive: true })
writeFileSync(join(app, 'vendor/autoload.php'), '<?php\n')
writeFileSync(join(app, 'vendor/composer/installed.json'), JSON.stringify({ packages: pakete.map(({ name, version }) => ({ name, version })) }))
if (process.env.FAKE_DOCKER_SYMLINK) symlinkSync('/etc/passwd', join(app, 'vendor/composer/link'))
mkdirSync(join(app, 'vendor/bin'), { recursive: true })
symlinkSync('../acme/mail/bin/tool', join(app, 'vendor/bin/tool'))
for (const { name } of pakete) {
	mkdirSync(join(app, 'vendor', name, 'src'), { recursive: true })
	writeFileSync(join(app, 'vendor', name, 'src/A.php'), '<?php\n')
}
