<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests\TestApp;

use NcAppTooling\Mcp\Core\McpKeyRepository;

/** Die Tabellen im Speicher, damit McpKeyStore ohne Datenbank getestet wird. */
final class InMemoryKeyRepository extends McpKeyRepository {

	/** @var array<int, array<string, mixed>> */
	public array $keys = [];
	/** @var array<int, array<string, mixed>> */
	public array $accessRows = [];
	/** Schreibzugriffe auf last_used, für die Drosselung */
	public int $touches = 0;
	/** Läuft unmittelbar vor dem Sperren, für den Wettlauf mit einem Widerruf */
	public ?\Closure $beforeBlock = null;
	private int $nextKey = 1;
	private int $nextAccess = 1;

	public function __construct() {
	}

	public function insertKey(array $row): int {
		$id = $this->nextKey++;
		$this->keys[$id] = ['id' => $id] + $row;

		return $id;
	}

	public function findKeysByPrefix(string $prefix): array {
		return array_values(array_filter($this->keys, static fn (array $row): bool => $row['key_prefix'] === $prefix));
	}

	public function findKeysForUser(string $userId): array {
		return array_values(array_filter($this->keys, static fn (array $row): bool => $row['user_id'] === $userId));
	}

	public function findKey(int $id): ?array {
		return $this->keys[$id] ?? null;
	}

	public function keyNames(): array {
		return array_map(static fn (array $row): string => $row['name'], $this->keys);
	}

	public function deleteKeyForUser(int $id, string $userId): void {
		if (($this->keys[$id]['user_id'] ?? null) === $userId) {
			unset($this->keys[$id]);
		}
	}

	public function deleteKeysForUser(string $userId): void {
		$this->keys = array_filter($this->keys, static fn (array $row): bool => $row['user_id'] !== $userId);
	}

	public function countActiveKeys(string $userId, int $now): int {
		return count(array_filter($this->keys, static fn (array $row): bool => $row['user_id'] === $userId && $row['expires_at'] > $now));
	}

	public function findAccess(string $userId, string $credential): ?array {
		foreach ($this->accessRows as $row) {
			if ($row['user_id'] === $userId && $row['credential'] === $credential) {
				return $row;
			}
		}

		return null;
	}

	public function findAccessById(int $id): ?array {
		return $this->accessRows[$id] ?? null;
	}

	public function accessesForUser(string $userId): array {
		return array_values(array_filter($this->accessRows, static fn (array $row): bool => $row['user_id'] === $userId));
	}

	public function allAccesses(): array {
		return array_values($this->accessRows);
	}

	public function insertAccess(string $userId, string $credential, string $via, int $now): void {
		if ($this->findAccess($userId, $credential) !== null) {
			return;
		}
		$id = $this->nextAccess++;
		$this->accessRows[$id] = [
			'id' => $id, 'user_id' => $userId, 'credential' => $credential, 'via' => $via,
			'first_seen' => $now, 'last_used' => $now, 'blocked_at' => null,
		];
	}

	public function touchAccess(int $id, int $now): void {
		$this->accessRows[$id]['last_used'] = $now;
		$this->touches++;
	}

	public function blockUser(string $userId, int $now): void {
		if ($this->beforeBlock !== null) {
			($this->beforeBlock)();
		}
		foreach ($this->accessRows as $id => $row) {
			if ($row['user_id'] === $userId) {
				$this->accessRows[$id]['blocked_at'] ??= $now;
			}
		}
	}

	public function unblockUser(string $userId): void {
		foreach ($this->accessRows as $id => $row) {
			if ($row['user_id'] === $userId) {
				$this->accessRows[$id]['blocked_at'] = null;
			}
		}
	}

	public function deleteUnblockedAccess(string $userId, string $credential): void {
		$this->accessRows = array_filter($this->accessRows, static fn (array $row): bool => $row['user_id'] !== $userId || $row['credential'] !== $credential || $row['blocked_at'] !== null);
	}

	public function deleteAccessesForUser(string $userId): void {
		$this->accessRows = array_filter($this->accessRows, static fn (array $row): bool => $row['user_id'] !== $userId);
	}
}
