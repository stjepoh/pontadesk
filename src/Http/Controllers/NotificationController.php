<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Repositories\ClientRepository;
use App\Repositories\NotificationRepository;

final class NotificationController extends AdminController
{
    public function index(): void
    {
        $this->requireAdmin();

        try {
            $clients = (new ClientRepository())->all();
            $repository = new NotificationRepository();
            $clientFilter = (int) ($_GET['client_id'] ?? 0);
            $severityFilter = (string) ($_GET['severity'] ?? 'all');
            $activeFilter = (string) ($_GET['active'] ?? '1');
            $notifications = $this->filterNotifications($repository->all(), $clientFilter, $severityFilter, $activeFilter);
            $upcoming = $this->filterNotifications($repository->upcoming(30), $clientFilter, $severityFilter, $activeFilter);
            $notifications = $this->sortByExpiry($notifications);
            $upcoming = $this->sortByExpiry($upcoming);
            $showForm = (string) ($_GET['add'] ?? '') === '1';
            $editId = (int) ($_GET['edit'] ?? 0);
            $editing = $editId > 0 ? $repository->find($editId) : null;

            $this->renderPage(
                'Notifikacije',
                'Evidencija stavki kojima istječe rok, poput licenci, domena, servisa i ugovora.',
                $this->content($clients, $notifications, $upcoming, $repository, $showForm, $editing, $clientFilter, $severityFilter, $activeFilter),
                'notifications',
                '<a class="btn notifications-add-button" href="/notifications?add=1"><span>+</span> Nova stavka</a>',
                'notifications-page'
            );
        } catch (\Throwable) {
            $this->renderPage(
                'Notifikacije',
                'Evidencija stavki kojima istječe rok, poput licenci, domena, servisa i ugovora.',
                '<section class="panel pad"><div class="muted">Stranica trenutno ne može učitati podatke. Provjerite log i pokušajte ponovno.</div></section>',
                'notifications',
                '<a class="btn notifications-add-button" href="/notifications?add=1"><span>+</span> Nova stavka</a>',
                'notifications-page'
            );
        }
    }

    public function store(): void
    {
        $this->requireAdmin();

        $clientId = (int) ($_POST['client_id'] ?? 0);
        $itemName = trim((string) ($_POST['item_name'] ?? ''));
        $expiresOn = $this->normalizeDate((string) ($_POST['expires_on'] ?? ''));
        $id = (int) ($_POST['id'] ?? 0);

        if ($clientId > 0 && $itemName !== '' && $expiresOn !== '' && (new ClientRepository())->find($clientId) !== null) {
            $repo = new NotificationRepository();
            $payload = [
                'client_id' => $clientId,
                'item_name' => $itemName,
                'expires_on' => $expiresOn,
                'note' => trim((string) ($_POST['note'] ?? '')),
                'severity' => (string) ($_POST['severity'] ?? 'normal'),
                'remind_days' => (int) ($_POST['remind_days'] ?? 30),
                'active' => !empty($_POST['active']),
            ];

            if ($id > 0) {
                $repo->update($id, $payload);
            } else {
                $repo->create($payload);
            }
        }

        $this->redirect('/notifications');
    }

    public function delete(): void
    {
        $this->requireAdmin();

        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            (new NotificationRepository())->delete($id);
        }

        $this->redirect('/notifications');
    }

    /**
     * @param array<int, array<string, mixed>> $clients
     * @param array<int, array<string, mixed>> $notifications
     * @param array<int, array<string, mixed>> $upcoming
     */
    private function content(array $clients, array $notifications, array $upcoming, NotificationRepository $repository, bool $showForm, ?array $editing = null, int $clientFilter = 0, string $severityFilter = 'all', string $activeFilter = 'all'): string
    {
        $severityOptions = $repository->severityOptions();
        $filterUrl = static function (array $extra = []) use ($clientFilter, $severityFilter, $activeFilter): string {
            $query = array_filter([
                'client_id' => $clientFilter > 0 ? $clientFilter : null,
                'severity' => $severityFilter !== 'all' ? $severityFilter : null,
                'active' => $activeFilter !== 'all' ? $activeFilter : null,
            ] + $extra, static fn($value): bool => $value !== null && $value !== '');
            $query['add'] = null;
            $query['edit'] = null;
            $query = array_filter($query, static fn($value): bool => $value !== null && $value !== '');
            return '/notifications' . ($query !== [] ? '?' . http_build_query($query) : '');
        };

        ob_start();
        ?>
        <style>
            .notifications-page{max-width:1180px}
            .notifications-page .hero h1{font-size:28px;letter-spacing:-.04em}
            .notifications-layout{display:grid;grid-template-columns:1.05fr .95fr;gap:18px}
            .notifications-panel{padding:18px}
            .notifications-filters{display:grid;grid-template-columns:1fr 160px 160px auto;gap:12px;align-items:end;margin-bottom:16px}
            .notifications-filters label{display:block;margin-bottom:7px;font-size:13px;font-weight:800;color:#243a5d}
            .notifications-filters .actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
            .notifications-form{display:grid;grid-template-columns:1fr 1fr;gap:12px;align-items:end}
            .notifications-form label{display:block;margin-bottom:7px;font-size:13px;font-weight:800;color:#243a5d}
            .notifications-form textarea{min-height:112px;grid-column:1/-1}
            .notifications-form .full{grid-column:1/-1}
            .notifications-form-actions{grid-column:1/-1;display:flex;gap:10px;flex-wrap:wrap}
            .notifications-add-button{background:#111;color:#fff;border-radius:7px;height:40px;box-shadow:0 4px 10px rgba(0,0,0,.22)}
            .notifications-add-button:hover{background:#1e1e1e}
            .notifications-list,.notifications-upcoming{display:grid;gap:12px}
            .notification-card{border:1px solid #dde6f1;border-radius:16px;padding:16px;background:linear-gradient(180deg,#fff 0,#fbfdff 100%);box-shadow:0 6px 18px rgba(16,35,63,.05)}
            .notification-head{display:flex;justify-content:space-between;gap:14px;align-items:flex-start}
            .notification-title{font-size:16px;font-weight:850;color:#10233f}
            .notification-meta{margin-top:6px;color:#60738d;font-size:13px;line-height:1.45}
            .notification-pill{display:inline-flex;align-items:center;height:26px;padding:0 10px;border-radius:999px;font-size:12px;font-weight:800}
            .severity-low{background:#ecfdf3;color:#1f8f4a}
            .severity-normal{background:#eef4ff;color:#3761db}
            .severity-high{background:#fff4e4;color:#b66100}
            .severity-critical{background:#ffe4e4;color:#c32020}
            .notification-note{margin-top:10px;color:#3c4d67;line-height:1.5;font-size:14px;white-space:pre-wrap}
            .notification-delete button{border:0;background:transparent;color:#bcc7d8;cursor:pointer;padding:4px 6px}
            .notification-delete button:hover{color:#e74b4b}
            .upcoming-card{padding:18px;border-radius:18px;border:1px solid #ffcc9b;background:linear-gradient(180deg,#fff9f1 0,#fff 100%);box-shadow:0 8px 22px rgba(220,138,38,.09)}
            .upcoming-head{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;margin-bottom:12px}
            .upcoming-head h2{margin:0;font-size:18px;letter-spacing:-.02em}
            .upcoming-head p{margin:4px 0 0;color:#7f5a17;font-size:13px}
            .upcoming-row{display:grid;grid-template-columns:1fr auto;gap:12px;align-items:center;padding:12px 14px;border:1px solid rgba(201,119,26,.16);border-radius:14px;background:rgba(255,255,255,.74)}
            .upcoming-row strong{display:block;color:#10233f}
            .upcoming-row small{display:block;color:#6f7f97;margin-top:3px}
            .upcoming-days{height:30px;display:inline-flex;align-items:center;justify-content:center;padding:0 11px;border-radius:999px;background:#f59e0b;color:#fff;font-size:12px;font-weight:900;white-space:nowrap}
            .notifications-empty{padding:18px;color:#6f7f97}
            @media (max-width:980px){.notifications-layout{grid-template-columns:1fr}.notifications-form,.notifications-filters{grid-template-columns:1fr}}
        </style>

        <div class="notifications-layout">
            <section class="panel notifications-panel">
                <div class="section-title">
                    <h2>Evidencija isteka</h2>
                    <span class="muted"><?= count($notifications) ?> stavki</span>
                </div>

                <form class="notifications-filters" method="get" action="/notifications" data-notifications-filter>
                    <div>
                        <label>Klijent</label>
                        <select class="input" name="client_id">
                            <option value="0">Svi klijenti</option>
                            <?php foreach ($clients as $client): ?>
                                <option value="<?= (int) $client['id'] ?>" <?= $clientFilter === (int) $client['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $client['name'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Važnost</label>
                        <select class="input" name="severity">
                            <option value="all" <?= $severityFilter === 'all' ? 'selected' : '' ?>>Sve</option>
                            <?php foreach ($severityOptions as $value => $label): ?>
                                <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" <?= $severityFilter === $value ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Status</label>
                        <select class="input" name="active">
                            <option value="all" <?= $activeFilter === 'all' ? 'selected' : '' ?>>Sve</option>
                            <option value="1" <?= $activeFilter === '1' ? 'selected' : '' ?>>Aktivne</option>
                            <option value="0" <?= $activeFilter === '0' ? 'selected' : '' ?>>Neaktivne</option>
                        </select>
                    </div>
                    <div class="actions">
                        <a class="btn secondary" href="/notifications">Poništi</a>
                    </div>
                </form>

                <?php if ($showForm || $editing !== null): ?>
                    <form method="post" action="/notifications" class="notifications-form">
                        <?php if ($editing !== null): ?>
                            <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
                        <?php endif; ?>
                        <div>
                            <label>Klijent</label>
                            <select class="input" name="client_id" required>
                                <option value="">Odaberi klijenta</option>
                                <?php foreach ($clients as $client): ?>
                                    <option value="<?= (int) $client['id'] ?>" <?= $editing !== null && (int) ($editing['client_id'] ?? 0) === (int) $client['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $client['name'], ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label>Što istječe</label>
                            <input class="input" name="item_name" required placeholder="Npr. Bitdefender licenca" value="<?= htmlspecialchars((string) ($editing['item_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div>
                            <label>Datum isteka</label>
                            <?= $this->dateField('expires_on', (string) ($editing['expires_on'] ?? ''), true) ?>
                        </div>
                        <div>
                            <label>Podsjetnik prije</label>
                            <input class="input" type="number" min="0" max="365" name="remind_days" value="<?= htmlspecialchars((string) ($editing['remind_days'] ?? 30), ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div>
                            <label>Važnost</label>
                            <select class="input" name="severity">
                                <?php foreach ($severityOptions as $value => $label): ?>
                                    <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" <?= (string) ($editing['severity'] ?? 'normal') === $value ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <label class="notifications-active"><input type="checkbox" name="active" value="1" <?= $editing === null || !empty($editing['active']) ? 'checked' : '' ?>> Aktivno</label>
                        <div class="full">
                            <label>Napomena</label>
                            <textarea class="input" name="note" placeholder="Dodaj bilješku, uvjete obnove, kontakt ili napomenu za klijenta..."><?= htmlspecialchars((string) ($editing['note'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                        </div>
                        <div class="notifications-form-actions">
                            <button class="btn" type="submit"><?= $editing !== null ? 'Ažuriraj' : 'Spremi' ?></button>
                            <a class="btn secondary" href="/notifications"><?= $editing !== null ? 'Odustani' : 'Zatvori' ?></a>
                        </div>
                    </form>
                <?php endif; ?>

                <div class="notifications-list" style="margin-top: <?= $showForm ? '18px' : '0' ?>;">
                    <?php if ($notifications === []): ?>
                        <div class="notifications-empty">Još nema unesenih stavki isteka. Dodaj prvu licencu, ugovor ili napomenu koja treba podsjetnik.</div>
                    <?php endif; ?>

                    <?php foreach ($notifications as $notification): ?>
                        <article class="notification-card">
                            <div class="notification-head">
                                <div>
                                    <div class="notification-title"><?= htmlspecialchars((string) ($notification['item_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="notification-meta">
                                        <strong><?= htmlspecialchars((string) ($notification['client_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong><br>
                                        Istječe <?= htmlspecialchars($this->formatDate((string) ($notification['expires_on'] ?? '')), ENT_QUOTES, 'UTF-8') ?>
                                        <?php if ((int) ($notification['remind_days'] ?? 0) > 0): ?>
                                            · Podsjetnik <?= (int) $notification['remind_days'] ?> dana ranije
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <span class="notification-pill severity-<?= htmlspecialchars((string) ($notification['severity'] ?? 'normal'), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($severityOptions[(string) ($notification['severity'] ?? 'normal')] ?? 'Normalno', ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>
                            <?php if (trim((string) ($notification['note'] ?? '')) !== ''): ?>
                                <div class="notification-note"><?= htmlspecialchars((string) $notification['note'], ENT_QUOTES, 'UTF-8') ?></div>
                            <?php endif; ?>
                            <div style="display:flex;gap:8px;justify-content:flex-end;align-items:center">
                                <a class="btn secondary" style="height:30px;padding:0 10px;border-radius:10px;font-size:12px" href="/notifications?edit=<?= (int) ($notification['id'] ?? 0) ?>">Uredi</a>
                                <form method="post" action="/notifications/delete" class="notification-delete" onsubmit="return confirm('Obrisati ovu stavku?')">
                                    <input type="hidden" name="id" value="<?= (int) ($notification['id'] ?? 0) ?>">
                                    <button type="submit">Obriši</button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>

            <aside class="upcoming-card">
                <div class="upcoming-head">
                    <div>
                        <h2>Idućih 30 dana</h2>
                        <p>Stavke koje istječu uskoro i trebaju prioritet.</p>
                    </div>
                    <span class="notification-pill severity-high"><?= count($upcoming) ?> zapisa</span>
                </div>
                <div class="notifications-upcoming">
                    <?php if ($upcoming === []): ?>
                        <div class="notifications-empty">Nema stavki koje istječu unutar sljedećih 30 dana.</div>
                    <?php endif; ?>
                    <?php foreach ($upcoming as $item): ?>
                        <?php
                        $expiresOn = \DateTimeImmutable::createFromFormat('Y-m-d', (string) ($item['expires_on'] ?? ''));
                        $daysLeft = $expiresOn instanceof \DateTimeImmutable ? (int) (new \DateTimeImmutable('today'))->diff($expiresOn)->format('%a') : 0;
                        ?>
                        <div class="upcoming-row">
                            <div>
                                <strong><?= htmlspecialchars((string) ($item['client_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>
                                <small><?= htmlspecialchars((string) ($item['item_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?> · istječe <?= htmlspecialchars($this->formatDate((string) ($item['expires_on'] ?? '')), ENT_QUOTES, 'UTF-8') ?></small>
                            </div>
                            <span class="upcoming-days"><?= $daysLeft ?> dana</span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </aside>
        </div>
        <?php

        $html = (string) ob_get_clean();
        $html .= <<<HTML
<script>
(function () {
    const form = document.querySelector('[data-notifications-filter]');
    if (!form) return;
    form.querySelectorAll('select').forEach(function (field) {
        field.addEventListener('change', function () {
            form.requestSubmit ? form.requestSubmit() : form.submit();
        });
    });
})();
</script>
HTML;

        return $html;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function filterNotifications(array $rows, int $clientFilter, string $severityFilter, string $activeFilter): array
    {
        return array_values(array_filter($rows, static function (array $row) use ($clientFilter, $severityFilter, $activeFilter): bool {
            if ($clientFilter > 0 && (int) ($row['client_id'] ?? 0) !== $clientFilter) {
                return false;
            }
            if ($severityFilter !== 'all' && (string) ($row['severity'] ?? 'normal') !== $severityFilter) {
                return false;
            }
            if ($activeFilter !== 'all' && (string) ($row['active'] ?? 1) !== $activeFilter) {
                return false;
            }
            return true;
        }));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function sortByExpiry(array $rows): array
    {
        usort($rows, static function (array $a, array $b): int {
            $aDate = (string) ($a['expires_on'] ?? '');
            $bDate = (string) ($b['expires_on'] ?? '');
            return strcmp($aDate, $bDate)
                ?: strcmp((string) ($a['client_name'] ?? ''), (string) ($b['client_name'] ?? ''))
                ?: strcmp((string) ($a['item_name'] ?? ''), (string) ($b['item_name'] ?? ''));
        });

        return $rows;
    }

    private function normalizeDate(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        foreach (['Y-m-d', 'd/m/Y', DATE_ATOM] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value);
            if ($date instanceof \DateTimeImmutable) {
                return $date->format('Y-m-d');
            }
        }

        $timestamp = strtotime($value);
        return $timestamp !== false ? date('Y-m-d', $timestamp) : $value;
    }
}
