<?php
declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;

final class WorkLogBillingForm
{
    public static function month(string $value): ?DateTimeImmutable
    {
        if (!preg_match('/^[1-9]\d{3}-(?:0[1-9]|1[0-2])$/D', $value) || $value === '9999-12') {
            return null;
        }

        return DateTimeImmutable::createFromFormat('!Y-m', $value) ?: null;
    }

    public static function validToken(mixed $token): bool
    {
        return is_string($token) && isset($_SESSION['work_billing_token'])
            && hash_equals($_SESSION['work_billing_token'], $token);
    }

    public static function notice(): string
    {
        $message = $_SESSION['work_billing_notice'] ?? '';
        unset($_SESSION['work_billing_notice']);
        return $message === '' ? '' : '<p class="billing-notice" role="status">' . self::h($message) . '</p>';
    }

    public static function entry(array $row, string $returnTo): string
    {
        $id = (int) ($row['id'] ?? 0);
        $billed = WorkLogBilling::isBilled($row);
        $action = $billed ? 'Označi nenaplaćeno' : 'Označi naplaćeno';
        return '<form method="post" action="/work-logs/update?billing=1" class="billing-entry">'
            . self::fields($returnTo) . '<input type="hidden" name="entry_id" value="' . $id . '">'
            . '<span class="chip ' . ($billed ? 'green' : 'gray') . '">' . ($billed ? 'Naplaćeno' : 'Nenaplaćeno') . '</span>'
            . '<button class="btn secondary" type="submit" name="billed_status" value="' . ($billed ? '0' : '1') . '">' . $action . '</button>'
            . '</form>';
    }

    public static function bulk(array $clients, int $clientId, string $month, string $returnTo): string
    {
        ob_start();
        ?>
        <details class="panel pad billing-bulk">
            <summary>Promijeni naplatu za cijeli mjesec</summary>
            <form method="post" action="/work-logs/update?billing=1"
                  onsubmit="return confirm('Primijeniti odabrani status na sve radove tog klijenta u odabranom mjesecu?')">
                <?= self::fields($returnTo) ?>
                <label>Klijent
                    <select class="input" name="billing_client_id" required>
                        <option value="">Odaberi klijenta</option>
                        <?php foreach ($clients as $client): ?>
                            <option value="<?= (int) $client['id'] ?>" <?= (int) $client['id'] === $clientId ? 'selected' : '' ?>><?= self::h($client['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Mjesec <input class="input" type="month" name="billing_month" value="<?= self::h($month) ?>" required></label>
                <div class="actions">
                    <button class="btn" type="submit" name="billed_status" value="1">Sve označi naplaćeno</button>
                    <button class="btn secondary" type="submit" name="billed_status" value="0">Sve označi nenaplaćeno</button>
                </div>
            </form>
        </details>
        <?php
        return (string) ob_get_clean();
    }

    private static function fields(string $returnTo): string
    {
        $_SESSION['work_billing_token'] ??= bin2hex(random_bytes(32));
        return '<input type="hidden" name="billing_token" value="' . self::h($_SESSION['work_billing_token']) . '">'
            . '<input type="hidden" name="return_to" value="' . self::h($returnTo) . '">';
    }

    private static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
