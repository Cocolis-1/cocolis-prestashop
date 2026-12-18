<?php
/**
* 2007-2020 PrestaShop
*
* NOTICE OF LICENSE
*
* This source file is subject to the Academic Free License (AFL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/afl-3.0.php
* If you did not receive a copy of the license and are unable to
* obtain it through the world-wide-web, please send an email
* to license@prestashop.com so we can send you a copy immediately.
*
* DISCLAIMER
*
* Do not edit or add to this file if you wish to upgrade PrestaShop to newer
* versions in the future. If you wish to customize PrestaShop for your
* needs please refer to http://www.prestashop.com for more information.
*
*  @author    PrestaShop SA <contact@prestashop.com>
*  @copyright 2007-2020 PrestaShop SA
*  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*/

$sql = array();

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'cocolis` (
    `id_cocolis` int(11) NOT NULL AUTO_INCREMENT,
    PRIMARY KEY  (`id_cocolis`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'cocolis_order_history` (
    `id` int(11) NOT NULL AUTO_INCREMENT, `order_id` INT NOT NULL, `comment` VARCHAR(255) NOT NULL,
    `created_at` DATE NOT NULL, `webhook_params` TEXT,
    PRIMARY KEY  (`id`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

// Quotation (can_match) shown to the customer for a cart: its id and its price are sent back when the ride is created
$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'cocolis_cart` (
    `id` int(11) NOT NULL AUTO_INCREMENT, `hash_cart` VARCHAR(255) NOT NULL, `products` VARCHAR(255) NOT NULL,
    `cost` DOUBLE NULL, `cost_insurance` DOUBLE NULL,
    `id_cart` INT UNSIGNED NULL, `can_match_id` VARCHAR(255) NULL, `can_match_price` INT NULL, `date_upd` DATETIME NULL,
    PRIMARY KEY  (`id`), KEY `hash_cart` (`hash_cart`(32)), KEY `id_cart` (`id_cart`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

// Cocolis ride created for an order
$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'cocolis_order` (
    `id_order` INT UNSIGNED NOT NULL, `id_ride` BIGINT UNSIGNED NOT NULL,
    `can_match_id` VARCHAR(255) NULL, `price` INT NULL, `date_add` DATETIME NOT NULL,
    PRIMARY KEY  (`id_order`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

foreach ($sql as $query) {
    if (Db::getInstance()->execute($query) == false) {
        return false;
    }
}

// The cocolis_cart table of the versions before 1.5.0 is kept when the module is uninstalled,
// and is upgraded here: this file is also run by upgrade/upgrade-1.5.0.php.
$columns = array();
$rows = Db::getInstance()->executeS('SHOW COLUMNS FROM `' . _DB_PREFIX_ . 'cocolis_cart`', true, false);
foreach (is_array($rows) ? $rows : array() as $row) {
    $columns[] = $row['Field'];
}

$indexes = array();
$rows = Db::getInstance()->executeS('SHOW INDEX FROM `' . _DB_PREFIX_ . 'cocolis_cart`', true, false);
foreach (is_array($rows) ? $rows : array() as $row) {
    $indexes[] = $row['Key_name'];
}

$changes = array();
$new_columns = array(
    'id_cart' => 'INT UNSIGNED NULL',
    'can_match_id' => 'VARCHAR(255) NULL',
    'can_match_price' => 'INT NULL',
    'date_upd' => 'DATETIME NULL',
);
foreach ($new_columns as $column => $definition) {
    if (!in_array($column, $columns)) {
        $changes[] = 'ADD COLUMN `' . $column . '` ' . $definition;
    }
}
if (!in_array('hash_cart', $indexes)) {
    $changes[] = 'ADD KEY `hash_cart` (`hash_cart`(32))';
}
if (!in_array('id_cart', $indexes)) {
    $changes[] = 'ADD KEY `id_cart` (`id_cart`)';
}

if (!empty($changes)
    && Db::getInstance()->execute('ALTER TABLE `' . _DB_PREFIX_ . 'cocolis_cart` ' . implode(', ', $changes)) == false) {
    return false;
}
