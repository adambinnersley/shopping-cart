<?php

namespace ShoppingCart\Tests;

use ShoppingCart\Basket;
use ShoppingCart\Customers;
use ShoppingCart\Product;

/**
 * Discount codes on the basket: product 1 is 9.99 and product 2 is 3.99, both at 20% VAT
 */
class BasketVoucherTest extends SetUp
{
    protected $basket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basket = new Basket(self::$db, self::$config, new Customers(self::$db, self::$config), new Product(self::$db, self::$config));
        $this->basket->emptyBasket();
        $this->basket->addItemToBasket(1, 2);
        $this->basket->addItemToBasket(2, 1);
    }

    protected function tearDown(): void
    {
        $this->basket->emptyBasket();
        parent::tearDown();
        $this->basket = null;
    }

    protected function row()
    {
        return self::$db->select(self::$config->table_basket, ['sessionid' => session_id(), 'status' => 1, 'deleted_at' => 'IS NULL'], '*', ['order_id' => 'DESC'], false);
    }

    protected function voucherID($code)
    {
        return self::$db->fetchColumn(self::$config->table_voucher, ['code' => $code], ['voucher_id'], 0, [], false);
    }

    /**
     * @covers \ShoppingCart\Basket::applyVoucherCode
     * @covers \ShoppingCart\Basket::refreshBasketTotals
     * @covers \ShoppingCart\Basket::updateTotals
     * @covers \ShoppingCart\Basket::voucherDiscount
     */
    public function testPercentCodeDiscountsAndReworksVat()
    {
        $result = $this->basket->applyVoucherCode(' disc10 ');
        $this->assertFalse($result['error']);
        $row = $this->row();
        $this->assertEquals('DISC10', $row['voucher']);
        $this->assertEquals('2.40', $row['discount']);
        // 19.98 - 2.00 = 17.98 (VAT 2.99) and 3.99 - 0.40 = 3.59 (VAT 0.59)
        $this->assertEquals('3.58', $row['total_tax']);
        $this->assertEquals('20.39', $row['subtotal']);
        $this->assertEquals(number_format(23.97 - 2.40 + floatval($row['delivery']), 2, '.', ''), $row['cart_total']);
    }

    /**
     * @covers \ShoppingCart\Basket::applyVoucherCode
     * @covers \ShoppingCart\Basket::removeVoucherCode
     */
    public function testSelectedProductsAndRemove()
    {
        $this->assertTrue($this->basket->voucher->addVoucher('ONLY2', ['amount' => '1.50'], null, 1, ['selected_products' => '[2]']));
        $this->assertFalse($this->basket->applyVoucherCode('ONLY2')['error']);
        $this->assertEquals('1.50', $this->row()['discount']);

        $this->assertTrue($this->basket->removeVoucherCode());
        $row = $this->row();
        $this->assertNull($row['voucher']);
        $this->assertEquals('0.00', $row['discount']);
    }

    /**
     * @covers \ShoppingCart\Basket::applyVoucherCode
     */
    public function testCodesThatCannotBeUsed()
    {
        $this->assertStringContainsString('not a valid', $this->basket->applyVoucherCode('NOSUCHCODE')['message']);
        $this->assertStringContainsString('enter a discount code', $this->basket->applyVoucherCode('')['message']);

        $this->basket->voucher->addVoucher('NOTHERE', ['percent' => '10'], null, 1, ['selected_products' => '[99]']);
        $this->assertStringContainsString('cannot be used with the items', $this->basket->applyVoucherCode('NOTHERE')['message']);

        $this->basket->voucher->addVoucher('OLDONE', ['percent' => '10'], '2000-01-01 00:00:00');
        $this->assertStringContainsString('has expired', $this->basket->applyVoucherCode('OLDONE')['message']);

        $this->basket->voucher->addVoucher('SPENT', ['percent' => '10'], null, 1, ['allowed' => 1, 'times_used' => 1]);
        $this->assertStringContainsString('no longer available', $this->basket->applyVoucherCode('SPENT')['message']);
        $this->assertNull($this->row()['voucher']);
    }

    /**
     * @covers \ShoppingCart\Basket::recheckVoucherCode
     */
    public function testRecheckRemovesACodeThatLapsed()
    {
        $this->basket->voucher->addVoucher('LAPSES', ['percent' => '20'], null);
        $this->assertFalse($this->basket->applyVoucherCode('LAPSES')['error']);
        $this->assertFalse($this->basket->recheckVoucherCode());
        $this->assertEquals('4.79', $this->row()['discount']);

        $this->basket->voucher->changeVoucherStatus($this->voucherID('LAPSES'), 0);
        $this->assertStringContainsString('LAPSES is no longer available', $this->basket->recheckVoucherCode());
        $row = $this->row();
        $this->assertNull($row['voucher']);
        $this->assertEquals('0.00', $row['discount']);
    }

    /**
     * @covers \ShoppingCart\Basket::voucherDiscount
     * @covers \ShoppingCart\Basket::setVoucherMinimumTotal
     */
    public function testDiscountLeavesTheMinimumToPay()
    {
        $this->basket->voucher->addVoucher('ALLFREE', ['percent' => '100'], null);
        $this->assertFalse($this->basket->applyVoucherCode('ALLFREE')['error']);
        $this->assertEquals('23.67', $this->row()['discount']);

        $this->basket->setVoucherMinimumTotal(1)->refreshBasketTotals();
        $this->assertEquals('22.97', $this->row()['discount']);
    }

    /**
     * @covers \ShoppingCart\Basket::updateTotals
     */
    public function testQuantityChangeKeepsTheCode()
    {
        $this->assertFalse($this->basket->applyVoucherCode('DISC10')['error']);
        $this->basket->updateQuantityInBasket(2, 0);
        $row = $this->row();
        $this->assertEquals('DISC10', $row['voucher']);
        $this->assertEquals('2.00', $row['discount']);
    }

    /**
     * @covers \ShoppingCart\Voucher::recordUsage
     * @covers \ShoppingCart\Voucher::orderTotals
     */
    public function testUsageAndOrderTotals()
    {
        $this->assertFalse($this->basket->applyVoucherCode('DISC10')['error']);
        $row = $this->row();
        self::$db->update(self::$config->table_basket, ['status' => 2], ['order_id' => $row['order_id']], 1);
        $before = intval(self::$db->fetchColumn(self::$config->table_voucher, ['code' => 'DISC10'], ['times_used'], 0, [], false));
        $this->assertTrue($this->basket->voucher->recordUsage($this->voucherID('DISC10')));
        $this->assertEquals($before + 1, intval(self::$db->fetchColumn(self::$config->table_voucher, ['code' => 'DISC10'], ['times_used'], 0, [], false)));
        $this->assertFalse($this->basket->voucher->recordUsage(0));

        $totals = array_column($this->basket->voucher->orderTotals(), null, 'voucher');
        $this->assertGreaterThanOrEqual(1, $totals['DISC10']['orders']);
    }
}
