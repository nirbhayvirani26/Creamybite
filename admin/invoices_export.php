<?php
/**
 * Invoices as a CSV that opens in Excel: exactly the rows the Invoices tab is
 * showing (its search + All/Paid/Unpaid), sent as a list of ids by POST so a
 * long list never hits a URL length limit.
 */
require_once __DIR__ . '/_guard.php';
require_once __DIR__ . '/_permissions.php';
adminRequire('invoices');
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrfCheck(false)) {
    http_response_code(400);
    exit('Open the Invoices page and use its Export button.');
}
$ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))), fn($i) => $i > 0)));
if (!$ids) {
    http_response_code(400);
    exit('No invoices to export.');
}

$in = implode(',', array_fill(0, count($ids), '?'));
$st = $pdo->prepare(
    "SELECT i.*, (i.total - i.amount_paid) AS balance_due, o.order_code, r.name AS rep_name
       FROM invoices i
  LEFT JOIN orders o     ON o.id = i.order_id
  LEFT JOIN sales_reps r ON r.id = i.sales_rep_id
      WHERE i.id IN ($in)
   ORDER BY i.issue_date DESC, i.id DESC");
$st->execute($ids);

// Customer names and notes are typed by people; a cell starting = + - @ would
// run as a formula in Excel. A leading apostrophe makes it plain text.
$safe = static function ($v): string {
    $v = (string)$v;
    return ($v !== '' && str_contains("=+-@\t\r", $v[0])) ? "'" . $v : $v;
};
$money = static fn($v) => number_format((float)$v, 2, '.', '');
$statusLabel = ['draft' => 'Draft', 'sent' => 'Unpaid', 'part_paid' => 'Part paid', 'paid' => 'Paid', 'void' => 'Void'];

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="creamybite-invoices-' . date('Y-m-d') . '.csv"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // BOM so Excel opens £ and accents correctly
// Escape pinned to '' — PHP 8.4 deprecates the default and would write the notice into the file.
$put = static fn(array $row) => fputcsv($out, $row, ',', '"', '');

$put(['Invoice', 'Issue date', 'Due date', 'Customer', 'From order', 'Sales rep', 'Status',
      'Subtotal', 'Discount', 'Delivery', 'VAT', 'Total', 'Paid', 'Balance due']);
foreach ($st as $iv) {
    $void = $iv['status'] === 'void';
    $put([
        $safe($iv['invoice_number']),
        $iv['issue_date'],
        $iv['due_date'] ?? '',
        $safe(str_replace(["\r", "\n"], ' ', $iv['to_name'])),
        $safe($iv['order_code'] ?? ''),
        $safe($iv['rep_name'] ?? ''),
        $statusLabel[$iv['status']] ?? $iv['status'],
        $money($iv['subtotal']),
        $money($iv['discount']),
        $money($iv['delivery']),
        $money($iv['vat_amount']),
        $money($iv['total']),
        $money($iv['amount_paid']),
        $money($void ? 0 : $iv['balance_due']),   // a cancelled invoice owes nothing, as on screen
    ]);
}
