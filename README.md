# zenX Inventory Insights v1.0.1

Inventory reporting for Zen Cart — what you have, what it is worth, what is
running low, and what is not moving. Read-only: the report never changes
products, quantities or prices, and it makes no core edits.

## Where it lives

**Reports > zenX Inventory Insights** in admin.
Settings are under **Configuration > zenX Inventory Insights** and on the
report's own Settings tab (same settings either way).

## Tabs

- **Overview** — SKUs, units on hand, retail value on hand, cost value and
  potential margin (with cost-coverage, so missing costs never silently
  inflate margin), low/negative/zero-quantity counts, fulfillment mix where
  the store records shipping tags, and value/units charts by manufacturer
  and category.
- **Products** — the full filtered list with quantity, price, cost, retail
  value, status and an Edit link per product. Paginated.
- **Low / Out** — low stock (quantity above zero, at or under the threshold),
  negative quantity, and zero quantity, one button each.
- **Value** — retail vs cost value, margin, and the 25 most valuable
  in-stock products.
- **Manufacturers / Categories** — SKUs, in-stock SKUs, zero-quantity SKUs,
  units and value grouped by brand and by master category.
- **Movement** — fast movers from recent orders (30/90/180/365 days) with
  daily rate, days of cover and a reorder quantity (lead time + safety days
  at the daily rate, minus on hand), plus dead stock: on hand with no sales
  in the window, most valuable first.
- **Data Health** — counts of products with no image, no model/SKU, no price,
  call-for-price, no manufacturer, no master category, negative quantity,
  no weight, no barcode, and duplicate model values. Each check links to
  the affected products.
- **Settings** — low-stock threshold, reorder lead/safety days, rows per
  page, cost display, and a plain-language guide to the report.

## Row colors

A legend at the top of the report explains the row highlighting in both
light and dark mode: brown/orange means needs attention (low stock,
reorder suggested, or a Data Health issue), red means negative quantity,
and plain means no warning. Highlighted rows also carry a written label
(Low stock, Negative, Reorder or Needs attention), so color is never the
only clue.

## Filters

Status (active/inactive/all), stock state, manufacturer, category, vendor
(where recorded), search by name/model/barcode/ID, and product sort. The
same filters drive every tab and every CSV export. Zero-quantity products
are counted separately from in-stock products, so drop-ship catalogs do not
swamp the numbers.

Units and value on hand exclude virtual/service products (their quantity
is a placeholder) and implausible quantities above the Max Plausible
Quantity setting (default 100,000), which are flagged in Data Health
instead of inflating the totals.

## Optional columns

Cost, vendor, shipping tag, stock location, barcode and ships-from-vendor
columns are detected automatically. On a stock Zen Cart install those
columns simply do not appear; on a store that records them, the report
lights them up with no configuration.

## Export and print

CSV export for products, manufacturers, categories, vendors, movement,
dead stock and data health. Print view hides filters and tabs.

## Requirements

Zen Cart 2.0.0–2.2.3, PHP 8.0 or later (Zen Cart 2.2.x itself requires
PHP 8.2+). Encapsulated plugin: copy the `ZenxInventoryInsights` folder
into `zc_plugins/` and install from Admin > Modules > Plugin Manager.

## Uninstall

Uninstalling from Plugin Manager removes the admin page registration and
the settings. No product or order data is touched — the module creates no
tables of its own.


## v1.0.2 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
