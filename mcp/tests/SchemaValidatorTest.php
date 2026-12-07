<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 cpcMomentum
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NcAppTooling\Mcp\Tests;

use NcAppTooling\Mcp\Core\Cursor;
use NcAppTooling\Mcp\Core\SchemaValidator;
use NcAppTooling\Mcp\Core\ToolResult;
use PHPUnit\Framework\TestCase;

class SchemaValidatorTest extends TestCase {

	private const SCHEMA = [
		'type' => 'object',
		'properties' => [
			'board_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'x'],
			'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5, 'description' => 'x'],
			'visibility' => ['type' => 'string', 'enum' => ['public', 'internal'], 'description' => 'x'],
			'flag' => ['type' => 'boolean', 'description' => 'x'],
		],
		'required' => ['board_id'],
		'additionalProperties' => false,
	];

	public function testValidArgumentsPass(): void {
		$this->assertSame([], (new SchemaValidator())->validate(self::SCHEMA, ['board_id' => 3, 'title' => 'äöü', 'visibility' => 'public', 'flag' => false]));
	}

	public function testEachViolationIsNamed(): void {
		$errors = (new SchemaValidator())->validate(self::SCHEMA, [
			'title' => 'zu lang hier',
			'visibility' => 'secret',
			'flag' => 'true',
			'extra' => 1,
		]);

		$this->assertSame([
			'arguments.board_id is required.',
			'arguments.title must be at most 5 characters long.',
			'arguments.visibility must be one of: public, internal.',
			'arguments.flag must be of type boolean.',
			'arguments.extra is not a known argument.',
		], $errors);
	}

	public function testIntegersAreNotNumericStringsOrFloats(): void {
		$validator = new SchemaValidator();

		$this->assertNotSame([], $validator->validate(self::SCHEMA, ['board_id' => '3']));
		$this->assertNotSame([], $validator->validate(self::SCHEMA, ['board_id' => 3.0]));
		$this->assertNotSame([], $validator->validate(self::SCHEMA, ['board_id' => 0]));
	}

	public function testAListIsNotAnObject(): void {
		$this->assertSame(['arguments must be of type object.'], (new SchemaValidator())->validate(self::SCHEMA, [1, 2]));
	}

	private const LIST_SCHEMA = [
		'type' => 'object',
		'properties' => [
			'items' => [
				'type' => 'array',
				'minItems' => 1,
				'maxItems' => 2,
				'description' => 'x',
				'items' => [
					'type' => 'object',
					'properties' => ['name' => ['type' => 'string', 'minLength' => 1, 'description' => 'x']],
					'required' => ['name'],
					'additionalProperties' => false,
				],
			],
		],
		'required' => ['items'],
		'additionalProperties' => false,
	];

	public function testAListOfObjectsPasses(): void {
		$this->assertSame([], (new SchemaValidator())->validate(self::LIST_SCHEMA, ['items' => [['name' => 'a'], ['name' => 'b']]]));
	}

	public function testEachListElementIsCheckedWithItsIndex(): void {
		$errors = (new SchemaValidator())->validate(self::LIST_SCHEMA, ['items' => [['name' => 'a'], ['name' => '', 'x' => 1]]]);

		$this->assertSame([
			'arguments.items[1].name must be at least 1 characters long.',
			'arguments.items[1].x is not a known argument.',
		], $errors);
	}

	public function testListLengthIsBounded(): void {
		$validator = new SchemaValidator();

		$this->assertSame(['arguments.items must have at least 1 items.'], $validator->validate(self::LIST_SCHEMA, ['items' => []]));
		$this->assertSame(['arguments.items must have at most 2 items.'], $validator->validate(self::LIST_SCHEMA, ['items' => [['name' => 'a'], ['name' => 'b'], ['name' => 'c']]]));
	}

	public function testAnObjectIsNotAList(): void {
		$this->assertSame(['arguments.items must be of type array.'], (new SchemaValidator())->validate(self::LIST_SCHEMA, ['items' => ['name' => 'a']]));
	}

	public function testListBoundariesAndBareLists(): void {
		$validator = new SchemaValidator();

		$this->assertSame([], $validator->validate(self::LIST_SCHEMA, ['items' => [['name' => 'a']]]));
		$this->assertSame([], $validator->validate(['type' => 'array'], []));
		$this->assertSame([], $validator->validate(['type' => 'array'], [1, 'a']));
		$this->assertSame([], $validator->validate(['type' => 'object'], []));
	}

	public function testNestedListsNameEachLevel(): void {
		$schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]]]]];

		$this->assertSame(['arguments.a[0][1] must be at least 1.'], (new SchemaValidator())->validate($schema, ['a' => [[1, 0]]]));
	}

	public function testElementsAreNotCheckedWhenTheLengthIsWrong(): void {
		$this->assertSame(
			['arguments.items must have at most 2 items.'],
			(new SchemaValidator())->validate(self::LIST_SCHEMA, ['items' => [['name' => ''], ['name' => ''], ['name' => '']]]),
		);
	}

	public function testUnsupportedItemsKeywordThrowsEvenForAnEmptyList(): void {
		$this->expectException(\LogicException::class);

		(new SchemaValidator())->validate(['type' => 'array', 'items' => ['type' => 'string', 'pattern' => 'x']], []);
	}

	public function testItemsMustBeOneSchemaObject(): void {
		$this->expectException(\LogicException::class);

		(new SchemaValidator())->validate(['type' => 'array', 'items' => [['type' => 'string']]], ['a']);
	}

	public function testItemsKeywordIsCheckedForSupportToo(): void {
		$this->expectException(\LogicException::class);

		(new SchemaValidator())->validate(['type' => 'array', 'items' => ['type' => 'string', 'pattern' => 'x']], ['a']);
	}

	public function testUnsupportedKeywordIsAProgrammingError(): void {
		$this->expectException(\LogicException::class);

		(new SchemaValidator())->validate(['type' => 'object', 'oneOf' => []], []);
	}

	public function testCursorRoundTripsAndRejectsForgeries(): void {
		$this->assertSame(0, Cursor::decode(null));
		$this->assertSame(40, Cursor::decode(Cursor::encode(40)));
		$this->assertNull(Cursor::decode('abc'));
		$this->assertNull(Cursor::decode(base64_encode('o:-1')));
	}

	public function testRowsThatFitStaysUnderTheCap(): void {
		$rows = array_fill(0, 200, ['text' => str_repeat('x', 1000)]);

		$fit = ToolResult::rowsThatFit($rows);

		$this->assertGreaterThan(0, $fit);
		$this->assertLessThan(200, $fit);
		$result = ToolResult::ok(['rows' => array_slice($rows, 0, $fit)]);
		$this->assertLessThan(ToolResult::MAX_BYTES, strlen((string)json_encode($result->toArray())));
	}
}
