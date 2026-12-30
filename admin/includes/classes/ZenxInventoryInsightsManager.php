<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Inventory Insights — read-only inventory reporting.
 * Optional product columns (cost, vendor, shipping tag, stock location,
 * barcode, ships-from-vendor) are detected at runtime, so the module
 * works on a stock Zen Cart install and lights up the extra columns
 * when a store has them. No JNS values are baked in.
 */
class ZenxInventoryInsightsManager
{
    public static function e($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }

    public static function money($v): string
    {
        $v = (float)$v;
        return ($v < 0 ? '-$' : '$') . number_format(abs($v), 2);
    }

    public static function num($v): string
    {
        $v = (float)$v;
        return number_format($v, (floor($v) === $v ? 0 : 2));
    }

    public static function setting(string $key, string $default = ''): string
    {
        return defined($key) ? (string)constant($key) : $default;
    }

    public static function lowThreshold(): float
    {
        return max(0.0, (float)self::setting('ZENX_INVENTORY_INSIGHTS_LOW_THRESHOLD', '5'));
    }

    /** Quantities above this are treated as data errors: excluded from
     *  units/value totals and flagged in Data Health instead of silently
     *  inflating the report (one bad import can add trillions). */
    public static function maxPlausibleQty(): float
    {
        $v = (float)self::setting('ZENX_INVENTORY_INSIGHTS_MAX_PLAUSIBLE_QTY', '100000');
        return $v > 0 ? $v : 100000.0;
    }

    /** Optional columns present on this store's products table. */
    public static function columns(): array
    {
        static $cols = null;
        if ($cols !== null) return $cols;
        global $db;
        $cols = [];
        $table = defined('TABLE_PRODUCTS') ? TABLE_PRODUCTS : 'products';
        // TABLE_PRODUCTS may carry the DB prefix; information_schema wants the bare name.
        $res = $db->Execute("SELECT COLUMN_NAME FROM information_schema.COLUMNS"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $db->prepare_input($table) . "'");
        while (!$res->EOF) {
            $cols[(string)$res->fields['COLUMN_NAME']] = true;
            $res->MoveNext();
        }
        if (empty($cols)) { // fallback: assume stock columns only
            foreach (['products_id','products_quantity','products_model','products_image','products_price',
                      'products_status','manufacturers_id','master_categories_id','products_weight',
                      'products_date_added','products_last_modified','products_ordered','product_is_call'] as $c) {
                $cols[$c] = true;
            }
        }
        return $cols;
    }

    public static function has(string $col): bool
    {
        $cols = self::columns();
        return !empty($cols[$col]);
    }

    public static function filters(array $get): array
    {
        $status = (string)($get['status'] ?? 'active');
        if (!in_array($status, ['active', 'inactive', 'all'], true)) $status = 'active';
        $stock = (string)($get['stock'] ?? 'all');
        if (!in_array($stock, ['all', 'in', 'low', 'out', 'negative'], true)) $stock = 'all';
        $sort = (string)($get['sort'] ?? 'value_desc');
        if (!in_array($sort, ['value_desc','qty_asc','qty_desc','name','price_desc','price_asc','modified_desc','ordered_desc'], true)) {
            $sort = 'value_desc';
        }
        $issue = (string)($get['issue'] ?? '');
        if (!in_array($issue, ['', 'no_image','no_model','no_price','call','no_manufacturer','no_category','negative','no_weight','no_barcode','duplicate_model','huge_qty'], true)) {
            $issue = '';
        }
        return [
            'status' => $status,
            'stock' => $stock,
            'manufacturer_id' => max(0, (int)($get['manufacturer_id'] ?? 0)),
            'category_id' => max(0, (int)($get['category_id'] ?? 0)),
            'search' => trim((string)($get['search'] ?? '')),
            'vendor' => trim((string)($get['vendor'] ?? '')),
            'sort' => $sort,
            'issue' => $issue,
            'page' => max(1, (int)($get['page'] ?? 1)),
            'window' => in_array((int)($get['window'] ?? 90), [30, 90, 180, 365], true) ? (int)($get['window'] ?? 90) : 90,
        ];
    }

    private static function langId(): int
    {
        return max(1, (int)($_SESSION['languages_id'] ?? 1));
    }

    /** WHERE fragment (without the word WHERE) for product alias p + pd. */
    public static function where(array $f, bool $applyStock = true): string
    {
        global $db;
        $w = ['1=1'];
        if ($f['status'] === 'active') $w[] = 'p.products_status = 1';
        if ($f['status'] === 'inactive') $w[] = 'p.products_status = 0';
        if ($applyStock) {
            $low = self::lowThreshold();
            if ($f['stock'] === 'in') $w[] = 'p.products_quantity > 0';
            if ($f['stock'] === 'low') $w[] = 'p.products_quantity > 0 AND p.products_quantity <= ' . $low;
            if ($f['stock'] === 'out') $w[] = 'p.products_quantity = 0';
            if ($f['stock'] === 'negative') $w[] = 'p.products_quantity < 0';
        }
        if ($f['manufacturer_id'] > 0) $w[] = 'p.manufacturers_id = ' . (int)$f['manufacturer_id'];
        if ($f['category_id'] > 0) $w[] = 'p.master_categories_id = ' . (int)$f['category_id'];
        if ($f['vendor'] !== '' && self::has('vendor')) {
            $w[] = "p.vendor = '" . $db->prepare_input($f['vendor']) . "'";
        }
        if ($f['search'] !== '') {
            $s = $db->prepare_input($f['search']);
            $parts = ["pd.products_name LIKE '%" . $s . "%'", "p.products_model LIKE '%" . $s . "%'"];
            if (self::has('products_barcode')) $parts[] = "p.products_barcode LIKE '%" . $s . "%'";
            if (ctype_digit($f['search'])) $parts[] = 'p.products_id = ' . (int)$f['search'];
            $w[] = '(' . implode(' OR ', $parts) . ')';
        }
        switch ($f['issue']) {
            case 'no_image': $w[] = "(p.products_image IS NULL OR p.products_image = '')"; break;
            case 'no_model': $w[] = "(p.products_model IS NULL OR p.products_model = '')"; break;
            case 'no_price': $w[] = 'p.products_price <= 0'; break;
            case 'call': if (self::has('product_is_call')) $w[] = 'p.product_is_call = 1'; break;
            case 'no_manufacturer': $w[] = '(p.manufacturers_id IS NULL OR p.manufacturers_id = 0)'; break;
            case 'no_category': $w[] = '(p.master_categories_id IS NULL OR p.master_categories_id = 0)'; break;
            case 'negative': $w[] = 'p.products_quantity < 0'; break;
            case 'no_weight': $w[] = '(p.products_weight IS NULL OR p.products_weight <= 0)'; break;
            case 'no_barcode':
                if (self::has('products_barcode')) $w[] = "(p.products_barcode IS NULL OR p.products_barcode = '')";
                break;
            case 'huge_qty': $w[] = 'p.products_quantity > ' . self::maxPlausibleQty(); break;
            case 'duplicate_model':
                $w[] = "p.products_model <> '' AND p.products_model IN (SELECT products_model FROM "
                    . TABLE_PRODUCTS . " WHERE products_model <> '' GROUP BY products_model HAVING COUNT(*) > 1)";
                break;
        }
        return implode(' AND ', $w);
    }

    private static function fromJoin(): string
    {
        return ' FROM ' . TABLE_PRODUCTS . ' p'
            . ' LEFT JOIN ' . TABLE_PRODUCTS_DESCRIPTION . ' pd ON pd.products_id = p.products_id'
            . ' AND pd.language_id = ' . self::langId()
            . ' LEFT JOIN ' . TABLE_MANUFACTURERS . ' m ON m.manufacturers_id = p.manufacturers_id'
            . ' LEFT JOIN ' . TABLE_CATEGORIES_DESCRIPTION . ' cd ON cd.categories_id = p.master_categories_id'
            . ' AND cd.language_id = ' . self::langId();
    }

    /** Quantity that counts as real stock on hand: above zero, plausible,
     *  and not a virtual/service product (placeholder quantities). */
    public static function onHandCond(): string
    {
        $cond = 'p.products_quantity > 0 AND p.products_quantity <= ' . self::maxPlausibleQty();
        if (self::has('products_virtual')) $cond .= ' AND COALESCE(p.products_virtual,0) = 0';
        return $cond;
    }

    private static function costExpr(): string
    {
        return self::has('products_cost') ? 'p.products_cost' : '0';
    }

    public static function overview(array $f): array
    {
        global $db;
        $low = self::lowThreshold();
        $cost = self::costExpr();
        $maxQty = self::maxPlausibleQty();
        $onHand = self::onHandCond();
        $sql = 'SELECT COUNT(*) AS skus,'
            . ' SUM(p.products_status = 1) AS active_skus,'
            . ' SUM(p.products_quantity > 0) AS in_stock_skus,'
            . ' SUM(p.products_quantity = 0) AS zero_skus,'
            . ' SUM(p.products_quantity < 0) AS negative_skus,'
            . ' SUM(p.products_quantity > 0 AND p.products_quantity <= ' . $low . ') AS low_skus,'
            . ' SUM(p.products_quantity > ' . $maxQty . ') AS implausible_skus,'
            . ' COALESCE(SUM(CASE WHEN ' . $onHand . ' THEN p.products_quantity ELSE 0 END),0) AS units_on_hand,'
            . ' COALESCE(SUM(CASE WHEN ' . $onHand . ' THEN p.products_quantity * p.products_price ELSE 0 END),0) AS retail_value,'
            . ' COALESCE(SUM(CASE WHEN ' . $onHand . ' THEN p.products_quantity * ' . $cost . ' ELSE 0 END),0) AS cost_value,'
            . ' SUM(p.products_quantity > 0 AND ' . $cost . ' > 0) AS cost_covered_skus,'
            . ' COALESCE(AVG(p.products_price),0) AS avg_price,'
            . ' COUNT(DISTINCT NULLIF(p.manufacturers_id,0)) AS manufacturers,'
            . ' COUNT(DISTINCT NULLIF(p.master_categories_id,0)) AS categories,'
            . " SUM(p.products_image IS NULL OR p.products_image = '') AS no_image,"
            . " SUM(p.products_model IS NULL OR p.products_model = '') AS no_model,"
            . ' SUM(p.products_price <= 0) AS no_price'
            . (self::has('product_is_call') ? ', SUM(p.product_is_call = 1) AS call_for_price' : ', 0 AS call_for_price')
            . self::fromJoin() . ' WHERE ' . self::where($f, false);
        $res = $db->Execute($sql);
        $row = $res->EOF ? [] : $res->fields;
        foreach (['skus','active_skus','in_stock_skus','zero_skus','negative_skus','low_skus','implausible_skus','units_on_hand',
                  'retail_value','cost_value','cost_covered_skus','avg_price','manufacturers','categories',
                  'no_image','no_model','no_price','call_for_price'] as $k) {
            $row[$k] = (float)($row[$k] ?? 0);
        }
        $row['margin_value'] = $row['retail_value'] - $row['cost_value'];
        $row['cost_coverage_pct'] = $row['in_stock_skus'] > 0
            ? 100.0 * $row['cost_covered_skus'] / $row['in_stock_skus'] : 0.0;
        return $row;
    }

    /** Fulfillment mix, only when the store carries shipping-tag columns. */
    public static function fulfillmentMix(array $f): ?array
    {
        if (!self::has('Shipping') && !self::has('ships_from_vendor')) return null;
        global $db;
        $tag = self::has('Shipping') ? "TRIM(COALESCE(p.Shipping,''))" : "''";
        $flag = self::has('ships_from_vendor') ? 'COALESCE(p.ships_from_vendor,0)' : '0';
        $sql = 'SELECT'
            . " SUM({$tag} = 'Stock' AND p.products_quantity > 0) AS in_stock,"
            . " SUM(NOT ({$tag} = 'Stock' AND p.products_quantity > 0)"
            . "     AND ({$tag} <> '' OR {$flag} = 1)) AS ships_from_vendor,"
            . " SUM({$tag} = '' AND {$flag} <> 1) AS special_order"
            . self::fromJoin() . ' WHERE ' . self::where($f, false);
        $res = $db->Execute($sql);
        if ($res->EOF) return null;
        return [
            'in_stock' => (int)$res->fields['in_stock'],
            'ships_from_vendor' => (int)$res->fields['ships_from_vendor'],
            'special_order' => (int)$res->fields['special_order'],
        ];
    }

    public static function breakdown(array $f, string $by): array
    {
        global $db;
        $cost = self::costExpr();
        if ($by === 'category') {
            $label = "COALESCE(NULLIF(cd.categories_name,''), '(no category)')";
            $group = 'p.master_categories_id, cd.categories_name';
        } elseif ($by === 'vendor' && self::has('vendor')) {
            $label = "COALESCE(NULLIF(p.vendor,''), '(no vendor)')";
            $group = 'p.vendor';
        } else {
            $label = "COALESCE(NULLIF(m.manufacturers_name,''), '(no manufacturer)')";
            $group = 'p.manufacturers_id, m.manufacturers_name';
        }
        $onHand = self::onHandCond();
        $sql = 'SELECT ' . $label . ' AS label, COUNT(*) AS skus,'
            . ' SUM(p.products_quantity > 0) AS in_stock_skus,'
            . ' COALESCE(SUM(CASE WHEN ' . $onHand . ' THEN p.products_quantity ELSE 0 END),0) AS units,'
            . ' COALESCE(SUM(CASE WHEN ' . $onHand . ' THEN p.products_quantity * p.products_price ELSE 0 END),0) AS retail_value,'
            . ' COALESCE(SUM(CASE WHEN ' . $onHand . ' THEN p.products_quantity * ' . $cost . ' ELSE 0 END),0) AS cost_value,'
            . ' SUM(p.products_quantity = 0) AS zero_skus'
            . self::fromJoin() . ' WHERE ' . self::where($f, false)
            . ' GROUP BY ' . $group . ' ORDER BY retail_value DESC, skus DESC LIMIT 200';
        $rows = [];
        $res = $db->Execute($sql);
        while (!$res->EOF) {
            $rows[] = $res->fields;
            $res->MoveNext();
        }
        return $rows;
    }

    private static function productSelect(): string
    {
        $cost = self::has('products_cost') ? 'p.products_cost' : '0 AS products_cost';
        $vendor = self::has('vendor') ? 'p.vendor' : "'' AS vendor";
        $ship = self::has('Shipping') ? 'p.Shipping' : "'' AS Shipping";
        $loc = self::has('products_stock_location') ? 'p.products_stock_location' : "'' AS products_stock_location";
        $barcode = self::has('products_barcode') ? 'p.products_barcode' : "'' AS products_barcode";
        return 'SELECT p.products_id, p.products_model, pd.products_name, p.products_quantity,'
            . ' p.products_price, ' . $cost . ', p.products_status, p.products_image, p.products_weight,'
            . ' p.products_date_added, p.products_last_modified, p.products_ordered,'
            . ' m.manufacturers_name, cd.categories_name, ' . $vendor . ', ' . $ship . ', ' . $loc . ', ' . $barcode . ','
            . ' CASE WHEN ' . self::onHandCond() . ' THEN p.products_quantity * p.products_price ELSE 0 END AS retail_value';
    }

    private static function orderBy(array $f): string
    {
        switch ($f['sort']) {
            case 'qty_asc': return 'p.products_quantity ASC, pd.products_name ASC';
            case 'qty_desc': return 'p.products_quantity DESC, pd.products_name ASC';
            case 'name': return 'pd.products_name ASC';
            case 'price_desc': return 'p.products_price DESC';
            case 'price_asc': return 'p.products_price ASC';
            case 'modified_desc': return 'p.products_last_modified DESC';
            case 'ordered_desc': return 'p.products_ordered DESC';
            default: return 'retail_value DESC, p.products_quantity DESC';
        }
    }

    public static function products(array $f, int $limit, int $offset): array
    {
        global $db;
        $countRes = $db->Execute('SELECT COUNT(*) AS c' . self::fromJoin() . ' WHERE ' . self::where($f));
        $total = $countRes->EOF ? 0 : (int)$countRes->fields['c'];
        $sql = self::productSelect() . self::fromJoin() . ' WHERE ' . self::where($f)
            . ' ORDER BY ' . self::orderBy($f)
            . ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        $rows = [];
        $res = $db->Execute($sql);
        while (!$res->EOF) {
            $rows[] = $res->fields;
            $res->MoveNext();
        }
        return ['total' => $total, 'rows' => $rows];
    }

    /** Sales movement + reorder suggestion + dead stock for the window. */
    public static function movement(array $f, int $limit = 100): array
    {
        global $db;
        $window = (int)$f['window'];
        $lead = max(0, (int)self::setting('ZENX_INVENTORY_INSIGHTS_LEAD_DAYS', '7'));
        $safety = max(0, (int)self::setting('ZENX_INVENTORY_INSIGHTS_SAFETY_DAYS', '7'));
        $sales = '(SELECT op.products_id,'
            . ' SUM(op.products_quantity) AS units_sold,'
            . ' SUM(op.products_quantity * op.final_price) AS revenue,'
            . ' MAX(o.date_purchased) AS last_sold'
            . ' FROM ' . TABLE_ORDERS_PRODUCTS . ' op'
            . ' JOIN ' . TABLE_ORDERS . ' o ON o.orders_id = op.orders_id'
            . ' WHERE o.date_purchased >= DATE_SUB(NOW(), INTERVAL ' . $window . ' DAY)'
            . ' GROUP BY op.products_id) s';
        $base = self::productSelect() . ', COALESCE(s.units_sold,0) AS units_sold,'
            . ' COALESCE(s.revenue,0) AS revenue, s.last_sold'
            . ' FROM ' . TABLE_PRODUCTS . ' p'
            . ' LEFT JOIN ' . TABLE_PRODUCTS_DESCRIPTION . ' pd ON pd.products_id = p.products_id AND pd.language_id = ' . self::langId()
            . ' LEFT JOIN ' . TABLE_MANUFACTURERS . ' m ON m.manufacturers_id = p.manufacturers_id'
            . ' LEFT JOIN ' . TABLE_CATEGORIES_DESCRIPTION . ' cd ON cd.categories_id = p.master_categories_id AND cd.language_id = ' . self::langId()
            . ' LEFT JOIN ' . $sales . ' ON s.products_id = p.products_id'
            . ' WHERE ' . self::where($f, false);

        $fast = [];
        $res = $db->Execute($base . ' AND COALESCE(s.units_sold,0) > 0 ORDER BY s.units_sold DESC LIMIT ' . (int)$limit);
        while (!$res->EOF) { $fast[] = $res->fields; $res->MoveNext(); }

        $dead = [];
        $res = $db->Execute($base . ' AND p.products_quantity > 0 AND COALESCE(s.units_sold,0) = 0'
            . ' ORDER BY retail_value DESC LIMIT ' . (int)$limit);
        while (!$res->EOF) { $dead[] = $res->fields; $res->MoveNext(); }

        foreach ($fast as &$row) {
            $daily = (float)$row['units_sold'] / max(1, $window);
            $need = $daily * ($lead + $safety);
            $row['daily_rate'] = $daily;
            $row['days_cover'] = $daily > 0 ? (float)$row['products_quantity'] / $daily : null;
            $row['reorder_qty'] = max(0, (int)ceil($need - (float)$row['products_quantity']));
        }
        unset($row);
        return ['fast' => $fast, 'dead' => $dead, 'window' => $window, 'lead' => $lead, 'safety' => $safety];
    }

    public static function health(array $f): array
    {
        global $db;
        $checks = [
            'no_image' => ["No image", "(p.products_image IS NULL OR p.products_image = '')"],
            'no_model' => ["No model / SKU", "(p.products_model IS NULL OR p.products_model = '')"],
            'no_price' => ["No price (zero or less)", 'p.products_price <= 0'],
            'no_manufacturer' => ["No manufacturer", '(p.manufacturers_id IS NULL OR p.manufacturers_id = 0)'],
            'no_category' => ["No master category", '(p.master_categories_id IS NULL OR p.master_categories_id = 0)'],
            'negative' => ["Negative quantity", 'p.products_quantity < 0'],
            'no_weight' => ["No weight", '(p.products_weight IS NULL OR p.products_weight <= 0)'],
            'huge_qty' => ["Implausible quantity (over " . self::num(self::maxPlausibleQty()) . ") — excluded from value totals",
                'p.products_quantity > ' . self::maxPlausibleQty()],
        ];
        if (self::has('product_is_call')) $checks['call'] = ["Call for price", 'p.product_is_call = 1'];
        if (self::has('products_barcode')) $checks['no_barcode'] = ["No barcode", "(p.products_barcode IS NULL OR p.products_barcode = '')"];
        $clean = $f;
        $clean['issue'] = '';
        $where = self::where($clean, false);
        $rows = [];
        foreach ($checks as $key => [$label, $cond]) {
            $res = $db->Execute('SELECT COUNT(*) AS c' . self::fromJoin() . ' WHERE ' . $where . ' AND ' . $cond);
            $rows[] = ['issue' => $key, 'label' => $label, 'count' => $res->EOF ? 0 : (int)$res->fields['c']];
        }
        $res = $db->Execute('SELECT COUNT(*) AS c FROM (SELECT products_model FROM ' . TABLE_PRODUCTS
            . " WHERE products_model <> '' GROUP BY products_model HAVING COUNT(*) > 1) d");
        $rows[] = ['issue' => 'duplicate_model', 'label' => 'Duplicate model / SKU values',
                   'count' => $res->EOF ? 0 : (int)$res->fields['c']];
        return $rows;
    }

    public static function manufacturers(): array
    {
        global $db;
        $rows = [];
        $res = $db->Execute('SELECT manufacturers_id, manufacturers_name FROM ' . TABLE_MANUFACTURERS
            . ' ORDER BY manufacturers_name');
        while (!$res->EOF) { $rows[] = $res->fields; $res->MoveNext(); }
        return $rows;
    }

    public static function categories(): array
    {
        global $db;
        $rows = [];
        $res = $db->Execute('SELECT cd.categories_id, cd.categories_name FROM ' . TABLE_CATEGORIES_DESCRIPTION
            . ' cd WHERE cd.language_id = ' . self::langId() . ' ORDER BY cd.categories_name LIMIT 1000');
        while (!$res->EOF) { $rows[] = $res->fields; $res->MoveNext(); }
        return $rows;
    }

    public static function vendors(): array
    {
        if (!self::has('vendor')) return [];
        global $db;
        $rows = [];
        $res = $db->Execute("SELECT DISTINCT vendor FROM " . TABLE_PRODUCTS
            . " WHERE vendor IS NOT NULL AND vendor <> '' ORDER BY vendor LIMIT 500");
        while (!$res->EOF) { $rows[] = (string)$res->fields['vendor']; $res->MoveNext(); }
        return $rows;
    }

    public static function exportRows(string $report, array $f): array
    {
        if ($report === 'manufacturers' || $report === 'categories' || $report === 'vendors') {
            $by = $report === 'categories' ? 'category' : ($report === 'vendors' ? 'vendor' : 'manufacturer');
            return array_map(function ($r) {
                return ['Name' => $r['label'], 'SKUs' => $r['skus'], 'In-stock SKUs' => $r['in_stock_skus'],
                    'Zero-quantity SKUs' => $r['zero_skus'], 'Units on hand' => $r['units'],
                    'Retail value' => number_format((float)$r['retail_value'], 2, '.', ''),
                    'Cost value' => number_format((float)$r['cost_value'], 2, '.', '')];
            }, self::breakdown($f, $by));
        }
        if ($report === 'movement' || $report === 'dead') {
            $m = self::movement($f, 500);
            $src = $report === 'movement' ? $m['fast'] : $m['dead'];
            return array_map(function ($r) use ($m) {
                return ['Model' => $r['products_model'], 'Product' => $r['products_name'],
                    'Manufacturer' => $r['manufacturers_name'], 'Quantity' => $r['products_quantity'],
                    'Units sold (' . $m['window'] . 'd)' => $r['units_sold'],
                    'Revenue' => number_format((float)$r['revenue'], 2, '.', ''),
                    'Last sold' => $r['last_sold'] ?? '',
                    'Reorder qty' => $r['reorder_qty'] ?? ''];
            }, $src);
        }
        if ($report === 'health') {
            return array_map(function ($r) {
                return ['Check' => $r['label'], 'Products affected' => $r['count']];
            }, self::health($f));
        }
        // products / low / overview product list
        $data = self::products($f, 20000, 0);
        return array_map(function ($r) {
            return ['Model' => $r['products_model'], 'Product' => $r['products_name'],
                'Manufacturer' => $r['manufacturers_name'], 'Category' => $r['categories_name'],
                'Vendor' => $r['vendor'], 'Shipping tag' => $r['Shipping'],
                'Stock location' => $r['products_stock_location'], 'Barcode' => $r['products_barcode'],
                'Quantity' => $r['products_quantity'],
                'Price' => number_format((float)$r['products_price'], 2, '.', ''),
                'Cost' => number_format((float)$r['products_cost'], 2, '.', ''),
                'Retail value' => number_format((float)$r['retail_value'], 2, '.', ''),
                'Status' => ((int)$r['products_status'] === 1 ? 'Active' : 'Inactive'),
                'Last modified' => $r['products_last_modified']];
        }, $data['rows']);
    }
}
