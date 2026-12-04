<?php

namespace ShoppingCart\Tests;

use PHPUnit\Framework\TestCase;
use ShoppingCart\Voucher;

/**
 * The parts of Voucher that need no database
 */
class VoucherCalculateTest extends TestCase
{
    protected function lines()
    {
        return [
            'a' => ['product_id' => 1, 'quantity' => 2, 'price' => 10.00],
            'b' => ['product_id' => 2, 'quantity' => 1, 'price' => 30.00],
            'c' => ['product_id' => 3, 'quantity' => 1, 'price' => 5.00],
        ];
    }

    /**
     * @covers \ShoppingCart\Voucher::normaliseCode
     */
    public function testNormaliseCode()
    {
        $this->assertEquals('SUMMER-10', Voucher::normaliseCode(' summer-10 '));
        $this->assertEquals('ABC_1', Voucher::normaliseCode('a b%c_1'));
        $this->assertEquals('', Voucher::normaliseCode(null));
        $this->assertEquals('', Voucher::normaliseCode(['x']));
    }

    /**
     * @covers \ShoppingCart\Voucher::decodeProducts
     */
    public function testDecodeProducts()
    {
        $this->assertEquals([], Voucher::decodeProducts(null));
        $this->assertEquals([], Voucher::decodeProducts(''));
        $this->assertEquals([2, 5], Voucher::decodeProducts('[5,2,5]'));
        $this->assertEquals([3, 7], Voucher::decodeProducts(serialize([7 => 1, 3 => 1])));
        $this->assertEquals([4, 9], Voucher::decodeProducts([9, '4']));
        $this->assertEquals([1, 8], Voucher::decodeProducts([8 => 1, 1 => 1]));
    }

    /**
     * @covers \ShoppingCart\Voucher::calculate
     * @covers \ShoppingCart\Voucher::isPercent
     */
    public function testPercentOnAllProducts()
    {
        $result = Voucher::calculate(['percent' => '10', 'amount' => null, 'selected_products' => null], $this->lines());
        $this->assertEquals(5.50, $result['discount']);
        $this->assertEquals(55.00, $result['eligible']);
        $this->assertEquals(['a' => 2.00, 'b' => 3.00, 'c' => 0.50], $result['lines']);
    }

    /**
     * @covers \ShoppingCart\Voucher::calculate
     */
    public function testPercentOnSelectedProducts()
    {
        $result = Voucher::calculate(['percent' => '25', 'selected_products' => '[2]'], $this->lines());
        $this->assertEquals(7.50, $result['discount']);
        $this->assertEquals(['b' => 7.50], $result['lines']);
    }

    /**
     * @covers \ShoppingCart\Voucher::calculate
     */
    public function testFixedAmountIsCappedAtEligibleLines()
    {
        $result = Voucher::calculate(['percent' => null, 'amount' => '50', 'selected_products' => serialize([3 => 1])], $this->lines());
        $this->assertEquals(5.00, $result['discount']);

        $shared = Voucher::calculate(['amount' => '10', 'selected_products' => [1, 3]], $this->lines());
        $this->assertEquals(10.00, $shared['discount']);
        $this->assertEquals(10.00, round(array_sum($shared['lines']), 2));
        $this->assertEquals(['a' => 8.00, 'c' => 2.00], $shared['lines']);
    }

    /**
     * @covers \ShoppingCart\Voucher::calculate
     */
    public function testSharesAlwaysAddUp()
    {
        $lines = [
            ['product_id' => 1, 'quantity' => 1, 'price' => 33.33],
            ['product_id' => 2, 'quantity' => 3, 'price' => 7.77],
            ['product_id' => 3, 'quantity' => 1, 'price' => 0.99],
        ];
        $result = Voucher::calculate(['amount' => '9.99'], $lines);
        $this->assertEquals(9.99, $result['discount']);
        $this->assertEquals(9.99, round(array_sum($result['lines']), 2));
    }

    /**
     * @covers \ShoppingCart\Voucher::calculate
     */
    public function testCapAndNothingEligible()
    {
        $capped = Voucher::calculate(['percent' => '100'], $this->lines(), 2, 54.70);
        $this->assertEquals(54.70, $capped['discount']);
        $this->assertEquals(54.70, round(array_sum($capped['lines']), 2));

        $none = Voucher::calculate(['percent' => '10', 'selected_products' => '[99]'], $this->lines());
        $this->assertEquals(0, $none['discount']);
        $this->assertEquals([], $none['lines']);

        $this->assertEquals(0, Voucher::calculate(['percent' => '10'], [])['discount']);
    }
}
