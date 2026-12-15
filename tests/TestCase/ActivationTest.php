<?php
/**
 * DynamoProvisioner activation and permissions tests
 *
 * Portions licensed to the University Corporation for Advanced Internet
 * Development, Inc. ("UCAID") under one or more contributor license agreements.
 * See the NOTICE file distributed with this work for additional information
 * regarding copyright ownership.
 *
 * UCAID licenses this file to you under the Apache License, Version 2.0
 * (the "License"); you may not use this file except in compliance with the
 * License. You may obtain a copy of the License at:
 *
 * http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 *
 * @link          https://github.com/cilogon/DynamoProvisioner
 * @package       registry-plugin
 * @license       Apache License, Version 2.0 (http://www.apache.org/licenses/LICENSE-2.0)
 */

declare(strict_types=1);

namespace DynamoProvisioner\Test\TestCase;

use App\Lib\Enum\SuspendableStatusEnum;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\TestCase;

/**
 * tests/run.sh sets up Registry on an empty test database and activates the
 * plugin with Registry's own plugin command before this suite runs. These
 * tests check the result, since a schema step can report success without
 * having created anything.
 */
class ActivationTest extends TestCase
{
  /**
   * Registry knows the plugin from the local plugins directory and has
   * activated it.
   */
  public function testPluginIsActive(): void
  {
    $plugin = $this->getTableLocator()
      ->get('Plugins')
      ->find()
      ->where(['plugin' => 'DynamoProvisioner'])
      ->first();

    $this->assertNotNull($plugin, 'Registry has no record of the plugin');
    $this->assertSame('local', $plugin->location);
    $this->assertSame(SuspendableStatusEnum::Active, $plugin->status);
  }

  /**
   * Every table config/plugin.json declares exists after activation, with
   * every declared column and named index.
   */
  public function testEveryDeclaredTableExists(): void
  {
    $json = file_get_contents(dirname(__DIR__, 2) . '/config/plugin.json');
    $tables = json_decode($json, true, flags: JSON_THROW_ON_ERROR)['schema']['tables'];

    $collection = ConnectionManager::get('test')->getSchemaCollection();
    $existing = $collection->listTables();

    foreach ($tables as $name => $table) {
      $this->assertContains($name, $existing, "table $name was not created");

      $schema = $collection->describe($name);

      foreach (array_keys($table['columns']) as $column) {
        $this->assertContains($column, $schema->columns(), "column $name.$column was not created");
      }

      foreach (array_keys($table['indexes'] ?? []) as $index) {
        $this->assertContains($index, $schema->indexes(), "index $index on $name was not created");
      }
    }
  }

  /**
   * Registry 5.3.0 reads table permissions from the "ui" context; without it
   * the target's configuration page fails for every administrator.
   */
  public function testPermissionsAreNestedUnderTheUiContext(): void
  {
    $permissions = $this->getTableLocator()
      ->get('DynamoProvisioner.DynamoProvisioners')
      ->getPermissions();

    $this->assertSame(['ui'], array_keys($permissions));
    $this->assertSame(
      [
        'entity' => [
          'delete' => false,
          'edit' =>   ['platformAdmin', 'coAdmin'],
          'view' =>   ['platformAdmin', 'coAdmin']
        ],
        'table' => [
          'add' =>    false,
          'index' =>  ['platformAdmin', 'coAdmin']
        ]
      ],
      $permissions['ui']
    );
  }
}
