<?php

declare(strict_types=1);

namespace CloakWP\Reorder\Tests;

use CloakWP\Reorder\Core\Sequence;
use CloakWP\Reorder\Core\WpdbPostsTable;
use PHPUnit\Framework\TestCase;

final class WpdbPostsTableTest extends TestCase
{
  protected function setUp(): void
  {
    WpStubs::reset();
    $GLOBALS['wpdb'] = new FakeWpdb();
  }

  protected function tearDown(): void
  {
    unset($GLOBALS['wpdb']);
  }

  public function testFailedWritesAndLocksAbortTheTransaction(): void
  {
    foreach (['START TRANSACTION', 'lock', 'update', 'COMMIT'] as $operation) {
      $db = $GLOBALS['wpdb'] = new FakeWpdb();
      $db->failure = $operation;
      try {
        (new \CloakWP\Reorder\Core\PostSequenceRepository())->applyPage('page', [5, 4], 1, 2);
        self::fail("Expected $operation to fail.");
      } catch (\RuntimeException $exception) {
        self::assertSame([], WpStubs::$cleanedPostIds);
        self::assertSame($operation === 'START TRANSACTION' ? $operation : 'ROLLBACK', end($db->commands));
      }
    }
  }

  public function testZeroRowsChangedIsSuccessful(): void
  {
    $GLOBALS['wpdb']->affected = 0;
    (new \CloakWP\Reorder\Core\PostSequenceRepository())->applyPage('page', [4, 5], 1, 2);
    self::assertSame(['START TRANSACTION', 'COMMIT'], $GLOBALS['wpdb']->commands);
  }

  public function testPersistRenumbersMenuOrderAndClearsPostCaches(): void
  {
    $table = new WpdbPostsTable();
    $table->persist(new Sequence([4, 5, 6]));

    $this->assertSame(
      [
        ['ID' => 4, 'menu_order' => 0],
        ['ID' => 5, 'menu_order' => 1],
        ['ID' => 6, 'menu_order' => 2],
      ],
      $GLOBALS['wpdb']->updates,
    );
    $this->assertSame([4, 5, 6], WpStubs::$cleanedPostIds);
  }
}

final class FakeWpdb
{
  public string $failure = '';
  public int $affected = 1;
  public array $commands = [];

  public function query($sql): bool
  {
    $this->commands[] = $sql;
    return $this->failure !== $sql;
  }

  public function prepare($sql, ...$args): string { return $sql; }

  public function get_col($sql): array
  {
    $this->last_error = $this->failure === 'lock' ? 'lock failed' : '';
    return [4, 5];
  }

  public string $posts = 'wp_posts';
  public string $last_error = '';

  /** @var list<array{ID: int, menu_order: int}> */
  public array $updates = [];

  public function update($table, $data, $where, $format = null, $whereFormat = null): int|false
  {
    $this->updates[] = [
      'ID' => (int) $where['ID'],
      'menu_order' => (int) $data['menu_order'],
    ];

    return $this->failure === 'update' ? false : $this->affected;
  }
}
