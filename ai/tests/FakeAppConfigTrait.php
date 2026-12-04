<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Ai\Tests;

use OCP\IAppConfig;

/** IAppConfig als Mock mit einfachem Speicher; merkt sich, welche Schlüssel sensibel gesetzt wurden. */
trait FakeAppConfigTrait {

	/** @var array<string, string> */
	protected array $stored = [];
	/** @var array<string, bool> */
	protected array $sensitive = [];

	protected function fakeConfig(): IAppConfig {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = '', bool $lazy = false): string => $this->stored[$app . '/' . $key] ?? $default
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value, bool $lazy = false, bool $sensitive = false): bool {
				$this->stored[$app . '/' . $key] = $value;
				$this->sensitive[$app . '/' . $key] = $sensitive;
				return true;
			}
		);
		return $config;
	}
}
