<?php

declare(strict_types=1);

use Noblestock\DbLogic\Check;
use Noblestock\DbLogic\History;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Studiogau\Chandra\Database\Database;
use Studiogau\Chandra\Logging\Logger;

/**
 * SQLの文字列ではなく、在庫の取得・比較・削除の結果を実DBで確認する。
 * dbconfig.iniの接続先を使用し、各ケースの変更は同じ接続でロールバックする。
 * Webテストのシード処理を使わず、既存データと重ならない識別子で検証する。
 */
final class InventorySqlBehaviorTest extends TestCase
{
    private Database $database;
    private ?PDO $pdo = null;
    private Logger $logger;
    private string $product;
    private string $otherProduct;
    private string $user;
    private string $otherUser;

    protected function setUp(): void
    {
        $this->logger = new Logger(sys_get_temp_dir(), 'inventory-test.log', 0);
        $this->database = Database::fromIni(dirname(__DIR__, 2) . '/config/dbconfig.ini', $this->logger);
        $this->pdo = $this->database->getConnection()->getPdo();
        $this->pdo->beginTransaction();
        $suffix = bin2hex(random_bytes(6));
        $this->product = 'P' . $suffix;
        $this->otherProduct = 'Q' . $suffix;
        $this->user = 'U' . $suffix;
        $this->otherUser = 'V' . $suffix;
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /**
     * 有効な最新履歴はIDで選び、別商品・別枝番・削除済み履歴を混ぜない。
     * 最新の在庫値が過去の値より小さくても、過去の最大値を返してはいけない。
     * 店舗在庫は全店舗を合算し、実在庫との差がある場合も両方の値を返す。
     */
    public function testCompareStockUsesLatestValidHistoryAndAllLocations(): void
    {
        $this->historyRow($this->product, 1, 0, 90);
        $this->historyRow($this->product, 1, 1, 25);
        $this->historyRow($this->product, 1, 9, 999);
        $this->historyRow($this->product, 2, 0, 888);
        $this->historyRow($this->otherProduct, 1, 0, 777);
        $this->stockRow($this->product, 10, 10);
        $this->stockRow($this->product, 20, 20);
        $this->stockRow($this->otherProduct, 10, 777);

        $row = $this->history()->compareStock($this->product, 1);
        $this->assertSame(25, (int) $row['HIS_STOCK']);
        $this->assertSame(30, (int) $row['PR_STOCK']);
    }

    /** 0個と1個を欠損値として扱わず、単一店舗の値をそのまま比較できる。 */
    #[TestWith([0], 'zero stock')]
    #[TestWith([1], 'one item')]
    public function testCompareStockPreservesZeroAndOne(int $quantity): void
    {
        $this->historyRow($this->product, 1, 0, $quantity);
        $this->stockRow($this->product, 10, $quantity);
        $row = $this->history()->compareStock($this->product, 1);
        $this->assertNotNull($row['HIS_STOCK']);
        $this->assertNotNull($row['PR_STOCK']);
        $this->assertSame($quantity, (int) $row['HIS_STOCK']);
        $this->assertSame($quantity, (int) $row['PR_STOCK']);
    }

    /**
     * 結合対象がなければ、従来どおり両列NULLの1行を返す。
     * 呼び出し側の「NULLを0として比較する」動作も維持する。
     */
    #[TestWith([false, false, 0, 1], 'neither history nor stock')]
    #[TestWith([true, false, 0, 1], 'history only')]
    #[TestWith([false, true, 0, 1], 'stock only')]
    #[TestWith([true, true, 9, 1], 'only deleted history')]
    #[TestWith([true, true, 0, 2], 'only another branch')]
    public function testCompareStockReturnsNullPairWhenNoMatchingPairExists(
        bool $hasHistory, bool $hasStock, int $kind, int $branch
    ): void {
        if ($hasHistory) {
            $this->historyRow($this->product, $branch, $kind, 50);
        }
        if ($hasStock) {
            $this->stockRow($this->product, 10, 50);
        }
        $this->assertSame(
            ['HIS_STOCK' => null, 'PR_STOCK' => null],
            $this->history()->compareStock($this->product, 1)
        );
    }

    /** 履歴の在庫値がNULLでも、在庫行があれば実在庫の合計は取得する。 */
    public function testCompareStockPreservesUnknownHistoryStock(): void
    {
        $this->historyRow($this->product, 1, 0, null);
        $this->stockRow($this->product, 10, 12);
        $row = $this->history()->compareStock($this->product, 1);
        $this->assertNull($row['HIS_STOCK']);
        $this->assertSame(12, (int) $row['PR_STOCK']);
    }

    /** 必須の管理番号・枝番を渡さない場合は、結果なしと区別して入力エラーにする。 */
    #[TestWith(['', 1], 'missing management number')]
    #[TestWith(['PRODUCT', 0], 'missing branch')]
    #[TestWith([null, 1], 'null management number')]
    #[TestWith(['PRODUCT', null], 'null branch')]
    public function testCompareStockRejectsMissingKeys(?string $product, ?int $branch): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->history()->compareStock($product, $branch);
    }

    /** 店舗・商品の指定に従い、別ユーザーや範囲外の行を残す。全クリアは画面テストで確認する。 */
    #[TestWith([10, false, 2], 'one location')]
    #[TestWith([null, true, 2], 'one product across locations')]
    #[TestWith([10, true, 1], 'one product at one location')]
    public function testCheckDeleteRespectsUserAndOptionalScope(?int $location, bool $filterProduct, int $expected): void
    {
        $this->checkRow($this->user, 10, $this->product);
        $this->checkRow($this->user, 20, $this->product);
        $this->checkRow($this->user, 10, $this->otherProduct);
        $this->checkRow($this->otherUser, 10, $this->product);
        $logic = new Check($this->database, $this->logger);
        $this->assertSame($expected, $logic->delete($this->user, $location, $filterProduct ? $this->product : null));
        $stmt = $this->pdo->prepare('SELECT login_id, location_id, management_no FROM checks WHERE login_id IN (?, ?) ORDER BY login_id, location_id, management_no');
        $stmt->execute([$this->user, $this->otherUser]);
        $remaining = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(4 - $expected, $remaining);
        $otherRows = array_values(array_filter($remaining, fn(array $row): bool => $row['login_id'] === $this->otherUser));
        $this->assertCount(1, $otherRows);
        foreach ($remaining as $row) {
            if ($row['login_id'] === $this->user) {
                $inScope = ($location === null || (int) $row['location_id'] === $location)
                    && (!$filterProduct || $row['management_no'] === $this->product);
                $this->assertFalse($inScope, 'Deletion left a row inside the requested scope.');
            }
        }
    }

    /** 対象行がなければ削除件数0を返し、別ユーザーの行は変更しない。 */
    public function testCheckDeleteReturnsZeroWhenUserHasNoRows(): void
    {
        $this->checkRow($this->otherUser, 10, $this->product);
        $logic = new Check($this->database, $this->logger);
        $this->assertSame(0, $logic->delete($this->user));
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM checks WHERE login_id = ?');
        $stmt->execute([$this->otherUser]);
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    /** ユーザー指定漏れを全件削除として扱わず、入力エラーにする。 */
    #[TestWith([''], 'empty user')]
    #[TestWith([null], 'null user')]
    public function testCheckDeleteRejectsEmptyUser(?string $user): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Check($this->database, $this->logger))->delete($user);
    }

    /** 数字だけのIDでも文字列として区別し、先頭の0が異なる別ユーザーを削除しない。 */
    public function testCheckDeleteDistinguishesNumericUserIdsWithLeadingZero(): void
    {
        $user = (string) random_int(100000000, 999999999);
        $otherUser = '0' . $user;
        $this->checkRow($user, 10, $this->product);
        $this->checkRow($otherUser, 10, $this->product);
        $logic = new Check($this->database, $this->logger);
        $this->assertSame(1, $logic->delete($otherUser, 10, $this->product));
        $stmt = $this->pdo->prepare('SELECT login_id FROM checks WHERE management_no = ?');
        $stmt->execute([$this->product]);
        $this->assertSame([$user], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** ユーザーにデータがあっても、指定した店舗・商品が対象外なら削除しない。 */
    #[TestWith([250, false], 'unmatched location')]
    #[TestWith([10, true], 'unmatched product')]
    public function testCheckDeleteLeavesRowsOutsideRequestedScope(int $location, bool $otherProduct): void
    {
        $this->checkRow($this->user, 10, $this->product);
        $logic = new Check($this->database, $this->logger);
        $this->assertSame(0, $logic->delete($this->user, $location, $otherProduct ? $this->otherProduct : $this->product));
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM checks WHERE login_id = ?');
        $stmt->execute([$this->user]);
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    private function history(): History
    {
        return new History($this->database, $this->logger);
    }

    private function historyRow(string $product, int $branch, int $kind, ?int $stock): void
    {
        $this->insert('histories', [
            'history_yy' => 2026, 'history_mm' => 1, 'history_dd' => 1,
            'history_kbn' => $kind, 'management_no' => $product, 'branch_no' => $branch, 'stock' => $stock,
        ]);
    }

    private function stockRow(string $product, int $location, int $quantity): void
    {
        $this->insert('stocks', ['management_no' => $product, 'location_id' => $location, 'quantity' => $quantity]);
    }

    private function checkRow(string $user, int $location, string $product): void
    {
        $this->insert('checks', [
            'login_id' => $user, 'location_id' => $location, 'management_no' => $product,
            'check_count' => 1, 'result_flg' => 0,
        ]);
    }

    /** テスト側で独立してデータを用意し、アプリの登録処理への依存を避ける。 */
    private function insert(string $table, array $values): void
    {
        $values += ['created_at' => '2026-01-01 00:00:00', 'created_by' => 'sql-test'];
        $columns = implode(', ', array_keys($values));
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $stmt = $this->pdo->prepare("INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})");
        $stmt->execute(array_values($values));
    }
}
