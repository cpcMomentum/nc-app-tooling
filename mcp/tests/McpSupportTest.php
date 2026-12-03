<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests;

use NcAppTooling\Mcp\Core\AuthenticatedCaller;
use NcAppTooling\Mcp\Core\DateArgument;
use NcAppTooling\Mcp\Core\McpAudit;
use NcAppTooling\Mcp\Core\McpDiagnosis;
use NcAppTooling\Mcp\Core\McpRateLimiter;
use NcAppTooling\Mcp\Core\McpSettings;
use NcAppTooling\Mcp\Core\ProtectedResourceMetadata;
use NcAppTooling\Mcp\Core\TokenValidator;
use NcAppTooling\Mcp\Core\ToolRegistry;
use NcAppTooling\Mcp\Core\ToolResult;
use NcAppTooling\Mcp\Tests\TestApp\EchoTool;
use NcAppTooling\Mcp\Tests\TestApp\TestMcpApp;
use NcAppTooling\Mcp\Tests\TestApp\TestToolProvider;
use OCP\App\IAppManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;
use PHPUnit\Framework\TestCase;

class McpSupportTest extends TestCase {

	/** @var array<string, array<string, string>> */
	private array $config = [];

	public function testSettingsReadTheAppsOwnKeysAndSwitchOn(): void {
		$this->config['testapp'] = ['mcp_enabled' => 'yes', 'mcp_resource_url' => ' https://c.example/apps/testapp/mcp ', 'mcp_allowed_clients' => 'a, b,,'];
		$this->config['otherapp'] = ['mcp_enabled' => 'no'];
		$settings = $this->settings();

		$this->assertTrue($settings->isEnabled());
		$this->assertSame('https://c.example/apps/testapp/mcp', $settings->resourceUrl());
		$this->assertSame(['a', 'b'], $settings->allowedClients());

		$settings->setSwitchedOn(false);
		$this->assertFalse($settings->isSwitchedOn());
		$this->assertFalse($settings->isEnabled());
	}

	public function testOriginMustMatchSchemeHostAndPort(): void {
		$this->config['testapp'] = ['mcp_resource_url' => 'https://c.example:8443/apps/testapp/mcp'];
		$settings = $this->settings();

		$this->assertTrue($settings->originAllowed(''));
		$this->assertTrue($settings->originAllowed('https://c.example:8443'));
		$this->assertFalse($settings->originAllowed('https://c.example'));
		$this->assertFalse($settings->originAllowed('http://c.example:8443'));
	}

	public function testRegistrySortsAndRefusesDuplicateNames(): void {
		$registry = new ToolRegistry(new TestToolProvider(new EchoTool('b'), new EchoTool('a')));
		$this->assertSame(['a', 'b'], array_map(static fn ($t) => $t->name(), $registry->all()));
		$this->assertNull($registry->get('c'));

		$this->expectException(\LogicException::class);
		(new ToolRegistry(new TestToolProvider(new EchoTool('a'), new EchoTool('a'))))->all();
	}

	public function testNotFoundIsOneMessageUnlessTheAppGivesItsOwn(): void {
		$this->assertSame(ToolResult::NOT_FOUND, ToolResult::notFound()->text());
		$this->assertSame('Kein Board.', ToolResult::notFound('Kein Board.')->text());
		$this->assertTrue(ToolResult::notFound()->isError());
	}

	public function testRateLimiterUsesAppPrefixedBucketsAndReportsExhaustion(): void {
		$registered = [];
		$limiter = $this->createStub(ILimiter::class);
		$limiter->method('registerUserRequest')->willReturnCallback(function (string $id, int $limit) use (&$registered): void {
			$registered[] = $id . '/' . $limit;
			if ($id === 'testapp-mcp-create') {
				throw new class extends \Exception implements IRateLimitExceededException {
				};
			}
		});
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturnCallback(fn (string $uid): ?IUser => $uid === 'anna' ? $this->createStub(IUser::class) : null);
		$rate = new McpRateLimiter($limiter, $users, new TestMcpApp());

		$this->assertTrue($rate->allowRead(new AuthenticatedCaller('anna', 'c')));
		$this->assertFalse($rate->allowWrite(new AuthenticatedCaller('anna', 'c'), 'create', 60));
		$this->assertFalse($rate->allowRead(new AuthenticatedCaller('gone', 'c')));
		$this->assertSame(['testapp-mcp-read/1200', 'testapp-mcp-create/60'], $registered);
	}

	public function testAuditWritesOneLineWithoutContent(): void {
		$events = [];
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event) use (&$events): void {
			$events[] = $event;
		});

		(new McpAudit($dispatcher, new TestMcpApp()))->record(new AuthenticatedCaller('anna', 'claude'), 'update_thing', 'thing 7');

		$this->assertCount(1, $events);
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $events[0]);
		$this->assertSame('TestWerk MCP: update_thing by anna on thing 7 via client claude', vsprintf($events[0]->getLogMessage(), array_values($events[0]->getParameters())));
	}

	public function testMetadataNamesTheResourceAndIsNullWhileOff(): void {
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturn('https://c.example/');
		$this->config['testapp'] = ['mcp_enabled' => 'yes', 'mcp_resource_url' => 'https://c.example/apps/testapp/mcp', 'mcp_allowed_clients' => 'a'];

		$document = (new ProtectedResourceMetadata($this->settings(), new TestMcpApp(), $urls))->document();

		$this->assertSame('https://c.example/apps/testapp/mcp', $document['resource']);
		$this->assertSame(['https://c.example'], $document['authorization_servers']);
		$this->assertSame(['openid', 'profile', 'offline_access'], $document['scopes_supported']);
		$this->assertSame('TestWerk', $document['resource_name']);

		$this->config['testapp']['mcp_enabled'] = 'no';
		$this->assertNull((new ProtectedResourceMetadata($this->settings(), new TestMcpApp(), $urls))->document());
	}

	public function testDiagnosisIsSilentWhileOffAndNamesEveryGapWhenOn(): void {
		$this->assertSame([], $this->diagnosis(false)->problems());

		$this->config['testapp'] = ['mcp_enabled' => 'yes'];
		$this->config['oidc'] = ['refresh_expire_time' => '900'];

		$this->assertSame([
			McpDiagnosis::NO_LICENSE => [],
			McpDiagnosis::NO_OIDC => [],
			McpDiagnosis::NO_CLIENTS => [],
			McpDiagnosis::NO_RESOURCE_URL => [],
			McpDiagnosis::NO_DISTRIBUTED_CACHE => [],
			McpDiagnosis::NO_AUDIT_LOG => [],
			McpDiagnosis::SHORT_REFRESH => ['900'],
		], $this->diagnosis(false)->problems());
	}

	public function testDiagnosisIsEmptyWhenFullySetUp(): void {
		$this->config['testapp'] = ['mcp_enabled' => 'yes', 'mcp_resource_url' => 'https://c.example/apps/testapp/mcp', 'mcp_allowed_clients' => 'a'];
		$this->config['oidc'] = ['refresh_expire_time' => 'never'];

		$this->assertSame([], $this->diagnosis(true)->problems());
	}

	public function testDateArgumentIsStrict(): void {
		$zone = new \DateTimeZone('Europe/Berlin');

		$this->assertSame('2026-12-31', DateArgument::parse('2026-12-31', DateArgument::DATE, $zone)?->format('Y-m-d'));
		$this->assertNull(DateArgument::parse('2026-02-30', DateArgument::DATE, $zone));
		$this->assertNull(DateArgument::parse('tomorrow', DateArgument::DATE, $zone));
	}

	private function settings(): McpSettings {
		return new McpSettings($this->appConfig(), new TestMcpApp());
	}

	private function appConfig(): IAppConfig {
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->config[$app][$key] ?? $default);
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->config[$app][$key] = $value;

			return true;
		});

		return $appConfig;
	}

	private function diagnosis(bool $healthy): McpDiagnosis {
		$app = new TestMcpApp();
		$app->licensed = $healthy;
		$validator = $this->createStub(TokenValidator::class);
		$validator->method('isAvailable')->willReturn($healthy);
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn($healthy ? '\OC\Memcache\Redis' : '');
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturn($healthy);

		return new McpDiagnosis(new McpSettings($this->appConfig(), $app), $app, $validator, $this->appConfig(), $config, $apps);
	}
}
