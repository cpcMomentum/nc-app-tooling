// nc-release-check Check 17 checks the shipped vendor/ against HEAD's composer.lock (outside git: the working tree's).
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { mkdtempSync, rmSync } from 'node:fs'
import { join } from 'node:path'
import { tmpdir } from 'node:os'

import { git, lauf, schreibe } from './helfer.mjs'

const angelegt = []
process.on('exit', () => angelegt.forEach((p) => rmSync(p, { recursive: true, force: true })))

const LOCK = JSON.stringify({
	packages: [{ name: 'acme/pdf', version: '7.0.31' }],
	'packages-dev': [{ name: 'phpunit/phpunit', version: '10.5.0' }],
})

function tarballMitVendor(pakete, { streu = false } = {}) {
	const app = mkdtempSync(join(tmpdir(), 'nc-release-check-test-'))
	angelegt.push(app)
	schreibe(app, 'appinfo/info.xml', '<?xml version="1.0"?>\n<info><id>testapp</id><version>1.0.0</version></info>\n')
	schreibe(app, 'composer.json', JSON.stringify({ require: { php: '^8.2', 'acme/pdf': '7.0.31' } }))
	schreibe(app, 'composer.lock', LOCK)

	const baum = join(app, 'baum')
	schreibe(baum, 'testapp/appinfo/info.xml', '<?xml version="1.0"?>\n<info><id>testapp</id><version>1.0.0</version></info>\n')
	schreibe(baum, 'testapp/vendor/autoload.php', '<?php\n')
	schreibe(baum, 'testapp/vendor/composer/installed.json', '{"packages":[]}')
	schreibe(baum, 'testapp/vendor/prefixed/autoload.php', '<?php\n')
	schreibe(baum, 'testapp/vendor/prefixed/composer/installed.json',
		JSON.stringify({ packages: pakete.map(([name, version]) => ({ name, version })) }))
	for (const [name] of pakete) schreibe(baum, `testapp/vendor/prefixed/${name}/src/A.php`, '<?php\n')
	if (streu) schreibe(baum, 'testapp/vendor/acme/pdf/tcpdf.php', '<?php\n')

	const tarball = join(app, 'testapp.tar.gz')
	execFileSync('tar', ['czf', tarball, '-C', baum, 'testapp'], { env: { ...process.env, COPYFILE_DISABLE: '1' } })
	return { app, tarball }
}

test('Check 17: gescopte Runtime in Lock-Version besteht', () => {
	const { app, tarball } = tarballMitVendor([['acme/pdf', '7.0.31']])
	const { ausgabe } = lauf('release-check.mjs', app, [tarball])
	assert.match(ausgabe, /✓.*Check 17.*vendor nur Runtime \(gescopt, 1 Paket/)
})

test('Check 17: ungescopter Rest im Tarball faellt durch', () => {
	const { app, tarball } = tarballMitVendor([['acme/pdf', '7.0.31']], { streu: true })
	const { code, ausgabe } = lauf('release-check.mjs', app, [tarball])
	assert.equal(code, 1)
	assert.match(ausgabe, /✗.*Check 17/)
	assert.match(ausgabe, /vendor\/acme liegt ungescopt/)
})

test('Check 17: abweichende Version im Tarball faellt durch', () => {
	const { app, tarball } = tarballMitVendor([['acme/pdf', '6.11.4']])
	const { code, ausgabe } = lauf('release-check.mjs', app, [tarball])
	assert.equal(code, 1)
	assert.match(ausgabe, /acme\/pdf: Lock 7\.0\.31, vendor 6\.11\.4/)
})

test('ohne Tarball-Argument: Exit 2 mit Aufrufhilfe', () => {
	const { app } = tarballMitVendor([['acme/pdf', '7.0.31']])
	const { code, ausgabe } = lauf('release-check.mjs', app, [])
	assert.equal(code, 2)
	assert.match(ausgabe, /Aufruf: nc-release-check/)
})

test('ausserhalb der App-Wurzel: Exit 2', () => {
	const { app, tarball } = tarballMitVendor([['acme/pdf', '7.0.31']])
	const { code, ausgabe } = lauf('release-check.mjs', join(app, 'baum'), [tarball])
	assert.equal(code, 2)
	assert.match(ausgabe, /appinfo\/info\.xml nicht gefunden/)
})

test('info.xml ohne id: Exit 2', () => {
	const { app, tarball } = tarballMitVendor([['acme/pdf', '7.0.31']])
	schreibe(app, 'appinfo/info.xml', '<info></info>\n')
	const { code, ausgabe } = lauf('release-check.mjs', app, [tarball])
	assert.equal(code, 2)
	assert.match(ausgabe, /kein <id>-Element/)
})

test('signierter Tarball: Signatur gegen Inhalt und gestrippte Dateien', () => {
	const { app } = tarballMitVendor([['acme/pdf', '7.0.31']])
	const baum = join(app, 'baum')
	schreibe(baum, 'testapp/appinfo/signature.json', JSON.stringify({ hashes: { 'appinfo/info.xml': 'x', 'lib/fehlt.php': 'y', 'lib/.htaccess': 'z' } }))
	const tarball = join(app, 'signiert.tar.gz')
	execFileSync('tar', ['czf', tarball, '-C', baum, 'testapp'], { env: { ...process.env, COPYFILE_DISABLE: '1' } })
	const { code, ausgabe } = lauf('release-check.mjs', app, [tarball])
	assert.equal(code, 1)
	assert.match(ausgabe, /Check 10/)
	assert.match(ausgabe, /lib\/fehlt\.php/)
	assert.match(ausgabe, /Check 13/)
})

test('Check 17: in einem Git-Repo zaehlt der Lock aus HEAD, nicht der Arbeitsbaum', () => {
	const { app, tarball } = tarballMitVendor([['acme/pdf', '7.0.31']])
	git(app, 'init', '-q')
	git(app, 'add', 'composer.json', 'composer.lock', 'appinfo')
	git(app, '-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '--no-verify', '-m', 'lock')
	schreibe(app, 'composer.lock', JSON.stringify({ packages: [{ name: 'acme/pdf', version: '9.9.9' }], 'packages-dev': [] }))
	const { ausgabe } = lauf('release-check.mjs', app, [tarball])
	assert.match(ausgabe, /✓.*Check 17/)
})
