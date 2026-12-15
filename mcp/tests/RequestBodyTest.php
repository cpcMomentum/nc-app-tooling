<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests;

use NcAppTooling\Mcp\Core\McpApp;
use NcAppTooling\Mcp\Core\RequestBody;
use NcAppTooling\Mcp\Tests\TestApp\TestMcpApp;
use NcAppTooling\Mcp\Tests\TestApp\TestUploadApp;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RequestBodyTest extends TestCase {

	private const MIB = 1048576;

	public function testDefaultLimitIsOneMebibyte(): void {
		$this->assertSame(self::MIB, RequestBody::MAX_BYTES);
		$this->assertSame(self::MIB, $this->body(new TestMcpApp(), '')->limit());
	}

	public function testCeilingIs32Mebibytes(): void {
		$this->assertSame(32 * self::MIB, RequestBody::CEILING_BYTES);
	}

	public function testAppWithoutCapabilityKeepsTheDefault(): void {
		$this->assertSame(str_repeat('a', self::MIB), $this->body(new TestMcpApp(), str_repeat('a', self::MIB))->read());
		$this->assertNull($this->body(new TestMcpApp(), str_repeat('a', self::MIB + 1))->read());
	}

	public function testAppLimitIsUsed(): void {
		$app = new TestUploadApp();

		$this->assertSame(16 * self::MIB, $this->body($app, '')->limit());
		$this->assertSame(16 * self::MIB, strlen((string)$this->body($app, str_repeat('a', 16 * self::MIB))->read()));
		$this->assertNull($this->body($app, str_repeat('a', 16 * self::MIB + 1))->read());
	}

	public function testLowestAppLimitIsTheDefault(): void {
		$app = new TestUploadApp();
		$app->limit = RequestBody::MAX_BYTES;

		$this->assertSame(self::MIB, $this->body($app, '')->limit());
		$this->assertSame(self::MIB, strlen((string)$this->body($app, str_repeat('a', self::MIB))->read()));
		$this->assertNull($this->body($app, str_repeat('a', self::MIB + 1))->read());
	}

	public function testFailingAppLimitIsPassedOnUnchanged(): void {
		$app = new TestUploadApp();
		$failure = new \RuntimeException('config broken');
		$app->failure = $failure;
		$body = $this->body($app, 'x');

		try {
			$body->read();
			$this->fail('expected the exception of maxRequestBytes()');
		} catch (\RuntimeException $e) {
			$this->assertSame($failure, $e);
		}
		$this->assertSame([], $body->requested);
	}

	/** @return array<string, array{string, bool}> */
	public static function declaredLengths(): array {
		return [
			'kein Header' => ['', false],
			'genau die Grenze' => ['1048576', false],
			'ein Byte darüber' => ['1048577', true],
			'mit Leerzeichen' => [' 1048577 ', true],
			'führende Nullen' => ['0001048576', false],
			'nicht numerisch' => ['chunked', false],
			'negativ' => ['-5', false],
			'riesig' => ['99999999999999999999999', true],
		];
	}

	#[DataProvider('declaredLengths')]
	public function testDeclaredLengthIsCheckedAgainstTheDefault(string $header, bool $tooLarge): void {
		$this->assertSame($tooLarge, $this->body(new TestMcpApp(), '', $header)->declaredTooLarge());
	}

	public function testDeclaredLengthUsesTheAppLimit(): void {
		$app = new TestUploadApp();

		$this->assertFalse($this->body($app, '', (string)(16 * self::MIB))->declaredTooLarge());
		$this->assertTrue($this->body($app, '', (string)(16 * self::MIB + 1))->declaredTooLarge());
	}

	public function testDeclaredLengthReadsNothing(): void {
		$body = $this->body(new TestMcpApp(), 'x', '5000000');
		$body->declaredTooLarge();

		$this->assertSame([], $body->requested);
	}

	public function testCeilingItselfIsAllowed(): void {
		$app = new TestUploadApp();
		$app->limit = RequestBody::CEILING_BYTES;

		$this->assertSame(RequestBody::CEILING_BYTES, $this->body($app, '')->limit());
	}

	/** @return array<string, array{int}> */
	public static function outOfRange(): array {
		return [
			'über dem Deckel' => [32 * 1048576 + 1],
			'unter dem Standard' => [1048575],
			'null' => [0],
			'negativ' => [-1],
		];
	}

	#[DataProvider('outOfRange')]
	public function testLimitOutsideTheRangeThrows(int $limit): void {
		$app = new TestUploadApp();
		$app->limit = $limit;

		$this->expectException(\LogicException::class);
		$this->body($app, '')->read();
	}

	public function testReadsNoMoreThanOneByteOverTheLimit(): void {
		$body = $this->body(new TestMcpApp(), str_repeat('a', 3 * self::MIB));
		$body->read();

		$this->assertSame([self::MIB + 1], $body->requested);
	}

	public function testUnreadableInputIsEmpty(): void {
		$this->assertSame('', $this->body(new TestMcpApp(), false)->read());
	}

	private function body(McpApp $app, string|false $input, string $contentLength = ''): RequestBody {
		$request = $this->createStub(IRequest::class);
		$request->method('getHeader')->willReturnCallback(fn (string $name): string => strtolower($name) === 'content-length' ? $contentLength : '');

		return new class($app, $request, $input) extends RequestBody {
			/** @var list<int> */
			public array $requested = [];

			public function __construct(McpApp $app, IRequest $request, private string|false $input) {
				parent::__construct($app, $request);
			}

			protected function input(int $length): string|false {
				$this->requested[] = $length;

				return $this->input === false ? false : substr($this->input, 0, $length);
			}
		};
	}
}
