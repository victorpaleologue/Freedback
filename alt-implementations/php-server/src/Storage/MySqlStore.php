<?php

declare(strict_types=1);

namespace Freedback\Storage;

use PDO;

/**
 * MySQL-backed storage honoring the same contract as the Rust
 * `FeedbackStore` trait (CLAUDE.md "Alternate implementations" — the
 * semantics, not the trait, are what must match):
 *
 *  - `put` is idempotent by dedup_id, and rejects (throws) resurrecting a
 *    tombstoned id.
 *  - Reads are ordered by `(iat ASC, dedup_id ASC)` — the same deterministic
 *    tiebreak the Rust backends use.
 *  - `delete` is idempotent and first-delete-wins: an existing tombstone is
 *    never overwritten, and content is actually removed from `annotations`,
 *    not merely flagged.
 */
final class MySqlStore
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function connect(string $dsn, string $user, string $password): self
    {
        $pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // Some hosts run MySQL in a lenient mode that silently truncates values.
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        return new self($pdo);
    }

    /** @return array{dedup_id: string, created: bool} */
    public function put(string $dedupId, string $target, string $issuer, int $iat, array $annotationWithoutId): array
    {
        if ($this->isTombstoned($dedupId)) {
            throw new TombstonedException($dedupId);
        }

        $existing = $this->pdo->prepare('SELECT 1 FROM annotations WHERE dedup_id = :id');
        $existing->execute(['id' => $dedupId]);
        if ($existing->fetchColumn() !== false) {
            return ['dedup_id' => $dedupId, 'created' => false];
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO annotations (dedup_id, target, issuer, iat, body, inserted_at)
             VALUES (:id, :target, :issuer, :iat, :body, :now)
             ON DUPLICATE KEY UPDATE dedup_id = dedup_id' // race-safe idempotency, no-op on a concurrent duplicate
        );
        $stmt->execute([
            'id' => $dedupId,
            'target' => $target,
            'issuer' => $issuer,
            'iat' => $iat,
            'body' => self::encode($annotationWithoutId),
            'now' => time(),
        ]);

        // A delete may have landed between the check above and the insert. It
        // writes its tombstone before removing content, so one of us sees the
        // other: erased content never survives (ADR 0021).
        if ($this->isTombstoned($dedupId)) {
            $this->removeContent($dedupId);
            throw new TombstonedException($dedupId);
        }
        return ['dedup_id' => $dedupId, 'created' => true];
    }

    public function get(string $dedupId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT body FROM annotations WHERE dedup_id = :id');
        $stmt->execute(['id' => $dedupId]);
        $body = $stmt->fetchColumn();
        return $body === false ? null : self::decode((string) $body);
    }

    /**
     * @return array{items: list<array{dedup_id: string, annotation: array}>, total: int}
     */
    public function query(?string $target, int $page, int $pageSize): array
    {
        $where = $target !== null ? 'WHERE target = :target' : '';
        $params = $target !== null ? ['target' => $target] : [];

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM annotations {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        // Like the Rust stores, a page size of 0 means everything.
        $limit = $pageSize > 0 ? 'LIMIT :limit OFFSET :offset' : '';
        $stmt = $this->pdo->prepare(
            "SELECT dedup_id, body FROM annotations {$where} ORDER BY iat ASC, dedup_id ASC {$limit}"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue(":{$k}", $v);
        }
        if ($pageSize > 0) {
            $offset = $page * $pageSize;
            $stmt->bindValue(':limit', $pageSize, PDO::PARAM_INT);
            $stmt->bindValue(':offset', \is_int($offset) ? $offset : PHP_INT_MAX, PDO::PARAM_INT);
        }
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = ['dedup_id' => $row['dedup_id'], 'annotation' => self::decode($row['body'])];
        }

        return ['items' => $items, 'total' => $total];
    }

    /** @return list<array{dedup_id: string, annotation: array}> */
    public function sync(string $target, int $gtIat, bool $latestEditsOnly): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT dedup_id, issuer, iat, body FROM annotations
             WHERE target = :target AND iat > :gt_iat
             ORDER BY iat ASC, dedup_id ASC'
        );
        $stmt->execute(['target' => $target, 'gt_iat' => $gtIat]);
        $rows = $stmt->fetchAll();

        if (!$latestEditsOnly) {
            return array_map(
                fn (array $r) => ['dedup_id' => $r['dedup_id'], 'annotation' => self::decode($r['body'])],
                $rows
            );
        }

        // Only ratings replace each other (ADR 0029), per (issuer, target). The
        // target is already fixed by WHERE, so group them by issuer alone, and
        // keep the max (iat, dedup_id). The rest is alone in its group.
        $latest = [];
        foreach ($rows as $r) {
            $isRating = (self::decode($r['body'])['motivation'] ?? null) === 'assessing';
            $key = $isRating ? "by {$r['issuer']}" : "only {$r['dedup_id']}";
            $r['iat'] = (int) $r['iat'];
            if (
                !isset($latest[$key])
                || $r['iat'] > $latest[$key]['iat']
                || ($r['iat'] === $latest[$key]['iat'] && $r['dedup_id'] > $latest[$key]['dedup_id'])
            ) {
                $latest[$key] = $r;
            }
        }
        usort($latest, fn (array $a, array $b) => $a['iat'] <=> $b['iat'] ?: $a['dedup_id'] <=> $b['dedup_id']);

        return array_map(
            fn (array $r) => ['dedup_id' => $r['dedup_id'], 'annotation' => self::decode($r['body'])],
            array_values($latest)
        );
    }

    /** @return bool true iff content was actually removed (false if it never existed) */
    public function delete(string $dedupId, int $deletedAt, array $proof): bool
    {
        // First delete wins: INSERT IGNORE never overwrites an existing tombstone row.
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO tombstones (dedup_id, deleted_at, proof) VALUES (:id, :deleted_at, :proof)'
        );
        $stmt->execute([
            'id' => $dedupId,
            'deleted_at' => $deletedAt,
            'proof' => self::encode($proof),
        ]);

        return $this->removeContent($dedupId);
    }

    private function removeContent(string $dedupId): bool
    {
        $del = $this->pdo->prepare('DELETE FROM annotations WHERE dedup_id = :id');
        $del->execute(['id' => $dedupId]);
        return $del->rowCount() > 0;
    }

    public function isTombstoned(string $dedupId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM tombstones WHERE dedup_id = :id');
        $stmt->execute(['id' => $dedupId]);
        return $stmt->fetchColumn() !== false;
    }

    /** @return list<array{dedup_id: string, deleted_at: int, proof: array}> */
    public function tombstones(int $gtDeletedAt): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT dedup_id, deleted_at, proof FROM tombstones
             WHERE deleted_at > :gt ORDER BY deleted_at ASC, dedup_id ASC'
        );
        $stmt->execute(['gt' => $gtDeletedAt]);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'dedup_id' => $row['dedup_id'],
                'deleted_at' => (int) $row['deleted_at'],
                'proof' => self::decode($row['proof']),
            ];
        }
        return $out;
    }

    private static function encode(array $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('failed to JSON-encode a storage value');
        }
        return $json;
    }

    private static function decode(string $json): array
    {
        $value = json_decode($json, true);
        if (!is_array($value)) {
            throw new \RuntimeException('stored JSON did not decode to an array');
        }
        return $value;
    }
}
