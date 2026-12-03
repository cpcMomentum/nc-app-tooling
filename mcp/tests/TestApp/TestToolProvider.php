<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests\TestApp;

use NcAppTooling\Mcp\Core\Tool;
use NcAppTooling\Mcp\Core\ToolProvider;

final class TestToolProvider implements ToolProvider {

	/** @var list<Tool> */
	private array $tools;

	public function __construct(Tool ...$tools) {
		$this->tools = $tools;
	}

	public function tools(): iterable {
		return $this->tools;
	}
}
