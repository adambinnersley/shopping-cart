<?php

namespace ShoppingCart;

use DBAL\Database;
use DBAL\Modifiers\Modifier;
use Configuration\Config;
use ShoppingCart\Modifiers\Cost;

/**
 * Discount codes for the store basket
 *
 * A voucher takes either a percentage (`percent`) or a fixed amount (`amount`)
 * off the basket. With `selected_products` empty it applies to every product;
 * with a list of product IDs it applies only to those lines, and a fixed
 * amount is never more than those lines cost. `expire` NULL never expires,
 * `allowed` 0 is unlimited use, and `times_used` counts paid orders.
 *
 * The basket keeps the code in its `voucher` column and Basket::updateTotals()
 * works the discount out from it on every recalculation, so a code that has
 * expired, been switched off or used up stops giving a discount.
 *
 * `selected_products` is written as a JSON list of product IDs; the serialized
 * [product_id => 1] arrays of earlier versions are still read.
 *
 * findVoucher() and codeInUse() are the places to override for a store that
 * scopes codes, for example to one site of several sharing the tables.
 */
class Voucher
{
    const CODE_MAX_LENGTH = 20;

    protected $db;
    protected $product;
    public $config;

    public $decimals;

    /**
     * Constructor
     * @param Database $db This should be an instance of the database class
     * @param Config $config This should be an instance of the Config class
     * @param object|false $product This should be an instance of the Product class
     */
    public function __construct(Database $db, Config $config, $product = false)
    {
        $this->db = $db;
        $this->config = $config;
        $this->product = $product;
        $this->decimals = Currency::getCurrencyDecimals($this->config->currency);
    }

    /**
     * Codes are stored and compared in upper case: letters, numbers, - and _ only
     * @param mixed $code
     * @return string
     */
    public static function normaliseCode($code)
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (is_string($code) ? trim($code) : '')));
    }

    /**
     * Product IDs from a stored selected_products value; an empty array means every product
     * @param mixed $stored A JSON list, a serialized [product_id => 1] array, or an array of either shape
     * @return int[]
     */
    public static function decodeProducts($stored)
    {
        if (is_array($stored)) {
            $ids = (array_values($stored) === $stored ? $stored : array_keys($stored));
        } elseif (is_string($stored) && trim($stored) !== '') {
            $decoded = json_decode($stored, true);
            if (!is_array($decoded)) {
                $decoded = @unserialize($stored, ['allowed_classes' => false]);
                $decoded = (is_array($decoded) ? array_keys($decoded) : []);
            }
            $ids = $decoded;
        } else {
            $ids = [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        sort($ids);
        return $ids;
    }

    /**
     * Whether a voucher gives a percentage (true) or a fixed amount (false)
     * @param array $voucher
     * @return boolean
     */
    public static function isPercent(array $voucher)
    {
        return floatval(isset($voucher['percent']) ? $voucher['percent'] : 0) > 0;
    }

    /**
     * Work out the discount a voucher gives on the basket lines
     *
     * Each line is ['product_id', 'quantity', 'price' (per item, as charged)].
     * The discount is shared across the eligible lines in proportion to their
     * value, so the tax on each line can be worked out on what is actually paid.
     * @param array $voucher A voucher row
     * @param array $lines The basket lines, keyed however the caller likes
     * @param int $decimals
     * @param float|null $cap The most the discount may be, or null for no limit
     * @return array ['discount' => float, 'eligible' => float, 'lines' => [line key => discount on that line]]
     */
    public static function calculate(array $voucher, array $lines, $decimals = 2, $cap = null)
    {
        $products = self::decodeProducts(isset($voucher['selected_products']) ? $voucher['selected_products'] : null);
        $eligible = [];
        $eligibleTotal = 0;
        foreach ($lines as $key => $line) {
            if (empty($products) || in_array(intval($line['product_id']), $products, true)) {
                $eligible[$key] = floatval($line['price']) * intval($line['quantity']);
                $eligibleTotal += $eligible[$key];
            }
        }
        $result = ['discount' => 0.0, 'eligible' => round($eligibleTotal, $decimals), 'lines' => []];
        if ($eligibleTotal <= 0) {
            return $result;
        }
        if (self::isPercent($voucher)) {
            $discount = $eligibleTotal * min(floatval($voucher['percent']), 100) / 100;
        } else {
            $discount = min(max(floatval(isset($voucher['amount']) ? $voucher['amount'] : 0), 0), $eligibleTotal);
        }
        if ($cap !== null) {
            $discount = min($discount, max(floatval($cap), 0));
        }
        $discount = round($discount, $decimals);
        if ($discount <= 0) {
            return $result;
        }
        // The last line takes the rounding remainder so the shares add up to the discount.
        $remaining = $discount;
        $keys = array_keys($eligible);
        $last = end($keys);
        foreach ($eligible as $key => $value) {
            $share = ($key === $last ? $remaining : round($discount * ($value / $eligibleTotal), $decimals));
            $result['lines'][$key] = $share;
            $remaining = round($remaining - $share, $decimals);
        }
        $result['discount'] = $discount;
        return $result;
    }

    /**
     * Every voucher with its product IDs decoded and its status
     * @param array $where Optional where fields
     * @return array Each row has `selected_products` (int[]) and `status` (see unavailableReason())
     */
    public function listVouchers(array $where = [])
    {
        $vouchers = $this->db->selectAll($this->config->table_voucher, $where, '*', ['voucher_id' => 'DESC'], 0, false);
        if (!is_array($vouchers)) {
            return [];
        }
        foreach ($vouchers as $i => $voucher) {
            $vouchers[$i]['selected_products'] = self::decodeProducts($voucher['selected_products']);
            $vouchers[$i]['status'] = $this->unavailableReason($vouchers[$i]);
        }
        return $vouchers;
    }

    /**
     * A voucher row with its product IDs decoded, or false
     * @param array $where
     * @param boolean $active Only return a voucher that can be used right now
     * @return array|false
     */
    protected function getVoucher($where, $active = true)
    {
        $voucher = $this->db->select($this->config->table_voucher, $where, '*', [], false);
        if (!is_array($voucher)) {
            return false;
        }
        $voucher['selected_products'] = self::decodeProducts($voucher['selected_products']);
        if ($active === true && $this->unavailableReason($voucher) !== false) {
            return false;
        }
        return $voucher;
    }

    /**
     * Gets voucher information based on a given unique ID
     * @param int $voucher_id This should be the unique voucher ID given in the database
     * @param boolean $active If you only want a voucher that can be used right now set to true
     * @return array|false
     */
    public function getVoucherByID($voucher_id, $active = true)
    {
        return $this->getVoucher(['voucher_id' => intval($voucher_id)], $active);
    }

    /**
     * Gets voucher information based on the voucher's code
     * @param string $code The code, in any case
     * @param boolean $active If you only want a voucher that can be used right now set to true
     * @return array|false
     */
    public function getVoucherByCode($code, $active = true)
    {
        $code = self::normaliseCode($code);
        if ($code === '') {
            return false;
        }
        return $this->getVoucher(['code' => $code], $active);
    }

    /**
     * The voucher a code means for a given order
     *
     * The basket calls this rather than getVoucherByCode(), so a store whose
     * codes depend on the order (which site it was placed on, say) overrides
     * only this.
     * @param string $code The code, in any case
     * @param array $order The order (basket) row
     * @param boolean $active If you only want a voucher that can be used right now set to true
     * @return array|false
     */
    public function findVoucher($code, array $order = [], $active = true)
    {
        return $this->getVoucherByCode($code, $active);
    }

    /**
     * Why a voucher cannot be used right now, or false when it can
     * @param array $voucher
     * @return string|false 'disabled', 'expired', 'used' or false
     */
    public function unavailableReason(array $voucher)
    {
        if (intval($voucher['active']) !== 1) {
            return 'disabled';
        }
        if (!empty($voucher['expire']) && strtotime($voucher['expire']) < time()) {
            return 'expired';
        }
        if (intval($voucher['allowed']) > 0 && intval($voucher['times_used']) >= intval($voucher['allowed'])) {
            return 'used';
        }
        return false;
    }

    /**
     * Validate a voucher form
     * @param array $input code, description, type (percent|amount), value, products (all|selected), product_ids[], expire (Y-m-d or empty), allowed, active
     * @param int|null $voucherID The voucher being edited, null when adding
     * @return array ['error' => string|false, 'record' => array]
     */
    public function validateForm(array $input, $voucherID = null)
    {
        $code = self::normaliseCode(isset($input['code']) ? $input['code'] : '');
        $type = ((isset($input['type']) ? $input['type'] : '') === 'amount' ? 'amount' : 'percent');
        $value = trim(strval(isset($input['value']) ? $input['value'] : ''));
        $selected = ((isset($input['products']) ? $input['products'] : 'all') === 'selected');
        $productIDs = self::decodeProducts(isset($input['product_ids']) && is_array($input['product_ids']) ? array_values($input['product_ids']) : []);
        $expire = trim(strval(isset($input['expire']) ? $input['expire'] : ''));
        $record = [
            'code' => $code,
            'description' => mb_substr(trim(strip_tags(strval(isset($input['description']) ? $input['description'] : ''))), 0, 1000),
            'percent' => ($type === 'percent' ? $value : null),
            'amount' => ($type === 'amount' ? $value : null),
            'selected_products' => ($selected && !empty($productIDs) ? json_encode($productIDs) : null),
            'expire' => null,
            'allowed' => max(0, intval(isset($input['allowed']) ? $input['allowed'] : 0)),
            'active' => (empty($input['active']) ? 0 : 1),
        ];
        $fail = function ($message) use (&$record) {
            return ['error' => $message, 'record' => $record];
        };

        if ($code === '' || strlen($code) > self::CODE_MAX_LENGTH) {
            return $fail('Please enter a code of up to ' . self::CODE_MAX_LENGTH . ' letters, numbers, hyphens or underscores.');
        }
        if (!is_numeric($value) || floatval($value) <= 0) {
            return $fail('Please enter a discount greater than 0.');
        }
        if ($type === 'percent' && floatval($value) > 100) {
            return $fail('A percentage discount cannot be more than 100%.');
        }
        $value = rtrim(rtrim(number_format(floatval($value), 2, '.', ''), '0'), '.');
        $record['percent'] = ($type === 'percent' ? $value : null);
        $record['amount'] = ($type === 'amount' ? $value : null);
        if ($selected && empty($productIDs)) {
            return $fail('Please choose at least one product, or apply the code to all products.');
        }
        if ($expire !== '') {
            $date = \DateTime::createFromFormat('!Y-m-d', $expire);
            if ($date === false || $date->format('Y-m-d') !== $expire) {
                return $fail('Please enter a valid expiry date, or leave it blank for no expiry.');
            }
            $record['expire'] = $expire . ' 23:59:59';
        }
        if ($this->codeInUse($code, $voucherID, $record)) {
            return $fail('The code ' . $code . ' is already in use.');
        }
        return ['error' => false, 'record' => $record];
    }

    /**
     * Whether another voucher already has this code
     * @param string $code Normalised code
     * @param int|null $voucherID The voucher being edited, null when adding
     * @param array $record The record being saved
     * @return boolean
     */
    protected function codeInUse($code, $voucherID, array $record)
    {
        $existing = $this->db->select($this->config->table_voucher, ['code' => $code], ['voucher_id'], [], false);
        return (is_array($existing) && intval($existing['voucher_id']) !== intval($voucherID));
    }

    /**
     * Add a voucher from a validated record
     * @param array $record From validateForm()
     * @return boolean
     */
    public function addFromRecord(array $record)
    {
        return (bool)$this->db->insert($this->config->table_voucher, $record);
    }

    /**
     * Update a voucher from a validated record
     *
     * Orders keep the code text they were placed with, so renaming a code
     * changes only what customers type from now on.
     * @param int $voucherID
     * @param array $record From validateForm()
     * @return boolean
     */
    public function updateFromRecord($voucherID, array $record)
    {
        $this->db->update($this->config->table_voucher, $record, ['voucher_id' => intval($voucherID)], 1);
        return true;
    }

    /**
     * Adds a voucher to the database
     * @param string $code This should be the unique voucher code
     * @param array $discount This should be the discount['amount'] or discount['percent']
     * @param string|null $expire A date of expiry for the voucher, null for none
     * @param int $active If the voucher should be set as active set this value to 1 else set to 0
     * @param array $additionalInfo Any other columns to set
     * @return boolean If the information is added to the database will return true else returns false
     */
    public function addVoucher($code, $discount, $expire, $active = 1, $additionalInfo = [])
    {
        $code = self::normaliseCode($code);
        if ($code !== '' && !$this->getVoucherByCode($code, false) && is_array($discount) && (!empty(trim(isset($discount['amount']) ? $discount['amount'] : '')) || !empty(trim(isset($discount['percent']) ? $discount['percent'] : '')))) {
            return $this->db->insert($this->config->table_voucher, array_merge(['code' => $code, 'expire' => Modifier::setNullOnEmpty($expire), 'active' => intval($active), 'amount' => Modifier::setNullOnEmpty(isset($discount['amount']) ? $discount['amount'] : null), 'percent' => Modifier::setNullOnEmpty(isset($discount['percent']) ? $discount['percent'] : null)], $additionalInfo));
        }
        return false;
    }

    /**
     * Edits the voucher information in the database
     * @param int $voucher_id This should be the unique voucher ID
     * @param array $additionalInfo This should be the new voucher information with updates
     * @return boolean Will return true if successfully updated else will return false
     */
    public function editVoucher($voucher_id, $additionalInfo = [])
    {
        if (!is_array($additionalInfo)) {
            return false;
        }
        if (isset($additionalInfo['amount']) || isset($additionalInfo['percent'])) {
            $additionalInfo['amount'] = Modifier::setNullOnEmpty(isset($additionalInfo['amount']) ? $additionalInfo['amount'] : null);
            $additionalInfo['percent'] = Modifier::setNullOnEmpty(isset($additionalInfo['percent']) ? $additionalInfo['percent'] : null);
        }
        if (isset($additionalInfo['code'])) {
            $additionalInfo['code'] = self::normaliseCode($additionalInfo['code']);
        }
        return $this->db->update($this->config->table_voucher, $additionalInfo, ['voucher_id' => intval($voucher_id)], 1);
    }

    /**
     * Deletes a voucher from the database
     * @param int $voucher_id This should be the unique voucher ID assigned in the database
     * @return boolean If the voucher has successfully been deleted will return true else returns false
     */
    public function deleteVoucher($voucher_id)
    {
        return $this->db->delete($this->config->table_voucher, ['voucher_id' => intval($voucher_id)], 1);
    }

    /**
     * Change the voucher status between active and disabled
     * @param int $voucher_id This should be the unique voucher ID assigned in the database
     * @param int $status If you want to set the status to active set to 1 else to disable set to 0
     * @return boolean If the voucher has been updated will return true else returns false
     */
    public function changeVoucherStatus($voucher_id, $status = 1)
    {
        return $this->editVoucher($voucher_id, ['active' => $status]);
    }

    /**
     * Gets the discount a code gives
     * @param string $code This should be the voucher code that the discount should be applied
     * @param array $basket_products [product_id => quantity] for every item in the basket
     * @param int|string $basket_total This should be the basket total before any discount is applied
     * @return string The discount
     */
    public function getDiscountAmount($code, $basket_products, $basket_total)
    {
        $codeInfo = $this->getVoucherByCode($code);
        if (!is_array($codeInfo)) {
            return Cost::priceUnits(0, $this->decimals);
        }
        if (empty($codeInfo['selected_products'])) {
            $lines = [['product_id' => 0, 'quantity' => 1, 'price' => floatval($basket_total)]];
        } else {
            $lines = [];
            $productClass = (is_object($this->product) ? $this->product : new Product($this->db, $this->config));
            foreach ((is_array($basket_products) ? $basket_products : []) as $product_id => $quantity) {
                $lines[] = ['product_id' => $product_id, 'quantity' => $quantity, 'price' => floatval($productClass->getProductPrice($product_id))];
            }
        }
        return Cost::priceUnits(self::calculate($codeInfo, $lines, $this->decimals)['discount'], $this->decimals);
    }

    /**
     * Adds selected products to a voucher so that only selected products may be used with the voucher code
     * @param int $voucher_id This should be the unique voucher ID that you are adding the products to
     * @param int|array $product_id This should either be a single product ID or an array of product ID to add to the voucher
     * @return boolean If the products are added to the voucher it will return true else will return false
     */
    public function addSelectedProductToVoucher($voucher_id, $product_id)
    {
        $voucherInfo = $this->getVoucherByID($voucher_id, false);
        if (!is_array($voucherInfo)) {
            return false;
        }
        $products = $voucherInfo['selected_products'];
        foreach ((is_array($product_id) ? $product_id : [$product_id]) as $product) {
            if (is_numeric($product) && $this->db->select($this->config->table_products, ['product_id' => $product])) {
                $products[] = intval($product);
            }
        }
        $products = self::decodeProducts($products);
        if ($products === $voucherInfo['selected_products']) {
            return false;
        }
        return $this->db->update($this->config->table_voucher, ['selected_products' => json_encode($products)], ['voucher_id' => intval($voucher_id)], 1);
    }

    /**
     * Remove a selected product from being used with a voucher
     * @param int $voucher_id This should be the unique voucher ID
     * @param int $product_id This should be the product_id to remove as one of the products that the voucher code can be used with
     * @return boolean If the product has successfully been removed will return true else returns false
     */
    public function removeSelectedProductFromVoucher($voucher_id, $product_id)
    {
        $voucherInfo = $this->getVoucherByID($voucher_id, false);
        if (!is_array($voucherInfo) || !in_array(intval($product_id), $voucherInfo['selected_products'], true)) {
            return false;
        }
        $products = array_values(array_diff($voucherInfo['selected_products'], [intval($product_id)]));
        return $this->db->update($this->config->table_voucher, ['selected_products' => (empty($products) ? null : json_encode($products))], ['voucher_id' => intval($voucher_id)], 1);
    }

    /**
     * Count one more use of a voucher
     * @param int $voucherID
     * @return boolean
     */
    public function recordUsage($voucherID)
    {
        if (intval($voucherID) < 1) {
            return false;
        }
        $this->db->query('UPDATE `' . $this->config->table_voucher . '` SET `times_used` = `times_used` + 1 WHERE `voucher_id` = ? LIMIT 1;', [intval($voucherID)], false);
        return ($this->db->rowCount() > 0);
    }

    /**
     * Update the number of times that the voucher code has been used in case a limit has been set
     * @param string $voucher_code This should be the voucher code that has been used
     * @return boolean If the no. of times the voucher has been used field is updated will return true else returns false
     */
    public function addUsageToVoucher($voucher_code)
    {
        $voucherInfo = $this->getVoucherByCode($voucher_code, false);
        return (is_array($voucherInfo) && $this->recordUsage($voucherInfo['voucher_id']));
    }

    /**
     * Paid orders placed with each code, and the discount they were given
     * @param array $groupBy Further order columns to group by (e.g. a site column)
     * @return array Rows of `voucher`, each $groupBy column, `orders` and `discount`
     */
    public function orderTotals(array $groupBy = [])
    {
        $columns = '`voucher`';
        foreach ($groupBy as $column) {
            if (preg_match('/^[a-z0-9_]+$/i', $column)) {
                $columns .= ', `' . $column . '`';
            }
        }
        $rows = $this->db->query('SELECT ' . $columns . ', COUNT(*) AS `orders`, SUM(`discount`) AS `discount` FROM `' . $this->config->table_basket . '` WHERE `voucher` IS NOT NULL AND `status` IN (2, 3) AND `deleted_at` IS NULL GROUP BY ' . $columns . ';', [], false);
        $totals = [];
        foreach ((is_array($rows) ? $rows : []) as $row) {
            $row['voucher'] = self::normaliseCode($row['voucher']);
            $row['orders'] = intval($row['orders']);
            $row['discount'] = Cost::priceUnits($row['discount'], $this->decimals);
            $totals[] = $row;
        }
        return $totals;
    }
}
