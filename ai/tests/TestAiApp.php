<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Ai\Tests;

use NcAppTooling\Ai\Core\AiApp;

class TestAiApp implements AiApp {

	/** @param list<string> $sources */
	public function __construct(private array $sources = ['own', 'assistant']) {
	}

	public function appId(): string {
		return 'testapp';
	}

	public function allowedSources(): array {
		return $this->sources;
	}
}
