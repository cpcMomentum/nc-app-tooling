<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Ai\Tests;

use NcAppTooling\Ai\Core\AiRequest;
use PHPUnit\Framework\TestCase;

class AiRequestTest extends TestCase {

	public function testTextOnlyHasNoDocument(): void {
		$this->assertFalse((new AiRequest('S', 'Text'))->hasDocument());
	}

	public function testBase64CountsAsDocument(): void {
		$this->assertTrue((new AiRequest('S', '', documentBase64: 'QUJD'))->hasDocument());
	}

	public function testFileIdCountsAsDocument(): void {
		$this->assertTrue((new AiRequest('S', '', documentFileId: 7))->hasDocument());
	}
}
