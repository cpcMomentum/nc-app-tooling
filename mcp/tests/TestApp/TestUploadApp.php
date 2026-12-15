<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests\TestApp;

use NcAppTooling\Mcp\Core\McpRequestLimit;

/** Wie TestMcpApp, nimmt aber größere Anfragen an (etwa für Datei-Uploads). */
final class TestUploadApp extends TestMcpApp implements McpRequestLimit {

	public int $limit = 16777216;

	public ?\Throwable $failure = null;

	public function maxRequestBytes(): int {
		if ($this->failure !== null) {
			throw $this->failure;
		}

		return $this->limit;
	}
}
