<?php

namespace Drupal\embargo_sync;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\embargo\EmbargoInterface;
use Drupal\node\NodeInterface;

/**
 * Two-way sync between node embargo fields and Embargo entities.
 *
 * One embargo per node is managed (the lowest-id embargo of that node). Any
 * further embargoes on the node are left untouched. A write is made only when
 * values differ, and a re-entrancy flag stops the two directions looping.
 *
 * Node fields: field_embargo_type (files|node, empty = no embargo),
 * field_embargo_expiration_type (indefinite|scheduled),
 * field_embargo_expiration_date, field_embargo_exempt_ips (embargo_ip_range),
 * field_embargo_exempt_users (user), field_embargo_emails.
 */
class EmbargoSync {

  const TYPES = ['files' => EmbargoInterface::EMBARGO_TYPE_FILE, 'node' => EmbargoInterface::EMBARGO_TYPE_NODE];
  const EXPIRATIONS = ['indefinite' => EmbargoInterface::EXPIRATION_TYPE_INDEFINITE, 'scheduled' => EmbargoInterface::EXPIRATION_TYPE_SCHEDULED];

  protected bool $busy = FALSE;

  /** @var int[] */
  protected array $deleting = [];

  public function __construct(protected EntityTypeManagerInterface $etm) {}

  public function markDeleting(int $nid): void {
    $this->deleting[$nid] = $nid;
  }

  protected function primaryEmbargo(int $nid, ?int $excludeId = NULL): ?EmbargoInterface {
    $q = $this->etm->getStorage('embargo')->getQuery()->accessCheck(FALSE)
      ->condition('embargoed_node', $nid)->sort('id')->range(0, 1);
    if ($excludeId) {
      $q->condition('id', $excludeId, '<>');
    }
    $ids = $q->execute();
    return $ids ? $this->etm->getStorage('embargo')->load(reset($ids)) : NULL;
  }

  /** Normalised values from node fields, or NULL when no embargo is set. */
  protected function fromNode(NodeInterface $node): ?array {
    if (!$node->hasField('field_embargo_type') || $node->get('field_embargo_type')->isEmpty()) {
      return NULL;
    }
    $exp = $node->get('field_embargo_expiration_type')->value ?: 'indefinite';
    $users = $this->userIds(array_column($node->get('field_embargo_exempt_users')->getValue(), 'value'));
    $emails = array_column($node->get('field_embargo_emails')->getValue(), 'value');
    sort($users);
    sort($emails);
    return [
      'type' => self::TYPES[$node->get('field_embargo_type')->value],
      'exp' => self::EXPIRATIONS[$exp],
      'date' => $exp === 'scheduled' ? ($node->get('field_embargo_expiration_date')->value ?: NULL) : NULL,
      'ip' => $this->rangeId($node->get('field_embargo_exempt_ips')->value),
      'users' => $users,
      'emails' => $emails,
    ];
  }

  protected function rangeId(?string $label): ?int {
    if ($label === NULL || trim($label) === '') {
      return NULL;
    }
    $ids = $this->etm->getStorage('embargo_ip_range')->getQuery()->accessCheck(FALSE)->condition('label', trim($label))->execute();
    if (!$ids) {
      \Drupal::logger('embargo_sync')->warning('Unknown embargo IP range label @l ignored.', ['@l' => $label]);
      return NULL;
    }
    return (int) reset($ids);
  }

  protected function userIds(array $names): array {
    $ids = [];
    foreach ($names as $name) {
      $found = $this->etm->getStorage('user')->loadByProperties(['name' => trim($name)]);
      if ($found) {
        $ids[] = (int) reset($found)->id();
      }
      else {
        \Drupal::logger('embargo_sync')->warning('Unknown username @u ignored.', ['@u' => $name]);
      }
    }
    return array_values(array_unique($ids));
  }

  protected function fromEmbargo(EmbargoInterface $e): array {
    $users = array_map('intval', array_column($e->get('exempt_users')->getValue(), 'target_id'));
    $emails = array_column($e->get('additional_emails')->getValue(), 'value');
    sort($users);
    sort($emails);
    $exp = (int) $e->get('expiration_type')->value;
    return [
      'type' => (int) $e->get('embargo_type')->value,
      'exp' => $exp,
      'date' => $exp === EmbargoInterface::EXPIRATION_TYPE_SCHEDULED ? ($e->get('expiration_date')->value ?: NULL) : NULL,
      'ip' => $e->get('exempt_ips')->target_id ? (int) $e->get('exempt_ips')->target_id : NULL,
      'users' => $users,
      'emails' => $emails,
    ];
  }

  /** Node fields -> Embargo entity. */
  public function nodeToEmbargo(EntityInterface $node): void {
    if ($this->busy || !$node instanceof NodeInterface || !$node->hasField('field_embargo_type')) {
      return;
    }
    $this->busy = TRUE;
    try {
      $want = $this->fromNode($node);
      $existing = $this->primaryEmbargo((int) $node->id());
      if ($want === NULL) {
        // Only delete when the fields were cleared by this save; empty fields on
        // an untouched node must not wipe an embargo made in the admin UI.
        $orig = method_exists($node, 'getOriginal') ? $node->getOriginal() : ($node->original ?? NULL);
        if ($existing && $orig instanceof NodeInterface && !$orig->get('field_embargo_type')->isEmpty()) {
          $existing->delete();
        }
        return;
      }
      if ($existing && $this->fromEmbargo($existing) === $want) {
        return;
      }
      $e = $existing ?: $this->etm->getStorage('embargo')->create(['embargoed_node' => $node->id()]);
      $e->set('embargo_type', $want['type']);
      $e->set('expiration_type', $want['exp']);
      $e->set('expiration_date', $want['date']);
      $e->set('exempt_ips', $want['ip']);
      $e->set('exempt_users', $want['users']);
      $e->set('additional_emails', $want['emails']);
      $e->save();
    }
    finally {
      $this->busy = FALSE;
    }
  }

  /** Embargo entity -> node fields. $deleted: the embargo is going away. */
  public function embargoToNode(EntityInterface $embargo, bool $deleted = FALSE): void {
    if ($this->busy || !$embargo instanceof EmbargoInterface) {
      return;
    }
    $nid = (int) $embargo->get('embargoed_node')->target_id;
    if (!$nid || isset($this->deleting[$nid])) {
      return;
    }
    $node = $this->etm->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface || !$node->hasField('field_embargo_type')) {
      return;
    }
    $primary = $this->primaryEmbargo($nid, $deleted ? (int) $embargo->id() : NULL);
    // Ignore changes to a non-primary embargo.
    if (!$deleted && $primary && (int) $primary->id() !== (int) $embargo->id()) {
      return;
    }
    $this->busy = TRUE;
    try {
      if (!$primary) {
        if ($node->get('field_embargo_type')->isEmpty()) {
          return;
        }
        foreach (['field_embargo_type', 'field_embargo_expiration_type', 'field_embargo_expiration_date', 'field_embargo_exempt_ips', 'field_embargo_exempt_users', 'field_embargo_emails'] as $f) {
          $node->set($f, NULL);
        }
        $node->save();
        return;
      }
      if ($this->fromNode($node) === $this->fromEmbargo($primary)) {
        return;
      }
      $v = $this->fromEmbargo($primary);
      $node->set('field_embargo_type', array_search($v['type'], self::TYPES));
      $node->set('field_embargo_expiration_type', array_search($v['exp'], self::EXPIRATIONS));
      $node->set('field_embargo_expiration_date', $v['date']);
      $range = $v['ip'] ? $this->etm->getStorage('embargo_ip_range')->load($v['ip']) : NULL;
      $node->set('field_embargo_exempt_ips', $range ? $range->label() : NULL);
      $names = [];
      foreach ($v['users'] as $uid) {
        if ($u = $this->etm->getStorage('user')->load($uid)) {
          $names[] = $u->getAccountName();
        }
      }
      $node->set('field_embargo_exempt_users', $names);
      $node->set('field_embargo_emails', $v['emails']);
      $node->save();
    }
    finally {
      $this->busy = FALSE;
    }
  }

  /** Backfill: embargoes -> node fields for every embargoed node. */
  public function pullAll(): int {
    $n = 0;
    foreach ($this->etm->getStorage('embargo')->loadMultiple() as $e) {
      $this->embargoToNode($e);
      $n++;
    }
    return $n;
  }

  /** Push: node fields -> embargoes for every node that has them set. */
  public function pushAll(): int {
    $nids = $this->etm->getStorage('node')->getQuery()->accessCheck(FALSE)->exists('field_embargo_type')->execute();
    foreach ($this->etm->getStorage('node')->loadMultiple($nids) as $node) {
      $this->nodeToEmbargo($node);
    }
    return count($nids);
  }

}
