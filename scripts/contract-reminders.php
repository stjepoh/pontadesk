<?php
declare(strict_types=1);

use App\Database\Connection;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

try {
    $dryRun = in_array('--dry-run', $argv, true);
    $today = new DateTimeImmutable('today');
    $day = $today->format('Y-m-d');
    $pdo = Connection::pdo();
    $due = $pdo->prepare(
        "SELECT c.id, c.contract_name, c.end_date, clients.name AS client_name
         FROM contracts c
         INNER JOIN clients ON clients.id = c.client_id
         WHERE c.status IN ('active', 'expired')
           AND c.end_date >= '1000-01-01'
           AND DATEDIFF(c.end_date, :today) <= c.reminder_days
           AND NOT EXISTS (
               SELECT 1
               FROM contracts renewal
               WHERE renewal.client_id = c.client_id
                 AND renewal.status IN ('active', 'expired')
                 AND renewal.end_date > c.end_date
                 AND (
                     LOWER(TRIM(renewal.contract_name)) = LOWER(TRIM(c.contract_name))
                     OR (NULLIF(TRIM(c.contract_number), '') IS NOT NULL
                         AND TRIM(renewal.contract_number) = TRIM(c.contract_number))
                 )
           )
         ORDER BY c.end_date, c.id"
    );

    if (!$dryRun) {
        if ((int) $pdo->query("SELECT GET_LOCK('pontadesk_contract_reminders', 0)")->fetchColumn() !== 1) {
            exit;
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contract_reminder_deliveries (
                contract_id BIGINT UNSIGNED NOT NULL,
                reminder_date DATE NOT NULL,
                PRIMARY KEY (contract_id, reminder_date)
            ) ENGINE=InnoDB'
        );
        $sent = $pdo->prepare('SELECT 1 FROM contract_reminder_deliveries WHERE contract_id = ? AND reminder_date = ?');
        $record = $pdo->prepare('INSERT INTO contract_reminder_deliveries (contract_id, reminder_date) VALUES (?, ?)');
    }

    $due->execute(['today' => $day]);
    $failed = 0;
    foreach ($due->fetchAll() as $contract) {
        $key = [$contract['id'], $day];
        if ($dryRun) {
            echo 'Due contract #' . $contract['id'] . ' (' . $contract['end_date'] . ')' . PHP_EOL;
            continue;
        }
        $sent->execute($key);
        if ($sent->fetchColumn() !== false) {
            continue;
        }

        $subject = 'Ističe ugovor za klijenta ' . trim(str_replace(["\r", "\n"], ' ', $contract['client_name']));
        $endDate = new DateTimeImmutable($contract['end_date']);
        $days = (int) $today->diff($endDate)->format('%r%a');
        $expiry = match (true) {
            $days < 0 => 'Ugovor je istekao.',
            $days === 0 => 'Ugovor istječe danas.',
            default => 'Broj dana do isteka: ' . $days . '.',
        };
        $body = $subject . "\n\n"
            . 'Ugovor: ' . $contract['contract_name'] . "\n"
            . 'Datum isteka: ' . $endDate->format('d.m.Y.') . "\n"
            . $expiry . "\n\n"
            . 'https://dashboard.hladilo.com/contracts' . "\n";
        $headers = [
            'From' => 'slanje@hladilo.com',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'base64',
        ];
        if (!mail('stjepoh@gmail.com', '=?UTF-8?B?' . base64_encode($subject) . '?=', chunk_split(base64_encode($body)), $headers)) {
            fwrite(STDERR, date(DATE_ATOM) . ' Mail rejected for contract #' . $contract['id'] . PHP_EOL);
            $failed++;
            continue;
        }
        $record->execute($key);
        echo date(DATE_ATOM) . ' Reminder accepted for contract #' . $contract['id'] . PHP_EOL;
    }
    exit($failed > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, date(DATE_ATOM) . ' Contract reminders: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
