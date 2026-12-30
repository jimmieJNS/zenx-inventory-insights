<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Inventory Insights installer (v1.0.1).
 * Creates Configuration > zenX Inventory Insights settings and the
 * Reports > zenX Inventory Insights admin page. No tables: reporting
 * is read-only. Uninstall deregisters the page and settings.
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** ScriptedInstallHelpers (addConfigurationKey/deleteConfigurationKeys)
     *  arrived in Zen Cart 2.0.1; on 2.0.0 do the same work directly. */
    private function zenxAddConfigurationKey(string $key, array $properties): void
    {
        if (method_exists($this, 'addConfigurationKey')) {
            $this->addConfigurationKey($key, $properties);
            return;
        }
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration';
        $exists = $db->Execute("SELECT configuration_id FROM " . $configTable
            . " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        if (!$exists->EOF) return;
        $data = ['configuration_key' => $key, 'date_added' => 'now()'];
        foreach (['configuration_title', 'configuration_value', 'configuration_description',
                  'configuration_group_id', 'sort_order', 'use_function', 'set_function',
                  'val_function'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform($configTable, $data);
    }

    /** addConfigurationGroup() arrived in Zen Cart 2.0.1 with a
     *  (string $title, array $properties) signature; the array-only form
     *  arrived in 2.1.0. On 2.0.0 insert directly (existing group with
     *  the same title is reused, matching 2.1+ behaviour). */
    private function zenxAddConfigurationGroup(array $properties): int
    {
        if (method_exists($this, 'addConfigurationGroup')) {
            $params = (new ReflectionMethod($this, 'addConfigurationGroup'))->getParameters();
            $type = !empty($params) ? $params[0]->getType() : null;
            if ($type instanceof ReflectionNamedType && $type->getName() === 'string') {
                // Zen Cart 2.0.1's addConfigurationGroup() fatals in its
                // sort_order fix-up when no sort_order is supplied, so
                // pass a placeholder and then set sort_order to the new
                // group id, matching 2.1+ behaviour.
                $placeholder = empty($properties['sort_order']);
                if ($placeholder) $properties['sort_order'] = 9999;
                $groupId = (int)$this->addConfigurationGroup(
                    (string)($properties['configuration_group_title'] ?? ''), $properties);
                if ($placeholder && $groupId > 0) {
                    global $db;
                    $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP
                        : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration_group';
                    $db->Execute("UPDATE " . $groupTable . " SET sort_order = " . $groupId
                        . " WHERE configuration_group_id = " . $groupId);
                }
                return $groupId;
            }
            return (int)$this->addConfigurationGroup($properties);
        }
        global $db;
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration_group';
        $title = (string)($properties['configuration_group_title'] ?? '');
        $exists = $db->Execute("SELECT configuration_group_id FROM " . $groupTable
            . " WHERE configuration_group_title = '" . $db->prepare_input($title) . "' LIMIT 1");
        if (!$exists->EOF) return (int)$exists->fields['configuration_group_id'];
        $data = [];
        foreach (['configuration_group_title', 'configuration_group_description',
                  'sort_order', 'visible'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform($groupTable, $data);
        $insertId = (int)$db->insert_ID();
        if (empty($data['sort_order']) && $insertId > 0) {
            $db->Execute("UPDATE " . $groupTable . " SET sort_order = " . $insertId
                . " WHERE configuration_group_id = " . $insertId);
        }
        return $insertId;
    }
    private function installSettings(): void
    {
        $groupId = $this->zenxAddConfigurationGroup([
            'configuration_group_title' => 'zenX Inventory Insights',
            'configuration_group_description' => 'Inventory report settings',
            'visible' => 1,
        ]);
        $bool = "zen_cfg_select_option(['true', 'false'], ";
        $settings = [
            'ZENX_INVENTORY_INSIGHTS_ENABLED' => ['Inventory Insights Enabled', 'true', 'Enable zenX Inventory Insights.', $bool],
            'ZENX_INVENTORY_INSIGHTS_LOW_THRESHOLD' => ['Low-Stock Threshold', '5',
                'Quantity above zero and at or under this number counts as low stock.', null],
            'ZENX_INVENTORY_INSIGHTS_LEAD_DAYS' => ['Reorder Lead Time (days)', '7',
                'How long a reorder takes to arrive. Used by the Movement reorder quantity.', null],
            'ZENX_INVENTORY_INSIGHTS_SAFETY_DAYS' => ['Safety Stock (days)', '7',
                'Extra days of cover to keep on hand, added to lead time in the reorder quantity.', null],
            'ZENX_INVENTORY_INSIGHTS_MAX_PLAUSIBLE_QTY' => ['Max Plausible Quantity', '100000',
                'Quantities above this are treated as data errors: excluded from units/value totals and flagged in Data Health.', null],
            'ZENX_INVENTORY_INSIGHTS_ROWS_PER_PAGE' => ['Products Per Page', '50',
                'Rows shown per page on Products and Low / Out (10-200).', null],
            'ZENX_INVENTORY_INSIGHTS_SHOW_COST' => ['Show Cost Value and Margin', 'true',
                'Show cost value and margin when the store records a product cost.', $bool],
        ];
        $sort = 1;
        foreach ($settings as $key => [$title, $default, $description, $setFunction]) {
            $properties = [
                'configuration_title' => $title,
                'configuration_value' => $default,
                'configuration_description' => $description,
                'configuration_group_id' => $groupId,
                'sort_order' => $sort++,
            ];
            if ($setFunction !== null) $properties['set_function'] = $setFunction;
            $this->zenxAddConfigurationKey($key, $properties);
        }
    }

    private function registerAdminPage(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('zenxInventoryInsights')) {
                zen_register_admin_page('zenxInventoryInsights', 'BOX_ZENX_INVENTORY_INSIGHTS', 'FILENAME_ZENX_INVENTORY_INSIGHTS', '', 'reports', 'Y', 32);
            }
        } else {
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('zenxInventoryInsights','BOX_ZENX_INVENTORY_INSIGHTS','FILENAME_ZENX_INVENTORY_INSIGHTS','','reports','Y',32)");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (1, 'zenxInventoryInsights')");
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (2, 'zenxInventoryInsights')");
    }

    protected function executeInstall()
    {
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['zenxInventoryInsights']);
        } else {
            $db->Execute("DELETE FROM " . $p . "admin_pages WHERE page_key = 'zenxInventoryInsights'");
        }
        $db->Execute("DELETE FROM " . $p . "admin_pages_to_profiles WHERE page_key = 'zenxInventoryInsights'");
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP : $p . 'configuration_group';
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'ZENX_INVENTORY_INSIGHTS_%'");
        $db->Execute("DELETE FROM " . $groupTable . " WHERE configuration_group_title = 'zenX Inventory Insights'");
        parent::executeUninstall();
    }
}
