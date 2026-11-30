<?php

if (__FILE__ == $_SERVER['SCRIPT_FILENAME']) die("This file cannot be executed directly");

/** @var int|string|null $uid */
/** @var string $currentSlug */
/** @var string $curpage */

if (!is_numeric($uid)) die("Access denied");

$creditorID = \Metadata::get('collectio_creditor_id', $uid);
$db         = \DB::getInstance();

$statusFilter = isset($_REQUEST['status']) ? preg_replace('/[^a-z]/', '', (string)$_REQUEST['status']) : 'all';
$search       = isset($_REQUEST['q']) ? trim((string)$_REQUEST['q']) : '';

// Pill colours match the case card on the invoice page (collectio_filter_invoice_show_sidebar_fn)
$allStatuses = [
    'queued'     => ['label' => 'I kø',             'pill' => 'warning'],
    'processing' => ['label' => 'Under oppfølging', 'pill' => 'accent'],
    'completed'  => ['label' => 'Fullført',         'pill' => 'success'],
    'recall'     => ['label' => 'Tilbakekalt',      'pill' => ''],
    'canceled'   => ['label' => 'Avbrutt',          'pill' => ''],
];

$counts = array_fill_keys(array_keys($allStatuses), 0);
$counts['all'] = 0;

// A case number is only stored once Predator accepts the case, so anything else (except the queue) never reached Collectio
$sentOrQueuedSql = "AND (ms.meta_data = 'queued' OR COALESCE(mc.meta_data, '') <> '')";

$countStmt = $db->prepare("
    SELECT ms.meta_data AS status, COUNT(*) AS cnt
    FROM metadata ms
    INNER JOIN invoice i
        ON i.id = CAST(SUBSTRING(ms.meta_key, 18) AS UNSIGNED)
       AND i.uid = ms.uid
    LEFT JOIN metadata mc
        ON mc.uid = ms.uid
       AND mc.meta_key = CONCAT('collectio_case_', i.id)
    WHERE ms.uid = ?
      AND ms.meta_key LIKE 'collectio\\_status\\_%'
      $sentOrQueuedSql
    GROUP BY ms.meta_data
");
$countStmt->bind_param('i', $uid);
$countStmt->execute();
$countRes = $countStmt->get_result();
while ($row = $countRes->fetch_assoc()) {
    if (isset($counts[$row['status']])) {
        $counts[$row['status']] = (int)$row['cnt'];
    }
    $counts['all'] += (int)$row['cnt'];
}
$countStmt->close();

$sql = "
    SELECT
        i.id, i.hash, i.invoiceid, i.recipient, i.value, i.last_value,
        i.duedate, i.status AS invoice_status, i.datestamp AS invoice_datestamp,
        ms.meta_data AS case_status,
        ms.datestamp AS status_datestamp,
        mc.meta_data AS case_no,
        mf.meta_data AS followup_stage,
        c.name AS client_name,
        c.client_id AS client_id,
        ls.price AS service_price,
        ls.datestamp AS service_datestamp
    FROM metadata ms
    INNER JOIN invoice i
        ON i.id = CAST(SUBSTRING(ms.meta_key, 18) AS UNSIGNED)
       AND i.uid = ms.uid
    LEFT JOIN metadata mc
        ON mc.uid = ms.uid
       AND mc.meta_key = CONCAT('collectio_case_', i.id)
    LEFT JOIN metadata mf
        ON mf.uid = ms.uid
       AND mf.meta_key = CONCAT('collectio_followup_', i.id)
    LEFT JOIN clients c
        ON c.uid = i.uid
       AND c.client_id = i.recipient
    LEFT JOIN log_services ls
        ON ls.uid = i.uid
       AND ls.ref_id = i.id
       AND ls.type = 'collectio'
    WHERE ms.uid = ?
      AND ms.meta_key LIKE 'collectio\\_status\\_%'
      $sentOrQueuedSql
";

$params = [$uid];
$types  = 'i';

if ($statusFilter !== 'all' && isset($allStatuses[$statusFilter])) {
    $sql .= " AND ms.meta_data = ? ";
    $params[] = $statusFilter;
    $types   .= 's';
}

if ($search !== '') {
    $sql .= " AND (
        CAST(i.invoiceid AS CHAR) LIKE CONCAT('%', ?, '%')
        OR c.name LIKE CONCAT('%', ?, '%')
        OR mc.meta_data LIKE CONCAT('%', ?, '%')
    ) ";
    $params[] = $search;
    $params[] = $search;
    $params[] = $search;
    $types   .= 'sss';
}

$sql .= " ORDER BY ms.datestamp DESC, i.duedate DESC";

$stmt = $db->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();

$cases = [];
while ($row = $result->fetch_assoc()) {
    $cases[] = $row;
}
$stmt->close();

$hasCreditor = is_numeric($creditorID);
$filterUrl = fn($status, $q = null) => $currentSlug.'?'.http_build_query(['go' => $curpage, 'status' => $status, 'q' => $q ?? $search]);

?>

<main class="container collectio-cases-page">
    <?= page_header('Innkrevingssaker', [
        'subtitle' => 'Fakturaer sendt til oppfølging hos Collectio AS'
            .($hasCreditor ? ' <span class="cv-pill">Kreditor-ID '.htmlspecialchars((string) $creditorID).'</span>' : ''),
        'back' => [$currentSlug.'?go=portal', 'Oversikten'],
        'actions' => [
            ['label' => 'Kontakt Collectio', 'icon' => 'envelope', 'url' => 'mailto:post@collectio.no'],
            ['label' => '22 80 62 90', 'icon' => 'phone', 'url' => 'tel:+4722806290'],
        ],
        'mobile_menu' => false,
    ]) ?>

    <?php if (!$hasCreditor): ?>
        <div class="cv-alert cv-alert--warning">
            <i class="hio hio-exclamation-triangle"></i>
            <div>
                <strong>Inkassotjenesten er ikke aktivert</strong>
                <small>Du må <a href="#" class="collectio_accept_terms">godta vilkår og betingelser</a> for å aktivere automatisk oppfølging med purring og inkasso.</small>
            </div>
        </div>
    <?php endif; ?>

    <section class="cv-card collectio-cases">
        <div class="collectio-cases__toolbar">
            <nav class="cv-segment collectio-cases__filter" aria-label="Filtrer etter status">
                <?php foreach (['all' => ['label' => 'Alle', 'pill' => null]] + $allStatuses as $key => $meta): ?>
                    <a href="<?=$filterUrl($key)?>" class="<?=$statusFilter === $key ? 'is-active' : ''?>">
                        <?php if ($meta['pill'] !== null): ?>
                            <span class="collectio-cases__dot<?=$meta['pill'] ? ' is-'.$meta['pill'] : ''?>"></span>
                        <?php endif; ?>
                        <?=$meta['label']?>
                        <span class="collectio-cases__count"><?=$counts[$key] ?? 0?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
            <form method="get" action="" class="cv-search collectio-cases__search" role="search">
                <input type="hidden" name="go" value="<?=htmlspecialchars($curpage)?>">
                <input type="hidden" name="status" value="<?=htmlspecialchars($statusFilter)?>">
                <i class="hio hio-magnifying-glass"></i>
                <input type="search" name="q" value="<?=htmlspecialchars($search)?>" placeholder="Søk faktura, kunde eller saksnr." aria-label="Søk i saker">
                <?php if ($search !== ''): ?>
                    <a href="<?=$filterUrl($statusFilter, '')?>" class="collectio-cases__clear" aria-label="Nullstill søk"><i class="hio hio-x-mark"></i></a>
                <?php endif; ?>
            </form>
        </div>

        <?php if (empty($cases)): ?>
            <div class="clients-empty">
                <i class="hio hio-inbox"></i>
                <strong>Ingen saker funnet</strong>
                <span><?= $search !== '' || $statusFilter !== 'all' ? 'Prøv å endre filteret eller søket.' : 'Du har ingen innkrevingssaker ennå.' ?></span>
            </div>
        <?php else: ?>
            <div class="collectio-case collectio-case--head" aria-hidden="true">
                <span>Kunde</span>
                <span class="collectio-case__facts"><span>Saksnr.</span><span>Forfall</span><span>Sendt</span></span>
                <span class="collectio-case__amount">Beløp</span>
                <span>Status</span>
            </div>
            <ul class="collectio-cases__list">
                <?php foreach ($cases as $case):
                    $caseStatus = $case['case_status'];
                    $meta       = $allStatuses[$caseStatus] ?? ['label' => $caseStatus, 'pill' => ''];
                    $hash       = $case['hash'];
                    $caseNo     = $case['case_no'];
                    $invoiceUrl = $currentSlug . '?go=showinvoice&hash=' . urlencode($hash);
                    $clientUrl  = $case['client_id'] ? $currentSlug . '?go=client&id=' . (int)$case['client_id'] : null;
                    $ddId       = 'dropdownCaseActions_'.(int)$case['id'];
                ?>
                    <li class="collectio-case" data-hash="<?=htmlspecialchars($hash)?>" data-status="<?=htmlspecialchars($caseStatus)?>">
                        <div class="collectio-case__client">
                            <?php if ($clientUrl): ?>
                                <a href="<?=$clientUrl?>" class="collectio-case__name"><?=htmlspecialchars($case['client_name'] ?? 'Ukjent')?></a>
                            <?php else: ?>
                                <span class="collectio-case__name"><?=htmlspecialchars($case['client_name'] ?? '—')?></span>
                            <?php endif; ?>
                            <a href="<?=$invoiceUrl?>" class="collectio-case__invoice">Faktura #<?=htmlspecialchars($case['invoiceid'])?></a>
                        </div>
                        <div class="collectio-case__facts">
                            <span><small>Sak</small> <b><?= !empty($caseNo) ? htmlspecialchars($caseNo) : '—' ?></b></span>
                            <span><small>Forfall</small> <?=format_time_form($case['duedate'])?></span>
                            <span><small>Sendt</small> <?=format_time_form($case['status_datestamp'])?></span>
                        </div>
                        <div class="collectio-case__amount">
                            <b>NOK <?=currency_nor2((float)$case['value'])?></b>
                            <?php if ((float)$case['last_value'] > 0 && (float)$case['last_value'] !== (float)$case['value']): ?>
                                <small>Rest NOK <?=currency_nor2((float)$case['last_value'])?></small>
                            <?php endif; ?>
                        </div>
                        <div class="collectio-case__status">
                            <span class="cv-pill<?=$meta['pill'] ? ' cv-pill--'.$meta['pill'] : ''?>"><span class="cv-pill__dot"></span><?=htmlspecialchars($meta['label'])?></span>
                            <div class="collectio-status-live d-none"></div>
                        </div>
                        <div class="collectio-case__actions dropdown dropdown-config">
                            <button class="row-menu-btn" type="button" id="<?=$ddId?>" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="Flere valg">
                                <i class="hio hio-ellipsis-horizontal"></i>
                            </button>
                            <div class="dropdown-menu dropdown-menu-right" aria-labelledby="<?=$ddId?>" style="min-width: 195px;">
                                <a class="dropdown-item" href="<?=$invoiceUrl?>">
                                    <i class="hio hio-document-text"></i> Se faktura
                                </a>
                                <?php if ($clientUrl): ?>
                                    <a class="dropdown-item" href="<?=$clientUrl?>">
                                        <i class="hio hio-identification"></i> Se kunde
                                    </a>
                                <?php endif; ?>

                                <?php if ($caseStatus === 'processing' && !empty($caseNo)): ?>
                                    <?php /*
                                    <div class="dropdown-divider"></div>
                                    <a class="dropdown-item collectio-get-status" href="#" data-hash="<?=htmlspecialchars($hash)?>">
                                        <i class="hio hio-arrow-path"></i> Hent gjeldende status
                                    </a>
                                    <a class="dropdown-item text-danger collectio-recall-case" href="#" data-hash="<?=htmlspecialchars($hash)?>" data-case="<?=htmlspecialchars($caseNo)?>">
                                        <i class="hio hio-arrow-uturn-left"></i> Tilbakekall sak
                                    </a>
                                    */ ?>
                                <?php endif; ?>

                                <?php if ($caseStatus === 'queued'): ?>
                                    <div class="dropdown-divider"></div>
                                    <a class="dropdown-item text-danger collectio-stop-case" href="#" data-hash="<?=htmlspecialchars($hash)?>">
                                        <i class="hio hio-x-circle"></i> Stopp oppfølging
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <p class="collectio-cases__note">
        <i class="hio hio-information-circle"></i>
        Saker vises her når oppfølgingen har fått en status. Status og tilbakekall oppdateres direkte mot Collectio AS.
    </p>
</main>

<style>
    .collectio-cases {
        overflow: visible;
    }
    .collectio-cases__toolbar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: .75rem;
        padding: 1rem 1.1rem;
        border-bottom: 1px solid var(--cv-border);
    }
    .collectio-cases__filter {
        flex-wrap: wrap;
        max-width: 100%;
    }
    .collectio-cases__filter a {
        display: inline-flex;
        align-items: center;
        gap: .4rem;
        white-space: nowrap;
    }
    .collectio-cases__count {
        font-size: .75rem;
        font-variant-numeric: tabular-nums;
        color: var(--cv-text-subtle);
    }
    .collectio-cases__dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: var(--cv-text-subtle);
    }
    .collectio-cases__dot.is-warning { background: var(--cv-warning); }
    .collectio-cases__dot.is-accent  { background: var(--cv-accent); }
    .collectio-cases__dot.is-success { background: var(--cv-success); }
    .collectio-cases__search {
        flex: 0 1 18rem;
    }
    .collectio-cases__clear {
        display: inline-flex;
        color: var(--cv-text-subtle);
    }
    .collectio-cases__list {
        margin: 0;
        padding: 0;
        list-style: none;
    }

    /* Rows: client, case facts, amount, status, menu */
    .collectio-case {
        display: grid;
        grid-template-columns: minmax(0, 1fr) 21rem 8.5rem 9.5rem 28px;
        align-items: center;
        gap: 1rem;
        padding: .8rem 1.1rem;
        border-bottom: 1px solid var(--cv-border);
        font-size: .875rem;
    }
    .collectio-cases__list .collectio-case:last-child {
        border-bottom: 0;
    }
    .collectio-cases__list .collectio-case:hover {
        background: #f8fafc;
    }
    .collectio-case--head {
        padding-top: .6rem;
        padding-bottom: .6rem;
        background: #fbfcfd;
        font-size: .6875rem;
        font-weight: 600;
        letter-spacing: .06em;
        text-transform: uppercase;
        color: var(--cv-text-subtle);
    }
    .collectio-case__client {
        display: flex;
        flex-direction: column;
        min-width: 0;
    }
    .collectio-case__name {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        font-weight: 600;
        color: var(--cv-text);
    }
    .collectio-case__invoice {
        font-size: .8125rem;
        color: var(--cv-accent);
    }
    .collectio-case__facts {
        display: grid;
        grid-template-columns: 7rem 1fr 1fr;
        gap: 1rem;
        font-variant-numeric: tabular-nums;
        color: var(--cv-text-muted);
    }
    .collectio-case__facts b {
        font-weight: 600;
        color: var(--cv-text);
    }
    .collectio-case__facts small {
        display: none;
    }
    .collectio-case__amount {
        display: flex;
        flex-direction: column;
        text-align: right;
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }
    .collectio-case__amount b {
        font-weight: 600;
    }
    .collectio-case__amount small,
    .collectio-status-live {
        font-size: .75rem;
        color: var(--cv-text-muted);
    }
    .collectio-case__actions {
        justify-self: end;
    }
    .collectio-cases__note {
        display: flex;
        gap: .4rem;
        margin: .75rem 0 0;
        font-size: .75rem;
        color: var(--cv-text-muted);
    }

    @media (max-width: 991.98px) {
        .collectio-case {
            grid-template-columns: minmax(0, 1fr) auto 28px;
            grid-template-areas:
                "client amount actions"
                "facts status actions";
            gap: .35rem .75rem;
        }
        .collectio-case--head {
            display: none;
        }
        .collectio-case__client  { grid-area: client; }
        .collectio-case__facts   { grid-area: facts; }
        .collectio-case__amount  { grid-area: amount; }
        .collectio-case__status  { grid-area: status; align-self: start; justify-self: end; text-align: right; }
        .collectio-case__actions { grid-area: actions; align-self: center; }
        .collectio-case__facts {
            display: flex;
            flex-wrap: wrap;
            gap: .1rem .75rem;
            font-size: .75rem;
        }
        .collectio-case__facts small {
            display: inline;
            color: var(--cv-text-subtle);
        }
        .collectio-cases__search {
            flex: 1 1 100%;
        }
    }
    @media (max-width: 575.98px) {
        .collectio-cases__toolbar {
            padding: .85rem;
        }
        .collectio-cases__filter a {
            padding: .3rem .55rem;
        }
    }
</style>

<script>
$(function () {
    const AJAX_URL = '/plugins/collectio/ajax/ajax.php';

    function disable($el) { $el.css('pointer-events', 'none').css('opacity', 0.6); }
    function enable($el)  { $el.css('pointer-events', '').css('opacity', 1); }

    $(document).on('click', '.collectio-get-status', function (e) {
        e.preventDefault();
        const $link  = $(this);
        const hash   = $link.data('hash');
        const $live  = $link.closest('.collectio-case').find('.collectio-status-live');

        disable($link);
        $live.removeClass('d-none').html('<i class="spinner-border spinner-border-sm mr-1"></i> Henter status…');

        $.ajax({
            url: AJAX_URL,
            type: 'GET',
            dataType: 'JSON',
            data: { req: 'get_status', hash: hash }
        }).done(function (resp) {
            $live.html(resp && resp.response ? resp.response : 'Ingen status returnert.');
        }).fail(function () {
            $live.html('<span class="text-danger">Kunne ikke hente status.</span>');
        }).always(function () {
            enable($link);
        });
    });

    $(document).on('click', '.collectio-recall-case', function (e) {
        e.preventDefault();
        const $link   = $(this);
        const hash    = $link.data('hash');
        const caseNo  = $link.data('case');

        $.fn.confirm(
            'Vil du tilbakekalle sak <b>' + caseNo + '</b> fra Collectio?<br><small>Saken stanses hos partner og du overtar selv videre oppfølging.</small>',
            function (ans) {
                if (!ans) return;
                show_loader();

                $.ajax({
                    url: AJAX_URL,
                    type: 'GET',
                    dataType: 'JSON',
                    data: { req: 'recall_case', hash: hash }
                }).done(function (resp) {
                    hide_loader();
                    if (resp && resp.status === 'success') {
                        $.fn.alert('Saken er tilbakekalt.', 'Vellykket', function () { window.location.reload(); });
                    } else {
                        $.fn.alert((resp && resp.message) ? resp.message : 'Kunne ikke tilbakekalle sak.', 'Feil');
                    }
                }).fail(function () {
                    hide_loader();
                    $.fn.alert('Kunne ikke kommunisere med server.', 'Feil');
                });
            }
        );
    });

    $(document).on('click', '.collectio-stop-case', function (e) {
        e.preventDefault();
        const hash = $(this).data('hash');

        $.fn.confirm('Vil du avbryte automatisk oppfølging for denne fakturaen?', function (ans) {
            if (!ans) return;
            show_loader();

            $.ajax({
                url: AJAX_URL,
                type: 'GET',
                dataType: 'JSON',
                data: { req: 'stop_case', hash: hash }
            }).done(function (resp) {
                hide_loader();
                if (resp && resp.status === 'ok') {
                    window.location.reload();
                } else {
                    $.fn.alert((resp && resp.message) ? resp.message : 'Kunne ikke stoppe oppfølging.', 'Feil');
                }
            }).fail(function () {
                hide_loader();
                $.fn.alert('Kunne ikke kommunisere med server.', 'Feil');
            });
        });
    });
});
</script>
