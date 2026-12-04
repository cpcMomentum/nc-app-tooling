<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests;

use NcAppTooling\Mcp\Core\McpKeySchema;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use PHPUnit\Framework\TestCase;

/** Die Migration der App ruft McpKeySchema::ensure; hier gegen einen aufzeichnenden Schema-Ersatz. */
class McpKeySchemaTest extends TestCase {

	private const NAMES = ['tst_mcp_keys', 'tst_mcp_access'];

	/** @var array<string, object> */
	private array $tables = [];

	public function testCreatesBothTablesWithTheSpecifiedColumnsAndIndexes(): void {
		$this->assertTrue(McpKeySchema::ensure($this->schema(), ...self::NAMES));

		$this->assertSame(['tst_mcp_keys', 'tst_mcp_access'], array_keys($this->tables));
		$keys = $this->tables['tst_mcp_keys'];
		$this->assertSame([
			'id' => [Types::BIGINT, true, 'autoincrement'],
			'user_id' => [Types::STRING, true, 64],
			'name' => [Types::STRING, true, 64],
			'key_prefix' => [Types::STRING, true, 24],
			'key_hash' => [Types::STRING, true, 64],
			'read_only' => [Types::SMALLINT, true, 0],
			'created_at' => [Types::BIGINT, true, 20],
			'expires_at' => [Types::BIGINT, true, 20],
		], $this->summary($keys));
		$this->assertSame(['id'], $keys->primary);
		$this->assertSame(['tst_mcp_keys_prefix' => [['key_prefix'], false], 'tst_mcp_keys_user' => [['user_id'], false]], $keys->indexes);

		$access = $this->tables['tst_mcp_access'];
		$this->assertSame([
			'id' => [Types::BIGINT, true, 'autoincrement'],
			'user_id' => [Types::STRING, true, 64],
			'credential' => [Types::STRING, true, 255],
			'via' => [Types::STRING, true, 8],
			'first_seen' => [Types::BIGINT, true, 20],
			'last_used' => [Types::BIGINT, true, 20],
			'blocked_at' => [Types::BIGINT, false, 20],
		], $this->summary($access));
		$this->assertSame(['id'], $access->primary);
		$this->assertSame(['tst_mcp_access_cred' => [['user_id', 'credential'], true]], $access->indexes);
	}

	public function testNoBooleanColumnsAndIndexNamesStayShort(): void {
		McpKeySchema::ensure($this->schema(), ...self::NAMES);

		foreach ($this->tables as $table) {
			foreach ($table->columns as $name => [$type]) {
				$this->assertNotSame(Types::BOOLEAN, $type, $name);
			}
			foreach (array_keys($table->indexes) as $index) {
				$this->assertLessThanOrEqual(27, strlen($index), $index);
			}
		}
	}

	public function testIsANoOpWhenBothTablesExist(): void {
		$schema = $this->schema(['tst_mcp_keys', 'tst_mcp_access']);

		$this->assertFalse(McpKeySchema::ensure($schema, ...self::NAMES));
		$this->assertSame([], $this->tables);
	}

	public function testCreatesOnlyTheMissingTable(): void {
		$this->assertTrue(McpKeySchema::ensure($this->schema(['tst_mcp_keys']), ...self::NAMES));

		$this->assertSame(['tst_mcp_access'], array_keys($this->tables));
	}

	public function testTableNamesOfTwentyCharactersAreAccepted(): void {
		$this->assertTrue(McpKeySchema::ensure($this->schema(), str_repeat('k', 20), str_repeat('a', 20)));
		$this->assertLessThanOrEqual(27, strlen(array_key_first($this->tables[str_repeat('k', 20)]->indexes)));
	}

	public function testTooLongTableNamesAreRejected(): void {
		foreach ([[str_repeat('k', 21), 'ok'], ['ok', str_repeat('a', 21)]] as [$keys, $access]) {
			try {
				McpKeySchema::ensure($this->schema(), $keys, $access);
				$this->fail('Name über 20 Zeichen sollte abgelehnt werden');
			} catch (\LogicException) {
				$this->assertSame([], $this->tables);
			}
		}
	}

	/**
	 * @return array<string, array{0: string, 1: bool, 2: mixed}>
	 */
	private function summary(object $table): array {
		$summary = [];
		foreach ($table->columns as $name => [$type, $notnull, $options]) {
			$summary[$name] = [$type, $notnull, ($options['autoincrement'] ?? false) ? 'autoincrement' : ($options['default'] ?? $options['length'] ?? null)];
		}

		return $summary;
	}

	/** @param list<string> $existing */
	private function schema(array $existing = []): ISchemaWrapper {
		$schema = $this->createStub(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturnCallback(fn (string $name): bool => in_array($name, $existing, true));
		$schema->method('createTable')->willReturnCallback(function (string $name): object {
			$recorder = $this->tables[$name] = $this->recorder();

			return $this->tableDouble($recorder);
		});

		return $schema;
	}

	/** Das Ergebnis von createTable: ein Mock des nativen Rückgabetyps von ocp, falls es einen gibt, sonst der Aufzeichner selbst. */
	private function tableDouble(object $recorder): object {
		$type = (new \ReflectionMethod(ISchemaWrapper::class, 'createTable'))->getReturnType();
		if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || !interface_exists($type->getName())) {
			return $recorder;
		}

		$mock = $this->createMock($type->getName());
		foreach (['addColumn', 'addIndex', 'addUniqueIndex', 'setPrimaryKey'] as $method) {
			$return = (new \ReflectionMethod($type->getName(), $method))->getReturnType();
			$mock->method($method)->willReturnCallback(function (mixed ...$args) use ($recorder, $method, $return, $mock): mixed {
				$recorder->{$method}(...$args);
				$name = $return instanceof \ReflectionNamedType ? $return->getName() : null;
				if ($name === null || $name === 'void') {
					return null;
				}

				return in_array($name, ['self', 'static'], true) || $name === $mock::class ? $mock : $this->createStub($name);
			});
		}

		return $mock;
	}

	private function recorder(): object {
		return new class {
			/** @var array<string, array{0: string, 1: bool, 2: array<string, mixed>}> */
			public array $columns = [];
			/** @var list<string> */
			public array $primary = [];
			/** @var array<string, array{0: list<string>, 1: bool}> */
			public array $indexes = [];

			/** @param array<string, mixed> $options */
			public function addColumn(string $name, string $type, array $options = []): void {
				$this->columns[$name] = [$type, (bool)($options['notnull'] ?? true), $options];
			}

			/** @param list<string> $columns */
			public function setPrimaryKey(array $columns): void {
				$this->primary = $columns;
			}

			/** @param list<string> $columns */
			public function addIndex(array $columns, string $name): void {
				$this->indexes[$name] = [$columns, false];
			}

			/** @param list<string> $columns */
			public function addUniqueIndex(array $columns, string $name): void {
				$this->indexes[$name] = [$columns, true];
			}
		};
	}
}
