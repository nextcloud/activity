<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Activity\Tests\Migration;

use OCA\Activity\Migration\Version9000Date20261216000000;
use OCA\Activity\Tests\TestCase;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\IColumn;
use OCP\DB\Schema\ITable;
use OCP\DB\Types;
use OCP\Migration\IOutput;

/**
 * @see Version9000Date20261216000000
 */
class Version9000Date20261216000000Test extends TestCase {
	public function testCreatesResourceTable(): void {
		$table = $this->createMock(ITable::class);
		$columns = [];
		$table->method('addColumn')
			->willReturnCallback(function (string $name, string $type, array $options) use (&$columns) {
				$columns[$name] = [$type, $options];
				return $this->createMock(IColumn::class);
			});
		$table->expects($this->once())
			->method('setPrimaryKey')
			->with(['id']);
		$indexes = [];
		$table->method('addIndex')
			->willReturnCallback(function (array $indexColumns, string $name) use (&$indexes, $table) {
				$indexes[$name] = $indexColumns;
				return $table;
			});

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('activity_resource')->willReturn(false);
		$schema->expects($this->once())
			->method('createTable')
			->with('activity_resource')
			->willReturn($table);

		$result = (new Version9000Date20261216000000())->changeSchema($this->createMock(IOutput::class), fn (): ISchemaWrapper => $schema, []);

		$this->assertSame($schema, $result);
		$this->assertSame([
			'id' => [Types::BIGINT, ['autoincrement' => true, 'notnull' => true]],
			'activity_id' => [Types::BIGINT, ['notnull' => true]],
			'resource_type' => [Types::STRING, ['notnull' => true, 'length' => 32]],
			'resource_id' => [Types::STRING, ['notnull' => true, 'length' => 64]],
		], $columns);
		$this->assertSame([
			'act_res_type_res_act' => ['resource_type', 'resource_id', 'activity_id'],
			'act_res_activity_id' => ['activity_id'],
		], $indexes);
	}

	public function testSkipsWhenTableExists(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('activity_resource')->willReturn(true);
		$schema->expects($this->never())
			->method('createTable');

		$this->assertNull((new Version9000Date20261216000000())->changeSchema($this->createMock(IOutput::class), fn (): ISchemaWrapper => $schema, []));
	}
}
