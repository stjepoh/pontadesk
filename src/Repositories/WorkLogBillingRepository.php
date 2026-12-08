<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Database\Connection;
use DateTimeImmutable;

final class WorkLogBillingRepository
{
    public function setForEntry(int $id, bool $billed): int
    {
        $stmt = Connection::pdo()->prepare('UPDATE work_logs SET billed = ? WHERE id = ? AND billed <> ?');
        $stmt->execute([(int) $billed, $id, (int) $billed]);
        return $stmt->rowCount();
    }

    public function setForMonth(int $clientId, DateTimeImmutable $month, bool $billed): int
    {
        $stmt = Connection::pdo()->prepare(
            'UPDATE work_logs SET billed = ? WHERE client_id = ? AND work_date >= ? AND work_date < ? AND billed <> ?'
        );
        $stmt->execute([
            (int) $billed,
            $clientId,
            $month->format('Y-m-d'),
            $month->modify('first day of next month')->format('Y-m-d'),
            (int) $billed,
        ]);
        return $stmt->rowCount();
    }
}
