<?php

namespace Drupal\Tests\embargo_sync\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\node\Entity\NodeType;

/**
 * Tests that the module installs without the islandora_object content type.
 *
 * @group embargo_sync
 */
#[RunTestsInSeparateProcesses]
class OptionalConfigTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options', 'datetime',
    'file', 'media', 'image', 'search_api', 'context', 'flysystem', 'key', 'jwt', 'serialization', 'islandora', 'islandora_hierarchical_access', 'embargo',
  ];

  public function testInstallsWithoutBundle(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('embargo');
    $this->installEntitySchema('embargo_ip_range');
    $this->installSchema('islandora_hierarchical_access', ['islandora_hierarchical_access_lut']);
    $this->enableModules(['embargo_sync']);
    $this->installConfig(['embargo_sync']);
    $this->assertNotNull(FieldStorageConfig::loadByName('node', 'field_embargo_type'));
    $this->assertNull(FieldConfig::loadByName('node', 'islandora_object', 'field_embargo_type'));
  }

  public function testFieldInstancesCreatedWhenBundleExists(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('embargo');
    $this->installEntitySchema('embargo_ip_range');
    $this->installSchema('islandora_hierarchical_access', ['islandora_hierarchical_access_lut']);
    NodeType::create(['type' => 'islandora_object', 'name' => 'Islandora Object'])->save();
    $this->enableModules(['embargo_sync']);
    $this->installConfig(['embargo_sync']);
    foreach (['type', 'expiration_type', 'expiration_date', 'exempt_ips', 'exempt_users', 'emails'] as $f) {
      $this->assertNotNull(FieldConfig::loadByName('node', 'islandora_object', "field_embargo_$f"), $f);
    }
  }

}
