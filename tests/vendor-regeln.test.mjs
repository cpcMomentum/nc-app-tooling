// Replaces the Python vendor check of release skill step 4.6, which rejected scoped vendor/prefixed.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync } from 'node:fs'
import { join } from 'node:path'
import { tmpdir } from 'node:os'

import { dockerArgs, holeStrauss, leseStraussConfig, pruefeBau, pruefePrefixe, pruefeVendor } from '../bin/vendor-regeln.mjs'
import { lauf, schreibe } from './helfer.mjs'

const angelegt = []
process.on('exit', () => angelegt.forEach((p) => rmSync(p, { recursive: true, force: true })))
function ordner() {
	const p = mkdtempSync(join(tmpdir(), 'nc-vendor-test-'))
	angelegt.push(p)
	return p
}

const LOCK = JSON.stringify({
	packages: [{ name: 'acme/pdf', version: '7.0.31' }, { name: 'acme/font', version: '2.1.0' }],
	'packages-dev': [{ name: 'phpunit/phpunit', version: '10.5.0' }],
})

function installiert(wurzel, basis, pakete) {
	schreibe(wurzel, `${basis}/composer/installed.json`, JSON.stringify({
		packages: pakete.map(([name, version]) => ({ name, version })),
	}))
	for (const [name] of pakete) schreibe(wurzel, `${basis}/${name}/src/A.php`, '<?php\n')
}

function ungescopt(pakete = [['acme/pdf', '7.0.31'], ['acme/font', '2.1.0']]) {
	const app = ordner()
	schreibe(app, 'vendor/autoload.php', '<?php\n')
	installiert(app, 'vendor', pakete)
	return join(app, 'vendor')
}

function gescopt(pakete = [['acme/pdf', '7.0.31'], ['acme/font', '2.1.0']]) {
	const app = ordner()
	schreibe(app, 'vendor/autoload.php', '<?php\n')
	schreibe(app, 'vendor/composer/installed.json', '{"packages":[]}')
	schreibe(app, 'vendor/prefixed/autoload.php', '<?php\n')
	installiert(app, 'vendor/prefixed', pakete)
	return join(app, 'vendor')
}

test('ungescopt: nur Runtime-Pakete in Lock-Version besteht', () => {
	const r = pruefeVendor(ungescopt(), LOCK)
	assert.deepEqual(r.fehler, [])
	assert.equal(r.scoped, false)
	assert.equal(r.pakete.length, 2)
})

test('ungescopt: Dev-Paket im vendor/ faellt durch', () => {
	const vendor = ungescopt([['acme/pdf', '7.0.31'], ['acme/font', '2.1.0'], ['phpunit/phpunit', '10.5.0']])
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('phpunit/phpunit')), r.fehler.join('\n'))
})

test('ungescopt: Paket ausserhalb des Locks faellt durch', () => {
	const vendor = ungescopt([['acme/pdf', '7.0.31'], ['acme/font', '2.1.0'], ['fremd/paket', '1.0.0']])
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('fremd/paket')), r.fehler.join('\n'))
})

test('ungescopt: abweichende Version faellt durch', () => {
	const r = pruefeVendor(ungescopt([['acme/pdf', '6.11.4'], ['acme/font', '2.1.0']]), LOCK)
	assert.ok(r.fehler.some((f) => f.includes('acme/pdf') && f.includes('6.11.4')), r.fehler.join('\n'))
})

test('ungescopt: fehlendes Runtime-Paket faellt durch', () => {
	const r = pruefeVendor(ungescopt([['acme/pdf', '7.0.31']]), LOCK)
	assert.ok(r.fehler.some((f) => f.includes('acme/font') && f.includes('FEHLT')), r.fehler.join('\n'))
})

test('ohne installed.json ist vendor/ nicht pruefbar', () => {
	const vendor = ungescopt()
	rmSync(join(vendor, 'composer/installed.json'))
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('installed.json')), r.fehler.join('\n'))
})

test('gescopt: sauberer Stand besteht (der Fall, an dem der Skill scheiterte)', () => {
	const r = pruefeVendor(gescopt(), LOCK)
	assert.deepEqual(r.fehler, [])
	assert.equal(r.scoped, true)
	assert.equal(r.pakete.length, 2)
})

test('gescopt: ungescopter Rest neben vendor/prefixed faellt durch', () => {
	const vendor = gescopt()
	schreibe(vendor, 'acme/pdf/tcpdf.php', '<?php\n')
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('vendor/acme')), r.fehler.join('\n'))
})

test('gescopt: Dev-Paket unter vendor/prefixed faellt durch', () => {
	const vendor = gescopt([['acme/pdf', '7.0.31'], ['acme/font', '2.1.0'], ['phpunit/phpunit', '10.5.0']])
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('phpunit/phpunit')), r.fehler.join('\n'))
})

test('ohne Lock faellt durch statt nur zu warnen', () => {
	const r = pruefeVendor(ungescopt(), null)
	assert.ok(r.fehler.some((f) => f.includes('composer.lock fehlt')), r.fehler.join('\n'))
})

test('Composer-1-Form von installed.json (nacktes Array) wird gelesen', () => {
	const vendor = ungescopt()
	schreibe(vendor, 'composer/installed.json', JSON.stringify([{ name: 'acme/pdf', version: '7.0.31' }, { name: 'acme/font', version: '2.1.0' }]))
	assert.deepEqual(pruefeVendor(vendor, LOCK).fehler, [])
	schreibe(vendor, 'composer/installed.json', JSON.stringify([{ name: 'acme/pdf', version: '6.11.4' }, { name: 'acme/font', version: '2.1.0' }]))
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('Lock 7.0.31, vendor 6.11.4')), r.fehler.join('\n'))
})

test('kaputtes JSON wird ein Befund, kein Absturz', () => {
	assert.ok(pruefeVendor(ungescopt(), '{kaputt').fehler.some((f) => f.includes('composer.lock ist kein gueltiges JSON')))
	const vendor = ungescopt()
	schreibe(vendor, 'composer/installed.json', '{kaputt')
	assert.ok(pruefeVendor(vendor, LOCK).fehler.some((f) => f.includes('installed.json ist kein gueltiges JSON')))
})

test('JSON null statt Objekt wird ein Befund', () => {
	assert.ok(pruefeVendor(ungescopt(), 'null').fehler.some((f) => f.includes('composer.lock ist kein JSON-Objekt')))
})

test('Docker-Aufruf: gehaertet, Cache und .git nur lesend, Netz nur auf Wunsch', () => {
	const basis = { image: 'img@sha256:x', appDir: '/a', cacheDir: '/c', schritte: ['eins', 'zwei'], benutzer: '501:20', gitSchreibschutz: true }
	const ohneNetz = dockerArgs({ ...basis, netz: false })
	for (const teil of ['--cap-drop=ALL', 'no-new-privileges', 'type=bind,src=/a,dst=/app',
		'type=bind,src=/a/.git,dst=/app/.git,readonly', 'type=bind,src=/c,dst=/strauss,readonly', 'eins && zwei']) {
		assert.ok(ohneNetz.includes(teil), teil)
	}
	assert.deepEqual(ohneNetz.slice(ohneNetz.indexOf('--network'), ohneNetz.indexOf('--network') + 2), ['--network', 'none'])
	assert.deepEqual(ohneNetz.slice(2, 4), ['--user', '501:20'])
	const mitNetz = dockerArgs({ ...basis, netz: true, gitSchreibschutz: false, benutzer: null })
	assert.ok(!mitNetz.includes('--network'))
	assert.ok(!mitNetz.includes('--user'))
	assert.ok(!mitNetz.some((a) => a.includes('/app/.git')))
})

test('Pakete im Namensraum composer/ werden gegen den Lock geprueft', () => {
	const vendor = ungescopt()
	schreibe(vendor, 'composer/xdebug-handler/src/A.php', '<?php\n')
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('composer/xdebug-handler')), r.fehler.join('\n'))
})

test('gescopt: symbolische Links und falsche Typen oben im vendor/ fallen durch', () => {
	const vendor = gescopt()
	rmSync(join(vendor, 'composer'), { recursive: true })
	symlinkSync(tmpdir(), join(vendor, 'composer'))
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('vendor/composer ist ein symbolischer Link')), r.fehler.join('\n'))

	const v2 = gescopt()
	rmSync(join(v2, 'autoload.php'))
	mkdirSync(join(v2, 'autoload.php'))
	assert.ok(pruefeVendor(v2, LOCK).fehler.some((f) => f.includes('vendor/autoload.php hat den falschen Typ')))
})

test('lose Datei und Link auf Paketebene fallen durch', () => {
	const vendor = ungescopt()
	schreibe(vendor, 'acme/evil.php', '<?php\n')
	symlinkSync(tmpdir(), join(vendor, 'acme/link'))
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('vendor/acme/evil.php')), r.fehler.join('\n'))
	assert.ok(r.fehler.some((f) => f.includes('vendor/acme/link ist ein symbolischer Link')), r.fehler.join('\n'))
})

test('lose Datei oben im vendor/ faellt durch', () => {
	const vendor = ungescopt()
	schreibe(vendor, 'shell.php', '<?php\n')
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('vendor/shell.php')), r.fehler.join('\n'))
})

test('lose Datei oben in vendor/prefixed faellt durch', () => {
	const vendor = gescopt()
	schreibe(vendor, 'prefixed/shell.php', '<?php\n')
	const r = pruefeVendor(vendor, LOCK)
	assert.ok(r.fehler.some((f) => f.includes('vendor/prefixed/shell.php')), r.fehler.join('\n'))
})

const PREFIXE = { namespace_prefix: 'OCA\\Demo\\Vendor\\', classmap_prefix: 'OCA_Demo_Vendor_' }

test('Prefixe: gescopte Namensraeume und Klassen bestehen', () => {
	const p = ordner()
	schreibe(p, 'acme/pdf/src/Pdf.php', '<?php\nnamespace OCA\\Demo\\Vendor\\Acme\\Pdf;\n\nfinal class Pdf {}\n')
	schreibe(p, 'acme/pdf/tcpdf.php', '<?php\n/**\n * class TCPDF\n */\nclass OCA_Demo_Vendor_TCPDF {\n\tfunction f() { return new class {}; }\n}\n')
	schreibe(p, 'composer/ClassLoader.php', '<?php\nnamespace Composer\\Autoload;\nclass ClassLoader {}\n')
	schreibe(p, 'autoload.php', '<?php\nreturn 1;\n')
	assert.deepEqual(pruefePrefixe(p, PREFIXE), [])
})

test('Prefixe: ungescopter Namensraum faellt durch', () => {
	const p = ordner()
	schreibe(p, 'acme/pdf/src/Pdf.php', '<?php\nnamespace Com\\Acme\\Pdf;\nclass Pdf {}\n')
	const f = pruefePrefixe(p, PREFIXE)
	assert.ok(f.some((t) => t.includes('Com\\Acme\\Pdf')), f.join('\n'))
})

test('Prefixe: globale Klasse ohne Prefix faellt durch', () => {
	const p = ordner()
	schreibe(p, 'acme/pdf/tcpdf.php', '<?php\nabstract class TCPDF {}\n')
	const f = pruefePrefixe(p, PREFIXE)
	assert.ok(f.some((t) => t.includes('TCPDF')), f.join('\n'))
})

const STRAUSS = {
	target_directory: 'vendor/prefixed',
	namespace_prefix: 'OCA\\Demo\\Vendor\\',
	classmap_prefix: 'OCA_Demo_Vendor_',
	constant_prefix: 'DEMO_VENDOR_',
}

test('Prefixe: Kommentar ohne Stern loest keinen Fehlalarm aus', () => {
	const p = ordner()
	schreibe(p, 'acme/pdf/hilfe.php', '<?php\n/*\n class names must not clash\n*/\n// class Foo\n# interface Bar\nclass OCA_Demo_Vendor_Hilfe {}\n')
	assert.deepEqual(pruefePrefixe(p, PREFIXE), [])
})

test('Prefixe: Schluesselwoerter in anderer Schreibweise werden erkannt', () => {
	const p = ordner()
	schreibe(p, 'a/b/Klein.php', '<?php\nClass TCPDF {}\n')
	schreibe(p, 'a/b/Gross.php', '<?php\nNamespace Com\\Acme;\n')
	const f = pruefePrefixe(p, PREFIXE)
	assert.ok(f.some((t) => t.includes('TCPDF')), f.join('\n'))
	assert.ok(f.some((t) => t.includes('Com\\Acme')), f.join('\n'))
})

test('Prefixe: Prefix ohne Backslash am Ende laesst VendorX nicht durch', () => {
	const p = ordner()
	schreibe(p, 'a/b/X.php', '<?php\nnamespace OCA\\Demo\\VendorX\\Pdf;\n')
	const f = pruefePrefixe(p, { ...PREFIXE, namespace_prefix: 'OCA\\Demo\\Vendor' })
	assert.ok(f.some((t) => t.includes('VendorX')), f.join('\n'))
})

test('Prefixe: Pakete unter composer/ werden geprueft, Composers eigene Dateien nicht', () => {
	const p = ordner()
	schreibe(p, 'composer/ClassLoader.php', '<?php\nnamespace Composer\\Autoload;\n')
	schreibe(p, 'composer/semver/src/Semver.php', '<?php\nnamespace Composer\\Semver;\n')
	const f = pruefePrefixe(p, PREFIXE)
	assert.equal(f.length, 1, f.join('\n'))
	assert.match(f[0], /composer\/semver/)
})

test('Bau-Pruefung: ohne vendor/prefixed ein Befund, mit sauberem Stand keiner', () => {
	assert.ok(pruefeBau(ungescopt(), LOCK, PREFIXE).fehler.some((f) => f.includes('vendor/prefixed fehlt')))
	const vendor = gescopt()
	schreibe(vendor, 'prefixed/acme/pdf/src/Pdf.php', '<?php\nnamespace Com\\Acme\\Pdf;\n')
	assert.ok(pruefeBau(vendor, LOCK, PREFIXE).fehler.some((f) => f.includes('Com\\Acme\\Pdf')))
	assert.deepEqual(pruefeBau(gescopt(), LOCK, PREFIXE).fehler, [])
})

test('Strauss-Config: vollstaendig und mit Nacharbeit', () => {
	const c = leseStraussConfig(JSON.stringify({ extra: { strauss: STRAUSS, 'nc-vendor-build': { 'post-build': 'bin/fixups.php' } } }))
	assert.equal(c.nacharbeit, 'bin/fixups.php')
	assert.equal(c.strauss.namespace_prefix, 'OCA\\Demo\\Vendor\\')
})

test('Strauss-Config: anderes Zielverzeichnis wird abgelehnt', () => {
	assert.throws(() => leseStraussConfig(JSON.stringify({ extra: { strauss: { ...STRAUSS, target_directory: 'lib/Vendor' } } })), /vendor\/prefixed/)
})

test('Strauss-Config: fehlendes Prefix wird abgelehnt', () => {
	const { classmap_prefix, ...ohne } = STRAUSS
	assert.throws(() => leseStraussConfig(JSON.stringify({ extra: { strauss: ohne } })), /classmap_prefix/)
})

test('Strauss-Config: Nacharbeit ausserhalb der App wird abgelehnt', () => {
	assert.throws(() => leseStraussConfig(JSON.stringify({ extra: { strauss: STRAUSS, 'nc-vendor-build': { 'post-build': '../x.php' } } })), /post-build/)
})

test('Strauss-Config: ohne extra.strauss ein klarer Fehler', () => {
	assert.throws(() => leseStraussConfig('{}'), /extra\.strauss/)
})

test('Strauss-Config: Nacharbeit als Option oder kein String wird abgelehnt', () => {
	for (const wert of ['-r', '--version', 42]) {
		assert.throws(() => leseStraussConfig(JSON.stringify({ extra: { strauss: STRAUSS, 'nc-vendor-build': { 'post-build': wert } } })), /post-build/)
	}
})

test('Strauss-Config: Nacharbeit mit Shell-Zeichen wird abgelehnt', () => {
	assert.throws(() => leseStraussConfig(JSON.stringify({ extra: { strauss: STRAUSS, 'nc-vendor-build': { 'post-build': 'bin/x.php; rm -rf /' } } })), /post-build/)
})

test('nc-vendor-build: ohne Strauss-Konfiguration klarer Abbruch vor Docker', () => {
	const app = ordner()
	schreibe(app, 'appinfo/info.xml', '<info><id>testapp</id></info>\n')
	schreibe(app, 'composer.json', '{}')
	schreibe(app, 'composer.lock', '{"packages":[]}')
	const { code, ausgabe } = lauf('vendor-build.mjs', app)
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /extra\.strauss/)
})

function bauApp(extra = {}) {
	const app = ordner()
	schreibe(app, 'appinfo/info.xml', '<info><id>testapp</id></info>\n')
	schreibe(app, 'composer.json', JSON.stringify({ extra: { strauss: STRAUSS, ...extra } }))
	schreibe(app, 'composer.lock', '{"packages":[]}')
	return app
}

test('nc-vendor-build: ohne composer.lock klarer Abbruch vor Docker', () => {
	const app = bauApp()
	rmSync(join(app, 'composer.lock'))
	const { code, ausgabe } = lauf('vendor-build.mjs', app)
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /composer\.lock nicht gefunden/)
})

test('nc-vendor-build: fehlendes post-build-Skript klarer Abbruch vor Docker', () => {
	const app = bauApp({ 'nc-vendor-build': { 'post-build': 'bin/fehlt.php' } })
	const { code, ausgabe } = lauf('vendor-build.mjs', app)
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /post-build-Skript bin\/fehlt\.php fehlt/)
})

const PHAR = Buffer.from('phar-inhalt')
const SUMME = createHash('sha256').update(PHAR).digest('hex')

test('Strauss holen: laedt, prueft die Summe und legt im Cache ab', async () => {
	const cache = ordner()
	let geladen = 0
	const pfad = await holeStrauss({ cacheDir: cache, version: '9.9.9', sha256: SUMME, laden: async () => { geladen++; return PHAR } })
	assert.equal(geladen, 1)
	assert.deepEqual(readFileSync(pfad), PHAR)

	await holeStrauss({ cacheDir: cache, version: '9.9.9', sha256: SUMME, laden: async () => { geladen++; return PHAR } })
	assert.equal(geladen, 1, 'zweiter Lauf soll den Cache nutzen')
})

test('Strauss holen: falsche Summe bricht ab und hinterlaesst nichts', async () => {
	const cache = ordner()
	await assert.rejects(
		holeStrauss({ cacheDir: cache, version: '9.9.9', sha256: SUMME, laden: async () => Buffer.from('manipuliert') }),
		/Pruefsumme/,
	)
	assert.equal(existsSync(join(cache, 'strauss-9.9.9.phar')), false)
})

test('Strauss holen: manipulierter Cache wird verworfen und neu geladen', async () => {
	const cache = ordner()
	schreibe(cache, 'strauss-9.9.9.phar', 'alt und falsch')
	const pfad = await holeStrauss({ cacheDir: cache, version: '9.9.9', sha256: SUMME, laden: async () => PHAR })
	assert.deepEqual(readFileSync(pfad), PHAR)
})
