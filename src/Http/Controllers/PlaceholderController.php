<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Database\Connection;
use App\Repositories\ClientRepository;
use App\Repositories\WorkLogRepository;
use App\Support\WorkLogBilling;
use App\Support\WorkLogBillingForm;

require_once __DIR__ . '/../../Support/Pdf/tcpdf.php';

final class PlaceholderController extends AdminController
{
    public function reports(): void
    {
        $this->requireAdmin();

        $clients = (new ClientRepository())->all();
        $workLogs = (new WorkLogRepository())->all();

        $period = (string) ($_GET['period'] ?? 'monthly');
        $clientId = (int) ($_GET['client_id'] ?? 0);
        $range = (string) ($_GET['range'] ?? '');
        $billing = $this->reportBilling($_GET);

        $data = $this->filterWorkLogs($workLogs, $clients, $period, $range, $clientId, $billing);
        $content = $this->reportsContent($clients, $data, $period, $range, $clientId, $billing);
        $title = $billing === 'unbilled' ? 'Nenaplaćeni radovi' : 'Izvještaji';
        $this->renderPage($title, '', $content, 'reports');
    }

    public function reportsPdf(): void
    {
        $this->requireAdmin();

        $clients = (new ClientRepository())->all();
        $workLogs = (new WorkLogRepository())->all();

        $period = (string) ($_GET['period'] ?? 'monthly');
        $clientId = (int) ($_GET['client_id'] ?? 0);
        $range = (string) ($_GET['range'] ?? '');
        $billing = $this->reportBilling($_GET);

        $data = $this->filterWorkLogs($workLogs, $clients, $period, $range, $clientId, $billing);
        $title = $this->reportTitle($clients, $period, $range, $clientId);
        $client = $clientId > 0 ? $this->clientById($clients, $clientId) : null;
        $clientName = (string) ($client['name'] ?? 'Svi klijenti');
        $periodLabel = $this->rangeLabel($period, $range);
        if ($billing === 'unbilled') {
            $title = 'Nenaplaćeni radovi – ' . $clientName;
            $periodLabel .= ' · Nenaplaćeni radovi';
        }
        $pdf = $this->buildPdf($title, $data, $client, $periodLabel);
        $filename = $this->reportFilename($clientName, $period, $range);
        if ($billing === 'unbilled') {
            $filename = 'Nenaplaceni_' . $filename;
        }

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo $pdf;
        exit;
    }

    private function reportBilling(array $query): string
    {
        $filter = $query['billing'] ?? null;
        if (in_array($filter, ['all', 'billed', 'unbilled'], true)) {
            return $filter;
        }

        return isset($query['billed']) && (string) $query['billed'] !== '0' ? 'billed' : 'all';
    }

    public function tasks(): void
    {
        $this->render('To-Do', 'tasks', 'U pripremi. Ovdje dolazi lista zadataka po klijentima.');
    }

    public function notes(): void
    {
        $this->render('Specifičnosti', 'notes', 'U pripremi. Ovdje dolaze bilješke i specifičnosti klijenata.');
    }

    public function notifications(): void
    {
        $this->render('Notif.', 'notifications', 'U pripremi. Ovdje dolaze notifikacije i korisničke postavke.');
    }

    public function notificationsStable(): void
    {
        $this->requireAdmin();

        $clients = [];
        $rows = [];
        $error = '';
        $filter = $this->notificationViewFilter((string) ($_GET['filter'] ?? 'all'));

        try {
            $clients = (new ClientRepository())->all();
            $rows = Connection::pdo()->query(
                'SELECT expiry_notifications.*, clients.name AS client_name
                 FROM expiry_notifications
                 INNER JOIN clients ON clients.id = expiry_notifications.client_id
                 ORDER BY expiry_notifications.active DESC, expiry_notifications.expires_on ASC, clients.name ASC'
            )->fetchAll();
        } catch (\Throwable) {
            $error = 'Rokove trenutačno nije moguće učitati.';
        }

        $formToken = bin2hex(random_bytes(16));
        $_SESSION['notifications_form_token'] = $formToken;
        $actions = '<a class="btn notifications-add-button" href="/notifications?add=1"><span>+</span> Nova stavka</a>';
        $counts = $this->notificationFilterCounts($rows);
        $this->renderPage(
            'Rokovi',
            'Evidencija licenci, servisa i drugih stavki kojima istjece rok.',
            $this->notificationsStableContent($clients, $this->filterNotificationRows($rows, $filter), (string) ($_GET['add'] ?? '') === '1', $error, $formToken, $filter, $counts),
            'notifications',
            $actions,
            'notifications-page'
        );
    }

    public function notificationsStableStore(): void
    {
        $this->requireAdmin();

        $clientId = (int) ($_POST['client_id'] ?? 0);
        $itemName = trim((string) ($_POST['item_name'] ?? ''));
        $expiresOn = $this->normalizeDate((string) ($_POST['expires_on'] ?? ''));
        $token = (string) ($_POST['form_token'] ?? '');
        $sessionToken = (string) ($_SESSION['notifications_form_token'] ?? '');
        unset($_SESSION['notifications_form_token']);

        if ($token !== '' && hash_equals($sessionToken, $token) && $clientId > 0 && $itemName !== '' && $expiresOn !== '') {
            try {
                $stmt = Connection::pdo()->prepare(
                    'INSERT INTO expiry_notifications (client_id, item_name, expires_on, note, severity, remind_days, active)
                     VALUES (:client_id, :item_name, :expires_on, :note, :severity, :remind_days, 1)'
                );
                $stmt->execute([
                    'client_id' => $clientId,
                    'item_name' => $itemName,
                    'expires_on' => $expiresOn,
                    'note' => trim((string) ($_POST['note'] ?? '')) ?: null,
                    'severity' => (string) ($_POST['severity'] ?? 'normal'),
                    'remind_days' => max(0, (int) ($_POST['remind_days'] ?? 30)),
                ]);
            } catch (\Throwable) {
                // Keep the page reachable even if a production DB permission changes.
            }
        }

        $this->redirect('/notifications');
    }

    public function notificationsStableDelete(): void
    {
        $this->requireAdmin();

        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            try {
                $stmt = Connection::pdo()->prepare('DELETE FROM expiry_notifications WHERE id = :id');
                $stmt->execute(['id' => $id]);
            } catch (\Throwable) {
                // Deletes are best-effort; the page itself should stay reachable.
            }
        }

        $this->redirect('/notifications');
    }

    private function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }

    private function render(string $title, string $active, string $message): void
    {
        $this->requireAdmin();
        $content = '<section class="panel pad"><div class="muted">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div></section>';
        $this->renderPage($title, 'Ova sekcija još se razvija.', $content, $active);
    }

    /**
     * @param array<int, array<string, mixed>> $clients
     * @param array<int, array<string, mixed>> $rows
     * @param array{all:int, active:int, expired:int, upcoming:int} $counts
     */
    private function notificationsStableContent(array $clients, array $rows, bool $showForm, string $error, string $formToken, string $filter, array $counts): string
    {
        $tabs = [
            'all' => 'Sve',
            'active' => 'Aktivne',
            'expired' => 'Istekle',
            'upcoming' => 'U 30 dana',
        ];

        ob_start();
        ?>
        <style>
            .notifications-page{max-width:1100px}
            .notifications-add-button{background:#111;color:#fff;border-radius:7px;height:40px}
            .notifications-shell{display:grid;gap:16px}
            .notifications-tabs{display:flex;gap:8px;flex-wrap:wrap}
            .notifications-tab{height:36px;display:inline-flex;align-items:center;gap:8px;padding:0 13px;border:1px solid #dce5f0;border-radius:999px;background:#fff;color:#243a5d;font-weight:800;font-size:13px}
            .notifications-tab:hover{border-color:#b8c8dd;background:#f8fbff}
            .notifications-tab.active{background:#111;color:#fff;border-color:#111}
            .notifications-tab span{min-width:22px;height:22px;padding:0 7px;border-radius:999px;background:#edf3fb;color:#324763;display:inline-flex;align-items:center;justify-content:center;font-size:11px}
            .notifications-tab.active span{background:rgba(255,255,255,.18);color:#fff}
            .notifications-form{display:grid;grid-template-columns:1fr 1fr;gap:12px;padding:18px}
            .notifications-form label{display:block;margin-bottom:7px;font-size:13px;font-weight:800;color:#243a5d}
            .notifications-form textarea{grid-column:1/-1;min-height:92px}
            .notifications-form-actions{grid-column:1/-1;display:flex;gap:10px}
            .notifications-list{display:grid;gap:10px}
            .notification-row{display:grid;grid-template-columns:1fr auto auto;gap:12px;align-items:center;padding:14px 16px;border:1px solid #dde6f1;border-radius:12px;background:#fff}
            .notification-row.expired{border-color:#fecaca;background:#fff7f7}
            .notification-row.upcoming{border-color:#fde68a;background:#fffdf5}
            .notification-row.inactive{opacity:.74}
            .notification-row strong{display:block;color:#10233f;font-size:15px}
            .notification-row small{display:block;color:#6f7f97;margin-top:4px}
            .notification-meta{display:flex;gap:6px;flex-wrap:wrap;margin-top:8px}
            .notification-pill{height:24px;display:inline-flex;align-items:center;padding:0 9px;border-radius:999px;background:#edf3fb;color:#324763;font-weight:800;font-size:11px}
            .notification-pill.expired{background:#fee2e2;color:#b91c1c}
            .notification-pill.upcoming{background:#fef3c7;color:#92400e}
            .notification-pill.inactive{background:#eef2f7;color:#64748b}
            .notification-date{height:30px;display:inline-flex;align-items:center;padding:0 10px;border-radius:999px;background:#fff4e4;color:#b66100;font-weight:800;font-size:12px;white-space:nowrap}
            .notification-row.expired .notification-date{background:#fee2e2;color:#b91c1c}
            .notification-row.future .notification-date{background:#eaf3ff;color:#1d4ed8}
            .notification-delete button{border:0;background:transparent;color:#bcc7d8;cursor:pointer;padding:4px 6px}
            .notification-delete button:hover{color:#e74b4b}
            .notifications-empty,.notifications-error{padding:18px;color:#6f7f97}
            .notifications-error{color:#b91c1c}
            @media (max-width:760px){.notifications-form,.notification-row{grid-template-columns:1fr}.notifications-form-actions{display:grid}.notification-date{justify-content:center}}
        </style>

        <div class="notifications-shell">
            <?php if ($error !== ''): ?>
                <section class="panel notifications-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></section>
            <?php endif; ?>

            <nav class="notifications-tabs" aria-label="Filtriraj rokove">
                <?php foreach ($tabs as $value => $label): ?>
                    <a class="notifications-tab <?= $filter === $value ? 'active' : '' ?>" href="/notifications?filter=<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                        <span><?= (int) ($counts[$value] ?? 0) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if ($showForm): ?>
                <form class="panel notifications-form" method="post" action="/notifications">
                    <input type="hidden" name="form_token" value="<?= htmlspecialchars($formToken, ENT_QUOTES, 'UTF-8') ?>">
                    <div>
                        <label>Klijent</label>
                        <select class="input" name="client_id" required>
                            <option value="">Odaberi klijenta</option>
                            <?php foreach ($clients as $client): ?>
                                <option value="<?= (int) ($client['id'] ?? 0) ?>"><?= htmlspecialchars((string) ($client['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Sto istjece</label>
                        <input class="input" name="item_name" required placeholder="Npr. Bitdefender licenca">
                    </div>
                    <div>
                        <label>Datum isteka</label>
                        <?= $this->dateField('expires_on', null, true) ?>
                    </div>
                    <div>
                        <label>Podsjetnik prije</label>
                        <input class="input" type="number" name="remind_days" min="0" max="365" value="30">
                    </div>
                    <div>
                        <label>Vaznost</label>
                        <select class="input" name="severity">
                            <option value="normal">Normalno</option>
                            <option value="high">Vazno</option>
                            <option value="critical">Kriticno</option>
                            <option value="low">Nisko</option>
                        </select>
                    </div>
                    <textarea class="input" name="note" placeholder="Napomena..."></textarea>
                    <div class="notifications-form-actions">
                        <button class="btn" type="submit">Spremi</button>
                        <a class="btn secondary" href="/notifications">Odustani</a>
                    </div>
                </form>
            <?php endif; ?>

            <section class="notifications-list">
                <?php if ($rows === [] && $error === ''): ?>
                    <div class="panel notifications-empty">Nema stavki za odabrani prikaz.</div>
                <?php endif; ?>

                <?php foreach ($rows as $row): ?>
                    <?php $state = $this->notificationState($row); ?>
                    <article class="notification-row <?= htmlspecialchars($state['class'], ENT_QUOTES, 'UTF-8') ?>">
                        <div>
                            <strong><?= htmlspecialchars((string) ($row['client_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>
                            <small><?= htmlspecialchars((string) ($row['item_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small>
                            <?php if (trim((string) ($row['note'] ?? '')) !== ''): ?>
                                <small><?= htmlspecialchars((string) $row['note'], ENT_QUOTES, 'UTF-8') ?></small>
                            <?php endif; ?>
                            <div class="notification-meta">
                                <span class="notification-pill <?= htmlspecialchars($state['pill_class'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($state['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                <?php if ((int) ($row['active'] ?? 1) !== 1): ?>
                                    <span class="notification-pill inactive">Neaktivno</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <span class="notification-date"><?= htmlspecialchars($this->formatDate((string) ($row['expires_on'] ?? '')), ENT_QUOTES, 'UTF-8') ?></span>
                        <form method="post" action="/notifications/delete" class="notification-delete" onsubmit="return confirm('Obrisati ovu stavku?')">
                            <input type="hidden" name="id" value="<?= (int) ($row['id'] ?? 0) ?>">
                            <button type="submit">Obrisi</button>
                        </form>
                    </article>
                <?php endforeach; ?>
            </section>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    private function notificationViewFilter(string $filter): string
    {
        return in_array($filter, ['all', 'active', 'expired', 'upcoming'], true) ? $filter : 'all';
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function filterNotificationRows(array $rows, string $filter): array
    {
        if ($filter === 'all') {
            return $rows;
        }

        return array_values(array_filter($rows, function (array $row) use ($filter): bool {
            $timing = $this->notificationTiming($row);

            if ($filter === 'active') {
                return (int) ($row['active'] ?? 1) === 1 && $timing !== 'expired';
            }

            return $timing === $filter;
        }));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{all:int, active:int, expired:int, upcoming:int}
     */
    private function notificationFilterCounts(array $rows): array
    {
        $counts = ['all' => count($rows), 'active' => 0, 'expired' => 0, 'upcoming' => 0];

        foreach ($rows as $row) {
            $timing = $this->notificationTiming($row);
            if ((int) ($row['active'] ?? 1) === 1 && $timing !== 'expired') {
                $counts['active']++;
            }
            if ($timing === 'expired') {
                $counts['expired']++;
            }
            if ($timing === 'upcoming') {
                $counts['upcoming']++;
            }
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{class:string, pill_class:string, label:string}
     */
    private function notificationState(array $row): array
    {
        $timing = $this->notificationTiming($row);
        $inactive = (int) ($row['active'] ?? 1) !== 1 ? ' inactive' : '';

        return match ($timing) {
            'expired' => ['class' => 'expired' . $inactive, 'pill_class' => 'expired', 'label' => 'Isteklo'],
            'upcoming' => ['class' => 'upcoming' . $inactive, 'pill_class' => 'upcoming', 'label' => $this->expiresToday($row) ? 'Istice danas' : 'U 30 dana'],
            'future' => ['class' => 'future' . $inactive, 'pill_class' => '', 'label' => 'Buduce'],
            default => ['class' => trim($inactive), 'pill_class' => '', 'label' => 'Bez datuma'],
        };
    }

    /**
     * @param array<string, mixed> $row
     */
    private function notificationTiming(array $row): string
    {
        $expiresOn = $this->notificationDate($row);
        if (!$expiresOn instanceof \DateTimeImmutable) {
            return 'unknown';
        }

        $today = new \DateTimeImmutable('today');
        $limit = $today->modify('+30 days');

        if ($expiresOn < $today) {
            return 'expired';
        }
        if ($expiresOn <= $limit) {
            return 'upcoming';
        }

        return 'future';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function expiresToday(array $row): bool
    {
        $expiresOn = $this->notificationDate($row);

        return $expiresOn instanceof \DateTimeImmutable && $expiresOn == new \DateTimeImmutable('today');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function notificationDate(array $row): ?\DateTimeImmutable
    {
        $expiresOn = \DateTimeImmutable::createFromFormat('Y-m-d', (string) ($row['expires_on'] ?? ''));

        return $expiresOn instanceof \DateTimeImmutable ? $expiresOn->setTime(0, 0) : null;
    }

    private function reportsContent(array $clients, array $data, string $period, string $range, int $clientId, string $billing): string
    {
        $rows = $data['rows'];
        $totals = $data['totals'];
        $pdfUrl = '/reports/pdf?' . http_build_query([
            'period' => $period,
            'range' => $range,
            'client_id' => $clientId,
            'billing' => $billing,
        ]);
        $returnTo = '/reports?' . http_build_query(['period' => $period, 'range' => $range, 'client_id' => $clientId, 'billing' => $billing]);
        $billingMonth = $period === 'monthly' && WorkLogBillingForm::month($range) !== null ? $range : date('Y-m');

        ob_start();
        ?>
        <style>
            .reports-shell{display:grid;gap:16px}
            .reports-panel{padding:18px}
            .reports-filter-grid{display:grid;grid-template-columns:1fr 1fr 1.15fr auto auto auto;gap:12px;align-items:end}
            .reports-filter-grid label{display:block;margin:0 0 8px;font-size:13px;font-weight:700;color:#294164}
            .reports-btn{height:40px;padding:0 16px;border-radius:12px;font-weight:700;display:inline-flex;align-items:center;justify-content:center;gap:8px;border:1px solid #dce3ee;background:#fff;color:#0f2444}
            .reports-btn.primary{background:linear-gradient(180deg,#47b34f 0,#36a549 100%);border-color:#36a549;color:#fff}
            .reports-btn.active{border-color:#bfd2ff;background:#eef4ff;color:#1f4ed8}
            .reports-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
            .reports-stat{display:flex;gap:14px;align-items:center;padding:16px;border-radius:20px}
            .reports-stat .icon{width:44px;height:44px;border-radius:14px;display:grid;place-items:center;font-size:20px;background:#e9f0ff;color:#3d6ef3;flex:0 0 auto}
            .reports-stat .icon.purple{background:#f0e9ff;color:#a057ff}
            .reports-stat .icon.gold{background:#fff3cd;color:#d49100}
            .reports-stat .icon.green{background:rgba(255,255,255,.16);color:#fff}
            .reports-stat .meta{min-width:0}
            .reports-stat .label{font-size:13px;letter-spacing:0;color:#6f7f97}
            .reports-stat .value{margin-top:4px;font-size:25px;line-height:1.1;font-weight:800;letter-spacing:-.04em}
            .reports-stat .sub{margin-top:4px;font-size:12px;color:#6f7f97}
            .reports-stat.lead{background:linear-gradient(180deg,#43b64d 0,#37a647 100%);color:#fff}
            .reports-stat.lead .label,.reports-stat.lead .sub{color:rgba(255,255,255,.82)}
            .reports-table{overflow:hidden}
            .reports-table table thead th{font-size:12px;color:#6a778f;background:#fbfcfe}
            .reports-table table tbody td{font-size:14px}
            .reports-date-row td{background:#fcfdff;font-weight:800;color:#142647;padding-top:14px;padding-bottom:10px}
            .reports-date-row .summary{font-weight:600;color:#6f7f97;font-size:13px}
            .reports-total-row td{background:#f5f8fd;font-weight:800}
            .reports-empty{padding:24px;color:#6f7f97}
            .reports-amount{font-weight:800}
            @media (max-width: 1260px){.reports-filter-grid{grid-template-columns:1fr 1fr;}.reports-summary{grid-template-columns:repeat(2,minmax(0,1fr));}}
            @media (max-width: 760px){.reports-filter-grid,.reports-summary{grid-template-columns:1fr;}}
            .reports-shell .panel{border-radius:18px}
            .reports-shell .reports-panel{padding:14px}
            .reports-shell .reports-summary{gap:10px}
            .reports-shell .reports-stat{padding:12px 14px}
            .reports-shell .reports-stat .value{font-size:21px}
            .reports-shell .reports-stat .icon{width:38px;height:38px;font-size:17px;border-radius:13px}
            .reports-shell .reports-table table thead th{padding:9px 10px}
            .reports-shell .reports-table table tbody td{padding:9px 10px}
            .reports-shell .reports-date-row td{padding-top:10px;padding-bottom:7px}
            .reports-shell .reports-date-row .summary{font-size:11px}
            .reports-shell .reports-btn{height:36px;padding:0 12px;font-size:13px}
        </style>
        <div class="reports-shell">
            <section class="panel reports-panel">
                <form method="get" action="/reports" id="reports-filter-form">
                    <div class="reports-filter-grid">
                        <div>
                            <label for="report-period">Razdoblje</label>
                            <select class="input" id="report-period" name="period">
                                <option value="all" <?= $period === 'all' ? 'selected' : '' ?>>Sva razdoblja</option>
                                <option value="weekly" <?= $period === 'weekly' ? 'selected' : '' ?>>Tjedni</option>
                                <option value="monthly" <?= $period === 'monthly' ? 'selected' : '' ?>>Mjesečni</option>
                                <option value="yearly" <?= $period === 'yearly' ? 'selected' : '' ?>>Godišnji</option>
                            </select>
                        </div>
                        <?php if ($period !== 'all'): ?>
                        <div>
                            <label><?= $this->rangeLabelName($period) ?></label>
                            <?php if ($period === 'weekly'): ?>
                                <input class="input" type="week" name="range" value="<?= htmlspecialchars($range, ENT_QUOTES, 'UTF-8') ?>">
                            <?php elseif ($period === 'yearly'): ?>
                                <input class="input" type="number" min="2000" max="2100" name="range" value="<?= htmlspecialchars($range ?: (string) date('Y'), ENT_QUOTES, 'UTF-8') ?>">
                            <?php else: ?>
                                <input class="input" type="month" name="range" value="<?= htmlspecialchars($range ?: date('Y-m'), ENT_QUOTES, 'UTF-8') ?>">
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <div>
                            <label for="report-client">Klijent</label>
                            <select class="input" id="report-client" name="client_id">
                                <option value="0">Svi klijenti</option>
                                <?php foreach ($clients as $client): ?>
                                    <option value="<?= (int) $client['id'] ?>" <?= $clientId === (int) $client['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars((string) $client['name'], ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="report-billing">Naplata</label>
                            <select class="input" id="report-billing" name="billing">
                                <option value="all" <?= $billing === 'all' ? 'selected' : '' ?>>Svi radovi</option>
                                <option value="unbilled" <?= $billing === 'unbilled' ? 'selected' : '' ?>>Nenaplaćeni</option>
                                <option value="billed" <?= $billing === 'billed' ? 'selected' : '' ?>>Naplaćeni</option>
                            </select>
                        </div>
                        <a class="reports-btn" href="/reports">Očisti filtre</a>
                        <a class="reports-btn primary" href="<?= htmlspecialchars($pdfUrl, ENT_QUOTES, 'UTF-8') ?>">Izvezi PDF</a>
                    </div>
                </form>
            </section>

            <?= WorkLogBillingForm::notice() ?>
            <?= WorkLogBillingForm::bulk($clients, $clientId, $billingMonth, $returnTo) ?>

            <section class="reports-summary">
                <div class="panel reports-stat">
                    <div class="icon">📅</div>
                    <div class="meta"><div class="label">Radova</div><div class="value"><?= (int) $totals['count'] ?></div></div>
                </div>
                <div class="panel reports-stat">
                    <div class="icon purple">⏱</div>
                    <div class="meta"><div class="label">Ukupno vrijeme</div><div class="value"><?= htmlspecialchars(number_format($totals['minutes'] / 60, 1, ',', '.'), ENT_QUOTES, 'UTF-8') ?> h</div></div>
                </div>
                <div class="panel reports-stat">
                    <div class="icon gold">🧮</div>
                    <div class="meta"><div class="label">Cijena/sat</div><div class="value"><?= htmlspecialchars(number_format((float) $totals['hourly_rate'], 2, ',', '.'), ENT_QUOTES, 'UTF-8') ?> €</div></div>
                </div>
                <div class="panel reports-stat lead">
                    <div class="icon green">€</div>
                    <div class="meta"><div class="label">Ukupan iznos</div><div class="value"><?= htmlspecialchars(number_format($totals['amount'], 2, ',', '.'), ENT_QUOTES, 'UTF-8') ?> €</div></div>
                </div>
            </section>

            <section class="panel reports-table">
                <table>
                    <thead>
                    <tr>
                        <th>Datum</th>
                        <th>Opis</th>
                        <th>Sati</th>
                        <th>Iznos</th>
                        <th>Naplata</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if ($rows === []): ?>
                        <tr><td colspan="5" class="reports-empty">Nema radova za odabrane kriterije.</td></tr>
                    <?php else: ?>
                        <?php
                        $dayTotals = [];
                        foreach ($rows as $row) {
                            $dateKey = (string) ($row['work_date'] ?? '');
                            $dayTotals[$dateKey]['minutes'] = ($dayTotals[$dateKey]['minutes'] ?? 0) + (int) ($row['duration_minutes'] ?? 0);
                            $dayTotals[$dateKey]['amount'] = ($dayTotals[$dateKey]['amount'] ?? 0) + (float) ($row['amount'] ?? 0);
                        }
                        $currentDate = null;
                        foreach ($rows as $row):
                            $dateKey = (string) ($row['work_date'] ?? '');
                            if ($currentDate !== $dateKey):
                                $currentDate = $dateKey;
                                $dateSummaryMinutes = (int) ($dayTotals[$dateKey]['minutes'] ?? 0);
                                $dateSummaryAmount = (float) ($dayTotals[$dateKey]['amount'] ?? 0);
                                ?>
                                <tr class="reports-date-row">
                                    <td colspan="5">
                                        <?= htmlspecialchars($this->formatDate($dateKey), ENT_QUOTES, 'UTF-8') ?>
                                        <span class="summary"> · <?= htmlspecialchars(number_format($dateSummaryMinutes / 60, 1, ',', '.'), ENT_QUOTES, 'UTF-8') ?> h · <?= htmlspecialchars(number_format($dateSummaryAmount, 2, ',', '.'), ENT_QUOTES, 'UTF-8') ?> €</span>
                                    </td>
                                </tr>
                            <?php endif; ?>
                            <tr>
                                <td></td>
                                <td>
                                    <?php if ($clientId <= 0): ?>
                                        <div class="muted"><?= htmlspecialchars((string) ($row['client_name'] ?? $this->clientNameById($clients, (int) ($row['client_id'] ?? 0))), ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php endif; ?>
                                    <?= htmlspecialchars((string) ($row['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td><?= htmlspecialchars(number_format(((int) ($row['duration_minutes'] ?? 0)) / 60, 1, ',', '.'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="reports-amount"><?= htmlspecialchars(number_format((float) ($row['amount'] ?? 0), 2, ',', '.'), ENT_QUOTES, 'UTF-8') ?> €</td>
                                <td><?= WorkLogBillingForm::entry($row, $returnTo) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="reports-total-row">
                            <td>UKUPNO</td>
                            <td></td>
                            <td><?= htmlspecialchars(number_format($totals['minutes'] / 60, 1, ',', '.'), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars(number_format((float) $totals['amount'], 2, ',', '.'), ENT_QUOTES, 'UTF-8') ?> €</td>
                            <td></td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </section>
        </div>
        <?php
        $html = (string) ob_get_clean();
        $html .= <<<HTML
<script>
(function () {
    const form = document.getElementById('reports-filter-form');
    if (!form) return;

    const autoFields = form.querySelectorAll('select, input[name="range"]');
    autoFields.forEach(function (field) {
        field.addEventListener('change', function () {
            form.requestSubmit ? form.requestSubmit() : form.submit();
        });
    });
})();
</script>
HTML;
        return $html;
    }

    private function filterWorkLogs(array $rows, array $clients, string $period, string $range, int $clientId, string $billing): array
    {
        $rateByClient = [];
        foreach ($clients as $client) {
            $rateByClient[(int) ($client['id'] ?? 0)] = (float) ($client['hourly_rate'] ?? 0);
        }

        $rows = array_map(static function (array $row) use ($rateByClient): array {
            $row['hourly_rate'] = $rateByClient[(int) ($row['client_id'] ?? 0)] ?? 0;
            $row['amount'] = WorkLogBilling::amount($row, $row['hourly_rate']);
            return $row;
        }, $rows);

        $rows = array_values(array_filter($rows, function (array $row) use ($period, $range, $clientId, $billing): bool {
            if ($clientId > 0 && (int) ($row['client_id'] ?? 0) !== $clientId) {
                return false;
            }
            $isBilled = WorkLogBilling::isBilled($row);
            if (($billing === 'billed' && !$isBilled) || ($billing === 'unbilled' && $isBilled)) {
                return false;
            }
            $date = (string) ($row['work_date'] ?? '');
            if ($date === '') {
                return false;
            }
            return $this->matchesPeriod($date, $period, $range);
        }));

        usort($rows, static fn(array $a, array $b): int => strcmp((string) ($a['work_date'] ?? ''), (string) ($b['work_date'] ?? '')));

        $minutes = array_sum(array_map(static fn(array $row): int => (int) ($row['duration_minutes'] ?? 0), $rows));
        $amount = array_sum(array_map(static fn(array $row): float => (float) ($row['amount'] ?? 0), $rows));
        $hourlyRate = 0.0;
        if ($clientId > 0 && $rows !== []) {
            $hourlyRate = (float) ($rows[0]['hourly_rate'] ?? 0);
        }

        return [
            'rows' => $rows,
            'totals' => [
                'count' => count($rows),
                'minutes' => $minutes,
                'amount' => $amount,
                'hourly_rate' => $hourlyRate,
            ],
        ];
    }

    private function matchesPeriod(string $date, string $period, string $range): bool
    {
        if ($period === 'all' || $range === '') {
            return true;
        }

        $timestamp = strtotime($date);
        if ($timestamp === false) {
            return false;
        }

        return match ($period) {
            'weekly' => $this->matchesWeek($timestamp, $range),
            'yearly' => date('Y', $timestamp) === $range,
            default => date('Y-m', $timestamp) === $range,
        };
    }

    private function matchesWeek(int $timestamp, string $range): bool
    {
        if (!preg_match('/^(\d{4})-W(\d{2})$/', $range, $matches)) {
            return false;
        }

        $year = (int) $matches[1];
        $week = (int) $matches[2];
        $start = (new \DateTimeImmutable())->setISODate($year, $week, 1)->setTime(0, 0, 0)->getTimestamp();
        $end = (new \DateTimeImmutable())->setISODate($year, $week, 7)->setTime(23, 59, 59)->getTimestamp();
        return $timestamp >= $start && $timestamp <= $end;
    }

    private function rangeLabelName(string $period): string
    {
        return match ($period) {
            'weekly' => 'Tjedan',
            'yearly' => 'Godina',
            default => 'Mjesec',
        };
    }

    private function rangeLabel(string $period, string $range): string
    {
        if ($period === 'all' || $range === '') {
            return 'Sva razdoblja';
        }

        return match ($period) {
            'weekly' => 'Tjedan ' . $range,
            'yearly' => $range . '.',
            default => $this->monthLabel($range),
        };
    }

    private function monthLabel(string $range): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})$/', $range, $m)) {
            return $range;
        }

        $months = [1 => 'siječanj', 2 => 'veljača', 3 => 'ožujak', 4 => 'travanj', 5 => 'svibanj', 6 => 'lipanj', 7 => 'srpanj', 8 => 'kolovoz', 9 => 'rujan', 10 => 'listopad', 11 => 'studeni', 12 => 'prosinac'];
        return ($months[(int) $m[2]] ?? $m[2]) . ' ' . $m[1];
    }

    private function reportFilename(string $clientName, string $period, string $range): string
    {
        $client = $this->slugifyPdfFilename($clientName !== '' ? $clientName : 'Svi_klijenti');
        $rangePart = $this->reportFilenameRange($period, $range);

        return 'Izvjestaj_' . $client . '_' . $rangePart . '.pdf';
    }

    private function reportFilenameRange(string $period, string $range): string
    {
        if ($period === 'all' || $range === '') {
            return 'sva_razdoblja';
        }

        if ($period === 'monthly' && preg_match('/^(\d{4})-(\d{2})$/', $range, $m)) {
            return $m[1] . '-' . $m[2];
        }

        if ($period === 'weekly' && preg_match('/^(\d{4})-W(\d{2})$/', $range, $m)) {
            return $m[1] . '-W' . $m[2];
        }

        if ($period === 'yearly' && preg_match('/^(\d{4})$/', $range, $m)) {
            return $m[1];
        }

        return $this->slugifyPdfFilename($range);
    }

    private function slugifyPdfFilename(string $value): string
    {
        $value = $this->pdfText($value);
        $value = str_replace(
            ['č', 'ć', 'đ', 'š', 'ž', 'Č', 'Ć', 'Đ', 'Š', 'Ž'],
            ['c', 'c', 'd', 's', 'z', 'C', 'C', 'D', 'S', 'Z'],
            $value
        );
        $value = preg_replace('/[^A-Za-z0-9]+/', '_', $value) ?? 'izvjestaj';
        $value = trim($value, '_');

        return $value !== '' ? $value : 'izvjestaj';
    }

    private function reportTitle(array $clients, string $period, string $range, int $clientId): string
    {
        $client = $clientId > 0 ? $this->clientNameById($clients, $clientId) : 'Svi klijenti';
        return 'Izvještaj ' . $client . ' ' . $this->rangeLabel($period, $range);
    }

    private function clientNameById(array $clients, int $clientId): string
    {
        foreach ($clients as $client) {
            if ((int) ($client['id'] ?? 0) === $clientId) {
                return (string) ($client['name'] ?? 'Klijent');
            }
        }
        return 'Klijent';
    }

    private function clientById(array $clients, int $clientId): ?array
    {
        foreach ($clients as $client) {
            if ((int) ($client['id'] ?? 0) === $clientId) {
                return $client;
            }
        }

        return null;
    }

    private function buildPdf(string $title, array $data, ?array $client = null, string $periodLabel = ''): string
    {
        $totals = $data['totals'];
        $rows = $data['rows'];
        $dateW = 26.0;
        $descW = 95.0;
        $hoursW = 20.0;
        $amountW = 33.0;
        $tableW = $dateW + $descW + $hoursW + $amountW;
        $left = 18.0;

        $pdf = new \TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetCreator('Ponta Desk');
        $pdf->SetAuthor('Ponta Desk');
        $pdf->SetTitle($title);
        $pdf->SetMargins($left, 14, 18);
        $pdf->SetAutoPageBreak(true, 16);
        $pdf->AddPage();

        $logoPath = $this->absoluteAssetPath('public/assets/img/ponta-logo.jpg');
        if (is_file($logoPath)) {
            $pdf->Image($logoPath, $left, 13, 64, 0, 'JPG');
        }

        $pdf->SetTextColor(18, 18, 18);
        $pdf->SetFont('dejavusans', '', 9);
        $pdf->SetXY(118, 14);
        $pdf->MultiCell(74, 4.2, "PONTA, Obrt za internetske portale, vl. Stjepo Hladilo\nNova Mokošica, Vinogradarska 7\nOIB: 77663681014", 0, 'R', false, 1);

        $pdf->SetFillColor(79, 128, 234);
        $pdf->Rect($left, 36, 174, 18, 'F');
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('dejavusans', 'B', 18);
        $pdf->SetXY($left, 39);
        $pdf->Cell(174, 7, 'IZVJEŠTAJ O RADOVIMA', 0, 1, 'C', false);
        $pdf->SetFont('dejavusans', '', 10.5);
        $pdf->SetX($left);
        $pdf->Cell(174, 5, $periodLabel, 0, 1, 'C', false);

        $clientName = (string) ($client['name'] ?? 'Svi klijenti');
        $address = trim((string) ($client['address'] ?? ''));
        $postalCode = trim((string) ($client['postal_code'] ?? ''));
        $city = trim((string) ($client['city'] ?? ''));
        $vatId = trim((string) ($client['vat_id'] ?? ''));
        $cityLine = trim(implode(' ', array_filter([$postalCode, $city])));

        $clientY = 66.0;
        $pdf->SetTextColor(18, 18, 18);
        $pdf->SetFont('dejavusans', 'B', 10);
        $pdf->SetXY($left, $clientY);
        $pdf->Cell(35, 5, 'Klijent:', 0, 0, 'L', false);
        $pdf->SetXY(58, $clientY);
        $pdf->Cell(120, 5, $clientName, 0, 1, 'L', false);
        $lineY = $clientY + 5.2;
        $pdf->SetFont('dejavusans', '', 9.2);
        foreach (array_filter([$address, $cityLine]) as $line) {
            $pdf->SetXY(58, $lineY);
            $pdf->Cell(120, 4.6, $line, 0, 1, 'L', false);
            $lineY += 4.6;
        }
        if ($vatId !== '') {
            $pdf->SetXY(58, $lineY);
            $pdf->Cell(120, 4.6, 'OIB: ' . $vatId, 0, 1, 'L', false);
            $lineY += 4.6;
        }

        $rateY = max(87.0, $lineY + 6.0);
        $pdf->SetFont('dejavusans', '', 10);
        $pdf->SetXY($left, $rateY);
        $pdf->Cell(35, 5, 'Cijena po satu:', 0, 0, 'L', false);
        $pdf->SetFont('dejavusans', 'B', 10);
        $pdf->SetXY(58, $rateY);
        $pdf->Cell(60, 5, number_format((float) $totals['hourly_rate'], 2, ',', '.') . ' EUR', 0, 1, 'L', false);

        $this->drawTcpdfReportTableHeader($pdf, $left, $rateY + 13.0, $dateW, $descW, $hoursW, $amountW);

        if ($rows === []) {
            $pdf->SetFont('dejavusans', '', 9.2);
            $pdf->MultiCell($tableW, 10, 'Nema radova za odabrane kriterije.', 1, 'L', false, 1, $left, $pdf->GetY());
        } else {
            $pdf->SetFont('dejavusans', '', 8.8);
            foreach ($rows as $row) {
                $date = $this->formatDate((string) ($row['work_date'] ?? ''));
                $description = trim((string) ($row['description'] ?? ''));
                $hours = number_format(((int) ($row['duration_minutes'] ?? 0)) / 60, 1, ',', '.');
                $amount = number_format((float) ($row['amount'] ?? 0), 2, ',', '.');
                $rowHeight = max(8.0, $pdf->getStringHeight($descW, $description, false, true, '', 1) + 2.0);

                if ($pdf->GetY() + $rowHeight + 20 > 282) {
                    $pdf->AddPage();
                    $this->drawTcpdfReportTableHeader($pdf, $left, 18.0, $dateW, $descW, $hoursW, $amountW);
                    $pdf->SetFont('dejavusans', '', 8.8);
                }

                $y = $pdf->GetY();
                $pdf->SetXY($left, $y);
                $pdf->Cell($dateW, $rowHeight, $date, 1, 0, 'L', false);
                $pdf->MultiCell($descW, $rowHeight, $description, 1, 'L', false, 0, $left + $dateW, $y, true, 0, false, true, $rowHeight, 'M');
                $pdf->SetXY($left + $dateW + $descW, $y);
                $pdf->Cell($hoursW, $rowHeight, $hours, 1, 0, 'R', false);
                $pdf->Cell($amountW, $rowHeight, $amount, 1, 1, 'R', false);
            }
        }

        if ($pdf->GetY() + 18 > 280) {
            $pdf->AddPage();
            $pdf->SetY(18);
        }
        $pdf->SetFont('dejavusans', 'B', 9.2);
        $pdf->SetFillColor(243, 247, 253);
        $pdf->Cell($dateW + $descW, 9, 'UKUPNO', 1, 0, 'L', true);
        $pdf->Cell($hoursW, 9, number_format(((int) $totals['minutes']) / 60, 1, ',', '.'), 1, 0, 'R', true);
        $pdf->Cell($amountW, 9, number_format((float) $totals['amount'], 2, ',', '.') . ' EUR', 1, 1, 'R', true);

        $pdf->SetFont('dejavusans', '', 8);
        $pdf->SetTextColor(110, 110, 110);
        $pdf->Ln(4);
        $pdf->Cell(0, 5, 'Generirano: ' . date('d/m/Y H:i'), 0, 1, 'R');

        return $pdf->Output($title . '.pdf', 'S');
    }

    private function drawTcpdfReportTableHeader(\TCPDF $pdf, float $left, float $top, float $dateW, float $descW, float $hoursW, float $amountW): void
    {
        $pdf->SetY($top);
        $pdf->SetFont('dejavusans', 'B', 9.2);
        $pdf->SetTextColor(18, 18, 18);
        $pdf->SetFillColor(245, 248, 253);
        $pdf->SetDrawColor(220, 228, 239);
        $pdf->Cell($dateW, 8, 'Datum', 1, 0, 'L', true);
        $pdf->Cell($descW, 8, 'Opis', 1, 0, 'L', true);
        $pdf->Cell($hoursW, 8, 'Sati', 1, 0, 'R', true);
        $pdf->Cell($amountW, 8, 'Iznos (EUR)', 1, 1, 'R', true);
    }

    private function absoluteAssetPath(string $relativePath): string
    {
        return realpath(__DIR__ . '/../../../' . ltrim($relativePath, '/\\')) ?: (__DIR__ . '/../../../' . ltrim($relativePath, '/\\'));
    }

    private function pdfText(string $value): string
    {
        $converted = @iconv('UTF-8', 'windows-1250//TRANSLIT', $value);
        return $converted !== false ? $converted : $value;
    }

    private function pdfCleanPeriod(string $value): string
    {
        $value = str_replace(
            ['siječanj', 'veljača', 'ožujak', 'svibanj', 'lipanj', 'srpanj', 'kolovoz', 'rujan', 'listopad', 'studeni', 'prosinac'],
            ['sijecanj', 'veljaca', 'ozujak', 'svibanj', 'lipanj', 'srpanj', 'kolovoz', 'rujan', 'listopad', 'studeni', 'prosinac'],
            $value
        );

        return trim($this->pdfText($value));
    }

    private function pdfStartPage(string &$content, string $title, array $totals, int $pageNumber, ?array $client, string $periodLabel, bool $firstPage = false): int
    {
        $period = $this->pdfCleanPeriod($periodLabel);
        $clientName = (string) ($client['name'] ?? 'Klijent');
        $clientAddress = trim((string) ($client['address'] ?? ''));
        $clientCity = trim((string) ($client['city'] ?? ''));
        $clientPostalCode = trim((string) ($client['postal_code'] ?? ''));
        $clientCountry = trim((string) ($client['country'] ?? ''));
        $clientVat = trim((string) ($client['vat_id'] ?? ''));
        $clientLines = [$clientName];
        if ($clientAddress !== '') {
            $clientLines[] = $clientAddress;
        }
        $cityLine = trim(implode(' ', array_filter([$clientPostalCode, $clientCity])));
        if ($cityLine !== '') {
            $clientLines[] = $cityLine;
        } elseif ($clientCountry !== '') {
            $clientLines[] = $clientCountry;
        }

        if ($firstPage) {
            $this->pdfImageAt($content, 'public/assets/img/ponta-logo.jpg', 38, 748, 129, 31);
            $this->pdfTextAt($content, 362, 805, 9, 'PONTA, Obrt za internetske portale, vl. Stjepo Hladilo', false, '0.05 0.05 0.05');
            $this->pdfTextAt($content, 426, 792, 9, 'Nova Mokošica, Vinogradarska 7', false, '0.05 0.05 0.05');
            $this->pdfTextAt($content, 451, 779, 9, 'OIB: 77663681014', false, '0.05 0.05 0.05');

            $this->pdfRect($content, 42, 708, 511, 52, '0.24 0.50 0.93');
            $this->pdfTextAt($content, 186, 733, 20, 'IZVJEŠTAJ O RADOVIMA', true, '1 1 1');
            $this->pdfTextAt($content, 267, 716, 11, $period, false, '1 1 1');

            $this->pdfTextAt($content, 42, 666, 10, 'Klijent:', true, '0.05 0.05 0.05');
            $lineY = 666;
            foreach ($clientLines as $index => $line) {
                $this->pdfTextAt($content, 142, $lineY, $index === 0 ? 10 : 9, $line, $index === 0, '0.05 0.05 0.05');
                $lineY -= 14;
            }
            if ($clientVat !== '') {
                $this->pdfTextAt($content, 142, $lineY - 2, 9, 'OIB: ' . $clientVat, false, '0.05 0.05 0.05');
            }
            $this->pdfTextAt($content, 42, 616, 10, 'Cijena po satu:', false, '0.05 0.05 0.05');
            $this->pdfTextAt($content, 142, 616, 10, number_format((float) $totals['hourly_rate'], 2, '.', '') . ' EUR', true, '0.05 0.05 0.05');

            $this->pdfRect($content, 42, 574, 511, 18, '0.94 0.96 0.98');
            $this->pdfStrokeRect($content, 42, 574, 511, 18, '0.84 0.88 0.93');
            $this->pdfTextAt($content, 46, 580, 9, 'Datum', true, '0.05 0.05 0.05');
            $this->pdfTextAt($content, 112, 580, 9, 'Opis', true, '0.05 0.05 0.05');
            $this->pdfTextAt($content, 430, 580, 9, 'Sati', true, '0.05 0.05 0.05');
            $this->pdfTextAt($content, 492, 580, 9, 'Iznos (EUR)', true, '0.05 0.05 0.05');

            return 562;
        }

        $this->pdfTextAt($content, 512, 792, 8, 'Stranica ' . $pageNumber, false, '0.42 0.42 0.42');

        $this->pdfRect($content, 42, 574, 511, 18, '0.94 0.96 0.98');
        $this->pdfStrokeRect($content, 42, 574, 511, 18, '0.84 0.88 0.93');
        $this->pdfTextAt($content, 46, 580, 9, 'Datum', true, '0.05 0.05 0.05');
        $this->pdfTextAt($content, 112, 580, 9, 'Opis', true, '0.05 0.05 0.05');
        $this->pdfTextAt($content, 430, 580, 9, 'Sati', true, '0.05 0.05 0.05');
        $this->pdfTextAt($content, 492, 580, 9, 'Iznos (EUR)', true, '0.05 0.05 0.05');

        return 562;
    }

    private function pdfStatBox(string &$content, int $x, int $y, string $label, string $value, bool $green = false): void
    {
        $fill = $green ? '0.22 0.66 0.28' : '1 1 1';
        $labelColor = $green ? '0.88 1 0.90' : '0.42 0.50 0.60';
        $valueColor = $green ? '1 1 1' : '0.08 0.15 0.28';
        $this->pdfRect($content, $x, $y, 116, 52, $fill);
        $this->pdfStrokeRect($content, $x, $y, 116, 52, $green ? '0.22 0.66 0.28' : '0.86 0.90 0.95');
        $this->pdfTextAt($content, $x + 12, $y + 31, 8, $label, false, $labelColor);
        $this->pdfTextAt($content, $x + 12, $y + 13, 13, $value, true, $valueColor);
    }

    private function pdfFooter(string &$content, int $pageNumber): void
    {
        $this->pdfLine($content, 42, 64, 553, 64, '0.88 0.90 0.94');
        $this->pdfTextAt($content, 248, 44, 7, 'Generirano: ' . date('d/m/Y H:i'), false, '0.62 0.62 0.62');
        if ($pageNumber > 1) {
            $this->pdfTextAt($content, 512, 44, 7, 'Stranica ' . $pageNumber, false, '0.62 0.62 0.62');
        }
    }

    private function wrapPdfText(string $text, int $maxChars): array
    {
        $text = preg_replace('/\s+/', ' ', trim($text)) ?? '';
        if ($text === '') {
            return [''];
        }

        $words = explode(' ', $text);
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            $candidate = $line === '' ? $word : $line . ' ' . $word;
            if (strlen($candidate) > $maxChars && $line !== '') {
                $lines[] = $line;
                $line = $word;
                continue;
            }
            $line = $candidate;
        }
        $lines[] = $line;

        return array_slice($lines, 0, 8);
    }

    private function pdfTextAt(string &$content, int $x, int $y, int $size, string $text, bool $bold = false, string $color = '0 0 0'): void
    {
        $font = $bold ? 'F2' : 'F1';
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $this->pdfText($text));
        $content .= $color . " rg BT /{$font} {$size} Tf {$x} {$y} Td ({$escaped}) Tj ET\n";
    }

    private function pdfRect(string &$content, int $x, int $y, int $w, int $h, string $fill): void
    {
        $content .= "{$fill} rg {$x} {$y} {$w} {$h} re f\n";
    }

    private function pdfStrokeRect(string &$content, int $x, int $y, int $w, int $h, string $color): void
    {
        $content .= "{$color} RG 0.8 w {$x} {$y} {$w} {$h} re S\n";
    }

    private function pdfLine(string &$content, int $x1, int $y1, int $x2, int $y2, string $color): void
    {
        $content .= "{$color} RG 0.6 w {$x1} {$y1} m {$x2} {$y2} l S\n";
    }

    private function pdfImageAt(string &$content, string $path, int $x, int $y, int $w, int $h): void
    {
        $data = @file_get_contents($path);
        if ($data === false) {
            return;
        }

        $content .= "q {$w} 0 0 {$h} {$x} {$y} cm /Im1 Do Q\n";
    }

    private function makeSimplePdf(array $pageContents): string
    {
        $pageCount = count($pageContents);
        $imageObject = 3 + ($pageCount * 2);
        $fontRegularObject = $imageObject + 1;
        $fontBoldObject = $fontRegularObject + 1;

        $objects = [];
        $objects[] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        foreach ($pageContents as $index => $pageContent) {
            $kids[] = (3 + ($index * 2)) . ' 0 R';
        }
        $objects[] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pageCount . ' >>';

        foreach ($pageContents as $index => $pageContent) {
            $pageObject = 3 + ($index * 2);
            $contentObject = $pageObject + 1;
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents ' . $contentObject . ' 0 R /Resources << /Font << /F1 ' . $fontRegularObject . ' 0 R /F2 ' . $fontBoldObject . ' 0 R >> /XObject << /Im1 ' . $imageObject . ' 0 R >> >> >>';
            $objects[] = '<< /Length ' . strlen($pageContent) . ' >> stream' . "\n" . $pageContent . "\n" . 'endstream';
        }

        $imagePath = __DIR__ . '/../../../public/assets/img/ponta-logo.jpg';
        $imageData = @file_get_contents($imagePath);
        if ($imageData === false) {
            $imageData = '';
        }
        $objects[] = '<< /Type /XObject /Subtype /Image /Width 406 /Height 100 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($imageData) . ' >> stream' . "\n" . $imageData . "\n" . 'endstream';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= str_pad((string) $offset, 10, '0', STR_PAD_LEFT) . " 00000 n \n";
        }
        $pdf .= "trailer << /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";

        return $pdf;
    }
}
