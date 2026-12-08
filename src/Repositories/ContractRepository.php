<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Data\ExportStore;
use App\Database\Connection;

final class ContractRepository
{
    public function all(string $status = 'active', int $clientId = 0): array
    {
        if (!$this->dbAvailable()) {
            return $this->filterRows($this->allFromExport(), $status, $clientId);
        }

        $sql = 'SELECT contracts.*, clients.name AS client_name, renewal.id AS renewal_id
                FROM contracts
                INNER JOIN clients ON clients.id = contracts.client_id
                LEFT JOIN contracts renewal ON renewal.renews_contract_id = contracts.id';
        $params = [];

        if ($clientId > 0) {
            $sql .= ' WHERE contracts.client_id = :client_id';
            $params['client_id'] = $clientId;
        }

        $sql .= ' ORDER BY end_date ASC, clients.name ASC, contracts.id ASC';

        $stmt = Connection::pdo()->prepare($sql);
        $stmt->execute($params);

        return $this->filterRows($stmt->fetchAll(), $status, $clientId);
    }

    public function create(array $data, ?int $renewsContractId = null): int
    {
        if (!$this->dbAvailable()) {
            throw new \RuntimeException('Database not configured.');
        }
        $pdo = Connection::pdo();
        $columns = 'client_id, contract_name, contract_number, start_date, end_date, status, contract_file_url, contract_file_name, value, maintenance_billing_period, maintenance_amount, auto_renewal, reminder_days, notes';
        $values = ':client_id, :contract_name, :contract_number, :start_date, :end_date, :status, :contract_file_url, :contract_file_name, :value, :maintenance_billing_period, :maintenance_amount, :auto_renewal, :reminder_days, :notes';
        if ($renewsContractId === null) {
            $pdo->prepare("INSERT INTO contracts ($columns) VALUES ($values)")->execute($data);
            return (int) $pdo->lastInsertId();
        }

        if (trim($data['contract_name']) === '') {
            throw new \DomainException('Unesite naziv ugovora.');
        }
        $pdo->beginTransaction();
        try {
            $source = $pdo->prepare('SELECT client_id, end_date, status FROM contracts WHERE id = ? FOR UPDATE');
            $source->execute([$renewsContractId]);
            $previous = $source->fetch();
            if ($previous === false || $previous['status'] === 'terminated') {
                throw new \DomainException('Ugovor za obnovu nije dostupan.');
            }
            if ($data['start_date'] === '' || $data['end_date'] < $data['start_date'] || $data['end_date'] <= $previous['end_date']) {
                throw new \DomainException('Unesite valjano razdoblje s datumom isteka nakon isteka starog ugovora.');
            }
            $data['client_id'] = (int) $previous['client_id'];
            $data['status'] = 'active';
            $data['renews_contract_id'] = $renewsContractId;
            $pdo->prepare("INSERT INTO contracts ($columns, renews_contract_id) VALUES ($values, :renews_contract_id)")->execute($data);
            $renewalId = (int) $pdo->lastInsertId();
            $pdo->commit();
            return $renewalId;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($error instanceof \PDOException && (int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new \DomainException('Za ovaj ugovor već postoji spremljena obnova.', 0, $error);
            }
            throw $error;
        }
    }

    public function find(int $id): ?array
    {
        if (!$this->dbAvailable()) {
            foreach ($this->allFromExport() as $row) {
                if ((int) ($row['id'] ?? 0) === $id) {
                    return $row;
                }
            }
            return null;
        }

        $stmt = Connection::pdo()->prepare(
            'SELECT contracts.*, clients.name AS client_name, renewal.id AS renewal_id
             FROM contracts
             INNER JOIN clients ON clients.id = contracts.client_id
             LEFT JOIN contracts renewal ON renewal.renews_contract_id = contracts.id
             WHERE contracts.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function update(int $id, array $data): void
    {
        if (!$this->dbAvailable()) {
            throw new \RuntimeException('Database not configured.');
        }
        $data['id'] = $id;
        $stmt = Connection::pdo()->prepare('UPDATE contracts SET client_id = :client_id, contract_name = :contract_name, contract_number = :contract_number, start_date = :start_date, end_date = :end_date, status = :status, contract_file_url = :contract_file_url, contract_file_name = :contract_file_name, value = :value, maintenance_billing_period = :maintenance_billing_period, maintenance_amount = :maintenance_amount, auto_renewal = :auto_renewal, reminder_days = :reminder_days, notes = :notes WHERE id = :id');
        $stmt->execute($data);
    }

    public function delete(int $id): void
    {
        if (!$this->dbAvailable()) {
            throw new \RuntimeException('Database not configured.');
        }
        $stmt = Connection::pdo()->prepare('DELETE FROM contracts WHERE id = :id');
        $stmt->execute(['id' => $id]);
    }

    private function dbAvailable(): bool
    {
        return in_array('mysql', \PDO::getAvailableDrivers(), true) && getenv('DB_DATABASE') !== false && getenv('DB_DATABASE') !== '';
    }

    private function allFromExport(): array
    {
        $clients = ExportStore::data()['Client'] ?? [];
        $byId = [];
        foreach ($clients as $index => $client) {
            $byId[(string)($client['id'] ?? $index + 1)] = $client['name'] ?? '';
        }
        $rows = ExportStore::data()['Contract'] ?? [];
        return array_map(static function (array $row, int $index) use ($byId): array {
            $clientId = (string)($row['client_id'] ?? '');
            return [
                'id' => $row['id'] ?? $index + 1,
                'client_id' => $clientId,
                'client_name' => $byId[$clientId] ?? $clientId,
                'contract_name' => $row['contract_name'] ?? '',
                'contract_number' => $row['contract_number'] ?? null,
                'start_date' => $row['start_date'] ?? '',
                'end_date' => $row['end_date'] ?? '',
                'status' => $row['status'] ?? 'active',
                'value' => $row['value'] ?? null,
                'maintenance_billing_period' => $row['maintenance_billing_period'] ?? 'none',
                'maintenance_amount' => $row['maintenance_amount'] ?? null,
                'auto_renewal' => !empty($row['auto_renewal']) ? 1 : 0,
                'reminder_days' => $row['reminder_days'] ?? 14,
                'notes' => $row['notes'] ?? null,
            ];
        }, $rows, array_keys($rows));
    }

    private function filterRows(array $rows, string $status, int $clientId): array
    {
        $today = date('Y-m-d');
        $result = [];
        foreach ($rows as $row) {
            if ($clientId > 0 && (int) ($row['client_id'] ?? 0) !== $clientId) {
                continue;
            }

            $endDate = (string) ($row['end_date'] ?? '');
            if ($row['status'] === 'active' && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $endDate) && $endDate < $today) {
                $row['status'] = 'expired';
            }

            if ($status === 'all' || $row['status'] === $status) {
                $result[] = $row;
            }
        }

        return $result;
    }
}
