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
use NcAppTooling\Ai\Core\OpenAiCompatibleSource;

/** Fälle aus AiExtractionServiceTest von VertragsWerk (OpenAI-kompatibler Zweig). */
class OpenAiCompatibleSourceTest extends SourceTestCase {

	protected function newSource(): AiSource {
		return new OpenAiCompatibleSource($this->clientService, $this->settings, $this->validator);
	}

	private static function ok(string $text = '{"name":"a"}'): array {
		return ['choices' => [['message' => ['content' => $text]]]];
	}

	public function testReturnsTheContentAsDoneResult(): void {
		$this->configure('openai_compatible', 'sk-test', '', 'gpt-6-luna');
		$this->respond(self::ok('{"name":"Mobilfunk"}'));

		$result = $this->run_();

		$this->assertTrue($result->isDone());
		$this->assertSame('{"name":"Mobilfunk"}', $result->text);
		$this->assertSame('https://api.openai.com/v1/chat/completions', $this->sentUri);
	}

	public function testBuildsTheRequestFromTheAiRequest(): void {
		$this->configure('openai_compatible', 'sk-test', '', 'gpt-6-luna');
		$this->respond(self::ok());

		$this->run_(new AiRequest('SYSTEM', 'Nutzertext', maxTokens: 16000));

		$this->assertSame([
			'model' => 'gpt-6-luna',
			'max_completion_tokens' => 16000,
			'messages' => [
				['role' => 'system', 'content' => 'SYSTEM'],
				['role' => 'user', 'content' => 'Nutzertext'],
			],
		], $this->sentBody());
	}

	public function testOpenAiHostIsDetectedCaseInsensitively(): void {
		$this->configure('openai_compatible', 'sk-test', 'https://API.OpenAI.com/v1/');
		$this->respond(self::ok());

		$this->run_(new AiRequest('SYSTEM', 'Text', maxTokens: 9000));

		$this->assertSame(9000, $this->sentBody()['max_completion_tokens']);
		$this->assertArrayNotHasKey('max_tokens', $this->sentBody());
	}

	/** @return array<string, array{string, string}> */
	public static function hosts(): array {
		return [
			'EU-Endpunkt' => ['https://eu.api.openai.com/v1', 'max_completion_tokens'],
			'mit Port' => ['https://api.openai.com:443/v1', 'max_completion_tokens'],
			'mit Punkt am Ende' => ['https://api.openai.com./v1', 'max_completion_tokens'],
			'fremde Domain mit gleichem Anfang' => ['https://api.openai.com.evil.example/v1', 'max_tokens'],
			'Proxy mit Host im Pfad' => ['https://proxy.example/api.openai.com/v1', 'max_tokens'],
			'Host als Nutzername' => ['https://api.openai.com@evil.example/v1', 'max_tokens'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('hosts')]
	public function testTokenFieldDependsOnTheHost(string $url, string $expected): void {
		$this->configure('openai_compatible', 'sk-test', $url);
		$this->respond(self::ok());

		$this->run_();

		$this->assertArrayHasKey($expected, $this->sentBody());
		$other = $expected === 'max_tokens' ? 'max_completion_tokens' : 'max_tokens';
		$this->assertArrayNotHasKey($other, $this->sentBody());
	}

	public function testLocalServerKeepsFixedMaxTokens(): void {
		$this->configure('openai_compatible', '', self::LAN_URL, 'llama3');
		$this->respond(self::ok());

		// maxTokens der Anfrage gilt hier nicht: lokale Server lehnen große Werte ab.
		$this->run_(new AiRequest('SYSTEM', 'Nutzertext', maxTokens: 16000));

		$this->assertSame([
			'model' => 'llama3',
			'max_tokens' => 2048,
			'messages' => [
				['role' => 'system', 'content' => 'SYSTEM'],
				['role' => 'user', 'content' => 'Nutzertext'],
			],
		], $this->sentBody());
	}

	protected function provider(): string {
		return 'openai_compatible';
	}

	protected function okBody(): array {
		return self::ok();
	}

	public function testDocumentBecomesImageUrlPartWithCompanionText(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond(self::ok());

		$this->run_(new AiRequest('SYSTEM', '', documentBase64: 'QUJD', documentPrompt: 'Lies das Dokument.'));

		$this->assertSame([
			['type' => 'image_url', 'image_url' => ['url' => 'data:application/pdf;base64,QUJD']],
			['type' => 'text', 'text' => 'Lies das Dokument.'],
		], $this->sentBody()['messages'][1]['content']);
	}

	public function testDocumentWithoutPromptSendsNoCompanionText(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond(self::ok());

		$this->run_(new AiRequest('SYSTEM', '', documentBase64: 'QUJD'));

		$this->assertSame([
			['type' => 'image_url', 'image_url' => ['url' => 'data:application/pdf;base64,QUJD']],
		], $this->sentBody()['messages'][1]['content']);
	}

	public function testJsonOnlyRequestsJsonObjectFormat(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond(self::ok());

		$this->run_(new AiRequest('SYSTEM', 'Text', jsonOnly: true));

		$this->assertSame(['type' => 'json_object'], $this->sentBody()['response_format']);
	}

	public function testWithoutJsonOnlySendsNoResponseFormat(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond(self::ok());

		$this->run_(new AiRequest('SYSTEM', 'Text'));

		$this->assertArrayNotHasKey('response_format', $this->sentBody());
	}

	public function testPathAndTimeout(): void {
		$this->configure('openai_compatible', 'sk-test', 'https://api.openai.com/v1');
		$this->respond(self::ok());

		$this->run_();

		$this->assertArrayNotHasKey('max_tokens', $this->sentBody());
		$this->assertFalse($this->sent['http_errors'] ?? true, 'Fehlerantworten müssen auswertbar ankommen');
		$this->assertSame(120, $this->sent['timeout']);
		$this->assertArrayNotHasKey('nextcloud', $this->sent);
	}

	public function testLanServerAllowsLocalAddressWithoutRedirects(): void {
		$this->configure('openai_compatible', '', self::LAN_URL);
		$this->respond(self::ok());

		$this->run_();

		$this->assertTrue($this->sent['nextcloud']['allow_local_address'] ?? false);
		$this->assertFalse($this->sent['allow_redirects'] ?? true);
		$this->assertSame(self::LAN_URL . '/chat/completions', $this->sentUri);
	}

	public function testHostnameResolvingToLanAllowsLocalAddress(): void {
		$this->configure('openai_compatible', '', 'http://localhost:1234/v1', 'm', ['127.0.0.1']);
		$this->respond(self::ok());

		$this->run_();

		$this->assertTrue($this->sent['nextcloud']['allow_local_address'] ?? false);
	}

	public function testCustomPublicServerKeepsLocalAddressBlocked(): void {
		$this->configure('openai_compatible', 'sk-test', 'https://203.0.113.10/v1');
		$this->respond(self::ok());

		$this->run_();

		$this->assertArrayNotHasKey('nextcloud', $this->sent);
		$this->assertArrayNotHasKey('allow_redirects', $this->sent);
	}

	public function testWithoutKeySendsNoAuthorization(): void {
		$this->configure('openai_compatible', '', self::LAN_URL);
		$this->respond(self::ok());

		$this->run_();

		$this->assertArrayNotHasKey('Authorization', $this->sent['headers']);
	}

	public function testWithKeySendsBearer(): void {
		$this->configure('openai_compatible', 'sk-test', self::LAN_URL);
		$this->respond(self::ok());

		$this->run_();

		$this->assertSame('Bearer sk-test', $this->sent['headers']['Authorization']);
	}

	public function testMissingContentIsAProviderError(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond(['error' => 'x']);

		$this->assertSame(AiException::PROVIDER_ERROR, $this->failure()->reason);
	}

	public function testUnknownModelOnOpenAiIsNamedAsSuch(): void {
		$this->configure('openai_compatible', 'sk-test', '', 'gpt-9');
		$this->respond(['error' => ['message' => 'The model `gpt-9` does not exist', 'type' => 'invalid_request_error', 'param' => null, 'code' => 'model_not_found']], 404);

		$error = $this->failure();

		$this->assertSame(AiException::MODEL_UNKNOWN, $error->reason);
		$this->assertSame('gpt-9', $error->model);
	}

	public function testUnknownModelOnOllamaIsNamedAsSuch(): void {
		$this->configure('openai_compatible', '', self::LAN_URL, 'llama9');
		$this->respond(['error' => ['message' => "model 'llama9' not found", 'type' => 'not_found_error', 'param' => null, 'code' => null]], 404);

		$error = $this->failure();

		$this->assertSame(AiException::MODEL_UNKNOWN, $error->reason);
		$this->assertSame('llama9', $error->model);
	}

	public function testNotFoundWithoutModelErrorIsNoModelHint(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond('<html>Not Found</html>', 404);

		$error = $this->failure();

		$this->assertSame(AiException::PROVIDER_ERROR, $error->reason);
		$this->assertSame('HTTP 404', $error->getMessage());
	}

	public function testOtherApiErrorsKeepTheProviderMessage(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond(['error' => ['message' => 'Incorrect API key provided', 'type' => 'invalid_request_error', 'code' => 'invalid_api_key']], 401);

		$error = $this->failure();

		$this->assertSame(AiException::PROVIDER_ERROR, $error->reason);
		$this->assertStringContainsString('Incorrect API key provided', $error->getMessage());
	}

	public function testErrorAsPlainStringKeepsNoUrl(): void {
		$this->configure('openai_compatible', '', self::LAN_URL);
		$this->respond(['error' => 'the model failed to generate a response'], 500);

		$error = $this->failure();

		$this->assertSame(AiException::PROVIDER_ERROR, $error->reason);
		$this->assertSame('HTTP 500', $error->getMessage());
		$this->assertStringNotContainsString('192.168', $error->getMessage());
	}

	public function testHtmlErrorPageFromAProxyIsAProviderError(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond('<html>Bad Gateway</html>', 502);

		$this->assertSame('HTTP 502', $this->failure()->getMessage());
	}

	public function testFinishReasonLengthIsTruncated(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond(['choices' => [['finish_reason' => 'length', 'message' => ['content' => '{"name":"Mob']]]]);

		$this->assertSame(AiException::TRUNCATED, $this->failure()->reason);
	}

	public function testFinishReasonContentFilterIsRefused(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond(['choices' => [['finish_reason' => 'content_filter', 'message' => ['content' => '']]]]);

		$this->assertSame(AiException::REFUSED, $this->failure()->reason);
	}

	public function testFinishReasonStopIsFine(): void {
		$this->configure('openai_compatible', 'sk-test');
		$this->respond(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'ok']]]]);

		$this->assertSame('ok', $this->run_()->text);
	}
}
