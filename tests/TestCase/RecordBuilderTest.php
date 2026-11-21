<?php
/**
 * DynamoProvisioner record builder tests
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

use App\Lib\Enum\StatusEnum;
use App\Lib\Enum\SuspendableStatusEnum;
use App\Model\Entity\Group;
use App\Model\Entity\GroupMember;
use App\Model\Entity\Person;
use App\Model\Entity\PersonRole;
use App\Model\Entity\TAndCAgreement;
use App\Model\Entity\Type;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Cake\ORM\Entity;
use Cake\TestSuite\TestCase;

/**
 * The DynamoDB item built from Registry 5 provisioning data carries the
 * attribute names and shapes the Registry 4 plugin wrote, since the deployed
 * QDL reads those. Nothing here contacts DynamoDB: the item is built and
 * inspected, never sent.
 */
class RecordBuilderTest extends TestCase
{
  /**
   * Rows written by a test are rolled back afterwards.
   */
  protected function setUp(): void
  {
    parent::setUp();
    ConnectionManager::get('test')->begin();
  }

  protected function tearDown(): void
  {
    ConnectionManager::get('test')->rollback();
    parent::tearDown();
  }

  /**
   * Build the DynamoDB item for a Person the way provisioning does, for a
   * target with no attribute maps.
   *
   * @param  Person $person Person entity in provisioning data form
   * @return array          DynamoDB item
   */
  protected function buildItem(Person $person): array
  {
    $table = $this->getTableLocator()->get('DynamoProvisioner.DynamoProvisioners');

    $target = new Entity([
      'id' => 999999,
      'partition_key' => 'pk',
      'sort_key' => null
    ]);

    $method = new \ReflectionMethod($table, 'marshallUserItem');

    return $method->invoke($table, $target, $person, ['partition_key' => 'jdoe'], 1);
  }

  /**
   * A Person with only an Active status, as provisioning delivers it.
   *
   * @param  array  $fields Further Person fields
   * @return Person
   */
  protected function person(array $fields = []): Person
  {
    return new Person($fields + [
      'id' => 101,
      'co_id' => 1,
      'status' => StatusEnum::Active,
      'group_members' => [],
      'person_roles' => []
    ]);
  }

  /**
   * A valid Group membership.
   *
   * @param  int      $groupId       Group ID
   * @param  string   $name          Group name
   * @param  int|null $ownersGroupId ID of the Group's owners group
   * @return GroupMember
   */
  protected function membership(int $groupId, string $name, ?int $ownersGroupId): GroupMember
  {
    return new GroupMember([
      'id' => 800 + $groupId,
      'person_id' => 101,
      'group_id' => $groupId,
      'group' => new Group([
        'id' => $groupId,
        'name' => $name,
        'owners_group_id' => $ownersGroupId
      ])
    ]);
  }

  /**
   * The role entries of an item, keyed as they are written.
   */
  protected function roles(array $item): array
  {
    return array_map(fn($r) => $r['M'], $item['cm_roles']['L']);
  }

  public function testRoleOrganizationAndDepartmentAreWrittenAsCmOAndCmOu(): void
  {
    $item = $this->buildItem($this->person([
      'person_roles' => [
        new PersonRole([
          'status' => StatusEnum::Active,
          'title' => 'Professor',
          'organization' => 'Example University',
          'department' => 'Physics',
          'affiliation_type' => new Type(['value' => 'faculty'])
        ])
      ]
    ]));

    $roles = $this->roles($item);

    $this->assertCount(1, $roles);
    $this->assertSame(['S' => 'Example University'], $roles[0]['cm_o']);
    $this->assertSame(['S' => 'Physics'], $roles[0]['cm_ou']);
    $this->assertSame(['S' => 'Professor'], $roles[0]['cm_title']);
  }

  public function testOwnerFlagIsSetOnlyForTheGroupThePersonOwns(): void
  {
    // The Person is in "Owned Group" and in its owners group, and in
    // "Other Group" but not in that group's owners group.
    $item = $this->buildItem($this->person([
      'group_members' => [
        $this->membership(10, 'Owned Group', 11),
        $this->membership(11, 'CO:owners:Owned Group', null),
        $this->membership(20, 'Other Group', 21)
      ]
    ]));

    $owner = [];
    foreach ($item['cm_memberships']['L'] as $m) {
      $owner[$m['M']['cm_name']['S']] = $m['M']['cm_owner'];
    }

    $this->assertSame(
      [
        'Owned Group' => ['BOOL' => true],
        'CO:owners:Owned Group' => ['BOOL' => false],
        'Other Group' => ['BOOL' => false]
      ],
      $owner
    );
  }

  public function testSshKeyIsWrittenAsTypeKeyCommentInAStringSet(): void
  {
    $item = $this->buildItem($this->person([
      'ssh_keys' => [
        new Entity([
          'id' => 1501,
          'ssh_key_authenticator_id' => 2,
          'person_id' => 101,
          'type' => 'ssh-ed25519',
          'skey' => 'AAAAC3NzaC1lZDI1NTE5AAAAIG',
          'comment' => 'jdoe@laptop'
        ])
      ]
    ]));

    $this->assertSame(
      ['SS' => ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIG jdoe@laptop']],
      $item['cm_sshkeys']
    );
  }

  public function testTermsAgreementIsWrittenWithDescriptionStatusAndEpochTime(): void
  {
    $termsTable = $this->getTableLocator()->get('TermsAndConditions');
    $terms = $termsTable->newEntity([
      'co_id' => $this->getTableLocator()->get('Cos')->find()->firstOrFail()->id,
      'description' => 'Acceptable Use Policy',
      'url' => 'https://example.org/aup',
      'status' => SuspendableStatusEnum::Active
    ], ['validate' => false]);
    $termsTable->saveOrFail($terms, ['checkRules' => false]);

    $item = $this->buildItem($this->person([
      't_and_c_agreements' => [
        new TAndCAgreement([
          'id' => 1201,
          'person_id' => 101,
          'terms_and_conditions_id' => $terms->id,
          'agreement_time' => new DateTime('2024-01-05 10:20:30', 'UTC'),
          'identifier' => 'jdoe@example.org'
        ])
      ]
    ]));

    $this->assertSame(
      [
        'L' => [
          [
            'M' => [
              'cm_description' => ['S' => 'Acceptable Use Policy'],
              'cm_status' => ['S' => 'Active'],
              'cm_agreement_time' => ['N' => '1704450030']
            ]
          ]
        ]
      ],
      $item['cm_tandc_agreements']
    );
  }

  public function testPersonWithNoneOfTheseGetsNoneOfThoseAttributes(): void
  {
    // When an SSH key authenticator is configured but the Person has no key,
    // provisioning delivers a placeholder entity carrying only the
    // authenticator ID and status.
    $item = $this->buildItem($this->person([
      'group_members' => [$this->membership(20, 'Other Group', 21)],
      'person_roles' => [
        new PersonRole([
          'status' => StatusEnum::Active,
          'affiliation_type' => new Type(['value' => 'member'])
        ])
      ],
      'ssh_keys' => [new Entity(['authenticator_id' => 2])],
      't_and_c_agreements' => []
    ]));

    $roles = $this->roles($item);

    $this->assertArrayNotHasKey('cm_o', $roles[0]);
    $this->assertArrayNotHasKey('cm_ou', $roles[0]);
    $this->assertSame(['BOOL' => false], $item['cm_memberships']['L'][0]['M']['cm_owner']);
    $this->assertArrayNotHasKey('cm_sshkeys', $item);
    $this->assertArrayNotHasKey('cm_tandc_agreements', $item);
  }

  public function testNoUnixClusterAttributeIsWritten(): void
  {
    // Registry 5 has no Unix cluster source, so even data shaped like a
    // Registry 4 Unix cluster account is not written.
    $item = $this->buildItem($this->person([
      'unix_cluster_accounts' => [
        new Entity([
          'status' => StatusEnum::Active,
          'username' => 'jdoe',
          'uid' => 5001
        ])
      ]
    ]));

    $this->assertArrayNotHasKey('cm_unix_cluster_accounts', $item);
  }
}
