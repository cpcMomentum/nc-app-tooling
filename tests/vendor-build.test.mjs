// nc-vendor-build with docker and the Strauss download replaced, so the whole flow runs in the test.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { mkdtempSync, rmSync } from 'node:fs'
import { join } from 'node:path'
import { tmpdir } from 'node:os'

import { main } from '../bin/vendor-build.mjs'
import { schreibe } from './helfer.mjs'

const angelegt = []
process.on('exit', () => angelegt.forEach((p) => rmSync(p, { recursive: true, force: true })))
function ordner() {
	const p = mkdtempSync(join(tmpdir(), 'nc-vendor-build-test-'))
	angelegt.push(p)
	return p
}

const STRAUSS = { target_directory: 'vendor/prefixed', namespace_prefix: 'OCA\\Demo\\Vendor\\', classmap_prefix: 'OCA_Demo_Vendor_', constant_prefix: 'DEMO_VENDOR_' }
const LOCK = JSON.stringify({ packages: [{ name: 'acme/pdf', version: '1.0.0' }], 'packages-dev': [] })
const PHAR = Buffer.from('phar')
const PIN = { version: '9.9.9', sha256: createHash('sha256').update(PHAR).digest('hex') }

function app(extra = {}) {
	const a = ordner()
	schreibe(a, 'appinfo/info.xml', '<info><id>testapp</id></info>\n')
	schreibe(a, 'composer.json', JSON.stringify({ extra: { strauss: STRAUSS, ...extra } }))
	schreibe(a, 'composer.lock', LOCK)
	return a
}

function gescopterBau(appDir, namensraum = 'OCA\\Demo\\Vendor\\Acme') {
	schreibe(appDir, 'vendor/autoload.php', '<?php\n')
	schreibe(appDir, 'vendor/composer/installed.json', '{"packages":[]}')
	schreibe(appDir, 'vendor/prefixed/autoload.php', '<?php\n')
	schreibe(appDir, 'vendor/prefixed/composer/installed.json', JSON.stringify({ packages: [{ name: 'acme/pdf', version: '1.0.0' }] }))
	schreibe(appDir, 'vendor/prefixed/acme/pdf/src/Pdf.php', `<?php\nnamespace ${namensraum};\n`)
}

async function lauf(appDir, docker, { laden = async () => PHAR } = {}) {
	const ausgabe = []
	const sammeln = (t) => ausgabe.push(String(t))
	const code = await main({ appDir, env: { XDG_CACHE_HOME: ordner() }, laden, pin: PIN, docker, log: sammeln, logFehler: sammeln })
	return { code, text: ausgabe.join('\n') }
}

test('sauberer Bau: zwei Container, der zweite ohne Netz, danach geprueft', async () => {
	const a = app({ 'nc-vendor-build': { 'post-build': 'bin/fix.php' } })
	schreibe(a, 'bin/fix.php', '<?php\n')
	const aufrufe = []
	const { code, text } = await lauf(a, (args) => {
		aufrufe.push(args)
		if (aufrufe.length === 2) gescopterBau(a)
		return { status: 0 }
	})
	assert.equal(code, 0, text)
	assert.match(text, /vendor\/prefixed gebaut und geprueft \(1 Pakete/)
	assert.equal(aufrufe.length, 2)
	assert.ok(!aufrufe[0].includes('--network'))
	assert.ok(aufrufe[0].at(-1).includes('--no-scripts --no-plugins'))
	assert.deepEqual(aufrufe[1].slice(aufrufe[1].indexOf('--network'), aufrufe[1].indexOf('--network') + 2), ['--network', 'none'])
	assert.ok(aufrufe[1].at(-1).startsWith(`echo "${PIN.sha256}  /strauss/strauss-9.9.9.phar" | sha256sum -c -`))
	assert.ok(aufrufe[1].at(-1).includes('php ./bin/fix.php'))
})

test('ungescopter Namensraum nach dem Bau: Exit 1 mit Befund', async () => {
	const a = app()
	const { code, text } = await lauf(a, (args) => {
		if (args.at(-1).includes('strauss')) gescopterBau(a, 'Com\\Acme')
		return { status: 0 }
	})
	assert.equal(code, 1, text)
	assert.match(text, /Namensraum Com\\Acme ohne Prefix/)
})

test('Container scheitert: Exit 1 und Hinweis zum Wiederherstellen', async () => {
	const { code, text } = await lauf(app(), () => ({ status: 3 }))
	assert.equal(code, 1, text)
	assert.match(text, /Exit 3.*git checkout -- vendor/)
})

test('docker fehlt: Exit 2', async () => {
	const { code, text } = await lauf(app(), () => ({ error: new Error('spawn docker ENOENT') }))
	assert.equal(code, 2, text)
	assert.match(text, /docker nicht startbar/)
})

test('Strauss nicht ladbar: Abbruch, bevor ein Container startet', async () => {
	let gestartet = 0
	const { code, text } = await lauf(app(), () => { gestartet++; return { status: 0 } }, { laden: async () => Buffer.from('falsch') })
	assert.equal(code, 2, text)
	assert.match(text, /Pruefsumme/)
	assert.equal(gestartet, 0)
})

test('App-Pfad mit Doppelpunkt wird nicht gemountet', async () => {
	const basis = ordner()
	const a = join(basis, 'a:b')
	schreibe(a, 'appinfo/info.xml', '<info/>\n')
	schreibe(a, 'composer.json', JSON.stringify({ extra: { strauss: STRAUSS } }))
	schreibe(a, 'composer.lock', LOCK)
	const { code, text } = await lauf(a, () => ({ status: 0 }))
	assert.equal(code, 2, text)
	assert.match(text, /Doppelpunkt/)
})
