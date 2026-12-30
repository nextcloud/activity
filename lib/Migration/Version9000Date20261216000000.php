<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Activity\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Create `activity_resource`, a 1:n side table linking an activity to the
 * resources it belongs to (e.g. the owning team, `resource_type = 'owner'`), so team
 * streams can be filtered locally without joining foreign tables at read time.
 */
class Version9000Date20261216000000 extends SimpleMigrationStep {
	/**
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('activity_resource')) {
			return null;
		}

		$table = $schema->createTable('activity_resource');
		$table->addColumn('id', Types::BIGINT, [
			'autoincrement' => true,
			'notnull' => true,
		]);
		$table->addColumn('activity_id', Types::BIGINT, [
			'notnull' => true,
		]);
		$table->addColumn('resource_type', Types::STRING, [
			'notnull' => true,
			'length' => 32,
		]);
		$table->addColumn('resource_id', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['resource_type', 'resource_id', 'activity_id'], 'act_res_type_res_act');
		$table->addIndex(['activity_id'], 'act_res_activity_id');

		return $schema;
	}
}
