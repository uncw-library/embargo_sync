<?php

namespace Drupal\Tests\embargo_sync\Kernel;

use Drupal\embargo\EmbargoInterface;
use Drupal\embargo\Entity\IpRange;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;

/**
 * Tests the two-way sync between node embargo fields and Embargo entities.
 *
 * @group embargo_sync
 */
#[RunTestsInSeparateProcesses]
class EmbargoSyncTest extends KernelTestBase {

  use UserCreationTrait;

  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options', 'datetime',
    'file', 'media', 'image', 'search_api', 'context', 'flysystem', 'key', 'jwt', 'serialization', 'islandora', 'islandora_hierarchical_access', 'embargo',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('embargo');
    $this->installEntitySchema('embargo_ip_range');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('islandora_hierarchical_access', ['islandora_hierarchical_access_lut']);
    $this->installConfig(['node', 'filter']);
    NodeType::create(['type' => 'islandora_object', 'name' => 'Islandora Object'])->save();
    $this->enableModules(['embargo_sync']);
    $this->installConfig(['embargo_sync']);
    $this->setUpCurrentUser(['uid' => 1], [], FALSE);
  }

  protected function embargoes(NodeInterface $node): array {
    return array_values($this->container->get('entity_type.manager')->getStorage('embargo')
      ->loadByProperties(['embargoed_node' => $node->id()]));
  }

  protected function fresh(NodeInterface $node): NodeInterface {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache([$node->id()]);
    return Node::load($node->id());
  }

  protected function createNode(array $values = []): NodeInterface {
    $node = Node::create($values + ['type' => 'islandora_object', 'title' => $this->randomString(), 'status' => 1]);
    $node->save();
    return $node;
  }

  public function testNodeFieldsCreateAndUpdateEmbargo(): void {
    $node = $this->createNode([
      'field_embargo_type' => 'files',
      'field_embargo_expiration_type' => 'scheduled',
      'field_embargo_expiration_date' => '2090-05-05',
    ]);
    $e = $this->embargoes($node);
    $this->assertCount(1, $e);
    $this->assertEquals(EmbargoInterface::EMBARGO_TYPE_FILE, $e[0]->get('embargo_type')->value);
    $this->assertEquals(EmbargoInterface::EXPIRATION_TYPE_SCHEDULED, $e[0]->get('expiration_type')->value);
    $this->assertEquals('2090-05-05', $e[0]->get('expiration_date')->value);

    $node = $this->fresh($node);
    $node->set('field_embargo_type', 'node');
    $node->set('field_embargo_expiration_type', 'indefinite');
    $node->save();
    $e = $this->embargoes($node);
    $this->assertCount(1, $e, 'Editing updates the embargo, not a second one.');
    $this->assertEquals(EmbargoInterface::EMBARGO_TYPE_NODE, $e[0]->get('embargo_type')->value);
    $this->assertEquals(EmbargoInterface::EXPIRATION_TYPE_INDEFINITE, $e[0]->get('expiration_type')->value);
  }

  public function testClearingNodeFieldsDeletesEmbargo(): void {
    $node = $this->createNode(['field_embargo_type' => 'files', 'field_embargo_expiration_type' => 'indefinite']);
    $this->assertCount(1, $this->embargoes($node));
    $node = $this->fresh($node);
    $node->set('field_embargo_type', NULL);
    $node->save();
    $this->assertCount(0, $this->embargoes($node));
  }

  public function testEmbargoEditUpdatesNodeFields(): void {
    $node = $this->createNode(['field_embargo_type' => 'files', 'field_embargo_expiration_type' => 'scheduled', 'field_embargo_expiration_date' => '2090-01-01']);
    $e = $this->embargoes($node)[0];
    $e->set('embargo_type', EmbargoInterface::EMBARGO_TYPE_NODE);
    $e->set('expiration_type', EmbargoInterface::EXPIRATION_TYPE_INDEFINITE);
    $e->save();
    $node = $this->fresh($node);
    $this->assertEquals('node', $node->get('field_embargo_type')->value);
    $this->assertEquals('indefinite', $node->get('field_embargo_expiration_type')->value);
    $this->assertCount(1, $this->embargoes($node), 'No duplicate created (no loop).');
  }

  public function testEmbargoCreatedAndDeletedInUiUpdatesNodeFields(): void {
    $node = $this->createNode();
    $e = $this->container->get('entity_type.manager')->getStorage('embargo')->create([
      'embargoed_node' => $node->id(),
      'embargo_type' => EmbargoInterface::EMBARGO_TYPE_FILE,
      'expiration_type' => EmbargoInterface::EXPIRATION_TYPE_INDEFINITE,
    ]);
    $e->save();
    $this->assertEquals('files', $this->fresh($node)->get('field_embargo_type')->value);
    $e->delete();
    $this->assertTrue($this->fresh($node)->get('field_embargo_type')->isEmpty());
  }

  public function testIpRangeLabelAndUsernamesResolve(): void {
    $range = IpRange::create(['label' => 'on-campus', 'ranges' => '10.0.0.0/8']);
    $range->save();
    $user = User::create(['name' => 'exempt_user', 'mail' => 'e@example.com', 'status' => 1]);
    $user->save();
    $node = $this->createNode([
      'field_embargo_type' => 'files',
      'field_embargo_expiration_type' => 'indefinite',
      'field_embargo_exempt_ips' => 'on-campus',
      'field_embargo_exempt_users' => ['exempt_user', 'no_such_user'],
    ]);
    $e = $this->embargoes($node)[0];
    $this->assertEquals($range->id(), $e->get('exempt_ips')->target_id);
    $this->assertEquals([$user->id()], array_column($e->get('exempt_users')->getValue(), 'target_id'), 'Unknown usernames are ignored.');

    // Changing the embargo in the UI writes labels/usernames back to the node.
    $e->set('exempt_ips', NULL);
    $e->save();
    $this->assertTrue($this->fresh($node)->get('field_embargo_exempt_ips')->isEmpty());
  }

  public function testUnknownRangeLabelIsIgnored(): void {
    $node = $this->createNode(['field_embargo_type' => 'files', 'field_embargo_expiration_type' => 'indefinite', 'field_embargo_exempt_ips' => 'nope']);
    $this->assertNull($this->embargoes($node)[0]->get('exempt_ips')->target_id);
  }

  public function testNodeDeleteRemovesEmbargo(): void {
    $node = $this->createNode(['field_embargo_type' => 'files', 'field_embargo_expiration_type' => 'indefinite']);
    $nid = $node->id();
    $node->delete();
    $left = $this->container->get('entity_type.manager')->getStorage('embargo')->loadByProperties(['embargoed_node' => $nid]);
    $this->assertCount(0, $left);
  }

  public function testNodeWithNoEmbargoFieldsLeavesAdminEmbargoAlone(): void {
    $node = $this->createNode();
    $e = $this->container->get('entity_type.manager')->getStorage('embargo')->create([
      'embargoed_node' => $node->id(),
      'embargo_type' => EmbargoInterface::EMBARGO_TYPE_FILE,
      'expiration_type' => EmbargoInterface::EXPIRATION_TYPE_INDEFINITE,
    ]);
    $e->save();
    // Saving the node again (title change only) must keep the embargo.
    $node = $this->fresh($node);
    $node->setTitle('changed');
    $node->save();
    $this->assertCount(1, $this->embargoes($node));
  }

  public function testOnlyLowestIdEmbargoIsManaged(): void {
    $node = $this->createNode(['field_embargo_type' => 'files', 'field_embargo_expiration_type' => 'indefinite']);
    $storage = $this->container->get('entity_type.manager')->getStorage('embargo');
    $second = $storage->create([
      'embargoed_node' => $node->id(),
      'embargo_type' => EmbargoInterface::EMBARGO_TYPE_NODE,
      'expiration_type' => EmbargoInterface::EXPIRATION_TYPE_INDEFINITE,
    ]);
    $second->save();
    $this->assertEquals('files', $this->fresh($node)->get('field_embargo_type')->value, 'A non-primary embargo does not overwrite the node fields.');
    $this->assertCount(2, $this->embargoes($node));
  }

}
