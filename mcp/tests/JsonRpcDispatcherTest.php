<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests;

use NcAppTooling\Mcp\Core\AuthenticatedCaller;
use NcAppTooling\Mcp\Core\JsonRpcDispatcher;
use NcAppTooling\Mcp\Core\McpRateLimiter;
use NcAppTooling\Mcp\Core\McpResponse;
use NcAppTooling\Mcp\Core\SchemaValidator;
use NcAppTooling\Mcp\Core\Tool;
use NcAppTooling\Mcp\Core\ToolRegistry;
use NcAppTooling\Mcp\Core\ToolResult;
use NcAppTooling\Mcp\Tests\TestApp\EchoTool;
use NcAppTooling\Mcp\Tests\TestApp\TestMcpApp;
use NcAppTooling\Mcp\Tests\TestApp\TestToolProvider;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

class JsonRpcDispatcherTest extends TestCase {

	private const MODERN = '2026-07-28';

	private EchoTool $echo;
	private JsonRpcDispatcher $dispatcher;
	private AuthenticatedCaller $caller;

	protected function setUp(): void {
		$this->echo = new EchoTool('echo');
		$this->dispatcher = $this->dispatcher(true);
		$this->caller = new AuthenticatedCaller('anna', 'claude');
	}

	public function testParseErrorIs400WithMinus32700(): void {
		$response = $this->dispatcher->dispatch('{not json', $this->legacyHeaders(), $this->caller);

		$this->assertSame(400, $response->status);
		$this->assertSame(-32700, $response->body['error']['code']);
		$this->assertNull($response->body['id']);
	}

	public function testBatchesAreRejected(): void {
		$response = $this->dispatcher->dispatch('[{"jsonrpc":"2.0","id":1,"method":"ping"}]', $this->legacyHeaders(), $this->caller);

		$this->assertSame(400, $response->status);
		$this->assertSame(-32600, $response->body['error']['code']);
	}

	public function testNullIdIsAnInvalidRequest(): void {
		$response = $this->dispatcher->dispatch('{"jsonrpc":"2.0","id":null,"method":"ping"}', $this->legacyHeaders(), $this->caller);

		$this->assertSame(400, $response->status);
		$this->assertSame(-32600, $response->body['error']['code']);
	}

	public function testNotificationsAreAcceptedWithoutBody(): void {
		$response = $this->dispatcher->dispatch('{"jsonrpc":"2.0","method":"notifications/initialized"}', $this->legacyHeaders(), $this->caller);

		$this->assertSame(202, $response->status);
		$this->assertNull($response->body);
	}

	public function testInitializeNegotiatesALegacyVersionAndCarriesTheAppDescription(): void {
		$body = '{"jsonrpc":"2.0","id":7,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}';
		$known = $this->resultOf($this->dispatcher->dispatch($body, $this->headers('', '', ''), $this->caller));
		$this->assertSame('2025-06-18', $known['protocolVersion']);
		$this->assertSame(['tools' => ['listChanged' => false]], $known['capabilities']);
		$this->assertSame(['name' => 'testapp', 'title' => 'TestWerk', 'version' => '1.2.3'], $known['serverInfo']);
		$this->assertSame((new TestMcpApp())->instructions(), $known['instructions']);

		$body = '{"jsonrpc":"2.0","id":7,"method":"initialize","params":{"protocolVersion":"2024-11-05"}}';
		$unknown = $this->resultOf($this->dispatcher->dispatch($body, $this->headers('', '', ''), $this->caller));
		$this->assertSame('2025-11-25', $unknown['protocolVersion']);
	}

	public function testMissingOrUnknownVersionListsTheSupportedOnes(): void {
		foreach (['', '1999-01-01'] as $version) {
			$response = $this->dispatcher->dispatch($this->request('tools/list'), $this->headers($version, 'tools/list', ''), $this->caller);

			$this->assertSame(400, $response->status, $version);
			$this->assertSame(-32022, $response->body['error']['code']);
			$this->assertSame(['2026-07-28', '2025-11-25', '2025-06-18'], $response->body['error']['data']['supported']);
		}
	}

	public function testModernRequestsMustMirrorMethodVersionAndName(): void {
		$cases = [
			'version' => [$this->request('tools/list', [], '2025-11-25'), $this->headers(self::MODERN, 'tools/list', '')],
			'method' => [$this->request('tools/list', [], self::MODERN), $this->headers(self::MODERN, 'ping', '')],
			'name' => [$this->request('tools/call', ['name' => 'echo', 'arguments' => []], self::MODERN), $this->headers(self::MODERN, 'tools/call', 'other')],
		];
		foreach ($cases as $label => [$body, $headers]) {
			$response = $this->dispatcher->dispatch($body, $headers, $this->caller);

			$this->assertSame(400, $response->status, $label);
			$this->assertSame(-32020, $response->body['error']['code'], $label);
		}
	}

	public function testBase64EncodedNameHeaderIsDecodedBeforeComparing(): void {
		$body = $this->request('tools/call', ['name' => 'echo', 'arguments' => []], self::MODERN);
		$headers = $this->headers(self::MODERN, 'tools/call', '=?base64?' . base64_encode('echo') . '?=');

		$this->assertSame(200, $this->dispatcher->dispatch($body, $headers, $this->caller)->status);
	}

	public function testModernResultsCarryResultTypeAndUnknownMethodsAre404(): void {
		$discover = $this->dispatcher->dispatch($this->request('server/discover', [], self::MODERN), $this->headers(self::MODERN, 'server/discover', ''), $this->caller);
		$this->assertSame('complete', $this->resultOf($discover)['resultType']);
		$this->assertContains(self::MODERN, $this->resultOf($discover)['supportedVersions']);
		$this->assertSame('TestWerk', $this->resultOf($discover)['_meta']['io.modelcontextprotocol/serverInfo']['title']);

		$unknown = $this->dispatcher->dispatch($this->request('resources/list', [], self::MODERN), $this->headers(self::MODERN, 'resources/list', ''), $this->caller);
		$this->assertSame(404, $unknown->status);
		$this->assertSame(-32601, $unknown->body['error']['code']);
	}

	public function testModernListAndDiscoverCarryPrivateCacheHints(): void {
		foreach (['tools/list', 'server/discover'] as $method) {
			$result = $this->resultOf($this->dispatcher->dispatch($this->request($method, [], self::MODERN), $this->headers(self::MODERN, $method, ''), $this->caller));

			$this->assertSame(0, $result['ttlMs'] ?? null, $method);
			$this->assertSame('private', $result['cacheScope'] ?? null, $method);
		}

		$ping = $this->resultOf($this->dispatcher->dispatch($this->request('ping', [], self::MODERN), $this->headers(self::MODERN, 'ping', ''), $this->caller));
		$this->assertArrayNotHasKey('ttlMs', $ping);
	}

	public function testLegacyToolsListCarriesNoCacheHints(): void {
		$result = $this->resultOf($this->dispatcher->dispatch($this->request('tools/list'), $this->legacyHeaders(), $this->caller));

		$this->assertArrayNotHasKey('ttlMs', $result);
		$this->assertArrayNotHasKey('resultType', $result);
	}

	public function testLegacyUnknownMethodStays200SoClientsDoNotReinitialise(): void {
		$response = $this->dispatcher->dispatch($this->request('resources/list'), $this->legacyHeaders(), $this->caller);

		$this->assertSame(200, $response->status);
		$this->assertSame(-32601, $response->body['error']['code']);
	}

	public function testToolsAreListedSortedWithObjectProperties(): void {
		$response = $this->dispatcher->dispatch($this->request('tools/list'), $this->legacyHeaders(), $this->caller);
		$tools = $this->resultOf($response)['tools'];

		$this->assertSame(['echo', 'empty', 'rows', 'zeta'], array_column($tools, 'name'));
		$this->assertSame(['readOnlyHint' => true, 'title' => 'Echo echo'], $tools[0]['annotations']);
		$this->assertStringContainsString('"properties":{}', (string)json_encode($response->body), 'Leere properties müssen als Objekt hinaus.');
	}

	public function testEmptyPropertiesInsideListItemsStayAnObject(): void {
		$response = $this->dispatcher->dispatch($this->request('tools/list'), $this->legacyHeaders(), $this->caller);

		$this->assertStringContainsString('"items":{"type":"object","properties":{}}', (string)json_encode($response->body));
	}

	public function testUnknownToolIsAProtocolErrorButBadArgumentsAreAToolError(): void {
		$unknown = $this->dispatcher->dispatch($this->request('tools/call', ['name' => 'nope']), $this->legacyHeaders(), $this->caller);
		$this->assertSame(-32602, $unknown->body['error']['code']);

		$bad = $this->resultOf($this->dispatcher->dispatch(
			$this->request('tools/call', ['name' => 'echo', 'arguments' => ['text' => 5, 'x' => 1]]),
			$this->legacyHeaders(),
			$this->caller,
		));
		$this->assertTrue($bad['isError']);
		$this->assertStringContainsString('text must be of type string', $bad['content'][0]['text']);
		$this->assertStringContainsString('x is not a known argument', $bad['content'][0]['text']);
		$this->assertSame([], $this->echo->calls);
	}

	public function testListArgumentsAreRejected(): void {
		$result = $this->dispatcher->dispatch($this->request('tools/call', ['name' => 'echo', 'arguments' => [1]]), $this->legacyHeaders(), $this->caller);

		$this->assertSame(-32602, $result->body['error']['code']);
	}

	public function testToolResultIsPassedThroughWithTheCaller(): void {
		$result = $this->resultOf($this->dispatcher->dispatch(
			$this->request('tools/call', ['name' => 'echo', 'arguments' => ['text' => 'hallo']]),
			$this->legacyHeaders(),
			$this->caller,
		));

		$this->assertFalse($result['isError']);
		$this->assertSame(['echo' => 'hallo', 'user' => 'anna'], $result['structuredContent']);
		$this->assertSame('{"echo":"hallo","user":"anna"}', $result['content'][0]['text']);
		$this->assertSame($this->caller, $this->echo->calls[0]['caller']);
	}

	public function testExhaustedBudgetIs429AndTheToolIsNotCalled(): void {
		$response = $this->dispatcher(false)->dispatch($this->request('tools/call', ['name' => 'echo']), $this->legacyHeaders(), $this->caller);

		$this->assertSame(429, $response->status);
		$this->assertSame(-32000, $response->body['error']['code']);
		$this->assertSame([], $this->echo->calls);
	}

	private function dispatcher(bool $budgetLeft): JsonRpcDispatcher {
		$empty = new class implements Tool {
			public function name(): string {
				return 'empty';
			}

			public function title(): string {
				return 'Empty';
			}

			public function description(): string {
				return 'No arguments.';
			}

			public function inputSchema(): array {
				return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
			}

			public function annotations(): array {
				return ['readOnlyHint' => true];
			}

			public function call(AuthenticatedCaller $caller, array $arguments): ToolResult {
				return ToolResult::ok([]);
			}
		};
		$rows = new class implements Tool {
			public function name(): string {
				return 'rows';
			}

			public function title(): string {
				return 'Rows';
			}

			public function description(): string {
				return 'A list of empty objects.';
			}

			public function inputSchema(): array {
				return ['type' => 'object', 'properties' => ['rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => []]]], 'additionalProperties' => false];
			}

			public function annotations(): array {
				return ['readOnlyHint' => true];
			}

			public function call(AuthenticatedCaller $caller, array $arguments): ToolResult {
				return ToolResult::ok([]);
			}
		};
		$limiter = $this->createStub(McpRateLimiter::class);
		$limiter->method('allowRead')->willReturn($budgetLeft);
		$appManager = $this->createStub(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('1.2.3');

		return new JsonRpcDispatcher(
			new ToolRegistry(new TestToolProvider(new EchoTool('zeta'), $this->echo, $empty, $rows)),
			new SchemaValidator(),
			$limiter,
			$appManager,
			new TestMcpApp(),
		);
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request(string $method, array $params = [], ?string $metaVersion = null): string {
		if ($metaVersion !== null) {
			$params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => $metaVersion];
		}

		return (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object)$params]);
	}

	/**
	 * @return array{protocolVersion: string, method: string, name: string}
	 */
	private function headers(string $version, string $method, string $name): array {
		return ['protocolVersion' => $version, 'method' => $method, 'name' => $name];
	}

	/**
	 * @return array{protocolVersion: string, method: string, name: string}
	 */
	private function legacyHeaders(): array {
		return $this->headers('2025-11-25', '', '');
	}

	/**
	 * @return array<string, mixed>
	 */
	private function resultOf(McpResponse $response): array {
		$this->assertSame(200, $response->status, (string)json_encode($response->body));

		return json_decode((string)json_encode($response->body['result']), true);
	}
}
