<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Database\Connection;
use DateTimeImmutable;
use DomainException;
use Throwable;

final class RecurringClientTaskRepository
{
    public const CADENCES = ['weekly' => 'Tjedno', 'monthly' => 'Mjesečno', 'quarterly' => 'Kvartalno'];

    public function available(): bool
    {
        return in_array('mysql', \PDO::getAvailableDrivers(), true) && (string) getenv('DB_DATABASE') !== '';
    }

    public function create(int $clientId, string $title, string $priority, string $cadence, string $firstDate): void
    {
        $today = new DateTimeImmutable('today');
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', $firstDate);
        if (!isset(self::CADENCES[$cadence]) || !$first || $first->format('Y-m-d') !== $firstDate || $first < $today) {
            throw new DomainException('Odaberite učestalost i datum prvog zadatka od danas nadalje.');
        }

        $stmt = Connection::pdo()->prepare(
            'INSERT INTO client_task_series (client_id, title, priority, cadence, anchor_day, next_date) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$clientId, $title, ClientTaskRepository::priority($priority), $cadence, (int) $first->format('j'), $firstDate]);
    }

    public function activeByClient(): array
    {
        if (!$this->available()) {
            return [];
        }

        $series = [];
        foreach (Connection::pdo()->query('SELECT * FROM client_task_series WHERE active = 1 ORDER BY next_date, id') as $row) {
            $series[(int) $row['client_id']][] = $row;
        }
        return $series;
    }

    public function stop(int $id, int $clientId): void
    {
        Connection::pdo()->prepare('UPDATE client_task_series SET active = 0 WHERE id = ? AND client_id = ?')
            ->execute([$id, $clientId]);
    }

    public function generateDue(?DateTimeImmutable $today = null): void
    {
        if (!$this->available()) {
            return;
        }

        $day = ($today ?? new DateTimeImmutable('today'))->format('Y-m-d');
        $pdo = Connection::pdo();
        $due = $pdo->prepare('SELECT id FROM client_task_series WHERE active = 1 AND next_date <= ? ORDER BY next_date, id');
        $due->execute([$day]);
        $ids = $due->fetchAll(\PDO::FETCH_COLUMN);
        if ($ids === []) {
            return;
        }

        $tasks = new ClientTaskRepository();
        $lock = $pdo->prepare('SELECT * FROM client_task_series WHERE id = ? AND active = 1 AND next_date <= ? FOR UPDATE');
        $advance = $pdo->prepare('UPDATE client_task_series SET next_date = ? WHERE id = ?');
        foreach ($ids as $id) {
            $pdo->beginTransaction();
            try {
                $lock->execute([$id, $day]);
                $series = $lock->fetch();
                if ($series !== false) {
                    $next = (string) $series['next_date'];
                    while ($next <= $day) {
                        $tasks->create((int) $series['client_id'], $series['title'], $series['priority'], (int) $id, $next);
                        $next = $this->nextDate(new DateTimeImmutable($next), $series['cadence'], (int) $series['anchor_day'])->format('Y-m-d');
                    }
                    $advance->execute([$next, $id]);
                }
                $pdo->commit();
            } catch (Throwable $error) {
                $pdo->rollBack();
                throw $error;
            }
        }
    }

    private function nextDate(DateTimeImmutable $date, string $cadence, int $anchorDay): DateTimeImmutable
    {
        if ($cadence === 'weekly') {
            return $date->modify('+1 week');
        }

        $month = $date->modify('first day of this month')->modify($cadence === 'monthly' ? '+1 month' : '+3 months');
        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min($anchorDay, (int) $month->format('t')));
    }
}
