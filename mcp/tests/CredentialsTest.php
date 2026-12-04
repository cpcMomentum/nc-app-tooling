<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests;

use NcAppTooling\Mcp\Core\AuthenticatedCaller;
use NcAppTooling\Mcp\Core\BearerAuthenticator;
use NcAppTooling\Mcp\Core\JsonRpcDispatcher;
use NcAppTooling\Mcp\Core\McpApp;
use NcAppTooling\Mcp\Core\McpAuthException;
use NcAppTooling\Mcp\Core\McpDiagnosis;
use NcAppTooling\Mcp\Core\McpKeyStore;
use NcAppTooling\Mcp\Core\McpRateLimiter;
use NcAppTooling\Mcp\Core\McpResponse;
use NcAppTooling\Mcp\Core\McpSettings;
use NcAppTooling\Mcp\Core\ResolvedKey;
use NcAppTooling\Mcp\Core\SchemaValidator;
use NcAppTooling\Mcp\Core\TokenValidator;
use NcAppTooling\Mcp\Core\ToolRegistry;
use NcAppTooling\Mcp\Tests\TestApp\EchoTool;
use NcAppTooling\Mcp\Tests\TestApp\TestCredentialsApp;
use NcAppTooling\Mcp\Tests\TestApp\TestMcpApp;
use NcAppTooling\Mcp\Tests\TestApp\TestToolProvider;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\Bruteforce\MaxDelayReached;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/** Optionale App-Schlüssel: Zweig im BearerAuthenticator, Schalter, Diagnose und Nur-Lesen im Dispatcher. */
class CredentialsTest extends TestCase {

	private const RESOURCE = 'https://cloud.example/apps/testapp/mcp';
	private const CLIENT = 'claude-client';
	private const KEY = 'tk_secret';
	private const ADDRESS = '203.0.113.9';
	private const ACTION = 'testapp_mcp_key';

	private TestCredentialsApp $app;
	private TokenValidator $validator;
	private bool $userEnabled = true;
	private bool $appEnabledForUser = true;
	private bool $userExists = true;
	/** @var array<string, mixed> */
	private array $cache = [];
	/** @var list<string> */
	private array $warnungen = [];
	/** @var array<string, array<string, string>> */
	private array $config = [];
	/** @var array<string, ResolvedKey> Token => Schlüssel, so antwortet der Schlüsselspeicher */
	private array $keys = [];
	/** @var list<string> gesperrte Zugriffe (clientId) */
	private array $blocked = [];
	/** @var list<AuthenticatedCaller> */
	private array $used = [];
	private int $resolveCalls = 0;
	private bool $throttleMax = false;
	/** @var list<array{string, string}> */
	private array $delays = [];
	/** @var list<array{string, string}> */
	private array $attempts = [];

	protected function setUp(): void {
		$this->app = new TestCredentialsApp();
		$this->keys[self::KEY] = new ResolvedKey('anna', 'k1', false);
		$this->validator = $this->createStub(TokenValidator::class);
	}

	/** Schlüssel gehen nie durch oidc. */
	private function noOidc(): void {
		$this->validator = $this->createMock(TokenValidator::class);
		$this->validator->expects($this->never())->method('userIdFor');
	}

	public function testValidKeyYieldsTheCallerWithViaAndReadOnly(): void {
		$this->noOidc();
		$this->keys['tk_ro'] = new ResolvedKey('bert', 'k2', true);

		$caller = $this->authenticator()->authenticate('Bearer ' . self::KEY);
		$this->assertSame('anna', $caller->userId);
		$this->assertSame('key:k1', $caller->clientId);
		$this->assertSame('key', $caller->via);
		$this->assertFalse($caller->readOnly);
		$this->assertSame('k1', $caller->keyId);
		$this->assertSame([[self::ADDRESS, self::ACTION]], $this->delays);
		$this->assertSame([], $this->attempts);

		$readOnly = $this->authenticator()->authenticate('Bearer tk_ro');
		$this->assertSame('key:k2', $readOnly->clientId);
		$this->assertTrue($readOnly->readOnly);
		$this->assertSame('k2', $readOnly->keyId);
	}

	public function testUnknownKeyIs401RegistersAnAttemptAndLeavesNoCacheEntry(): void {
		$this->noOidc();

		$this->assertRejected(401, fn () => $this->authenticator()->authenticate('Bearer tk_unknown'));

		$this->assertSame([[self::ACTION, self::ADDRESS]], $this->attempts);
		$this->assertSame([], $this->cache);
		$this->assertContains('warning: Schluessel ungueltig', $this->warnungen);
		$this->assertSame([], $this->used);
	}

	public function testExpiredKeyIs401WithoutRegisteringAnAttempt(): void {
		$this->noOidc();
		$this->keys['tk_old'] = new ResolvedKey('anna', 'k9', false, true);

		$this->assertRejected(401, fn () => $this->authenticator()->authenticate('Bearer tk_old'));

		$this->assertSame([], $this->attempts);
		$this->assertSame([], $this->used);
		$this->assertContains('warning: Schluessel abgelaufen', $this->warnungen);
	}

	public function testMaxDelayOfTheThrottlerIs429WithoutLookingTheKeyUp(): void {
		$this->noOidc();
		$this->throttleMax = true;

		$this->assertRejected(429, fn () => $this->authenticator()->authenticate('Bearer ' . self::KEY));

		$this->assertSame(0, $this->resolveCalls);
		$this->assertSame([], $this->attempts);
		$this->assertContains('warning: zu viele Fehlversuche', $this->warnungen);
	}

	public function testKeysOfUsersTheWebUiWouldTurnAwayAre401(): void {
		$this->noOidc();
		foreach (['userExists', 'userEnabled', 'appEnabledForUser'] as $flag) {
			$this->userExists = $this->userEnabled = $this->appEnabledForUser = true;
			$this->{$flag} = false;

			$this->assertRejected(401, fn () => $this->authenticator()->authenticate('Bearer ' . self::KEY), $flag);
		}
		$this->assertSame([], $this->used);
	}

	public function testKeyOfRefusedUserIs403(): void {
		$this->noOidc();
		$this->app->refused = ['anna' => 'keine Rolle'];

		$this->assertRejected(403, fn () => $this->authenticator()->authenticate('Bearer ' . self::KEY));
		$this->assertSame([], $this->used);
	}

	public function testBlockedKeyIs403AndUsedIsNotCalled(): void {
		$this->noOidc();
		$this->blocked = ['key:k1'];

		$this->assertRejected(403, fn () => $this->authenticator()->authenticate('Bearer ' . self::KEY));
		$this->assertSame([], $this->used);
		$this->assertContains('warning: Zugriff gesperrt', $this->warnungen);
	}

	public function testBlockedOauthCallerIs403(): void {
		$this->validator->method('userIdFor')->willReturn('anna');
		$this->blocked = [self::CLIENT];

		$this->assertRejected(403, fn () => $this->authenticator()->authenticate('Bearer ' . $this->jwt()));
		$this->assertSame([], $this->used);
	}

	public function testUsedIsCalledOnceOnSuccessForBothWays(): void {
		$this->validator->method('userIdFor')->willReturn('anna');

		$this->authenticator()->authenticate('Bearer ' . self::KEY);
		$this->assertCount(1, $this->used);
		$this->assertSame('key', $this->used[0]->via);

		$this->authenticator()->authenticate('Bearer ' . $this->jwt());
		$this->assertCount(2, $this->used);
		$this->assertSame('oauth', $this->used[1]->via);
		$this->assertSame(self::CLIENT, $this->used[1]->clientId);
	}

	public function testNonKeyJwtStillGoesTheOidcPath(): void {
		$this->validator->method('userIdFor')->willReturn(null);
		$authenticator = $this->authenticator();

		$this->assertRejected(401, fn () => $authenticator->authenticate('Bearer ' . $this->jwt()));
		$this->assertContains('warning: Token ungueltig oder fremd', $this->warnungen);
		$this->assertRejected(401, fn () => $authenticator->authenticate('Bearer not-a-jwt'));
	}

	public function testAppWithoutCredentialsRejectsAKeyLookingTokenAsBefore(): void {
		$plain = new TestMcpApp();
		$store = $this->createMock(McpKeyStore::class);
		$store->expects($this->never())->method($this->anything());
		$throttler = $this->createMock(IThrottler::class);
		$throttler->expects($this->never())->method($this->anything());

		$this->assertRejected(401, fn () => $this->authenticator($plain, $store, $throttler)->authenticate('Bearer ' . self::KEY));
		$this->assertSame([], $this->cache);
	}

	/**
	 * Ein oauth-Token auf einer App mit Schlüsseln durchläuft alle oidc-Prüfungen; der Speicher sieht nichts.
	 *
	 * @return array<string, array{array<string, mixed>, string|null}>
	 */
	public static function invalidOauthClaims(): array {
		return [
			'wrong client' => [['client_id' => 'other-client'], 'anna'],
			'wrong audience' => [['aud' => 'https://elsewhere.example/mcp'], 'anna'],
			'expired' => [['exp' => 1_799_999_000], 'anna'],
			'missing openid scope' => [['scope' => 'profile'], 'anna'],
			'sub differs from the validated user' => [['sub' => 'bert'], 'anna'],
			'oidc rejects the token' => [[], null],
		];
	}

	/**
	 * @param array<string, mixed> $override
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalidOauthClaims')]
	public function testOauthJwtOnACredentialsAppStillRunsAllOidcChecks(array $override, ?string $validatedUser): void {
		$this->validator->method('userIdFor')->willReturn($validatedUser);

		$this->assertRejected(401, fn () => $this->authenticator()->authenticate('Bearer ' . $this->jwt($override)));

		$this->assertSame([], $this->used);
		$this->assertSame(0, $this->resolveCalls);
		$this->assertSame([], $this->delays);
	}

	public function testSettingsAreEnabledWithoutClientsOnlyForACredentialsApp(): void {
		$this->config['testapp'] = ['mcp_enabled' => 'yes', 'mcp_resource_url' => self::RESOURCE];

		$this->assertTrue((new McpSettings($this->appConfig(), $this->app))->isEnabled());
		$this->assertFalse((new McpSettings($this->appConfig(), new TestMcpApp()))->isEnabled());

		$this->config['testapp']['mcp_resource_url'] = '';
		$this->assertFalse((new McpSettings($this->appConfig(), $this->app))->isEnabled());
	}

	public function testDiagnosisSkipsOidcAndClientsForACredentialsApp(): void {
		$this->config['testapp'] = ['mcp_enabled' => 'yes'];
		$this->config['oidc'] = ['refresh_expire_time' => 'never'];

		$credentials = array_keys($this->diagnosis($this->app)->problems());
		$plain = array_keys($this->diagnosis(new TestMcpApp())->problems());

		$this->assertNotContains(McpDiagnosis::NO_OIDC, $credentials);
		$this->assertNotContains(McpDiagnosis::NO_CLIENTS, $credentials);
		$this->assertContains(McpDiagnosis::NO_RESOURCE_URL, $credentials);
		$this->assertContains(McpDiagnosis::NO_OIDC, $plain);
		$this->assertContains(McpDiagnosis::NO_CLIENTS, $plain);
	}

	public function testShortRefreshIsReportedForACredentialsAppOnlyWhenOauthIsInUse(): void {
		$this->config['testapp'] = ['mcp_enabled' => 'yes', 'mcp_resource_url' => self::RESOURCE];
		$this->config['oidc'] = ['refresh_expire_time' => '900'];

		$this->assertArrayNotHasKey(McpDiagnosis::SHORT_REFRESH, $this->diagnosis($this->app)->problems(), 'ohne oidc');
		$this->assertArrayNotHasKey(McpDiagnosis::SHORT_REFRESH, $this->diagnosis($this->app, true)->problems(), 'oidc ohne Clients');

		$this->config['testapp']['mcp_allowed_clients'] = 'claude';
		$this->assertArrayNotHasKey(McpDiagnosis::SHORT_REFRESH, $this->diagnosis($this->app)->problems(), 'Clients ohne oidc');
		$this->assertSame(['900'], $this->diagnosis($this->app, true)->problems()[McpDiagnosis::SHORT_REFRESH] ?? null, 'OAuth in Gebrauch');

		unset($this->config['testapp']['mcp_allowed_clients']);
		$this->assertSame(['900'], $this->diagnosis(new TestMcpApp())->problems()[McpDiagnosis::SHORT_REFRESH] ?? null, 'App ohne Schlüssel');
	}

	public function testReadOnlyCallerSeesOnlyReadOnlyTools(): void {
		$dispatcher = $this->dispatcher(new EchoTool('reader', true), new EchoTool('writer', false));
		$readOnly = new AuthenticatedCaller('anna', 'key:k2', 'key', true);

		$names = $this->toolNames($dispatcher, $readOnly);
		$this->assertSame(['reader'], $names);

		$full = new AuthenticatedCaller('anna', 'key:k1', 'key', false);
		$this->assertSame(['reader', 'writer'], $this->toolNames($dispatcher, $full));
	}

	public function testReadOnlyCallerGetsAToolErrorForWriteToolsWithoutTouchingTheLimiter(): void {
		$writer = new EchoTool('writer', false);
		$limiter = $this->createMock(McpRateLimiter::class);
		$limiter->expects($this->never())->method('allowRead');
		$dispatcher = $this->dispatcher($writer, null, $limiter);
		$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'writer', 'arguments' => (object)[]]]);

		$response = $dispatcher->dispatch($body, ['protocolVersion' => '2025-11-25', 'method' => '', 'name' => ''], new AuthenticatedCaller('anna', 'key:k2', 'key', true));

		$this->assertSame(200, $response->status);
		$result = $this->resultOf($response);
		$this->assertTrue($result['isError']);
		$this->assertStringContainsString('read-only', $result['content'][0]['text']);
		$this->assertSame([], $writer->calls);
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function notProvablyReadOnly(): array {
		return [
			'no annotations' => [[]],
			'readOnlyHint as string' => [['readOnlyHint' => 'true']],
			'readOnlyHint as 1' => [['readOnlyHint' => 1]],
			'readOnlyHint false' => [['readOnlyHint' => false]],
		];
	}

	/**
	 * @param array<string, mixed> $annotations
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('notProvablyReadOnly')]
	public function testReadOnlyFailsClosedForToolsWithoutAStrictReadOnlyHint(array $annotations): void {
		$tool = new EchoTool('odd', true, $annotations);
		$readOnly = new AuthenticatedCaller('anna', 'key:k2', 'key', true, 'k2');
		$dispatcher = $this->dispatcher($tool, new EchoTool('reader', true));

		$this->assertSame(['reader'], $this->toolNames($dispatcher, $readOnly));

		$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'odd', 'arguments' => (object)[]]]);
		$result = $this->resultOf($dispatcher->dispatch($body, ['protocolVersion' => '2025-11-25', 'method' => '', 'name' => ''], $readOnly));
		$this->assertTrue($result['isError']);
		$this->assertSame([], $tool->calls);
	}

	public function testUnknownToolForAReadOnlyCallerIsStillInvalidParams(): void {
		$dispatcher = $this->dispatcher(new EchoTool('reader', true));
		$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'nope', 'arguments' => (object)[]]]);

		$response = $dispatcher->dispatch($body, ['protocolVersion' => '2025-11-25', 'method' => '', 'name' => ''], new AuthenticatedCaller('anna', 'key:k2', 'key', true, 'k2'));

		$this->assertSame(-32602, $response->body['error']['code']);
	}

	public function testWritableCallerCanCallWriteTools(): void {
		$writer = new EchoTool('writer', false);
		$dispatcher = $this->dispatcher($writer);
		$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'writer', 'arguments' => (object)[]]]);

		$dispatcher->dispatch($body, ['protocolVersion' => '2025-11-25', 'method' => '', 'name' => ''], new AuthenticatedCaller('anna', 'key:k1', 'key', false));

		$this->assertCount(1, $writer->calls);
	}

	/**
	 * @return list<string>
	 */
	private function toolNames(JsonRpcDispatcher $dispatcher, AuthenticatedCaller $caller): array {
		$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object)[]]);
		$response = $dispatcher->dispatch($body, ['protocolVersion' => '2025-11-25', 'method' => '', 'name' => ''], $caller);

		return array_map(fn (array $tool): string => $tool['name'], $this->resultOf($response)['tools']);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function resultOf(McpResponse $response): array {
		$this->assertSame(200, $response->status);

		return json_decode((string)json_encode($response->body['result']), true);
	}

	private function dispatcher(EchoTool $first, ?EchoTool $second = null, ?McpRateLimiter $limiter = null): JsonRpcDispatcher {
		if ($limiter === null) {
			$limiter = $this->createStub(McpRateLimiter::class);
			$limiter->method('allowRead')->willReturn(true);
		}
		$appManager = $this->createStub(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('1.2.3');

		return new JsonRpcDispatcher(
			new ToolRegistry(new TestToolProvider(...array_filter([$first, $second]))),
			new SchemaValidator(),
			$limiter,
			$appManager,
			new TestMcpApp(),
		);
	}

	private function diagnosis(McpApp $app, bool $oidc = false): McpDiagnosis {
		$validator = $this->createStub(TokenValidator::class);
		$validator->method('isAvailable')->willReturn($oidc);
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('\OC\Memcache\Redis');
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturn(true);

		return new McpDiagnosis(new McpSettings($this->appConfig(), $app), $app, $validator, $this->appConfig(), $config, $apps);
	}

	private function appConfig(): IAppConfig {
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->config[$app][$key] ?? $default);

		return $appConfig;
	}

	private function authenticator(?McpApp $app = null, ?McpKeyStore $store = null, ?IThrottler $throttler = null): BearerAuthenticator {
		$settings = $this->createStub(McpSettings::class);
		$settings->method('isEnabled')->willReturn(true);
		$settings->method('resourceUrl')->willReturn(self::RESOURCE);
		$settings->method('allowedClients')->willReturn([self::CLIENT]);

		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/prm');
		$cache = $this->createStub(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => $this->cache[$key] ?? null);
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value): bool {
			$this->cache[$key] = $value;

			return true;
		});
		$factory = $this->createStub(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);
		$user = $this->createStub(IUser::class);
		$user->method('isEnabled')->willReturnCallback(fn (): bool => $this->userEnabled);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturnCallback(fn (): ?IUser => $this->userExists ? $user : null);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturnCallback(fn (): bool => $this->appEnabledForUser);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);

		$logger = new class($this->warnungen) extends AbstractLogger {
			/** @param list<string> $warnungen */
			public function __construct(private array &$warnungen) {
			}

			public function log($level, \Stringable|string $message, array $context = []): void {
				$this->warnungen[] = $level . ': ' . ($context['grund'] ?? '');
			}
		};

		$store ??= $this->store();
		$throttler ??= $this->throttler();
		$request = $this->createStub(IRequest::class);
		$request->method('getRemoteAddress')->willReturn(self::ADDRESS);

		return new BearerAuthenticator($settings, $this->validator, $app ?? $this->app, $urls, $users, $apps, $time, $factory, $logger, $store, $request, $throttler);
	}

	private function store(): McpKeyStore {
		$store = $this->createStub(McpKeyStore::class);
		$store->method('isKey')->willReturnCallback(static fn (string $token): bool => str_starts_with($token, 'tk_'));
		$store->method('resolve')->willReturnCallback(function (string $token): ?ResolvedKey {
			$this->resolveCalls++;

			return $this->keys[$token] ?? null;
		});
		$store->method('blockedReason')->willReturnCallback(fn (AuthenticatedCaller $caller): ?string => in_array($caller->clientId, $this->blocked, true) ? 'Zugriff gesperrt' : null);
		$store->method('used')->willReturnCallback(function (AuthenticatedCaller $caller): void {
			$this->used[] = $caller;
		});

		return $store;
	}

	private function throttler(): IThrottler {
		$throttler = $this->createStub(IThrottler::class);
		$throttler->method('sleepDelayOrThrowOnMax')->willReturnCallback(function (string $ip, string $action = ''): int {
			$this->delays[] = [$ip, $action];
			if ($this->throttleMax) {
				throw new MaxDelayReached();
			}

			return 0;
		});
		$throttler->method('registerAttempt')->willReturnCallback(function (string $action, string $ip): void {
			$this->attempts[] = [$action, $ip];
		});

		return $throttler;
	}

	/**
	 * @param array<string, mixed> $override
	 */
	private function jwt(array $override = []): string {
		$encode = static fn (array $part): string => rtrim(strtr(base64_encode((string)json_encode($part)), '+/', '-_'), '=');
		$claims = $override + ['sub' => 'anna', 'aud' => self::RESOURCE, 'client_id' => self::CLIENT, 'scope' => 'openid', 'exp' => 1_800_000_900];

		return $encode(['typ' => 'at+jwt', 'alg' => 'RS256']) . '.' . $encode($claims) . '.signature';
	}

	private function assertRejected(int $status, callable $call, string $label = ''): void {
		try {
			$call();
			$this->fail('Erwartet: ' . $status . ' ' . $label);
		} catch (McpAuthException $e) {
			$this->assertSame($status, $e->status, $label);
			if ($status === 401) {
				$this->assertStringContainsString('error="invalid_token"', (string)$e->challenge, $label);
			}
		}
	}
}
