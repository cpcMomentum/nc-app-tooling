// Shared vendor rules: nc-pack and nc-release-check check with them, nc-vendor-build builds with them.
import { createHash, randomBytes } from 'node:crypto'
import { chmodSync, existsSync, lstatSync, mkdirSync, readFileSync, readdirSync, renameSync, rmSync, statSync, writeFileSync } from 'node:fs'
import { join, normalize, relative, sep } from 'node:path'

export const COMPOSER_IMAGE = 'composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f'
export const STRAUSS_VERSION = '0.32.0'
export const STRAUSS_SHA256 = '9315eda6276c0dc1bf4f485109762346e240c52ca874fde600876d132a061a93'
export const STRAUSS_URL = (version) =>
	`https://github.com/BrianHenryIE/strauss/releases/download/${version}/strauss.phar`

const SCOPED_ERLAUBT = new Set(['autoload.php', 'composer', 'prefixed'])

const istOrdner = (p) => existsSync(p) && statSync(p).isDirectory()

function paketeUnter(basis, basisName, fehler) {
	const pakete = []
	for (const ns of readdirSync(basis).sort()) {
		const nsPfad = join(basis, ns)
		if (ns === 'bin' || lstatSync(nsPfad).isSymbolicLink() || !istOrdner(nsPfad)) continue
		for (const pkg of readdirSync(nsPfad).sort()) {
			const st = lstatSync(join(nsPfad, pkg))
			if (st.isSymbolicLink()) fehler.push(`${basisName}/${ns}/${pkg} ist ein symbolischer Link`)
			else if (st.isDirectory()) pakete.push(`${ns}/${pkg}`)
			else if (ns !== 'composer') fehler.push(`${basisName}/${ns}/${pkg} ist eine lose Datei — gehoert nicht ins vendor/`)
		}
	}
	return pakete
}

function lies(text, name, fehler) {
	let wert
	try {
		wert = JSON.parse(text)
	} catch {
		fehler.push(`${name} ist kein gueltiges JSON`)
		return null
	}
	if (wert === null || typeof wert !== 'object') {
		fehler.push(`${name} ist kein JSON-Objekt`)
		return null
	}
	return wert
}

function loseEintraege(dir, name, erlaubt) {
	const fehler = []
	for (const e of readdirSync(dir).sort()) {
		const st = lstatSync(join(dir, e))
		if (st.isSymbolicLink()) fehler.push(`${name}/${e} ist ein symbolischer Link`)
		else if (!st.isDirectory() && !erlaubt.has(e)) fehler.push(`${name}/${e} ist eine lose Datei — gehoert nicht ins vendor/`)
	}
	return fehler
}

export function pruefeVendor(vendorDir, lockText) {
	const fehler = []
	const scoped = istOrdner(join(vendorDir, 'prefixed'))
	const basis = scoped ? join(vendorDir, 'prefixed') : vendorDir
	const basisName = scoped ? 'vendor/prefixed' : 'vendor'

	if (scoped) {
		for (const e of readdirSync(vendorDir).sort()) {
			const st = lstatSync(join(vendorDir, e))
			if (!SCOPED_ERLAUBT.has(e)) fehler.push(`vendor/${e} liegt ungescopt neben vendor/prefixed — vendor neu bauen (nc-vendor-build)`)
			else if (st.isSymbolicLink()) fehler.push(`vendor/${e} ist ein symbolischer Link`)
			else if ((e === 'autoload.php') !== st.isFile()) fehler.push(`vendor/${e} hat den falschen Typ`)
		}
	}
	fehler.push(...loseEintraege(basis, basisName, new Set(['autoload.php'])))

	const pakete = paketeUnter(basis, basisName, fehler)

	if (lockText === null) {
		fehler.push('composer.lock fehlt — ohne Lock ist nicht pruefbar, ob vendor/ nur Runtime enthaelt')
		return { scoped, pakete, fehler }
	}
	const lock = lies(lockText, 'composer.lock', fehler)
	if (lock === null) return { scoped, pakete, fehler }
	const dev = new Set((lock['packages-dev'] ?? []).map((p) => p.name))
	const prod = new Map((lock.packages ?? []).map((p) => [p.name, p.version]))

	for (const p of pakete) {
		if (dev.has(p)) fehler.push(`${basisName}/${p} ist ein Dev-Paket — ohne Dev-Pakete neu bauen`)
		else if (!prod.has(p)) fehler.push(`${basisName}/${p} steht nicht in composer.lock — vendor passt nicht zum Lock`)
	}

	const installedPfad = join(basis, 'composer/installed.json')
	if (!existsSync(installedPfad)) {
		fehler.push(`${basisName}/composer/installed.json fehlt — die Versionen sind nicht pruefbar`)
		return { scoped, pakete, fehler }
	}
	const roh = lies(readFileSync(installedPfad, 'utf8'), `${basisName}/composer/installed.json`, fehler)
	if (roh === null) return { scoped, pakete, fehler }
	const installiert = new Map((Array.isArray(roh) ? roh : roh.packages ?? []).map((p) => [p.name, p.version]))
	for (const [name, version] of [...prod].sort()) {
		const ist = installiert.get(name)
		if (ist !== version) fehler.push(`${name}: Lock ${version}, vendor ${ist ?? 'FEHLT'}`)
	}
	return { scoped, pakete, fehler }
}

function phpDateien(wurzel) {
	const gefunden = []
	const ab = (verzeichnis) => {
		for (const eintrag of readdirSync(verzeichnis, { withFileTypes: true })) {
			const p = join(verzeichnis, eintrag.name)
			if (eintrag.isDirectory()) ab(p)
			else if (eintrag.name.endsWith('.php')) gefunden.push(p)
		}
	}
	ab(wurzel)
	return gefunden.sort()
}

const NAMESPACE = /^\s*namespace\s+([A-Za-z_][\w\\]*)\s*[;{]/gim
const GLOBALE_KLASSE = /^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_]\w*)/gim
const ohneKommentare = (code) => code
	.replace(/\/\*[\s\S]*?\*\//g, '')
	.replace(/^\s*(?:\/\/|#(?!\[)).*$/gm, '')

export function pruefePrefixe(prefixedDir, { namespace_prefix: nsRoh, classmap_prefix: klassenPrefix }) {
	const nsPrefix = nsRoh.endsWith('\\') ? nsRoh : `${nsRoh}\\`
	const fehler = []
	for (const datei of phpDateien(prefixedDir)) {
		const rel = relative(prefixedDir, datei).split(sep).join('/')
		if (rel === 'autoload.php' || /^composer\/[^/]+$/.test(rel)) continue
		const code = ohneKommentare(readFileSync(datei, 'utf8'))
		const namensraeume = [...code.matchAll(NAMESPACE)].map((m) => m[1])
		if (namensraeume.length) {
			for (const ns of namensraeume) {
				if (!`${ns}\\`.startsWith(nsPrefix)) fehler.push(`${rel}: Namensraum ${ns} ohne Prefix ${nsPrefix}`)
			}
			continue
		}
		for (const [, klasse] of code.matchAll(GLOBALE_KLASSE)) {
			if (!klasse.startsWith(klassenPrefix)) fehler.push(`${rel}: globale Klasse ${klasse} ohne Prefix ${klassenPrefix}`)
		}
	}
	return fehler
}

export function pruefeBau(vendorDir, lockText, strauss) {
	const vendor = pruefeVendor(vendorDir, lockText)
	const fehler = [...vendor.fehler]
	if (!vendor.scoped) fehler.push('vendor/prefixed fehlt nach dem Bau — lief Strauss?')
	else fehler.push(...pruefePrefixe(join(vendorDir, 'prefixed'), strauss))
	return { pakete: vendor.pakete, fehler }
}

export function leseStraussConfig(composerJson) {
	const extra = JSON.parse(composerJson).extra ?? {}
	const strauss = extra.strauss
	if (!strauss) throw new Error('composer.json hat kein extra.strauss — nc-vendor-build braucht die Strauss-Konfiguration')
	if (strauss.target_directory !== 'vendor/prefixed') {
		throw new Error(`extra.strauss.target_directory muss vendor/prefixed sein, ist ${strauss.target_directory ?? '(leer)'}`)
	}
	for (const feld of ['namespace_prefix', 'classmap_prefix', 'constant_prefix']) {
		if (!strauss[feld]) throw new Error(`extra.strauss.${feld} fehlt`)
	}
	const nacharbeit = extra['nc-vendor-build']?.['post-build'] ?? null
	if (nacharbeit !== null) {
		const gueltig = typeof nacharbeit === 'string' && /^\w[\w./-]*$/.test(nacharbeit)
			&& !normalize(nacharbeit).split(sep).includes('..')
		if (!gueltig) {
			throw new Error(`extra.nc-vendor-build.post-build muss ein Pfad innerhalb der App sein, ist ${nacharbeit}`)
		}
	}
	return { strauss, nacharbeit }
}

const sha256 = (buf) => createHash('sha256').update(buf).digest('hex')

const MAX_BYTES = 50 * 1024 * 1024

async function ladeHttps(url) {
	const res = await fetch(url, { redirect: 'follow', signal: AbortSignal.timeout(60_000) })
	if (!res.ok) throw new Error(`Download fehlgeschlagen: HTTP ${res.status} ${url}`)
	if (!res.url.startsWith('https://')) throw new Error(`Download nicht ueber https: ${res.url}`)
	if (Number(res.headers.get('content-length') ?? 0) > MAX_BYTES) throw new Error(`Download zu gross: ${url}`)
	const inhalt = Buffer.from(await res.arrayBuffer())
	if (inhalt.length > MAX_BYTES) throw new Error(`Download zu gross: ${url}`)
	return inhalt
}

export async function holeStrauss({ cacheDir, version = STRAUSS_VERSION, sha256: erwartet = STRAUSS_SHA256, laden = ladeHttps }) {
	const ziel = join(cacheDir, `strauss-${version}.phar`)
	if (existsSync(ziel)) {
		if (lstatSync(ziel).isFile() && sha256(readFileSync(ziel)) === erwartet) return ziel
		rmSync(ziel, { force: true })
	}
	const inhalt = await laden(STRAUSS_URL(version))
	if (sha256(inhalt) !== erwartet) throw new Error(`strauss ${version}: Pruefsumme passt nicht — Download verworfen`)
	mkdirSync(cacheDir, { recursive: true, mode: 0o700 })
	chmodSync(cacheDir, 0o700)
	const tmp = `${ziel}.${process.pid}.${randomBytes(6).toString('hex')}.tmp`
	writeFileSync(tmp, inhalt, { flag: 'wx', mode: 0o600 })
	renameSync(tmp, ziel)
	return ziel
}

export function dockerArgs({ image, appDir, cacheDir = null, schritte, netz, benutzer = null, gitSchreibschutz = false }) {
	return ['run', '--rm', ...(benutzer ? ['--user', benutzer] : []),
		'--cap-drop=ALL', '--security-opt', 'no-new-privileges', ...(netz ? [] : ['--network', 'none']),
		'--mount', `type=bind,src=${appDir},dst=/app`,
		...(gitSchreibschutz ? ['--mount', `type=bind,src=${join(appDir, '.git')},dst=/app/.git,readonly`] : []),
		...(cacheDir ? ['--mount', `type=bind,src=${cacheDir},dst=/strauss,readonly`] : []),
		'-w', '/app', '-e', 'COMPOSER_HOME=/tmp/composer', image, 'sh', '-c', schritte.join(' && ')]
}
