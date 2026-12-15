<?php
/**
 * DynamoProvisioner delete tests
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
 * @link          https://www.internet2.edu/comanage COmanage Project
 * @package       registry-plugins
 * @since         COmanage Registry v5.3.0
 * @license       Apache License, Version 2.0 (http://www.apache.org/licenses/LICENSE-2.0)
 */

declare(strict_types = 1);

namespace DynamoProvisioner\Test\TestCase;

use App\Lib\Enum\ProvisioningEligibilityEnum;
use App\Lib\Enum\ProvisioningStatusEnum;
use App\Lib\Enum\StatusEnum;
use App\Model\Entity\Identifier;
use App\Model\Entity\Person;
use App\Model\Entity\ProvisioningTarget;
use App\Model\Entity\Type;
use Aws\CommandInterface;
use Aws\Credentials\Credentials;
use Aws\DynamoDb\DynamoDbClient;
use Aws\MockHandler;
use Aws\Result;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use DynamoProvisioner\Model\Table\DynamoProvisionersTable;

/**
 * The DynamoDB client of these tests: it records every command and answers
 * each with an empty result, so nothing is sent to AWS.
 */
class RecordingDynamoProvisionersTable extends DynamoProvisionersTable
{
  /**
   * @var array<int, CommandInterface> The commands sent, in order
   */
  public array $commands = [];

  /**
   * Install a client whose handler records the commands instead of sending them.
   *
   * @param  object $provisioningTarget Provisioning target configuration
   */
  protected function createClient(object $provisioningTarget): void
  {
    $handler = new MockHandler();

    for ($i = 0; $i < 10; $i++) {
      $handler->append(function (CommandInterface $command): Result {
        $this->commands[] = $command;

        return new Result([]);
      });
    }

    $this->tableName = $provisioningTarget->table_name;
    $this->client = new DynamoDbClient([
      'credentials' => new Credentials('test', 'test'),
      'region' => $provisioningTarget->aws_region,
      'version' => 'latest',
      'handler' => $handler,
    ]);
  }
}

/**
 * A Person who is deleted, soft or hard, has the DynamoDB items of their
 * saved keys deleted and the saved keys removed; a Person whose key changes
 * has the item of the old key deleted. Saved keys are read back as
 * DynamoProvisionerKey entities, which is what reaches the delete.
 */
class DeleteItemTest extends TestCase
{
  private const CO_ID = 1;
  private const TABLE = 'test-table';
  private const TEMPLATE = 'identifier#oidcsub#(I/oidcsub)';

  private RecordingDynamoProvisionersTable $provisioners;
  private ProvisioningTarget $target;
  private int $personId;

  /**
   * Store a Provisioning Target with its DynamoProvisioner configuration and
   * a Person, inside a transaction rolled back afterwards.
   */
  protected function setUp(): void
  {
    parent::setUp();
    $cxn = ConnectionManager::get('test');
    $cxn->begin();
    $now = DateTime::now();

    $cxn->insert('provisioning_targets', [
      'co_id' => self::CO_ID,
      'description' => 'DeleteItemTest target',
      'plugin' => 'DynamoProvisioner.DynamoProvisioners',
      'status' => 'A',
      'created' => $now,
      'modified' => $now,
    ], ['created' => 'datetime', 'modified' => 'datetime']);
    $targetId = (int)$cxn->selectQuery('max(id) AS id', 'provisioning_targets')->execute()->fetch('assoc')['id'];

    $cxn->insert('people', [
      'co_id' => self::CO_ID,
      'status' => StatusEnum::Active,
      'created' => $now,
      'modified' => $now,
    ], ['created' => 'datetime', 'modified' => 'datetime']);
    $this->personId = (int)$cxn->selectQuery('max(id) AS id', 'people')->execute()->fetch('assoc')['id'];

    $this->provisioners = $this->getTableLocator()->get('DeleteItemTestProvisioners', [
      'className' => RecordingDynamoProvisionersTable::class,
      'table' => 'dynamo_provisioners',
    ]);

    $cxn->insert('dynamo_provisioners', [
      'provisioning_target_id' => $targetId,
      'aws_region' => 'us-east-2',
      'aws_access_key' => 'test',
      'aws_secret_key' => 'test',
      'table_name' => self::TABLE,
      'partition_key' => 'PartitionKey',
      'partition_key_template' => self::TEMPLATE,
      'duplicate_item' => false,
      'created' => $now,
      'modified' => $now,
    ], ['created' => 'datetime', 'modified' => 'datetime', 'duplicate_item' => 'boolean']);
    $config = $this->provisioners->find()->where(['provisioning_target_id' => $targetId])->firstOrFail();

    $this->target = new ProvisioningTarget(['id' => $targetId, 'co_id' => self::CO_ID]);
    $this->target->dynamo_provisioner = $config;
  }

  protected function tearDown(): void
  {
    ConnectionManager::get('test')->rollback();
    parent::tearDown();
  }

  /**
   * Save a key for the Person, as a first provisioning does.
   *
   * @param  string $partitionKey The partition key value
   */
  private function saveKey(string $partitionKey): void
  {
    $keys = $this->provisioners->DynamoProvisionerKeys;
    $keys->saveOrFail($keys->newEntity([
      'dynamo_provisioner_id' => $this->target->dynamo_provisioner->id,
      'person_id' => $this->personId,
      'partition_key' => $partitionKey,
      'sort_key' => null,
    ], ['validate' => false]));
  }

  /**
   * The Person's saved partition keys.
   *
   * @return array<int, string>
   */
  private function savedKeys(): array
  {
    return array_map(
      fn($k) => $k->partition_key,
      $this->provisioners->DynamoProvisionerKeys->getSavedKeysByPersonId(
        $this->personId,
        $this->target->dynamo_provisioner->id
      )
    );
  }

  /**
   * The Person in provisioning data form.
   *
   * @param  string|null $oidcsub An oidcsub Identifier, if any
   * @return Person
   */
  private function person(?string $oidcsub = null): Person
  {
    $identifiers = [];

    if ($oidcsub !== null) {
      $identifiers[] = new Identifier([
        'identifier' => $oidcsub,
        'type' => new Type(['attribute' => 'Identifiers.type', 'value' => 'oidcsub']),
      ]);
    }

    return new Person([
      'id' => $this->personId,
      'co_id' => self::CO_ID,
      'status' => StatusEnum::Active,
      'identifiers' => $identifiers,
      'group_members' => [],
      'person_roles' => [],
    ]);
  }

  /**
   * The name and key of each command sent.
   *
   * @return array<int, array{0: string, 1: string|null}>
   */
  private function sent(): array
  {
    return array_map(
      fn(CommandInterface $c) => [
        $c->getName(),
        $c['Key']['PartitionKey']['S'] ?? $c['Item']['PartitionKey']['S'] ?? null,
      ],
      $this->provisioners->commands
    );
  }

  /**
   * Provision the Person with an eligibility.
   *
   * @param  string $eligibility Provisioning Eligibility Enum
   * @param  Person $person      Provisioning data
   * @return array               provision()'s result
   */
  private function provision(string $eligibility, Person $person): array
  {
    return $this->provisioners->provision(
      provisioningTarget: $this->target,
      className: 'People',
      data: $person,
      eligibility: $eligibility
    );
  }

  public function testADeletedPersonHasTheItemOfTheirSavedKeyDeleted(): void
  {
    $this->saveKey('identifier#oidcsub#sub-1');

    $result = $this->provision(ProvisioningEligibilityEnum::Deleted, $this->person(oidcsub: 'sub-1'));

    $this->assertSame(ProvisioningStatusEnum::Provisioned, $result['status'], $result['comment']);
    $this->assertSame([['DeleteItem', 'identifier#oidcsub#sub-1']], $this->sent());
    $this->assertSame(self::TABLE, $this->provisioners->commands[0]['TableName']);
    $this->assertSame([], $this->savedKeys());
  }

  public function testAnExpungedPersonHasTheItemOfTheirSavedKeyDeleted(): void
  {
    $this->saveKey('identifier#oidcsub#sub-1');

    $result = $this->provision(ProvisioningEligibilityEnum::Expunged, $this->person(oidcsub: 'sub-1'));

    $this->assertSame(ProvisioningStatusEnum::Provisioned, $result['status'], $result['comment']);
    $this->assertSame([['DeleteItem', 'identifier#oidcsub#sub-1']], $this->sent());
    $this->assertSame([], $this->savedKeys());
  }

  public function testAChangedKeyPutsTheNewItemAndDeletesTheOldOne(): void
  {
    $this->saveKey('identifier#oidcsub#sub-old');

    $result = $this->provision(ProvisioningEligibilityEnum::Eligible, $this->person(oidcsub: 'sub-new'));

    $this->assertSame(ProvisioningStatusEnum::Provisioned, $result['status'], $result['comment']);
    $this->assertSame(
      [['PutItem', 'identifier#oidcsub#sub-new'], ['DeleteItem', 'identifier#oidcsub#sub-old']],
      $this->sent()
    );
    $this->assertSame(['identifier#oidcsub#sub-new'], $this->savedKeys());
  }
}
