<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Ai\Tests;

use NcAppTooling\Ai\Core\AiException;
use NcAppTooling\Ai\Core\AiRequest;
use NcAppTooling\Ai\Core\AiSource;
use NcAppTooling\Ai\Core\ClaudeSource;

/** Fälle aus AiExtractionServiceTest von VertragsWerk (Claude-Zweig). */
class ClaudeSourceTest extends SourceTestCase {

	protected function newSource(): AiSource {
		return new ClaudeSource($this->clientService, $this->settings, $this->validator);
	}

	protected function provider(): string {
		return 'claude';
	}

	protected function okBody(): array {
		return self::ok();
	}

	private static function ok(string $text = '{"name":"a"}'): array {
		return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
	}

	public function testReturnsTheTextAsDoneResult(): void {
		$this->configure('claude', 'sk-ant', '', 'claude-sonnet-5-5');
		$this->respond(self::ok('{"name":"Mobilfunk"}'));

		$result = $this->run_();

		$this->assertTrue($result->isDone());
		$this->assertSame('{"name":"Mobilfunk"}', $result->text);
		$this->assertSame('https://api.anthropic.com/v1/messages', $this->sentUri);
	}

	public function testBuildsTheRequestFromTheAiRequest(): void {
		$this->configure('claude', 'sk-ant', '', 'claude-sonnet-5-5');
		$this->respond(self::ok());

		$this->run_(new AiRequest('SYSTEM', 'Nutzertext', maxTokens: 4000));

		$body = $this->sentBody();
		$this->assertSame('claude-sonnet-5-5', $body['model']);
		$this->assertSame('SYSTEM', $body['system']);
		$this->assertSame(4000, $body['max_tokens']);
		$this->assertSame([['role' => 'user', 'content' => 'Nutzertext']], $body['messages']);
		$this->assertSame('2023-06-01', $this->sent['headers']['anthropic-version']);
		$this->assertSame('application/json', $this->sent['headers']['Content-Type']);
	}

	public function testDocumentBecomesVisionPartWithCompanionText(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond(self::ok());

		$this->run_(new AiRequest('SYSTEM', '', documentBase64: 'QUJD', documentPrompt: 'Lies das Dokument.'));

		$this->assertSame([
			['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => 'QUJD']],
			['type' => 'text', 'text' => 'Lies das Dokument.'],
		], $this->sentBody()['messages'][0]['content']);
	}

	public function testDocumentWithoutPromptSendsNoCompanionText(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond(self::ok());

		$this->run_(new AiRequest('SYSTEM', '', documentBase64: 'QUJD'));

		$this->assertSame([
			['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => 'QUJD']],
		], $this->sentBody()['messages'][0]['content']);
	}

	public function testWithoutKeySendsNoApiKeyHeaderAndAllowsLan(): void {
		$this->configure('claude', '', self::LAN_URL);
		$this->respond(self::ok());

		$this->run_();

		$this->assertArrayNotHasKey('x-api-key', $this->sent['headers']);
		$this->assertTrue($this->sent['nextcloud']['allow_local_address'] ?? false);
		$this->assertFalse($this->sent['allow_redirects'] ?? true);
	}

	public function testWithKeySendsApiKeyHeaderAndKeepsLocalAddressBlocked(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond(self::ok());

		$this->run_();

		$this->assertSame('sk-ant', $this->sent['headers']['x-api-key']);
		$this->assertArrayNotHasKey('nextcloud', $this->sent);
		$this->assertArrayNotHasKey('allow_redirects', $this->sent);
	}

	public function testTrailingSlashOfTheUrlIsRemoved(): void {
		$this->configure('claude', 'k', 'https://203.0.113.10/');
		$this->respond(self::ok());

		$this->run_();

		$this->assertSame('https://203.0.113.10/v1/messages', $this->sentUri);
	}

	public function testHostnameResolvingToLanAllowsLocalAddress(): void {
		$this->configure('claude', '', 'http://localhost:1234/v1', 'm', ['127.0.0.1']);
		$this->respond(self::ok());

		$this->run_();

		$this->assertTrue($this->sent['nextcloud']['allow_local_address'] ?? false);
	}

	public function testCustomPublicServerKeepsLocalAddressBlocked(): void {
		$this->configure('claude', 'sk', 'https://203.0.113.10/v1');
		$this->respond(self::ok());

		$this->run_();

		$this->assertArrayNotHasKey('nextcloud', $this->sent);
	}

	public function testRequestLeavesRoomForThinkingAndWaitsLonger(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond(self::ok());

		$this->run_();

		$this->assertGreaterThanOrEqual(16000, $this->sentBody()['max_tokens']);
		$this->assertFalse($this->sent['http_errors'] ?? true, 'Fehlerantworten müssen auswertbar ankommen');
		$this->assertSame(120, $this->sent['timeout']);
	}

	public function testThinkingBlockBeforeTheAnswerIsSkipped(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond(['stop_reason' => 'end_turn', 'content' => [
			['type' => 'thinking', 'thinking' => '', 'signature' => 'x'],
			['type' => 'text', 'text' => 'ANTWORT'],
		]]);

		$this->assertSame('ANTWORT', $this->run_()->text);
	}

	public function testUnknownModelIsNamedAsSuch(): void {
		$this->configure('claude', 'sk-ant', '', 'claude-sonnet-4-5-20250514');
		$this->respond(['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'model: claude-sonnet-4-5-20250514']], 404);

		$error = $this->failure();

		$this->assertSame(AiException::MODEL_UNKNOWN, $error->reason);
		$this->assertSame('claude-sonnet-4-5-20250514', $error->model);
	}

	public function testRefusalIsNamedAsSuch(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond(['stop_reason' => 'refusal', 'content' => [], 'stop_details' => ['type' => 'refusal', 'category' => null]]);

		$this->assertSame(AiException::REFUSED, $this->failure()->reason);
	}

	public function testCutOffAnswerIsNamedAsSuch(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond(['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"name":"Mobil']]]);

		$this->assertSame(AiException::TRUNCATED, $this->failure()->reason);
	}

	public function testOtherApiErrorsKeepTheProviderMessage(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401);

		$error = $this->failure();

		$this->assertSame(AiException::PROVIDER_ERROR, $error->reason);
		$this->assertStringContainsString('invalid x-api-key', $error->getMessage());
	}

	public function testHtmlErrorPageFromAProxyIsAProviderError(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond('<html>Bad Gateway</html>', 502);

		$error = $this->failure();

		$this->assertSame(AiException::PROVIDER_ERROR, $error->reason);
		$this->assertSame('HTTP 502', $error->getMessage());
	}

	public function testNotFoundWithoutModelErrorIsNoModelHint(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond('<html>Not Found</html>', 404);

		$this->assertSame(AiException::PROVIDER_ERROR, $this->failure()->reason);
	}

	public function testResponseWithoutTextBlockIsAProviderError(): void {
		$this->configure('claude', 'sk-ant');
		$this->respond(['stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => 'x']]]);

		$this->assertSame(AiException::PROVIDER_ERROR, $this->failure()->reason);
	}
}
