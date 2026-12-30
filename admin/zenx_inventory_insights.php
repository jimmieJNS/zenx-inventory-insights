<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * zenX Inventory Insights — admin.
 * Read-only inventory report: overview, products, low/out, value,
 * manufacturers, categories, movement/reorder, data health, CSV
 * export and print. Original code; no core edits.
 */
require 'includes/application_top.php';
require_once __DIR__ . '/includes/classes/ZenxInventoryInsightsManager.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

function zii_e($v) { return ZenxInventoryInsightsManager::e($v); }
function zii_m($v) { return ZenxInventoryInsightsManager::money($v); }
function zii_n($v) { return ZenxInventoryInsightsManager::num($v); }

$f = ZenxInventoryInsightsManager::filters($_GET);
$tab = (string)($_GET['tab'] ?? 'overview');
$tabs = ['overview' => 'Overview', 'products' => 'Products', 'low' => 'Low / Out',
    'value' => 'Value', 'manufacturers' => 'Manufacturers', 'categories' => 'Categories',
    'movement' => 'Movement', 'health' => 'Data Health', 'settings' => 'Settings'];
if (!isset($tabs[$tab])) $tab = 'overview';
$perPage = max(10, min(200, (int)ZenxInventoryInsightsManager::setting('ZENX_INVENTORY_INSIGHTS_ROWS_PER_PAGE', '50')));
$showCost = ZenxInventoryInsightsManager::setting('ZENX_INVENTORY_INSIGHTS_SHOW_COST', 'true') === 'true'
    && ZenxInventoryInsightsManager::has('products_cost');

function zii_query(array $f, array $extra = []): string
{
    $q = ['status' => $f['status'], 'stock' => $f['stock'],
        'manufacturer_id' => $f['manufacturer_id'], 'category_id' => $f['category_id'],
        'search' => $f['search'], 'vendor' => $f['vendor'], 'sort' => $f['sort'],
        'issue' => $f['issue'], 'window' => $f['window']];
    return http_build_query(array_merge($q, $extra));
}

if (($_GET['action'] ?? '') === 'export') {
    $report = (string)($_GET['report'] ?? 'products');
    if (!in_array($report, ['products','manufacturers','categories','vendors','movement','dead','health'], true)) {
        $report = 'products';
    }
    $rows = ZenxInventoryInsightsManager::exportRows($report, $f);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="zenx-inventory-' . $report . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    if (!empty($rows)) {
        fputcsv($out, array_keys($rows[0]));
        foreach ($rows as $row) fputcsv($out, $row);
    } else {
        fputcsv($out, ['no rows']);
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'settings') {
    if (empty($_POST['securityToken']) || !isset($_SESSION['securityToken'])
        || $_POST['securityToken'] !== $_SESSION['securityToken']) {
        $messageStack->add_session('Security token mismatch', 'error');
    } else {
        $save = function (string $key, string $val) {
            global $db;
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='"
                . zen_db_input($val) . "', last_modified=NOW() WHERE configuration_key='" . $key . "'");
        };
        $save('ZENX_INVENTORY_INSIGHTS_ENABLED', (($_POST['ZENX_INVENTORY_INSIGHTS_ENABLED'] ?? '') === 'true') ? 'true' : 'false');
        $save('ZENX_INVENTORY_INSIGHTS_SHOW_COST', (($_POST['ZENX_INVENTORY_INSIGHTS_SHOW_COST'] ?? '') === 'true') ? 'true' : 'false');
        $save('ZENX_INVENTORY_INSIGHTS_LOW_THRESHOLD', (string)max(0, (float)($_POST['ZENX_INVENTORY_INSIGHTS_LOW_THRESHOLD'] ?? 5)));
        $save('ZENX_INVENTORY_INSIGHTS_LEAD_DAYS', (string)max(0, min(365, (int)($_POST['ZENX_INVENTORY_INSIGHTS_LEAD_DAYS'] ?? 7))));
        $save('ZENX_INVENTORY_INSIGHTS_SAFETY_DAYS', (string)max(0, min(365, (int)($_POST['ZENX_INVENTORY_INSIGHTS_SAFETY_DAYS'] ?? 7))));
        $save('ZENX_INVENTORY_INSIGHTS_MAX_PLAUSIBLE_QTY', (string)max(1, (float)($_POST['ZENX_INVENTORY_INSIGHTS_MAX_PLAUSIBLE_QTY'] ?? 100000)));
        $save('ZENX_INVENTORY_INSIGHTS_ROWS_PER_PAGE', (string)max(10, min(200, (int)($_POST['ZENX_INVENTORY_INSIGHTS_ROWS_PER_PAGE'] ?? 50))));
        $messageStack->add_session('zenX Inventory Insights settings saved', 'success');
    }
    zen_redirect(zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, 'tab=settings'));
}

function zii_bars(string $title, array $rows, string $labelKey, string $valueKey, bool $money = true, int $limit = 10): string
{
    $rows = array_slice(array_values($rows), 0, $limit);
    if (empty($rows)) return '';
    $max = 1.0;
    foreach ($rows as $r) $max = max($max, abs((float)$r[$valueKey]));
    $out = '<div class="zii-chart"><div class="zii-chart-title">' . zii_e($title) . '</div>';
    foreach ($rows as $r) {
        $v = (float)$r[$valueKey];
        $pct = min(100.0, 100.0 * abs($v) / $max);
        $out .= '<div class="zii-chart-row"><div class="zii-chart-label" title="' . zii_e($r[$labelKey]) . '">'
            . zii_e($r[$labelKey]) . '</div><div class="zii-chart-track"><div class="zii-chart-fill" style="width:'
            . round($pct, 2) . '%"></div></div><div class="zii-chart-value">'
            . zii_e($money ? zii_m($v) : zii_n($v)) . '</div></div>';
    }
    return $out . '</div>';
}

function zii_product_table(array $rows, bool $showCost): string
{
    if (empty($rows)) return '<p class="zii-note">No products match these filters.</p>';
    $hasVendor = ZenxInventoryInsightsManager::has('vendor');
    $hasLoc = ZenxInventoryInsightsManager::has('products_stock_location');
    $out = '<div class="zii-tablewrap"><table class="zii"><thead><tr>'
        . '<th>Model</th><th>Product</th><th>Manufacturer</th><th>Category</th>'
        . ($hasVendor ? '<th>Vendor</th>' : '') . ($hasLoc ? '<th>Location</th>' : '')
        . '<th>Qty</th><th>Price</th>' . ($showCost ? '<th>Cost</th>' : '')
        . '<th>Retail value</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $qty = (float)$r['products_quantity'];
        $isLow = $qty > 0 && $qty <= ZenxInventoryInsightsManager::lowThreshold();
        $cls = $qty < 0 ? ' class="bad"' : ($isLow ? ' class="low"' : '');
        $qtyFlag = $qty < 0 ? '<span class="zii-row-flag bad">Negative</span>'
            : ($isLow ? '<span class="zii-row-flag">Low stock</span>' : '');
        $out .= '<tr' . $cls . '><td>' . zii_e($r['products_model']) . '</td>'
            . '<td class="left">' . zii_e($r['products_name']) . '</td>'
            . '<td class="left">' . zii_e($r['manufacturers_name'] ?? '') . '</td>'
            . '<td class="left">' . zii_e($r['categories_name'] ?? '') . '</td>'
            . ($hasVendor ? '<td class="left">' . zii_e($r['vendor']) . '</td>' : '')
            . ($hasLoc ? '<td class="left">' . zii_e($r['products_stock_location']) . '</td>' : '')
            . '<td>' . zii_n($qty) . $qtyFlag . '</td><td>' . zii_m($r['products_price']) . '</td>'
            . ($showCost ? '<td>' . ((float)$r['products_cost'] > 0 ? zii_m($r['products_cost']) : '—') . '</td>' : '')
            . '<td>' . zii_m($r['retail_value']) . '</td>'
            . '<td>' . ((int)$r['products_status'] === 1 ? 'Active' : 'Inactive') . '</td>'
            . '<td><a href="' . zen_href_link('product', 'pID=' . (int)$r['products_id'] . '&action=new_product') . '">Edit</a></td></tr>';
    }
    return $out . '</tbody></table></div>';
}

function zii_breakdown_table(array $rows, bool $showCost): string
{
    if (empty($rows)) return '<p class="zii-note">Nothing to show for these filters.</p>';
    $out = '<div class="zii-tablewrap"><table class="zii"><thead><tr><th>Name</th><th>SKUs</th>'
        . '<th>In-stock SKUs</th><th>Zero-qty SKUs</th><th>Units on hand</th><th>Retail value</th>'
        . ($showCost ? '<th>Cost value</th><th>Margin</th>' : '') . '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $out .= '<tr><td class="left">' . zii_e($r['label']) . '</td><td>' . zii_n($r['skus']) . '</td>'
            . '<td>' . zii_n($r['in_stock_skus']) . '</td><td>' . zii_n($r['zero_skus']) . '</td>'
            . '<td>' . zii_n($r['units']) . '</td><td>' . zii_m($r['retail_value']) . '</td>'
            . ($showCost ? '<td>' . zii_m($r['cost_value']) . '</td><td>'
                . zii_m((float)$r['retail_value'] - (float)$r['cost_value']) . '</td>' : '')
            . '</tr>';
    }
    return $out . '</tbody></table></div>';
}

$overview = ZenxInventoryInsightsManager::overview($f);
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zii-admin{color:#212529}
.zii-admin h1{margin-bottom:4px}
.zii-version{display:inline-block;padding:1px 9px;border-radius:10px;background:#e8eef5;color:#1b3a5c;font-size:13px;font-weight:700;vertical-align:6px;margin-left:8px}
.zii-subtitle{color:#555;font-size:14px;margin:0 0 12px}
.zii-badge{display:inline-block;padding:1px 9px;border-radius:10px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;vertical-align:2px;margin-left:8px}
.zii-badge-low{background:#fde8d7;color:#8a4b00}
.zii-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:12px 0;padding:10px;background:#fff;border:1px solid #dbe4ef;border-radius:10px}
.zii-tabs a{display:inline-block;padding:9px 15px;border:1px solid #b9c9dc;border-radius:8px;text-decoration:none;font-size:15px;font-weight:600;color:#1b3a5c;background:#fff}
.zii-tabs a:hover{background:#e8eef5;color:#1b3a5c;text-decoration:none}
.zii-tabs a.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
.zii-section{border:1px solid #dbe4ef;border-radius:10px;background:#fff;color:#212529;padding:14px 16px;margin:0 0 14px}
.zii-section>h2{font-size:18px;font-weight:700;margin:0 0 4px;color:#212529}
.zii-section-help{color:#64748b;font-size:13px;margin:0 0 12px}
.zii-row{display:grid;grid-template-columns:minmax(220px,340px) 1fr;gap:8px 22px;padding:11px 0;border-bottom:1px solid #e8eef5;align-items:start}
.zii-row:last-child{border-bottom:0}
.zii-row-label label{margin:6px 0 2px;font-weight:600;color:#212529}
.zii-help{display:block;color:#64748b;font-size:13px}
.zii-row-field input,.zii-row-field select{padding:7px;font-size:14px;background:#fff;color:#212529;border:1px solid #999;border-radius:4px;color-scheme:light;max-width:420px;width:100%}
.zii-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:12px}
.zii-btn{display:inline-block;padding:8px 14px;border:1px solid #b9c9dc;border-radius:8px;background:#fff;color:#1b3a5c;font-weight:600;text-decoration:none;cursor:pointer;font-size:14px}
.zii-btn:hover{background:#e8eef5;color:#1b3a5c;text-decoration:none}
.zii-btn.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
.zii-cards{display:flex;flex-wrap:wrap;gap:10px;margin-bottom:14px}
.zii-card{border:1px solid #dbe4ef;border-radius:10px;padding:12px 16px;min-width:160px;flex:1 1 160px;background:#fff;color:#212529}
.zii-card .v{font-size:24px;font-weight:700;color:#212529}.zii-card .k{font-size:13px;color:#555}
.zii-card.warn .v{color:#b45309}.zii-card.bad .v{color:#b00020}
.zii-tablewrap{overflow-x:auto}
table.zii{border-collapse:collapse;width:100%;margin-bottom:8px;background:#fff;color:#212529}
table.zii th,table.zii td{border:1px solid #ddd;padding:7px 9px;text-align:right;font-size:14px;color:#212529;background:transparent}
table.zii th{background:#eef2f7;color:#212529}
table.zii td.left,table.zii th:first-child{text-align:left}
tr.low td{background:#fff3e0}tr.bad td{background:#fde8e8}
.zii-note{color:#555;font-size:13px;margin:8px 0}
.zii-legend{display:flex;flex-wrap:wrap;gap:8px 18px;align-items:center;border:1px solid #dbe4ef;border-radius:10px;background:#fff;color:#212529;padding:10px 14px;margin:0 0 14px;font-size:13px}
.zii-legend strong{font-size:13px}
.zii-legend-item{display:inline-flex;gap:7px;align-items:center}
.zii-swatch{display:inline-block;width:24px;height:14px;border:1px solid #999;border-radius:3px;background:#fff;vertical-align:-2px}
.zii-swatch-low{background:#fff3e0}.zii-swatch-bad{background:#fde8e8}
.zii-row-flag{display:inline-block;margin-left:6px;padding:1px 7px;border-radius:9px;background:#fde8d7;color:#8a4b00;font-size:11px;font-weight:700;white-space:nowrap}
.zii-row-flag.bad{background:#fde8e8;color:#8b1a1a}
.zii-chart{border:1px solid #dbe4ef;border-radius:10px;background:#fff;color:#212529;padding:14px 16px;margin:0 0 14px}
.zii-chart-title{font-size:16px;font-weight:700;margin-bottom:10px;color:#212529}
.zii-chart-row{display:flex;gap:12px;align-items:center;margin:7px 0}
.zii-chart-label{flex:0 0 230px;max-width:230px;font-size:13px;line-height:1.25;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.zii-chart-track{flex:1;height:15px;background:#eef1ee;border-radius:3px;overflow:hidden}
.zii-chart-fill{height:100%;min-width:2px;border-radius:3px;background:#1f6f43}
.zii-chart-value{flex:0 0 130px;font-size:13px;font-weight:600;text-align:right}
.zii-pager{display:flex;gap:8px;align-items:center;margin:10px 0;flex-wrap:wrap}
@media(max-width:760px){.zii-chart-label{flex-basis:118px;max-width:118px}.zii-chart-value{flex-basis:96px;font-size:12px}}
@media(max-width:700px){.zii-row{grid-template-columns:1fr;gap:2px}.zii-section{padding:12px 10px}}
body.zenx-admin-skin.zenx-dark .zii-admin,body.zenx-dark .zii-admin{color:#e8eef6}
body.zenx-dark .zii-version,body.zenx-dark .zii-badge{background:#2c3846;color:#c7d5e4}
body.zenx-dark .zii-badge-low{background:#4a3520;color:#fbbf24}
body.zenx-dark .zii-subtitle,body.zenx-dark .zii-note{color:#b6c2d2}
body.zenx-dark .zii-tabs{background:#1e242e;border-color:#333c48}
body.zenx-dark .zii-tabs a{background:#232b36;color:#e8eef6;border-color:#3a4452}
body.zenx-dark .zii-tabs a:hover{background:#2c3846;color:#fff}
body.zenx-dark .zii-tabs a.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
body.zenx-dark .zii-section{background:#232b36;border-color:#333c48;color:#e8eef6}
body.zenx-dark .zii-section>h2,body.zenx-dark .zii-row-label label,body.zenx-dark .zii-chart-title{color:#f2f6fb}
body.zenx-dark .zii-section-help,body.zenx-dark .zii-help{color:#9aa7b5}
body.zenx-dark .zii-row{border-color:#333c48}
body.zenx-dark .zii-row-field input,body.zenx-dark .zii-row-field select{background:#232b36;color:#f1f5f9;border-color:#3a4452;color-scheme:dark}
body.zenx-dark .zii-btn{background:#2c3846;color:#e6edf5;border-color:#46566b}
body.zenx-dark .zii-btn:hover{background:#37465a;color:#fff}
body.zenx-dark .zii-btn.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
body.zenx-dark .zii-card{background:#1e242e;color:#e8eef6;border-color:#333c48}
body.zenx-dark .zii-card .v{color:#f2f6fb}
body.zenx-dark .zii-card .k{color:#9aa7b5}
body.zenx-dark .zii-card.warn .v{color:#fbbf24}
body.zenx-dark .zii-card.bad .v{color:#ff7b72}
body.zenx-dark table.zii{background:#1e242e;color:#e8eef6}
body.zenx-dark table.zii th{background:#2a333f;color:#f2f6fb;border-color:#333c48}
body.zenx-dark table.zii td{color:#e8eef6;border-color:#333c48}
body.zenx-dark tr.low td{background:#4a3520}
body.zenx-dark tr.bad td{background:#4a2020}
body.zenx-dark .zii-legend{background:#1e242e;border-color:#333c48;color:#e8eef6}
body.zenx-dark .zii-swatch{background:#1e242e;border-color:#64748b}
body.zenx-dark .zii-swatch-low{background:#4a3520}
body.zenx-dark .zii-swatch-bad{background:#4a2020}
body.zenx-dark .zii-row-flag{background:#4a3520;color:#fbbf24}
body.zenx-dark .zii-row-flag.bad{background:#4a2020;color:#ff9b94}
body.zenx-dark .zii-chart{background:#1e242e;color:#e8eef6;border-color:#333c48}
body.zenx-dark .zii-chart-track{background:#2a333f}
@media print{.zii-tabs,.zii-noprint{display:none}
body.zenx-dark .zii-card,body.zenx-dark .zii-chart,body.zenx-dark table.zii,body.zenx-dark .zii-section{background:#fff;color:#212529}
body.zenx-dark .zii-card .v,body.zenx-dark .zii-chart-title,body.zenx-dark .zii-section>h2{color:#212529}
body.zenx-dark table.zii th{background:#eee;color:#212529}
body.zenx-dark table.zii td{color:#212529}
body.zenx-dark .zii-note,body.zenx-dark .zii-subtitle{color:#555}
body.zenx-dark .zii-legend{background:#fff;color:#212529}
body.zenx-dark .zii-swatch{background:#fff}body.zenx-dark .zii-swatch-low{background:#fff3e0}body.zenx-dark .zii-swatch-bad{background:#fde8e8}}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zii-admin">
<h1>zenX Inventory Insights<span class="zii-version">v1.0.2</span></h1>
<p class="zii-subtitle">What you have, what it is worth, what is running low, and what is not moving —
every tab uses the same filters below.<span class="zii-badge"><?php echo zii_e($tabs[$tab]); ?></span><?php
if ($overview['low_skus'] > 0) echo '<span class="zii-badge zii-badge-low">' . zii_n($overview['low_skus']) . ' low</span>';
if ($overview['negative_skus'] > 0) echo '<span class="zii-badge zii-badge-low">' . zii_n($overview['negative_skus']) . ' negative</span>';
if ($overview['implausible_skus'] > 0) echo '<span class="zii-badge zii-badge-low">' . zii_n($overview['implausible_skus']) . ' implausible qty</span>';
?></p>
<nav class="zii-tabs" aria-label="Inventory report tabs">
<?php foreach ($tabs as $key => $label): ?>
<a class="<?php echo $key === $tab ? 'on' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>
   href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['tab' => $key])); ?>"><?php echo zii_e($label); ?></a>
<?php endforeach; ?>
</nav>
<div class="zii-legend" aria-label="Row color legend">
  <strong>Row colors:</strong>
  <span class="zii-legend-item"><span class="zii-swatch zii-swatch-low" aria-hidden="true"></span>
    <span><strong>Brown / orange = needs attention</strong> — low stock (quantity 1–<?php echo zii_n(ZenxInventoryInsightsManager::lowThreshold()); ?>), reorder suggested, or a Data Health issue.</span></span>
  <span class="zii-legend-item"><span class="zii-swatch zii-swatch-bad" aria-hidden="true"></span>
    <span><strong>Red = negative quantity.</strong></span></span>
  <span class="zii-legend-item"><span class="zii-swatch" aria-hidden="true"></span>
    <span><strong>Plain = no warning.</strong></span></span>
</div>

<?php if ($tab !== 'settings'): ?>
<form class="zii-section zii-noprint" method="get" action="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS); ?>">
<h2>Report filters</h2>
<p class="zii-section-help">Narrow the report, then press <strong>Run report</strong>. The same filters
drive every tab and the CSV exports. Zero-quantity products are counted separately from in-stock
products, so drop-ship catalogs do not swamp the numbers.</p>
<input type="hidden" name="cmd" value="zenx_inventory_insights">
<input type="hidden" name="tab" value="<?php echo zii_e($tab); ?>">
<div class="zii-row">
  <div class="zii-row-label"><label for="zii-search">Search</label>
    <span class="zii-help">Product name, model / SKU<?php echo ZenxInventoryInsightsManager::has('products_barcode') ? ', barcode' : ''; ?> or product ID.</span></div>
  <div class="zii-row-field"><input type="search" name="search" id="zii-search" value="<?php echo zii_e($f['search']); ?>"></div>
</div>
<div class="zii-row">
  <div class="zii-row-label"><label for="zii-status">Product status</label>
    <span class="zii-help">Active products only, inactive only, or everything.</span></div>
  <div class="zii-row-field"><select name="status" id="zii-status">
<?php foreach (['active' => 'Active only', 'inactive' => 'Inactive only', 'all' => 'All products'] as $k => $label): ?>
<option value="<?php echo $k; ?>"<?php echo $f['status'] === $k ? ' selected' : ''; ?>><?php echo $label; ?></option>
<?php endforeach; ?></select></div>
</div>
<div class="zii-row">
  <div class="zii-row-label"><label for="zii-stock">Stock state</label>
    <span class="zii-help">Low means quantity above zero and at or under the low threshold
    (<?php echo zii_n(ZenxInventoryInsightsManager::lowThreshold()); ?>, set in Settings).</span></div>
  <div class="zii-row-field"><select name="stock" id="zii-stock">
<?php foreach (['all' => 'All stock states', 'in' => 'In stock (qty above 0)', 'low' => 'Low stock',
    'out' => 'Zero quantity', 'negative' => 'Negative quantity'] as $k => $label): ?>
<option value="<?php echo $k; ?>"<?php echo $f['stock'] === $k ? ' selected' : ''; ?>><?php echo $label; ?></option>
<?php endforeach; ?></select></div>
</div>
<div class="zii-row">
  <div class="zii-row-label"><label for="zii-mfr">Manufacturer</label>
    <span class="zii-help">Limit the report to one manufacturer / brand.</span></div>
  <div class="zii-row-field"><select name="manufacturer_id" id="zii-mfr">
<option value="0">All manufacturers</option>
<?php foreach (ZenxInventoryInsightsManager::manufacturers() as $m): ?>
<option value="<?php echo (int)$m['manufacturers_id']; ?>"<?php echo $f['manufacturer_id'] === (int)$m['manufacturers_id'] ? ' selected' : ''; ?>><?php echo zii_e($m['manufacturers_name']); ?></option>
<?php endforeach; ?></select></div>
</div>
<div class="zii-row">
  <div class="zii-row-label"><label for="zii-cat">Category</label>
    <span class="zii-help">Matches the product's master category.</span></div>
  <div class="zii-row-field"><select name="category_id" id="zii-cat">
<option value="0">All categories</option>
<?php foreach (ZenxInventoryInsightsManager::categories() as $c): ?>
<option value="<?php echo (int)$c['categories_id']; ?>"<?php echo $f['category_id'] === (int)$c['categories_id'] ? ' selected' : ''; ?>><?php echo zii_e($c['categories_name']); ?></option>
<?php endforeach; ?></select></div>
</div>
<?php $vendors = ZenxInventoryInsightsManager::vendors(); if (!empty($vendors)): ?>
<div class="zii-row">
  <div class="zii-row-label"><label for="zii-vendor">Vendor / supplier</label>
    <span class="zii-help">The supplier the product is bought from, where the store records one.</span></div>
  <div class="zii-row-field"><select name="vendor" id="zii-vendor">
<option value="">All vendors</option>
<?php foreach ($vendors as $v): ?>
<option value="<?php echo zii_e($v); ?>"<?php echo $f['vendor'] === $v ? ' selected' : ''; ?>><?php echo zii_e($v); ?></option>
<?php endforeach; ?></select></div>
</div>
<?php endif; ?>
<div class="zii-row">
  <div class="zii-row-label"><label for="zii-sort">Sort products by</label>
    <span class="zii-help">Order of the Products and Low / Out lists.</span></div>
  <div class="zii-row-field"><select name="sort" id="zii-sort">
<?php foreach (['value_desc' => 'Retail value, high to low', 'qty_asc' => 'Quantity, low to high',
    'qty_desc' => 'Quantity, high to low', 'name' => 'Product name', 'price_desc' => 'Price, high to low',
    'price_asc' => 'Price, low to high', 'modified_desc' => 'Last modified, newest first',
    'ordered_desc' => 'Times ordered, most first'] as $k => $label): ?>
<option value="<?php echo $k; ?>"<?php echo $f['sort'] === $k ? ' selected' : ''; ?>><?php echo $label; ?></option>
<?php endforeach; ?></select></div>
</div>
<div class="zii-actions">
  <button type="submit" class="zii-btn on">Run report</button>
  <a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, 'tab=' . $tab); ?>">Clear filters</a>
  <a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['action' => 'export', 'report' => 'products'])); ?>">Products CSV</a>
  <button type="button" class="zii-btn" onclick="window.print()">Print</button>
</div>
</form>
<?php endif; ?>

<?php if ($tab === 'overview'): ?>
<?php $mix = ZenxInventoryInsightsManager::fulfillmentMix($f); ?>
<div class="zii-cards">
  <div class="zii-card"><div class="v"><?php echo zii_n($overview['skus']); ?></div><div class="k">SKUs in report (<?php echo zii_n($overview['active_skus']); ?> active)</div></div>
  <div class="zii-card"><div class="v"><?php echo zii_n($overview['units_on_hand']); ?></div><div class="k">Units on hand across <?php echo zii_n($overview['in_stock_skus']); ?> in-stock SKUs</div></div>
  <div class="zii-card"><div class="v"><?php echo zii_m($overview['retail_value']); ?></div><div class="k">Retail value on hand</div></div>
<?php if ($showCost): ?>
  <div class="zii-card"><div class="v"><?php echo zii_m($overview['cost_value']); ?></div><div class="k">Cost value on hand (<?php echo number_format($overview['cost_coverage_pct'], 0); ?>% of in-stock SKUs have a cost)</div></div>
  <div class="zii-card"><div class="v"><?php echo zii_m($overview['margin_value']); ?></div><div class="k">Potential margin on hand</div></div>
<?php endif; ?>
  <div class="zii-card warn"><div class="v"><?php echo zii_n($overview['low_skus']); ?></div><div class="k">Low-stock SKUs (qty 1–<?php echo zii_n(ZenxInventoryInsightsManager::lowThreshold()); ?>)</div></div>
  <div class="zii-card<?php echo $overview['negative_skus'] > 0 ? ' bad' : ''; ?>"><div class="v"><?php echo zii_n($overview['negative_skus']); ?></div><div class="k">Negative-quantity SKUs</div></div>
  <div class="zii-card"><div class="v"><?php echo zii_n($overview['zero_skus']); ?></div><div class="k">Zero-quantity SKUs</div></div>
<?php if ($overview['implausible_skus'] > 0): ?>
  <div class="zii-card bad"><div class="v"><?php echo zii_n($overview['implausible_skus']); ?></div><div class="k">Implausible-quantity SKUs (over <?php echo zii_n(ZenxInventoryInsightsManager::maxPlausibleQty()); ?>) — excluded from units/value above, see Data Health</div></div>
<?php endif; ?>
  <div class="zii-card"><div class="v"><?php echo zii_n($overview['manufacturers']); ?></div><div class="k">Manufacturers · <?php echo zii_n($overview['categories']); ?> master categories</div></div>
  <div class="zii-card"><div class="v"><?php echo zii_m($overview['avg_price']); ?></div><div class="k">Average product price</div></div>
</div>
<?php if ($mix !== null): ?>
<div class="zii-section">
<h2>How these products are fulfilled</h2>
<p class="zii-section-help">From the store's shipping tags: stocked here, shipped from the vendor,
or special order. Zero quantity on a vendor-shipped product is normal — it is not out of stock.</p>
<div class="zii-cards">
  <div class="zii-card"><div class="v"><?php echo zii_n($mix['in_stock']); ?></div><div class="k">In stock here</div></div>
  <div class="zii-card"><div class="v"><?php echo zii_n($mix['ships_from_vendor']); ?></div><div class="k">Ships from vendor</div></div>
  <div class="zii-card"><div class="v"><?php echo zii_n($mix['special_order']); ?></div><div class="k">Special order / no tag</div></div>
</div>
</div>
<?php endif; ?>
<?php
$mfrRows = ZenxInventoryInsightsManager::breakdown($f, 'manufacturer');
echo zii_bars('Retail value on hand by manufacturer (top 10)', $mfrRows, 'label', 'retail_value');
echo zii_bars('Units on hand by manufacturer (top 10)', $mfrRows, 'label', 'units', false);
$catRows = ZenxInventoryInsightsManager::breakdown($f, 'category');
echo zii_bars('Retail value on hand by category (top 10)', $catRows, 'label', 'retail_value');
?>
<div class="zii-section">
<h2>Needs attention</h2>
<p class="zii-section-help">Quick counts from the same filters. Open Data Health for the full list,
or click a count to see those products.</p>
<div class="zii-actions">
<?php foreach (['low' => $overview['low_skus'] . ' low stock', 'negative' => $overview['negative_skus'] . ' negative quantity'] as $stock => $label): ?>
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['tab' => 'products', 'stock' => $stock, 'sort' => 'qty_asc'])); ?>"><?php echo zii_e($label); ?></a>
<?php endforeach; ?>
<?php foreach (['no_image' => $overview['no_image'] . ' no image', 'no_model' => $overview['no_model'] . ' no model',
    'no_price' => $overview['no_price'] . ' no price'] as $issue => $label): ?>
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['tab' => 'products', 'issue' => $issue])); ?>"><?php echo zii_e($label); ?></a>
<?php endforeach; ?>
<?php if ($overview['call_for_price'] > 0): ?>
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['tab' => 'products', 'issue' => 'call'])); ?>"><?php echo zii_n($overview['call_for_price']); ?> call for price</a>
<?php endif; ?>
</div>
</div>

<?php elseif ($tab === 'products' || $tab === 'low'): ?>
<?php
$listFilters = $f;
if ($tab === 'low' && $f['stock'] === 'all') {
    $listFilters['stock'] = 'low';
    $listFilters['sort'] = 'qty_asc';
}
$offset = ($f['page'] - 1) * $perPage;
$data = ZenxInventoryInsightsManager::products($listFilters, $perPage, $offset);
$pages = max(1, (int)ceil($data['total'] / $perPage));
?>
<div class="zii-section">
<h2><?php echo $tab === 'low' ? 'Low / out of stock' : 'Products'; ?>
<span class="zii-badge"><?php echo zii_n($data['total']); ?> products</span></h2>
<p class="zii-section-help"><?php echo $tab === 'low'
    ? 'Low means quantity above zero and at or under the threshold in Settings. Use the buttons to switch to negative or zero quantity.'
    : 'Every product matching the filters, with quantity, price and retail value on hand. Edit opens the product.'; ?></p>
<?php if ($tab === 'low'): ?>
<div class="zii-actions" style="margin:0 0 12px">
<?php foreach (['low' => 'Low stock', 'negative' => 'Negative quantity', 'out' => 'Zero quantity', 'in' => 'In stock'] as $stock => $label): ?>
<a class="zii-btn<?php echo $listFilters['stock'] === $stock ? ' on' : ''; ?>"
   href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['tab' => 'low', 'stock' => $stock, 'sort' => 'qty_asc'])); ?>"><?php echo $label; ?></a>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php echo zii_product_table($data['rows'], $showCost); ?>
<div class="zii-pager zii-noprint">
<?php if ($f['page'] > 1): ?>
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($listFilters, ['tab' => $tab, 'page' => $f['page'] - 1])); ?>">← Previous</a>
<?php endif; ?>
<span>Page <?php echo zii_n($f['page']); ?> of <?php echo zii_n($pages); ?></span>
<?php if ($f['page'] < $pages): ?>
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($listFilters, ['tab' => $tab, 'page' => $f['page'] + 1])); ?>">Next →</a>
<?php endif; ?>
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($listFilters, ['action' => 'export', 'report' => 'products'])); ?>">Export this list (CSV)</a>
</div>
</div>

<?php elseif ($tab === 'value'): ?>
<div class="zii-cards">
  <div class="zii-card"><div class="v"><?php echo zii_m($overview['retail_value']); ?></div><div class="k">Retail value on hand (qty above 0)</div></div>
<?php if ($showCost): ?>
  <div class="zii-card"><div class="v"><?php echo zii_m($overview['cost_value']); ?></div><div class="k">Cost value on hand</div></div>
  <div class="zii-card"><div class="v"><?php echo zii_m($overview['margin_value']); ?></div><div class="k">Potential margin<?php echo $overview['retail_value'] > 0 ? ' (' . number_format(100 * $overview['margin_value'] / $overview['retail_value'], 1) . '% of retail)' : ''; ?></div></div>
  <div class="zii-card"><div class="v"><?php echo number_format($overview['cost_coverage_pct'], 0); ?>%</div><div class="k">In-stock SKUs with a cost recorded — margin is only as complete as the costs</div></div>
<?php else: ?>
  <div class="zii-card"><div class="v">—</div><div class="k">No product cost column on this store (or cost display is off in Settings), so cost value and margin are not shown</div></div>
<?php endif; ?>
  <div class="zii-card"><div class="v"><?php echo zii_n($overview['units_on_hand']); ?></div><div class="k">Units on hand</div></div>
</div>
<?php
$topValue = ZenxInventoryInsightsManager::products(array_merge($f, ['stock' => 'in', 'sort' => 'value_desc']), 25, 0);
$mfrRows = ZenxInventoryInsightsManager::breakdown($f, 'manufacturer');
echo zii_bars('Retail value by manufacturer (top 10)', $mfrRows, 'label', 'retail_value');
if ($showCost) echo zii_bars('Cost value by manufacturer (top 10)', $mfrRows, 'label', 'cost_value');
?>
<div class="zii-section">
<h2>Most valuable stock on hand</h2>
<p class="zii-section-help">Top 25 in-stock products by retail value (quantity × price).</p>
<?php echo zii_product_table($topValue['rows'], $showCost); ?>
</div>

<?php elseif ($tab === 'manufacturers' || $tab === 'categories'): ?>
<?php
$by = $tab === 'categories' ? 'category' : 'manufacturer';
$rows = ZenxInventoryInsightsManager::breakdown($f, $by);
echo zii_bars('Retail value on hand by ' . ($tab === 'categories' ? 'category' : 'manufacturer') . ' (top 10)', $rows, 'label', 'retail_value');
echo zii_bars('SKUs by ' . ($tab === 'categories' ? 'category' : 'manufacturer') . ' (top 10)', $rows, 'label', 'skus', false);
?>
<div class="zii-section">
<h2><?php echo $tab === 'categories' ? 'Categories' : 'Manufacturers'; ?>
<span class="zii-badge"><?php echo zii_n(count($rows)); ?> shown</span></h2>
<p class="zii-section-help"><?php echo $tab === 'categories'
    ? 'Grouped by each product\'s master category.'
    : 'Grouped by manufacturer / brand.'; ?> Sorted by retail value on hand.</p>
<?php echo zii_breakdown_table($rows, $showCost); ?>
<div class="zii-actions zii-noprint">
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['action' => 'export', 'report' => $tab])); ?>">Export CSV</a>
<?php if (ZenxInventoryInsightsManager::has('vendor')): ?>
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['action' => 'export', 'report' => 'vendors'])); ?>">Vendor / supplier CSV</a>
<?php endif; ?>
</div>
</div>

<?php elseif ($tab === 'movement'): ?>
<?php $m = ZenxInventoryInsightsManager::movement($f, 100); ?>
<div class="zii-section">
<h2>Movement window</h2>
<p class="zii-section-help">Sales are read from orders in the window you pick. Reorder quantity
covers lead time (<?php echo zii_n($m['lead']); ?> days) plus safety stock
(<?php echo zii_n($m['safety']); ?> days) at the recent daily rate, minus what is on hand.
Change lead/safety days in Settings.</p>
<div class="zii-actions" style="margin-top:0">
<?php foreach ([30, 90, 180, 365] as $w): ?>
<a class="zii-btn<?php echo $f['window'] === $w ? ' on' : ''; ?>"
   href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['tab' => 'movement', 'window' => $w])); ?>">Last <?php echo $w; ?> days</a>
<?php endforeach; ?>
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['action' => 'export', 'report' => 'movement'])); ?>">Movement CSV</a>
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['action' => 'export', 'report' => 'dead'])); ?>">Dead stock CSV</a>
</div>
</div>
<div class="zii-section">
<h2>Fast movers — reorder check</h2>
<p class="zii-section-help">Best sellers in the last <?php echo zii_n($m['window']); ?> days.
Days of cover is quantity on hand divided by the daily sales rate.</p>
<?php if (empty($m['fast'])): ?>
<p class="zii-note">No sales in this window for the current filters.</p>
<?php else: ?>
<div class="zii-tablewrap"><table class="zii"><thead><tr><th>Model</th><th>Product</th><th>Qty on hand</th>
<th>Units sold</th><th>Revenue</th><th>Per day</th><th>Days of cover</th><th>Reorder qty</th><th>Last sold</th><th></th></tr></thead><tbody>
<?php foreach ($m['fast'] as $r): ?>
<tr<?php echo (int)$r['reorder_qty'] > 0 ? ' class="low"' : ''; ?>>
<td><?php echo zii_e($r['products_model']); ?></td>
<td class="left"><?php echo zii_e($r['products_name']); ?></td>
<td><?php echo zii_n($r['products_quantity']); ?></td>
<td><?php echo zii_n($r['units_sold']); ?></td>
<td><?php echo zii_m($r['revenue']); ?></td>
<td><?php echo number_format((float)$r['daily_rate'], 2); ?></td>
<td><?php echo $r['days_cover'] === null ? '—' : number_format((float)$r['days_cover'], 0); ?></td>
<td><?php echo zii_n($r['reorder_qty']); ?><?php if ((int)$r['reorder_qty'] > 0): ?><span class="zii-row-flag">Reorder</span><?php endif; ?></td>
<td><?php echo zii_e(substr((string)($r['last_sold'] ?? ''), 0, 10)); ?></td>
<td><a href="<?php echo zen_href_link('product', 'pID=' . (int)$r['products_id'] . '&action=new_product'); ?>">Edit</a></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div>
<div class="zii-section">
<h2>Dead stock — on hand, not sold in <?php echo zii_n($m['window']); ?> days</h2>
<p class="zii-section-help">Quantity above zero with no sales in the window, most valuable first.
This is money sitting on the shelf.</p>
<?php echo zii_product_table($m['dead'], $showCost); ?>
</div>

<?php elseif ($tab === 'health'): ?>
<?php $health = ZenxInventoryInsightsManager::health($f); ?>
<div class="zii-section">
<h2>Data health</h2>
<p class="zii-section-help">Catalog gaps that make inventory (and the storefront) harder to trust.
Click a check to see those products. Nothing here changes any product — this report is read-only.</p>
<div class="zii-tablewrap"><table class="zii"><thead><tr><th>Check</th><th>Products affected</th><th></th></tr></thead><tbody>
<?php foreach ($health as $r): ?>
<tr<?php echo $r['count'] > 0 ? ' class="low"' : ''; ?>>
<td class="left"><?php echo zii_e($r['label']); ?></td>
<td><?php echo zii_n($r['count']); ?><?php if ($r['count'] > 0): ?><span class="zii-row-flag">Needs attention</span><?php endif; ?></td>
<td><?php if ($r['count'] > 0): ?><a href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['tab' => 'products', 'issue' => $r['issue']])); ?>">View products</a><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<div class="zii-actions zii-noprint">
<a class="zii-btn" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, zii_query($f, ['action' => 'export', 'report' => 'health'])); ?>">Export CSV</a>
</div>
</div>

<?php elseif ($tab === 'settings'): ?>
<form class="zii-section" method="post"
      action="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_INSIGHTS, 'tab=settings&action=settings'); ?>">
<h2>Settings</h2>
<p class="zii-section-help">These also live under Configuration &gt; zenX Inventory Insights.
Saving here updates the same settings.</p>
<input type="hidden" name="securityToken" value="<?php echo zii_e($_SESSION['securityToken'] ?? ''); ?>">
<?php
$boolRow = function (string $key, string $label, string $help, string $default) {
    $val = ZenxInventoryInsightsManager::setting($key, $default);
    echo '<div class="zii-row"><div class="zii-row-label"><label for="' . $key . '">' . zii_e($label) . '</label>'
        . '<span class="zii-help">' . zii_e($help) . '</span></div>'
        . '<div class="zii-row-field"><select name="' . $key . '" id="' . $key . '">'
        . '<option value="true"' . ($val === 'true' ? ' selected' : '') . '>Yes</option>'
        . '<option value="false"' . ($val !== 'true' ? ' selected' : '') . '>No</option>'
        . '</select></div></div>';
};
$numRow = function (string $key, string $label, string $help, string $default, string $step = '1') {
    $val = ZenxInventoryInsightsManager::setting($key, $default);
    echo '<div class="zii-row"><div class="zii-row-label"><label for="' . $key . '">' . zii_e($label) . '</label>'
        . '<span class="zii-help">' . zii_e($help) . '</span></div>'
        . '<div class="zii-row-field"><input type="number" min="0" step="' . $step . '" name="' . $key
        . '" id="' . $key . '" value="' . zii_e($val) . '"></div></div>';
};
$boolRow('ZENX_INVENTORY_INSIGHTS_ENABLED', 'Inventory Insights enabled',
    'Turn the report on or off. The menu link stays either way.', 'true');
$numRow('ZENX_INVENTORY_INSIGHTS_LOW_THRESHOLD', 'Low-stock threshold',
    'Quantity above zero and at or under this number counts as low stock.', '5', 'any');
$numRow('ZENX_INVENTORY_INSIGHTS_LEAD_DAYS', 'Reorder lead time (days)',
    'How long a reorder takes to arrive. Used by the Movement reorder quantity.', '7');
$numRow('ZENX_INVENTORY_INSIGHTS_SAFETY_DAYS', 'Safety stock (days)',
    'Extra days of cover to keep on hand, added to lead time in the reorder quantity.', '7');
$numRow('ZENX_INVENTORY_INSIGHTS_MAX_PLAUSIBLE_QTY', 'Max plausible quantity',
    'Quantities above this are treated as data errors: excluded from units/value totals and flagged in Data Health.', '100000', 'any');
$numRow('ZENX_INVENTORY_INSIGHTS_ROWS_PER_PAGE', 'Products per page',
    'Rows shown per page on Products and Low / Out (10–200).', '50');
$boolRow('ZENX_INVENTORY_INSIGHTS_SHOW_COST', 'Show cost value and margin',
    'Only applies when the store records a product cost. Turn off to hide cost columns.', 'true');
?>
<div class="zii-actions">
  <button type="submit" class="zii-btn on">Save settings</button>
</div>
</form>
<div class="zii-section">
<h2>How to read this report</h2>
<p class="zii-section-help" style="font-size:14px">
<strong>Overview</strong> is the headline: units and value on hand, low/negative counts, and how
products are fulfilled where the store records shipping tags.<br>
<strong>Products</strong> is the full filtered list with an Edit link per product.<br>
<strong>Low / Out</strong> is the reorder shelf-check: low, negative and zero quantity.<br>
<strong>Value</strong> is retail vs cost value and the most valuable stock on hand.<br>
<strong>Manufacturers / Categories</strong> break SKUs, units and value down by brand and category.<br>
<strong>Movement</strong> uses recent orders for fast movers, days of cover, a reorder quantity,
and dead stock that has not sold in the window.<br>
<strong>Data Health</strong> lists catalog gaps (no image, no model, no price, duplicates and more)
with a link to the affected products.<br>
<strong>Row colors:</strong> brown/orange means needs attention (low stock, reorder suggested, or
a Data Health issue), red means negative quantity, and plain means no warning. The same meaning is
also written on the row, so color is never the only clue.<br>
Every tab respects the filters at the top, exports to CSV, and prints cleanly. The report never
changes products, quantities or prices.</p>
</div>
<?php endif; ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
