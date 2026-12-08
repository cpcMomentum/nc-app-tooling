<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Ai\Tests;

use NcAppTooling\Ai\Core\AiSettings;
use PHPUnit\Framework\TestCase;

/** Einstellungen der KI-Anbindung; Fälle aus dem SettingsService von VertragsWerk übernommen. */
class AiSettingsTest extends TestCase {

	use FakeAppConfigTrait;

	private function settings(array $sources = ['own', 'assistant']): AiSettings {
		return new AiSettings($this->fakeConfig(), new TestAiApp($sources));
	}

	private function stub(string $provider, string $key, string $url): AiSettings {
		$this->stored = [
			'testapp/ai_provider' => $provider,
			'testapp/ai_api_key' => $key,
			'testapp/ai_api_url' => $url,
		];
		return $this->settings();
	}

	public function testKeysStayCompatibleWithVertragsWerk(): void {
		$this->assertSame('ai_source', AiSettings::KEY_SOURCE);
		$this->assertSame('ai_provider', AiSettings::KEY_PROVIDER);
		$this->assertSame('ai_api_url', AiSettings::KEY_API_URL);
		$this->assertSame('ai_api_key', AiSettings::KEY_API_KEY);
		$this->assertSame('ai_model', AiSettings::KEY_MODEL);
	}

	public function testDefaultsMatchVertragsWerk(): void {
		$this->assertSame(['claude' => 'https://api.anthropic.com', 'openai_compatible' => 'https://api.openai.com/v1'], AiSettings::DEFAULT_URLS);
		$this->assertSame(['claude' => 'claude-sonnet-5-5', 'openai_compatible' => 'gpt-6-luna'], AiSettings::DEFAULT_MODELS);
	}

	// --- Quelle ---

	public function testSourceDefaultsToOwn(): void {
		$this->assertSame('own', $this->settings()->source());
	}

	public function testSourceAssistantWhenAllowed(): void {
		$settings = $this->settings();
		$this->assertTrue($settings->setSource('assistant'));
		$this->assertSame('assistant', $settings->source());
		$this->assertSame('assistant', $this->stored['testapp/ai_source']);
	}

	public function testSetSourceRejectsUnknown(): void {
		$settings = $this->settings();
		$this->assertFalse($settings->setSource('cloud'));
		$this->assertFalse($settings->setSource(''));
		$this->assertArrayNotHasKey('testapp/ai_source', $this->stored);
	}

	public function testSetSourceRejectsSourceTheAppDoesNotAllow(): void {
		$settings = $this->settings(['own']);
		$this->assertFalse($settings->setSource('assistant'));
		$this->assertArrayNotHasKey('testapp/ai_source', $this->stored);
	}

	public function testStoredSourceFallsBackToOwnWhenNoLongerAllowed(): void {
		$this->stored['testapp/ai_source'] = 'assistant';
		$this->assertSame('own', $this->settings(['own'])->source());
	}

	public function testSourceFallsBackToFirstAllowedSource(): void {
		$this->assertSame('assistant', $this->settings(['assistant'])->source());
		$this->stored['testapp/ai_source'] = 'own';
		$this->assertSame('assistant', $this->settings(['assistant'])->source());
	}

	public function testSourceIsOwnWhenAppAllowsNothing(): void {
		$this->assertSame('own', $this->settings([])->source());
	}

	public function testStoredGarbageSourceFallsBackToOwn(): void {
		$this->stored['testapp/ai_source'] = 'garbage';
		$this->assertSame('own', $this->settings()->source());
	}

	// --- Anbieter ---

	public function testProviderDefaultsToEmpty(): void {
		$this->assertSame('', $this->settings()->provider());
	}

	public function testSetProviderAcceptsKnownAndEmpty(): void {
		$settings = $this->settings();
		$this->assertTrue($settings->setProvider('claude'));
		$this->assertSame('claude', $settings->provider());
		$this->assertTrue($settings->setProvider('openai_compatible'));
		$this->assertTrue($settings->setProvider(''));
		$this->assertSame('', $settings->provider());
	}

	public function testSetProviderIgnoresUnknown(): void {
		$settings = $this->settings();
		$settings->setProvider('claude');
		$this->assertFalse($settings->setProvider('gemini'));
		$this->assertSame('claude', $settings->provider());
	}

	// --- URL ---

	public function testIsValidApiUrlAcceptsHttps(): void {
		$settings = $this->settings();
		$this->assertTrue($settings->isValidApiUrl('https://api.anthropic.com'));
		$this->assertTrue($settings->isValidApiUrl('https://api.openai.com/v1'));
		$this->assertTrue($settings->isValidApiUrl('https://example.com:8443/path'));
	}

	public function testIsValidApiUrlAcceptsHttpForLocalAndLanHosts(): void {
		$settings = $this->settings();
		foreach ([
			'http://localhost:11434', 'http://127.0.0.1:11434', 'http://[::1]:11434', 'http://ollama.local',
			'http://server.localhost', 'http://192.168.10.63:1234', 'http://10.0.0.5:11434/v1',
			'http://172.16.4.2:1234/v1', 'http://lmstudio:1234/v1', 'http://ki.firma.intern/v1',
		] as $url) {
			$this->assertTrue($settings->isValidApiUrl($url), $url);
		}
	}

	public function testIsValidApiUrlRejectsOtherSchemes(): void {
		$settings = $this->settings();
		foreach (['file:///etc/passwd', 'ftp://example.com', 'javascript:alert(1)', 'gopher://example.com'] as $url) {
			$this->assertFalse($settings->isValidApiUrl($url), $url);
		}
	}

	public function testIsValidApiUrlRejectsMalformed(): void {
		$settings = $this->settings();
		foreach (['not a url', 'http://', ''] as $url) {
			$this->assertFalse($settings->isValidApiUrl($url), $url);
		}
	}

	public function testSetApiUrlSavesValidUrls(): void {
		$settings = $this->settings();
		foreach (['https://api.anthropic.com', 'http://localhost:11434', 'http://192.168.10.63:1234/v1'] as $url) {
			$this->assertTrue($settings->setApiUrl($url));
			$this->assertSame($url, $this->stored['testapp/ai_api_url']);
		}
	}

	public function testSetApiUrlClearsWithEmpty(): void {
		$settings = $this->settings();
		$settings->setApiUrl('http://localhost:11434');
		$this->assertTrue($settings->setApiUrl(''));
		$this->assertSame('', $this->stored['testapp/ai_api_url']);
	}

	public function testSetApiUrlReportsInvalidInsteadOfDroppingSilently(): void {
		$settings = $this->settings();
		$this->assertFalse($settings->setApiUrl('file:///etc/passwd'));
		$this->assertFalse($settings->setApiUrl('not a url'));
		$this->assertArrayNotHasKey('testapp/ai_api_url', $this->stored);
	}

	public function testApiUrlFallsBackToProviderDefault(): void {
		$settings = $this->stub('claude', '', '');
		$this->assertSame('https://api.anthropic.com', $settings->apiUrl());
		$this->assertSame('https://api.openai.com/v1', $this->stub('openai_compatible', '', '')->apiUrl());
		$this->assertSame('', $this->stub('', '', '')->apiUrl());
		$this->assertSame('http://lan/v1', $this->stub('claude', '', 'http://lan/v1')->apiUrl());
	}

	public function testUsesCustomApiUrlFalseWithoutStoredUrl(): void {
		$this->assertFalse($this->stub('openai_compatible', '', '')->usesCustomApiUrl());
	}

	public function testUsesCustomApiUrlFalseForProviderDefault(): void {
		$this->assertFalse($this->stub('openai_compatible', '', 'https://api.openai.com/v1/')->usesCustomApiUrl());
	}

	public function testUsesCustomApiUrlTrueForOwnServer(): void {
		$this->assertTrue($this->stub('openai_compatible', '', 'http://192.168.10.63:1234/v1')->usesCustomApiUrl());
	}

	// --- Schlüssel ---

	public function testApiKeyIsStoredSensitive(): void {
		$settings = $this->settings();
		$settings->setApiKey('sk-secret');
		$this->assertSame('sk-secret', $settings->apiKey());
		$this->assertTrue($this->sensitive['testapp/ai_api_key']);
	}

	public function testApiKeyReadsLegacyPlainValue(): void {
		$this->stored['testapp/ai_api_key'] = 'sk-legacy';
		$this->assertSame('sk-legacy', $this->settings()->apiKey());
	}

	public function testApiKeyDefaultsToEmpty(): void {
		$this->assertSame('', $this->settings()->apiKey());
	}

	// --- Modell ---

	public function testModelFallsBackToProviderDefault(): void {
		$this->assertSame('claude-sonnet-5-5', $this->stub('claude', '', '')->model());
		$this->assertSame('gpt-6-luna', $this->stub('openai_compatible', '', '')->model());
		$this->assertSame('', $this->stub('', '', '')->model());
	}

	public function testStoredModelWins(): void {
		$settings = $this->stub('claude', '', '');
		$settings->setModel('claude-opus-9');
		$this->assertSame('claude-opus-9', $settings->model());
	}

	// --- eingerichtet? ---

	public function testIsOwnConfiguredWithoutKeyForOwnServer(): void {
		$this->assertTrue($this->stub('openai_compatible', '', 'http://192.168.10.63:1234/v1')->isOwnConfigured());
	}

	public function testIsOwnConfiguredRequiresKeyForProviderDefault(): void {
		$this->assertFalse($this->stub('openai_compatible', '', '')->isOwnConfigured());
		$this->assertFalse($this->stub('claude', '', '')->isOwnConfigured());
	}

	public function testIsOwnConfiguredWithKey(): void {
		$this->assertTrue($this->stub('claude', 'sk-test', '')->isOwnConfigured());
	}

	public function testIsOwnConfiguredFalseWithoutProvider(): void {
		$this->assertFalse($this->stub('', '', 'http://192.168.10.63:1234/v1')->isOwnConfigured());
	}
}
