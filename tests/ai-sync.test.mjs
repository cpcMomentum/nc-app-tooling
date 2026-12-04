import { test } from 'node:test'
import assert from 'node:assert/strict'
import { existsSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { tmpdir } from 'node:os'

import { lauf, schreibe } from './helfer.mjs'

const angelegt = []
process.on('exit', () => angelegt.forEach((p) => rmSync(p, { recursive: true, force: true })))

const KERN = join(import.meta.dirname ?? new URL('.', import.meta.url).pathname, '..', 'ai', 'src')
const kernDateien = readdirSync(KERN).filter((f) => f.endsWith('.php')).sort()
// Keine festen Dateinamen: die Tests nehmen die erste und die letzte Kern-Datei, egal wie viele es gerade sind.
const ersteDatei = kernDateien[0]
const letzteDatei = kernDateien[kernDateien.length - 1]

function aiApp(namespace = 'ContractManager') {
	const wurzel = mkdtempSync(join(tmpdir(), 'nc-tooling-ai-'))
	angelegt.push(wurzel)
	const ns = namespace === null ? '' : `\n\t<namespace>${namespace}</namespace>`
	schreibe(wurzel, 'appinfo/info.xml', `<?xml version="1.0"?>\n<info>\n\t<id>testapp</id>${ns}\n</info>\n`)
	return wurzel
}

test('sync kopiert jede Kern-Datei in den Namensraum der App', () => {
	const app = aiApp()

	const r = lauf('ai-sync.mjs', app)

	assert.equal(r.code, 0, r.ausgabe)
	const ziel = join(app, 'lib/Ai/Core')
	assert.deepEqual(readdirSync(ziel).filter((f) => f.endsWith('.php')).sort(), kernDateien)
	for (const datei of kernDateien) {
		const inhalt = readFileSync(join(ziel, datei), 'utf8')
		assert.match(inhalt, /\nnamespace OCA\\ContractManager\\Ai\\Core;\n/, datei)
		assert.doesNotMatch(inhalt, /NcAppTooling/, datei)
	}
	const manifest = JSON.parse(readFileSync(join(ziel, 'ai-kit.json'), 'utf8'))
	assert.equal(manifest.namespace, 'OCA\\ContractManager\\Ai\\Core')
	assert.deepEqual(Object.keys(manifest.files).sort(), kernDateien)
	assert.match(manifest.version, /^\d+\.\d+\.\d+$/)
})

test('--check ist nach dem Sync gruen', () => {
	const app = aiApp()
	lauf('ai-sync.mjs', app)

	const r = lauf('ai-sync.mjs', app, ['--check'])

	assert.equal(r.code, 0, r.ausgabe)
})

test('--check meldet eine Handaenderung mit Dateinamen', () => {
	const app = aiApp()
	lauf('ai-sync.mjs', app)
	const datei = join(app, 'lib/Ai/Core', ersteDatei)
	writeFileSync(datei, readFileSync(datei, 'utf8') + '// Handaenderung\n')

	const r = lauf('ai-sync.mjs', app, ['--check'])

	assert.equal(r.code, 1)
	assert.ok(r.ausgabe.includes(`${ersteDatei} weicht vom Kit ab`), r.ausgabe)
})

test('--check meldet fehlende und ueberzaehlige Dateien', () => {
	const app = aiApp()
	lauf('ai-sync.mjs', app)
	rmSync(join(app, 'lib/Ai/Core', letzteDatei))
	schreibe(app, 'lib/Ai/Core/Eigenbau.php', '<?php\n')

	const r = lauf('ai-sync.mjs', app, ['--check'])

	assert.equal(r.code, 1)
	assert.ok(r.ausgabe.includes(`${letzteDatei} fehlt`), r.ausgabe)
	assert.ok(r.ausgabe.includes('Eigenbau.php gehoert nicht zum Kit'), r.ausgabe)
})

test('--check meldet eine Kopie aus einer anderen Kit-Version', () => {
	const app = aiApp()
	lauf('ai-sync.mjs', app)
	const pfad = join(app, 'lib/Ai/Core/ai-kit.json')
	writeFileSync(pfad, JSON.stringify({ ...JSON.parse(readFileSync(pfad, 'utf8')), version: '0.0.1' }, null, '\t') + '\n')

	const r = lauf('ai-sync.mjs', app, ['--check'])

	assert.equal(r.code, 1)
	assert.match(r.ausgabe, /Kopie 0\.0\.1/)
})

test('--check ohne vorherigen Sync ist rot', () => {
	const r = lauf('ai-sync.mjs', aiApp(), ['--check'])

	assert.equal(r.code, 1)
	assert.match(r.ausgabe, /noch nie gelaufen/)
})

test('erneuter Sync raeumt fremde Dateien weg und repariert Handaenderungen', () => {
	const app = aiApp()
	lauf('ai-sync.mjs', app)
	schreibe(app, 'lib/Ai/Core/Eigenbau.php', '<?php\n')
	writeFileSync(join(app, 'lib/Ai/Core', ersteDatei), 'kaputt')

	assert.equal(lauf('ai-sync.mjs', app).code, 0)

	assert.equal(existsSync(join(app, 'lib/Ai/Core/Eigenbau.php')), false)
	assert.equal(lauf('ai-sync.mjs', app, ['--check']).code, 0)
})

test('ohne <namespace> in info.xml bricht der Sync ab, statt zu raten', () => {
	const app = aiApp(null)

	const r = lauf('ai-sync.mjs', app)

	assert.equal(r.code, 1)
	assert.match(r.ausgabe, /keine gueltige <namespace>/)
	assert.equal(existsSync(join(app, 'lib/Ai/Core')), false)
})

test('der Sync laesst den Rest von lib/Ai unangetastet', () => {
	const app = aiApp()
	schreibe(app, 'lib/Ai/Tools/ListContracts.php', '<?php // App-Werkzeug\n')

	lauf('ai-sync.mjs', app)
	lauf('ai-sync.mjs', app)

	assert.equal(readFileSync(join(app, 'lib/Ai/Tools/ListContracts.php'), 'utf8'), '<?php // App-Werkzeug\n')
})

test('ein auskommentierter <namespace> zaehlt nicht, zwei echte brechen ab', () => {
	const app = aiApp()
	schreibe(app, 'appinfo/info.xml', '<?xml version="1.0"?>\n<info><id>testapp</id><!-- <namespace>Alt</namespace> --><namespace>Echt</namespace></info>\n')
	assert.equal(lauf('ai-sync.mjs', app).code, 0)
	assert.match(readFileSync(join(app, 'lib/Ai/Core', ersteDatei), 'utf8'), /namespace OCA\\Echt\\Ai\\Core;/)

	schreibe(app, 'appinfo/info.xml', '<?xml version="1.0"?>\n<info><namespace>A</namespace><namespace>B</namespace></info>\n')
	const r = lauf('ai-sync.mjs', app)
	assert.equal(r.code, 1)
	assert.match(r.ausgabe, /mehrere <namespace>/)
})

test('macOS-Dateien werden weder gemeldet noch geloescht, fremde Unterordner schon', () => {
	const app = aiApp()
	lauf('ai-sync.mjs', app)
	schreibe(app, 'lib/Ai/Core/.DS_Store', 'x')
	schreibe(app, `lib/Ai/Core/._${ersteDatei}`, 'x')
	assert.equal(lauf('ai-sync.mjs', app, ['--check']).code, 0)

	schreibe(app, 'lib/Ai/Core/Extra/Foo.php', '<?php\n')
	const r = lauf('ai-sync.mjs', app, ['--check'])
	assert.equal(r.code, 1)
	assert.match(r.ausgabe, /Extra\/ ist ein Verzeichnis/)

	assert.equal(lauf('ai-sync.mjs', app).code, 0)
	assert.equal(existsSync(join(app, 'lib/Ai/Core/Extra')), false)
	assert.equal(existsSync(join(app, 'lib/Ai/Core/.DS_Store')), true)
	assert.equal(lauf('ai-sync.mjs', app, ['--check']).code, 0)
})

test('--check schreibt nichts', () => {
	const app = aiApp()
	lauf('ai-sync.mjs', app)
	const datei = join(app, 'lib/Ai/Core', ersteDatei)
	writeFileSync(datei, 'kaputt')

	lauf('ai-sync.mjs', app, ['--check'])

	assert.equal(readFileSync(datei, 'utf8'), 'kaputt')
})

test('lib/Ai/Core als Datei ist ein sauberer Fehler, kein Absturz', () => {
	const app = aiApp()
	schreibe(app, 'lib/Ai/Core', 'datei')

	for (const args of [[], ['--check']]) {
		const r = lauf('ai-sync.mjs', app, args)
		assert.equal(r.code, 1)
		assert.match(r.ausgabe, /ist kein Verzeichnis/)
		assert.doesNotMatch(r.ausgabe, /at .*ai-sync\.mjs/)
	}
})
