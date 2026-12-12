// nc-vendor-check: CI gate that the committed vendor/ matches composer.lock.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { mkdtempSync, rmSync } from 'node:fs'
import { join } from 'node:path'
import { tmpdir } from 'node:os'

import { main } from '../bin/vendor-check.mjs'
import { schreibe } from './helfer.mjs'

const angelegt = []
process.on('exit', () => angelegt.forEach((p) => rmSync(p, { recursive: true, force: true })))

const STRAUSS = { target_directory: 'vendor/prefixed', namespace_prefix: 'OCA\\Demo\\Vendor\\', classmap_prefix: 'OCA_Demo_Vendor_', constant_prefix: 'DEMO_VENDOR_' }
const LOCK = JSON.stringify({ packages: [{ name: 'acme/pdf', version: '1.0.0' }], 'packages-dev': [{ name: 'phpunit/phpunit', version: '10.5.0' }] })

function app({ composer = { require: { php: '^8.2', 'acme/pdf': '1.0.0' } }, lock = LOCK } = {}) {
	const a = mkdtempSync(join(tmpdir(), 'nc-vendor-check-test-'))
	angelegt.push(a)
	schreibe(a, 'composer.json', JSON.stringify(composer))
	if (lock !== null) schreibe(a, 'composer.lock', lock)
	return a
}

function ungescopt(a, version = '1.0.0') {
	schreibe(a, 'vendor/autoload.php', '<?php\n')
	schreibe(a, 'vendor/composer/installed.json', JSON.stringify({ packages: [{ name: 'acme/pdf', version }] }))
	schreibe(a, 'vendor/acme/pdf/src/Pdf.php', '<?php\n')
}

function gescopt(a, namensraum = 'OCA\\Demo\\Vendor\\Acme') {
	schreibe(a, 'vendor/autoload.php', '<?php\n')
	schreibe(a, 'vendor/composer/installed.json', '{"packages":[]}')
	schreibe(a, 'vendor/prefixed/autoload.php', '<?php\n')
	schreibe(a, 'vendor/prefixed/composer/installed.json', JSON.stringify({ packages: [{ name: 'acme/pdf', version: '1.0.0' }] }))
	schreibe(a, 'vendor/prefixed/acme/pdf/src/Pdf.php', `<?php\nnamespace ${namensraum};\n`)
}

function pruefe(appDir) {
	const zeilen = []
	const code = main({ appDir, log: (z) => zeilen.push(z), logFehler: (z) => zeilen.push(z) })
	return { code, ausgabe: zeilen.join('\n') }
}

test('ohne composer-Runtime: nichts zu pruefen', () => {
	const { code, ausgabe } = pruefe(app({ composer: { require: { php: '^8.2' } } }))
	assert.equal(code, 0, ausgabe)
	assert.match(ausgabe, /keine composer-Runtime/)
})

test('vendor/ passt zum Lock: gruen', () => {
	const a = app()
	ungescopt(a)
	const { code, ausgabe } = pruefe(a)
	assert.equal(code, 0, ausgabe)
	assert.match(ausgabe, /1 Paket/)
})

test('veraltete Version im vendor/: rot mit Paket und Versionen', () => {
	const a = app()
	ungescopt(a, '0.9.0')
	const { code, ausgabe } = pruefe(a)
	assert.equal(code, 1)
	assert.match(ausgabe, /acme\/pdf: Lock 1\.0\.0, vendor 0\.9\.0/)
})

test('Dev-Paket im vendor/: rot', () => {
	const a = app()
	ungescopt(a)
	schreibe(a, 'vendor/phpunit/phpunit/src/A.php', '<?php\n')
	const { code, ausgabe } = pruefe(a)
	assert.equal(code, 1)
	assert.match(ausgabe, /phpunit\/phpunit/)
})

test('gescopt mit Strauss-Konfiguration: Prefixe werden mitgeprueft', () => {
	const a = app({ composer: { require: { php: '^8.2', 'acme/pdf': '1.0.0' }, extra: { strauss: STRAUSS } } })
	gescopt(a, 'Acme')
	const { code, ausgabe } = pruefe(a)
	assert.equal(code, 1)
	assert.match(ausgabe, /Prefix|prefix|Namensraum|namespace/i)
})

test('gescopt und sauber: gruen', () => {
	const a = app({ composer: { require: { php: '^8.2', 'acme/pdf': '1.0.0' }, extra: { strauss: STRAUSS } } })
	gescopt(a)
	const { code, ausgabe } = pruefe(a)
	assert.equal(code, 0, ausgabe)
})

test('Runtime ohne vendor/: gruen mit Hinweis, nc-pack baut es beim Release', () => {
	const { code, ausgabe } = pruefe(app())
	assert.equal(code, 0, ausgabe)
	assert.match(ausgabe, /nc-pack baut es beim Release/)
})

test('vendor/ ohne composer.lock: rot', () => {
	const a = app({ lock: null })
	ungescopt(a)
	const { code, ausgabe } = pruefe(a)
	assert.equal(code, 1)
	assert.match(ausgabe, /composer\.lock/)
})
