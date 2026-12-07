<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Ai\Tests;

use NcAppTooling\Ai\Core\AiApp;
use NcAppTooling\Ai\Core\AiClient;
use NcAppTooling\Ai\Core\AiException;
use NcAppTooling\Ai\Core\AiRequest;
use NcAppTooling\Ai\Core\AiResult;
use NcAppTooling\Ai\Core\AiSettings;
use NcAppTooling\Ai\Core\AssistantSource;
use NcAppTooling\Ai\Core\ClaudeSource;
use NcAppTooling\Ai\Core\OpenAiCompatibleSource;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** Quellenwahl des AiClient; alle Quellen sind Mocks. */
class AiClientTest extends TestCase {

	private AiApp&MockObject $app;
	private AiSettings&MockObject $settings;
	private ClaudeSource&MockObject $claude;
	private OpenAiCompatibleSource&MockObject $openai;
	private AssistantSource&MockObject $assistant;
	private AiClient $client;

	protected function setUp(): void {
		$this->app = $this->createMock(AiApp::class);
		$this->app->method('allowedSources')->willReturn([AiSettings::SOURCE_OWN, AiSettings::SOURCE_ASSISTANT]);
		$this->settings = $this->createMock(AiSettings::class);
		$this->claude = $this->createMock(ClaudeSource::class);
		$this->openai = $this->createMock(OpenAiCompatibleSource::class);
		$this->assistant = $this->createMock(AssistantSource::class);
		$this->client = $this->newClient();
	}

	private function newClient(): AiClient {
		return new AiClient($this->app, $this->settings, $this->claude, $this->openai, $this->assistant);
	}

	public function testOwnClaudeAnswersImmediately(): void {
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_OWN);
		$this->settings->method('provider')->willReturn(AiSettings::PROVIDER_CLAUDE);
		$this->settings->method('isOwnConfigured')->willReturn(true);
		$request = new AiRequest('A', 'B');
		$this->claude->expects($this->once())->method('submit')->with($request, 'anna')->willReturn(AiResult::done('ja'));
		$this->openai->expects($this->never())->method('submit');
		$this->assistant->expects($this->never())->method('submit');

		$this->assertSame('ja', $this->client->submit($request, 'anna')->text);
	}

	public function testOwnOpenAiCompatibleUsesOpenAiSource(): void {
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_OWN);
		$this->settings->method('provider')->willReturn(AiSettings::PROVIDER_OPENAI);
		$this->settings->method('isOwnConfigured')->willReturn(true);
		$this->openai->expects($this->once())->method('submit')->willReturn(AiResult::done('oai'));
		$this->claude->expects($this->never())->method('submit');

		$this->assertSame('oai', $this->client->submit(new AiRequest('A', 'B'), 'anna')->text);
	}

	public function testAssistantSourceReturnsPending(): void {
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_ASSISTANT);
		$this->assistant->expects($this->once())->method('submit')->willReturn(AiResult::pending(12));
		$this->claude->expects($this->never())->method('submit');

		$this->assertSame(12, $this->client->submit(new AiRequest('A', 'B'), 'anna')->taskId);
	}

	public function testOwnNotConfigured(): void {
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_OWN);
		$this->settings->method('provider')->willReturn(AiSettings::PROVIDER_CLAUDE);
		$this->settings->method('isOwnConfigured')->willReturn(false);
		$this->claude->expects($this->never())->method('submit');

		$this->assertReason(AiException::NOT_CONFIGURED, fn () => $this->client->submit(new AiRequest('A', 'B'), 'anna'));
	}

	public function testSourceNotAllowedByApp(): void {
		$app = $this->createMock(AiApp::class);
		$app->method('allowedSources')->willReturn([AiSettings::SOURCE_OWN]);
		$client = new AiClient($app, $this->settings, $this->claude, $this->openai, $this->assistant);
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_ASSISTANT);
		$this->assistant->expects($this->never())->method('submit');

		$this->assertReason(AiException::SOURCE_NOT_ALLOWED, fn () => $client->submit(new AiRequest('A', 'B'), 'anna'));
		$this->assertReason(AiException::SOURCE_NOT_ALLOWED, fn () => $client->poll(1, 'anna'));
		$this->assertFalse($client->isConfigured());
	}

	public function testPollGoesThroughAssistantOnly(): void {
		$this->assistant->expects($this->once())->method('poll')->with(7, 'anna')->willReturn(AiResult::done('fertig'));
		$this->claude->expects($this->never())->method('poll');
		$this->openai->expects($this->never())->method('poll');

		$this->assertSame('fertig', $this->client->poll(7, 'anna')->text);
	}

	public function testIsConfiguredOwn(): void {
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_OWN);
		$this->settings->method('isOwnConfigured')->willReturn(true);
		$this->assertTrue($this->client->isConfigured());
	}

	public function testIsConfiguredAssistantNeedsTextType(): void {
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_ASSISTANT);
		$this->assistant->method('status')->willReturn(['text' => false, 'ocr' => true]);
		$this->assertFalse($this->client->isConfigured());
	}

	public function testStatus(): void {
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_ASSISTANT);
		$this->assistant->method('status')->willReturn(['text' => true, 'ocr' => false]);

		$this->assertSame([
			'source' => AiSettings::SOURCE_ASSISTANT,
			'configured' => true,
			'assistant' => ['text' => true, 'ocr' => false],
		], $this->client->status());
	}

	public function testStatusAsksNextcloudOnlyOnce(): void {
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_ASSISTANT);
		$this->assistant->expects($this->once())->method('status')->willReturn(['text' => true, 'ocr' => true]);

		$this->assertTrue($this->client->status()['configured']);
	}

	public function testStatusOwnSourceStillReportsAssistant(): void {
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_OWN);
		$this->settings->method('isOwnConfigured')->willReturn(false);
		$this->assistant->expects($this->once())->method('status')->willReturn(['text' => true, 'ocr' => false]);

		$this->assertSame([
			'source' => AiSettings::SOURCE_OWN,
			'configured' => false,
			'assistant' => ['text' => true, 'ocr' => false],
		], $this->client->status());
	}

	public function testStatusAssistantNotAllowedIsNotConfigured(): void {
		$app = $this->createMock(AiApp::class);
		$app->method('allowedSources')->willReturn([AiSettings::SOURCE_OWN]);
		$this->settings->method('source')->willReturn(AiSettings::SOURCE_ASSISTANT);
		$this->assistant->method('status')->willReturn(['text' => true, 'ocr' => true]);
		$client = new AiClient($app, $this->settings, $this->claude, $this->openai, $this->assistant);

		$this->assertFalse($client->status()['configured']);
	}

	private function assertReason(string $reason, callable $call): void {
		try {
			$call();
			$this->fail('AiException ' . $reason . ' erwartet');
		} catch (AiException $e) {
			$this->assertSame($reason, $e->reason);
		}
	}
}
