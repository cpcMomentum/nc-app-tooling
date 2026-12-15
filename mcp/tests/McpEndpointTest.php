<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests;

use NcAppTooling\Mcp\Core\AuthenticatedCaller;
use NcAppTooling\Mcp\Core\BearerAuthenticator;
use NcAppTooling\Mcp\Core\EndpointResponse;
use NcAppTooling\Mcp\Core\JsonRpcDispatcher;
use NcAppTooling\Mcp\Core\McpAuthException;
use NcAppTooling\Mcp\Core\McpEndpoint;
use NcAppTooling\Mcp\Core\McpResponse;
use NcAppTooling\Mcp\Core\McpSettings;
use NcAppTooling\Mcp\Core\RequestBody;
use NcAppTooling\Mcp\Tests\TestApp\TestMcpApp;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class McpEndpointTest extends TestCase {

	private const HEADERS = ['protocolVersion' => '2025-11-25', 'method' => '', 'name' => ''];

	/** @var array<string, string> */
	private array $config = [
		'mcp_enabled' => 'yes',
		'mcp_resource_url' => 'https://cloud.example/apps/testapp/mcp',
		'mcp_allowed_clients' => 'claude',
	];
	private TestMcpApp $app;
	private ?McpAuthException $authFailure = null;
	private ?string $body = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
	private ?\Throwable $dispatchFailure = null;
	private int $dispatched = 0;
	private bool $declaredTooLarge = false;
	private int $reads = 0;
	private int $authCalls = 0;
	private ?\Throwable $authCrash = null;
	/** @var array<string, string>|null */
	private ?array $seenHeaders = null;
	/** @var list<string> */
	private array $errors = [];

	protected function setUp(): void {
		$this->app = new TestMcpApp();
	}

	public function testSwitchedOffEndpointIs404ForPostGetAndDelete(): void {
		$this->config['mcp_enabled'] = 'no';

		$this->assertSame(404, $this->handle()->status);
		$this->assertSame(404, $this->endpoint()->methodNotAllowed()->status);
		$this->assertSame(0, $this->dispatched);
	}

	public function testHalfConfiguredEndpointStaysClosed(): void {
		$this->config['mcp_allowed_clients'] = ' , ';

		$this->assertSame(404, $this->handle()->status);
	}

	public function testForeignOriginIs403(): void {
		$response = $this->handle('https://evil.example');

		$this->assertSame(403, $response->status);
		$this->assertSame('Origin not allowed', $response->body['error']['message']);
	}

	public function testOwnOriginIsAccepted(): void {
		$this->assertSame(200, $this->handle('https://CLOUD.example/')->status);
	}

	public function testRejectedLoginKeepsStatusAndChallenge(): void {
		$this->authFailure = new McpAuthException(401, 'Bearer resource_metadata="x"');

		$response = $this->handle();

		$this->assertSame(401, $response->status);
		$this->assertSame(['WWW-Authenticate' => 'Bearer resource_metadata="x"'], $response->headers);
		$this->assertSame(0, $this->dispatched);
	}

	public function testWithoutLicenseEveryRequestIsRefusedWithTheAppMessageAndNoData(): void {
		$this->app->licensed = false;

		$response = $this->handle();

		$this->assertSame(403, $response->status);
		$this->assertSame('AI access to TestWerk requires WerkPlus.', $response->body['error']['message']);
		$this->assertArrayNotHasKey('result', $response->body);
		$this->assertSame(0, $this->dispatched);
	}

	public function testLicenseComingBackReopensTheStoredAccess(): void {
		$this->app->licensed = false;
		$this->assertSame(403, $this->handle()->status);

		$this->app->licensed = true;
		$this->assertSame(200, $this->handle()->status);
	}

	public function testTooLargeBodyIs413(): void {
		$this->body = null;

		$this->assertSame(413, $this->handle()->status);
	}

	public function testDeclaredTooLargeBodyIs413WithoutReading(): void {
		$this->declaredTooLarge = true;

		$this->assertSame(413, $this->handle()->status);
		$this->assertSame(0, $this->reads);
		$this->assertSame(0, $this->dispatched);
	}

	public function testBodyWithinTheDeclaredLimitIsReadOnce(): void {
		$this->assertSame(200, $this->handle()->status);
		$this->assertSame(1, $this->reads);
	}

	public function testFailingDispatchIs500WithoutDetails(): void {
		$this->dispatchFailure = new \RuntimeException('geheimes Detail');

		$response = $this->handle();

		$this->assertSame(500, $response->status);
		$this->assertSame('Internal error', $response->body['error']['message']);
		$this->assertStringNotContainsString('geheim', (string)json_encode($response->body));
	}

	public function testUnauthenticatedCallersLearnNothingAboutTheLicense(): void {
		$this->app->licensed = false;
		$this->authFailure = new McpAuthException(401, 'Bearer resource_metadata="x"');

		$response = $this->handle();

		$this->assertSame(401, $response->status);
		$this->assertSame(['WWW-Authenticate' => 'Bearer resource_metadata="x"'], $response->headers);
		$this->assertStringNotContainsString('WerkPlus', (string)json_encode($response->body));
	}

	public function testForeignOriginIsRefusedBeforeAnyTokenCheck(): void {
		$this->authFailure = new McpAuthException(401, 'Bearer x');

		$this->assertSame(403, $this->handle('https://evil.example')->status);
		$this->assertSame(0, $this->authCalls);
		$this->assertSame(0, $this->dispatched);
	}

	public function testLicenseIsCheckedBeforeTheBodyIsRead(): void {
		$this->app->licensed = false;
		$this->body = null;

		$this->assertSame(403, $this->handle()->status);
	}

	public function testMcpHeadersReachTheDispatcher(): void {
		$this->handle();

		$this->assertSame(self::HEADERS, $this->seenHeaders);
	}

	public function testUnexpectedFailureAnywhereIsAJsonRpcErrorAndLogged(): void {
		$this->authCrash = new \RuntimeException('cache weg');

		$response = $this->handle();

		$this->assertSame(500, $response->status);
		$this->assertSame(-32603, $response->body['error']['code']);
		$this->assertSame(['TestWerk MCP request failed'], $this->errors);
	}

	public function testGetAndDeleteAre405WithAllowHeader(): void {
		$response = $this->endpoint()->methodNotAllowed();

		$this->assertSame(405, $response->status);
		$this->assertSame(['Allow' => 'POST'], $response->headers);
	}

	private function handle(string $origin = ''): EndpointResponse {
		return $this->endpoint()->handle('Bearer x', $origin, self::HEADERS);
	}

	private function endpoint(): McpEndpoint {
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $app === 'testapp' ? ($this->config[$key] ?? $default) : $default);
		$settings = new McpSettings($appConfig, $this->app);

		$authenticator = $this->createStub(BearerAuthenticator::class);
		$authenticator->method('authenticate')->willReturnCallback(function (): AuthenticatedCaller {
			$this->authCalls++;
			if ($this->authCrash !== null) {
				throw $this->authCrash;
			}
			if ($this->authFailure !== null) {
				throw $this->authFailure;
			}

			return new AuthenticatedCaller('anna', 'claude');
		});

		$dispatcher = $this->createStub(JsonRpcDispatcher::class);
		$dispatcher->method('dispatch')->willReturnCallback(function (string $body, array $headers): McpResponse {
			$this->dispatched++;
			$this->seenHeaders = $headers;
			if ($this->dispatchFailure !== null) {
				throw $this->dispatchFailure;
			}

			return McpResponse::result(1, []);
		});

		$body = $this->createStub(RequestBody::class);
		$body->method('declaredTooLarge')->willReturnCallback(fn (): bool => $this->declaredTooLarge);
		$body->method('read')->willReturnCallback(function (): ?string {
			$this->reads++;

			return $this->body;
		});

		$logger = new class($this->errors) extends AbstractLogger {
			/** @param list<string> $errors */
			public function __construct(private array &$errors) {
			}

			public function log($level, \Stringable|string $message, array $context = []): void {
				if ($level === 'error') {
					$this->errors[] = (string)$message;
				}
			}
		};

		return new McpEndpoint($settings, $this->app, $authenticator, $dispatcher, $body, $logger);
	}
}
