<?php
return [
    'pluginVersion' => 'v1.0.2',
    'pluginName' => 'zenX Inventory Insights',
    'pluginDescription' => 'Inventory reporting for Zen Cart: overview of SKUs, units and retail/cost value on hand with cost-coverage, low-stock and negative-quantity lists, value by manufacturer and category, sales movement with days-of-cover and reorder quantities, dead stock, and a data-health check (missing image/model/price/manufacturer/category/weight/barcode and duplicate models). Filters for status, stock state, manufacturer, category, vendor and search, CSV export of every report, and print view. Optional cost, vendor, shipping-tag, stock-location and barcode columns are detected automatically, so it works on a stock install. Read-only; no core edits.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v200', 'v201', 'v210', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.0.2 2026-12-30: direct-access guards on plugin PHP files (typing a plugin file URL now shows Illegal Access instead of a server error). v1.0.1 2026-12-23: added a row-color legend and written Low stock / Negative / Reorder / Needs attention labels so highlighted rows explain themselves in light and dark mode. v1.0.0 2026-12-23: initial release.',
    'github_repo' => '',
    'pluginGroups' => [],
    'removesOldVersions' => true,
];
