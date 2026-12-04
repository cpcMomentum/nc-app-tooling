<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests\TestApp;

use NcAppTooling\Mcp\Core\AuthenticatedCaller;
use NcAppTooling\Mcp\Core\Tool;
use NcAppTooling\Mcp\Core\ToolResult;

final class EchoTool implements Tool {

	/** @var list<array{caller: AuthenticatedCaller, arguments: array<string, mixed>}> */
	public array $calls = [];

	public function __construct(
		private string $name = 'echo',
		private bool $readOnly = true,
		/** @var array<string, mixed>|null ersetzt die Annotationen vollständig */
		private ?array $annotations = null,
	) {
	}

	public function name(): string {
		return $this->name;
	}

	public function title(): string {
		return 'Echo ' . $this->name;
	}

	public function description(): string {
		return 'Returns its arguments.';
	}

	public function inputSchema(): array {
		return [
			'type' => 'object',
			'properties' => [
				'text' => ['type' => 'string', 'maxLength' => 20, 'description' => 'Text to echo.'],
			],
			'additionalProperties' => false,
		];
	}

	public function annotations(): array {
		return $this->annotations ?? ['readOnlyHint' => $this->readOnly];
	}

	public function call(AuthenticatedCaller $caller, array $arguments): ToolResult {
		$this->calls[] = ['caller' => $caller, 'arguments' => $arguments];

		return ToolResult::ok(['echo' => $arguments['text'] ?? null, 'user' => $caller->userId]);
	}
}
