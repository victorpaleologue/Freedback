<?php

declare(strict_types=1);

namespace Freedback\Tests;

use Freedback\Storage\MySqlStore;
use Freedback\Storage\TombstonedException;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Exercises MySqlStore against a real MySQL instance, honoring the same
 * semantics CLAUDE.md requires of a `FeedbackStore` equivalent: idempotent
 * put, deterministic (iat, dedup_id) ordering, edit-supersede collapsing in
 * sync, and first-delete-wins / cannot-resurrect erasure.
 *
 * Connection is read from FREEDBACK_TEST_MYSQL_DSN/_USER/_PASSWORD env vars
 * (defaults match this repo's dev setup: a local `freedback_test` database,
 * root with no password). Skips if MySQL isn't reachable.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class MySqlStoreTest extends TestCase
{
    private MySqlStore $store;
    private PDO $pdo;

    protected function setUp(): void
    {
        $dsn = getenv('FREEDBACK_TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;dbname=freedback_test;charset=utf8mb4';
        $user = getenv('FREEDBACK_TEST_MYSQL_USER') ?: 'root';
        $password = getenv('FREEDBACK_TEST_MYSQL_PASSWORD') ?: '';

        try {
            $this->store = MySqlStore::connect($dsn, $user, $password);
        } catch (\PDOException $e) {
            self::markTestSkipped('MySQL not reachable: ' . $e->getMessage());
        }

        $this->pdo = new PDO($dsn, $user, $password);
        $this->pdo->exec('DELETE FROM annotations');
        $this->pdo->exec('DELETE FROM tombstones');
    }

    private function ann(string $target, string $issuer, int $iat, string $text = 'hi'): array
    {
        return ['type' => 'Annotation', 'target' => $target, 'motivation' => 'commenting',
            'body' => [['type' => 'TextualBody', 'value' => $text]], 'creator' => ['id' => $issuer]];
    }

    public function testPutIsIdempotent(): void
    {
        $r1 = $this->store->put('id1', 'https://example.com/x', 'issuer-a', 100, $this->ann('https://example.com/x', 'issuer-a', 100));
        $r2 = $this->store->put('id1', 'https://example.com/x', 'issuer-a', 100, $this->ann('https://example.com/x', 'issuer-a', 100));

        self::assertTrue($r1['created']);
        self::assertFalse($r2['created']);
        self::assertSame('id1', $r1['dedup_id']);

        $result = $this->store->query('https://example.com/x', 0, 50);
        self::assertSame(1, $result['total']);
    }

    public function testQueryOrdersByIatThenDedupId(): void
    {
        $this->store->put('b', 't', 'i', 5, $this->ann('t', 'i', 5));
        $this->store->put('a', 't', 'i', 5, $this->ann('t', 'i', 5));
        $this->store->put('z', 't', 'i', 1, $this->ann('t', 'i', 1));

        $result = $this->store->query('t', 0, 50);
        $ids = array_column($result['items'], 'dedup_id');

        self::assertSame(['z', 'a', 'b'], $ids);
    }

    public function testQueryFiltersByTarget(): void
    {
        $this->store->put('a', 'https://example.com/1', 'i', 1, $this->ann('https://example.com/1', 'i', 1));
        $this->store->put('b', 'https://example.com/2', 'i', 1, $this->ann('https://example.com/2', 'i', 1));

        $result = $this->store->query('https://example.com/1', 0, 50);
        self::assertSame(1, $result['total']);
        self::assertSame('a', $result['items'][0]['dedup_id']);
    }

    public function testPaginationRespectsPageAndPageSize(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->store->put("id{$i}", 't', 'i', $i, $this->ann('t', 'i', $i));
        }

        $page0 = $this->store->query('t', 0, 2);
        $page1 = $this->store->query('t', 1, 2);
        $page2 = $this->store->query('t', 2, 2);

        self::assertSame(5, $page0['total']);
        self::assertSame(['id0', 'id1'], array_column($page0['items'], 'dedup_id'));
        self::assertSame(['id2', 'id3'], array_column($page1['items'], 'dedup_id'));
        self::assertSame(['id4'], array_column($page2['items'], 'dedup_id'));
    }

    public function testSyncWithoutLatestEditsOnlyReturnsEverything(): void
    {
        $this->store->put('a', 't', 'issuer-1', 1, $this->ann('t', 'issuer-1', 1, 'first'));
        $this->store->put('b', 't', 'issuer-1', 2, $this->ann('t', 'issuer-1', 2, 'second'));

        $all = $this->store->sync('t', 0, false);
        self::assertCount(2, $all);
    }

    public function testSyncLatestEditsOnlyCollapsesByIssuer(): void
    {
        // Same (issuer, target) edit_key, two "edits" — newest (iat) wins.
        $this->store->put('old', 't', 'issuer-1', 1, ['motivation' => 'assessing'] + $this->ann('t', 'issuer-1', 1, 'first draft'));
        $this->store->put('new', 't', 'issuer-1', 2, ['motivation' => 'assessing'] + $this->ann('t', 'issuer-1', 2, 'revised'));
        // A different issuer's own annotation on the same target must survive independently.
        $this->store->put('other', 't', 'issuer-2', 1, $this->ann('t', 'issuer-2', 1, 'unrelated'));

        $collapsed = $this->store->sync('t', 0, true);
        $ids = array_column($collapsed, 'dedup_id');

        self::assertContains('new', $ids);
        self::assertContains('other', $ids);
        self::assertNotContains('old', $ids);
        self::assertCount(2, $collapsed);
    }

    public function testOnlyRatingsReplaceEachOther(): void
    {
        $rating = ['motivation' => 'assessing'] + $this->ann('t', 'i', 1);
        $issue = ['motivation' => 'editing'] + $this->ann('t', 'i', 1);
        $this->store->put('rating 1', 't', 'i', 1, $rating);
        $this->store->put('rating 2', 't', 'i', 2, $rating);
        $this->store->put('issue 1', 't', 'i', 3, $issue);
        $this->store->put('issue 2', 't', 'i', 4, $issue);

        $latest = array_column($this->store->sync('t', 0, true), 'dedup_id');
        self::assertSame(['rating 2', 'issue 1', 'issue 2'], $latest);
    }

    public function testSyncRespectsGtIatCursor(): void
    {
        $this->store->put('a', 't', 'i', 10, $this->ann('t', 'i', 10));
        $this->store->put('b', 't', 'i', 20, $this->ann('t', 'i', 20));

        $after15 = $this->store->sync('t', 15, false);
        self::assertSame(['b'], array_column($after15, 'dedup_id'));
    }

    public function testDeleteRemovesContentAndRecordsTombstone(): void
    {
        $this->store->put('a', 't', 'i', 1, $this->ann('t', 'i', 1));

        $removed = $this->store->delete('a', 12345, ['type' => 'Delete', 'annotation' => 'a']);
        self::assertTrue($removed);

        self::assertNull($this->store->get('a'));
        self::assertTrue($this->store->isTombstoned('a'));

        $tombstones = $this->store->tombstones(0);
        self::assertCount(1, $tombstones);
        self::assertSame('a', $tombstones[0]['dedup_id']);
        self::assertSame(12345, $tombstones[0]['deleted_at']);
    }

    public function testDeleteIsIdempotentAndFirstDeleteWins(): void
    {
        $this->store->put('a', 't', 'i', 1, $this->ann('t', 'i', 1));

        $first = $this->store->delete('a', 100, ['note' => 'first']);
        $second = $this->store->delete('a', 999, ['note' => 'second']); // no content left to remove

        self::assertTrue($first);
        self::assertFalse($second);

        $tombstones = $this->store->tombstones(0);
        self::assertSame(100, $tombstones[0]['deleted_at'], 'first delete must win, not be overwritten');
    }

    public function testPutRejectsResurrectingATombstonedId(): void
    {
        $this->store->put('a', 't', 'i', 1, $this->ann('t', 'i', 1));
        $this->store->delete('a', 100, []);

        $this->expectException(TombstonedException::class);
        $this->store->put('a', 't', 'i', 1, $this->ann('t', 'i', 1));
    }

    public function testDeletingAnUnknownIdStillRecordsATombstone(): void
    {
        // Erasure can arrive before the content via gossip/sync ordering.
        $removed = $this->store->delete('never-existed', 1, []);
        self::assertFalse($removed);
        self::assertTrue($this->store->isTombstoned('never-existed'));
    }
}
