<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Ai\Tests;

use NcAppTooling\Ai\Core\AiException;
use NcAppTooling\Ai\Core\AiRequest;
use NcAppTooling\Ai\Core\AiResult;
use NcAppTooling\Ai\Core\AiSettings;
use NcAppTooling\Ai\Core\AiSource;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Security\IRemoteHostValidator;
use PHPUnit\Framework\TestCase;

/** Gemeinsame Hilfen der Quellen-Tests: Einstellungen setzen, Antwort vorgeben, gesendete Anfrage mitschneiden. */
abstract class SourceTestCase extends TestCase {

	use FakeAppConfigTrait;

	protected const LAN_URL = 'http://192.168.10.63:1234/v1';

	protected AiSettings $settings;
	protected IClientService $clientService;
	protected IRemoteHostValidator $validator;

	/** @var array<string, mixed> */
	protected array $sent = [];
	protected string $sentUri = '';
	protected int $calls = 0;

	abstract protected function newSource(): AiSource;

	protected function setUp(): void {
		parent::setUp();
		$this->settings = new AiSettings($this->fakeConfig(), new TestAiApp());
		$this->clientService = $this->createMock(IClientService::class);
		$this->validator = $this->createMock(IRemoteHostValidator::class);
	}

	protected function configure(string $provider, string $key, string $url = '', string $model = 'local-model', array $localHosts = ['192.168.10.63']): void {
		$this->settings->setProvider($provider);
		$this->settings->setApiKey($key);
		$this->settings->setApiUrl($url);
		$this->settings->setModel($model);
		$this->validator->method('isValid')->willReturnCallback(
			static fn (string $host): bool => !in_array($host, $localHosts, true)
		);
	}

	/** @param array<string, mixed>|string $body */
	protected function respond(array|string $body, int $status = 200): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn(is_string($body) ? $body : (string)json_encode($body));
		$response->method('getStatusCode')->willReturn($status);
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(function (string $uri, array $options) use ($response) {
			$this->sentUri = $uri;
			$this->sent = $options;
			$this->calls++;
			return $response;
		});
		$this->clientService->method('newClient')->willReturn($client);
	}

	protected function respondWithTransportError(): void {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willThrowException(new \RuntimeException('cURL error 7: Failed to connect to http://192.168.10.63:1234/v1 (sk-secret-key)'));
		$this->clientService->method('newClient')->willReturn($client);
	}

	protected function run_(?AiRequest $request = null): AiResult {
		return $this->newSource()->submit($request ?? new AiRequest('SYSTEM', 'Vertrag'), 'alice');
	}

	protected function failure(?AiRequest $request = null): AiException {
		try {
			$this->run_($request);
		} catch (AiException $e) {
			return $e;
		}
		$this->fail('AiException erwartet');
	}

	/** @return array<string, mixed> */
	protected function sentBody(): array {
		return json_decode($this->sent['body'], true);
	}

	public function testTransportErrorLeaksNeitherUrlNorKey(): void {
		$this->configure($this->provider(), 'sk-secret-key', self::LAN_URL);
		$this->respondWithTransportError();

		$e = $this->failure();

		$this->assertSame(AiException::PROVIDER_ERROR, $e->reason);
		$this->assertStringNotContainsString('192.168.10.63', $e->getMessage());
		$this->assertStringNotContainsString('sk-secret-key', $e->getMessage());
		$this->assertNull($e->getPrevious());
	}

	public function testInvalidUtf8InTheTextIsSentAsValidJson(): void {
		$this->configure($this->provider(), 'sk-secret-key');
		$this->respond($this->okBody());

		$this->run_(new AiRequest('SYSTEM', "Bad \xB1 byte"));

		$this->assertIsArray(json_decode($this->sent['body'], true, 512, JSON_THROW_ON_ERROR));
	}

	abstract protected function provider(): string;

	abstract protected function okBody(): array;

	public function testPollNeverHasAPendingTask(): void {
		$this->respond('{}');
		try {
			$this->newSource()->poll(1, 'alice');
			$this->fail('Ausnahme erwartet');
		} catch (AiException $e) {
			$this->assertSame(AiException::TASK_NOT_FOUND, $e->reason);
		}
	}
}
