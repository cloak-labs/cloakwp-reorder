<?php

declare(strict_types=1);

namespace CloakWP\Reorder\Core;

/**
 * Loads and persists post IDs by menu_order, then post_date, then ID.
 */
final class WpdbPostsTable implements PostsTable
{
  /** @var list<string> */
  public const STATUSES = ['publish', 'pending', 'draft', 'private', 'future'];

  /** @var list<int>|null Defer cache invalidation until writes become visible. */
  private ?array $pending = null;

  public function orderedIds(string $postType): array
  {
    global $wpdb;

    $statuses = self::STATUSES;
    $statusPlaceholders = implode(',', array_fill(0, count($statuses), '%s'));

    $base = "SELECT ID FROM {$wpdb->posts}
       WHERE post_type = %s
       AND post_status IN ({$statusPlaceholders})
       ORDER BY menu_order ASC, post_date DESC, ID ASC";

    $locked = $wpdb->get_col(
      $wpdb->prepare($base . ' FOR UPDATE', $postType, ...$statuses),
    );

    if (!is_array($locked) || !empty($wpdb->last_error)) {
      throw new \RuntimeException('Could not lock the post order.');
    }

    return array_values(array_map('intval', $locked));
  }

  public function persist(Sequence $sequence): void
  {
    global $wpdb;

    foreach ($sequence->ids() as $menuOrder => $id) {
      $updated = $wpdb->update(
        $wpdb->posts,
        ['menu_order' => $menuOrder],
        ['ID' => $id],
        ['%d'],
        ['%d'],
      );

      if ($updated === false) {
        throw new \RuntimeException("Could not update the order of post $id.");
      }

      if ($this->pending !== null) {
        $this->pending[] = $id;
      } elseif (function_exists('clean_post_cache')) {
        clean_post_cache($id);
      }
    }
  }

  public function begin(): void
  {
    global $wpdb;
    if ($wpdb->query('START TRANSACTION') === false) {
      throw new \RuntimeException('Post ordering failed during START TRANSACTION.');
    }
    $this->pending = [];
  }

  public function commit(): void
  {
    global $wpdb;
    if ($wpdb->query('COMMIT') === false) {
      throw new \RuntimeException('Post ordering failed during COMMIT.');
    }
    $ids = $this->pending ?? [];
    $this->pending = null;
    if (function_exists('clean_post_cache')) {
      foreach ($ids as $id) {
        clean_post_cache($id);
      }
    }
  }

  public function rollback(): void
  {
    global $wpdb;
    $this->pending = null;
    if ($wpdb->query('ROLLBACK') === false) {
      throw new \RuntimeException('Post ordering failed during ROLLBACK.');
    }
  }
}
