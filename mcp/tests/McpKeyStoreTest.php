<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests;

use NcAppTooling\Mcp\Core\AuthenticatedCaller;
use NcAppTooling\Mcp\Core\McpAudit;
use NcAppTooling\Mcp\Core\McpKeyException;
use NcAppTooling\Mcp\Core\McpKeyStore;
use NcAppTooling\Mcp\Tests\TestApp\InMemoryKeyRepository;
use NcAppTooling\Mcp\Tests\TestApp\TestCredentialsApp;
use NcAppTooling\Mcp\Tests\TestApp\TestMcpApp;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

/** McpKeyStore gegen die Tabellen im Speicher; das SQL von McpKeyRepository prüft die Integrationssuite der App. */
class McpKeyStoreTest extends TestCase {

	private InMemoryKeyRepository $repository;
	private McpKeyStore $store;
	private int $now = 1_800_000_000;
	/** @var array<string, int> */
	private array $config = [];
	/** @var list<string> */
	private array $audit = [];

	protected function setUp(): void {
		$this->repository = new InMemoryKeyRepository();
		$this->store = $this->newStore(new TestCredentialsApp());
	}

	public function testCreateReturnsTheTokenOnceAndStoresOnlyHashAndPrefix(): void {
		$created = $this->store->create('anna', '  Claude Desktop ', true);

		$this->assertMatchesRegularExpression('/^tk_[A-Za-z0-9_-]{43}$/', $created['token']);
		$this->assertTrue($this->store->isKey($created['token']));
		$stored = $this->repository->keys[1];
		$this->assertSame(hash('sha256', $created['token']), $stored['key_hash']);
		$this->assertSame(substr($created['token'], 0, 11), $stored['key_prefix']);
		$this->assertStringNotContainsString($created['token'], (string)json_encode($stored));
		$this->assertStringNotContainsString($created['token'], (string)json_encode($created['key']));
		$this->assertSame('Claude Desktop', $stored['name']);
		$this->assertSame(1, $stored['read_only']);
		$this->assertSame($this->now, $stored['created_at']);
		$this->assertSame($this->now + 90 * 86400, $stored['expires_at']);
		$this->assertSame(['id', 'name', 'readOnly', 'createdAt', 'expiresAt', 'expired', 'lastUsedAt'], array_keys($created['key']));
	}

	public function testTwoKeysDiffer(): void {
		$this->assertNotSame($this->store->create('anna', 'a', false)['token'], $this->store->create('anna', 'b', false)['token']);
	}

	public function testExpiryFollowsTheConfiguredDaysClamped(): void {
		$this->store->setKeyDays(30);
		$this->assertSame(30, $this->store->keyDays());
		$this->store->create('anna', 'a', false);
		$this->assertSame($this->now + 30 * 86400, $this->repository->keys[1]['expires_at']);

		$this->store->setKeyDays(0);
		$this->assertSame(1, $this->store->keyDays());
		$this->store->setKeyDays(9999);
		$this->assertSame(365, $this->store->keyDays());
		$this->config['mcp_key_days'] = -5;
		$this->assertSame(1, $this->store->keyDays());
		unset($this->config['mcp_key_days']);
		$this->assertSame(90, $this->store->keyDays());
	}

	public function testNameRules(): void {
		foreach (['', '   ', str_repeat('x', 65)] as $bad) {
			try {
				$this->store->create('anna', $bad, false);
				$this->fail('Name sollte abgelehnt werden');
			} catch (McpKeyException $e) {
				$this->assertSame(McpKeyException::NAME, $e->reason);
			}
		}
		$this->assertSame([], $this->repository->keys);

		$this->store->create('anna', str_repeat('x', 64), false);
		$this->store->create('anna', 'ä', false);
		$this->assertCount(2, $this->repository->keys);
	}

	public function testAtMostFiveActiveKeysPerUserAndExpiredOnesDoNotCount(): void {
		for ($i = 0; $i < 5; $i++) {
			$this->store->create('anna', 'k' . $i, false);
		}
		try {
			$this->store->create('anna', 'sechs', false);
			$this->fail('Limit erwartet');
		} catch (McpKeyException $e) {
			$this->assertSame(McpKeyException::LIMIT, $e->reason);
		}
		$this->store->create('bert', 'andere Person', false);

		$this->now += 91 * 86400;
		$this->store->create('anna', 'nach Ablauf', false);
		$this->assertCount(7, $this->repository->keys);
	}

	public function testResolveValidWrongSamePrefixExpiredAndOtherPrefix(): void {
		$one = $this->store->create('anna', 'a', false)['token'];
		$ro = $this->store->create('bert', 'b', true)['token'];

		$resolved = $this->store->resolve($one);
		$this->assertSame('anna', $resolved?->userId);
		$this->assertSame('1', $resolved->keyId);
		$this->assertFalse($resolved->readOnly);
		$this->assertTrue($this->store->resolve($ro)?->readOnly);

		// gleiche ersten Zeichen, anderer Rest
		$forged = substr($one, 0, 11) . str_repeat('A', 35);
		$this->assertTrue($this->store->isKey($forged));
		$this->assertNull($this->store->resolve($forged));
		$this->assertNull($this->store->resolve('tk_' . str_repeat('A', 43)));
		$this->assertNull($this->store->resolve('other_' . substr($one, 3)));
		$this->assertNull($this->store->resolve('not a key'));

		$this->now += 91 * 86400;
		$expired = $this->store->resolve($one);
		$this->assertTrue($expired?->expired);
		$this->assertSame('anna', $expired->userId);
		$this->assertSame('1', $expired->keyId);
	}

	public function testExpiryBoundaryNowEqualsExpiresAtCountsAsExpired(): void {
		$token = $this->store->create('anna', 'a', false)['token'];
		$expiresAt = $this->repository->keys[1]['expires_at'];

		$this->now = $expiresAt - 1;
		$this->assertFalse($this->store->resolve($token)?->expired);
		$this->assertFalse($this->store->keysOf('anna')[0]['expired']);

		$this->now = $expiresAt;
		$this->assertTrue($this->store->resolve($token)?->expired);
		$this->assertTrue($this->store->keysOf('anna')[0]['expired']);
	}

	public function testKeyPrefixIsValidated(): void {
		foreach (['abcdefghij_', 'a', '_', 'Tk_', 'tk', 'tk_x_', 'a1_', ''] as $bad) {
			$app = new TestCredentialsApp();
			$app->prefix = $bad;
			try {
				$this->newStore($app)->isKey('x');
				$this->fail('Präfix sollte abgelehnt werden: ' . $bad);
			} catch (\LogicException) {
				$this->addToAssertionCount(1);
			}
		}
		foreach (['a_', 'abcdefghi_', 'pwmcp_'] as $good) {
			$app = new TestCredentialsApp();
			$app->prefix = $good;
			$this->assertFalse($this->newStore($app)->isKey('x'));
		}
	}

	public function testIsKeyIsStrictAboutFormat(): void {
		$body = str_repeat('a', 43);
		$this->assertTrue($this->store->isKey('tk_' . $body));
		$this->assertFalse($this->store->isKey('tk_' . $body . 'a'));
		$this->assertFalse($this->store->isKey('tk_' . substr($body, 1)));
		$this->assertFalse($this->store->isKey('tk_' . substr($body, 1) . '+'));
		$this->assertFalse($this->store->isKey('tk_' . $body . "\n"));
		$this->assertFalse($this->store->isKey('xx_' . $body));
		$this->assertFalse($this->store->isKey('a.b.c'));
	}

	public function testKeysOfListsWithoutHashAndWithLastUsed(): void {
		$token = $this->store->create('anna', 'a', false)['token'];
		$this->store->create('bert', 'fremd', false);
		$caller = $this->callerFor($this->store->resolve($token));
		$this->assertNull($this->store->keysOf('anna')[0]['lastUsedAt']);

		$this->store->used($caller);
		$keys = $this->store->keysOf('anna');

		$this->assertCount(1, $keys);
		$this->assertSame($this->now, $keys[0]['lastUsedAt']);
		$this->assertFalse($keys[0]['expired']);
		$this->assertStringNotContainsString('hash', (string)json_encode($keys));
		$this->assertStringNotContainsString($token, (string)json_encode($keys));

		$this->now += 91 * 86400;
		$this->assertTrue($this->store->keysOf('anna')[0]['expired']);
	}

	public function testRevokeOwnKeyDeletesKeyAndAccessRow(): void {
		$token = $this->store->create('anna', 'a', false)['token'];
		$this->store->used($this->callerFor($this->store->resolve($token)));
		$this->assertCount(1, $this->repository->accessRows);

		$this->assertTrue($this->store->revoke('anna', 1));

		$this->assertSame([], $this->repository->keys);
		$this->assertSame([], $this->repository->accessRows);
		$this->assertNull($this->store->resolve($token));
	}

	public function testRevokeForeignOrUnknownKeyChangesNothing(): void {
		$this->store->create('anna', 'a', false);
		$this->audit = [];

		$this->assertFalse($this->store->revoke('bert', 1));
		$this->assertFalse($this->store->revoke('anna', 99));
		$this->assertCount(1, $this->repository->keys);
		$this->assertSame([], $this->audit);
	}

	public function testRepositoryDeleteKeyForUserLeavesAForeignKey(): void {
		$this->store->create('anna', 'a', false);

		$this->repository->deleteKeyForUser(1, 'bert');
		$this->assertCount(1, $this->repository->keys);

		$this->repository->deleteKeyForUser(1, 'anna');
		$this->assertSame([], $this->repository->keys);
	}

	public function testDeleteForUserRemovesKeysAndAccessesOfThatUserOnlyWithoutAudit(): void {
		$anna = $this->store->create('anna', 'a', false)['token'];
		$bert = $this->store->create('bert', 'b', false)['token'];
		$this->store->used($this->callerFor($this->store->resolve($anna)));
		$this->store->used($this->callerFor($this->store->resolve($bert)));
		$this->store->used(new AuthenticatedCaller('anna', 'claude-client'));
		$this->audit = [];

		$this->store->deleteForUser('anna');

		$this->assertSame(['bert'], array_values(array_map(static fn (array $r): string => $r['user_id'], $this->repository->keys)));
		$this->assertSame(['bert'], array_values(array_map(static fn (array $r): string => $r['user_id'], $this->repository->accessRows)));
		$this->assertSame([], $this->audit);
	}

	public function testUsedInsertsOnceThenThrottlesWrites(): void {
		$caller = new AuthenticatedCaller('anna', 'claude-client');

		$this->store->used($caller);
		$this->assertCount(1, $this->repository->accessRows);
		$row = $this->repository->accessRows[1];
		$this->assertSame('claude-client', $row['credential']);
		$this->assertSame('oauth', $row['via']);
		$this->assertSame($this->now, $row['first_seen']);
		$this->assertSame($this->now, $row['last_used']);

		$this->now += 299;
		$this->store->used($caller);
		$this->assertSame(0, $this->repository->touches);
		$this->assertSame(1_800_000_000, $this->repository->accessRows[1]['last_used']);

		$this->now += 2;
		$this->store->used($caller);
		$this->assertSame(1, $this->repository->touches);
		$this->assertSame($this->now, $this->repository->accessRows[1]['last_used']);
		$this->assertSame(1_800_000_000, $this->repository->accessRows[1]['first_seen']);
		$this->assertCount(1, $this->repository->accessRows);
	}

	public function testUsedForKeysUsesViaAndKeyIdNotTheClientId(): void {
		$this->store->used(new AuthenticatedCaller('anna', 'whatever', 'key', false, '7'));

		$row = $this->repository->accessRows[1];
		$this->assertSame('key:7', $row['credential']);
		$this->assertSame('key', $row['via']);
	}

	public function testBlockUnblockAndBlockedReason(): void {
		$caller = new AuthenticatedCaller('anna', 'claude-client');
		$this->assertNull($this->store->blockedReason($caller));
		$this->store->used($caller);
		$this->assertNull($this->store->blockedReason($caller));
		$this->audit = [];

		$this->assertTrue($this->store->block('admin', 1));
		$this->assertNotNull($this->store->blockedReason($caller));
		$this->assertNull($this->store->blockedReason(new AuthenticatedCaller('bert', 'claude-client')));
		$this->assertSame($this->now, $this->repository->accessRows[1]['blocked_at']);

		$this->assertTrue($this->store->unblock('admin', 1));
		$this->assertNull($this->store->blockedReason($caller));
		$this->assertNull($this->repository->accessRows[1]['blocked_at']);

		$this->assertSame(['TestWerk MCP: access blocked by admin on user anna', 'TestWerk MCP: access unblocked by admin on user anna'], $this->audit);
		$this->assertFalse($this->store->block('admin', 99));
		$this->assertFalse($this->store->unblock('admin', 99));
		$this->assertCount(2, $this->audit);
	}

	public function testBlockedKeyIsFoundByItsKeyId(): void {
		$token = $this->store->create('anna', 'a', false)['token'];
		$caller = $this->callerFor($this->store->resolve($token));
		$this->store->used($caller);

		$this->store->block('admin', 1);

		$this->assertNotNull($this->store->blockedReason($caller));
	}

	public function testABlockCoversEveryAccessOfThePersonIncludingANewKey(): void {
		$first = $this->callerFor($this->store->resolve($this->store->create('anna', 'a', false)['token']));
		$oauth = new AuthenticatedCaller('anna', 'claude-client');
		$bert = new AuthenticatedCaller('bert', 'claude-client');
		foreach ([$first, $oauth, $bert] as $caller) {
			$this->store->used($caller);
		}

		$this->store->block('admin', 1);

		$second = $this->callerFor($this->store->resolve($this->store->create('anna', 'b', false)['token']));
		foreach ([$first, $oauth, $second, new AuthenticatedCaller('anna', 'other-client')] as $caller) {
			$this->assertNotNull($this->store->blockedReason($caller), $caller->clientId);
		}
		$this->assertNull($this->store->blockedReason($bert));

		// Entsperren über eine andere Zeile derselben Person hebt die ganze Sperre auf.
		$this->store->unblock('admin', 2);
		foreach ([$first, $oauth, $second] as $caller) {
			$this->assertNull($this->store->blockedReason($caller), $caller->clientId);
		}
	}

	public function testRevokingABlockedKeyDoesNotLiftTheBlock(): void {
		$caller = $this->callerFor($this->store->resolve($this->store->create('anna', 'a', false)['token']));
		$this->store->used($caller);
		$this->store->block('admin', 1);

		$this->assertTrue($this->store->revoke('anna', 1));

		$this->assertSame([], $this->repository->keys);
		$second = $this->callerFor($this->store->resolve($this->store->create('anna', 'b', false)['token']));
		$this->assertNotNull($this->store->blockedReason($second));
		$this->assertCount(1, $this->store->accesses(), 'der Admin braucht die Zeile zum Entsperren');
	}

	public function testUnblockRemovesTheRowsOfRevokedKeysOnly(): void {
		foreach (['a', 'b'] as $name) {
			$this->store->used($this->callerFor($this->store->resolve($this->store->create('anna', $name, false)['token'])));
		}
		$this->store->used(new AuthenticatedCaller('anna', 'claude-client'));
		$this->store->block('admin', 1);
		$this->store->revoke('anna', 1);

		$this->assertTrue($this->store->unblock('admin', 1));

		$this->assertSame(['key:2', 'claude-client'], array_column($this->store->accesses(), 'credential'));
	}

	public function testABlockFromAnOlderVersionOnASingleRowCountsForThePersonAndIsShownOnEveryRow(): void {
		$laptop = new AuthenticatedCaller('anna', 'claude-client');
		$phone = new AuthenticatedCaller('anna', 'other-client');
		foreach ([$laptop, $phone, new AuthenticatedCaller('bert', 'claude-client')] as $caller) {
			$this->store->used($caller);
		}
		$this->repository->accessRows[1]['blocked_at'] = $this->now;

		$this->assertNotNull($this->store->blockedReason($phone));
		$this->assertSame([$this->now, $this->now, null], array_column($this->store->accesses(), 'blockedAt'));

		$this->store->unblock('admin', 2);
		$this->assertNull($this->store->blockedReason($laptop));
	}

	public function testAccessesShowTheEarliestBlockTimeOfThePerson(): void {
		foreach (['claude-client', 'other-client', 'third-client'] as $client) {
			$this->store->used(new AuthenticatedCaller('anna', $client));
		}
		foreach ([1 => 50, 2 => 10, 3 => 30] as $id => $ago) {
			$this->repository->accessRows[$id]['blocked_at'] = $this->now - $ago;
		}

		$this->assertSame(array_fill(0, 3, $this->now - 50), array_column($this->store->accesses(), 'blockedAt'));
	}

	public function testABlockThatFindsNoRowLeftIsNotReportedAsDone(): void {
		$this->store->used($this->callerFor($this->store->resolve($this->store->create('anna', 'a', false)['token'])));
		$this->audit = [];
		$this->repository->beforeBlock = fn () => $this->store->revoke('anna', 1);

		$this->assertFalse($this->store->block('admin', 1));

		$this->assertSame(['TestWerk MCP: key revoked by anna on key 1'], $this->audit);
	}

	public function testBlockingAgainKeepsTheOriginalTimeAndUnblockingAnUnblockedPersonIsNotAudited(): void {
		$this->store->used(new AuthenticatedCaller('anna', 'claude-client'));
		$this->assertTrue($this->store->unblock('admin', 1));
		$this->assertSame([], $this->audit);

		$since = $this->now;
		$this->store->block('admin', 1);
		$this->now += 60;

		$this->assertTrue($this->store->block('admin', 1));
		$this->assertSame($since, $this->store->accesses()[0]['blockedAt']);
	}

	public function testAccessesListsAllWithKeyNamesForKeys(): void {
		$token = $this->store->create('anna', 'Mein Laptop', false)['token'];
		$this->store->used($this->callerFor($this->store->resolve($token)));
		$this->store->used(new AuthenticatedCaller('bert', 'claude-client'));

		$byUser = [];
		foreach ($this->store->accesses() as $access) {
			$byUser[$access['userId']] = $access;
		}

		$this->assertSame('Mein Laptop', $byUser['anna']['keyName']);
		$this->assertSame('key', $byUser['anna']['via']);
		$this->assertNull($byUser['bert']['keyName']);
		$this->assertSame('claude-client', $byUser['bert']['credential']);
		$this->assertNull($byUser['bert']['blockedAt']);
		$this->assertStringNotContainsString('hash', (string)json_encode($byUser));
	}

	public function testAuditLinesNeverContainTheToken(): void {
		$token = $this->store->create('anna', 'a', false)['token'];
		$this->store->revoke('anna', 1);

		$this->assertSame(['TestWerk MCP: key created by anna on key 1', 'TestWerk MCP: key revoked by anna on key 1'], $this->audit);
		foreach ($this->audit as $line) {
			$this->assertStringNotContainsString($token, $line);
			$this->assertStringNotContainsString(substr($token, 3, 8), $line);
		}
	}

	public function testAnAppWithoutCredentialsCannotUseTheStore(): void {
		$store = $this->newStore(new TestMcpApp());

		$this->expectException(\LogicException::class);
		$store->isKey('tk_x');
	}

	private function callerFor(?\NcAppTooling\Mcp\Core\ResolvedKey $key): AuthenticatedCaller {
		$this->assertNotNull($key);

		return new AuthenticatedCaller($key->userId, AuthenticatedCaller::keyClientId($key->keyId), 'key', $key->readOnly, $key->keyId);
	}

	private function newStore(\NcAppTooling\Mcp\Core\McpApp $app): McpKeyStore {
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default = 0): int => $this->config[$key] ?? $default);
		$appConfig->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			$this->config[$key] = $value;

			return true;
		});
		$events = $this->createStub(IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(function (Event $event): void {
			$this->assertInstanceOf(CriticalActionPerformedEvent::class, $event);
			$this->audit[] = vsprintf($event->getLogMessage(), array_values($event->getParameters()));
		});

		return new McpKeyStore($this->repository, $time, $appConfig, $app, new McpAudit($events, $app));
	}
}
