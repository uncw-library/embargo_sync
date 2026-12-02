<?php

namespace Drupal\embargo_sync\Drush\Commands;

use Drupal\embargo_sync\EmbargoSync;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Bulk resync between node embargo fields and Embargo entities.
 */
final class EmbargoSyncCommands extends DrushCommands {

  public function __construct(private readonly EmbargoSync $sync) {
    parent::__construct();
  }

  public static function create(ContainerInterface $container): self {
    return new self($container->get('embargo_sync.sync'));
  }

  #[CLI\Command(name: 'embargo-sync:pull', aliases: ['esp'])]
  #[CLI\Help(description: 'Copy every Embargo entity into its node fields (run once to backfill).')]
  public function pull(): void {
    $this->io()->success('Checked ' . $this->sync->pullAll() . ' embargoes.');
  }

  #[CLI\Command(name: 'embargo-sync:push', aliases: ['esu'])]
  #[CLI\Help(description: 'Create/update Embargo entities from node fields for every node that has them set.')]
  public function push(): void {
    $this->io()->success('Checked ' . $this->sync->pushAll() . ' nodes.');
  }

}
