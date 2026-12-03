<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests;

use PHPUnit\Framework\TestCase;

/** Der Kern kennt keine App: Importe nur aus OCP, Psr\Log und dem Kern, sonst bricht die Kopie in einer anderen App. */
class ArchitectureTest extends TestCase {

	private const SRC = __DIR__ . '/../src';

	private const ALLOWED = ['OCP\\', 'Psr\\Log\\', 'NcAppTooling\\Mcp\\Core\\'];

	public function testCoreImportsOnlyOcpPsrLogAndItself(): void {
		$offenders = [];
		foreach ($this->sources() as $name => $content) {
			preg_match_all('/^use\s+([^;\s]+)/m', $content, $matches);
			foreach ($matches[1] as $import) {
				if (!$this->allowed($import)) {
					$offenders[] = $name . ': ' . $import;
				}
			}
			preg_match_all('/\\\\?\b(OCA|OC)\\\\[A-Za-z_\\\\]+/', $content, $fqcn);
			foreach ($fqcn[0] as $reference) {
				// Die einzige Ausnahme: das Event der optionalen App oidc, nur als Klassenname im String.
				if (!str_contains($reference, 'OIDCIdentityProvider')) {
					$offenders[] = $name . ': ' . $reference;
				}
			}
		}

		$this->assertSame([], $offenders);
	}

	public function testEveryFileLivesInTheCoreNamespaceAndCarriesTheKitNote(): void {
		foreach ($this->sources() as $name => $content) {
			$this->assertStringContainsString("\nnamespace NcAppTooling\\Mcp\\Core;\n", $content, $name);
			$this->assertStringContainsString('MCP-Kit aus nc-app-tooling', $content, $name);
			$this->assertStringContainsString('declare(strict_types=1);', $content, $name);
		}
	}

	/**
	 * @return array<string, string>
	 */
	private function sources(): array {
		$sources = [];
		foreach ((array)glob(self::SRC . '/*.php') as $path) {
			$sources[basename((string)$path)] = (string)file_get_contents((string)$path);
		}
		$this->assertNotSame([], $sources);

		return $sources;
	}

	private function allowed(string $import): bool {
		if (!str_contains($import, '\\')) {
			return true;
		}
		foreach (self::ALLOWED as $prefix) {
			if (str_starts_with($import, $prefix)) {
				return true;
			}
		}

		return false;
	}
}
