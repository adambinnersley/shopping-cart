<?php

namespace ShoppingCart;

use DBAL\Database;
use Configuration\Config;
use ShoppingCart\Modifiers\Cost;
use Blocking\IPBlock;

class Basket
{
    protected $db;
    public $product;
    public $tax;
    public $voucher;
    public $user;
    protected $ip_address;

    protected $user_id;

    public $config;
    
    protected $totals;
    protected $products = [];
    protected $has_download = 0;

    /**
     * @var boolean Set when updateTotals() could not price an item, so the
     *              totals it produced are lower than what is actually owed
     */
    protected $pricing_failed = false;

    protected $decimals;

    /**
     * @var float The least a discount code may bring the goods total down to.
     *            Card processors refuse very small charges (Stripe: 30p).
     */
    protected $voucher_minimum_total = 0.30;
    
    /**
     * Adds instance of the required classes and clears old orders
     * @param Database $db This should be an instance of the Database class
     * @param Config $config This should be an instance of the Config class
     * @param object|false $user This should be an instance of the user/customer class
     * @param object|false $product This should be an instance of the product class
     */
    public function __construct(Database $db, Config $config, $user = false, $product = false)
    {
        $this->db = $db;
        $this->config = $config;
        $this->product = (is_object($product) ? $product : new Product($this->db, $this->config));
        $this->tax = new Tax($this->db, $this->config);
        $this->voucher = new Voucher($this->db, $this->config, $this->product);
        $this->user = (is_object($user) ? $user : new Customers($this->db, $config));
        $this->decimals = Currency::getCurrencyDecimals($this->config->currency);
        $this->ip_address = new IPBlock($this->db);
        if (!session_id()) {
            // Only mark the cookie secure when the request actually arrived over
            // HTTPS. A `__Secure-` prefixed cookie is rejected outright by every
            // client on a plain HTTP connection, so hardcoding it meant a local
            // or HTTP-served store handed out a brand new session on every
            // request - the basket is keyed on session_id(), so items appeared
            // to add and then vanish.
            $secure = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
                || (isset($_SERVER['SERVER_PORT']) && intval($_SERVER['SERVER_PORT']) === 443);
            session_start([
                'name' => ($secure ? '__Secure-PHPSESSID' : 'PHPSESSID'),
                'cookie_path' => '/',
                'cookie_secure' => $secure,
                'cookie_httponly' => true,
                'cookie_samesite' => 'lax',
            ]);
        }
    }
    
    /**
     * Restricts a where clause to rows that have not been soft deleted, unless
     * the caller already said what it wants (`deleted_at` => false means any)
     * @param array $where
     * @return array
     */
    protected function liveOnly(array $where)
    {
        if (!array_key_exists('deleted_at', $where)) {
            $where['deleted_at'] = 'IS NULL';
        } elseif ($where['deleted_at'] === false) {
            unset($where['deleted_at']);
        }
        return $where;
    }

    /**
     * Creates a unique order number
     * @return string A unique order number containing the date and time will be returned
     */
    protected function createOrderID()
    {
        return date('ymd') . '-' . date('His') . '-' . rand(1000, 9999);
    }
    
    /**
     * Adds the order information into the database
     * @param array $additional Additional fields to insert
     * @return boolean If the order is successfully inserted will return true else returns false
     */
    protected function createOrder($additional = [])
    {
        $this->updateTotals();
        return $this->db->insert($this->config->table_basket, array_merge(['customer_id' => ($this->user->getUserID() === 0 ? null : $this->user->getUserID()), 'order_no' => $this->createOrderID(), 'digital' => $this->has_download, 'subtotal' => $this->totals['subtotal'], 'discount' => $this->totals['discount'], 'total_tax' => $this->totals['tax'], 'delivery' => $this->totals['delivery'], 'cart_total' => $this->totals['total'], 'sessionid' => session_id(), 'ipaddress' => $this->ip_address->getUserIP()], $additional));
    }
    
    /**
     * Returns the basket information for the current users pending order or if given a selected order number
     * @param string $orderNo This should be the order number you want to get the order information for, leave blank for current users pending order
     * @param array $additional Addition where fields
     * @return array|false If the order exists an array will be returned else will return false
     */
    public function getBasket($orderNo = '', $additional = [])
    {
        if (empty(trim($orderNo))) {
            $where = ['status' => 1, 'customer_id' => ($this->user->getUserID() === 0 ? 'IS NULL' : $this->user->getUserID()), 'sessionid' => session_id()];
        } else {
            $where = ['order_no' => $orderNo];
        }
        
        $basketInfo = $this->db->select($this->config->table_basket, $this->liveOnly(array_merge($where, $additional)), '*', ['order_id' => 'DESC'], false);
        if (is_array($basketInfo)) {
            $this->getProducts($basketInfo['order_id'], $additional);
            $basketInfo['products'] = $this->products;
        }
        return $basketInfo;
    }
    
    /**
     * Updates the basket in the database
     *
     * payment_intent survives basket edits: the checkout re-prices the existing
     * intent, and an intent that has already succeeded is a paid order waiting
     * to be confirmed, not something to detach.
     * @param array $additional Additional where fields
     * @return boolean If the information is updated will return true else will return false
     */
    protected function updateBasket($additional = [])
    {
        $this->updateTotals();
        if (!empty($this->products)) {
            return $this->db->update($this->config->table_basket, ['digital' => $this->has_download, 'subtotal' => $this->totals['subtotal'], 'discount' => $this->totals['discount'], 'total_tax' => $this->totals['tax'], 'delivery' => $this->totals['delivery'], 'cart_total' => $this->totals['total']], $this->liveOnly(array_merge(['customer_id' => ($this->user->getUserID() === 0 ? 'IS NULL' : $this->user->getUserID()), 'sessionid' => session_id(), 'status' => 1], $additional)));
        }
        return $this->emptyBasket();
    }

    /**
     * Removes the current basket
     *
     * A basket that reached checkout (payment_intent set) is soft deleted so a
     * payment that later turns out to have succeeded can be traced and the
     * order brought back; one that never did is deleted outright.
     * @return boolean If the basket has successfully been removed will return true else returns false
     */
    public function emptyBasket()
    {
        $where = $this->liveOnly(['customer_id' => ($this->user->getUserID() === 0 ? 'IS NULL' : $this->user->getUserID()), 'sessionid' => session_id(), 'status' => 1]);
        $basket = $this->db->select($this->config->table_basket, $where, ['order_id', 'payment_intent'], ['order_id' => 'DESC'], false);
        if (!is_array($basket)) {
            return false;
        }
        if (!empty($basket['payment_intent'])) {
            return $this->db->update($this->config->table_basket, ['deleted_at' => date('Y-m-d H:i:s'), 'deleted_by' => 'customer', 'sessionid' => null], ['order_id' => $basket['order_id']], 1);
        }
        return $this->db->delete($this->config->table_basket, ['order_id' => $basket['order_id']], 1);
    }
    
    /**
     * Changes an old order be be moved to the current basket to complete payment
     * @param string $orderNo This should be the order no string
     * @return boolean If updated will return true else returns false
     */
    public function changeCurrentBasket($orderNo)
    {
        if ($this->db->select($this->config->table_basket, ['customer_id' => $this->user->getUserID(), 'order_no' => $orderNo, 'status' => 1, 'deleted_at' => 'IS NULL'], '*', [], false)) {
            $this->db->update($this->config->table_basket, ['sessionid' => 'NULL'], ['customer_id' => $this->user->getUserID(), 'sessionid' => session_id(), 'status' => 1, 'deleted_at' => 'IS NULL']);
            return $this->db->update($this->config->table_basket, ['sessionid' => session_id()], ['customer_id' => $this->user->getUserID(), 'order_no' => $orderNo, 'status' => 1, 'deleted_at' => 'IS NULL']);
        }
        return false;
    }
    
    /**
     * Gets an array of products that the user has added to their basket
     * @param array $additional Additional where fields
     * @return array|false This should be an array featuring the item number and the quantity in the basket if any exist else will be false
     */
    protected function getProducts($orderID = '', $additional = [])
    {
        if (empty(trim($orderID)) || !is_numeric($orderID)) {
            $baskteInfo = $this->getBasket('', $additional);
            $orderID = ($baskteInfo !== false ? $baskteInfo['order_id'] : false);
        }
        if (!empty($this->products) && is_array($this->products)) {
            return $this->products;
        } elseif (is_numeric($orderID)) {
            $this->products = $this->db->selectAll($this->config->table_basket_products, ['order_id' => $orderID], '*', [], false);
            if (is_array($this->products)) {
                foreach ($this->products as $i => $product) {
                    $this->products[$i]['product_info'] = unserialize($product['product_info']);
                }
            }
            return $this->products;
        }
        return false;
    }

    /**
     * Adds an item by its SKU code to the basket
     * @param string $code This should be the unique code given to the product
     * @return boolean If the product has successfully been added will return true else will return false
     */
    public function addItemByCodeToBasket($code)
    {
        $productInfo = $this->product->getProductByCode($code);
        return $this->addItemToBasket($productInfo['product_id']);
    }
    
    /**
     * Adds an item to the basket by its product ID
     * @param int $product_id This should be the product ID
     * @param int $quantity This should be the number of products that you wish to add to the basket
     * @param boolean $update If you want to add quantity to existing items then set to true else to override set to false
     * @param array $additional Additional where fields
     * @return boolean If the basket has successfully been updated will return true else returns false
     */
    public function addItemToBasket($product_id, $quantity = 1, $update = true, $additional = [])
    {
        $this->getProducts('', $additional);
        $productInfo = $this->product->getProductByID($product_id);
        if (is_numeric($product_id) && is_numeric($quantity) && is_array($productInfo)) {
            $orderInfo = $this->getBasket('', $additional);
            if ($orderInfo === false) {
                $orderInfo = [];
                $this->createOrder($additional);
                $orderInfo['order_id'] = $this->db->lastInsertId();
            }
            
            $match = false;
            if (!empty($this->products) && is_array($this->products)) {
                foreach ($this->products as $i => $product) {
                    if (intval($product['product_id']) === intval($product_id)) {
                        $this->products[$i]['quantity'] = intval($update !== true ? ($product['quantity'] + $quantity) : $quantity);
                        $this->db->update($this->config->table_basket_products, ['quantity' => $this->products[$i]['quantity']], ['product_id' => $product_id, 'order_id' => $orderInfo['order_id']], 1);
                        $match = true;
                    }
                }
            }
            if ($match !== true) {
                $this->db->insert($this->config->table_basket_products, ['order_id' => $orderInfo['order_id'], 'product_id' => $product_id, 'quantity' => $quantity, 'product_info' => serialize(['name' => $productInfo['name'], 'price' => $this->product->getProductPrice($product_id), 'tax_id' => $productInfo['tax_id']])]);
            }
            $this->products = [];
            $this->getProducts($orderInfo['order_id'], $additional);
        }
        return $this->updateBasket($additional);
    }
    
    /**
     * Remove a given item from the basket
     * @param int $product_id This should be the product ID
     * @param array $additional Additional where fields
     * @return boolean If the basket has successfully been updated will return true else returns false
     */
    public function removeItemFromBasket($product_id, $additional = [])
    {
        $orderInfo = $this->getBasket('', $additional);
        if (is_numeric($product_id)) {
            $this->db->delete($this->config->table_basket_products, ['product_id' => $product_id, 'order_id' => $orderInfo['order_id']]);
            unset($this->products);
        }
        $this->getProducts($orderInfo['order_id'], $additional);
        return $this->updateBasket($additional);
    }
    
    /**
     * Update the quantity of a product already in the basket. It never adds a
     * product, so whatever rules the caller applies before addItemToBasket()
     * cannot be skipped by posting a quantity for something not in the basket.
     * @param int $product_id This should be the product ID
     * @param int $quantity This should be the total quantity that you want in the cart of this item
     * @param array $additional Additional where fields
     * @return boolean If the basket has successfully been updated will return true else returns false
     */
    public function updateQuantityInBasket($product_id, $quantity, $additional = [])
    {
        $products = $this->getProducts('', $additional);
        $inBasket = false;
        foreach ((is_array($products) ? $products : []) as $product) {
            if (intval($product['product_id']) === intval($product_id)) {
                $inBasket = true;
                break;
            }
        }
        if (!$inBasket) {
            return false;
        }
        if ($quantity >= 1) {
            return $this->addItemToBasket($product_id, $quantity, true, $additional);
        }
        return $this->removeItemFromBasket($product_id, $additional);
    }
    
    /**
     * Update the totals for all items in the basket including delivery and tax
     */
    protected function updateTotals()
    {
        $totaltax = 0;
        $totalweight = 0;
        $subtotal = 0;
        $lines = [];
        $this->pricing_failed = false;

        if (!empty($this->products) && is_array($this->products)) {
            foreach ($this->products as $i => $product) {
                $productInfo = $this->product->getProductByID($product['product_id']);
                $price = $this->itemUnitPrice($product);
                if ($price === false) {
                    $this->pricing_failed = true;
                    $price = 0;
                }
                $lines[$i] = ['product_id' => $product['product_id'], 'quantity' => intval($product['quantity']), 'price' => floatval($price), 'tax_id' => $productInfo['tax_id']];
                $totaltax = $totaltax + ($this->tax->calculateItemTax($productInfo['tax_id'], $price) * $product['quantity']);
                $totalweight = $totalweight + ($this->product->getProductWeight($product['product_id']) * $product['quantity']);
                $subtotal = $subtotal + ($price * $product['quantity']);
                if ($this->has_download == 0 && $this->product->isProductDownload($product['product_id'])) {
                    $this->has_download = 1;
                }
            }
        }
        $discount = $this->voucherDiscount($lines, $subtotal);
        // Prices include tax, so a discounted line's tax is worked out again on what is paid for it.
        foreach ($discount['lines'] as $i => $lineDiscount) {
            $line = $lines[$i];
            $totaltax = $totaltax - ($this->tax->calculateItemTax($line['tax_id'], $line['price']) * $line['quantity']) + $this->tax->calculateItemTax($line['tax_id'], max(($line['price'] * $line['quantity']) - $lineDiscount, 0));
        }
        $totaltax = max($totaltax, 0);
        $this->totals['subtotal'] = Cost::priceUnits(($subtotal - $totaltax), $this->decimals);
        $this->totals['discount'] = Cost::priceUnits($discount['discount'], $this->decimals);
        $this->totals['tax'] = Cost::priceUnits($totaltax, $this->decimals);
        $this->totals['delivery'] = Cost::priceUnits($this->getDeliveryCost($totalweight), $this->decimals);
        $this->totals['total'] = Cost::priceUnits((($subtotal - $this->totals['discount']) + $this->totals['delivery']), $this->decimals);
    }

    /**
     * The discount the basket's code gives on its lines
     *
     * The basket is the order the lines belong to; a code that can no longer
     * be used, or does not apply to any line, gives nothing.
     * @param array $lines From updateTotals()
     * @param float $goodsTotal The lines' total before any discount
     * @return array ['discount' => float, 'lines' => [line key => discount]]
     */
    protected function voucherDiscount(array $lines, $goodsTotal)
    {
        $none = ['discount' => 0, 'lines' => []];
        $first = (is_array($this->products) ? reset($this->products) : false);
        if (empty($lines) || !is_array($first) || empty($first['order_id'])) {
            return $none;
        }
        $order = $this->db->select($this->config->table_basket, ['order_id' => $first['order_id']], '*', [], false);
        if (!is_array($order) || empty($order['voucher'])) {
            return $none;
        }
        $voucher = $this->voucher->findVoucher($order['voucher'], $order);
        if (!is_array($voucher)) {
            return $none;
        }
        $result = Voucher::calculate($voucher, $lines, $this->decimals, max(floatval($goodsTotal) - $this->voucher_minimum_total, 0));
        return ['discount' => $result['discount'], 'lines' => $result['lines']];
    }

    /**
     * Set the least a discount code may bring the goods total down to
     * @param float $amount
     * @return $this
     */
    public function setVoucherMinimumTotal($amount)
    {
        $this->voucher_minimum_total = max(floatval($amount), 0);
        return $this;
    }
    
    /**
     * The price to bill a single unit of a basket line at
     *
     * getProductPrice() returns false when it cannot work a price out - a lesson
     * whose price band could not be resolved, most often. Multiplied by a
     * quantity that false becomes 0, so a pricing failure and a genuinely free
     * item look identical by the time they reach the total, and the basket
     * stores cart_total 0.00 against items the customer was quoted full price
     * for.
     *
     * The snapshot written when the item was added is what the customer was
     * actually shown, so it answers when live pricing cannot. Only when neither
     * can price the line is failure reported, which updateTotals() records so a
     * caller can refuse to charge rather than charge nothing.
     *
     * @param array $product The basket line, including its product_info snapshot
     * @return float|int|string|false The unit price, or false if it cannot be priced
     */
    protected function itemUnitPrice($product)
    {
        $price = $this->product->getProductPrice($product['product_id']);
        if (is_numeric($price)) {
            return $price;
        }
        if (isset($product['product_info']['price']) && is_numeric($product['product_info']['price'])) {
            return $product['product_info']['price'];
        }
        return false;
    }

    /**
     * Whether the last total calculation failed to price one or more items
     *
     * True means the totals understate the basket and must not be treated as an
     * amount to charge.
     *
     * @return boolean
     */
    public function hasPricingFailure()
    {
        return $this->pricing_failed;
    }

    /**
     * Return the delivery cost fro the current order
     * @param int|string Set the weight of the basket just incase delivery is returned based on the weight of items
     * @return int|string The cost of the delivery will be returned as a numeric value
     */
    protected function getDeliveryCost($basket_items_weight = 0)
    {
        $delivery = new Delivery($this->db, $this->config, $this->decimals);
        return $delivery->getDeliveryCost($this->getBasket(), $basket_items_weight);
    }
    
    /**
     * Returns the delivery address details based on if any information exists within the delivery details database
     * @param array $userInfo This should be all of the the users information as an array
     * @param int $delivery_id If the delivery ID exists within the order give this number here to try to retrieve the details
     * @return array Will return an array of the delivery details for the order
     */
    public function getDeliveryDetails($userInfo, $delivery_id)
    {
        if (is_numeric($delivery_id) && $delivery_id >= 1) {
            $deliveryInfo = $this->user->getDeliveryAddress($delivery_id, $userInfo['id']);
            if ($deliveryInfo !== false) {
                return $deliveryInfo;
            }
        }
        return $userInfo;
    }
    
    /**
     * Put a discount code on the open basket
     * @param string $code This should be the unique voucher code
     * @return boolean True when the code was applied
     */
    public function addVoucherCode($code)
    {
        return $this->updateVoucherCode($code);
    }

    /**
     * Put a discount code on the open basket; an empty or unusable code takes off any code it has
     * @param string $code This should be the unique voucher code
     * @return boolean True when the basket's code changed
     */
    public function updateVoucherCode($code)
    {
        if ($this->applyVoucherCode($code)['error'] === false) {
            return true;
        }
        $basket = $this->openBasketRow();
        return ($basket !== false && !empty($basket['voucher']) && $this->removeVoucherCode());
    }

    /**
     * The open basket's row, without its products, or false
     * @param array $additional Additional where fields
     * @return array|false
     */
    protected function openBasketRow($additional = [])
    {
        $row = $this->db->select($this->config->table_basket, $this->liveOnly(array_merge(['customer_id' => ($this->user->getUserID() === 0 ? 'IS NULL' : $this->user->getUserID()), 'sessionid' => session_id(), 'status' => 1], $additional)), '*', ['order_id' => 'DESC'], false);
        return (is_array($row) ? $row : false);
    }

    /**
     * Put a discount code on the open basket and save its totals
     * @param string $code What the customer typed
     * @param array $additional Additional where fields
     * @return array ['error' => boolean, 'message' => string]
     */
    public function applyVoucherCode($code, $additional = [])
    {
        $code = Voucher::normaliseCode($code);
        $this->products = [];
        $basket = $this->getBasket('', $additional);
        if (!is_array($basket) || empty($basket['products']) || !is_array($basket['products'])) {
            $this->products = [];
            return ['error' => true, 'message' => 'Please add something to your basket before entering a discount code.'];
        }
        if ($code === '') {
            return ['error' => true, 'message' => 'Please enter a discount code.'];
        }
        $voucherInfo = $this->voucher->findVoucher($code, $basket, false);
        $reason = (is_array($voucherInfo) ? $this->voucher->unavailableReason($voucherInfo) : 'missing');
        if ($reason !== false) {
            $messages = [
                'expired' => 'Sorry, the discount code ' . $code . ' has expired.',
                'used' => 'Sorry, the discount code ' . $code . ' is no longer available.',
            ];
            return ['error' => true, 'message' => (isset($messages[$reason]) ? $messages[$reason] : 'Sorry, ' . $code . ' is not a valid discount code.')];
        }
        $lines = [];
        foreach ($basket['products'] as $i => $product) {
            $price = $this->itemUnitPrice($product);
            $lines[$i] = ['product_id' => $product['product_id'], 'quantity' => intval($product['quantity']), 'price' => ($price === false ? 0 : floatval($price))];
        }
        if (Voucher::calculate($voucherInfo, $lines, $this->decimals)['discount'] <= 0) {
            return ['error' => true, 'message' => 'Sorry, the discount code ' . $code . ' cannot be used with the items in your basket.'];
        }
        $this->db->update($this->config->table_basket, ['voucher' => $voucherInfo['code']], ['order_id' => $basket['order_id'], 'status' => 1], 1);
        $this->refreshBasketTotals($additional);
        return ['error' => false, 'message' => 'The discount code ' . $voucherInfo['code'] . ' has been applied.'];
    }

    /**
     * Take the discount code off the open basket and save its totals
     * @param array $additional Additional where fields
     * @return boolean
     */
    public function removeVoucherCode($additional = [])
    {
        $basket = $this->openBasketRow($additional);
        if ($basket === false) {
            return false;
        }
        $this->db->update($this->config->table_basket, ['voucher' => null], ['order_id' => $basket['order_id'], 'status' => 1], 1);
        return $this->refreshBasketTotals($additional);
    }

    /**
     * Check the open basket's code can still be used, before its total is shown or charged
     *
     * A code that has expired, been switched off or used up since it was
     * entered is taken off; otherwise the totals are saved again so the stored
     * discount matches the code's current terms. A basket whose payment has
     * already gone through must be settled before this is called, or its
     * total could change under the payment.
     * @param array $additional Additional where fields
     * @return string|false A message for the customer when the code was removed
     */
    public function recheckVoucherCode($additional = [])
    {
        $basket = $this->openBasketRow($additional);
        if ($basket === false || empty($basket['voucher'])) {
            return false;
        }
        if ($this->voucher->findVoucher($basket['voucher'], $basket) === false) {
            $this->removeVoucherCode($additional);
            return 'The discount code ' . Voucher::normaliseCode($basket['voucher']) . ' is no longer available, so it has been removed from your basket.';
        }
        $this->refreshBasketTotals($additional);
        return false;
    }

    /**
     * Work the open basket's totals out again and save them
     * @param array $additional Additional where fields
     * @return boolean
     */
    public function refreshBasketTotals($additional = [])
    {
        $this->products = [];
        $basket = $this->getBasket('', $additional);
        if (!is_array($basket) || empty($this->products) || !is_array($this->products)) {
            $this->products = [];
            return false;
        }
        $result = $this->updateBasket($additional);
        $this->products = [];
        return (bool)$result;
    }
}
