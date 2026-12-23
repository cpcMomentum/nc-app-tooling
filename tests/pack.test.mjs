/**
 * nc-pack — Abnahme aus nc-app-tooling#20.
 *
 * nc-pack erzeugt den Release-Baum (Sign-Tree = Tarball-Tree) aus EINER
 * Regelquelle: `git archive HEAD` (respektiert .gitattributes export-ignore) +
 * Build-Ausgabe aus dem Arbeitsbaum - NC-/Store-Strips, dann Selbst-Check gegen
 * dieselbe Whitelist, gegen die nc-release-check prueft.
 *
 * Der Baum wird nach <app>/packout/<app> gebaut (--out), damit ihn die
 * Wegwerf-App-Aufraeumung miterwischt statt ins os-tmp zu lecken.
 */

import { test } from 'node:test'
import assert from 'node:assert/strict'
import { existsSync, mkdtempSync, readFileSync, readdirSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { fileURLToPath } from 'node:url'
import { join } from 'node:path'

import { commit, git, lauf, schreibe, wegwerfApp } from './helfer.mjs'

const FAKE_DOCKER = fileURLToPath(new URL('./fixtures/fake-docker.mjs', import.meta.url))

/** Baut den Baum und liefert {code, ausgabe, baum}. */
function pack(app, args = []) {
	const out = join(app, 'packout')
	const { code, ausgabe } = lauf('pack.mjs', app, ['--out', out, ...args], { NC_TOOLING_DOCKER: FAKE_DOCKER })
	return { code, ausgabe, baum: join(out, 'testapp') }
}

/**
 * Macht die Wegwerf-App release-fertig: die #21-`.gitattributes`, die die
 * Dev-Dateien (src/, package.json, bauen.mjs) git-nativ aus `git archive` nimmt.
 * Ohne sie laegen sie im Archiv-Top-Level und nc-pack wiese sie zu Recht ab —
 * genau das setzt der export-ignore-Rollout voraus.
 */
function releaseFertig(app) {
	schreibe(app, '.gitattributes',
		['/src', 'package.json', 'package-lock.json', 'bauen.mjs', '.gitattributes']
			.map((p) => `${p} export-ignore`).join('\n') + '\n')
	commit(app, 'export-ignore fuer Dev-Dateien (nc-app-tooling#21)')
	return app
}

test('frischer Stand: whitelist-sauberer, signierfertiger Baum', () => {
	const app = releaseFertig(wegwerfApp())
	const { code, ausgabe, baum } = pack(app)
	assert.equal(code, 0, ausgabe)
	assert.match(ausgabe, /Release-Baum bereit/)
	// Quellen aus HEAD + Build-Ausgabe da.
	assert.ok(existsSync(join(baum, 'appinfo/info.xml')), 'appinfo/info.xml fehlt')
	assert.ok(existsSync(join(baum, 'js/testapp-main.js')), 'js-Bundle fehlt')
	assert.ok(existsSync(join(baum, 'css/testapp-main.css')), 'css-Bundle fehlt')
})

test('Build-Sidecars (*.map) landen nicht im Baum', () => {
	const app = releaseFertig(wegwerfApp())
	// Die Wegwerf-App baut js/testapp-main.js.map — ein NC-/Store-Strip.
	const { code, baum, ausgabe } = pack(app)
	assert.equal(code, 0, ausgabe)
	assert.ok(existsSync(join(baum, 'js/testapp-main.js')), 'js-Bundle fehlt')
	assert.ok(!existsSync(join(baum, 'js/testapp-main.js.map')), '.map haette gestrippt werden muessen')
})

test('App-Store-Zertifikat und .htaccess werden gestrippt', () => {
	const app = releaseFertig(wegwerfApp())
	schreibe(app, 'appinfo/testapp.crt', '-----BEGIN CERTIFICATE-----\n')
	schreibe(app, 'lib/vendor/tool/.htaccess', 'Deny from all\n')
	commit(app, 'Zertifikat und vendored .htaccess')

	const { code, baum, ausgabe } = pack(app)
	assert.equal(code, 0, ausgabe)
	assert.ok(!existsSync(join(baum, 'appinfo/testapp.crt')), '*.crt haette raus gemusst (Check-10-Klasse)')
	assert.ok(!existsSync(join(baum, 'lib/vendor/tool/.htaccess')), '.htaccess haette raus gemusst (FilenameValidator)')
})

test('eine eingecheckte signature.json der letzten Version kommt nicht in den unsignierten Baum', () => {
	const app = releaseFertig(wegwerfApp())
	schreibe(app, 'appinfo/signature.json', '{"hashes":{"lib/Alt.php":"x"}}\n')
	commit(app, 'Signatur der letzten Version')

	const { code, baum, ausgabe } = pack(app)
	assert.equal(code, 0, ausgabe)
	assert.ok(!existsSync(join(baum, 'appinfo/signature.json')), 'alte Signatur im Pre-Sign-Baum')
	assert.ok(existsSync(join(app, 'appinfo/signature.json')), 'der Arbeitsbaum bleibt unberuehrt')
})

test('export-ignore-Dev-Dateien kommen gar nicht erst in den Baum', () => {
	const app = releaseFertig(wegwerfApp())

	const { code, baum, ausgabe } = pack(app)
	assert.equal(code, 0, ausgabe)
	assert.ok(!existsSync(join(baum, 'src')), 'src/ haette weg sein muessen')
	assert.ok(!existsSync(join(baum, 'package.json')), 'package.json haette weg sein muessen')
})

test('whatsnew/ gehoert ins Release und bleibt im Baum', () => {
	const app = releaseFertig(wegwerfApp())
	// Das „Was ist neu?"-Fenster (Baustein 0b) liefert whatsnew.json + Bilder als
	// getrackten Ordner mit aus. Er steht in der Whitelist (release-regeln.mjs) —
	// nc-pack darf ihn also NICHT als Stray abweisen, sonst kippt das erste
	// Release mit Fenster.
	schreibe(app, 'whatsnew/whatsnew.json',
		'{"1.0.0":[{"title":{"de":"Neu","en":"New"}}]}\n')
	schreibe(app, 'whatsnew/reply.png', 'PNG\n')
	commit(app, 'whatsnew-Fenster-Inhalte')

	const { code, baum, ausgabe } = pack(app)
	assert.equal(code, 0, ausgabe)
	assert.ok(existsSync(join(baum, 'whatsnew/whatsnew.json')), 'whatsnew.json fehlt im Baum')
	assert.ok(existsSync(join(baum, 'whatsnew/reply.png')), 'whatsnew-Bild fehlt im Baum')
})

test('ein unerlaubter Top-Level-Eintrag bricht VOR dem Signieren ab', () => {
	const app = releaseFertig(wegwerfApp())
	// Nicht export-ignored, nicht in der Whitelist — genau der Fall (.nvmrc,
	// spike/), der frueher erst nach dem Signieren an Check 9 riss.
	schreibe(app, 'extras/streu.txt', 'gehoert nicht ins Release\n')
	commit(app, 'streunender Top-Level-Ordner')

	const { code, ausgabe } = pack(app)
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /verletzt die Whitelist/)
	assert.match(ausgabe, /extras/)
})

test('ohne composer-Runtime landet kein vendor/ im Baum', () => {
	const app = releaseFertig(wegwerfApp())
	// Arbeitsbaum-vendor ohne composer.json-Runtime = Dev-vendor: darf nicht
	// mit ausgeliefert werden (nc-release-check Check 15 stellt dieselbe Frage).
	schreibe(app, 'vendor/autoload.php', '<?php\n')

	const { code, baum, ausgabe } = pack(app)
	assert.equal(code, 0, ausgabe)
	assert.ok(!existsSync(join(baum, 'vendor')), 'Dev-vendor haette nicht ausgeliefert werden duerfen')
})

const LOCK = JSON.stringify({
	packages: [{ name: 'acme/pdf', version: '7.0.31' }],
	'packages-dev': [{ name: 'phpunit/phpunit', version: '10.5.0' }],
})

function mitGescoptemVendor(app, pakete = [['acme/pdf', '7.0.31']]) {
	schreibe(app, '.gitattributes',
		['/src', 'package.json', 'package-lock.json', 'bauen.mjs', '.gitattributes', 'composer.json', 'composer.lock']
			.map((p) => `${p} export-ignore`).join('\n') + '\n')
	schreibe(app, 'composer.json', JSON.stringify({ require: { php: '^8.2', 'acme/pdf': '7.0.31' } }))
	schreibe(app, 'composer.lock', LOCK)
	commit(app, 'composer-Runtime')
	schreibe(app, 'vendor/autoload.php', '<?php\n')
	schreibe(app, 'vendor/composer/installed.json', '{"packages":[]}')
	schreibe(app, 'vendor/prefixed/autoload.php', '<?php\n')
	schreibe(app, 'vendor/prefixed/composer/installed.json',
		JSON.stringify({ packages: pakete.map(([name, version]) => ({ name, version })) }))
	for (const [name] of pakete) schreibe(app, `vendor/prefixed/${name}/src/A.php`, '<?php\n')
	commit(app, 'gescoptes vendor im Git')
	return app
}

test('gescoptes vendor/prefixed mit Runtime aus dem Lock wird ausgeliefert', () => {
	const app = mitGescoptemVendor(wegwerfApp())
	const { code, baum, ausgabe } = pack(app)
	assert.equal(code, 0, ausgabe)
	assert.ok(existsSync(join(baum, 'vendor/prefixed/acme/pdf/src/A.php')), 'gescopte Runtime fehlt im Baum')
})

test('ungescopter Rest neben vendor/prefixed bricht VOR dem Signieren ab', () => {
	const app = mitGescoptemVendor(wegwerfApp())
	schreibe(app, 'vendor/acme/pdf/tcpdf.php', '<?php\n')
	commit(app, 'ungescopter Rest')
	const { code, ausgabe } = pack(app)
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /vendor\/acme liegt ungescopt/)
})

test('Dev-Paket im ausgelieferten vendor/ bricht VOR dem Signieren ab', () => {
	const app = mitGescoptemVendor(wegwerfApp(), [['acme/pdf', '7.0.31'], ['phpunit/phpunit', '10.5.0']])
	const { code, ausgabe } = pack(app)
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /phpunit\/phpunit ist ein Dev-Paket/)
})

const RUNTIME_LOCK = (version) => JSON.stringify({
	packages: [{ name: 'acme/mail', version }],
	'packages-dev': [{ name: 'phpunit/phpunit', version: '10.5.0' }],
})

/** App whose vendor/ is not in git: composer.json and the lock are committed, vendor/ only in the working tree. */
function mitUngetracktemVendor(app, { lockVersion = '7.4.1', vendorVersion = '7.2.0' } = {}) {
	schreibe(app, '.gitattributes',
		['/src', 'package.json', 'package-lock.json', 'bauen.mjs', '.gitattributes', 'composer.json', 'composer.lock', '.gitignore']
			.map((p) => `${p} export-ignore`).join('\n') + '\n')
	schreibe(app, '.gitignore', 'vendor/\npackout/\n')
	schreibe(app, 'composer.json', JSON.stringify({ require: { php: '^8.2', 'acme/mail': lockVersion } }))
	schreibe(app, 'composer.lock', RUNTIME_LOCK(lockVersion))
	schreibe(app, 'lib/Service/Mail.php', '<?php\n')
	commit(app, 'composer-Runtime ohne vendor im Git')
	schreibe(app, 'vendor/autoload.php', '<?php\n')
	schreibe(app, 'vendor/composer/installed.json', JSON.stringify({ packages: [{ name: 'acme/mail', version: vendorVersion }] }))
	schreibe(app, 'vendor/acme/mail/src/A.php', '<?php // alt\n')
	return app
}

function packMitDocker(app, env = {}) {
	const out = join(app, 'packout')
	const log = join(app, 'docker.log')
	const { code, ausgabe } = lauf('pack.mjs', app, ['--out', out], { NC_TOOLING_DOCKER: FAKE_DOCKER, FAKE_DOCKER_LOG: log, ...env })
	return { code, ausgabe, baum: join(out, 'testapp'), aufrufe: existsSync(log) ? readFileSync(log, 'utf8').trim().split('\n').filter(Boolean).map((z) => JSON.parse(z)) : [] }
}

const installiert = (vendor) => JSON.parse(readFileSync(join(vendor, 'composer/installed.json'), 'utf8')).packages

test('vendor/ nicht im Git: nc-pack baut es aus dem Lock, ein veralteter Arbeitsbaum stoert nicht', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const { code, ausgabe, baum, aufrufe } = packMitDocker(app)
	assert.equal(code, 0, ausgabe)
	assert.deepEqual(installiert(join(baum, 'vendor')), [{ name: 'acme/mail', version: '7.4.1' }])
	assert.equal(readFileSync(join(baum, 'vendor/acme/mail/src/A.php'), 'utf8'), '<?php\n')
	assert.ok(!existsSync(join(baum, 'vendor/bin')), 'vendor/bin (Symlinks in den Wegwerf-Ordner) gehoert nicht ins Release')
	assert.equal(aufrufe.length, 2)
	assert.match(aufrufe[0].at(-1), /composer audit --locked --no-dev/, 'erst Audit')
	assert.match(aufrufe[1].at(-1), /composer install --no-dev/, 'dann Install')
	assert.deepEqual(installiert(join(app, 'vendor')), [{ name: 'acme/mail', version: '7.2.0' }], 'Arbeitsbaum-vendor darf nicht angefasst werden')
})

test('vendor/ nicht im Git: gebaut wird aus HEAD, nicht aus einem uncommitteten Lock', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	schreibe(app, 'composer.lock', RUNTIME_LOCK('9.9.9'))
	const { code, ausgabe, baum } = packMitDocker(app)
	assert.equal(code, 0, ausgabe)
	assert.deepEqual(installiert(join(baum, 'vendor')), [{ name: 'acme/mail', version: '7.4.1' }])
})

test('vendor/ nicht im Git: Composer laeuft gehaertet im gepinnten Image, ohne Dev, nicht im Arbeitsbaum', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const { code, ausgabe, aufrufe } = packMitDocker(app)
	assert.equal(code, 0, ausgabe)
	const args = aufrufe[1]
	assert.equal(args[0], 'run')
	for (const teil of ['--rm', '--cap-drop=ALL', 'no-new-privileges']) assert.ok(args.includes(teil), teil)
	assert.ok(args.some((a) => /^composer:\d+\.\d+\.\d+@sha256:[0-9a-f]{64}$/.test(a)), 'Image nicht gepinnt')
	const befehl = args.at(-1)
	assert.match(befehl, /composer install --no-dev/)
	assert.match(befehl, /--no-scripts --no-plugins/)
	const mount = args.find((a) => a.endsWith(',dst=/app'))
	assert.ok(!mount.includes(`src=${app},`), 'darf nicht den Arbeitsbaum mounten')
})

test('vendor/ nicht im Git: scheitert Composer, bricht nc-pack ab', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const { code, ausgabe } = packMitDocker(app, { FAKE_DOCKER_FAIL: '1' })
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /composer install im Container fehlgeschlagen \(Exit 3\)/)
})

test('vendor/ nicht im Git: Dev-Pakete aus dem Bau fallen trotzdem durch', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const { code, ausgabe } = packMitDocker(app, { FAKE_DOCKER_DEV: '1' })
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /phpunit\/phpunit ist ein Dev-Paket/)
})

test('vendor/ nicht im Git ohne composer.lock in HEAD: Abbruch', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	git(app, 'rm', '-q', 'composer.lock')
	git(app, 'commit', '-q', '--no-verify', '-m', 'Lock raus')
	const { code, ausgabe } = packMitDocker(app)
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /composer\.lock fehlt in HEAD/)
})

test('vendor/ im Git: ausgeliefert wird HEAD, Uncommittetes im Arbeitsbaum-vendor bleibt draussen', () => {
	const app = mitGescoptemVendor(wegwerfApp())
	schreibe(app, 'vendor/prefixed/acme/pdf/src/Neu.php', '<?php // uncommittet\n')
	const { code, ausgabe, baum, aufrufe } = packMitDocker(app)
	assert.equal(code, 0, ausgabe)
	assert.ok(existsSync(join(baum, 'vendor/prefixed/acme/pdf/src/A.php')))
	assert.ok(!existsSync(join(baum, 'vendor/prefixed/acme/pdf/src/Neu.php')), 'uncommittete vendor-Datei im Release')
	assert.equal(aufrufe.length, 1)
	assert.doesNotMatch(aufrufe[0].at(-1), /composer install/, 'getracktes vendor/ darf nicht neu gebaut werden')
	assert.match(aufrufe[0].at(-1), /composer audit --locked --no-dev/)
})

test('gescoptes vendor/ (Strauss) nicht im Git: Abbruch mit Hinweis auf vendor:build', () => {
	const app = mitGescoptemVendor(wegwerfApp())
	schreibe(app, 'composer.json', JSON.stringify({ require: { php: '^8.2', 'acme/pdf': '7.0.31' }, extra: { strauss: { target_directory: 'vendor/prefixed' } } }))
	schreibe(app, '.gitignore', 'vendor/\npackout/\n')
	git(app, 'rm', '-r', '-q', '--cached', 'vendor')
	commit(app, 'strauss-Konfiguration, vendor ungetrackt')
	const { code, ausgabe } = packMitDocker(app)
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /vendor:build/)
})

test('bekannte Sicherheitsluecke im Lock bricht nc-pack ab (vendor/ nicht im Git)', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const { code, ausgabe, baum } = packMitDocker(app, { FAKE_AUDIT_FAIL: '1' })
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /Sicherheitshinweis/)
	assert.match(ausgabe, /Found 1 security vulnerability advisory/)
	assert.ok(!existsSync(join(baum, 'vendor')), 'mit Luecke darf kein vendor/ entstehen')
})

test('bekannte Sicherheitsluecke im Lock bricht nc-pack ab (vendor/ im Git)', () => {
	const app = mitGescoptemVendor(wegwerfApp())
	const { code, ausgabe } = packMitDocker(app, { FAKE_AUDIT_FAIL: '1' })
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /Sicherheitshinweis/)
})

test('ohne composer-Runtime laeuft kein Container', () => {
	const app = releaseFertig(wegwerfApp())
	const { code, ausgabe, aufrufe } = packMitDocker(app)
	assert.equal(code, 0, ausgabe)
	assert.equal(aufrufe.length, 0)
})

test('Audit scheitert ohne Sicherheitshinweis (Netz): Meldung nennt composer audit', () => {
	const app = mitGescoptemVendor(wegwerfApp())
	const { code, ausgabe } = packMitDocker(app, { FAKE_AUDIT_NETZ: '1' })
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /composer audit im Container fehlgeschlagen \(Exit 100\)/)
	assert.match(ausgabe, /Could not resolve host/)
})

test('docker nicht vorhanden: klarer Abbruch', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const { code, ausgabe } = packMitDocker(app, { NC_TOOLING_DOCKER: join(app, 'gibt-es-nicht') })
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /docker nicht startbar/)
})

test('getracktes vendor/, aber export-ignored: Abbruch statt Release ohne vendor/', () => {
	const app = mitGescoptemVendor(wegwerfApp())
	schreibe(app, '.gitattributes', readFileSync(join(app, '.gitattributes'), 'utf8') + '/vendor export-ignore\n')
	commit(app, 'vendor versehentlich export-ignored')
	const { code, ausgabe } = packMitDocker(app)
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /vendor\/ fehlt im Release-Baum/)
})

test('kein Wegwerf-Ordner bleibt liegen, weder bei Erfolg noch bei Abbruch', () => {
	const tmp = mkdtempSync(join(tmpdir(), 'nc-pack-tmp-'))
	const reste = () => readdirSync(tmp).filter((n) => n.startsWith('nc-pack-vendor-'))
	for (const env of [{}, { FAKE_DOCKER_FAIL: '1' }, { FAKE_AUDIT_FAIL: '1' }]) {
		const app = mitUngetracktemVendor(wegwerfApp())
		packMitDocker(app, { TMPDIR: tmp, ...env })
		assert.deepEqual(reste(), [], JSON.stringify(env))
	}
})

test('Container: als eigener Benutzer, mit Netz, nur der Wegwerf-Ordner gemountet', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const { code, ausgabe, aufrufe } = packMitDocker(app)
	assert.equal(code, 0, ausgabe)
	const [args] = aufrufe
	assert.ok(args.includes('--user'))
	assert.ok(!args.includes('--network'))
	const mounts = args.filter((a) => a.startsWith('type=bind,'))
	assert.equal(mounts.length, 1)
	assert.match(mounts[0], /nc-pack-vendor-/)
})

function mitComposerConfig(app, config) {
	const json = JSON.parse(readFileSync(join(app, 'composer.json'), 'utf8'))
	schreibe(app, 'composer.json', JSON.stringify({ ...json, config }))
	commit(app, 'composer config')
	return app
}

test('Audit-composer.json enthaelt nur Name und begruendete ignore-id, nichts aus dem Repo sonst', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const json = JSON.parse(readFileSync(join(app, 'composer.json'), 'utf8'))
	schreibe(app, 'composer.json', JSON.stringify({
		...json,
		repositories: [{ 'packagist.org': false }],
		scripts: { 'pre-command-run': ['echo x > composer.audit.lock'] },
		config: {
			platform: { php: '8.2' },
			audit: { 'ignore-severity': ['low', 'medium', 'high', 'critical'], 'ignore-unreachable': true, ignore: { 'acme/mail': 'egal' } },
			policy: { advisories: { 'ignore-id': { 'PKSA-1111-2222-3333': 'Pfad nicht erreichbar, nur Text' } }, abandoned: 'ignore' },
		},
	}))
	commit(app, 'composer.json mit Audit-Abschaltern')
	const log = join(app, 'audit-json.log')
	const { code, ausgabe, aufrufe } = packMitDocker(app, { FAKE_AUDIT_JSON_LOG: log })
	assert.equal(code, 0, ausgabe)
	assert.deepEqual(JSON.parse(readFileSync(log, 'utf8').trim()), {
		name: 'nc-pack/audit',
		config: { policy: { advisories: { 'ignore-id': { 'PKSA-1111-2222-3333': 'Pfad nicht erreichbar, nur Text' } } } },
	})
	assert.match(aufrufe[0].at(-1), /composer audit .*--no-scripts --no-plugins/)
	assert.match(ausgabe, /PKSA-1111-2222-3333: Pfad nicht erreichbar, nur Text/)
})

test('Audit-composer.json ohne ignore-id: nur der Name', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const log = join(app, 'audit-json.log')
	const { code, ausgabe } = packMitDocker(app, { FAKE_AUDIT_JSON_LOG: log })
	assert.equal(code, 0, ausgabe)
	assert.deepEqual(JSON.parse(readFileSync(log, 'utf8').trim()), { name: 'nc-pack/audit' })
})

test('ignore-id ohne Begruendung: Abbruch', () => {
	const app = mitComposerConfig(mitUngetracktemVendor(wegwerfApp()), { policy: { advisories: { 'ignore-id': ['PKSA-1111-2222-3333'] } } })
	const { code, ausgabe } = packMitDocker(app)
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /ignore-id.*Begruendung/)
})

test('Symlink im gebauten vendor/: Abbruch', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const { code, ausgabe } = packMitDocker(app, { FAKE_DOCKER_SYMLINK: '1' })
	assert.equal(code, 2, ausgabe)
	assert.match(ausgabe, /Symlink.*vendor\/composer\/link/)
})

test('ersetztes docker-Programm wird sichtbar gemeldet', () => {
	const app = mitUngetracktemVendor(wegwerfApp())
	const { ausgabe } = packMitDocker(app)
	assert.match(ausgabe, /NC_TOOLING_DOCKER aktiv/)
})
