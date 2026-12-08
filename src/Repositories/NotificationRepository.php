<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Data\ExportStore;
use App\Data\ImportMap;
use App\Database\Connection;

final class NotificationRepository
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        if (!$this->dbAvailable()) {
            return $this->allFromExport();
        }

        try {
            $this->ensureTable();

            return Connection::pdo()
                ->query(
                    'SELECT expiry_notifications.*, clients.name AS client_name
                     FROM expiry_notifications
                     INNER JOIN clients ON clients.id = expiry_notifications.client_id
                     ORDER BY expiry_notifications.expires_on ASC, clients.name ASC, expiry_notifications.id DESC'
                )
                ->fetchAll();
        } catch (\Throwable) {
            return $this->allFromExport();
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function upcoming(int $days = 30): array
    {
        $today = new \DateTimeImmutable('today');
        $limit = $today->modify('+' . max(1, $days) . ' days');

        return array_values(array_filter($this->all(), static function (array $row) use ($today, $limit): bool {
            $expiresOn = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($row['expires_on'] ?? ''));
            return $expiresOn instanceof \DateTimeImmutable && $expiresOn >= $today && $expiresOn <= $limit;
        }));
    }

    public function create(array $data): void
    {
        if (!$this->dbAvailable()) {
            throw new \RuntimeException('Database not configured.');
        }

        try {
            $this->ensureTable();

            $stmt = Connection::pdo()->prepare(
                'INSERT INTO expiry_notifications (client_id, item_name, expires_on, note, severity, remind_days, active)
                 VALUES (:client_id, :item_name, :expires_on, :note, :severity, :remind_days, :active)'
            );
            $stmt->execute([
                'client_id' => (int) $data['client_id'],
                'item_name' => (string) $data['item_name'],
                'expires_on' => (string) $data['expires_on'],
                'note' => $data['note'] !== '' ? (string) $data['note'] : null,
                'severity' => $this->validSeverity((string) ($data['severity'] ?? 'normal')),
                'remind_days' => max(0, (int) ($data['remind_days'] ?? 30)),
                'active' => !empty($data['active']) ? 1 : 0,
            ]);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Ne mogu spremiti stavku isteka.', 0, $e);
        }
    }

    public function update(int $id, array $data): void
    {
        if (!$this->dbAvailable()) {
            throw new \RuntimeException('Database not configured.');
        }

        try {
            $this->ensureTable();

            $stmt = Connection::pdo()->prepare(
                'UPDATE expiry_notifications
                 SET client_id = :client_id,
                     item_name = :item_name,
                     expires_on = :expires_on,
                     note = :note,
                     severity = :severity,
                     remind_days = :remind_days,
                     active = :active
                 WHERE id = :id'
            );
            $stmt->execute([
                'id' => $id,
                'client_id' => (int) $data['client_id'],
                'item_name' => (string) $data['item_name'],
                'expires_on' => (string) $data['expires_on'],
                'note' => $data['note'] !== '' ? (string) $data['note'] : null,
                'severity' => $this->validSeverity((string) ($data['severity'] ?? 'normal')),
                'remind_days' => max(0, (int) ($data['remind_days'] ?? 30)),
                'active' => !empty($data['active']) ? 1 : 0,
            ]);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Ne mogu ažurirati stavku isteka.', 0, $e);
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

        try {
            $this->ensureTable();
            $stmt = Connection::pdo()->prepare(
                'SELECT expiry_notifications.*, clients.name AS client_name
                 FROM expiry_notifications
                 INNER JOIN clients ON clients.id = expiry_notifications.client_id
                 WHERE expiry_notifications.id = :id
                 LIMIT 1'
            );
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
            return $row ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function delete(int $id): void
    {
        if (!$this->dbAvailable()) {
            throw new \RuntimeException('Database not configured.');
        }

        try {
            $this->ensureTable();
            $stmt = Connection::pdo()->prepare('DELETE FROM expiry_notifications WHERE id = :id');
            $stmt->execute(['id' => $id]);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Ne mogu obrisati stavku isteka.', 0, $e);
        }
    }

    /**
     * @return array<string, string>
     */
    public function severityOptions(): array
    {
        return [
            'low' => 'Nisko',
            'normal' => 'Normalno',
            'high' => 'Važno',
            'critical' => 'Kritično',
        ];
    }

    private function validSeverity(string $severity): string
    {
        return array_key_exists($severity, $this->severityOptions()) ? $severity : 'normal';
    }

    private function dbAvailable(): bool
    {
        return in_array('mysql', \PDO::getAvailableDrivers(), true) && getenv('DB_DATABASE') !== false && getenv('DB_DATABASE') !== '';
    }

    private function ensureTable(): void
    {
        Connection::pdo()->exec(
            "CREATE TABLE IF NOT EXISTS expiry_notifications (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                client_id BIGINT UNSIGNED NOT NULL,
                item_name VARCHAR(191) NOT NULL,
                expires_on DATE NOT NULL,
                note TEXT NULL,
                severity ENUM('low','normal','high','critical') NOT NULL DEFAULT 'normal',
                remind_days INT UNSIGNED NOT NULL DEFAULT 30,
                active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_expiry_notifications_client_id (client_id),
                INDEX idx_expiry_notifications_expires_on (expires_on)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function allFromExport(): array
    {
        $export = $this->exportData();
        $clients = $export['Client'] ?? [];
        $clientLabels = [];
        foreach ($clients as $index => $client) {
            $fallbackId = (string) ($index + 1);
            $clientLabels[(string) ($client['id'] ?? $fallbackId)] = (string) ($client['name'] ?? ('Klijent ' . $fallbackId));
        }
        foreach (ImportMap::load()['clients'] ?? [] as $oldId => $clientName) {
            $clientLabels[(string) $oldId] = (string) $clientName;
        }

        $rows = $export['ExpiryNotification'] ?? $export['Notification'] ?? [];
        return array_map(static function (array $row, int $index) use ($clientLabels): array {
            $clientId = (string) ($row['client_id'] ?? '');
            return [
                'id' => $row['id'] ?? $index + 1,
                'client_id' => $clientId,
                'client_name' => $clientLabels[$clientId] ?? ImportMap::clientLabel($clientId, $clientLabels[$clientId] ?? null),
                'item_name' => $row['item_name'] ?? $row['title'] ?? 'Stavka',
                'expires_on' => $row['expires_on'] ?? $row['date'] ?? '',
                'note' => $row['note'] ?? '',
                'severity' => $row['severity'] ?? 'normal',
                'remind_days' => $row['remind_days'] ?? 30,
                'active' => !empty($row['active']) ? 1 : 0,
            ];
        }, $rows, array_keys($rows));
    }

    /**
     * @return array<string, mixed>
     */
    private function exportData(): array
    {
        $data = ExportStore::data();
        if ($data !== []) {
            return $data;
        }

        $path = dirname(__DIR__, 2) . '/data/base44-bundle.json';
        if (!is_file($path)) {
            return [];
        }

        $json = file_get_contents($path);
        $decoded = $json !== false ? json_decode($json, true) : null;
        return is_array($decoded) ? $decoded : [];
    }
}
