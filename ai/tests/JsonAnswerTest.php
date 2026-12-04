<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Ai\Tests;

use NcAppTooling\Ai\Core\AiException;
use NcAppTooling\Ai\Core\JsonAnswer;
use PHPUnit\Framework\TestCase;

class JsonAnswerTest extends TestCase {

	public function testPlainJson(): void {
		$this->assertSame(['name' => 'a'], JsonAnswer::parse('{"name":"a"}'));
	}

	public function testJsonInCodeBlockWithLanguage(): void {
		$this->assertSame(['name' => 'a'], JsonAnswer::parse("Hier:\n```json\n{\"name\":\"a\"}\n```\nFertig."));
	}

	public function testJsonInCodeBlockWithoutLanguage(): void {
		$this->assertSame(['x' => ['y' => 1]], JsonAnswer::parse("```\n{\"x\":{\"y\":1}}\n```"));
	}

	public function testNoJsonThrowsProviderError(): void {
		try {
			JsonAnswer::parse('Das ist kein JSON');
			$this->fail('Ausnahme erwartet');
		} catch (AiException $e) {
			$this->assertSame(AiException::PROVIDER_ERROR, $e->reason);
		}
	}

	public function testScalarJsonIsNotAnArray(): void {
		$this->expectException(AiException::class);
		JsonAnswer::parse('42');
	}
}
