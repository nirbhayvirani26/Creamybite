<?php
// ============================================================
//  Creamy Bite – Admin Dashboard
//  Tabs: Orders | Products | Gallery | Categories
// ============================================================
require_once __DIR__ . '/_guard.php';   // session, admin check, CSRF helpers
require_once __DIR__ . '/../includes/product_icons.php';
require_once __DIR__ . '/_permissions.php';   // which sections this session may use

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

$successMsg = '';
$errorMsg   = '';

// ── Handle product delete ─────────────────────────────────
//
// POST only. This was a GET link carrying its own token in the query string,
// which meant anything that follows links while the owner is signed in — a
// browser prefetching on hover, an extension, a link scanner, a crawler —
// deleted products without a single click. That is not theoretical: an
// automated pass over the admin panel wiped every product image on disk in
// under a second. The data-confirm dialog does not help, because none of
// those things click, and it is skipped entirely if the JavaScript fails.
//
// A GET is required by HTTP to be safe to repeat and safe to fetch
// speculatively. Deleting a row and unlinking a file is neither.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_product' && isset($_POST['id'])) {
    csrfCheck();
    adminRequire('products');
    $delId = (int)$_POST['id'];
    try {
        $imgRow = $pdo->prepare("SELECT image FROM products WHERE id = :id");
        $imgRow->execute(['id' => $delId]);
        $imgData = $imgRow->fetch();
        if ($imgData && !empty($imgData['image'])) {
            $imgPath = __DIR__ . '/../assets/images/products/' . $imgData['image'];
            if (file_exists($imgPath)) { unlink($imgPath); }
        }
        $pdo->prepare("DELETE FROM products WHERE id = :id")->execute(['id' => $delId]);
        $successMsg = 'Product deleted successfully.';
    } catch (PDOException $e) {
        $errorMsg = 'Could not delete product: ' . $e->getMessage();
    }
}

// ── Handle Trade Account Status Update ────────────────────
// POST only, for the reason given on the product delete above: a link that
// changes something must not be reachable by anything that merely follows
// links. Approving grants wholesale pricing across the whole catalogue and
// rejecting revokes an active account, so neither is safe to fire on a
// prefetch.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['approve_trade', 'reject_trade'], true)
    && isset($_POST['id'])) {
    csrfCheck();
    adminRequire('trade');
    $tradeId   = (int)$_POST['id'];
    $newStatus = $_POST['action'] === 'approve_trade' ? 'approved' : 'rejected';
    try {
        $stmt = $pdo->prepare("UPDATE trade_users SET status = :status WHERE id = :id");
        $stmt->execute(['status' => $newStatus, 'id' => $tradeId]);
        $successMsg = "Trade account #$tradeId status updated to " . strtoupper($newStatus) . "!";
    } catch (PDOException $e) {
        $errorMsg = "Could not update trade account: " . $e->getMessage();
    }
}

// ── Trade: show on / hide from the public Find a Stockist page ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_stockist' && isset($_POST['id'])) {
    csrfCheck();
    adminRequire('trade');
    $tradeId = (int)$_POST['id'];
    $on      = !empty($_POST['on']) ? 1 : 0;
    try {
        $pdo->prepare("UPDATE trade_users SET show_as_stockist = :on WHERE id = :id")->execute(['on' => $on, 'id' => $tradeId]);
        $successMsg = $on ? "Trade account #$tradeId is now listed on Find a Stockist." : "Trade account #$tradeId is no longer listed on Find a Stockist.";
    } catch (PDOException $e) {
        $errorMsg = 'Could not change the stockist listing — run the database update (admin/migrations/update_db.php) first.';
    }
}

// ── Reviews: approve / hide / feature / delete ────────────
// POST only — see the product delete above. "delete" here is irreversible,
// and "hide"/"approve" change what the public home page shows.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['review_action'], $_POST['id'])) {
    csrfCheck();
    adminRequire('reviews');
    $revId = (int)$_POST['id'];
    try {
        switch ($_POST['review_action']) {
            case 'approve':
                $pdo->prepare("UPDATE testimonials SET approved = 1 WHERE id = ?")->execute([$revId]);
                $successMsg = 'Review published — it is now on the home page.';
                break;
            case 'hide':
                $pdo->prepare("UPDATE testimonials SET approved = 0 WHERE id = ?")->execute([$revId]);
                $successMsg = 'Review hidden from the home page.';
                break;
            case 'feature':
                // Featured reviews sort first. Toggling rather than setting so
                // the same button un-features it.
                $pdo->prepare("UPDATE testimonials SET featured = 1 - featured WHERE id = ?")->execute([$revId]);
                $successMsg = 'Review order updated.';
                break;
            case 'delete':
                $pdo->prepare("DELETE FROM testimonials WHERE id = ?")->execute([$revId]);
                $successMsg = 'Review deleted.';
                break;
        }
    } catch (PDOException $e) {
        $errorMsg = 'Could not update that review: ' . $e->getMessage();
    }
}

// ── Reviews: add one the shop was given directly ──────────
//
// Reviews arrive by phone, by email and in person as often as they arrive
// online, so there has to be a way to record those. `source` keeps that
// distinction in the data — it is the difference between transcribing a real
// customer and inventing one, and only the first is lawful.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_review'])) {
    csrfCheck();
    adminRequire('reviews');
    $revName = trim($_POST['customer_name'] ?? '');
    $revBody = trim($_POST['body'] ?? '');
    if ($revName === '' || $revBody === '') {
        $errorMsg = 'A review needs at least a name and the review itself.';
    } else {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO testimonials (customer_name, location, rating, body, product_name, source, approved)
                 VALUES (:n, :l, :r, :b, :p, :s, 1)"
            );
            $stmt->execute([
                'n' => mb_substr($revName, 0, 120),
                'l' => mb_substr(trim($_POST['location'] ?? ''), 0, 120),
                'r' => max(1, min(5, (int)($_POST['rating'] ?? 5))),
                'b' => $revBody,
                'p' => mb_substr(trim($_POST['product_name'] ?? ''), 0, 150),
                's' => in_array($_POST['source'] ?? '', ['website','google','facebook','instagram','in_person'], true)
                        ? $_POST['source'] : 'in_person',
            ]);
            $successMsg = 'Review added and published.';
        } catch (PDOException $e) {
            $errorMsg = 'Could not save that review: ' . $e->getMessage();
        }
    }
}

// ── URL success messages ────────────────────────────────
if (isset($_GET['order_deleted'])) $successMsg = 'Order deleted successfully.';

// ── URL success messages ──────────────────────────────────
if (isset($_GET['product_added']))   $successMsg = 'New product added successfully!';
if (isset($_GET['product_updated'])) $successMsg = 'Product updated successfully!';

// A staff session bounced back here after trying a section it hasn't been
// granted (adminRequire() in admin/_permissions.php), or after clicking a
// link to a page it can no longer reach.
if (isset($_GET['access_denied'])) $errorMsg = "You don't have access to that section.";

// ── Load stats ────────────────────────────────────────────
$totalOrders   = $pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();
$pendingOrders = $pdo->query("SELECT COUNT(*) FROM orders WHERE status = 'Pending'")->fetchColumn();
// Cancelled orders must not count as revenue — the money was refunded or
// never taken, but the row keeps its Paid/Cash/Bank payment_status.
$totalRevenue  = $pdo->query("SELECT COALESCE(SUM(total_price), 0) FROM orders WHERE payment_status IN ('Paid', 'Cash', 'Bank') AND status <> 'Cancelled'")->fetchColumn();
$totalProducts = $pdo->query("SELECT COUNT(*) FROM products")->fetchColumn();

// ── Active tab ────────────────────────────────────────────
// Also decides which section a staff session actually lands on: if the
// requested tab isn't one they've been granted, fall through to the first
// one they have. $noAccessAtAll covers a brand-new staff login with nothing
// granted yet — the tab content block below shows a message for that case
// instead of silently rendering Orders to someone who wasn't granted it.
$activeTab = $_GET['tab'] ?? 'orders';
$validTabs = ['orders','products','gallery','categories','promos','stock',
              'revenue','inquiries','trade','invoices','reviews','banners','staff'];
if (!in_array($activeTab, $validTabs, true)) $activeTab = 'orders';

if (!adminCan($activeTab)) {
    $activeTab = null;
    foreach ($validTabs as $t) {
        if (adminCan($t)) { $activeTab = $t; break; }
    }
}
$noAccessAtAll = ($activeTab === null);
if ($noAccessAtAll) $activeTab = 'orders'; // placeholder only; content below is skipped entirely

// ── Load Trade Accounts ───────────────────────────────────
$tradeUsers        = [];
$pendingTradeCount = 0;
try {
    $tradeUsers = $pdo->query("SELECT * FROM trade_users ORDER BY created_at DESC")->fetchAll();
    foreach ($tradeUsers as $tu) {
        if ($tu['status'] === 'pending') $pendingTradeCount++;
    }
} catch (PDOException $e) {}

// Repeat customer detection
$repeatPhones = [];
try {
    $repeatPhones = $pdo->query("SELECT phone FROM orders GROUP BY phone HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {}
$repeatPhoneSet = array_flip($repeatPhones);
$repeatCustomerCount = count($repeatPhones);

// ── Load orders ───────────────────────────────────────────
// LEFT JOIN so an order with no delivery person recorded still appears —
// every order placed before this feature existed has sales_rep_id 0, and
// dropping those from the list would hide real orders.
//
// The thermal-receipt columns (printed_at, print_count) come down inside
// `o.*` — they are ordinary columns on `orders`, so the "printed" indicator
// on each row costs no extra query. Do NOT add a per-row lookup for them.
// On a server that has not run the migration yet the two keys are simply
// absent from the row, which the row markup below handles with `?? null`.
$orders = $pdo->query(
    "SELECT o.*, r.name AS delivered_by
       FROM orders o
       LEFT JOIN sales_reps r ON r.id = o.sales_rep_id
      ORDER BY o.created_at DESC"
)->fetchAll();

// How much has actually been refunded per order, for the "£X refunded" chip.
// Wrapped like the owner_settings lookup elsewhere — a server that hasn't
// run the migration yet just shows no chips rather than fataling the page.
$refundsByOrder = [];
try {
    $refundRows = $pdo->query("SELECT order_id, SUM(amount) AS refunded FROM order_refunds GROUP BY order_id")
                       ->fetchAll(PDO::FETCH_KEY_PAIR);
    $refundsByOrder = array_map('floatval', $refundRows);
} catch (PDOException $e) {
    $refundsByOrder = [];
}

// ── Load stock data (for Stock tab) ───────────────────────
$stockProducts      = [];
$stockMigrationDone = false;
$stockV2Done        = false; // true when total_stock + sold_online also exist
try {
    // Try full v2 schema
    $stockProducts = $pdo->query(
        "SELECT id, name, emoji, image, category,
                IFNULL(track_stock,  0) AS track_stock,
                IFNULL(total_stock,  0) AS total_stock,
                IFNULL(stock_qty,    0) AS stock_qty,
                IFNULL(damage_stock, 0) AS damage_stock,
                IFNULL(sold_offline, 0) AS sold_offline,
                IFNULL(sold_online,  0) AS sold_online
         FROM products ORDER BY name ASC"
    )->fetchAll();
    $stockMigrationDone = true;
    $stockV2Done        = true;
} catch (PDOException $e) {
    // v2 columns missing — try v1 (damage + offline only)
    try {
        $stockProducts = $pdo->query(
            "SELECT id, name, emoji, image, category,
                    IFNULL(track_stock,  0) AS track_stock,
                    IFNULL(stock_qty,    0) AS total_stock,
                    IFNULL(stock_qty,    0) AS stock_qty,
                    IFNULL(damage_stock, 0) AS damage_stock,
                    IFNULL(sold_offline, 0) AS sold_offline,
                    0 AS sold_online
             FROM products ORDER BY name ASC"
        )->fetchAll();
        $stockMigrationDone = true;
    } catch (PDOException $e2) {
        // No stock columns at all — basic fallback
        try {
            $stockProducts = $pdo->query(
                "SELECT id, name, emoji, image, category,
                        0 AS track_stock, 0 AS total_stock, 0 AS stock_qty,
                        0 AS damage_stock, 0 AS sold_offline, 0 AS sold_online
                 FROM products ORDER BY name ASC"
            )->fetchAll();
        } catch (PDOException $e3) { $stockProducts = []; }
    }
}

// ── Hang each flavour's sizes off it, with their own stock ──
//
// For a flavour that has sizes these rows are the real figures and the
// product row above is their sum, so the table shows the total first and the
// sizes it is made of underneath. $stockBySizeReady stays false on a database
// that has not had the update run yet, and the tab falls back to the old
// flavour-level view rather than breaking.
$stockBySizeReady = false;
$stockNeedsSplit  = [];   // flavours holding stock with a live size still on zero
try {
    $vRows = $pdo->query(
        "SELECT v.id, v.product_id, v.name, v.case_qty, v.price,
                IFNULL(v.available,    0) AS available,
                IFNULL(v.total_stock,  0) AS total_stock,
                IFNULL(v.stock_qty,    0) AS stock_qty,
                IFNULL(v.damage_stock, 0) AS damage_stock,
                IFNULL(v.sold_offline, 0) AS sold_offline,
                IFNULL(v.sold_online,  0) AS sold_online
           FROM product_variants v
          ORDER BY v.product_id, v.sort_order, v.id"
    )->fetchAll();
    $stockBySizeReady = true;

    $byProduct = [];
    foreach ($vRows as $v) { $byProduct[(int)$v['product_id']][] = $v; }

    foreach ($stockProducts as &$sp) {
        $sp['variants'] = $byProduct[(int)$sp['id']] ?? [];

        // Worth saying out loud: a size that is on sale but has never had a
        // figure entered reads as sold out to every customer, and the owner
        // has no reason to look at a row they never touched.
        if ((int)$sp['track_stock'] === 1 && $sp['variants'] && (int)$sp['total_stock'] > 0) {
            foreach ($sp['variants'] as $v) {
                if ((int)$v['available'] === 1 && (int)$v['total_stock'] === 0) {
                    $stockNeedsSplit[] = $sp['name'] . ' ' . $v['name'];
                }
            }
        }
    }
    unset($sp);
} catch (PDOException $e) {
    foreach ($stockProducts as &$sp) { $sp['variants'] = []; }
    unset($sp);
}


// ── Load products ─────────────────────────────────────────
$products = $pdo->query("SELECT * FROM products ORDER BY id DESC")->fetchAll();

// ── Load gallery ──────────────────────────────────────────
// Home page banners, newest ordering first so the admin list matches the
// order they appear on the site.
$bannerItems = [];
try { $bannerItems = $pdo->query("SELECT * FROM banners ORDER BY sort_order ASC, id ASC")->fetchAll(); }
catch (PDOException $e) {}

$galleryItems = [];
try { $galleryItems = $pdo->query("SELECT * FROM gallery ORDER BY sort_order ASC, created_at DESC")->fetchAll(); } catch (PDOException $e) {}

// ── Load categories ───────────────────────────────────────
$catList = [];
try { $catList = $pdo->query("SELECT * FROM categories ORDER BY sort_order ASC, name ASC")->fetchAll(); } catch (PDOException $e) {}

// ── Load promo codes ───────────────────────────────
$promoCodes = [];
try { $promoCodes = $pdo->query("SELECT * FROM promo_codes ORDER BY created_at DESC")->fetchAll(); } catch (PDOException $e) {}

// ── Invoices ────────────────────────────────────────────
require_once __DIR__ . '/../includes/invoice.php';
$invoices        = [];
$invoiceSettings = [];
$invoiceOutstanding = 0.0;
// Initialised here, not only inside the try: a failed invoice query would
// otherwise leave the rep panel referencing undefined variables.
$salesReps = [];
$repTotals = [];
try {
    // LEFT JOIN on the rep so an invoice with no rep, or one whose rep was
    // removed, still appears — an INNER JOIN would quietly hide invoices.
    $invoices = $pdo->query(
        "SELECT i.*, (i.total - i.amount_paid) AS balance_due, o.order_code, r.name AS rep_name
           FROM invoices i
      LEFT JOIN orders o     ON o.id = i.order_id
      LEFT JOIN sales_reps r ON r.id = i.sales_rep_id
       ORDER BY i.issue_date DESC, i.id DESC"
    )->fetchAll();
    $invoiceSettings = invoiceSettings($pdo);
    foreach ($invoices as $iv) {
        if ($iv['status'] !== 'void' && $iv['status'] !== 'paid') {
            $invoiceOutstanding += (float)$iv['balance_due'];
        }
    }

    // What each rep has sold and earned. Voided invoices are excluded — a
    // cancelled sale is not commission owed.
    $salesReps = invoiceSalesReps($pdo);
    $repTotals = [];
    foreach ($invoices as $iv) {
        $repId = (int)($iv['sales_rep_id'] ?? 0);
        if ($repId <= 0 || $iv['status'] === 'void') {
            continue;
        }
        if (!isset($repTotals[$repId])) {
            $repTotals[$repId] = ['count' => 0, 'sold' => 0.0, 'commission' => 0.0];
        }
        $repTotals[$repId]['count']++;
        $repTotals[$repId]['sold']       += (float)$iv['total'] - (float)$iv['vat_amount'];
        $repTotals[$repId]['commission'] += invoiceCommission($iv);
    }
} catch (PDOException $e) {
    error_log('Invoice load failed: ' . $e->getMessage());
}

$invoiceFlash = $_SESSION['invoice_flash'] ?? null;
unset($_SESSION['invoice_flash']);

// Orders that have no live invoice yet, for the "raise invoice" picker.
$uninvoicedOrders = [];
try {
    $uninvoicedOrders = $pdo->query(
        "SELECT o.id, o.order_code, o.customer_name, o.trade_business_name, o.trade_user_id, o.total_price, o.created_at
           FROM orders o
      LEFT JOIN invoices i ON i.order_id = o.id AND i.status <> 'void'
          WHERE i.id IS NULL
       ORDER BY o.created_at DESC
          LIMIT 101"
    )->fetchAll();
} catch (PDOException $e) {}

// The query asks for 101 so we can tell "exactly 100" from "more than 100".
// A picker that silently stops at 100 looks like a complete list, and an
// older order that is missing from it looks like it was already invoiced.
$uninvoicedCapped = count($uninvoicedOrders) > 100;
if ($uninvoicedCapped) {
    array_pop($uninvoicedOrders);
}

// ── Load inquiries ──────────────────────────────────────
$inquiries        = [];
$unreadInquiries  = 0;
try {
    // Auto-create table if it doesn't exist
    $pdo->exec("CREATE TABLE IF NOT EXISTS `inquiries` (
        `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `name`       VARCHAR(120) NOT NULL,
        `email`      VARCHAR(180) NOT NULL,
        `phone`      VARCHAR(30)  NOT NULL DEFAULT '',
        `message`    TEXT         NOT NULL,
        `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `is_read`    TINYINT(1)   NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Mark as read if viewing the tab
    if ($activeTab === 'inquiries') {
        $pdo->exec("UPDATE inquiries SET is_read = 1 WHERE is_read = 0");
    }
    $inquiries       = $pdo->query("SELECT * FROM inquiries ORDER BY created_at DESC")->fetchAll();
    $unreadInquiries = (int)$pdo->query("SELECT COUNT(*) FROM inquiries WHERE is_read = 0")->fetchColumn();
} catch (PDOException $e) {}

// ── Reviews tab data ──────────────────────────────────
//
// Unapproved first: those are the ones waiting on a decision, and a badge
// pointing at a list where they were buried at the bottom would be useless.
$reviewsList    = [];
$pendingReviews = 0;
try {
    $reviewsList    = $pdo->query("SELECT * FROM testimonials ORDER BY approved ASC, created_at DESC")->fetchAll();
    $pendingReviews = (int)$pdo->query("SELECT COUNT(*) FROM testimonials WHERE approved = 0")->fetchColumn();
} catch (PDOException $e) {
    // Table arrives with the migration; an un-migrated server shows an empty
    // tab and a prompt to run it, rather than a fatal error on every page.
}

// ── Revenue tab data ──────────────────────────────────
$revData = [];
if ($activeTab === 'revenue') {
    $revFrom = $_GET['rev_from'] ?? date('Y-m-01');
    $revTo   = $_GET['rev_to']   ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $revFrom)) $revFrom = date('Y-m-01');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $revTo))   $revTo   = date('Y-m-d');

    // Summary by payment status
    try {
        // Cancelled must not count as revenue here either — this query had no
        // status filter at all, so a cancelled Paid order was still adding
        // itself to the "Paid Online" stat card above.
        $rstmt = $pdo->prepare("SELECT payment_status, SUM(total_price) AS total, COUNT(*) AS cnt FROM orders WHERE DATE(created_at) BETWEEN :f AND :t AND status <> 'Cancelled' GROUP BY payment_status");
        $rstmt->execute(['f' => $revFrom, 't' => $revTo]);
        $byStatus = [];
        while ($r = $rstmt->fetch()) $byStatus[$r['payment_status']] = $r;
        $revData['online']       = (float)($byStatus['Paid']['total']  ?? 0);
        $revData['cash']         = (float)($byStatus['Cash']['total']  ?? 0);
        $revData['bank']         = (float)($byStatus['Bank']['total']  ?? 0);
        $revData['total']        = $revData['online'] + $revData['cash'] + $revData['bank'];
        $revData['unpaid_total'] = (float)($byStatus['Unpaid']['total'] ?? 0);
        $revData['unpaid_count'] = (int)($byStatus['Unpaid']['cnt']    ?? 0);
    } catch (PDOException $e) { $revData['total'] = 0; $revData['online'] = 0; $revData['cash'] = 0; $revData['bank'] = 0; $revData['unpaid_total'] = 0; $revData['unpaid_count'] = 0; }

    // Refunds actually issued/logged in this period (by refund date, not the
    // original order date — a refund can land weeks after the sale).
    try {
        $rfstmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM order_refunds WHERE DATE(created_at) BETWEEN :f AND :t");
        $rfstmt->execute(['f' => $revFrom, 't' => $revTo]);
        $revData['refunded'] = (float)$rfstmt->fetchColumn();
    } catch (PDOException $e) { $revData['refunded'] = 0.0; }

    // ── Split retail vs trade, and add invoices raised outside an order ──
    // Cancelled orders are excluded: the money was refunded or never taken,
    // but the row keeps its Paid/Cash payment_status.
    $revData['retail'] = $revData['trade'] = 0.0;
    $revData['retail_count'] = $revData['trade_count'] = 0;
    try {
        $split = $pdo->prepare(
            "SELECT CASE WHEN trade_user_id > 0 THEN 'trade' ELSE 'retail' END AS kind,
                    COALESCE(SUM(total_price), 0) AS total, COUNT(*) AS cnt
               FROM orders
              WHERE DATE(created_at) BETWEEN :f AND :t
                AND payment_status IN ('Paid','Cash','Bank')
                AND status <> 'Cancelled'
           GROUP BY kind"
        );
        $split->execute(['f' => $revFrom, 't' => $revTo]);
        while ($r = $split->fetch()) {
            $revData[$r['kind']]              = (float)$r['total'];
            $revData[$r['kind'] . '_count']   = (int)$r['cnt'];
        }
    } catch (PDOException $e) { error_log('Revenue split failed: ' . $e->getMessage()); }

    // Invoices created directly (not raised from an order) are real income
    // that no order row accounts for, so they must be added, not double
    // counted. Only the amount actually PAID counts as revenue.
    $revData['invoice_direct'] = 0.0;
    $revData['invoice_direct_count'] = 0;
    $revData['invoice_outstanding'] = 0.0;
    try {
        $ist = $pdo->prepare(
            "SELECT COALESCE(SUM(amount_paid), 0) AS paid,
                    COALESCE(SUM(total - amount_paid), 0) AS owing,
                    COUNT(*) AS cnt
               FROM invoices
              WHERE order_id IS NULL
                AND status <> 'void'
                AND DATE(issue_date) BETWEEN :f AND :t"
        );
        $ist->execute(['f' => $revFrom, 't' => $revTo]);
        if ($ir = $ist->fetch()) {
            $revData['invoice_direct']       = (float)$ir['paid'];
            $revData['invoice_direct_count'] = (int)$ir['cnt'];
            $revData['invoice_outstanding']  = (float)$ir['owing'];
        }
    } catch (PDOException $e) { error_log('Invoice revenue failed: ' . $e->getMessage()); }

    // Grand total = paid orders + paid standalone invoices.
    $revData['grand_total'] = $revData['retail'] + $revData['trade'] + $revData['invoice_direct'];

    // Product map for categories
    $revProductMap = [];
    try {
        $rows = $pdo->query("SELECT id, name, category FROM products")->fetchAll();
        foreach ($rows as $row) $revProductMap[$row['id']] = $row;
    } catch (PDOException $e) {}

    // Category breakdown + product sold qty (all-time & this month)
    $catRevenue      = [];
    $productAllTime  = [];
    $productThisMonth = [];
    $productRevenue      = [];
    $productMonthRevenue = [];
    $thisYear  = (int)date('Y');
    $thisMonth = (int)date('n');

    try {
        // For category table: filter by date range (paid only)
        $oStmt = $pdo->prepare("SELECT items_json, payment_status, created_at FROM orders WHERE DATE(created_at) BETWEEN :f AND :t");
        $oStmt->execute(['f' => $revFrom, 't' => $revTo]);
        $revOrders = $oStmt->fetchAll();
    } catch (PDOException $e) { $revOrders = []; }

    foreach ($revOrders as $o) {
        $isPaid = in_array($o['payment_status'], ['Paid', 'Cash', 'Bank']);
        $items  = json_decode($o['items_json'], true) ?? [];
        foreach ($items as $it) {
            $pid  = $it['product_id'] ?? 0;
            $cat  = $revProductMap[$pid]['category'] ?? ($it['category'] ?? 'Other');
            $qty  = (int)$it['quantity'];
            $line = (float)$it['price'] * $qty;
            if ($isPaid) {
                if (!isset($catRevenue[$cat])) $catRevenue[$cat] = ['revenue' => 0, 'qty' => 0];
                $catRevenue[$cat]['revenue'] += $line;
                $catRevenue[$cat]['qty']     += $qty;
            }
        }
    }
    arsort($catRevenue);

    // Product charts: all-time paid orders
    try {
        $allStmt = $pdo->query("SELECT items_json, created_at FROM orders WHERE payment_status IN ('Paid','Cash','Bank')");
        while ($o = $allStmt->fetch()) {
            $dt    = new DateTime($o['created_at']);
            $items = json_decode($o['items_json'], true) ?? [];
            $isThisMonth = ((int)$dt->format('Y') === $thisYear && (int)$dt->format('n') === $thisMonth);
            foreach ($items as $it) {
                // Count each SIZE separately. Aggregating on the bare product
                // name merged "500ml" and "1L" into one bar, hiding which size
                // actually sells.
                $nm  = trim(($it['name'] ?? 'Item') . ' ' . ($it['variant_name'] ?? ''));
                $qty = (int)$it['quantity'];
                $val = (float)($it['price'] ?? 0) * $qty;

                $productAllTime[$nm]  = ($productAllTime[$nm]  ?? 0) + $qty;
                $productRevenue[$nm]  = ($productRevenue[$nm]  ?? 0) + $val;
                if ($isThisMonth) {
                    $productThisMonth[$nm]    = ($productThisMonth[$nm]    ?? 0) + $qty;
                    $productMonthRevenue[$nm] = ($productMonthRevenue[$nm] ?? 0) + $val;
                }
            }
        }
    } catch (PDOException $e) {}
    arsort($productAllTime);
    arsort($productThisMonth);
    $revData['chart_alltime']   = array_slice($productAllTime,   0, 10, true);
    $revData['chart_thismonth'] = array_slice($productThisMonth, 0, 10, true);
    $revData['revenue_alltime']   = $productRevenue;
    $revData['revenue_thismonth'] = $productMonthRevenue;
    $revData['cat_revenue']     = $catRevenue;
    $revData['from']            = $revFrom;
    $revData['to']              = $revTo;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard – <?= SHOP_NAME ?></title>
    <?php require __DIR__ . '/_app_head.php'; ?>
    <link rel="stylesheet" href="<?= cbAsset('../assets/css/style.css') ?>">
    <link rel="stylesheet" href="<?= cbAsset('../assets/css/responsive.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="<?= cbAsset('assets/css/admin.css') ?>">
<!-- In-page dialogs. Every confirm/alert on this page goes through these, so
     they must load here — without them cbConfirm() is simply not defined and
     the delete buttons do nothing at all. -->
<link rel="stylesheet" href="<?= cbAsset('../assets/css/modal.css') ?>">
<script src="<?= cbAsset('../assets/js/modal.js') ?>" defer></script>
<script>
// Panels open and close on the `hidden` ATTRIBUTE, not a CSS class.
//
// A class only hides things while its stylesheet is present. When admin.css
// was missing (a partial upload), .is-hidden meant nothing: the panels sat
// permanently open and clicking the button toggled a class with no rule
// behind it, so the buttons looked broken. `hidden` is honoured by the
// browser itself, so these keep working even with no CSS at all.
function cbTogglePanel(id) {
    var el = document.getElementById(id);
    if (el) el.hidden = !el.hidden;
}
</script>
<?php include __DIR__ . '/_csrf_js.php'; ?>
</head>
<body class="admin-wrapper has-sidebar">
<?php
// ── The admin menu, defined ONCE ─────────────────────────────
// This used to be written out twice — a top navbar and a tab strip — kept
// in step by hand. They drifted: the navbar was missing Trade Accounts,
// Revenue and Inquiries entirely. One array, one render, no drift.
// The admin menu lives in _sidebar_nav.php now, so the sidebar on every other
// admin page renders from the SAME array. Two copies drift; this one already
// did once, losing Trade Accounts, Revenue and Inquiries from a second copy.
require_once __DIR__ . '/_sidebar_nav.php';

// Staff logins only see the sections they've been granted; the Staff
// section itself is owner-only regardless of what's been granted (see
// admin/_permissions.php). Drop any group header left with nothing under it.
$adminNav = array_values(array_filter($adminNav, function ($item) {
    if (isset($item['group'])) return true;
    // External module link (e.g. VAT & Accounting) rather than a ?tab= page —
    // gated by its own 'perm' key, same as the inline check the sidebar loop
    // below already does for these.
    if (isset($item['href'])) return empty($item['perm']) || adminCan($item['perm']);
    return adminCan($item['tab']);
}));
for ($i = count($adminNav) - 1; $i >= 0; $i--) {
    if (isset($adminNav[$i]['group'])) {
        $next = $adminNav[$i + 1] ?? null;
        if ($next === null || isset($next['group'])) unset($adminNav[$i]);
    }
}
$adminNav = array_values($adminNav);

// Page heading for the topbar, taken from the same array.
$pageTitles = [
    'orders'     => ['<i class="fa-solid fa-clipboard-list"></i> Orders',          'View and manage all customer orders'],
    'trade'      => ['<i class="fa-solid fa-store"></i> Trade Accounts',  'Approve and manage wholesale partners'],
    'products'   => ['<i class="fa-solid fa-ice-cream"></i> Products',        'Add, edit and price your range'],
    'stock'      => ['<i class="fa-solid fa-boxes-stacked"></i> Stock',           'Stock levels, damage and offline sales'],
    'invoices'   => ['<i class="fa-solid fa-file-invoice"></i> Invoices',        'Create, amend and track invoices'],
    'revenue'    => ['<i class="fa-solid fa-chart-line"></i> Revenue',         'Sales performance over time'],
    'banners'    => ['<i class="fa-solid fa-rectangle-ad"></i> Home Banner',     'The slider at the top of the home page'],
    'gallery'    => ['<i class="fa-solid fa-images"></i> Gallery',         'Photos shown on the public gallery'],
    'categories' => ['<i class="fa-solid fa-tags"></i> Categories',      'Organise the menu'],
    'promos'     => ['<i class="fa-solid fa-ticket"></i> Promos',          'Discount codes'],
    // Heading for admin/store.php, which is its own page rather than a tab
    // here. Kept in this array so there is one place the admin headings live.
    'store'      => ['<i class="fa-solid fa-truck-fast"></i> Delivery &amp; Offers', 'Delivery charges, offers and cart messages'],
    'inquiries'  => ['<i class="fa-solid fa-envelope-open-text"></i> Inquiries',        'Messages from the contact form'],
    'reviews'    => ['<i class="fa-solid fa-star"></i> Reviews',          'Customer reviews shown on the home page'],
    'staff'      => ['<i class="fa-solid fa-user-shield"></i> Staff',           'Manage staff logins and section access'],
];
[$pageTitle, $pageSub] = $pageTitles[$activeTab] ?? ['Admin', ''];
?>

<!-- ══ Sidebar ════════════════════════════════════════════ -->
<?php require __DIR__ . '/_sidebar.php'; ?>

<div class="admin-shell">
    <header class="admin-topbar">
        <button class="sb-toggle" id="sbToggle" aria-label="Open menu" aria-controls="adminSidebar" aria-expanded="false">
            <i class="fa-solid fa-bars"></i>
        </button>
        <div class="tb-title">
            <h1><?= $pageTitle ?></h1>
            <?php if ($pageSub): ?><div class="sub"><?= htmlspecialchars($pageSub) ?></div><?php endif; ?>
        </div>

        <?php // Per-tab primary action, kept beside the title rather than
              // floating in the content area. ?>
        <div class="tb-actions">
            <?php if ($activeTab === 'products'): ?>
            <a href="brochure.php" class="btn-secondary cbi-tb-catalogue" title="Print-ready catalogue of the whole range, to save as PDF">
                <i class="fa-solid fa-book-open" aria-hidden="true"></i> <span class="cbi-tb-catalogue-text">Catalogue</span>
            </a>
            <a href="product_form.php" class="btn-primary">
                <i class="fa-solid fa-plus"></i> Add Product
            </a>
            <?php elseif ($activeTab === 'invoices'): ?>
            <form method="POST" action="handlers/invoice_handler.php" class="cbi-flush">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_blank">
                <button class="btn-primary"><i class="fa-solid fa-plus"></i> New Invoice</button>
            </form>
            <?php endif; ?>
        </div>
    </header>

<main class="admin-content">
    <div class="container">

        <!-- Alerts -->
        <?php if ($successMsg): ?>
        <div class="alert alert-success cbi-gap-24">
            <i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars($successMsg) ?>
        </div>
        <?php endif; ?>
        <?php if ($errorMsg): ?>
        <div class="alert alert-danger cbi-gap-24">
            <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars($errorMsg) ?>
        </div>
        <?php endif; ?>

        <!-- Page header removed entirely: the title and subtitle come from
             $pageTitles in the topbar, and the per-tab action button now sits
             in the topbar too. Leaving an empty header row here put a tall
             blank band above the stat cards with a stranded button in it. -->

        <!-- Stats Cards.
             The invoices tab gets invoice figures instead of order figures:
             "Total Orders" and "Products" tell you nothing while you are
             chasing money, and what matters there is how much has been
             billed and how much is still owed. -->
        <?php if ($activeTab === 'invoices'): ?>
        <?php
            $invStats = ['count' => 0, 'billed' => 0.0, 'received' => 0.0, 'owed' => 0.0,
                         'paid' => 0, 'part' => 0, 'unpaid' => 0, 'draft' => 0, 'void' => 0];
            foreach ($invoices as $iv) {
                if ($iv['status'] === 'void') { $invStats['void']++; continue; }
                $invStats['count']++;
                $invStats['billed']   += (float)$iv['total'];
                $invStats['received'] += (float)$iv['amount_paid'];
                $invStats['owed']     += (float)$iv['balance_due'];
                if ($iv['status'] === 'paid')           { $invStats['paid']++; }
                elseif ($iv['status'] === 'part_paid')  { $invStats['part']++; }
                elseif ($iv['status'] === 'draft')      { $invStats['draft']++; }
                else                                    { $invStats['unpaid']++; }
            }
        ?>
        <div class="stats-grid cbi-gap-32">
            <?php /* Invoices and Not paid share one card, so four cards sit 2 × 2 on a phone. */ ?>
            <div class="stat-card glass-panel">
                <div class="stat-card-icon"><i class="fa-solid fa-file-invoice"></i></div>
                <div class="stat-label">Invoices</div>
                <div class="stat-value"><?= $invStats['count'] ?></div>
                <div class="cbi-stat-subnote"><strong class="cbi-stat-notpaid"><?= $invStats['unpaid'] ?> not paid</strong> · <?= $invStats['draft'] ?> still draft<?= $invStats['void'] > 0 ? ' · ' . $invStats['void'] . ' void (not counted)' : '' ?></div>
            </div>
            <div class="stat-card glass-panel">
                <div class="stat-card-icon"><i class="fa-solid fa-sterling-sign"></i></div>
                <div class="stat-label">Total Billed</div>
                <div class="stat-value cbi-stat-value-sm">£<?= number_format($invStats['billed'], 2) ?></div>
            </div>
            <div class="stat-card glass-panel">
                <div class="stat-card-icon"><i class="fa-solid fa-circle-check"></i></div>
                <div class="stat-label">Received</div>
                <div class="stat-value cbi-stat-value-sm cbi-stat-good">£<?= number_format($invStats['received'], 2) ?></div>
                <div class="cbi-stat-subnote"><?= $invStats['paid'] ?> fully paid</div>
            </div>
            <div class="stat-card glass-panel">
                <div class="stat-card-icon"><i class="fa-solid fa-hourglass-half"></i></div>
                <div class="stat-label">Outstanding</div>
                <div class="stat-value cbi-stat-value-sm<?= $invStats['owed'] > 0.001 ? ' cbi-stat-bad' : '' ?>">£<?= number_format($invStats['owed'], 2) ?></div>
                <div class="cbi-stat-subnote"><?= $invStats['part'] ?> part paid</div>
            </div>
        </div>
        <?php elseif (adminIsOwner()): ?>
        <!-- This is a cross-section overview (orders, trade, revenue, products
             all in one row), not data belonging to whichever tab happens to
             be active — a staff member granted only e.g. Gallery must not see
             Total Revenue just because it's rendered on every non-Invoices
             tab. Owner-only rather than trying to attribute it to one grant. -->
        <div class="stats-grid cbi-gap-32">
            <div class="stat-card glass-panel">
                <div class="stat-card-icon"><i class="fa-solid fa-clipboard-list"></i></div>
                <div class="stat-label">Total Orders</div>
                <div class="stat-value"><?= $totalOrders ?></div>
            </div>
            <div class="stat-card glass-panel">
                <div class="stat-card-icon"><i class="fa-solid fa-hourglass-half"></i></div>
                <div class="stat-label">Pending</div>
                <div class="stat-value"><?= $pendingOrders ?></div>
            </div>
            <div class="stat-card glass-panel">
                <div class="stat-card-icon"><i class="fa-solid fa-store"></i></div>
                <div class="stat-label">Pending Trade</div>
                <div class="stat-value"><?= $pendingTradeCount ?></div>
            </div>
            <div class="stat-card glass-panel">
                <div class="stat-card-icon"><i class="fa-solid fa-sterling-sign"></i></div>
                <div class="stat-label">Total Revenue</div>
                <div class="stat-value cbi-stat-value-sm">£<?= number_format($totalRevenue, 2) ?></div>
            </div>
            <div class="stat-card glass-panel">
                <div class="stat-card-icon"><i class="fa-solid fa-ice-cream"></i></div>
                <div class="stat-label">Products</div>
                <div class="stat-value"><?= $totalProducts ?></div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Navigation now lives in the sidebar (see $adminNav above). -->

        <?php if ($noAccessAtAll): ?>
        <div class="glass-panel cbi-gap-24">
            <p class="cbi-flush">You have not been granted access to any section yet. Contact the shop owner.</p>
        </div>
        <?php else: ?>

        <!-- ═══════════════════ INVOICES TAB ═══════════════════ -->
        <?php if ($activeTab === 'invoices'): ?>
        <?php if ($invoiceFlash): ?>
        <div class="cbi-inv-flash flash-<?= htmlspecialchars($invoiceFlash['type'] === 'error' ? 'error' : ($invoiceFlash['type'] === 'warn' ? 'warn' : 'ok')) ?>">
            <?= htmlspecialchars($invoiceFlash['msg']) ?>
        </div>
        <?php endif; ?>

        <div class="glass-panel cbi-inv-panel">
            <div class="cbi-inv-header">
                <div class="cbi-inv-heading">
                    <h2 class="cbi-inv-title">
                        <i class="fa-solid fa-file-invoice cbi-icon-primary"></i> Invoices
                    </h2>
                    <?php /* Live figures under the heading. PHP prints the whole-list
                             figures so the line is right before any script runs;
                             cbInvoiceTotals() then rewrites it to follow the search,
                             so typing a customer's name shows their total and what
                             they still owe right here, not only in the table footer. */ ?>
                    <div class="cbi-inv-live" id="invLiveFigures" aria-live="polite">
                        <span class="cbi-inv-live-item" id="invLiveCount"><?= (int)$invStats['count'] ?> invoice<?= $invStats['count'] === 1 ? '' : 's' ?></span>
                        <span class="cbi-inv-live-item">Total <strong id="invLiveTotal">£<?= number_format($invStats['billed'], 2) ?></strong></span>
                        <span class="cbi-inv-live-item">Outstanding <strong id="invLiveOwed" class="<?= $invStats['owed'] > 0.001 ? 'is-due' : 'is-clear' ?>">£<?= number_format($invStats['owed'], 2) ?></strong></span>
                    </div>
                </div>
                <div class="cbi-btn-row">
                    <?php // "New invoice" lives in the topbar — not repeated here. ?>
                    <button type="button" class="btn-secondary cbi-inv-settings-btn" onclick="cbTogglePanel('salesRepPanel')">
                        <i class="fa-solid fa-user-tie"></i> Sales Reps
                    </button>
                    <button type="button" class="btn-secondary cbi-inv-settings-btn" onclick="cbTogglePanel('invSettings')">
                        <i class="fa-solid fa-gear"></i> Settings
                    </button>
                </div>
            </div>

            <!-- Raise from an order -->
            <?php if (!empty($uninvoicedOrders)): ?>
            <?php /* Closed by default: one click on the bar opens or closes it. */ ?>
            <details class="cbi-inv-raise">
            <summary class="cbi-inv-raise-toggle">
                <i class="fa-solid fa-receipt cbi-icon-primary" aria-hidden="true"></i>
                <span class="cbi-inv-raise-label">Raise invoice from order</span>
                <span class="cbi-inv-raise-badge"><?= count($uninvoicedOrders) ?> waiting</span>
                <i class="fa-solid fa-chevron-down cbi-inv-raise-chevron" aria-hidden="true"></i>
            </summary>
            <form method="POST" action="handlers/invoice_handler.php"
                  class="cbi-inv-raise-form">
        <?= csrfField() ?>
                <input type="hidden" name="action" value="create_from_order">

                <?php /* One searchable dropdown: click it to see every waiting
                         order, or type to filter by code, customer or amount.
                         Starts empty so an invoice is never raised against an
                         order nobody actually picked. */ ?>
                <div class="cbi-order-combo">
                    <input type="text" id="orderPickerSearch" class="form-control cbi-inv-order-search"
                           placeholder="Choose an order (click or type to search)…" autocomplete="off"
                           role="combobox" aria-expanded="false" aria-controls="orderPickerList" aria-autocomplete="list">
                    <i class="fa-solid fa-chevron-down cbi-order-combo-caret" aria-hidden="true"></i>
                    <input type="hidden" name="order_id" id="orderPickerValue" value="">
                    <ul id="orderPickerList" class="cbi-order-combo-list" role="listbox" hidden>
                        <?php foreach ($uninvoicedOrders as $uo):
                            // trade_user_id is the only reliable marker: a retail
                            // customer can be called anything, including a shop name.
                            $uoIsTrade = (int)($uo['trade_user_id'] ?? 0) > 0;
                            $uoLabel = ($uoIsTrade ? '[TRADE] ' : '[Retail] ') . $uo['order_code'] . ' — '
                                     . ($uo['trade_business_name'] ?: $uo['customer_name'])
                                     . ' (£' . number_format((float)$uo['total_price'], 2) . ', ' . date('d M Y', strtotime($uo['created_at'])) . ')';
                        ?>
                        <li role="option" class="cbi-order-combo-opt" data-value="<?= (int)$uo['id'] ?>" data-kind="<?= $uoIsTrade ? 'trade' : 'retail' ?>"><?= htmlspecialchars($uoLabel) ?></li>
                        <?php endforeach; ?>
                        <li class="cbi-order-combo-empty" hidden>No orders match</li>
                    </ul>
                </div>
                <select id="orderKindFilter" class="form-control cbi-inv-kind-filter" onchange="orderPickerKindChanged()">
                    <option value="all">All orders</option>
                    <option value="trade">Trade only</option>
                    <option value="retail">Retail only</option>
                </select>
                <button class="btn-secondary cbi-inv-create-btn">Create</button>
                <span id="orderPickerCount" class="cbi-inv-picker-count"></span>
                <?php
                    $uoTrade  = count(array_filter($uninvoicedOrders, fn($u) => (int)($u['trade_user_id'] ?? 0) > 0));
                    $uoRetail = count($uninvoicedOrders) - $uoTrade;
                ?>
                <span class="cbi-inv-picker-note">
                    <?= count($uninvoicedOrders) ?> waiting to be invoiced
                    (<?= $uoTrade ?> trade, <?= $uoRetail ?> retail)<?= $uninvoicedCapped ? ' — showing the 100 most recent' : '' ?>.
                    An order disappears from this list once it has an invoice.
                </span>
            </form>
            </details>
            <?php endif; ?>

            <!-- Sales reps / agents -->
            <div id="salesRepPanel" class="cbi-inv-settings-panel" hidden>
                <h3 class="cbi-inv-settings-title">Sales reps &amp; agents</h3>
                <p class="cbi-rep-intro">
                    Anyone here can be picked on an invoice as who sold it. Their
                    name appears on the customer's copy; the commission does not.
                </p>

                <form method="POST" action="handlers/invoice_handler.php" class="cbi-rep-add-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="add_rep">
                    <input type="text" name="rep_name"  class="form-control cbi-rep-input" placeholder="Name *" required>
                    <input type="text" name="rep_phone" class="form-control cbi-rep-input" placeholder="Phone">
                    <input type="email" name="rep_email" class="form-control cbi-rep-input" placeholder="Email">
                    <button type="submit" class="btn-primary cbi-rep-add-btn">
                        <i class="fa-solid fa-plus"></i> Add
                    </button>
                </form>

                <?php if (empty($salesReps)): ?>
                <p class="cbi-rep-empty">No reps yet. Add one above.</p>
                <?php else: ?>
                <table class="data-table cbi-rep-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Contact</th>
                            <th class="cbi-col-right">Invoices</th>
                            <th class="cbi-col-right">Sold (ex-VAT)</th>
                            <th class="cbi-col-right">Commission</th>
                            <th class="cbi-col-right">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($salesReps as $rep):
                            $rs = $repTotals[(int)$rep['id']] ?? ['count' => 0, 'sold' => 0.0, 'commission' => 0.0];
                        ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($rep['name']) ?></strong></td>
                            <td class="cbi-rep-contact">
                                <?= htmlspecialchars(trim($rep['phone'] . ' ' . $rep['email'])) ?: '<span class="cbi-muted">—</span>' ?>
                            </td>
                            <td class="cbi-col-right"><?= (int)$rs['count'] ?></td>
                            <td class="cbi-col-right">£<?= number_format($rs['sold'], 2) ?></td>
                            <td class="cbi-col-right"><strong>£<?= number_format($rs['commission'], 2) ?></strong></td>
                            <td class="cbi-col-right">
                                <form method="POST" action="handlers/invoice_handler.php" class="cbi-rep-toggle-form"
                                      data-confirm="<?= $rep['active'] ? 'Deactivate' : 'Reactivate' ?> <?= htmlspecialchars($rep['name'], ENT_QUOTES) ?>? Invoices they already sold keep their name either way."
                                      data-confirm-title="<?= $rep['active'] ? 'Deactivate rep?' : 'Reactivate rep?' ?>"
                                      data-confirm-ok="<?= $rep['active'] ? 'Deactivate' : 'Reactivate' ?>">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle_rep">
                                    <input type="hidden" name="rep_id" value="<?= (int)$rep['id'] ?>">
                                    <button type="submit" class="cbi-rep-toggle <?= $rep['active'] ? 'is-active' : 'is-inactive' ?>">
                                        <?= $rep['active'] ? 'Active' : 'Inactive' ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>

            <!-- Settings -->
            <div id="invSettings" class="cbi-inv-settings-panel" hidden>
                <form method="POST" action="handlers/invoice_handler.php">
        <?= csrfField() ?>
                    <input type="hidden" name="action" value="save_settings">
                    <h3 class="cbi-inv-settings-title">Invoice defaults</h3>
                    <div class="cbi-inv-settings-grid">
                        <div><label class="form-label">Number prefix</label>
                            <input type="text" name="number_prefix" class="form-control" value="<?= htmlspecialchars($invoiceSettings['number_prefix'] ?? 'INV') ?>"></div>
                        <div><label class="form-label">Digits</label>
                            <input type="number" name="number_padding" class="form-control" min="1" max="10" value="<?= (int)($invoiceSettings['number_padding'] ?? 4) ?>"></div>
                        <div><label class="form-label">Next number</label>
                            <input type="number" name="next_number" class="form-control" min="1" value="<?= (int)($invoiceSettings['next_number'] ?? 1) ?>">
                            <small class="cbi-muted-xs">Next invoice will be <?= htmlspecialchars(($invoiceSettings['number_prefix'] ?? 'INV') . str_pad((string)($invoiceSettings['next_number'] ?? 1), (int)($invoiceSettings['number_padding'] ?? 4), '0', STR_PAD_LEFT)) ?></small></div>
                        <div><label class="form-label">Default terms</label>
                            <input type="text" name="default_terms" class="form-control" value="<?= htmlspecialchars($invoiceSettings['default_terms'] ?? 'On Receipt') ?>"></div>
                        <div><label class="form-label">Default VAT (%)</label>
                            <input type="number" step="0.01" min="0" name="default_vat_rate" class="form-control" value="<?= htmlspecialchars(rtrim(rtrim(number_format((float)($invoiceSettings['default_vat_rate'] ?? 0) * 100, 2, '.', ''), '0'), '.')) ?>"></div>
                    </div>
                    <div class="cbi-inv-settings-grid-wide">
                        <div><label class="form-label">Business name</label>
                            <input type="text" name="from_name" class="form-control" value="<?= htmlspecialchars($invoiceSettings['from_name'] ?? '') ?>"></div>
                        <div><label class="form-label">Phone</label>
                            <input type="text" name="from_phone" class="form-control" value="<?= htmlspecialchars($invoiceSettings['from_phone'] ?? '') ?>"></div>
                        <div><label class="form-label">Email</label>
                            <input type="text" name="from_email" class="form-control" value="<?= htmlspecialchars($invoiceSettings['from_email'] ?? '') ?>"></div>
                        <div><label class="form-label">Website</label>
                            <input type="text" name="from_website" class="form-control" value="<?= htmlspecialchars($invoiceSettings['from_website'] ?? '') ?>"></div>
                    </div>
                    <div class="cbi-inv-settings-grid-wide">
                        <div><label class="form-label">Address</label>
                            <textarea name="from_address" class="form-control" rows="3"><?= htmlspecialchars($invoiceSettings['from_address'] ?? '') ?></textarea></div>
                        <div><label class="form-label">Payment instructions</label>
                            <textarea name="payment_instructions" class="form-control" rows="3"><?= htmlspecialchars($invoiceSettings['payment_instructions'] ?? '') ?></textarea></div>
                    </div>
                    <button class="btn-primary cbi-inv-settings-save">Save settings</button>
                    <p class="cbi-inv-settings-note">
                        These fill in new invoices. Existing invoices keep the details they were issued with.
                    </p>
                </form>
            </div>

            <!-- Search -->
            <div class="cbi-inv-search-row">
                <i class="fa-solid fa-magnifying-glass cbi-muted-lg"></i>
                <input type="text" id="invoiceFilter" class="form-control cbi-inv-search-input" placeholder="Search invoice number, customer or amount…"
                       oninput="filterInvoices(this.value)">
                <div class="cbi-inv-pay-filter" role="group" aria-label="Show invoices">
                    <button type="button" class="cbi-inv-pay-btn is-active" data-pay="all" aria-pressed="true" onclick="setInvoicePayFilter(this)">All</button>
                    <button type="button" class="cbi-inv-pay-btn" data-pay="paid" aria-pressed="false" onclick="setInvoicePayFilter(this)">Paid</button>
                    <button type="button" class="cbi-inv-pay-btn" data-pay="unpaid" aria-pressed="false" onclick="setInvoicePayFilter(this)">Unpaid</button>
                </div>
                <div class="cbi-inv-date-filter" role="group" aria-label="Invoice date range">
                    <label class="cbi-inv-date-label" for="invDateFrom">From</label>
                    <input type="date" id="invDateFrom" class="form-control cbi-inv-date-input" onchange="filterInvoices(document.getElementById('invoiceFilter').value)">
                    <label class="cbi-inv-date-label" for="invDateTo">To</label>
                    <input type="date" id="invDateTo" class="form-control cbi-inv-date-input" onchange="filterInvoices(document.getElementById('invoiceFilter').value)">
                    <button type="button" id="invDateClear" class="cbi-inv-date-clear is-hidden" onclick="clearInvoiceDates()" aria-label="Clear dates" title="Clear dates"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                </div>
                <form method="POST" action="invoices_export.php" id="invoiceExportForm" class="cbi-inv-export-form" onsubmit="return prepareInvoiceExport()">
                    <?= csrfField() ?>
                    <input type="hidden" name="ids" id="invoiceExportIds" value="">
                    <button type="submit" class="cbi-inv-export-btn" title="Download the invoices shown below as a spreadsheet">
                        <i class="fa-solid fa-file-excel" aria-hidden="true"></i> Export to Excel
                    </button>
                </form>
                <span id="invoiceFilterCount" class="cbi-muted-sm"></span>
            </div>
            <?php /* Small running figures for whatever the search + Paid/Unpaid buttons
                     leave on screen; filled in by cbInvoiceTotals(). */ ?>
            <div class="cbi-inv-search-totals" aria-live="polite">
                <span id="invSearchCount"></span>
                <span>Total <strong id="invSearchTotal"></strong></span>
                <span>Received <strong id="invSearchPaid"></strong></span>
                <span>Outstanding <strong id="invSearchOwed" class="cbi-inv-search-owed"></strong></span>
            </div>

            <?php if (empty($invoices)): ?>
            <div class="cbi-inv-empty">
                <div class="cbi-inv-empty-icon"><i class="fa-solid fa-file-invoice" aria-hidden="true"></i></div>
                <p class="cbi-inv-empty-text">No invoices yet. Create a blank one, or raise one from an order above.</p>
            </div>
            <?php else: ?>
            <div class="table-wrapper">
                <table class="data-table cbi-table-full" id="invoicesTable">
                    <thead>
                        <tr>
                            <?php /* Every column sorts. data-type tells the comparator whether
                                     to read the cell as text, a number or a date. */ ?>
                            <th class="inv-sort" data-col="0" data-type="text"   onclick="sortInvoices(0,'text',this)">Invoice <i class="fa-solid fa-sort"></i></th>
                            <th class="inv-sort" data-col="1" data-type="date"   onclick="sortInvoices(1,'date',this)">Date <i class="fa-solid fa-sort"></i></th>
                            <th class="inv-sort" data-col="2" data-type="text"   onclick="sortInvoices(2,'text',this)">Bill To <i class="fa-solid fa-sort"></i></th>
                            <th class="inv-sort cbi-col-right" data-col="3" data-type="number" onclick="sortInvoices(3,'number',this)">Total <i class="fa-solid fa-sort"></i></th>
                            <th class="inv-sort cbi-col-right" data-col="4" data-type="number" onclick="sortInvoices(4,'number',this)">Balance <i class="fa-solid fa-sort"></i></th>
                            <th class="inv-sort" data-col="5" data-type="text"   onclick="sortInvoices(5,'text',this)">Sold By <i class="fa-solid fa-sort"></i></th>
                            <th class="inv-sort" data-col="6" data-type="text"   onclick="sortInvoices(6,'text',this)">Status <i class="fa-solid fa-sort"></i></th>
                            <th class="cbi-col-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($invoices as $iv):
                        [$lbl, $bg, $fg, $bd] = invoiceStatusLabel($iv['status']);
                        $bal    = (float)$iv['balance_due'];
                        $isVoid = ($iv['status'] === 'void');
                    ?>
                        <tr class="invoice-row"
                            data-id="<?= (int)$iv['id'] ?>"
                            data-date="<?= htmlspecialchars($iv['issue_date'], ENT_QUOTES) ?>"
                            data-sort1="<?= strtotime($iv['issue_date']) ?>"
                            data-sort3="<?= number_format((float)$iv['total'], 2, '.', '') ?>"
                            <?php /* Void sorts as zero, to match the dash the column shows.
                                     Sorting by Balance is how the owner finds who owes the
                                     most; leaving a cancelled invoice at its raised amount put
                                     it straight to the top of that list. */ ?>
                            data-sort4="<?= number_format($isVoid ? 0.0 : $bal, 2, '.', '') ?>"
                            data-number="<?= htmlspecialchars($iv['invoice_number'], ENT_QUOTES) ?>"
                            data-to="<?= htmlspecialchars($iv['to_name'], ENT_QUOTES) ?>"
                            data-sort5="<?= htmlspecialchars($iv['rep_name'] ?: 'zzz', ENT_QUOTES) ?>"
                            data-total="<?= number_format((float)$iv['total'], 2, '.', '') ?>"
                            <?php /* Read by the running totals in the footer. Deliberately
                                     separate from data-sort4: that one is the sort key and is
                                     forced to zero for a void invoice so the column sorts the
                                     way it reads, while this stays the real figure from the
                                     database. The footer skips void rows itself, so the rule
                                     about what counts as owed lives in one place rather than
                                     being baked into an attribute. */ ?>
                            data-balance="<?= number_format($bal, 2, '.', '') ?>"
                            data-status="<?= htmlspecialchars($iv['status'], ENT_QUOTES) ?>">
                            <td class="cbi-inv-number-cell" data-label="Invoice">
                                <?= htmlspecialchars($iv['invoice_number']) ?>
                                <?php if (!empty($iv['order_code'])): ?>
                                <div class="cbi-inv-from-order">from <?= htmlspecialchars($iv['order_code']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="cbi-inv-date-cell" data-label="Date">
                                <?= date('d M Y', strtotime($iv['issue_date'])) ?>
                            </td>
                            <td class="cbi-inv-to-cell" data-label="Bill to"><?= htmlspecialchars($iv['to_name']) ?: '<span class="cbi-muted">—</span>' ?></td>
                            <td class="cbi-inv-total-cell" data-label="Total">£<?= number_format((float)$iv['total'], 2) ?></td>
                            <?php /* A void invoice has no balance to show. It is a cancelled
                                     sale, so the figure it was raised for is not money anyone
                                     owes — printing it here, in the red this column uses for a
                                     debt, put a £500 alarm next to a total that (correctly)
                                     did not include it. The Total column still shows what the
                                     invoice was raised for, because that did happen. */ ?>
                            <td data-label="Balance" class="cbi-inv-balance-cell <?= $isVoid ? '' : ($bal > 0.001 ? 'is-due' : 'is-clear') ?>">
                                <?php if ($isVoid): ?>
                                    <span class="cbi-muted" title="Cancelled — nothing outstanding">&mdash;</span>
                                <?php else: ?>
                                    £<?= number_format($bal, 2) ?>
                                <?php endif; ?>
                            </td>
                            <td class="cbi-inv-rep-cell" data-label="Sold by">
                                <?= $iv['rep_name'] !== null && $iv['rep_name'] !== ''
                                      ? htmlspecialchars($iv['rep_name'])
                                      : '<span class="cbi-muted">House</span>' ?>
                            </td>
                            <td class="cbi-inv-status-cell" data-label="Status">
                                <span class="cbi-inv-status-badge <?= invoiceStatusClass($iv['status']) ?>">
                                    <?= $lbl ?>
                                </span>
                            </td>
                            <td class="cbi-actions-cell cbi-inv-actions-cell">
                                <a href="invoice_view.php?id=<?= (int)$iv['id'] ?>" target="_blank" class="btn-sm cbi-inv-action-btn" title="Preview / print"><i class="fa-solid fa-print"></i></a>
                                <a href="invoice_edit.php?id=<?= (int)$iv['id'] ?>" class="btn-sm btn-sm-success cbi-inv-action-btn" title="Edit"><i class="fa-solid fa-pen"></i></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php /* Running totals, filled in by cbInvoiceTotals() in JavaScript
                             rather than printed from PHP.

                             PHP could only ever total the whole list, which is the one
                             figure the stat cards above already give. The point of these
                             is to follow the SEARCH — type a customer's name and read
                             what they owe, without exporting the table and adding it up
                             by hand. The search is done in the browser, so the sum has
                             to be too.

                             Sits in <tfoot>, which sortTable() leaves alone: it moves
                             rows within <tbody> only, so sorting cannot scatter these
                             cells or drag them into the sort. */ ?>
                    <tfoot>
                        <tr class="cbi-inv-totals-row">
                            <td colspan="3" class="cbi-inv-totals-label">
                                <span id="invTotalsScope">Totals</span>
                                <span id="invTotalsNote" class="cbi-inv-totals-note"></span>
                            </td>
                            <td class="cbi-inv-totals-value" data-label="Total" id="invTotalSum">—</td>
                            <td class="cbi-inv-totals-value is-due" data-label="Outstanding" id="invBalanceSum">—</td>
                            <td colspan="3" class="cbi-inv-totals-spacer"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- ═══════════════════ ORDERS TAB ═══════════════════ -->
        <?php if ($activeTab === 'orders'): ?>
        <div class="glass-panel cbi-panel">

            <!-- Till printing.
                 Sits above the empty-state check on purpose: on a brand new
                 shop with no orders yet, the station is exactly the page the
                 owner needs to open first so the very next order prints.
                 Plain wording — the person reading this is not technical. -->
            <div class="cbi-ord-filter-bar">
                <i class="fa-solid fa-print cbi-muted-lg" aria-hidden="true"></i>
                <span class="cbi-muted-xs">Receipts print by themselves while the print station page is left open on the shop computer.</span>
                <a href="print/station.php" target="_blank" rel="noopener"
                   class="btn-sm btn-sm-outline cbi-ord-print-btn"
                   title="Open the page that watches for new orders and prints them">
                    <i class="fa-solid fa-cash-register" aria-hidden="true"></i> Open print station
                </a>
                <a href="print/summary.php?date=<?= date('Y-m-d') ?>" target="_blank" rel="noopener"
                   class="btn-sm btn-sm-outline cbi-ord-print-btn"
                   title="Print today's takings summary">
                    <i class="fa-solid fa-receipt" aria-hidden="true"></i> Today's summary
                </a>
            </div>

            <?php /* Traceability belongs beside the orders, not only in the sidebar:
                     the moment you need it you are already looking at an order, and
                     hunting a menu is the last thing anyone wants mid-recall. */ ?>
            <?php if (adminCan('traceability')): ?>
            <div class="cbi-ord-filter-bar">
                <i class="fa-solid fa-diagram-project cbi-muted-lg" aria-hidden="true"></i>
                <span class="cbi-muted-xs">Record which production batch each order was filled from, so a recall can name every customer affected.</span>
                <a href="traceability.php" class="btn-sm btn-sm-outline cbi-ord-print-btn"
                   title="Link production batches to the products on each order">
                    <i class="fa-solid fa-link" aria-hidden="true"></i> Assign batches
                </a>
                <a href="traceability.php?view=recall" class="btn-sm btn-sm-outline cbi-ord-print-btn"
                   title="Given a batch, list every customer who received it">
                    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Recall &amp; trace
                </a>
            </div>
            <?php endif; ?>

            <?php if (empty($orders)): ?>
            <div class="cbi-empty-state">
                <div class="cbi-empty-icon"><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i></div>
                <p class="cbi-empty-text">No orders yet. Share your shop and orders will appear here!</p>
                <a href="../pages/order.php" target="_blank" class="btn-primary cbi-empty-cta">
                    <i class="fa-solid fa-globe"></i> Open Shop
                </a>
            </div>
            <?php else: ?>

            <!-- Customer Name Filter -->
            <div class="cbi-ord-filter-bar">
                <i class="fa-solid fa-magnifying-glass cbi-muted-lg"></i>
                <input type="text" id="orderNameFilter"
                       placeholder="Search by order code, customer name, store or phone…"
                       class="form-control cbi-ord-search-input"
                       oninput="filterOrders(this.value)">
                <button type="button" id="orderFilterClear" onclick="clearOrderFilter()" title="Clear search"
                        class="cbi-ord-filter-clear">
                    <i class="fa-solid fa-circle-xmark"></i>
                </button>
                <span id="orderFilterCount" class="cbi-ord-filter-count"></span>
            </div>

            <div class="table-wrapper">
                <table class="data-table cbi-ord-table" id="ordersTable">
                    <colgroup>
                        <col class="cbi-ord-col-expand">
                        <col class="cbi-ord-col-code">
                        <col class="cbi-ord-col-customer">
                        <col class="cbi-ord-col-items">
                        <col class="cbi-ord-col-total">
                        <col class="cbi-ord-col-status">
                        <col class="cbi-ord-col-status">
                        <col class="cbi-ord-col-date">
                        <col class="cbi-ord-col-actions">
                    </colgroup>
                    <thead>
                        <tr>
                            <th></th>
                            <th>Order Code</th>
                            <th>Customer</th>
                            <th>Items</th>
                            <th>Total</th>
                            <th onclick="toggleSort('status')" class="cbi-ord-sort-th">
                                Status <i id="sort-icon-status" class="fa-solid fa-sort"></i>
                            </th>
                            <th onclick="toggleSort('payment')" class="cbi-ord-sort-th">
                                Payment <i id="sort-icon-payment" class="fa-solid fa-sort"></i>
                            </th>
                            <th onclick="toggleSort('date')" class="cbi-ord-sort-th cbi-ord-sort-th-active">
                                Date <i id="sort-icon-date" class="fa-solid fa-sort-down"></i>
                            </th>
                            <th class="cbi-col-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orders as $order):
                            $items = json_decode($order['items_json'], true) ?? [];
                            $statusClass = 'status-' . strtolower(str_replace(' ', '-', $order['status']));
                            $orderNotes   = $order['notes'] ?? '';
                            $isTradeOrder = !empty($order['trade_business_name']) || strpos($orderNotes, 'TRADE B2B ORDER') !== false;
                            $tradeStore   = $order['trade_business_name'] ?? '';
                            if (empty($tradeStore) && preg_match('/Store:\s*([^\]]+)/i', $orderNotes, $m)) {
                                $tradeStore = trim($m[1]);
                            }
                        ?>
                        <tr id="row-<?= $order['id'] ?>" class="order-row" data-id="<?= $order['id'] ?>" data-date="<?= strtotime($order['created_at']) ?>" data-status="<?= htmlspecialchars($order['status']) ?>" data-payment-status="<?= htmlspecialchars($order['payment_status'] ?? 'Unpaid') ?>" data-payment-method="<?= htmlspecialchars($order['payment_method'] ?? 'later') ?>" data-order-code="<?= htmlspecialchars($order['order_code'], ENT_QUOTES) ?>" data-customer="<?= htmlspecialchars($order['customer_name'], ENT_QUOTES) ?>" data-phone="<?= htmlspecialchars($order['phone'] ?? '', ENT_QUOTES) ?>" data-store="<?= htmlspecialchars($order['trade_business_name'] ?? '', ENT_QUOTES) ?>" data-total="<?= (float)$order['total_price'] ?>" data-refunded="<?= (float)($refundsByOrder[$order['id']] ?? 0) ?>">
                            <td>
                                <button class="expand-btn" onclick="toggleDetail(<?= $order['id'] ?>)" title="View details">
                                    <i class="fa-solid fa-chevron-down" id="icon-<?= $order['id'] ?>"></i>
                                </button>
                            </td>
                            <td>
                                <span class="cbi-ord-code">
                                    <?= htmlspecialchars($order['order_code']) ?>
                                </span>
                                <?php
                                    // Read defensively — these two ride in `o.*` and are
                                    // missing entirely until the migration has run, which
                                    // must not take the whole Orders tab down.
                                    $printedAtRaw = trim((string)($order['printed_at'] ?? ''));
                                    $printCount   = (int)($order['print_count'] ?? 0);
                                    $hasPrinted   = $printedAtRaw !== '' && strncmp($printedAtRaw, '0000-00-00', 10) !== 0;
                                    $printedTs    = $hasPrinted ? strtotime($printedAtRaw) : false;
                                    // A receipt printed twice is worth saying out loud: it
                                    // usually means the first one jammed or was thrown away.
                                    $printedTitle = $printedTs
                                        ? 'Receipt printed ' . date('d M y \a\t H:i', $printedTs)
                                        : 'Receipt printed';
                                    if ($printCount > 1) $printedTitle .= ' — printed ' . $printCount . ' times in total';
                                ?>
                                <?php if ($hasPrinted): ?>
                                <div class="cbi-muted-xs" title="<?= htmlspecialchars($printedTitle) ?>">
                                    <i class="fa-solid fa-check" aria-hidden="true"></i>
                                    Printed<?php if ($printCount > 1): ?> &times;<?= $printCount ?><?php endif; ?>
                                </div>
                                <?php endif; ?>
                            </td>
                            <td class="cbi-ord-customer-cell">
                                <?php if ($isTradeOrder): ?>
                                <div class="cbi-ord-trade-chip">
                                    <i class="fa-solid fa-store cbi-ord-trade-icon"></i>
                                    TRADE: <?= htmlspecialchars($tradeStore ?: 'Wholesale Partner') ?>
                                </div>
                                <div class="cbi-ord-trade-customer"><?= htmlspecialchars($order['customer_name']) ?></div>
                                <?php else: ?>
                                <span><?= htmlspecialchars($order['customer_name']) ?></span>
                                <?php endif; ?>

                                <?php if (isset($repeatPhoneSet[$order['phone']])): ?>
                                <span class="cbi-ord-repeat-chip" title="Repeat customer"><i class="fa-solid fa-repeat" aria-hidden="true"></i><span class="cbi-sr-only">Repeat customer</span></span>
                                <?php endif; ?>
                            </td>
                            <td class="cbi-ord-items-cell">
                                <?php
                                    $totalQty = array_sum(array_column($items, 'quantity'));
                                    $firstItem = $items[0] ?? null;
                                ?>
                                <?php if ($firstItem): ?>
                                <span class="items-pill cbi-badge-sm"><?= cbProductIcon($firstItem['emoji'] ?? null) ?> ×<?= (int)$firstItem['quantity'] ?></span>
                                <?php if (count($items) > 1): ?>
                                <span class="cbi-ord-more-items">+<?= count($items) - 1 ?> more</span>
                                <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td class="cbi-ord-total-cell">
                                £<?= number_format($order['total_price'], 2) ?>
                            </td>
                            <td class="cbi-ord-status-cell">
                                <span class="status-badge <?= $statusClass ?>">
                                    <?= htmlspecialchars($order['status']) ?>
                                </span>
                            </td>
                            <td>
                                <?php
                                    $ps = $order['payment_status'] ?? 'Unpaid';
                                    $pm = $order['payment_method'] ?? 'later';
                                    // The badge's colours come from its state class in
                                    // admin.css, so only the icon, wording and state
                                    // are decided here.
                                    if ($ps === 'Paid') {
                                        $payIcon = '<i class="fa-solid fa-circle-check"></i>';
                                        $payLabel = 'Paid';
                                        $payStateClass = 'is-paid';
                                    } elseif ($ps === 'Cash') {
                                        $payIcon = '<i class="fa-solid fa-money-bill-wave"></i>';
                                        $payLabel = 'Cash';
                                        $payStateClass = 'is-cash';
                                    } elseif ($ps === 'Bank') {
                                        $payIcon = '<i class="fa-solid fa-building-columns"></i>';
                                        $payLabel = 'Bank Transfer';
                                        $payStateClass = 'is-bank';
                                    } else {
                                        $payIcon = '<i class="fa-solid fa-clock"></i>';
                                        $payLabel = 'Unpaid';
                                        $payStateClass = 'is-unpaid';
                                    }
                                ?>
                                <span id="pay-badge-<?= $order['id'] ?>" class="cbi-ord-pay-badge <?= $payStateClass ?>">
                                    <?= $payIcon ?> <?= $payLabel ?>
                                </span>
                                <?php
                                $pi = trim((string)($order['stripe_payment_intent'] ?? ''));
                                // Card-paid with a live Stripe payment behind it, or a cash /
                                // bank-transfer order — the cases where money actually changed
                                // hands and could need to come back. An Unpaid order has
                                // nothing to refund at all.
                                $isCardPayment  = $ps === 'Paid' && in_array($pm, ['online', 'card', 'stripe'], true) && $pi !== '';
                                $isManualPaid   = in_array($ps, ['Cash', 'Bank'], true);
                                $canRefund      = $isCardPayment || $isManualPaid;
                                $refundedSoFar = $refundsByOrder[$order['id']] ?? 0.0;
                                if ($refundedSoFar > 0):
                                ?>
                                <span id="refund-chip-<?= $order['id'] ?>" class="cbi-ord-refund-chip" title="Total refunded on this order so far">
                                    <i class="fa-solid fa-rotate-left"></i> £<?= number_format($refundedSoFar, 2) ?> refunded
                                </span>
                                <?php endif; if ($pi !== ''): ?>
                                <a href="https://dashboard.stripe.com/payments/<?= urlencode($pi) ?>"
                                   target="_blank" rel="noopener noreferrer"
                                   class="cbi-ord-stripe-link"
                                   title="View this payment in Stripe">
                                    <i class="fa-brands fa-stripe-s"></i> View in Stripe
                                </a>
                                <?php endif; ?>
                            </td>
                            <td class="cbi-ord-date-cell">
                                <?= date('d M y', strtotime($order['created_at'])) ?>
                                <div class="cbi-muted-xs"><?= date('H:i', strtotime($order['created_at'])) ?></div>
                            </td>
                            <td class="cbi-col-right">
                                <div class="cbi-ord-actions">
                                    <?php if ($canRefund):
                                        $refundKind = $isCardPayment ? 'card' : ($ps === 'Bank' ? 'bank' : 'cash');
                                        $refundItems = json_decode($order['items_json'] ?? '', true) ?: [];
                                        // Keep the modal's payload small — only what it needs to
                                        // show a line and price, not the full cart row shape.
                                        $refundItemsSlim = array_map(fn($it) => [
                                            'n' => trim(($it['name'] ?? 'Item') . ' ' . ($it['variant_name'] ?? '')),
                                            'p' => (float)($it['price'] ?? 0),
                                            'q' => (int)($it['quantity'] ?? 1),
                                        ], $refundItems);
                                        $refundAmount = max(0, round((float)$order['total_price'] - $refundedSoFar, 2));
                                        // json_encode()'s own string delimiters are always literal
                                        // double quotes, so this whole attribute has to be
                                        // single-quoted (like cbiEditStaff below uses) — a
                                        // double-quoted onclick="..." here silently truncated the
                                        // items array at its first "key": value pair.
                                        $cbiRefundFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP;
                                    ?>
                                    <button class="btn-sm btn-sm-refund cbi-ord-action-btn"
                                            onclick='openRefundModal(<?= (int)$order['id'] ?>, <?= json_encode($order['order_code'], $cbiRefundFlags) ?>, <?= json_encode($refundAmount, $cbiRefundFlags) ?>, "", <?= json_encode($refundKind, $cbiRefundFlags) ?>, <?= json_encode($refundItemsSlim, $cbiRefundFlags) ?>)'
                                            title="<?= $refundKind === 'card' ? 'Refund this order' : 'Record a refund for this order' ?>">
                                        <i class="fa-solid fa-rotate-left"></i>
                                    </button>
                                    <?php endif; ?>
                                    <button class="btn-sm btn-sm-outline cbi-ord-action-btn"
                                            onclick="reprintReceipt(<?= (int)$order['id'] ?>, <?= cbJsAttr($order['order_code']) ?>)"
                                            title="Reprint the till receipt<?= $hasPrinted ? ' (already printed' . ($printCount > 1 ? ' ' . $printCount . ' times' : '') . ')' : '' ?>">
                                        <i class="fa-solid fa-receipt"></i>
                                    </button>
                                    <a href="delivery_note.php?code=<?= urlencode($order['order_code']) ?>" target="_blank" class="btn-sm btn-sm-outline cbi-ord-action-btn" title="Print Delivery Note & Invoice">
                                        <i class="fa-solid fa-print"></i>
                                    </a>
                                    <button class="expand-btn btn-sm btn-sm-outline cbi-ord-action-btn" onclick="toggleDetail(<?= $order['id'] ?>)" title="Details">
                                        <i class="fa-solid fa-eye"></i>
                                    </button>
                                    <button class="btn-sm btn-sm-danger cbi-ord-action-btn" onclick="deleteOrder(<?= $order['id'] ?>, <?= cbJsAttr($order['order_code']) ?>)" title="Delete">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <!-- Expandable detail row -->
                        <tr class="order-detail-row" id="detail-<?= $order['id'] ?>">
                            <td colspan="9">
                                <div class="order-detail-inner">
                                    <!-- Customer Info Strip -->
                                    <div class="cbi-ord-customer-strip">
                                        <div class="cbi-ord-customer-facts">
                                            <?php if ($isTradeOrder): ?>
                                            <div class="cbi-ord-store-chip">
                                                <i class="fa-solid fa-store"></i> STORE: <?= htmlspecialchars($tradeStore ?: 'Trade Partner') ?>
                                            </div>
                                            <?php endif; ?>
                                            <div class="cbi-ord-fact">
                                                <i class="fa-solid fa-user cbi-ord-icon-user"></i>
                                                <strong><?= htmlspecialchars($order['customer_name']) ?></strong>
                                            </div>
                                            <div class="cbi-ord-fact-muted">
                                                <i class="fa-solid fa-phone cbi-ord-icon-phone"></i>
                                                <?= htmlspecialchars($order['phone']) ?>
                                            </div>
                                            <?php if (!empty($order['customer_email'])): ?>
                                            <div class="cbi-ord-fact-muted">
                                                <i class="fa-solid fa-envelope cbi-ord-icon-email"></i>
                                                <a href="mailto:<?= htmlspecialchars($order['customer_email']) ?>" class="cbi-ord-email-link"><?= htmlspecialchars($order['customer_email']) ?></a>
                                            </div>
                                            <?php endif; ?>
                                        </div>
                                        <div>
                                            <a href="delivery_note.php?code=<?= urlencode($order['order_code']) ?>" target="_blank" class="btn-sm btn-sm-primary cbi-ord-print-btn">
                                                <i class="fa-solid fa-print"></i> Print Delivery Note & Invoice
                                            </a>
                                        </div>
                                    </div>
                                    <div class="order-detail-grid">
                                        <div class="order-detail-field">
                                            <label><i class="fa-solid fa-location-dot" aria-hidden="true"></i> Delivery Address</label>
                                            <p><?= nl2br(htmlspecialchars($order['address'])) ?></p>
                                        </div>
                                        <div class="order-detail-field">
                                            <label><i class="fa-solid fa-note-sticky" aria-hidden="true"></i> Special Notes</label>
                                            <p><?= !empty($order['notes']) ? nl2br(htmlspecialchars($order['notes'])) : '<span class="cbi-muted">None</span>' ?></p>
                                        </div>
                                    </div>
                                    <!-- Items table -->
                                    <table class="cbi-ord-items-table">
                                        <thead>
                                            <tr class="cbi-ord-items-head">
                                                <th class="cbi-ord-items-th-left">Item</th>
                                                <th class="cbi-ord-items-th-center">Qty</th>
                                                <th class="cbi-ord-items-th-right">Price</th>
                                                <th class="cbi-ord-items-th-right">Subtotal</th>
                                                <th class="cbi-ord-item-action-col"></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                        <?php foreach ($items as $itemIdx => $it): ?>
                                        <tr>
                                            <td class="cbi-ord-item-name"><?= cbProductIcon($it['emoji'] ?? null) ?> <?= htmlspecialchars($it['name']) ?><?= !empty($it['variant_name']) ? ' <span class="cbi-muted-xs">('.htmlspecialchars($it['variant_name']).')</span>' : '' ?></td>
                                            <td class="cbi-ord-item-qty">× <?= (int)$it['quantity'] ?></td>
                                            <td class="cbi-ord-item-price">£<?= number_format($it['price'], 2) ?></td>
                                            <td class="cbi-ord-item-subtotal">£<?= number_format($it['price'] * $it['quantity'], 2) ?></td>
                                            <td class="cbi-ord-item-action">
                                                <?php if (count($items) > 1): ?>
                                                <button type="button" class="btn-danger cbi-ord-item-remove"
                                                        title="Can't supply this item — remove it from the order"
                                                        onclick="removeOrderItem(<?= (int)$order['id'] ?>, <?= (int)$itemIdx ?>, <?= htmlspecialchars(json_encode(trim(($it['name'] ?? '') . ' ' . ($it['variant_name'] ?? ''))), ENT_QUOTES) ?>)">
                                                    <i class="fa-solid fa-xmark"></i>
                                                </button>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                        <tfoot>
                                            <?php 
                                                $subtotal = 0;
                                                foreach ($items as $it) {
                                                    $subtotal += $it['price'] * $it['quantity'];
                                                }
                                            ?>
                                            <tr class="cbi-ord-total-row">
                                                <td colspan="3" class="cbi-ord-foot-label">Subtotal</td>
                                                <td class="cbi-ord-subtotal-value">£<?= number_format($subtotal, 2) ?></td>
                                            </tr>
                                            <?php if (!empty($order['promo_code']) && $order['discount_amount'] > 0): ?>
                                            <tr>
                                                <td colspan="3" class="cbi-ord-foot-label"><i class="fa-solid fa-ticket" aria-hidden="true"></i> Promo: <strong><?= htmlspecialchars($order['promo_code']) ?></strong></td>
                                                <td class="cbi-ord-discount-value">−£<?= number_format($order['discount_amount'], 2) ?></td>
                                            </tr>
                                            <?php endif; ?>
                                            <?php if ((float)($order['delivery_charge'] ?? 0) > 0): ?>
                                            <tr>
                                                <td colspan="3" class="cbi-ord-foot-label"><i class="fa-solid fa-truck-fast" aria-hidden="true"></i> Delivery Charge</td>
                                                <td class="cbi-ord-delivery-value">+£<?= number_format($order['delivery_charge'], 2) ?></td>
                                            </tr>
                                            <?php endif; ?>
                                            <tr class="cbi-ord-total-row">
                                                <td colspan="3" class="cbi-ord-total-label">Total</td>
                                                <td class="cbi-ord-grand-total">£<?= number_format($order['total_price'], 2) ?></td>
                                            </tr>
                                        </tfoot>
                                    </table>

                                    <!-- Status + Payment update row -->
                                    <div class="cbi-ord-update-bar">

                                        <!-- Order Status -->
                                        <div class="cbi-inline-row">
                                            <label class="cbi-ord-field-label">Order Status</label>
                                            <select class="status-select" id="status-<?= $order['id'] ?>">
                                                <?php foreach (['Pending','Processing','Delivered','Cancelled'] as $s): ?>
                                                <option value="<?= $s ?>" <?= $order['status']===$s ? 'selected' : '' ?>><?= $s ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button class="btn-sm btn-sm-primary" onclick="updateStatus(<?= $order['id'] ?>, <?= cbJsAttr($order['order_code']) ?>)">
                                                <i class="fa-solid fa-check"></i> Save
                                            </button>
                                        </div>

                                        <?php // Who took it out. Blank for anything delivered before this
                                              // was recorded, and said plainly rather than left empty. ?>
                                        <div class="cbi-inline-row" id="rep-cell-<?= $order['id'] ?>">
                                            <?php if (!empty($order['delivered_by'])): ?>
                                            <span class="cbi-rep-name">
                                                <i class="fa-solid fa-truck"></i> <?= htmlspecialchars($order['delivered_by']) ?>
                                                <?php if (!empty($order['delivered_at'])): ?>
                                                <small><?= htmlspecialchars(date('j M, H:i', strtotime($order['delivered_at']))) ?></small>
                                                <?php endif; ?>
                                            </span>
                                            <?php elseif (($order['status'] ?? '') === 'Delivered'): ?>
                                            <span class="cbi-rep-none">Delivered — driver not recorded</span>
                                            <?php endif; ?>
                                        </div>

                                        <div class="cbi-ord-divider"></div>

                                        <!-- Payment Status -->
                                        <div class="cbi-inline-row">
                                            <label class="cbi-ord-field-label">Payment</label>
                                            <select class="status-select" id="pstatus-<?= $order['id'] ?>">
                                                <option value="Unpaid"  <?= ($order['payment_status'] ?? 'Unpaid') === 'Unpaid' ? 'selected' : '' ?>>⏳ Not Paid</option>
                                                <option value="Paid"    <?= ($order['payment_status'] ?? '') === 'Paid'   ? 'selected' : '' ?>>✅ Paid Online</option>
                                                <option value="Cash"    <?= ($order['payment_status'] ?? '') === 'Cash'   ? 'selected' : '' ?>>💵 Cash Received</option>
                                                <option value="Bank"    <?= ($order['payment_status'] ?? '') === 'Bank'   ? 'selected' : '' ?>>🏦 Bank Transfer</option>
                                            </select>
                                            <button class="btn-sm btn-sm-primary" onclick="updatePaymentStatus(<?= $order['id'] ?>)">
                                                <i class="fa-solid fa-check"></i> Save
                                            </button>
                                        </div>
                                        <?php
                                        // No longer a hard lock — a Stripe refund/log can be issued
                                        // right here now. Just a reminder so changing this away from
                                        // Paid isn't mistaken for the actual refund.
                                        $isStripePaid = ($order['payment_status'] ?? '') === 'Paid'
                                            && in_array($order['payment_method'] ?? '', ['online', 'card', 'stripe'], true);
                                        if ($isStripePaid):
                                        ?>
                                        <div class="cbi-ord-paid-note">
                                            <i class="fa-solid fa-circle-info"></i> Paid by card through Stripe — use Refund to actually return the money, changing this dropdown alone does not.
                                        </div>
                                        <?php endif; ?>
                                        <?php if ($canRefund): ?>
                                        <button class="btn-sm btn-sm-refund"
                                                onclick='openRefundModal(<?= (int)$order['id'] ?>, <?= json_encode($order['order_code'], $cbiRefundFlags) ?>, <?= json_encode($refundAmount, $cbiRefundFlags) ?>, "", <?= json_encode($refundKind, $cbiRefundFlags) ?>, <?= json_encode($refundItemsSlim, $cbiRefundFlags) ?>)'>
                                            <i class="fa-solid fa-rotate-left"></i> <?= $refundKind === 'card' ? 'Refund' : 'Record Refund' ?>
                                        </button>
                                        <?php endif; ?>

                                        <?php
                                        // Which trade account this order belongs to, if any.
                                        //
                                        // Only checkout ever set trade_user_id, and only from the
                                        // session, so an order phoned in and typed up here — or
                                        // placed before the account was approved — stayed at 0 and
                                        // never appeared in that partner's Previous Orders, their
                                        // trade report, or the trade side of the revenue split.
                                        // There was no way to correct it. This is that way.
                                        $approvedTrade = array_values(array_filter(
                                            $tradeUsers,
                                            fn($tu) => ($tu['status'] ?? '') === 'approved'
                                        ));
                                        if ($approvedTrade):
                                            $curTradeId = (int)($order['trade_user_id'] ?? 0);
                                        ?>
                                        <div class="cbi-ord-divider"></div>
                                        <div class="cbi-inline-row">
                                            <label class="cbi-ord-field-label" for="trade-<?= $order['id'] ?>">Trade account</label>
                                            <select class="status-select" id="trade-<?= $order['id'] ?>">
                                                <option value="0" <?= $curTradeId === 0 ? 'selected' : '' ?>>Retail — no trade account</option>
                                                <?php foreach ($approvedTrade as $tu): ?>
                                                <option value="<?= (int)$tu['id'] ?>" <?= $curTradeId === (int)$tu['id'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($tu['business_name']) ?>
                                                </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button class="btn-sm btn-sm-primary" onclick="updateTradeAccount(<?= (int)$order['id'] ?>)">
                                                <i class="fa-solid fa-check"></i> Save
                                            </button>
                                        </div>
                                        <?php
                                        // An unlinked order whose email matches an approved trade
                                        // account almost certainly belongs to it — phoned in, or
                                        // placed before they signed in. Said out loud here because
                                        // an unlinked order is invisible in that partner's own
                                        // Previous Orders, missing from their trade report, and
                                        // counted as retail in the revenue split, and nothing
                                        // otherwise draws attention to it.
                                        //
                                        // A suggestion only — it never links anything by itself.
                                        // Ownership stays a deliberate act by the shop, because
                                        // the email on an order is typed at checkout by whoever
                                        // is placing it, not proven to belong to them.
                                        if ($curTradeId === 0):
                                            $orderEmail = strtolower(trim((string)($order['customer_email'] ?? '')));
                                            $guess = null;
                                            if ($orderEmail !== '') {
                                                foreach ($approvedTrade as $tu) {
                                                    if (strtolower(trim((string)($tu['email'] ?? ''))) === $orderEmail) { $guess = $tu; break; }
                                                }
                                            }
                                            if ($guess):
                                        ?>
                                        <div class="cbi-ord-trade-hint">
                                            <i class="fa-solid fa-lightbulb" aria-hidden="true"></i>
                                            This email matches <strong><?= htmlspecialchars($guess['business_name']) ?></strong>.
                                            Linking it puts the order in their account and counts it as trade.
                                        </div>
                                        <?php endif; endif; ?>
                                        <?php endif; ?>

                                        <span id="status-msg-<?= $order['id'] ?>" class="cbi-ord-status-msg"></span>
                                    </div>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- ═══════════════════ TRADE ACCOUNTS TAB ═══════════ -->
        <?php elseif ($activeTab === 'trade'): ?>
        <div class="glass-panel cbi-panel-lg">
            <div class="cbi-trade-header">
                <div>
                    <h2 class="cbi-trade-title">
                        <span><i class="fa-solid fa-store" aria-hidden="true"></i></span> Trade Partner Applications & Wholesale Accounts
                    </h2>
                    <p class="cbi-trade-subtitle">Review, approve, or reject retail store applications for wholesale access.</p>
                </div>
                <a href="../pages/trade_register.php" target="_blank" class="btn-secondary cbi-trade-register-btn">
                    <i class="fa-solid fa-arrow-up-right-from-square"></i> Open Registration Form
                </a>
            </div>

            <?php
            $tradePending  = count(array_filter($tradeUsers, fn($u) => $u['status'] === 'pending'));
            $tradeApproved = count(array_filter($tradeUsers, fn($u) => $u['status'] === 'approved'));
            $tradeRejected = count(array_filter($tradeUsers, fn($u) => $u['status'] === 'rejected'));
            ?>

            <!-- Trade Quick Stats -->
            <div class="cbi-trade-stats-grid">
                <div class="cbi-trade-stat">
                    <div class="cbi-trade-stat-icon"><i class="fa-solid fa-store" aria-hidden="true"></i></div>
                    <div>
                        <div class="cbi-trade-stat-value"><?= count($tradeUsers) ?></div>
                        <div class="cbi-trade-stat-label">Total Applications</div>
                    </div>
                </div>
                <div class="cbi-trade-stat-pending">
                    <div class="cbi-trade-stat-icon"><i class="fa-solid fa-clock" aria-hidden="true"></i></div>
                    <div>
                        <div class="cbi-trade-stat-value-pending"><?= $tradePending ?></div>
                        <div class="cbi-trade-stat-label-pending">Pending Review</div>
                    </div>
                </div>
                <div class="cbi-trade-stat-approved">
                    <div class="cbi-trade-stat-icon"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></div>
                    <div>
                        <div class="cbi-trade-stat-value-approved"><?= $tradeApproved ?></div>
                        <div class="cbi-trade-stat-label-approved">Approved Partners</div>
                    </div>
                </div>
                <div class="cbi-trade-stat-rejected">
                    <div class="cbi-trade-stat-icon"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i></div>
                    <div>
                        <div class="cbi-trade-stat-value-rejected"><?= $tradeRejected ?></div>
                        <div class="cbi-trade-stat-label-rejected">Rejected</div>
                    </div>
                </div>
            </div>

            <?php if (empty($tradeUsers)): ?>
            <div class="cbi-trade-empty">
                <div class="cbi-trade-empty-icon"><i class="fa-solid fa-store" aria-hidden="true"></i></div>
                <h3 class="cbi-trade-empty-title">No trade applications yet</h3>
                <p class="cbi-trade-empty-text">
                    Store owners can apply for wholesale pricing at <br>
                    <a href="../pages/trade_register.php" target="_blank" class="cbi-trade-empty-link">creamybite.com/pages/trade_register.php</a>
                </p>
            </div>
            <?php else: ?>
            
            <!-- Search by store or contact person -->
            <div class="cbi-trade-searchbar">
                <div class="cbi-trade-search-wrap">
                    <i class="fa-solid fa-magnifying-glass cbi-trade-search-icon"></i>
                    <input type="text" id="tradeSearch" class="form-control cbi-trade-search-input"
                           placeholder="Search by store name or contact person…"
                           autocomplete="off" oninput="filterTradeAccounts(this.value)">
                    <button type="button" id="tradeSearchClear" class="cbi-trade-search-clear is-hidden"
                            onclick="clearTradeSearch()" aria-label="Clear search">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
            </div>

            <!-- Applications Table.
                 The scrollbar above mirrors the table's own one at the bottom,
                 so a wide table can be scrolled sideways without first going
                 to the end of the list. Hidden when the table fits. -->
            <div class="cbi-topscroll" data-topscroll-for="tradeTableWrap" aria-hidden="true"><div class="cbi-topscroll-inner"></div></div>
            <div class="table-wrapper" id="tradeTableWrap">
                <table class="data-table cbi-table-full cbi-trade-table" id="tradeTable">
                    <thead>
                        <tr>
                            <?php /* Ten columns did not fit the content area once the sidebar
                                      took 248px — the approve/reject buttons ended up off-screen.
                                      Contact person now sits under the business name, and the
                                      applied date under the status, giving eight columns that fit. */ ?>
                            <th>ID</th>
                            <th class="inv-sort" onclick="sortTrade(1,'text',this)">Store / Business <i class="fa-solid fa-sort"></i></th>
                            <th>Email & Phone</th>
                            <th><i class="fa-solid fa-key" aria-hidden="true"></i> Password</th>
                            <th>Delivery Address</th>
                            <th>VAT &amp; Company No</th>
                            <th class="inv-sort cbi-trade-status-th" onclick="sortTrade(6,'number',this)">Status <i class="fa-solid fa-sort"></i></th>
                            <th class="cbi-col-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tradeUsers as $tu):
                            $st = $tu['status'];
                            // Rank rather than label, so sorting by status puts the
                            // applications that need a decision at the top instead of
                            // ordering them alphabetically.
                            if ($st === 'approved') {
                                $stBadge = '<span class="cbi-trade-badge-approved cbi-trade-badge-icon" title="Approved" aria-label="Approved"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></span>';
                                $stRank  = 1;
                            } elseif ($st === 'rejected') {
                                $stBadge = '<span class="cbi-trade-badge-rejected cbi-trade-badge-icon" title="Rejected" aria-label="Rejected"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i></span>';
                                $stRank  = 2;
                            } else {
                                $stBadge = '<span class="cbi-trade-badge-pending cbi-trade-badge-icon" title="Pending review" aria-label="Pending review"><i class="fa-solid fa-clock" aria-hidden="true"></i></span>';
                                $stRank  = 0;
                            }
                            $rawPass = !empty($tu['raw_password']) ? htmlspecialchars($tu['raw_password']) : null;
                        ?>
                        <tr class="cbi-row-divider trade-row"
                            data-sort1="<?= htmlspecialchars($tu['business_name'], ENT_QUOTES) ?>"
                            data-sort6="<?= $stRank ?>"
                            data-search="<?= htmlspecialchars($tu['business_name'] . ' ' . $tu['contact_name'] . ' ' . $tu['email'], ENT_QUOTES) ?>">
                            <td class="cbi-trade-id">#<?= $tu['id'] ?></td>
                            <td>
                                <strong class="cbi-trade-business-name">
                                    <span><i class="fa-solid fa-shop" aria-hidden="true"></i></span> <?= htmlspecialchars($tu['business_name']) ?>
                                </strong>
                                <div class="cbi-trade-contact-person">
                                    <i class="fa-solid fa-user cbi-trade-contact-icon"></i>
                                    <?= htmlspecialchars($tu['contact_name']) ?>
                                </div>
                            </td>
                            <td class="cbi-trade-cell">
                                <a href="mailto:<?= htmlspecialchars($tu['email']) ?>" class="cbi-trade-email-link">
                                    <i class="fa-solid fa-envelope cbi-trade-link-icon"></i> <?= htmlspecialchars($tu['email']) ?>
                                </a>
                                <a href="tel:<?= htmlspecialchars($tu['phone']) ?>" class="cbi-trade-phone-link">
                                    <i class="fa-solid fa-phone cbi-trade-link-icon"></i> <?= htmlspecialchars($tu['phone']) ?>
                                </a>
                            </td>
                            <td class="cbi-trade-cell">
                                <?php if ($rawPass): ?>
                                <span class="cbi-trade-password">
                                    <i class="fa-solid fa-key cbi-badge-sm"></i> <?= $rawPass ?>
                                </span>
                                <?php else: ?>
                                <span class="cbi-muted-xs">(Hashed Password)</span>
                                <?php endif; ?>
                            </td>
                            <td class="cbi-trade-address-cell">
                                <div><?= htmlspecialchars($tu['address']) ?></div>
                                <span class="cbi-trade-postcode"><?= htmlspecialchars($tu['postcode']) ?></span>
                            </td>
                            <?php /* Shown as two labelled values rather than one number with
                                     no clue which it is. They were collected through a single
                                     box labelled "VAT / Company Reg No.", so on older accounts
                                     whichever one the customer happened to type is sitting in
                                     vat_number — and a company number in there is what makes
                                     the shop add 20% to their orders. Labelling them is how
                                     the owner spots that on an account they are approving. */ ?>
                            <td class="cbi-trade-vat-cell">
                                <?php if (!empty($tu['vat_number'])): ?>
                                    <div class="cbi-trade-idline">
                                        <span class="cbi-trade-idlabel">VAT</span>
                                        <span class="cbi-trade-vat"><?= htmlspecialchars($tu['vat_number']) ?></span>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($tu['company_number'])): ?>
                                    <div class="cbi-trade-idline">
                                        <span class="cbi-trade-idlabel">Co.</span>
                                        <span class="cbi-trade-company"><?= htmlspecialchars($tu['company_number']) ?></span>
                                    </div>
                                <?php endif; ?>
                                <?php if (empty($tu['vat_number']) && empty($tu['company_number'])): ?>
                                    <span class="cbi-muted">None</span>
                                <?php endif; ?>
                            </td>
                            <td class="cbi-nowrap cbi-trade-status-cell">
                                <?= $stBadge ?>
                                <div class="cbi-stat-subnote" title="Applied <?= date('d M Y', strtotime($tu['created_at'])) ?>">
                                    <?= date('j M y', strtotime($tu['created_at'])) ?>
                                </div>
                            </td>
                            <td class="cbi-actions-cell">
                                <div class="cbi-trade-actions">
                                    <a href="trade_report.php?id=<?= (int)$tu['id'] ?>" class="btn-sm btn-sm-info cbi-trade-action-btn" title="Report: sales history, top products and order frequency" aria-label="Report">
                                        <i class="fa-solid fa-chart-line" aria-hidden="true"></i>
                                    </a>
                                    <?php if ($st !== 'approved'): ?>
                                    <form method="post" action="index.php?tab=trade" class="cbi-inline-form" data-confirm="Approve <?= htmlspecialchars($tu['business_name'], ENT_QUOTES) ?> as a trade partner? They will get wholesale pricing immediately." data-confirm-title="Approve trade account?" data-confirm-tone="success" data-confirm-ok="Approve">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="approve_trade">
                                        <input type="hidden" name="id" value="<?= (int)$tu['id'] ?>">
                                        <button type="submit" class="btn-sm btn-sm-success cbi-trade-action-btn" title="Approve" aria-label="Approve">
                                            <i class="fa-solid fa-check" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if ($st === 'approved' && array_key_exists('show_as_stockist', $tu)):
                                        $tuListed = !empty($tu['show_as_stockist']); ?>
                                    <form method="post" action="index.php?tab=trade" class="cbi-inline-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="toggle_stockist">
                                        <input type="hidden" name="id" value="<?= (int)$tu['id'] ?>">
                                        <input type="hidden" name="on" value="<?= $tuListed ? 0 : 1 ?>">
                                        <button type="submit" class="btn-sm cbi-trade-action-btn <?= $tuListed ? 'btn-sm-success' : 'btn-sm-outline' ?>"
                                                title="<?= $tuListed ? 'Listed on Find a Stockist — click to hide' : 'Not on Find a Stockist — click to list' ?>"
                                                aria-label="<?= $tuListed ? 'Hide from Find a Stockist' : 'List on Find a Stockist' ?>" aria-pressed="<?= $tuListed ? 'true' : 'false' ?>">
                                            <i class="fa-solid fa-store" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if ($st !== 'rejected'): ?>
                                    <form method="post" action="index.php?tab=trade" class="cbi-inline-form" data-confirm="Reject the trade application from <?= htmlspecialchars($tu['business_name'], ENT_QUOTES) ?>? They will not get wholesale pricing." data-confirm-title="Reject trade account?" data-confirm-tone="danger" data-confirm-ok="Reject">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="reject_trade">
                                        <input type="hidden" name="id" value="<?= (int)$tu['id'] ?>">
                                        <button type="submit" class="btn-sm btn-sm-danger cbi-trade-action-btn" title="Reject" aria-label="Reject">
                                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <tr id="tradeNoMatch" class="is-hidden">
                            <td colspan="8" class="cbi-trade-nomatch">
                                No trade account matches that search.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- ═══════════════════ PRODUCTS TAB ═════════════════ -->
        <?php elseif ($activeTab === 'products'): ?>
        <?php
            // How many products still have no allergen sign-off. Surfaced here
            // rather than buried inside each product, because "nobody has
            // checked these" is a fact about the whole catalogue and it is the
            // reason the public allergen sheet is refusing to make any
            // free-from claim.
            $cbUnconfirmed = 0;
            try {
                $cbUnconfirmed = (int)$pdo->query(
                    "SELECT COUNT(*) FROM products WHERE allergen_reviewed_at IS NULL"
                )->fetchColumn();
            } catch (PDOException $e) { /* column arrives with the migration */ }
        ?>
        <?php if ($cbUnconfirmed > 0): ?>
        <div class="cbi-allergen-callout">
            <div>
                <strong><i class="fa-solid fa-triangle-exclamation"></i>
                <?= $cbUnconfirmed ?> product<?= $cbUnconfirmed === 1 ? '' : 's' ?> have no allergen information confirmed.</strong>
                <p>
                    Customers see these as <em>not yet confirmed</em> on the allergen sheet.
                    You can tick every product in one screen instead of editing them one by one.
                </p>
            </div>
            <div class="cbi-allergen-actions">
                <a href="allergens_bulk.php" class="btn-primary cbi-allergen-cta">
                    <i class="fa-solid fa-list-check"></i> Set allergens
                </a>
                <?php // Ticking allergens is one of several gaps. The report covers
                      // the rest — missing ingredients, half-filled nutrition panels,
                      // and products signed off whose own description names an
                      // allergen that is not ticked. ?>
                <a href="migrations/allergen_check.php" class="btn-secondary cbi-allergen-cta">
                    <i class="fa-solid fa-clipboard-check"></i> What else is missing
                </a>
            </div>
        </div>
        <?php endif; ?>
        <div class="glass-panel cbi-panel">
            <?php if (empty($products)): ?>
            <div class="cbi-empty-state">
                <div class="cbi-empty-icon"><i class="fa-solid fa-ice-cream" aria-hidden="true"></i></div>
                <p class="cbi-empty-text">No products yet.</p>
                <a href="product_form.php" class="btn-primary cbi-empty-cta">
                    <i class="fa-solid fa-plus"></i> Add First Product
                </a>
            </div>
            <?php else: ?>
            
            <!-- Filter & Sort Bar -->
            <div class="cbi-prod-filter-bar">
                <div class="cbi-inline-row">
                    <label for="prodFilterCategory" class="cbi-filter-label">Category:</label>
                    <select id="prodFilterCategory" class="form-control cbi-select-compact" onchange="filterAndSortProducts()">
                        <option value="all">🔍 All Categories</option>
                        <?php 
                        $prodCats = array_unique(array_column($products, 'category'));
                        sort($prodCats);
                        foreach ($prodCats as $catName): 
                        ?>
                        <option value="<?= htmlspecialchars($catName) ?>"><?= htmlspecialchars($catName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="cbi-inline-row">
                    <label for="prodSort" class="cbi-filter-label">Sort By:</label>
                    <select id="prodSort" class="form-control cbi-select-compact" onchange="filterAndSortProducts()">
                        <option value="default">Default (Newest)</option>
                        <option value="name_asc">Name (A-Z)</option>
                        <option value="name_desc">Name (Z-A)</option>
                        <option value="price_asc">Price (Low to High)</option>
                        <option value="price_desc">Price (High to Low)</option>
                        <option value="category_asc">Category (A-Z)</option>
                    </select>
                </div>
            </div>

            <div class="table-wrapper">
                <table class="data-table" id="productsTable">
                    <thead>
                        <tr>
                            <th>Image</th>
                            <th>Name</th>
                            <th>Category</th>
                            <th>Price</th>
                            <th>Badge</th>
                            <th>Available</th>
                            <th>Stock</th>
                            <th class="cbi-col-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($products as $p): ?>
                        <tr class="product-row" data-id="<?= $p['id'] ?>" data-name="<?= htmlspecialchars($p['name'], ENT_QUOTES) ?>" data-category="<?= htmlspecialchars($p['category'], ENT_QUOTES) ?>" data-price="<?= $p['price'] ?>">
                            <td>
                                <?php if (!empty($p['image'])): ?>
                                <img src="../assets/images/products/<?= htmlspecialchars($p['image']) ?>"
                                     alt="<?= htmlspecialchars($p['name']) ?>"
                                     class="cbi-prod-thumb">
                                <?php else: ?>
                                <span class="cbi-prod-emoji"><?= cbProductIcon($p['emoji'] ?? null) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="cbi-name-strong">
                                    <?= htmlspecialchars($p['name']) ?>
                                    <?php if (!empty($p['trade_only'])): ?>
                                    <span title="Hidden from the public website — trade partners only"
                                          class="cbi-prod-trade-only">
                                        <i class="fa-solid fa-store cbi-prod-trade-only-icon"></i> TRADE ONLY
                                    </span>
                                    <?php endif; ?>
                                </div>
                                <div class="cbi-prod-desc">
                                    <?= htmlspecialchars($p['description']) ?>
                                </div>
                            </td>
                            <td>
                                <span class="cbi-prod-category">
                                    <?= htmlspecialchars($p['category']) ?>
                                </span>
                            </td>
                            <td class="cbi-prod-price">
                                £<?= number_format($p['price'], 2) ?>
                            </td>
                            <td>
                                <?php if (!empty($p['badge'])): ?>
                                    <?php $bc = $p['badge']==='New' ? 'badge-new' : ($p['badge']==='Hot' ? 'badge-hot' : 'badge-best-seller'); ?>
                                    <span class="product-badge <?= $bc ?> cbi-prod-badge">
                                        <?= htmlspecialchars($p['badge']) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="cbi-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($p['available']): ?>
                                <span class="status-badge status-delivered cbi-badge-sm"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Yes</span>
                                <?php else: ?>
                                <span class="status-badge status-cancelled cbi-badge-sm"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> No</span>
                                <?php endif; ?>
                            </td>
                            <td>
                            <?php
                                // Compute real in_stock using same formula as Stock tab
                                $pTs  = (int)($p['total_stock']  ?? $p['stock_qty'] ?? 0);
                                $pDmg = (int)($p['damage_stock'] ?? 0);
                                $pOff = (int)($p['sold_offline'] ?? 0);
                                $pSol = (int)($p['sold_online']  ?? 0);
                                $pIns = max(0, $pTs - $pDmg - $pOff - $pSol);
                            ?>
                            <?php if ($p['track_stock']): ?>
                                <?php if ($pIns > 0): ?>
                                <span class="cbi-prod-stock-in">
                                    <i class="fa-solid fa-circle-check" aria-hidden="true"></i> <?= $pIns ?> left
                                </span>
                                <?php else: ?>
                                <span class="cbi-prod-stock-out"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> Out of Stock</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="cbi-muted-xs">∞ Unlimited</span>
                            <?php endif; ?>
                            </td>
                            <td class="cbi-col-right">
                                <div class="action-group cbi-actions-end">
                                    <a href="product_form.php?id=<?= $p['id'] ?>" class="btn-sm btn-sm-outline">
                                        <i class="fa-solid fa-pen"></i> Edit
                                    </a>
                                    <form method="post" action="index.php?tab=products" class="cbi-inline-form"
                                          data-confirm="Delete &quot;<?= htmlspecialchars($p['name'], ENT_QUOTES) ?>&quot;? This cannot be undone, and any sizes on it go too." data-confirm-title="Delete product?" data-confirm-tone="danger" data-confirm-ok="Delete">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_product">
                                        <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                        <button type="submit" class="btn-sm btn-sm-danger" aria-label="Delete <?= htmlspecialchars($p['name'], ENT_QUOTES) ?>">
                                            <i class="fa-solid fa-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- ═══════════════════ STOCK TAB ════════════════════ -->
        <?php elseif ($activeTab === 'stock'): ?>
        <div class="glass-panel cbi-panel">

            <!-- Stock summary cards -->
            <?php
            $totalInStock = 0; $totalDamage = 0; $totalOffline = 0; $totalOnline = 0; $grandTotal = 0;
            foreach ($stockProducts as $sp) {
                $ts  = (int)($sp['total_stock']  ?? $sp['stock_qty'] ?? 0);
                $dmg = (int)($sp['damage_stock'] ?? 0);
                $off = (int)($sp['sold_offline'] ?? 0);
                $sol = (int)($sp['sold_online']  ?? 0);
                $totalInStock += max(0, $ts - $dmg - $off - $sol);
                $totalDamage  += $dmg; $totalOffline += $off;
                $totalOnline  += $sol; $grandTotal   += $ts;
            }
            ?>
            <div class="cbi-stock-summary-grid">
                <div class="cbi-stock-card-total">
                    <div class="cbi-stock-card-icon cbi-text-violet"><i class="fa-solid fa-box" aria-hidden="true"></i></div>
                    <div class="cbi-stock-card-value-total"><?= $grandTotal ?></div>
                    <div class="cbi-stock-card-label">Grand Total</div>
                </div>
                <div class="cbi-stock-card-instock">
                    <div class="cbi-stock-card-icon cbi-text-green"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></div>
                    <div class="cbi-stock-card-value-instock"><?= $totalInStock ?></div>
                    <div class="cbi-stock-card-label">In Stock</div>
                </div>
                <div class="cbi-stock-card-damage">
                    <div class="cbi-stock-card-icon cbi-text-red"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></div>
                    <div class="cbi-stock-card-value-damage"><?= $totalDamage ?></div>
                    <div class="cbi-stock-card-label">Damage</div>
                </div>
                <div class="cbi-stock-card-offline">
                    <div class="cbi-stock-card-icon cbi-text-amber"><i class="fa-solid fa-cash-register" aria-hidden="true"></i></div>
                    <div class="cbi-stock-card-value-offline"><?= $totalOffline ?></div>
                    <div class="cbi-stock-card-label">Sold Offline</div>
                </div>
                <div class="cbi-stock-card-online">
                    <div class="cbi-stock-card-icon cbi-text-blue"><i class="fa-solid fa-cart-shopping" aria-hidden="true"></i></div>
                    <div class="cbi-stock-card-value-online"><?= $totalOnline ?></div>
                    <div class="cbi-stock-card-label">Sold Online</div>
                </div>
            </div>

            <?php if (empty($stockProducts)): ?>
            <div class="cbi-empty-state">
                <div class="cbi-empty-icon"><i class="fa-solid fa-box" aria-hidden="true"></i></div>
                <p class="cbi-empty-text">No products yet. <a href="product_form.php" class="btn-primary cbi-stock-empty-cta"><i class="fa-solid fa-plus"></i> Add Product</a></p>
            </div>
            <?php else: ?>

            <!-- Setup warning -->
            <?php if (!$stockMigrationDone || !$stockV2Done): ?>
            <div class="cbi-stock-setup-warning">
                <div class="cbi-stock-warning-body">
                    <i class="fa-solid fa-triangle-exclamation cbi-stock-warning-icon"></i>
                    <div><strong class="cbi-stock-warning-title">Database setup required</strong><br>Some stock columns are missing. <a href="setup_stock.php">Run Setup Now →</a></div>
                </div>
            </div>
            <?php endif; ?>

            <?php /* A size that is on sale with nothing counted against it reads as
                     sold out to every customer. That is invisible from the flavour
                     row — whose total looks healthy — so it is worth naming the
                     sizes rather than leaving the owner to open all thirteen. */ ?>
            <?php if (!empty($stockNeedsSplit)): ?>
            <div class="cbi-stock-setup-warning">
                <div class="cbi-stock-warning-body">
                    <i class="fa-solid fa-triangle-exclamation cbi-stock-warning-icon"></i>
                    <div>
                        <strong class="cbi-stock-warning-title">Some sizes have no stock counted against them</strong><br>
                        These are on sale but show as sold out to customers:
                        <?= htmlspecialchars(implode(', ', array_slice($stockNeedsSplit, 0, 8))) ?><?php
                        if (count($stockNeedsSplit) > 8): ?> and <?= count($stockNeedsSplit) - 8 ?> more<?php endif; ?>.
                        Open the flavour below and set the real figure for each size.
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Info note -->
            <div class="cbi-stock-info-note">
                <i class="fa-solid fa-circle-info cbi-stock-info-icon"></i>
                <span><strong>Stock is counted per size.</strong> Open a flavour to see its sizes, then click ‘Edit Stock’ on the size to add new stock, damage, or offline sales. The flavour’s own row is the sizes added together, so it changes on its own. Sold Online counts up the moment an order is placed, and comes back if the order is cancelled.</span>
            </div>

            <div class="table-wrapper">
                <table class="data-table" id="stockTable">
                    <thead>
                        <tr>
                            <?php /* Headers kept short — the "(auto-cumulative)" style hints
                                      used to sit under each one and made the table 114px wider
                                      than its column, clipping the Edit button. The banner
                                      above already explains which columns are read-only, so
                                      the detail lives in a tooltip now. */ ?>
                            <th>Product</th>
                            <th class="cbi-stock-col-center">Tracked</th>
                            <th class="cbi-stock-th-total" title="Grand total — cumulative, updated when you save via Edit Stock"><i class="fa-solid fa-box" aria-hidden="true"></i> Total</th>
                            <th class="cbi-stock-th-instock" title="In stock — calculated as Total − Damage − Sold Offline − Sold Online"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> In Stock</th>
                            <th class="cbi-stock-th-damage" title="Damaged / written off — cumulative"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Damage</th>
                            <th class="cbi-stock-th-offline" title="Sold in person — cumulative"><i class="fa-solid fa-cash-register" aria-hidden="true"></i> Offline</th>
                            <th class="cbi-stock-th-online" title="Sold through the website — counts automatically when an order is placed"><i class="fa-solid fa-cart-shopping" aria-hidden="true"></i> Online</th>
                            <th class="cbi-stock-col-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($stockProducts as $sp):
                            $ts  = (int)($sp['total_stock']  ?? $sp['stock_qty'] ?? 0);
                            $dmg = (int)($sp['damage_stock'] ?? 0);
                            $off = (int)($sp['sold_offline'] ?? 0);
                            $sol = (int)($sp['sold_online']  ?? 0);
                            $ins = max(0, $ts - $dmg - $off - $sol);
                            $sizes    = $sp['variants'] ?? [];
                            $hasSizes = !empty($sizes);
                        ?>
                        <tr id="stock-row-<?= $sp['id'] ?>" class="<?= $hasSizes ? 'cbi-stock-parent-row' : '' ?>">
                            <!-- Product -->
                            <td>
                                <div class="cbi-stock-product-cell">
                                    <?php if ($hasSizes): ?>
                                    <button type="button" class="cbi-stock-expand" id="stock-toggle-<?= $sp['id'] ?>"
                                            onclick="toggleStockSizes(<?= $sp['id'] ?>)"
                                            aria-expanded="false" aria-controls="stock-sizes-<?= $sp['id'] ?>"
                                            title="Show the sizes this flavour is sold in">
                                        <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
                                        <span class="cbi-sr-only">Show sizes for <?= htmlspecialchars($sp['name']) ?></span>
                                    </button>
                                    <?php endif; ?>
                                    <?php if (!empty($sp['image'])): ?>
                                    <img src="../assets/images/products/<?= htmlspecialchars($sp['image']) ?>"
                                         class="cbi-stock-thumb">
                                    <?php else: ?>
                                    <span class="cbi-stock-emoji"><?= cbProductIcon($sp['emoji'] ?? null) ?></span>
                                    <?php endif; ?>
                                    <div>
                                        <div class="cbi-stock-product-name"><?= htmlspecialchars($sp['name']) ?></div>
                                        <div class="cbi-stock-product-cat">
                                            <?= htmlspecialchars($sp['category']) ?><?php
                                            if ($hasSizes): ?> &middot; <?= count($sizes) ?> size<?= count($sizes) === 1 ? '' : 's' ?><?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <!-- Tracked -->
                            <td class="cbi-stock-col-center">
                                <?php if ($sp['track_stock']): ?>
                                <span class="cbi-stock-tracked-yes">Yes</span>
                                <?php else: ?>
                                <span class="cbi-stock-tracked-no">&#8734; Unlimited</span>
                                <?php endif; ?>
                            </td>
                            <!-- Grand Total (read-only) -->
                            <td class="cbi-stock-col-center">
                                <span id="val-total_stock-p<?= $sp['id'] ?>" class="cbi-stock-value-total"><?= $ts ?></span>
                            </td>
                            <!-- In Stock (auto, read-only) -->
                            <td class="cbi-stock-col-center">
                                <?php if ($sp['track_stock']): ?>
                                <span id="val-in_stock-p<?= $sp['id'] ?>" class="cbi-stock-value-instock <?= $ins > 0 ? 'is-in' : 'is-out' ?>"><?= $ins ?></span>
                                <?php else: ?>
                                <span class="cbi-muted-md">—</span>
                                <?php endif; ?>
                            </td>
                            <!-- Damage (read-only) -->
                            <td class="cbi-stock-col-center">
                                <span id="val-damage_stock-p<?= $sp['id'] ?>" class="cbi-stock-value-damage"><?= $dmg ?></span>
                            </td>
                            <!-- Sold Offline (read-only) -->
                            <td class="cbi-stock-col-center">
                                <span id="val-sold_offline-p<?= $sp['id'] ?>" class="cbi-stock-value-offline"><?= $off ?></span>
                            </td>
                            <!-- Sold Online (auto, read-only) -->
                            <td class="cbi-stock-col-center">
                                <span id="val-sold_online-p<?= $sp['id'] ?>" class="cbi-stock-value-online"><?= $sol ?></span>
                            </td>
                            <!-- Actions -->
                            <td class="cbi-stock-col-center">
                                <div class="cbi-stock-actions">
                                    <?php if ($sp['track_stock'] && $hasSizes): ?>
                                    <button class="btn-sm btn-sm-outline cbi-stock-edit-btn" onclick="toggleStockSizes(<?= $sp['id'] ?>)">
                                        <i class="fa-solid fa-layer-group"></i> Edit by size
                                    </button>
                                    <?php elseif ($sp['track_stock']): ?>
                                    <button class="btn-sm btn-primary cbi-stock-edit-btn" onclick="openStockEdit(<?= $sp['id'] ?>, 0, <?= cbJsAttr($sp['name']) ?>)">
                                        <i class="fa-solid fa-pen-to-square"></i> Edit Stock
                                    </button>
                                    <?php endif; ?>
                                    <a href="product_form.php?id=<?= $sp['id'] ?>" class="btn-sm btn-sm-outline cbi-stock-product-btn" title="Edit product">
                                        <i class="fa-solid fa-gear"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>

                        <?php /* One row per size. Hidden until the flavour is opened, so the
                                 table still reads as a list of flavours at a glance and the
                                 detail is one click away rather than 27 rows deep. */ ?>
                        <?php foreach ($sizes as $v):
                            $vts  = (int)$v['total_stock'];
                            $vdmg = (int)$v['damage_stock'];
                            $voff = (int)$v['sold_offline'];
                            $vsol = (int)$v['sold_online'];
                            $vins = max(0, $vts - $vdmg - $voff - $vsol);
                            $vLabel = $sp['name'] . ' — ' . $v['name'];
                        ?>
                        <tr class="cbi-stock-size-row" id="stock-sizes-<?= $sp['id'] ?>-<?= $v['id'] ?>" data-stock-parent="<?= $sp['id'] ?>">
                            <td>
                                <div class="cbi-stock-size-cell">
                                    <i class="fa-solid fa-turn-up cbi-stock-size-arrow" aria-hidden="true"></i>
                                    <div>
                                        <div class="cbi-stock-size-name"><?= htmlspecialchars($v['name']) ?></div>
                                        <div class="cbi-stock-size-meta">
                                            <?php if ((int)$v['available'] !== 1): ?>
                                            <span class="cbi-stock-size-off">Not on sale</span>
                                            <?php elseif ((float)$v['price'] <= 0): ?>
                                            <span class="cbi-stock-size-off">No price set</span>
                                            <?php else: ?>
                                            £<?= number_format((float)$v['price'], 2) ?>
                                            <?php endif; ?>
                                            <?php if ((int)$v['case_qty'] > 0): ?>
                                            &middot; <?= (int)$v['case_qty'] ?> per case
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td class="cbi-stock-col-center"><span class="cbi-muted-md">—</span></td>
                            <td class="cbi-stock-col-center">
                                <span id="val-total_stock-v<?= $v['id'] ?>" class="cbi-stock-value-total"><?= $vts ?></span>
                            </td>
                            <td class="cbi-stock-col-center">
                                <?php if ($sp['track_stock']): ?>
                                <span id="val-in_stock-v<?= $v['id'] ?>" class="cbi-stock-value-instock <?= $vins > 0 ? 'is-in' : 'is-out' ?>"><?= $vins ?></span>
                                <?php else: ?>
                                <span class="cbi-muted-md">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="cbi-stock-col-center">
                                <span id="val-damage_stock-v<?= $v['id'] ?>" class="cbi-stock-value-damage"><?= $vdmg ?></span>
                            </td>
                            <td class="cbi-stock-col-center">
                                <span id="val-sold_offline-v<?= $v['id'] ?>" class="cbi-stock-value-offline"><?= $voff ?></span>
                            </td>
                            <td class="cbi-stock-col-center">
                                <span id="val-sold_online-v<?= $v['id'] ?>" class="cbi-stock-value-online"><?= $vsol ?></span>
                            </td>
                            <td class="cbi-stock-col-center">
                                <?php if ($sp['track_stock']): ?>
                                <button class="btn-sm btn-primary cbi-stock-edit-btn"
                                        onclick="openStockEdit(<?= $sp['id'] ?>, <?= $v['id'] ?>, <?= cbJsAttr($vLabel) ?>)">
                                    <i class="fa-solid fa-pen-to-square"></i> Edit Stock
                                </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Stock Edit Modal (incremental) -->
        <div id="stockEditModal" class="cbi-stock-modal">
            <div class="cbi-stock-modal-box">
                <button onclick="closeStockEdit()" class="cbi-stock-modal-close">&#x2715;</button>
                <h3 id="stockEditTitle" class="cbi-stock-modal-title">Edit Stock</h3>
                <p id="stockEditSubtitle" class="cbi-stock-modal-sub">All values are additive — enter 0 to skip a field.</p>

                <div class="form-group cbi-gap-16">
                    <label class="form-label cbi-text-violet"><i class="fa-solid fa-box" aria-hidden="true"></i> Add New Stock</label>
                    <input type="number" id="stockAddQty" class="form-control cbi-stock-qty-input" min="0" value="0"
                           placeholder="e.g. 50">
                    <small class="cbi-stock-field-hint">Adds to Grand Total &rarr; increases In Stock</small>
                </div>

                <div class="form-group cbi-gap-16">
                    <label class="form-label cbi-text-red"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Add Damage Qty</label>
                    <input type="number" id="stockDamageQty" class="form-control cbi-stock-qty-input" min="0" value="0"
                           placeholder="e.g. 5">
                    <small class="cbi-stock-field-hint">Adds to Damage &rarr; reduces In Stock</small>
                </div>

                <div class="form-group cbi-gap-20">
                    <label class="form-label cbi-text-amber"><i class="fa-solid fa-cash-register" aria-hidden="true"></i> Add Sold Offline Qty</label>
                    <input type="number" id="stockOfflineQty" class="form-control cbi-stock-qty-input" min="0" value="0"
                           placeholder="e.g. 10">
                    <small class="cbi-stock-field-hint">Adds to Sold Offline &rarr; reduces In Stock</small>
                </div>

                <div id="stockEditMsg" class="cbi-stock-modal-msg"></div>
                <div class="cbi-stock-modal-actions">
                    <button class="btn-primary cbi-flex-1" onclick="saveStockEdit()"><i class="fa-solid fa-check"></i> Save</button>
                    <button class="btn-secondary cbi-flex-1" onclick="closeStockEdit()">Cancel</button>
                </div>
            </div>
        </div>

        <!-- ═══════════════════ REVENUE TAB ═══════════════════ -->
        <?php elseif ($activeTab === 'revenue'): ?>
        <?php
            $rFrom = $revData['from'] ?? date('Y-m-01');
            $rTo   = $revData['to']   ?? date('Y-m-d');
        ?>
        <!-- Where the money came from -->
        <?php /* Retail orders, trade orders and invoices raised directly are
                 counted separately. The grand total adds standalone invoices,
                 which no order row accounts for — the old "Total Revenue"
                 missed them entirely. */ ?>
        <div class="cbi-rev-source-grid">
            <div class="stat-card glass-panel cbi-rev-card-total">
                <div class="stat-card-icon"><i class="fa-solid fa-sterling-sign"></i></div>
                <div class="stat-label">Total Revenue</div>
                <div class="stat-value cbi-rev-value-total">£<?= number_format($revData['grand_total'] ?? 0, 2) ?></div>
                <div class="cbi-stat-subnote">orders + direct invoices</div>
            </div>
            <div class="stat-card glass-panel cbi-rev-card-retail">
                <div class="stat-card-icon"><i class="fa-solid fa-bag-shopping" aria-hidden="true"></i></div>
                <div class="stat-label">Retail Customers</div>
                <div class="stat-value cbi-rev-value-retail">£<?= number_format($revData['retail'] ?? 0, 2) ?></div>
                <div class="cbi-stat-subnote"><?= (int)($revData['retail_count'] ?? 0) ?> paid order(s)</div>
            </div>
            <div class="stat-card glass-panel cbi-rev-card-trade">
                <div class="stat-card-icon"><i class="fa-solid fa-store"></i></div>
                <div class="stat-label">Trade Customers</div>
                <div class="stat-value cbi-rev-value-trade">£<?= number_format($revData['trade'] ?? 0, 2) ?></div>
                <div class="cbi-stat-subnote"><?= (int)($revData['trade_count'] ?? 0) ?> paid order(s)</div>
            </div>
            <div class="stat-card glass-panel cbi-rev-card-invoices">
                <div class="stat-card-icon"><i class="fa-solid fa-file-invoice"></i></div>
                <div class="stat-label">Direct Invoices</div>
                <div class="stat-value cbi-rev-value-invoices">£<?= number_format($revData['invoice_direct'] ?? 0, 2) ?></div>
                <div class="cbi-stat-subnote">
                    <?= (int)($revData['invoice_direct_count'] ?? 0) ?> invoice(s) not from an order<?php
                    if (($revData['invoice_outstanding'] ?? 0) > 0): ?><br>
                    <span class="cbi-rev-owed">£<?= number_format($revData['invoice_outstanding'], 2) ?> still owed</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- How it was paid -->
        <div class="cbi-rev-method-grid">
            <div class="stat-card glass-panel cbi-rev-card-orders">
                <div class="stat-card-icon"><i class="fa-solid fa-chart-pie"></i></div>
                <div class="stat-label">Order Revenue</div>
                <div class="stat-value cbi-rev-value-orders">£<?= number_format($revData['total'] ?? 0, 2) ?></div>
                <div class="cbi-stat-subnote">paid orders only</div>
            </div>
            <div class="stat-card glass-panel cbi-rev-card-online">
                <div class="stat-card-icon"><i class="fa-solid fa-credit-card" aria-hidden="true"></i></div>
                <div class="stat-label">Online (Card)</div>
                <div class="stat-value cbi-rev-value-online">£<?= number_format($revData['online'] ?? 0, 2) ?></div>
            </div>
            <div class="stat-card glass-panel cbi-rev-card-cash">
                <div class="stat-card-icon"><i class="fa-solid fa-money-bill"></i></div>
                <div class="stat-label">Cash</div>
                <div class="stat-value cbi-rev-value-cash">£<?= number_format($revData['cash'] ?? 0, 2) ?></div>
            </div>
            <div class="stat-card glass-panel cbi-rev-card-bank">
                <div class="stat-card-icon"><i class="fa-solid fa-building-columns" aria-hidden="true"></i></div>
                <div class="stat-label">Bank Transfer</div>
                <div class="stat-value cbi-rev-value-bank">£<?= number_format($revData['bank'] ?? 0, 2) ?></div>
            </div>
            <div class="stat-card glass-panel cbi-rev-card-unpaid">
                <div class="stat-card-icon"><i class="fa-solid fa-hourglass-half"></i></div>
                <div class="stat-label">Unpaid (<?= $revData['unpaid_count'] ?? 0 ?> orders)</div>
                <div class="stat-value cbi-rev-value-unpaid">£<?= number_format($revData['unpaid_total'] ?? 0, 2) ?></div>
            </div>
            <div class="stat-card glass-panel cbi-rev-card-refunded">
                <div class="stat-card-icon"><i class="fa-solid fa-arrow-rotate-left" aria-hidden="true"></i></div>
                <div class="stat-label">Refunded (this period)</div>
                <div class="stat-value cbi-rev-value-refunded">£<?= number_format($revData['refunded'] ?? 0, 2) ?></div>
                <div class="cbi-stat-subnote">net revenue: £<?= number_format(($revData['total'] ?? 0) - ($revData['refunded'] ?? 0), 2) ?></div>
            </div>
        </div>

        <!-- Date Filters + Download -->
        <div class="glass-panel cbi-rev-filter-panel">
            <div class="cbi-rev-filter-row">
                <span class="cbi-rev-filter-label"><i class="fa-solid fa-calendar"></i> Filter:</span>
                <?php
                $today      = date('Y-m-d');
                $thisMonthStart = date('Y-m-01');
                $lastMonthStart = date('Y-m-01', strtotime('first day of last month'));
                $lastMonthEnd   = date('Y-m-t', strtotime('last day of last month'));
                $weekStart  = date('Y-m-d', strtotime('monday this week'));
                $yearStart  = date('Y-01-01');
                $quickBtns  = [
                    'Today'      => [$today,          $today],
                    'This Week'  => [$weekStart,       $today],
                    'This Month' => [$thisMonthStart,  $today],
                    'Last Month' => [$lastMonthStart,  $lastMonthEnd],
                    'This Year'  => [$yearStart,       $today],
                ];
                foreach ($quickBtns as $label => [$f, $t]):
                    $active = ($rFrom === $f && $rTo === $t);
                ?>
                <a href="?tab=revenue&rev_from=<?= $f ?>&rev_to=<?= $t ?>"
                   class="btn-sm <?= $active ? 'btn-primary' : 'btn-sm-outline' ?>"><?= $label ?></a>
                <?php endforeach; ?>

                <form method="GET" action="index.php" class="cbi-rev-date-form">
                    <input type="hidden" name="tab" value="revenue">
                    <input type="date" name="rev_from" value="<?= $rFrom ?>" class="form-control cbi-rev-date-input">
                    <span class="cbi-muted-md">to</span>
                    <input type="date" name="rev_to"   value="<?= $rTo ?>"   class="form-control cbi-rev-date-input">
                    <button type="submit" class="btn-primary cbi-rev-apply-btn"><i class="fa-solid fa-filter"></i> Apply</button>
                </form>

                <button type="button" class="btn-primary cbi-rev-reports-btn"
                        onclick="cbTogglePanel('reportPanel');">
                    <i class="fa-solid fa-file-arrow-down"></i> Reports
                </button>
            </div>

            <!-- ── Report builder ───────────────────────────── -->
            <div id="reportPanel" class="cbi-rev-report-panel" hidden>
                <form method="GET" action="reports.php" target="_blank" id="reportForm"
                      class="cbi-rev-report-grid">

                    <div>
                        <label class="form-label">Report</label>
                        <select name="type" class="form-control">
                            <option value="summary">Summary — everything at a glance</option>
                            <option value="sales">Sales — order by order</option>
                            <option value="clients">Clients — who spent what</option>
                            <option value="products">Products — what sold</option>
                            <option value="payments">Payments — how it was paid</option>
                            <option value="invoices">Invoices — issued and outstanding</option>
                            <option value="reps">Sales reps — sold, stores and commission</option>
                            <option value="production">Production — batches, yield and problems</option>
                        </select>
                    </div>

                    <div>
                        <label class="form-label">Period</label>
                        <select name="period" id="reportPeriod" class="form-control"
                                onchange="document.getElementById('customRange').style.display = this.value==='custom' ? 'grid' : 'none';">
                            <option value="this_month">This month</option>
                            <option value="last_month">Last month</option>
                            <option value="this_quarter">This quarter</option>
                            <option value="this_year">This year</option>
                            <option value="last_year">Last year</option>
                            <option value="all_time">All time</option>
                            <option value="custom">Custom range…</option>
                        </select>
                    </div>

                    <div id="customRange" class="cbi-rev-custom-range">
                        <div>
                            <label class="form-label">From</label>
                            <input type="date" name="from" value="<?= $rFrom ?>" class="form-control">
                        </div>
                        <div>
                            <label class="form-label">To</label>
                            <input type="date" name="to" value="<?= $rTo ?>" class="form-control">
                        </div>
                    </div>

                    <div class="cbi-rev-report-actions">
                        <button type="submit" name="format" value="html" class="btn-primary cbi-rev-report-btn">
                            <i class="fa-solid fa-file-pdf"></i> View / PDF
                        </button>
                        <button type="submit" name="format" value="csv" class="btn-secondary cbi-rev-report-btn">
                            <i class="fa-solid fa-file-csv"></i> Excel
                        </button>
                    </div>
                </form>
                <p class="cbi-rev-report-note">
                    “View / PDF” opens a print-ready report — use your browser’s <strong>Print → Save as PDF</strong>.
                    “Excel” downloads a CSV that opens directly in Excel, Numbers or Google Sheets.
                </p>
            </div>
        </div>

        <div class="cbi-rev-two-col">
            <!-- Category Revenue Table -->
            <div class="glass-panel cbi-panel-md">
                <h3 class="cbi-rev-cat-heading">
                    <i class="fa-solid fa-tags cbi-icon-primary"></i> Revenue by Category
                    <span class="cbi-rev-cat-range"><?= date('d M', strtotime($rFrom)) ?> – <?= date('d M Y', strtotime($rTo)) ?></span>
                </h3>
                <?php if (empty($revData['cat_revenue'])): ?>
                <p class="cbi-muted-md">No paid orders in this period.</p>
                <?php else: ?>
                <table class="cbi-rev-cat-table">
                    <thead>
                        <tr class="cbi-rev-cat-head">
                            <th class="cbi-rev-th-left">Category</th>
                            <th class="cbi-rev-th-right">Revenue</th>
                            <th class="cbi-rev-th-right">Qty Sold</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                        $totalCatRev = array_sum(array_column($revData['cat_revenue'], 'revenue'));
                        foreach ($revData['cat_revenue'] as $cat => $cdata):
                            $pct = $totalCatRev > 0 ? round($cdata['revenue'] / $totalCatRev * 100) : 0;
                    ?>
                        <tr class="cbi-row-divider">
                            <td class="cbi-rev-cat-cell">
                                <div class="cbi-rev-cat-name"><?= htmlspecialchars($cat) ?></div>
                                <div class="cbi-rev-bar-track">
                                    <div class="cbi-rev-bar-fill" data-pct="<?= (float)$pct ?>"></div>
                                </div>
                            </td>
                            <td class="cbi-rev-cat-revenue">£<?= number_format($cdata['revenue'], 2) ?></td>
                            <td class="cbi-rev-cat-qty"><?= $cdata['qty'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>

            <!-- Product performance -->
            <?php
            /**
             * A product's colour, fixed by its name.
             *
             * The point is that the same product is the same colour in BOTH
             * tables — so you can see at a glance that this month's number one
             * is also the all-time number three. Deriving the hue from a hash of
             * the name means that holds across page loads and however the
             * rankings shuffle, with no colour column to maintain.
             */
            function cbProductHue(string $name): int
            {
                return (int)(hexdec(substr(md5($name), 0, 6)) % 360);
            }

            /** One product table: rank, colour, bar, units, revenue, share. */
            function cbRenderProductTable(array $rows, array $revenue, string $emptyText): void
            {
                if (empty($rows)) {
                    echo '<p class="cbi-muted-md">' . htmlspecialchars($emptyText) . '</p>';
                    return;
                }
                $top   = max($rows);
                $total = array_sum($rows);
                ?>
                <table class="cbi-prod-table">
                    <thead>
                        <tr>
                            <th class="cbi-prod-col-rank">#</th>
                            <th>Product</th>
                            <th class="cbi-prod-col-bar">Share of units</th>
                            <th class="cbi-prod-col-num">Units</th>
                            <th class="cbi-prod-col-num">Revenue</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php $i = 0; foreach ($rows as $name => $qty): $i++; ?>
                        <tr>
                            <td class="cbi-prod-rank"><?= $i ?></td>
                            <td class="cbi-prod-name">
                                <span class="cbi-prod-dot" data-hue="<?= cbProductHue($name) ?>"></span>
                                <?= htmlspecialchars($name) ?>
                            </td>
                            <td class="cbi-prod-col-bar">
                                <div class="cbi-prod-bar-track">
                                    <div class="cbi-prod-bar-fill"
                                         data-hue="<?= cbProductHue($name) ?>"
                                         data-pct="<?= $top > 0 ? round($qty / $top * 100, 1) : 0 ?>"></div>
                                </div>
                                <span class="cbi-prod-share">
                                    <?= $total > 0 ? number_format($qty / $total * 100, 1) : '0.0' ?>%
                                </span>
                            </td>
                            <td class="cbi-prod-col-num"><strong><?= (int)$qty ?></strong></td>
                            <td class="cbi-prod-col-num">£<?= number_format((float)($revenue[$name] ?? 0), 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="3">Top <?= count($rows) ?></td>
                            <td class="cbi-prod-col-num"><strong><?= (int)$total ?></strong></td>
                            <td class="cbi-prod-col-num">
                                £<?= number_format(array_sum(array_intersect_key($revenue, $rows)), 2) ?>
                            </td>
                        </tr>
                    </tfoot>
                </table>
                <?php
            }
            ?>
            <div class="cbi-rev-charts-col">
                <div class="glass-panel cbi-panel-sm">
                    <h3 class="cbi-rev-chart-heading">
                        <i class="fa-solid fa-trophy cbi-text-violet"></i> All-time top products
                        <span class="cbi-rev-chart-sub">by units sold, paid orders only</span>
                    </h3>
                    <?php cbRenderProductTable(
                        $revData['chart_alltime'] ?? [],
                        $revData['revenue_alltime'] ?? [],
                        'No paid orders yet.'
                    ); ?>
                </div>
                <div class="glass-panel cbi-panel-sm">
                    <h3 class="cbi-rev-chart-heading">
                        <i class="fa-solid fa-calendar-days cbi-text-green"></i> This month
                        <span class="cbi-rev-chart-sub">same colours as above, so you can compare</span>
                    </h3>
                    <?php cbRenderProductTable(
                        $revData['chart_thismonth'] ?? [],
                        $revData['revenue_thismonth'] ?? [],
                        'No sales this month yet.'
                    ); ?>
                </div>
            </div>
        </div>

        <!-- ═══════════════════ GALLERY TAB ══════════════════ -->
        <?php elseif ($activeTab === 'banners'): ?>
        <div class="glass-panel cbi-panel-lg">
            <h3 class="cbi-section-heading"><i class="fa-solid fa-plus"></i> Add a banner</h3>
            <p class="cbi-bn-intro">
                These are the slides at the top of the home page. With none set up, the
                usual hero shows instead — so you can switch the slider on and off just
                by adding or removing slides.
                <strong>Landscape images work best, around 1600&nbsp;&times;&nbsp;600.</strong>
            </p>

            <div id="bannerAddResult"></div>

            <form id="bannerAddForm" class="cbi-bn-form">
                <div class="cbi-bn-grid">
                    <div class="form-group cbi-bn-span">
                        <label class="form-label" for="bnImage">Image *</label>
                        <input type="file" id="bnImage" name="banner_image" class="form-control"
                               accept="image/jpeg,image/png,image/webp,image/gif" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="bnHead">Headline</label>
                        <input type="text" id="bnHead" name="headline" class="form-control" maxlength="120"
                               placeholder="Two scoops, half price">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="bnSub">Sub text</label>
                        <input type="text" id="bnSub" name="subtext" class="form-control" maxlength="255"
                               placeholder="Every Friday through August">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="bnPos">Text position</label>
                        <select id="bnPos" name="text_position" class="form-control">
                            <option value="left">Left</option>
                            <option value="right">Right</option>
                        </select>
                        <small class="cbi-bn-hint">Put the text on the empty side of the photo — whichever side the product isn't on.</small>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="bnUrl">Links to</label>
                        <input type="text" id="bnUrl" name="link_url" class="form-control" maxlength="255"
                               placeholder="pages/order.php">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="bnBtn">Button text</label>
                        <input type="text" id="bnBtn" name="link_text" class="form-control" maxlength="60"
                               placeholder="Order now">
                        <small class="cbi-bn-hint">Leave blank to make the whole banner clickable.</small>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="bnFrom">Show from</label>
                        <input type="date" id="bnFrom" name="starts_on" class="form-control">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="bnTo">Show until</label>
                        <input type="date" id="bnTo" name="ends_on" class="form-control">
                        <small class="cbi-bn-hint">
                            Leave both blank to run forever. Dates let a promotion start and
                            stop on its own.
                        </small>
                    </div>
                </div>
                <button type="submit" class="btn-primary"><i class="fa-solid fa-upload"></i> Add banner</button>
            </form>

            <h3 class="cbi-section-heading">
                <i class="fa-solid fa-rectangle-ad"></i> Banners (<?= count($bannerItems) ?>)
            </h3>

            <?php if (!$bannerItems): ?>
            <p class="cbi-bn-empty">
                No banners yet — the home page is showing its usual hero. Add one above and
                it appears at the top of the site straight away.
            </p>
            <?php else: ?>
            <div class="cbi-bn-list" id="bannerList">
                <?php foreach ($bannerItems as $i => $b): ?>
                <?php
                    $today   = date('Y-m-d');
                    $pending = $b['starts_on'] && $b['starts_on'] > $today;
                    $expired = $b['ends_on']   && $b['ends_on']   < $today;
                    $live    = $b['active'] && !$pending && !$expired;
                ?>
                <div class="cbi-bn-item<?= $live ? '' : ' is-off' ?>" id="bn-<?= (int)$b['id'] ?>">
                    <img class="cbi-bn-thumb"
                         src="../assets/images/banners/<?= htmlspecialchars($b['image']) ?>"
                         alt="<?= htmlspecialchars($b['headline'] ?: 'Banner') ?>">

                    <div class="cbi-bn-body">
                        <strong class="cbi-bn-head"><?= htmlspecialchars($b['headline'] ?: '(no headline)') ?></strong>
                        <?php if (trim((string)$b['subtext']) !== ''): ?>
                        <span class="cbi-bn-subtext"><?= htmlspecialchars($b['subtext']) ?></span>
                        <?php endif; ?>
                        <span class="cbi-bn-meta">
                            <?php if ($b['link_url']): ?>
                                <i class="fa-solid fa-link"></i> <?= htmlspecialchars($b['link_url']) ?>
                                <?= $b['link_text'] ? ' · “' . htmlspecialchars($b['link_text']) . '”' : ' · whole banner clickable' ?>
                            <?php else: ?>
                                <i class="fa-solid fa-link-slash"></i> not clickable
                            <?php endif; ?>
                        </span>
                        <?php if ($b['starts_on'] || $b['ends_on']): ?>
                        <span class="cbi-bn-meta">
                            <i class="fa-regular fa-calendar"></i>
                            <?= $b['starts_on'] ? 'from ' . date('j M Y', strtotime($b['starts_on'])) : 'from now' ?>
                            <?= $b['ends_on']   ? ' until ' . date('j M Y', strtotime($b['ends_on'])) : ' onwards' ?>
                        </span>
                        <?php endif; ?>
                    </div>

                    <div class="cbi-bn-state">
                        <?php if ($live): ?>
                            <span class="cbi-bn-badge is-live">Showing now</span>
                        <?php elseif ($pending): ?>
                            <span class="cbi-bn-badge is-wait">Starts <?= date('j M', strtotime($b['starts_on'])) ?></span>
                        <?php elseif ($expired): ?>
                            <span class="cbi-bn-badge is-done">Ended</span>
                        <?php else: ?>
                            <span class="cbi-bn-badge is-off">Switched off</span>
                        <?php endif; ?>
                    </div>

                    <div class="cbi-bn-actions">
                        <?php // The handler has always supported editing; there was no
                              // button for it, so a banner could be created and never
                              // corrected. Opens the row's own form below. ?>
                        <button type="button" class="btn-sm" title="Edit"
                                onclick="bnEdit(<?= (int)$b['id'] ?>)">
                            <i class="fa-solid fa-pen"></i>
                        </button>
                        <button type="button" class="btn-sm" title="Move up"
                                onclick="bnMove(<?= (int)$b['id'] ?>, -1)" <?= $i === 0 ? 'disabled' : '' ?>>
                            <i class="fa-solid fa-arrow-up"></i>
                        </button>
                        <button type="button" class="btn-sm" title="Move down"
                                onclick="bnMove(<?= (int)$b['id'] ?>, 1)" <?= $i === count($bannerItems) - 1 ? 'disabled' : '' ?>>
                            <i class="fa-solid fa-arrow-down"></i>
                        </button>
                        <button type="button" class="btn-sm" onclick="bnToggle(<?= (int)$b['id'] ?>)">
                            <?= $b['active'] ? 'Switch off' : 'Switch on' ?>
                        </button>
                        <button type="button" class="btn-sm btn-sm-danger"
                                onclick="bnDelete(<?= (int)$b['id'] ?>)"
                                data-confirm="Delete this banner? The image is removed too and this cannot be undone."
                                data-confirm-title="Delete banner?" data-confirm-tone="danger" data-confirm-ok="Delete">
                            <i class="fa-solid fa-trash"></i>
                        </button>
                    </div>

                    <!-- Edit form, hidden until the pencil is pressed. Inline
                         rather than a modal so the banner it belongs to stays
                         visible while it is being changed. -->
                    <form class="cbi-bn-edit" id="bn-edit-<?= (int)$b['id'] ?>" hidden
                          onsubmit="return bnSave(event, <?= (int)$b['id'] ?>)">
                        <div class="cbi-bn-grid">
                            <div class="form-group">
                                <label class="form-label">Headline</label>
                                <input type="text" name="headline" class="form-control" maxlength="120"
                                       value="<?= htmlspecialchars($b['headline']) ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Sub text</label>
                                <input type="text" name="subtext" class="form-control" maxlength="255"
                                       value="<?= htmlspecialchars($b['subtext']) ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Text position</label>
                                <select name="text_position" class="form-control">
                                    <option value="left"  <?= ($b['text_position'] ?? 'left') === 'left'  ? 'selected' : '' ?>>Left</option>
                                    <option value="right" <?= ($b['text_position'] ?? 'left') === 'right' ? 'selected' : '' ?>>Right</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Links to</label>
                                <input type="text" name="link_url" class="form-control" maxlength="255"
                                       value="<?= htmlspecialchars($b['link_url']) ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Button text</label>
                                <input type="text" name="link_text" class="form-control" maxlength="60"
                                       value="<?= htmlspecialchars($b['link_text']) ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Show from</label>
                                <input type="date" name="starts_on" class="form-control"
                                       value="<?= htmlspecialchars($b['starts_on'] ?? '') ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Show until</label>
                                <input type="date" name="ends_on" class="form-control"
                                       value="<?= htmlspecialchars($b['ends_on'] ?? '') ?>">
                            </div>
                            <div class="form-group cbi-bn-span">
                                <label class="form-label">Replace the image <span class="cbi-bn-hint-inline">(optional)</span></label>
                                <input type="file" name="banner_image" class="form-control"
                                       accept="image/jpeg,image/png,image/webp,image/gif">
                            </div>
                        </div>
                        <div class="cbi-bn-edit-actions">
                            <button type="submit" class="btn-primary btn-sm"><i class="fa-solid fa-check"></i> Save</button>
                            <button type="button" class="btn-sm" onclick="bnEdit(<?= (int)$b['id'] ?>)">Cancel</button>
                        </div>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <?php elseif ($activeTab === 'gallery'): ?>
        <div class="glass-panel cbi-panel-lg">

            <!-- Upload zone -->
            <h3 class="cbi-section-heading">
                <i class="fa-solid fa-cloud-arrow-up"></i> Upload New Photo
            </h3>

            <div id="galleryUploadResult"></div>

            <form id="galleryUploadForm" class="cbi-gap-32">
                <div class="gallery-upload-zone" id="galleryDropZone">
                    <input type="file" name="gallery_image" id="galleryFileInput"
                           accept="image/jpeg,image/png,image/webp,image/gif"
                           onchange="triggerGalleryUpload(this)">
                    <div class="cbi-gal-drop-icon"><i class="fa-solid fa-images" aria-hidden="true"></i></div>
                    <p class="cbi-gal-drop-text">
                        <strong class="cbi-icon-primary">Click to upload</strong> or drag & drop<br>
                        JPG, PNG, WebP, or GIF — max 8MB
                    </p>
                </div>
                <div class="cbi-gal-caption-row">
                    <input type="text" id="galleryCaption" placeholder="Optional caption…"
                           class="form-control cbi-gal-caption-input">
                </div>
            </form>

            <h3 class="cbi-section-heading">
                <i class="fa-solid fa-images"></i> Gallery Photos (<?= count($galleryItems) ?>)
            </h3>

            <div class="admin-gallery-grid" id="adminGalleryGrid">
                <?php foreach ($galleryItems as $gimg): ?>
                <div class="admin-gallery-item" id="gitem-<?= $gimg['id'] ?>">
                    <img src="../assets/images/gallery/<?= htmlspecialchars($gimg['filename']) ?>"
                         alt="<?= htmlspecialchars($gimg['caption'] ?: 'Gallery') ?>">
                    <div class="admin-gallery-item-meta">
                        <div class="admin-gallery-item-caption"><?= htmlspecialchars($gimg['caption'] ?: '—') ?></div>
                    </div>
                    <button class="admin-gallery-del" onclick="deleteGalleryItem(<?= $gimg['id'] ?>)" title="Delete photo">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
                <?php endforeach; ?>
                <?php if (empty($galleryItems)): ?>
                <div id="galleryEmptyMsg" class="cbi-gal-empty">
                    No photos yet. Upload your first one above!
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ═══════════════════ CATEGORIES TAB ══════════════ -->
        <?php elseif ($activeTab === 'reviews'): ?>
        <div class="glass-panel cbi-panel-lg">

            <h3 class="cbi-section-heading">
                <i class="fa-solid fa-plus"></i> Add a Review
            </h3>
            <p class="cbi-rev-intro">
                For reviews customers give you by phone, by email or in person. Type
                what they actually said — made-up reviews are illegal under the
                Digital Markets, Competition and Consumers Act 2024, and they are the
                first thing a competitor reports.
            </p>

            <form method="post" class="cbi-rev-form">
                <?= csrfField() ?>
                <div class="cbi-rev-form-grid">
                    <div class="form-group">
                        <label class="form-label">Customer name *</label>
                        <input type="text" name="customer_name" class="form-control" required maxlength="120">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Town</label>
                        <input type="text" name="location" class="form-control" maxlength="120" placeholder="e.g. Harrow">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Flavour</label>
                        <input type="text" name="product_name" class="form-control" maxlength="150">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Rating</label>
                        <select name="rating" class="form-control">
                            <?php foreach ([5 => 'Excellent', 4 => 'Good', 3 => 'Okay', 2 => 'Poor', 1 => 'Bad'] as $v => $lbl): ?>
                            <option value="<?= $v ?>"><?= str_repeat('★', $v) ?> <?= $lbl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Where from</label>
                        <select name="source" class="form-control">
                            <option value="in_person">In person</option>
                            <option value="google">Google</option>
                            <option value="facebook">Facebook</option>
                            <option value="instagram">Instagram</option>
                            <option value="website">Website</option>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Review *</label>
                    <textarea name="body" class="form-control" rows="3" required maxlength="2000"></textarea>
                </div>
                <button type="submit" name="add_review" value="1" class="btn-primary">
                    <i class="fa-solid fa-check"></i> Add &amp; publish
                </button>
            </form>

            <h3 class="cbi-section-heading">
                <i class="fa-solid fa-star"></i> All Reviews (<?= count($reviewsList) ?>)
                <?php if ($pendingReviews > 0): ?>
                <span class="cbi-rev-pending-pill"><?= $pendingReviews ?> waiting</span>
                <?php endif; ?>
            </h3>

            <?php if (empty($reviewsList)): ?>
            <p class="cbi-rev-empty">
                No reviews yet. The home page hides the reviews section entirely until
                at least one is published, so nothing looks broken in the meantime.
            </p>
            <?php else: ?>
            <div class="cbi-rev-list">
                <?php foreach ($reviewsList as $rv): ?>
                <div class="cbi-rev-item<?= $rv['approved'] ? '' : ' cbi-rev-item-pending' ?>">
                    <div class="cbi-rev-item-head">
                        <div>
                            <strong><?= htmlspecialchars($rv['customer_name']) ?></strong>
                            <?php if (trim((string)$rv['location']) !== ''): ?>
                            <span class="cbi-rev-loc"><?= htmlspecialchars($rv['location']) ?></span>
                            <?php endif; ?>
                            <span class="cbi-rev-stars" aria-label="<?= (int)$rv['rating'] ?> out of 5 stars"><?= str_repeat('<i class="fa-solid fa-star" aria-hidden="true"></i>', (int)$rv['rating']) ?><?= str_repeat('<i class="fa-regular fa-star" aria-hidden="true"></i>', 5 - (int)$rv['rating']) ?></span>
                        </div>
                        <div class="cbi-rev-tags">
                            <span class="cbi-rev-source"><?= htmlspecialchars(str_replace('_', ' ', $rv['source'])) ?></span>
                            <?php if (!empty($rv['featured'])): ?>
                            <span class="cbi-rev-featured">featured</span>
                            <?php endif; ?>
                            <span class="cbi-rev-status <?= $rv['approved'] ? 'is-live' : 'is-pending' ?>">
                                <?= $rv['approved'] ? 'on the home page' : 'not shown' ?>
                            </span>
                        </div>
                    </div>

                    <p class="cbi-rev-body"><?= nl2br(htmlspecialchars($rv['body'])) ?></p>

                    <div class="cbi-rev-foot">
                        <span class="cbi-rev-date">
                            <?php if (trim((string)$rv['product_name']) !== ''): ?>
                                on <?= htmlspecialchars($rv['product_name']) ?> ·
                            <?php endif; ?>
                            <?= htmlspecialchars(date('j M Y', strtotime($rv['created_at']))) ?>
                        </span>
                        <span class="cbi-rev-actions">
                            <?php if ($rv['approved']): ?>
                            <form method="post" action="index.php?tab=reviews" class="cbi-inline-form">
                                <?= csrfField() ?>
                                <input type="hidden" name="review_action" value="hide">
                                <input type="hidden" name="id" value="<?= (int)$rv['id'] ?>">
                                <button type="submit" class="btn-sm">Hide</button>
                            </form>
                            <form method="post" action="index.php?tab=reviews" class="cbi-inline-form">
                                <?= csrfField() ?>
                                <input type="hidden" name="review_action" value="feature">
                                <input type="hidden" name="id" value="<?= (int)$rv['id'] ?>">
                                <button type="submit" class="btn-sm"><?= !empty($rv['featured']) ? 'Unfeature' : 'Feature' ?></button>
                            </form>
                            <?php else: ?>
                            <form method="post" action="index.php?tab=reviews" class="cbi-inline-form">
                                <?= csrfField() ?>
                                <input type="hidden" name="review_action" value="approve">
                                <input type="hidden" name="id" value="<?= (int)$rv['id'] ?>">
                                <button type="submit" class="btn-sm btn-sm-success">Publish</button>
                            </form>
                            <?php endif; ?>
                            <form method="post" action="index.php?tab=reviews" class="cbi-inline-form"
                                  data-confirm="Delete this review from <?= htmlspecialchars($rv['customer_name'], ENT_QUOTES) ?>? This cannot be undone."
                                  data-confirm-title="Delete review?" data-confirm-tone="danger" data-confirm-ok="Delete">
                                <?= csrfField() ?>
                                <input type="hidden" name="review_action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$rv['id'] ?>">
                                <button type="submit" class="btn-sm btn-sm-danger">Delete</button>
                            </form>
                        </span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <?php elseif ($activeTab === 'categories'): ?>
        <div class="glass-panel cbi-panel-lg">

            <!-- Add category form -->
            <h3 class="cbi-section-heading">
                <i class="fa-solid fa-plus"></i> Add New Category
            </h3>
            <div id="catFormMsg" class="cbi-gap-12"></div>
            <div class="cbi-cat-add-row">
                <input type="text" id="newCatName" placeholder="Category name e.g. Sorbets"
                       class="form-control cbi-cat-name-input">
                <button class="btn-primary cbi-nowrap" onclick="addCategory()">
                    <i class="fa-solid fa-plus"></i> Add Category
                </button>
            </div>

            <h3 class="cbi-section-heading">
                <i class="fa-solid fa-list"></i> Current Categories
            </h3>

            <!-- Category Search & Sort Bar -->
            <div class="cbi-cat-filter-bar">
                <div class="cbi-cat-search-group">
                    <i class="fa-solid fa-magnifying-glass cbi-cat-search-icon"></i>
                    <input type="text" id="catSearch" placeholder="Search categories..." class="form-control cbi-cat-search-input" oninput="filterAndSortCategories()">
                </div>
                
                <div class="cbi-inline-row">
                    <label for="catSort" class="cbi-cat-sort-label">Sort By:</label>
                    <select id="catSort" class="form-control cbi-select-compact" onchange="filterAndSortCategories()">
                        <option value="sort_order">Default (Sort Order)</option>
                        <option value="name_asc">Name (A-Z)</option>
                        <option value="name_desc">Name (Z-A)</option>
                    </select>
                </div>
            </div>

            <div class="glass-panel cbi-cat-list-panel" id="catListContainer">
                <?php foreach ($catList as $cat): ?>
                <div class="cat-list-item" id="catrow-<?= $cat['id'] ?>" data-order="<?= (int)$cat['sort_order'] ?>">
                    <div class="cbi-cat-row-left">
                        <i class="fa-solid fa-grip-vertical cbi-muted-md"></i>
                        <span class="cat-name" id="catname-<?= $cat['id'] ?>"><?= htmlspecialchars($cat['name']) ?></span>
                    </div>
                    <div class="action-group">
                        <button class="btn-sm btn-sm-outline" onclick="startRename(<?= $cat['id'] ?>, <?= cbJsAttr($cat['name']) ?>)">
                            <i class="fa-solid fa-pen"></i> Rename
                        </button>
                        <button class="btn-sm btn-sm-danger" onclick="deleteCategory(<?= $cat['id'] ?>, <?= cbJsAttr($cat['name']) ?>)">
                            <i class="fa-solid fa-trash"></i>
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (empty($catList)): ?>
                <div class="cbi-cat-empty">No categories yet.</div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- ═══════════════════ PROMOS TAB ════════════════════ -->
        <?php if ($activeTab === 'promos'): ?>
        <div class="glass-panel cbi-panel-lg">
            <div class="admin-page-header cbi-gap-24">
                <div>
                    <h2 class="admin-page-title cbi-flush"><i class="fa-solid fa-ticket" aria-hidden="true"></i> Promo Codes</h2>
                    <p class="admin-page-subtitle cbi-subtitle-gap">Create and manage discount codes for your customers</p>
                </div>
            </div>

            <!-- Create new promo code -->
            <div class="cbi-promo-create-box">
                <h3 class="cbi-promo-create-title">
                    <i class="fa-solid fa-plus-circle cbi-icon-secondary"></i> Create New Promo Code
                </h3>
                <div class="cbi-promo-form-grid">
                    <div class="form-group cbi-flush">
                        <label class="form-label">Code *</label>
                        <input type="text" id="promoCode" class="form-control cbi-promo-code-input" placeholder="e.g. SUMMER20" oninput="this.value=this.value.toUpperCase()">
                    </div>
                    <div class="form-group cbi-flush">
                        <label class="form-label">Description (shown to customer)</label>
                        <input type="text" id="promoDesc" class="form-control" placeholder="e.g. Summer sale 20% off">
                    </div>
                    <div class="form-group cbi-flush">
                        <label class="form-label">Discount Type *</label>
                        <select id="promoType" class="form-control">
                            <option value="percentage">Percentage (e.g. 10%)</option>
                            <option value="fixed">Fixed Amount (e.g. £5 off)</option>
                        </select>
                    </div>
                    <div class="form-group cbi-flush">
                        <label class="form-label">Discount Value * <span class="cbi-muted-xs">(% or £)</span></label>
                        <input type="number" id="promoValue" class="form-control" placeholder="e.g. 10" min="0.01" step="0.01">
                    </div>
                    <div class="form-group cbi-flush">
                        <label class="form-label">Minimum Order (£) <span class="cbi-muted-xs">optional</span></label>
                        <input type="number" id="promoMin" class="form-control" placeholder="0.00" min="0" step="0.01">
                    </div>
                    <div class="form-group cbi-flush">
                        <label class="form-label">Max Uses <span class="cbi-muted-xs">optional — leave blank for unlimited</span></label>
                        <input type="number" id="promoMax" class="form-control" placeholder="Unlimited" min="1">
                    </div>
                    <div class="form-group cbi-flush">
                        <label class="form-label">Expires On <span class="cbi-muted-xs">optional</span></label>
                        <input type="date" id="promoExpires" class="form-control">
                    </div>
                    <div class="form-group cbi-promo-check-group">
                        <label class="cbi-promo-check-label">
                            <input type="checkbox" id="promoActive" checked class="cbi-promo-checkbox">
                            Active (available immediately)
                        </label>
                    </div>
                </div>
                <div class="cbi-promo-submit-row">
                    <button class="btn-primary cbi-promo-create-btn" onclick="createPromo()">
                        <i class="fa-solid fa-plus"></i> Create Promo Code
                    </button>
                </div>
            </div>

            <!-- Promo codes list -->
            <?php if (empty($promoCodes)): ?>
            <div class="cbi-promo-empty">
                <div class="cbi-promo-empty-icon"><i class="fa-solid fa-ticket" aria-hidden="true"></i></div>
                <p>No promo codes yet. Create your first one above!</p>
            </div>
            <?php else: ?>
            <div class="table-wrapper">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Type</th>
                            <th>Value</th>
                            <th>Min Order</th>
                            <th>Uses</th>
                            <th>Expires</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($promoCodes as $p): ?>
                        <tr id="promorow-<?= $p['id'] ?>">
                            <td>
                                <code class="cbi-promo-code"><?= htmlspecialchars($p['code']) ?></code>
                                <?php if (!empty($p['description'])): ?>
                                <div class="cbi-promo-desc"><?= htmlspecialchars($p['description']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= $p['discount_type'] === 'percentage' ? '<i class="fa-solid fa-percent"></i> Percentage' : '<i class="fa-solid fa-sterling-sign"></i> Fixed' ?></td>
                            <td class="cbi-promo-value">
                                <?= $p['discount_type'] === 'percentage' ? (int)$p['discount_value'] . '%' : '£' . number_format($p['discount_value'], 2) ?>
                            </td>
                            <td><?= $p['min_order'] > 0 ? '£' . number_format($p['min_order'], 2) : '<span class="cbi-muted">—</span>' ?></td>
                            <td>
                                <?= $p['uses_count'] ?>
                                <?php if (!is_null($p['max_uses'])): ?>
                                / <?= $p['max_uses'] ?>
                                <?php else: ?>
                                <span class="cbi-muted-xs">/ ∞</span>
                                <?php endif; ?>
                            </td>
                            <td><?= !empty($p['expires_at']) ? date('d M Y', strtotime($p['expires_at'])) : '<span class="cbi-muted">Never</span>' ?></td>
                            <td>
                                <span id="promo-badge-<?= $p['id'] ?>" class="cbi-promo-badge <?= $p['active'] ? 'is-active' : 'is-inactive' ?>">
                                    <?= $p['active'] ? 'Active' : 'Disabled' ?>
                                </span>
                            </td>
                            <td>
                                <div class="cbi-btn-row">
                                    <button id="promo-toggle-<?= $p['id'] ?>" class="btn-secondary cbi-promo-btn" onclick="togglePromo(<?= $p['id'] ?>)">
                                        <i class="fa-solid fa-toggle-<?= $p['active'] ? 'on' : 'off' ?>"></i>
                                        <?= $p['active'] ? 'Disable' : 'Enable' ?>
                                    </button>
                                    <button class="btn-danger cbi-promo-btn" onclick="deletePromo(<?= $p['id'] ?>, <?= cbJsAttr($p['code']) ?>)">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- ══════════════ INQUIRIES TAB ══════════════════════ -->
        <?php if ($activeTab === 'inquiries'): ?>
        <div class="glass-panel cbi-panel-lg">
            <div class="admin-page-header cbi-gap-24">
                <div>
                    <h2 class="admin-page-title cbi-flush"><i class="fa-solid fa-envelope-open-text" aria-hidden="true"></i> Customer Inquiries</h2>
                    <p class="admin-page-subtitle cbi-subtitle-gap">Messages submitted via the About / Contact page</p>
                </div>
                <div class="cbi-inq-header-actions">
                    <span class="cbi-inq-total">
                        Total: <strong><?= count($inquiries) ?></strong>
                    </span>
                    <form method="post" action="index.php?tab=inquiries" class="cbi-inline-form"
                          data-confirm="Delete ALL inquiries? This cannot be undone." data-confirm-title="Delete every inquiry?" data-confirm-tone="danger" data-confirm-ok="Delete all">
                        <?= csrfField() ?>
                        <input type="hidden" name="delete_inquiry" value="all">
                        <button type="submit" class="btn-danger cbi-inq-btn">
                            <i class="fa-solid fa-trash"></i> Clear All
                        </button>
                    </form>
                </div>
            </div>

            <?php
            // ── Handle delete inquiry ─────────────────────────
            // POST only, like the other destructive actions on this page. As a
            // GET link this was one prefetch away from wiping every customer
            // enquiry the shop had ever received — "Clear All" needs no id, so
            // simply fetching the URL was the whole action.
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_inquiry'])) {
                // "all" wipes every inquiry, so this needs a token like the rest.
                csrfCheck();
                try {
                    if ($_POST['delete_inquiry'] === 'all') {
                        $pdo->exec("DELETE FROM inquiries");
                        $inquiries = [];
                        echo '<div class="alert alert-success cbi-gap-20"><i class="fa-solid fa-check-circle"></i><div>All inquiries deleted.</div></div>';
                    } else {
                        $delId = (int)$_POST['delete_inquiry'];
                        $pdo->prepare("DELETE FROM inquiries WHERE id = :id")->execute(['id' => $delId]);
                        $inquiries = $pdo->query("SELECT * FROM inquiries ORDER BY created_at DESC")->fetchAll();
                        echo '<div class="alert alert-success cbi-gap-20"><i class="fa-solid fa-check-circle"></i><div>Inquiry deleted.</div></div>';
                    }
                } catch (PDOException $e) {
                    echo '<div class="alert alert-danger cbi-gap-20"><i class="fa-solid fa-triangle-exclamation"></i><div>Could not delete: ' . htmlspecialchars($e->getMessage()) . '</div></div>';
                }
            }
            ?>

            <?php if (empty($inquiries)): ?>
            <div class="cbi-empty-state">
                <div class="cbi-empty-icon"><i class="fa-solid fa-inbox" aria-hidden="true"></i></div>
                <p class="cbi-empty-text">No inquiries yet. They'll appear here once customers submit the contact form.</p>
            </div>
            <?php else: ?>
            <div class="cbi-inq-list">
                <?php foreach ($inquiries as $inq): ?>
                <?php $isNew = !$inq['is_read']; ?>
                <div class="cbi-inq-card<?= $isNew ? ' is-new' : '' ?>">
                    <?php if ($isNew): ?>
                    <span class="cbi-inq-new-tag">NEW</span>
                    <?php endif; ?>
                    <form method="post" action="index.php?tab=inquiries" class="cbi-inline-form"
                          data-confirm="Delete this inquiry?" data-confirm-title="Delete inquiry?" data-confirm-tone="danger" data-confirm-ok="Delete">
                        <?= csrfField() ?>
                        <input type="hidden" name="delete_inquiry" value="<?= (int)$inq['id'] ?>">
                        <button type="submit" class="cbi-inq-delete" title="Delete" aria-label="Delete inquiry">
                            <i class="fa-solid fa-trash-can"></i>
                        </button>
                    </form>

                    <!-- Header row -->
                    <div class="cbi-inq-header-row">
                        <div class="cbi-inq-avatar">
                            <?= strtoupper(mb_substr($inq['name'], 0, 1)) ?>
                        </div>
                        <div>
                            <div class="cbi-name-strong"><?= htmlspecialchars($inq['name']) ?></div>
                            <div class="cbi-muted-sm">
                                <?= date('d M Y, H:i', strtotime($inq['created_at'])) ?>
                            </div>
                        </div>
                    </div>

                    <!-- Contact details -->
                    <div class="cbi-inq-contacts">
                        <span class="cbi-inq-contact">
                            <i class="fa-solid fa-envelope cbi-icon-primary"></i>
                            <a href="mailto:<?= htmlspecialchars($inq['email']) ?>" class="cbi-inq-link">
                                <?= htmlspecialchars($inq['email']) ?>
                            </a>
                        </span>
                        <?php if (!empty($inq['phone'])): ?>
                        <span class="cbi-inq-contact">
                            <i class="fa-solid fa-phone cbi-icon-secondary"></i>
                            <a href="tel:<?= htmlspecialchars($inq['phone']) ?>" class="cbi-inq-link">
                                <?= htmlspecialchars($inq['phone']) ?>
                            </a>
                        </span>
                        <?php endif; ?>
                    </div>

                    <!-- Message -->
                    <div class="cbi-inq-message">
                        <?= nl2br(htmlspecialchars($inq['message'])) ?>
                    </div>

                    <!-- Quick reply link -->
                    <div class="cbi-inq-reply-row">
                        <a href="mailto:<?= htmlspecialchars($inq['email']) ?>?subject=Re: Your Enquiry – Creamy Bite"
                           class="btn-primary cbi-inq-btn">
                            <i class="fa-solid fa-reply"></i> Reply via Email
                        </a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php endif; // !$noAccessAtAll ?>

        <!-- ═══════════════════ STAFF TAB (owner only) ═══════════════════ -->
        <?php if ($activeTab === 'staff' && adminIsOwner()): ?>

        <!-- Owner Account — the one shared .env login. Shown here because the
             staff table only ever lists everyone else; without this the owner
             is invisible on their own Staff tab. -->
        <div class="glass-panel cbi-panel-lg">
            <div class="admin-page-header cbi-gap-24">
                <div>
                    <h2 class="admin-page-title cbi-flush"><i class="fa-solid fa-crown" aria-hidden="true"></i> Owner Account</h2>
                    <p class="admin-page-subtitle cbi-subtitle-gap">The one shared login tied to this server's .env file — full access to every section, always.</p>
                </div>
            </div>

            <?php
            // Same try/catch-for-missing-table pattern as $staffMembers below —
            // a pre-migration server just shows "using .env default".
            $ownerHasOverride = false;
            try {
                $ownerRow = $pdo->query("SELECT password_hash FROM owner_settings WHERE id = 1")->fetch();
                $ownerHasOverride = $ownerRow && !empty($ownerRow['password_hash']);
            } catch (PDOException $e) {
                $ownerHasOverride = false;
            }
            ?>

            <div class="cbi-owner-meta">
                <div><span class="cbi-owner-meta-label">Username</span><strong><?= htmlspecialchars(ADMIN_USERNAME) ?></strong></div>
                <div><span class="cbi-owner-meta-label">Access</span><span class="cbi-perm-chip">Full access — all sections</span></div>
                <div><span class="cbi-owner-meta-label">Password</span>
                    <?= $ownerHasOverride
                        ? '<span class="cbi-rep-toggle is-active">Custom password set</span>'
                        : '<span class="cbi-rep-toggle is-inactive">Using .env default</span>' ?>
                </div>
            </div>

            <div class="cbi-staff-add-form" id="cbiOwnerPwForm">
                <div class="form-group">
                    <label class="form-label" for="cbiOwnerCurrentPw">Current password</label>
                    <input type="password" id="cbiOwnerCurrentPw" class="form-control" autocomplete="current-password">
                </div>
                <div class="form-group">
                    <label class="form-label" for="cbiOwnerNewPw">New password</label>
                    <input type="password" id="cbiOwnerNewPw" class="form-control" minlength="8" autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label class="form-label" for="cbiOwnerConfirmPw">Confirm new password</label>
                    <input type="password" id="cbiOwnerConfirmPw" class="form-control" minlength="8" autocomplete="new-password">
                </div>
                <button type="button" class="btn-primary" onclick="cbiOwnerChangePassword()">
                    <i class="fa-solid fa-key"></i> Change Password
                </button>
            </div>
            <div id="cbiOwnerPwMsg" class="cbi-wd-msg"></div>
        </div>

        <div class="glass-panel cbi-panel-lg">
            <div class="admin-page-header cbi-gap-24">
                <div>
                    <h2 class="admin-page-title cbi-flush"><i class="fa-solid fa-user-lock" aria-hidden="true"></i> Staff Logins</h2>
                    <p class="admin-page-subtitle cbi-subtitle-gap">Create staff accounts and choose which sections each one can see and edit</p>
                </div>
            </div>

            <?php
            $staffMembers = [];
            try {
                $staffMembers = $pdo->query("SELECT * FROM staff ORDER BY created_at DESC")->fetchAll();
                $staffPermsByStaff = [];
                if ($staffMembers) {
                    $spStmt = $pdo->query("SELECT staff_id, section_key FROM staff_permissions");
                    foreach ($spStmt->fetchAll() as $sp) {
                        $staffPermsByStaff[$sp['staff_id']][] = $sp['section_key'];
                    }
                }
            } catch (PDOException $e) {
                echo '<div class="alert alert-danger cbi-gap-20"><i class="fa-solid fa-triangle-exclamation"></i><div>Could not load staff — run the migration at admin/migrations/update_db.php first.</div></div>';
            }
            // Section keys a staff member can be granted. 'staff' is
            // deliberately excluded — staff management stays owner-only,
            // enforced in admin/_permissions.php regardless of this list.
            $cbiGrantableSections = [
                'orders' => 'Orders', 'invoices' => 'Invoices', 'revenue' => 'Revenue',
                'products' => 'Products', 'stock' => 'Stock', 'categories' => 'Categories',
                'promos' => 'Promos', 'trade' => 'Trade Accounts', 'inquiries' => 'Inquiries',
                'gallery' => 'Gallery', 'banners' => 'Home Banner', 'reviews' => 'Reviews',
                'accounting' => 'VAT & Accounting', 'store' => 'Delivery & Offers',
                // These three were missing, so the handler would accept them but
                // there was no box to tick — Production and Documents could not be
                // granted to a staff member at all.
                'production' => 'Production', 'documents' => 'Documents & SOPs',
                'traceability' => 'Traceability & Recall',
                'traffic' => 'Traffic & Visitors',
            ];
            ?>

            <div class="cbi-staff-add-form" id="cbiStaffAddForm">
                <div class="form-group">
                    <label class="form-label" for="cbiNewUsername">Username</label>
                    <input type="text" id="cbiNewUsername" class="form-control" maxlength="60">
                </div>
                <div class="form-group">
                    <label class="form-label" for="cbiNewName">Name</label>
                    <input type="text" id="cbiNewName" class="form-control" maxlength="150">
                </div>
                <div class="form-group">
                    <label class="form-label" for="cbiNewPassword">Password</label>
                    <input type="password" id="cbiNewPassword" class="form-control" minlength="8" autocomplete="new-password">
                </div>
                <button type="button" class="btn-primary cbi-staff-add-btn" onclick="cbiAddStaff()">
                    <i class="fa-solid fa-user-plus"></i> Add Staff
                </button>
            </div>
            <div id="cbiStaffMsg" class="cbi-wd-msg"></div>

            <?php if (empty($staffMembers)): ?>
            <div class="cbi-empty-state">
                <div class="cbi-empty-icon"><i class="fa-solid fa-user-lock" aria-hidden="true"></i></div>
                <p class="cbi-empty-text">No staff accounts yet. Add one above.</p>
            </div>
            <?php else: ?>
            <div class="table-wrapper">
            <table class="data-table cbi-staff-table">
                <thead>
                    <tr>
                        <th>Username</th>
                        <th>Name</th>
                        <th>Sections granted</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($staffMembers as $sm): ?>
                    <?php $granted = $staffPermsByStaff[$sm['id']] ?? []; ?>
                    <tr>
                        <td><?= htmlspecialchars($sm['username']) ?></td>
                        <td><?= htmlspecialchars($sm['name']) ?></td>
                        <td class="cbi-staff-sections">
                            <?php if ($granted): ?>
                            <div class="cbi-perm-chips">
                                <?php foreach ($granted as $gk): ?>
                                <span class="cbi-perm-chip"><?= htmlspecialchars($cbiGrantableSections[$gk] ?? $gk) ?></span>
                                <?php endforeach; ?>
                            </div>
                            <?php else: ?>
                            <span class="cbi-rep-none">No sections granted</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="cbi-rep-toggle <?= $sm['active'] ? 'is-active' : 'is-inactive' ?>"><?= $sm['active'] ? 'Active' : 'Inactive' ?></span>
                        </td>
                        <td>
                            <?php
                            // json_encode()'s own string delimiters are always
                            // literal double quotes, so the attribute has to be
                            // single-quoted — and JSON_HEX_APOS then escapes any
                            // apostrophe inside the name itself (e.g. O'Brien),
                            // so nothing in the encoded value can end the
                            // attribute early either way.
                            $cbiJsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP;
                            ?>
                            <button type="button" class="btn-sm btn-sm-outline"
                                    onclick='cbiEditStaff(<?= (int)$sm['id'] ?>, <?= json_encode($sm['name'], $cbiJsonFlags) ?>, <?= json_encode($granted, $cbiJsonFlags) ?>, <?= $sm['active'] ? 'true' : 'false' ?>)'>
                                <i class="fa-solid fa-pen"></i> Edit
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

    </div>
</main>

<!-- The footer belongs INSIDE .admin-shell. Left outside it, it started at
     left:0 and ran the full window width, sliding underneath the sidebar. -->
<footer class="admin-foot">
    <span><i class="fa-solid fa-ice-cream" aria-hidden="true"></i> <?= SHOP_NAME ?> Admin</span>
    <span>© <?= date('Y') ?> <?= SHOP_NAME ?>. All rights reserved.</span>
</footer>
</div><!-- /admin-shell -->

<script>
// ── Orders ──────────────────────────────────────────────────
function toggleDetail(id) {
    const row  = document.getElementById('detail-' + id);
    const icon = document.getElementById('icon-' + id);
    const isOpen = row.style.display === 'table-row';
    row.style.display  = isOpen ? 'none' : 'table-row';
    icon.style.transform = isOpen ? 'rotate(0)' : 'rotate(180deg)';
    icon.style.transition = 'transform 0.3s ease';
}

function updateStatus(orderId, orderCode, repId) {
    const status = document.getElementById('status-' + orderId).value;
    const msgEl  = document.getElementById('status-msg-' + orderId);

    let body = 'order_id=' + orderId + '&status=' + encodeURIComponent(status);
    if (repId) body += '&sales_rep_id=' + encodeURIComponent(repId);

    fetch('handlers/update_order.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body,
    })
    .then(r => r.json())
    .then(data => {
        // Marking an order Delivered has to record who took it out. The server
        // refuses without one and sends the list back, so the prompt appears
        // without a second round trip.
        if (data.needs_rep) {
            askWhoDelivered(orderId, orderCode, data.reps || []);
            return;
        }
        if (data.success) {
            msgEl.innerHTML = '<i class="fa-solid fa-circle-check" aria-hidden="true"></i> Saved!';
            const badgeMap = { 'Pending':'status-pending','Processing':'status-processing','Delivered':'status-delivered','Cancelled':'status-cancelled' };
            const mainRow = document.getElementById('row-' + orderId);
            const badge = mainRow.querySelector('.status-badge');
            if (badge) { badge.textContent = status; badge.className = 'status-badge ' + (badgeMap[status] || ''); }
            // Show the name straight away rather than making them reload to
            // find out whether it saved against the right person.
            const repCell = document.getElementById('rep-cell-' + orderId);
            if (repCell && data.rep_name) {
                repCell.innerHTML = '<span class="cbi-rep-name"><i class="fa-solid fa-truck"></i> ' +
                                    data.rep_name.replace(/[<>&]/g, '') + '</span>';
            }
            mainRow.setAttribute('data-status', status);

            // Cancelling a paid order — card, cash or bank — is exactly the
            // moment the money should come back. Offer it straight away
            // instead of sending the admin off to find the Refund button.
            if (status === 'Cancelled') {
                const payStatus = mainRow.getAttribute('data-payment-status');
                const paidCard  = payStatus === 'Paid'
                    && ['online', 'card', 'stripe'].includes(mainRow.getAttribute('data-payment-method'));
                const kind = paidCard ? 'card' : (payStatus === 'Bank' ? 'bank' : (payStatus === 'Cash' ? 'cash' : null));
                const alreadyRefunded = !!document.getElementById('refund-chip-' + orderId);
                if (kind && !alreadyRefunded) {
                    const total    = parseFloat(mainRow.getAttribute('data-total') || '0');
                    const refunded = parseFloat(mainRow.getAttribute('data-refunded') || '0');
                    openRefundModal(orderId, orderCode, Math.max(0, total - refunded), 'Order cancelled', kind, null);
                }
            }
            setTimeout(() => msgEl.textContent = '', 3000);
        } else {
            msgEl.innerHTML = '<i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> ';
            msgEl.appendChild(document.createTextNode(data.message || 'Failed to save.'));
            msgEl.style.color = 'var(--color-danger)';
        }
    })
    .catch(() => { msgEl.innerHTML = '<i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> Network error.'; msgEl.style.color = 'var(--color-danger)'; });
}

// "Who delivered this order?" — a picker, plus a box to add someone who is
// not on the list yet. Built here rather than as markup on every row, because
// a 60-order page would otherwise carry 60 hidden copies of the same dialog.
function askWhoDelivered(orderId, orderCode, reps) {
    const existing = document.getElementById('whoDeliveredBackdrop');
    if (existing) existing.remove();

    const options = reps.map(r =>
        `<option value="${r.id}">${String(r.name).replace(/[<>&]/g, '')}</option>`).join('');

    const wrap = document.createElement('div');
    wrap.id = 'whoDeliveredBackdrop';
    wrap.className = 'cbi-wd-backdrop';
    wrap.innerHTML = `
        <div class="cbi-wd-box" role="dialog" aria-modal="true" aria-labelledby="wdTitle">
            <h3 id="wdTitle" class="cbi-wd-title"><i class="fa-solid fa-truck"></i> Who delivered ${orderCode}?</h3>
            <p class="cbi-wd-sub">This goes on the delivery note and into the reports.</p>

            ${reps.length ? `
            <label class="cbi-wd-label" for="wdSelect">Delivered by</label>
            <select id="wdSelect" class="form-control">${options}</select>
            <div class="cbi-wd-or">or</div>` : `
            <p class="cbi-wd-empty">Nobody is on the delivery list yet. Add the first person:</p>`}

            <label class="cbi-wd-label" for="wdNew">Add someone new</label>
            <div class="cbi-wd-add">
                <input type="text" id="wdNew" class="form-control" maxlength="150" placeholder="Their name">
                <button type="button" class="btn-sm btn-sm-primary" onclick="wdAddRep(${orderId})">Add</button>
            </div>
            <div id="wdMsg" class="cbi-wd-msg"></div>

            <div class="cbi-wd-actions">
                <button type="button" class="btn-secondary" onclick="wdClose()">Cancel</button>
                <button type="button" class="btn-primary" onclick="wdConfirm(${orderId}, '${orderCode}')"
                        ${reps.length ? '' : 'disabled'} id="wdConfirmBtn">
                    <i class="fa-solid fa-check"></i> Mark delivered
                </button>
            </div>
        </div>`;
    document.body.appendChild(wrap);

    // Cancelling must put the dropdown back, or the row keeps showing
    // "Delivered" for a change that never saved.
    wrap.addEventListener('click', e => { if (e.target === wrap) wdClose(); });
    document.addEventListener('keydown', wdEsc);

    // Add the open class next frame so the opacity/transform transition
    // in admin.css actually runs, rather than jumping straight to visible.
    requestAnimationFrame(() => {
        wrap.classList.add('is-open');
        const sel = document.getElementById('wdSelect');
        if (sel) sel.focus();
    });
}

function wdEsc(e) { if (e.key === 'Escape') wdClose(); }

function wdClose() {
    const el = document.getElementById('whoDeliveredBackdrop');
    if (!el) return;
    el.classList.remove('is-open');
    document.removeEventListener('keydown', wdEsc);
    // Match the .18s backdrop transition in admin.css so it fades out
    // instead of vanishing mid-animation.
    setTimeout(() => el.remove(), 180);
}

function wdAddRep(orderId) {
    const input = document.getElementById('wdNew');
    const msg   = document.getElementById('wdMsg');
    const name  = input.value.trim();
    if (!name) { msg.textContent = 'Enter a name first.'; return; }

    fetch('handlers/update_order.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=add_delivery_rep&rep_name=' + encodeURIComponent(name),
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) { msg.textContent = data.message || 'Could not add that name.'; return; }
        // Rebuild the picker with the new person already selected, so adding
        // someone and using them is one action rather than two.
        let sel = document.getElementById('wdSelect');
        if (!sel) {
            const empty = document.querySelector('.cbi-wd-empty');
            sel = document.createElement('select');
            sel.id = 'wdSelect';
            sel.className = 'form-control';
            if (empty) empty.replaceWith(sel); else msg.before(sel);
        }
        sel.innerHTML = (data.reps || []).map(r =>
            `<option value="${r.id}">${String(r.name).replace(/[<>&]/g, '')}</option>`).join('');
        sel.value = data.rep_id;
        input.value = '';
        msg.textContent = name + ' added.';
        const btn = document.getElementById('wdConfirmBtn');
        if (btn) btn.disabled = false;
    })
    .catch(() => { msg.textContent = 'Could not reach the server.'; });
}

function wdConfirm(orderId, orderCode) {
    const sel = document.getElementById('wdSelect');
    if (!sel || !sel.value) {
        document.getElementById('wdMsg').textContent = 'Pick who delivered it, or add a name.';
        return;
    }
    const repId = sel.value;
    wdClose();
    updateStatus(orderId, orderCode, repId);
}

// Refund modal — amount + reason, built on demand the same way
// askWhoDelivered() is above. Opened from the row's Refund button, or
// automatically after cancelling a paid order / removing an item from one.
// The prefilled amount is only a starting point — handlers/refund_order.php
// checks the real remaining balance against Stripe before moving any money.
let rfOnClose = null;

// items, when given, is [{n: 'Item name', p: unitPrice, q: quantity}, ...] —
// ticking one recomputes the amount field, so "refund the whole order" and
// "refund just this tub" both end up as the same amount + confirm click
// rather than the admin doing the arithmetic by hand.
function openRefundModal(orderId, orderCode, amount, reason, kind, items, onClose) {
    const existing = document.getElementById('refundBackdrop');
    if (existing) existing.remove();
    rfOnClose = onClose || null;

    // Same dialog for all three — the point is that a refund looks and feels
    // like the same action to an admin no matter how the order was paid.
    // Only the wording changes: a card refund is Stripe moving the money for
    // you, cash/bank are you recording that you already sent it back.
    const wording = {
        card: { subtitle: "This refunds the customer's card through Stripe right away.", label: 'Refund' },
        cash: { subtitle: 'This was paid in cash — hand the money back, then record it here so it shows on the order.', label: 'Record refund' },
        bank: { subtitle: 'This was paid by bank transfer — send the money back from your online banking, then record it here so it shows on the order.', label: 'Record refund' },
    };
    const w = wording[kind] || wording.card;

    let itemsHtml = '';
    if (Array.isArray(items) && items.length) {
        const rows = items.map(it => {
            const price = Number(it.p) || 0;
            const qty   = Number(it.q) || 1;
            const name  = String(it.n || 'Item').replace(/[<>&]/g, '');
            return '<label class="cbi-rf-item">' +
                       '<input type="checkbox" class="cbi-rf-item-check" data-price="' + price + '" data-qty="' + qty + '" onchange="rfRecalc()">' +
                       '<span class="cbi-rf-item-name">' + name + ' × ' + qty + '</span>' +
                       '<span class="cbi-rf-item-price">£' + (price * qty).toFixed(2) + '</span>' +
                   '</label>';
        }).join('');
        itemsHtml =
            '<label class="cbi-rf-label">Refund specific items (optional)</label>' +
            '<div class="cbi-rf-item-list">' + rows + '</div>' +
            '<div class="cbi-rf-item-actions">' +
                '<button type="button" class="btn-sm btn-sm-outline" onclick="rfSelectAll(true)">Whole order</button>' +
                '<button type="button" class="btn-sm btn-sm-outline" onclick="rfSelectAll(false)">Clear</button>' +
            '</div>';
    }

    const wrap = document.createElement('div');
    wrap.id = 'refundBackdrop';
    wrap.className = 'cbi-rf-backdrop';
    wrap.innerHTML = `
        <div class="cbi-rf-box" role="dialog" aria-modal="true" aria-labelledby="rfTitle">
            <h3 id="rfTitle" class="cbi-rf-title"><i class="fa-solid fa-rotate-left"></i> Refund ${orderCode}</h3>
            <p class="cbi-rf-sub">${w.subtitle}</p>

            ${itemsHtml}

            <label class="cbi-rf-label" for="rfAmount">Amount to refund (£)</label>
            <input type="number" id="rfAmount" class="form-control" step="0.01" min="0.01" value="${Number(amount || 0).toFixed(2)}">

            <label class="cbi-rf-label" for="rfReason">Reason</label>
            <input type="text" id="rfReason" class="form-control" maxlength="255" placeholder="e.g. Order cancelled" value="${String(reason || '').replace(/"/g, '&quot;')}">

            <div id="rfMsg" class="cbi-wd-msg"></div>

            <div class="cbi-rf-actions">
                <button type="button" class="btn-secondary" onclick="rfClose()">Not now</button>
                <button type="button" class="btn-primary" id="rfConfirmBtn" onclick="rfConfirm(${orderId})">
                    <i class="fa-solid fa-check"></i> ${w.label}
                </button>
            </div>
        </div>`;
    document.body.appendChild(wrap);

    wrap.addEventListener('click', e => { if (e.target === wrap) rfClose(); });
    document.addEventListener('keydown', rfEsc);

    requestAnimationFrame(() => {
        wrap.classList.add('is-open');
        const inp = document.getElementById('rfAmount');
        if (inp) { inp.focus(); inp.select(); }
    });
}

// Sum of ticked items becomes the amount — an admin can still type over it
// by hand afterwards for a partial/goodwill figure.
function rfRecalc() {
    const checks = document.querySelectorAll('.cbi-rf-item-check:checked');
    const amountEl = document.getElementById('rfAmount');
    if (!amountEl) return;
    let sum = 0;
    checks.forEach(c => { sum += parseFloat(c.dataset.price) * parseFloat(c.dataset.qty); });
    amountEl.value = sum.toFixed(2);
}

function rfSelectAll(select) {
    document.querySelectorAll('.cbi-rf-item-check').forEach(c => { c.checked = select; });
    rfRecalc();
}

function rfEsc(e) { if (e.key === 'Escape') rfClose(); }

function rfClose() {
    const el = document.getElementById('refundBackdrop');
    const cb = rfOnClose;
    rfOnClose = null;
    if (!el) { if (cb) cb(); return; }
    el.classList.remove('is-open');
    document.removeEventListener('keydown', rfEsc);
    setTimeout(() => { el.remove(); if (cb) cb(); }, 180);
}

function rfConfirm(orderId) {
    const amountEl = document.getElementById('rfAmount');
    const reasonEl = document.getElementById('rfReason');
    const msg      = document.getElementById('rfMsg');
    const btn      = document.getElementById('rfConfirmBtn');
    const amount   = parseFloat(amountEl.value);

    if (!amount || amount <= 0) { msg.textContent = 'Enter an amount to refund.'; return; }

    btn.disabled = true;
    msg.style.color = '';
    msg.textContent = 'Processing…';

    fetch('handlers/refund_order.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'order_id=' + orderId + '&amount=' + encodeURIComponent(amount) + '&reason=' + encodeURIComponent(reasonEl.value || ''),
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        if (!data.success) {
            msg.style.color = 'var(--color-danger)';
            msg.textContent = data.message || 'Could not process that refund.';
            return;
        }
        // Reflect the new refunded total on the row without a reload.
        const mainRow = document.getElementById('row-' + orderId);
        let chip = document.getElementById('refund-chip-' + orderId);
        if (!chip && mainRow) {
            const badge = document.getElementById('pay-badge-' + orderId);
            chip = document.createElement('span');
            chip.id = 'refund-chip-' + orderId;
            chip.className = 'cbi-ord-refund-chip';
            chip.title = 'Total refunded on this order so far';
            if (badge) badge.insertAdjacentElement('afterend', chip);
        }
        if (chip) chip.innerHTML = '<i class="fa-solid fa-rotate-left"></i> £' + data.refunded_total + ' refunded';
        if (mainRow) mainRow.setAttribute('data-refunded', data.refunded_total);
        rfClose();
    })
    .catch(() => {
        btn.disabled = false;
        msg.style.color = 'var(--color-danger)';
        msg.textContent = 'Could not reach the server.';
    });
}

/**
 * Attach this order to a trade account, or set it back to retail.
 *
 * trade_user_id is what the partner's own Previous Orders tab, their trade
 * report and the trade/retail revenue split all key off, so an order that was
 * not placed through a logged-in trade session had to be correctable from
 * here — otherwise it stayed invisible to the customer it belonged to.
 */
/**
 * Put an icon and a message into a status element without ever parsing the
 * message as HTML.
 *
 * Server messages routinely quote things a customer typed — a business name, a
 * product name, a person's name. Building the icon as a real element and adding
 * the words as a text node means none of it can become markup, whatever it
 * contains.
 */
function cbiSetMsg(el, iconClass, text) {
    if (!el) { return; }
    el.textContent = '';
    const icon = document.createElement('i');
    icon.className = 'fa-solid ' + iconClass;
    icon.setAttribute('aria-hidden', 'true');
    el.appendChild(icon);
    el.appendChild(document.createTextNode(' ' + (text || '')));
}

function updateTradeAccount(orderId) {
    const sel   = document.getElementById('trade-' + orderId);
    const msgEl = document.getElementById('status-msg-' + orderId);
    if (!sel) return;

    fetch('handlers/update_order.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'order_id=' + orderId + '&trade_user_id=' + encodeURIComponent(sel.value),
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            // The message carries the trade partner's business_name, and that
            // name is typed into a PUBLIC registration form that stores it with
            // nothing but trim() — so it can contain a script tag. Concatenated
            // into innerHTML it would run here, inside the owner's logged-in
            // session, with CSRF_TOKEN in scope and every admin handler
            // reachable. Appended as a text node it is just characters.
            //
            // This is how the rest of this file already does it — see
            // updateStatus() and askWhoDelivered(); this call site was the only
            // one that did not.
            cbiSetMsg(msgEl, 'fa-circle-check', data.message);
            setTimeout(() => msgEl.textContent = '', 3000);
        } else {
            cbiSetMsg(msgEl, 'fa-triangle-exclamation', data.message || 'Could not update.');
        }
    })
    .catch(() => {
        msgEl.innerHTML = '<i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Could not reach the server.';
    });
}

async function updatePaymentStatus(orderId) {
    const ps    = document.getElementById('pstatus-' + orderId).value;
    const msgEl = document.getElementById('status-msg-' + orderId);
    const row   = document.getElementById('row-' + orderId);

    // The dropdown is never locked any more, but changing a Stripe-paid
    // order away from Paid while nothing has actually been refunded is
    // exactly how a real payment quietly stops being tracked anywhere — so
    // ask, once, right before it happens.
    if (row) {
        const wasStripePaid = row.getAttribute('data-payment-status') === 'Paid'
            && ['online', 'card', 'stripe'].includes(row.getAttribute('data-payment-method'));
        const alreadyRefunded = !!document.getElementById('refund-chip-' + orderId);
        if (wasStripePaid && ps !== 'Paid' && !alreadyRefunded) {
            const ok = await cbConfirm(
                'This order was paid by card through Stripe and no refund has been logged for it yet. ' +
                'Changing the payment status alone does NOT return any money — use the Refund button for that.\n\n' +
                'Change the status anyway?',
                {title: 'Unrefunded card payment', tone: 'danger', okText: 'Change anyway'}
            );
            if (!ok) return;
        }
    }

    fetch('handlers/update_order.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'order_id=' + orderId + '&payment_status=' + encodeURIComponent(ps),
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            msgEl.innerHTML = '<i class="fa-solid fa-circle-check" aria-hidden="true"></i> Payment updated!';

            // Update the payment badge in the main row
            const badge = document.getElementById('pay-badge-' + orderId);
            if (badge) {
                // Same three states the PHP above renders, so a badge updated
                // here looks identical to one rendered on a fresh page load.
                const map = {
                    'Paid':   { icon: '<i class="fa-solid fa-circle-check"></i>',      label: 'Paid Online',    cls: 'is-paid'   },
                    'Cash':   { icon: '<i class="fa-solid fa-money-bill-wave"></i>',   label: 'Cash Received',  cls: 'is-cash'   },
                    'Bank':   { icon: '<i class="fa-solid fa-building-columns"></i>',  label: 'Bank Transfer',  cls: 'is-bank'   },
                    'Unpaid': { icon: '<i class="fa-solid fa-clock"></i>',             label: 'Not Paid',       cls: 'is-unpaid' },
                };
                const m = map[ps] || map['Unpaid'];
                badge.innerHTML = m.icon + ' ' + m.label;
                badge.classList.remove('is-paid', 'is-cash', 'is-bank', 'is-unpaid');
                badge.classList.add(m.cls);
            }

            const mainRow = document.getElementById('row-' + orderId);
            if (mainRow) {
                mainRow.setAttribute('data-payment-status', ps);
            }
            if (typeof sortOrders === 'function') {
                sortOrders();
            }

            setTimeout(() => msgEl.textContent = '', 3000);
        } else {
            msgEl.innerHTML = '<i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> Failed.'; msgEl.style.color = 'var(--color-danger)';
        }
    })
    .catch(() => { msgEl.innerHTML = '<i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> Network error.'; msgEl.style.color = 'var(--color-danger)'; });
}

// ── Gallery ─────────────────────────────────────────────────
function triggerGalleryUpload(input) {
    if (!input.files || !input.files[0]) return;
    const caption = document.getElementById('galleryCaption').value;
    const formData = new FormData();
    formData.append('action', 'upload');
    formData.append('gallery_image', input.files[0]);
    formData.append('caption', caption);

    const resultEl = document.getElementById('galleryUploadResult');
    resultEl.innerHTML = '<div class="alert alert-info"><i class="fa-solid fa-spinner fa-spin"></i> Uploading…</div>';

    fetch('handlers/gallery_handler.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            resultEl.innerHTML = '<div class="alert alert-success"><i class="fa-solid fa-circle-check"></i> Photo uploaded!</div>';
            setTimeout(() => resultEl.innerHTML = '', 3000);

            // Add to grid
            const emptyMsg = document.getElementById('galleryEmptyMsg');
            if (emptyMsg) emptyMsg.remove();
            const grid = document.getElementById('adminGalleryGrid');
            const div = document.createElement('div');
            div.className = 'admin-gallery-item';
            div.id = 'gitem-' + data.id;
            div.innerHTML = `
                <img src="../assets/images/gallery/${data.filename}" alt="${data.caption || 'Gallery'}">
                <div class="admin-gallery-item-meta">
                    <div class="admin-gallery-item-caption">${data.caption || '—'}</div>
                </div>
                <button class="admin-gallery-del" onclick="deleteGalleryItem(${data.id})" title="Delete">
                    <i class="fa-solid fa-xmark"></i>
                </button>`;
            grid.prepend(div);

            // Reset form
            document.getElementById('galleryCaption').value = '';
            input.value = '';
        } else {
            resultEl.innerHTML = `<div class="alert alert-danger"><i class="fa-solid fa-triangle-exclamation"></i> ${data.message}</div>`;
        }
    })
    .catch(() => {
        resultEl.innerHTML = '<div class="alert alert-danger">Upload failed. Please try again.</div>';
    });
}

// ── Home banners ──────────────────────────────────────────
const bnForm = document.getElementById('bannerAddForm');
if (bnForm) {
    bnForm.addEventListener('submit', function (e) {
        e.preventDefault();
        const out = document.getElementById('bannerAddResult');
        out.innerHTML = '<div class="alert alert-info">Uploading…</div>';
        const fd = new FormData(bnForm);
        fd.append('action', 'add');
        fetch('handlers/banner_handler.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (d.success) { location.reload(); }
                else { out.innerHTML = '<div class="alert alert-danger">' + (d.message || 'Could not add that banner.') + '</div>'; }
            })
            .catch(() => { out.innerHTML = '<div class="alert alert-danger">Could not reach the server.</div>'; });
    });
}

function bnPost(body, onOk) {
    fetch('handlers/banner_handler.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body,
    })
    .then(r => r.json())
    .then(d => { if (d.success) { onOk ? onOk(d) : location.reload(); }
                 else { cbAlert(d.message || 'That did not work.', {title: 'Banner', tone: 'danger'}); } })
    .catch(() => cbAlert('Could not reach the server.', {title: 'Banner', tone: 'danger'}));
}

function bnEdit(id) {
    const f = document.getElementById('bn-edit-' + id);
    if (f) { f.hidden = !f.hidden; if (!f.hidden) f.querySelector('input')?.focus(); }
}

function bnSave(e, id) {
    e.preventDefault();
    // FormData carries the optional file as well as the text, so one form
    // handles "change the words" and "swap the picture" without a second path.
    const fd = new FormData(e.target);
    fd.append('action', 'update');
    fd.append('id', id);
    fetch('handlers/banner_handler.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(d => d.success ? location.reload()
                             : cbAlert(d.message || 'Could not save that banner.', {title:'Banner', tone:'danger'}))
        .catch(() => cbAlert('Could not reach the server.', {title:'Banner', tone:'danger'}));
    return false;
}

function bnToggle(id) { bnPost('action=toggle&id=' + id); }

async function bnDelete(id) {
    // The confirm text lives on the button's data-confirm, same as every other
    // destructive action in this panel, so it reads the same way everywhere.
    bnPost('action=delete&id=' + id);
}

// Reorder by swapping with the neighbour, then sending the whole order. The
// server takes a list rather than a pair, so two people reordering at once
// cannot leave the sequence with a gap or a duplicate.
function bnMove(id, dir) {
    const list = document.getElementById('bannerList');
    if (!list) return;
    const ids = [...list.children].map(el => parseInt(el.id.replace('bn-', ''), 10));
    const i = ids.indexOf(id);
    const j = i + dir;
    if (i < 0 || j < 0 || j >= ids.length) return;
    [ids[i], ids[j]] = [ids[j], ids[i]];
    bnPost('action=reorder&' + ids.map(x => 'ids[]=' + x).join('&'));
}

async function deleteGalleryItem(id) {
    if (!await cbConfirm('Delete this photo? This cannot be undone.', {title:'Delete photo?', tone:'danger', okText:'Delete'})) return;
    fetch('handlers/gallery_handler.php?action=delete&id=' + id)
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            const el = document.getElementById('gitem-' + id);
            if (el) { el.style.opacity = '0'; el.style.transition = 'opacity 0.3s'; setTimeout(() => el.remove(), 300); }
        } else {
            cbAlert(data.message, {title:'Could not delete photo', tone:'danger'});
        }
    });
}

// ── Categories ──────────────────────────────────────────────
const catMsgEl = document.getElementById('catFormMsg');

function addCategory() {
    const name = document.getElementById('newCatName').value.trim();
    if (!name) { showCatMsg('Please enter a category name.', 'danger'); return; }

    fetch('handlers/category_handler.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=add&name=' + encodeURIComponent(name),
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            showCatMsg('<i class="fa-solid fa-circle-check" aria-hidden="true"></i> Category added!', 'success');
            document.getElementById('newCatName').value = '';
            const container = document.getElementById('catListContainer');
            const div = document.createElement('div');
            div.className = 'cat-list-item';
            div.id = 'catrow-' + data.id;
            div.setAttribute('data-order', data.sort_order || 999);
            div.innerHTML = `
                <div class="cbi-cat-row">
                    <i class="fa-solid fa-grip-vertical cbi-cat-grip"></i>
                    <span class="cat-name" id="catname-${data.id}">${escHtml(data.name)}</span>
                </div>
                <div class="action-group">
                    <button class="btn-sm btn-sm-outline" onclick="startRename(${data.id},'${data.name.replace(/'/g,"\\'")}')">
                        <i class="fa-solid fa-pen"></i> Rename
                    </button>
                    <button class="btn-sm btn-sm-danger" onclick="deleteCategory(${data.id},'${data.name.replace(/'/g,"\\'")}')">
                        <i class="fa-solid fa-trash"></i>
                    </button>
                </div>`;
            container.appendChild(div);
            if (typeof filterAndSortCategories === 'function') {
                filterAndSortCategories();
            }
        } else {
            showCatMsg(data.message, 'danger');
        }
    });
}

async function startRename(id, currentName) {
    const newName = await cbPrompt('New name for this category:', currentName, {title:'Rename category'});
    if (!newName || newName.trim() === currentName) return;

    fetch('handlers/category_handler.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=rename&id=' + id + '&name=' + encodeURIComponent(newName.trim()),
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            document.getElementById('catname-' + id).textContent = newName.trim();
            showCatMsg('<i class="fa-solid fa-circle-check" aria-hidden="true"></i> Renamed!', 'success');
        } else {
            cbAlert(data.message, {title:'Could not rename', tone:'danger'});
        }
    });
}

async function deleteCategory(id, name) {
    if (!await cbConfirm('Delete the category "' + name + '"? Products using it are not deleted.', {title:'Delete category?', tone:'danger', okText:'Delete'})) return;
    fetch('handlers/category_handler.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=delete&id=' + id,
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            const el = document.getElementById('catrow-' + id);
            if (el) { el.style.opacity = '0'; el.style.transition = 'opacity 0.3s'; setTimeout(() => el.remove(), 300); }
        } else {
            cbAlert(data.message, {title:'Could not delete category', tone:'danger'});
        }
    });
}

function showCatMsg(msg, type) {
    if (!catMsgEl) return;
    catMsgEl.innerHTML = `<div class="alert alert-${type} cbi-cat-msg">${msg}</div>`;
    setTimeout(() => { catMsgEl.innerHTML = ''; }, 3500);
}

function escHtml(str) {
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// ═══════════════ PROMO CODES JS ═══════════════════════════
function createPromo() {
    const code  = document.getElementById('promoCode').value.trim().toUpperCase();
    const desc  = document.getElementById('promoDesc').value.trim();
    const type  = document.getElementById('promoType').value;
    const value = document.getElementById('promoValue').value;
    const min   = document.getElementById('promoMin').value || 0;
    const maxU  = document.getElementById('promoMax').value;
    const exp   = document.getElementById('promoExpires').value;
    const active = document.getElementById('promoActive').checked ? 1 : 0;

    if (!code || !value) { cbAlert('Enter both a code and a discount value.', {title:'Missing details'}); return; }

    fetch('../promo_handler.php', {
        method: 'POST',
        headers: {'Content-Type':'application/x-www-form-urlencoded'},
        body: `action=create&code=${encodeURIComponent(code)}&description=${encodeURIComponent(desc)}&discount_type=${type}&discount_value=${value}&min_order=${min}&max_uses=${maxU}&expires_at=${exp}&active=${active}`,
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) { cbAlert(data.message || 'Could not save the promo code.', {title:'Could not save', tone:'danger'}); return; }
        location.reload();
    });
}

function togglePromo(id) {
    fetch('../promo_handler.php', {
        method: 'POST',
        headers: {'Content-Type':'application/x-www-form-urlencoded'},
        body: `action=toggle&id=${id}`,
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            const badge = document.getElementById('promo-badge-' + id);
            const btn   = document.getElementById('promo-toggle-' + id);
            if (data.active) {
                badge.textContent = 'Active'; badge.style.background = 'rgba(16,185,129,0.15)'; badge.style.color = '#10b981';
                btn.innerHTML = '<i class="fa-solid fa-toggle-on"></i> Disable';
            } else {
                badge.textContent = 'Disabled'; badge.style.background = 'rgba(100,100,100,0.12)'; badge.style.color = 'var(--text-muted)';
                btn.innerHTML = '<i class="fa-solid fa-toggle-off"></i> Enable';
            }
        }
    });
}

async function deletePromo(id, code) {
    if (!await cbConfirm(`Delete promo code "${code}"? This cannot be undone.`, {title:'Delete promo code?', tone:'danger', okText:'Delete'})) return;
    fetch('../promo_handler.php', {
        method: 'POST',
        headers: {'Content-Type':'application/x-www-form-urlencoded'},
        body: `action=delete&id=${id}`,
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            const row = document.getElementById('promorow-' + id);
            if (row) { row.style.opacity = '0'; row.style.transition = 'opacity 0.3s'; setTimeout(() => row.remove(), 300); }
        }
    });
}

// ── Sorting & Filtering for Products & Categories ─────────────
function filterAndSortProducts() {
    const selectedCategory = document.getElementById('prodFilterCategory').value;
    const sortValue = document.getElementById('prodSort').value;
    
    const tbody = document.querySelector('#productsTable tbody');
    if (!tbody) return;
    const rows = Array.from(tbody.querySelectorAll('.product-row'));
    
    // Filter rows
    rows.forEach(row => {
        const cat = row.dataset.category;
        const show = (selectedCategory === 'all' || cat === selectedCategory);
        row.style.display = show ? '' : 'none';
    });
    
    // Sort rows
    rows.sort((a, b) => {
        if (sortValue === 'name_asc') {
            return a.dataset.name.localeCompare(b.dataset.name);
        } else if (sortValue === 'name_desc') {
            return b.dataset.name.localeCompare(a.dataset.name);
        } else if (sortValue === 'price_asc') {
            return parseFloat(a.dataset.price) - parseFloat(b.dataset.price);
        } else if (sortValue === 'price_desc') {
            return parseFloat(b.dataset.price) - parseFloat(a.dataset.price);
        } else if (sortValue === 'category_asc') {
            return a.dataset.category.localeCompare(b.dataset.category);
        } else {
            // default: Sort by ID desc (newest first)
            return parseInt(b.dataset.id) - parseInt(a.dataset.id);
        }
    });
    
    // Re-append sorted rows
    rows.forEach(row => tbody.appendChild(row));
}

function filterAndSortCategories() {
    const searchQuery = (document.getElementById('catSearch').value || '').toLowerCase().trim();
    const sortValue = document.getElementById('catSort').value;
    
    const container = document.getElementById('catListContainer');
    if (!container) return;
    const items = Array.from(container.querySelectorAll('.cat-list-item'));
    
    // Filter items
    items.forEach(item => {
        const nameEl = item.querySelector('.cat-name');
        if (!nameEl) return;
        const name = nameEl.textContent.toLowerCase();
        const show = name.includes(searchQuery);
        item.style.display = show ? 'flex' : 'none';
    });
    
    // Sort items
    items.sort((a, b) => {
        const nameAEl = a.querySelector('.cat-name');
        const nameBEl = b.querySelector('.cat-name');
        if (!nameAEl || !nameBEl) return 0;
        
        const nameA = nameAEl.textContent.trim();
        const nameB = nameBEl.textContent.trim();
        
        const orderA = parseInt(a.dataset.order) || 0;
        const orderB = parseInt(b.dataset.order) || 0;
        
        if (sortValue === 'name_asc') {
            return nameA.localeCompare(nameB);
        } else if (sortValue === 'name_desc') {
            return nameB.localeCompare(nameA);
        } else {
            // default: sort_order asc
            return orderA - orderB;
        }
    });
    
    // Re-append sorted items
    items.forEach(item => container.appendChild(item));
}

// ── Customer Name Filter for Orders ──────────────────────────
// Filter the orders table by customer name OR order code (also matches the
// trade store name and phone number, which is what you have to hand when a
// customer rings up).
//
// Order codes are matched loosely: punctuation and spaces are stripped from
// both sides, so "CB-202994", "cb 202994" and plain "202994" all find the
// same order.
function filterOrders(query) {
    const raw   = query.toLowerCase().trim();
    const loose = raw.replace(/[^a-z0-9]/g, '');
    const tbody = document.querySelector('#ordersTable tbody');
    if (!tbody) return;

    const mainRows = Array.from(tbody.querySelectorAll('.order-row'));
    let visibleCount = 0;

    mainRows.forEach(row => {
        const code     = (row.dataset.orderCode || '').toLowerCase();
        const codeLoose= code.replace(/[^a-z0-9]/g, '');
        const name     = (row.dataset.customer  || '').toLowerCase();
        const store    = (row.dataset.store     || '').toLowerCase();
        const phone    = (row.dataset.phone     || '').replace(/[^0-9]/g, '');

        const show = raw === ''
            || name.includes(raw)
            || store.includes(raw)
            || code.includes(raw)
            || (loose !== '' && codeLoose.includes(loose))
            || (loose !== '' && phone !== '' && phone.includes(loose));

        row.style.display = show ? '' : 'none';

        // Always collapse the expanded detail row while filtering.
        const detailRow = document.getElementById('detail-' + row.dataset.id);
        if (detailRow) detailRow.style.display = 'none';

        if (show) visibleCount++;
    });

    const countEl = document.getElementById('orderFilterCount');
    if (countEl) {
        countEl.textContent = raw
            ? (visibleCount === 0
                ? 'No orders match “' + query.trim() + '”'
                : `Showing ${visibleCount} of ${mainRows.length} orders`)
            : '';
    }
}

// Kept so any older inline handler still works.
function filterOrdersByName(query) { filterOrders(query); }

// ── Remove an item we cannot supply from a placed order ──────
// Asks for a reason (it goes to the customer and onto the delivery note),
// then lets the server handle stock, totals, the invoice and the email.
async function removeOrderItem(orderId, itemIndex, itemName) {
    const reason = await cbPrompt(
        'Remove "' + itemName + '" from this order?\n\n' +
        'Give a short reason — it is shown to the customer and recorded on the order:',
        'Out of stock'
    );
    if (reason === null) return;   // cancelled

    const notify = await cbConfirm('Email the customer to tell them this item was removed?', {title:'Notify the customer?', okText:'Send email', cancelText:'Change quietly'});

    const body = new URLSearchParams({
        action: 'remove_item',
        order_id: orderId,
        item_index: itemIndex,
        reason: reason,
    });
    if (notify) body.append('notify', '1');

    fetch('handlers/order_item_handler.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) { cbAlert(data.message || 'Could not remove that item.', {title:'Could not remove item', tone:'danger'}); return; }
        // A paid order — card, cash or bank — owes the customer the
        // difference. The modal adapts its wording to which one this is; the
        // handler behind it does the right thing either way (a real Stripe
        // refund for card, just a record for cash/bank).
        const row       = document.getElementById('row-' + orderId);
        const payStatus = row ? row.getAttribute('data-payment-status') : '';
        const kind      = payStatus === 'Bank' ? 'bank' : (payStatus === 'Cash' ? 'cash' : 'card');

        return cbAlert(data.message, {title:'Item removed', tone:'success'}).then(() => {
            if (data.refund_due) {
                openRefundModal(orderId, orderCode, parseFloat(data.refund_due), 'Item removed: ' + itemName, kind, null, () => location.reload());
            } else {
                location.reload();
            }
        });
    })
    .catch(err => cbAlert('Could not reach the server: ' + err.message, {title:'Request failed', tone:'danger'}));
}

// The sidebar drawer now ships with the sidebar itself, in admin/_sidebar.php,
// so every page that includes it gets a working hamburger rather than a dead one.


// ── Table sorting ───────────────────────────────────────────
// Sorts the rows already on the page. data-sortN holds a machine-readable
// value (timestamp, unpadded number, status rank) where the visible cell is
// formatted for people — sorting "£1,200.00" as text would put it before
// "£9.00", and "Pending Review" would sort after "Approved".
//
// Keyed by table id so two sortable tables on one page keep their own
// direction instead of fighting over a single shared flag.
const tableSortState = {};

function sortTable(tableId, rowClass, col, type, th) {
    const tbody = document.querySelector('#' + tableId + ' tbody');
    if (!tbody) return;

    const state = tableSortState[tableId] || (tableSortState[tableId] = { col: null, dir: 1 });
    state.dir = (state.col === col) ? -state.dir : 1;
    state.col = col;

    const rows = Array.from(tbody.querySelectorAll('.' + rowClass));
    const keyOf = (row) => {
        const pre = row.dataset['sort' + col];
        if (pre !== undefined) return type === 'text' ? pre.toLowerCase() : parseFloat(pre) || 0;
        const cell = row.children[col];
        const txt = (cell ? cell.textContent : '').trim();
        if (type === 'number') return parseFloat(txt.replace(/[^0-9.-]/g, '')) || 0;
        if (type === 'date')   return Date.parse(txt) || 0;
        return txt.toLowerCase();
    };

    rows.sort((a, b) => {
        const x = keyOf(a), y = keyOf(b);
        if (x < y) return -1 * state.dir;
        if (x > y) return  1 * state.dir;
        return 0;
    });
    rows.forEach(r => tbody.appendChild(r));

    // Reset every icon in THIS table, then mark the active one.
    document.querySelectorAll('#' + tableId + ' th.inv-sort i').forEach(i => {
        i.className = 'fa-solid fa-sort';
        i.classList.remove('is-sorted');
    });
    const icon = th.querySelector('i');
    if (icon) {
        icon.className = 'fa-solid fa-sort-' + (state.dir === 1 ? 'up' : 'down');
        icon.classList.add('is-sorted');
    }
}

function sortInvoices(col, type, th) { sortTable('invoicesTable', 'invoice-row', col, type, th); }
function sortTrade(col, type, th)    { sortTable('tradeTable',    'trade-row',   col, type, th); }

// ── Scrollbar above a wide table ─────────────────────────────
// A thin bar over the table that scrolls it sideways, kept in step with the
// table's own scrollbar at the bottom. Only shown while the table is wider
// than the screen.
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.cbi-topscroll[data-topscroll-for]').forEach(function (bar) {
        const wrap  = document.getElementById(bar.getAttribute('data-topscroll-for'));
        const inner = bar.querySelector('.cbi-topscroll-inner');
        if (!wrap || !inner) return;
        const fit = () => {
            inner.style.width = wrap.scrollWidth + 'px';
            bar.classList.toggle('is-on', wrap.scrollWidth > wrap.clientWidth + 1);
            bar.scrollLeft = wrap.scrollLeft;
        };
        // Only write when the value differs, so each side's echo stops at once.
        bar.addEventListener('scroll',  () => { if (wrap.scrollLeft !== bar.scrollLeft) wrap.scrollLeft = bar.scrollLeft; });
        wrap.addEventListener('scroll', () => { if (bar.scrollLeft !== wrap.scrollLeft) bar.scrollLeft = wrap.scrollLeft; });
        fit();
        window.addEventListener('resize', fit);
        if (window.ResizeObserver) { new ResizeObserver(fit).observe(wrap.querySelector('table') || wrap); }
    });
});

// ── Trade account search ────────────────────────────────────
// Matches the contact person as well as the store name: the admin often knows
// "Ravi" without remembering which shop that is.
function filterTradeAccounts(query) {
    const q = (query || '').toLowerCase().trim();
    let shown = 0;
    document.querySelectorAll('#tradeTable .trade-row').forEach(row => {
        const hay = (row.dataset.search || '').toLowerCase();
        const hit = !q || hay.includes(q);
        row.classList.toggle('is-hidden', !hit);
        if (hit) shown++;
    });
    const empty = document.getElementById('tradeNoMatch');
    if (empty) empty.classList.toggle('is-hidden', shown !== 0);
    const clear = document.getElementById('tradeSearchClear');
    if (clear) clear.classList.toggle('is-hidden', q === '');
}

function clearTradeSearch() {
    const input = document.getElementById('tradeSearch');
    if (input) { input.value = ''; filterTradeAccounts(''); input.focus(); }
}

// ── Searchable "raise invoice from order" dropdown ──────────
// The text box shows the chosen order; the hidden order_id is what is posted.
// Typing clears the choice until an order is picked again, so the box can
// never show one order while the form posts another.
function filterOrderPicker(query, open) {
    const list = document.getElementById('orderPickerList');
    if (!list) return;
    const q = (query || '').toLowerCase().trim();
    const kind = document.getElementById('orderKindFilter')?.value || 'all';
    let shown = 0;
    list.querySelectorAll('.cbi-order-combo-opt').forEach(o => {
        const match = (q === '' || o.textContent.toLowerCase().includes(q)) && (kind === 'all' || o.dataset.kind === kind);
        o.hidden = !match;
        o.classList.remove('is-active');
        if (match) shown++;
    });
    list.querySelector('.cbi-order-combo-empty').hidden = shown > 0;
    const c = document.getElementById('orderPickerCount');
    if (c) c.textContent = (q || kind !== 'all') ? shown + ' match' + (shown === 1 ? '' : 'es') : '';
    if (open) orderPickerOpen(true);
}
// A chosen order's text is not a search, so the trade/retail switch then
// shows the whole list of that kind.
function orderPickerKindChanged() {
    const picked = document.getElementById('orderPickerValue')?.value;
    filterOrderPicker(picked ? '' : document.getElementById('orderPickerSearch').value, true);
}
function orderPickerOpen(open) {
    const list = document.getElementById('orderPickerList');
    const input = document.getElementById('orderPickerSearch');
    if (!list || !input) return;
    list.hidden = !open;
    input.setAttribute('aria-expanded', open ? 'true' : 'false');
}
function orderPickerChoose(li) {
    document.getElementById('orderPickerSearch').value = li.textContent;
    document.getElementById('orderPickerValue').value = li.dataset.value;
    orderPickerOpen(false);
}
(function () {
    const input = document.getElementById('orderPickerSearch');
    const list  = document.getElementById('orderPickerList');
    const hidden = document.getElementById('orderPickerValue');
    if (!input || !list || !hidden) return;
    const visible = () => Array.from(list.querySelectorAll('.cbi-order-combo-opt:not([hidden])'));

    input.addEventListener('focus', () => { filterOrderPicker(hidden.value ? '' : input.value, true); });
    input.addEventListener('click', () => orderPickerOpen(true));
    input.addEventListener('input', () => { hidden.value = ''; filterOrderPicker(input.value, true); });
    // mousedown, not click: it fires before the input loses focus.
    list.addEventListener('mousedown', e => {
        const li = e.target.closest('.cbi-order-combo-opt');
        if (li) { e.preventDefault(); orderPickerChoose(li); }
    });
    input.addEventListener('keydown', e => {
        const opts = visible();
        let i = opts.findIndex(o => o.classList.contains('is-active'));
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            orderPickerOpen(true);
            if (i >= 0) opts[i].classList.remove('is-active');
            i = e.key === 'ArrowDown' ? Math.min(i + 1, opts.length - 1) : Math.max(i - 1, 0);
            if (opts[i]) { opts[i].classList.add('is-active'); opts[i].scrollIntoView({ block: 'nearest' }); }
        } else if (e.key === 'Enter' && !list.hidden) {
            e.preventDefault();   // don't submit while picking
            if (opts[i]) orderPickerChoose(opts[i]); else if (opts.length === 1) orderPickerChoose(opts[0]);
        } else if (e.key === 'Escape') {
            orderPickerOpen(false);
        }
    });
    input.addEventListener('blur', () => setTimeout(() => orderPickerOpen(false), 120));
    document.addEventListener('mousedown', e => {
        if (!e.target.closest('.cbi-order-combo, #orderKindFilter')) orderPickerOpen(false);
    });
    input.form.addEventListener('submit', e => {
        if (!hidden.value) { e.preventDefault(); input.focus(); filterOrderPicker(input.value, true); }
    });
})();

// Invoice list search: number, customer, or amount — combined with the
// All / Paid / Unpaid buttons. Paid = status paid; Unpaid = money still owed
// (sent or part paid, not void). A draft with nothing on it is neither.
let invoicePayFilter = 'all';
function setInvoicePayFilter(btn) {
    invoicePayFilter = btn.dataset.pay;
    document.querySelectorAll('.cbi-inv-pay-btn').forEach(b => {
        const on = b === btn;
        b.classList.toggle('is-active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    filterInvoices(document.getElementById('invoiceFilter')?.value || '');
}
function clearInvoiceDates() {
    document.getElementById('invDateFrom').value = '';
    document.getElementById('invDateTo').value = '';
    filterInvoices(document.getElementById('invoiceFilter')?.value || '');
}
// Export exactly the rows on screen (search + dates + Paid/Unpaid), void included if shown.
function prepareInvoiceExport() {
    const ids = Array.from(document.querySelectorAll('#invoicesTable .invoice-row'))
        .filter(r => r.style.display !== 'none').map(r => r.dataset.id);
    if (!ids.length) { alert('No invoices to export — clear the search or filter first.'); return false; }
    document.getElementById('invoiceExportIds').value = ids.join(',');
    return true;
}
function filterInvoices(query) {
    const q = query.toLowerCase().trim();
    const rows = Array.from(document.querySelectorAll('#invoicesTable .invoice-row'));
    // Invoice (issue) date range; either end may be left empty.
    let from = document.getElementById('invDateFrom')?.value || '';
    let to   = document.getElementById('invDateTo')?.value || '';
    if (from && to && from > to) { [from, to] = [to, from]; }
    document.getElementById('invDateClear')?.classList.toggle('is-hidden', !from && !to);
    let shown = 0;
    rows.forEach(r => {
        const hay = [r.dataset.number, r.dataset.to, r.dataset.total, r.dataset.status]
            .join(' ').toLowerCase();
        const loose = hay.replace(/[^a-z0-9. ]/g, '');
        const st = r.dataset.status;
        const payOk = invoicePayFilter === 'all'
            || (invoicePayFilter === 'paid'   && st === 'paid')
            || (invoicePayFilter === 'unpaid' && st !== 'void' && parseFloat(r.dataset.balance) > 0);
        const d = r.dataset.date || '';
        const dateOk = (!from || d >= from) && (!to || d <= to);   // YYYY-MM-DD compares as text
        const ok = payOk && dateOk && (q === '' || hay.includes(q) || loose.includes(q.replace(/[^a-z0-9. ]/g, '')));
        r.style.display = ok ? '' : 'none';
        if (ok) shown++;
    });
    const filtered = q !== '' || invoicePayFilter !== 'all' || from !== '' || to !== '';
    const el = document.getElementById('invoiceFilterCount');
    if (el) el.textContent = filtered ? (shown ? `Showing ${shown} of ${rows.length}` : 'No invoices match') : '';
    cbInvoiceTotals(filtered);
}

// ── Running totals under the Total and Balance columns ──────
//
// Adds up whatever the search has left on screen, so "what does this customer
// still owe me" is read off the table instead of exported and totted up by
// hand.
//
// VOID INVOICES ARE LEFT OUT. A void invoice is a cancelled sale: it is
// neither money billed nor money owed, and the stat cards above this table
// already exclude it. Including it here would put two totals on one screen
// that disagree, and the one in the footer would be the wrong one. When a void
// invoice is among the matches the footer says so, so the figures cannot look
// like they have quietly lost a row.
//
// Summed in WHOLE PENCE. Adding pounds as floats drifts — the classic
// 0.1 + 0.2 = 0.30000000000000004 — and across a few hundred invoices that
// surfaces as a total a penny or two off what the customer's own adding
// machine says, which is exactly the kind of number nobody can explain later.
function cbInvoiceTotals(isFiltered) {
    const table = document.getElementById('invoicesTable');
    if (!table) return;

    const pence = (v) => Math.round(parseFloat(v || '0') * 100) || 0;

    let totalP = 0, balanceP = 0, counted = 0, voided = 0;

    table.querySelectorAll('.invoice-row').forEach(r => {
        if (r.style.display === 'none') return;          // filtered out
        if (r.dataset.status === 'void') { voided++; return; }
        totalP   += pence(r.dataset.total);
        balanceP += pence(r.dataset.balance);
        counted++;
    });

    const money = (p) => '£' + (p / 100).toLocaleString('en-GB',
        { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    const set = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };

    set('invTotalSum',   money(totalP));
    set('invBalanceSum', money(balanceP));
    set('invTotalsScope',
        isFiltered ? `Totals — ${counted} matching invoice${counted === 1 ? '' : 's'}`
                   : `Totals — all ${counted} invoice${counted === 1 ? '' : 's'}`);
    set('invTotalsNote', voided ? `${voided} void invoice${voided === 1 ? '' : 's'} not counted` : '');

    // Same figures, repeated under the heading so they are visible without
    // scrolling to the bottom of a long list.
    const all = table.querySelectorAll('.invoice-row:not([data-status="void"])').length;
    set('invLiveCount', isFiltered
        ? `${counted} of ${all} invoice${all === 1 ? '' : 's'}`
        : `${counted} invoice${counted === 1 ? '' : 's'}`);
    set('invLiveTotal', money(totalP));
    set('invSearchCount', isFiltered
        ? `${counted} of ${all} invoice${all === 1 ? '' : 's'}`
        : `All ${counted} invoice${counted === 1 ? '' : 's'}`);
    set('invSearchTotal', money(totalP));
    set('invSearchPaid',  money(totalP - balanceP));
    set('invSearchOwed',  money(balanceP));
    document.getElementById('invSearchOwed')?.classList.toggle('is-due', balanceP > 0);
    set('invLiveOwed',  money(balanceP));
    const owedEl = document.getElementById('invLiveOwed');
    if (owedEl) { owedEl.classList.toggle('is-due', balanceP > 0); owedEl.classList.toggle('is-clear', balanceP <= 0); }

    // Nothing owed reads better in the ordinary colour than in the red the
    // column uses for money outstanding.
    const balEl = document.getElementById('invBalanceSum');
    if (balEl) balEl.classList.toggle('is-due', balanceP > 0);
}

// The table is there from the first paint, so show the full totals before
// anyone types anything.
document.addEventListener('DOMContentLoaded', function () {
    if (document.getElementById('invoicesTable')) { cbInvoiceTotals(false); }
});

function clearOrderFilter() {
    const input = document.getElementById('orderNameFilter');
    if (input) { input.value = ''; input.focus(); }
    filterOrders('');
}

// Show the clear button only when there is something to clear, and let Escape
// reset the search from the box.
document.addEventListener('DOMContentLoaded', function () {
    const input = document.getElementById('orderNameFilter');
    const clear = document.getElementById('orderFilterClear');
    if (!input || !clear) return;

    const sync = () => { clear.style.display = input.value.trim() ? 'inline-block' : 'none'; };
    input.addEventListener('input', sync);
    input.addEventListener('keydown', e => { if (e.key === 'Escape') clearOrderFilter(); sync(); });
    sync();
});

// ── Stock Tab JS (incremental edit modal) ────────────────────
let stockEditProductId = null;

// Which size the modal is editing. 0 means the flavour itself, which only
// happens for a flavour sold without sizes — the handler refuses it otherwise.
let stockEditVariantId = 0;

// Show or hide one flavour's sizes.
function toggleStockSizes(productId) {
    const rows   = document.querySelectorAll('tr[data-stock-parent="' + productId + '"]');
    const toggle = document.getElementById('stock-toggle-' + productId);
    if (!rows.length) return;

    const opening = !rows[0].classList.contains('is-open');
    rows.forEach(r => r.classList.toggle('is-open', opening));

    if (toggle) {
        toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
        const icon = toggle.querySelector('i');
        if (icon) {
            icon.classList.toggle('fa-chevron-right', !opening);
            icon.classList.toggle('fa-chevron-down',   opening);
        }
    }
}

function openStockEdit(productId, variantId, label) {
    stockEditProductId = productId;
    stockEditVariantId = variantId || 0;
    const stockTitleEl = document.getElementById('stockEditTitle');
    stockTitleEl.innerHTML = '<i class="fa-solid fa-pen-to-square" aria-hidden="true"></i> Edit Stock — ';
    stockTitleEl.appendChild(document.createTextNode(label));
    const sub = document.getElementById('stockEditSubtitle');
    if (sub) {
        sub.textContent = stockEditVariantId
            ? 'These figures are for this size only. All values are additive — enter 0 to skip a field.'
            : 'All values are additive — enter 0 to skip a field.';
    }
    document.getElementById('stockAddQty').value    = 0;
    document.getElementById('stockDamageQty').value = 0;
    document.getElementById('stockOfflineQty').value = 0;
    document.getElementById('stockEditMsg').textContent = '';
    document.getElementById('stockEditModal').style.display = 'flex';
    setTimeout(() => document.getElementById('stockAddQty').focus(), 50);
}

function closeStockEdit() {
    document.getElementById('stockEditModal').style.display = 'none';
    stockEditProductId = null;
    stockEditVariantId = 0;
}

function saveStockEdit() {
    if (!stockEditProductId) return;
    const addQty     = Math.max(0, parseInt(document.getElementById('stockAddQty').value,    10) || 0);
    const damageQty  = Math.max(0, parseInt(document.getElementById('stockDamageQty').value, 10) || 0);
    const offlineQty = Math.max(0, parseInt(document.getElementById('stockOfflineQty').value,10) || 0);
    const msgEl = document.getElementById('stockEditMsg');

    if (addQty === 0 && damageQty === 0 && offlineQty === 0) {
        msgEl.innerHTML = '<i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Enter at least one quantity greater than 0.';
        msgEl.style.color = '#f59e0b';
        return;
    }
    msgEl.textContent = 'Saving…';
    msgEl.style.color = 'var(--text-muted)';

    // Paint one row's five figures. Used twice per save: once for the size
    // that changed, once for the flavour total that changed with it — leaving
    // the parent stale would show a total that disagrees with the sizes
    // directly beneath it until the next reload.
    const paintStockRow = (scope, figures) => {
        if (!figures) return;
        const set = (field, value) => {
            const el = document.getElementById('val-' + field + '-' + scope);
            if (el && value !== undefined) el.textContent = value;
        };
        set('total_stock',  figures.total_stock);
        set('damage_stock', figures.damage_stock);
        set('sold_offline', figures.sold_offline);
        set('sold_online',  figures.sold_online);

        const insEl = document.getElementById('val-in_stock-' + scope);
        if (insEl && figures.in_stock !== undefined) {
            insEl.textContent = figures.in_stock;
            insEl.classList.toggle('is-in',  figures.in_stock > 0);
            insEl.classList.toggle('is-out', figures.in_stock <= 0);
        }
    };

    const body = new URLSearchParams({
        action:      'increment_stock',
        product_id:  stockEditProductId,
        variant_id:  stockEditVariantId,
        add_qty:     addQty,
        damage_qty:  damageQty,
        offline_qty: offlineQty,
    });

    fetch('handlers/stock_handler.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: body.toString(),
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            if (stockEditVariantId) {
                paintStockRow('v' + stockEditVariantId, data);
                paintStockRow('p' + stockEditProductId, data.product);
            } else {
                paintStockRow('p' + stockEditProductId, data);
            }
            closeStockEdit();
        } else {
            msgEl.innerHTML = '<i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> ';
            msgEl.appendChild(document.createTextNode(data.message || 'Failed to save.'));
            msgEl.style.color = '#ef4444';
        }
    })
    .catch(() => { msgEl.innerHTML = '<i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> Network error.'; msgEl.style.color = '#ef4444'; });
}

document.getElementById('stockEditModal')?.addEventListener('click', function(e) {
    if (e.target === this) closeStockEdit();
});

// ── Reprint a till receipt ────────────────────────────────────
// Opens the 80mm receipt page, which prints itself on load because of &auto=1.
//
// It deliberately does NOT mark the order as printed. The shop's print station
// only auto-prints orders whose printed_at is still NULL, so marking it from
// here — a browser that may be a laptop miles from the counter printer — would
// stop the counter ever printing it. A duplicate receipt costs a few
// centimetres of till roll; a missed one costs an order.
function reprintReceipt(orderId, orderCode) {
    var win = window.open(
        'print/receipt.php?id=' + encodeURIComponent(orderId) + '&auto=1',
        'cbReceipt' + orderId,
        'width=420,height=760,menubar=no,toolbar=no,location=no'
    );
    if (!win) {
        cbAlert('Your browser blocked the receipt window for ' + orderCode +
                '. Allow pop-ups for this site, then press the receipt button again.',
                {title: 'Could not open the receipt', tone: 'danger'});
        return;
    }
    win.focus();
}

// ── Delete Order ──────────────────────────────────────────────
async function deleteOrder(orderId, orderCode) {
    if (!await cbConfirm(`Delete order ${orderCode}?\n\nThis cannot be undone. Any stock it used is returned.`, {title:'Delete order?', tone:'danger', okText:'Delete order'})) return;
    fetch('handlers/update_order.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: `action=delete_order&order_id=${orderId}`,
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            // Fade out and remove the main row + detail row
            const mainRow   = document.getElementById('row-'    + orderId);
            const detailRow = document.getElementById('detail-' + orderId);
            [mainRow, detailRow].forEach(el => {
                if (!el) return;
                el.style.transition = 'opacity 0.3s';
                el.style.opacity = '0';
            });
            setTimeout(() => {
                mainRow?.remove();
                detailRow?.remove();
            }, 320);
        } else {
            cbAlert(data.message || 'Unknown error', {title:'Could not delete order', tone:'danger'});
        }
    })
    .catch(err => cbAlert('Could not reach the server: ' + err.message, {title:'Request failed', tone:'danger'}));
}

// ── Sorting for Orders ────────────────────────────────────────
let currentSortCol = 'date';
let currentSortDir = 'desc'; // default is newest first

function toggleSort(col) {
    if (currentSortCol === col) {
        currentSortDir = (currentSortDir === 'desc') ? 'asc' : 'desc';
    } else {
        currentSortCol = col;
        currentSortDir = (col === 'date') ? 'desc' : 'asc';
    }
    
    // Update sort icons
    const icons = ['date', 'payment', 'status'];
    icons.forEach(id => {
        const el = document.getElementById('sort-icon-' + id);
        if (!el) return;
        if (currentSortCol === id) {
            el.className = 'fa-solid ' + (currentSortDir === 'asc' ? 'fa-sort-up' : 'fa-sort-down');
            el.style.opacity = '1';
        } else {
            el.className = 'fa-solid fa-sort';
            el.style.opacity = '0.5';
        }
    });
    
    sortOrders();
}

function sortOrders() {
    const tbody = document.querySelector('#ordersTable tbody');
    if (!tbody) return;
    
    const mainRows = Array.from(tbody.querySelectorAll('.order-row'));
    const pairs = mainRows.map(row => {
        const orderId = row.dataset.id;
        const detailRow = document.getElementById('detail-' + orderId);
        return { main: row, detail: detailRow };
    });
    
    pairs.sort((a, b) => {
        if (currentSortCol === 'date') {
            const dateA = parseInt(a.main.dataset.date) || 0;
            const dateB = parseInt(b.main.dataset.date) || 0;
            return (currentSortDir === 'desc') ? (dateB - dateA) : (dateA - dateB);
        } else if (currentSortCol === 'payment') {
            const payA = a.main.dataset.paymentStatus || 'Unpaid';
            const payB = b.main.dataset.paymentStatus || 'Unpaid';
            const priority = { 'Paid': 1, 'Cash': 2, 'Unpaid': 3 };
            const pA = priority[payA] || 3;
            const pB = priority[payB] || 3;
            if (pA !== pB) {
                return (currentSortDir === 'asc') ? (pA - pB) : (pB - pA);
            }
            // Secondary sort by date
            const dateA = parseInt(a.main.dataset.date) || 0;
            const dateB = parseInt(b.main.dataset.date) || 0;
            return dateB - dateA;
        } else if (currentSortCol === 'status') {
            const stA = a.main.dataset.status || 'Pending';
            const stB = b.main.dataset.status || 'Pending';
            // Priority: Pending=1, Processing=2, Delivered=3, Cancelled=4
            const priority = { 'Pending': 1, 'Processing': 2, 'Delivered': 3, 'Cancelled': 4 };
            const pA = priority[stA] || 5;
            const pB = priority[stB] || 5;
            if (pA !== pB) {
                return (currentSortDir === 'asc') ? (pA - pB) : (pB - pA);
            }
            // Secondary sort by date descending
            const dateA = parseInt(a.main.dataset.date) || 0;
            const dateB = parseInt(b.main.dataset.date) || 0;
            return dateB - dateA;
        }
        return 0;
    });
    
    pairs.forEach(pair => {
        tbody.appendChild(pair.main);
        if (pair.detail) {
            tbody.appendChild(pair.detail);
        }
    });
}

// ── Staff permissions ──────────────────────────────────────
const CBI_STAFF_SECTIONS = <?= json_encode($cbiGrantableSections ?? []) ?>;

function cbiStaffMsg(text, isError) {
    const el = document.getElementById('cbiStaffMsg');
    if (!el) return;
    el.textContent = text;
    el.style.color = isError ? 'var(--color-danger)' : '';
}

function cbiAddStaff() {
    const username = document.getElementById('cbiNewUsername').value.trim();
    const name     = document.getElementById('cbiNewName').value.trim();
    const password = document.getElementById('cbiNewPassword').value;
    if (!username || !name || !password) { cbiStaffMsg('Fill in username, name and password.', true); return; }
    if (password.length < 8) { cbiStaffMsg('Password must be at least 8 characters.', true); return; }

    fetch('handlers/staff_handler.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=create&username=' + encodeURIComponent(username)
            + '&name=' + encodeURIComponent(name) + '&password=' + encodeURIComponent(password),
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            cbiStaffMsg(data.message || 'Could not add that staff member.', true);
        }
    })
    .catch(() => cbiStaffMsg('Network error.', true));
}

function cbiOwnerChangePassword() {
    const msgEl   = document.getElementById('cbiOwnerPwMsg');
    const current = document.getElementById('cbiOwnerCurrentPw').value;
    const pw      = document.getElementById('cbiOwnerNewPw').value;
    const confirm = document.getElementById('cbiOwnerConfirmPw').value;

    msgEl.style.color = 'var(--color-danger)';
    if (!current || !pw) { msgEl.textContent = 'Enter your current and new password.'; return; }
    if (pw.length < 8) { msgEl.textContent = 'New password must be at least 8 characters.'; return; }
    if (pw !== confirm) { msgEl.textContent = 'New password and confirmation do not match.'; return; }

    fetch('handlers/staff_handler.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=owner_change_password'
            + '&current_password=' + encodeURIComponent(current)
            + '&new_password=' + encodeURIComponent(pw),
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            msgEl.textContent = data.message || 'Could not change password.';
        }
    })
    .catch(() => { msgEl.textContent = 'Network error.'; });
}

// These strings go into innerHTML below, so they have to be made safe. Escape
// them rather than delete the characters: the old strip turned the ampersand
// out of "VAT & Accounting" and "Delivery & Offers", leaving the owner looking
// at "VAT  Accounting" with a hole in it. Escaping shows the & and is just as
// safe, because the browser renders the entity as text and never as markup.
function cbiEscHtml(s) {
    return String(s)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

// Backdrop is built by JS when needed, same as askWhoDelivered() above —
// reuses the .cbi-wd-* dialog styling rather than a second copy of it.
function cbiEditStaff(staffId, name, granted, active) {
    const existing = document.getElementById('cbiEditBackdrop');
    if (existing) existing.remove();

    const checks = Object.entries(CBI_STAFF_SECTIONS).map(([key, label]) => `
        <label class="cbi-staff-check">
            <input type="checkbox" name="cbiPerm" value="${key}" ${granted.includes(key) ? 'checked' : ''}>
            ${cbiEscHtml(label)}
        </label>`).join('');

    const wrap = document.createElement('div');
    wrap.id = 'cbiEditBackdrop';
    wrap.className = 'cbi-wd-backdrop';
    wrap.innerHTML = `
        <div class="cbi-wd-box" role="dialog" aria-modal="true" aria-labelledby="cbiEditTitle">
            <h3 id="cbiEditTitle" class="cbi-wd-title"><i class="fa-solid fa-user-shield"></i> ${cbiEscHtml(name)}</h3>
            <p class="cbi-wd-sub">Choose which sections this account can see and edit.</p>

            <div class="cbi-staff-checks">${checks}</div>

            <label class="cbi-wd-label cbi-staff-pw-label" for="cbiEditPassword">New password (leave blank to keep the current one)</label>
            <input type="password" id="cbiEditPassword" class="form-control" minlength="8" autocomplete="new-password">

            <label class="cbi-staff-check cbi-staff-active-row">
                <input type="checkbox" id="cbiEditActive" ${active ? 'checked' : ''}>
                Active (unticking blocks this login immediately)
            </label>

            <div id="cbiEditMsg" class="cbi-wd-msg"></div>

            <div class="cbi-wd-actions">
                <button type="button" class="btn-secondary" onclick="cbiEditClose()">Cancel</button>
                <button type="button" class="btn-primary" onclick="cbiEditSave(${staffId})">
                    <i class="fa-solid fa-check"></i> Save
                </button>
            </div>
        </div>`;
    document.body.appendChild(wrap);

    wrap.addEventListener('click', e => { if (e.target === wrap) cbiEditClose(); });
    document.addEventListener('keydown', cbiEditEsc);
    requestAnimationFrame(() => wrap.classList.add('is-open'));
}

function cbiEditEsc(e) { if (e.key === 'Escape') cbiEditClose(); }

function cbiEditClose() {
    const el = document.getElementById('cbiEditBackdrop');
    if (!el) return;
    el.classList.remove('is-open');
    document.removeEventListener('keydown', cbiEditEsc);
    setTimeout(() => el.remove(), 180);
}

function cbiEditSave(staffId) {
    const msgEl    = document.getElementById('cbiEditMsg');
    const sections = Array.from(document.querySelectorAll('input[name="cbiPerm"]:checked')).map(el => el.value);
    const password = document.getElementById('cbiEditPassword').value;
    const active   = document.getElementById('cbiEditActive').checked;

    if (password && password.length < 8) {
        msgEl.textContent = 'Password must be at least 8 characters.';
        return;
    }

    let body = 'action=update&staff_id=' + staffId
        + '&sections=' + encodeURIComponent(JSON.stringify(sections))
        + '&active=' + (active ? '1' : '0');
    if (password) body += '&password=' + encodeURIComponent(password);

    fetch('handlers/staff_handler.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body,
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            msgEl.textContent = data.message || 'Could not save.';
        }
    })
    .catch(() => { msgEl.textContent = 'Network error.'; });
}
</script>

<script>
// Product colours: the hue comes from the product's name (computed server-side
// in cbProductHue), so the same product is the same colour in the all-time and
// this-month tables — that pairing is the whole point of colouring them.
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-hue]').forEach(function (el) {
        var hue = parseInt(el.getAttribute('data-hue'), 10);
        if (isNaN(hue)) return;
        el.style.backgroundColor = 'hsl(' + hue + ' 62% 55%)';
    });
    document.querySelectorAll('.cbi-prod-bar-fill[data-pct]').forEach(function (el) {
        var pct = parseFloat(el.getAttribute('data-pct'));
        el.style.width = (isNaN(pct) ? 0 : Math.max(0, Math.min(100, pct))) + '%';
    });
});

// Revenue bars: the width is data, not styling, so it rides on data-pct and
// is applied here rather than written into a style attribute in the markup.
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.cbi-rev-bar-fill[data-pct]').forEach(function (el) {
        var pct = parseFloat(el.getAttribute('data-pct'));
        el.style.width = (isNaN(pct) ? 0 : Math.max(0, Math.min(100, pct))) + '%';
    });
});
</script>
</body>
</html>
