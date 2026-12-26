<?php

namespace Tests\Unit;

use App\Support\NumberFormat;
use PHPUnit\Framework\TestCase;

class NumberFormatTest extends TestCase
{
    public function test_amount_has_two_decimals_and_thousand_separator(): void
    {
        $this->assertSame('100.00', NumberFormat::amount(100));
        $this->assertSame('1,234.50', NumberFormat::amount(1234.5));
        $this->assertSame('0.00', NumberFormat::amount(null));
    }

    public function test_quantity_uses_two_decimals(): void
    {
        $this->assertSame('12.50', NumberFormat::quantity(12.5));
        $this->assertSame('12.500', NumberFormat::quantity(12.5, 3));
    }

    public function test_rate_has_no_trailing_zeros(): void
    {
        $this->assertSame('1', NumberFormat::rate(1.000000));
        $this->assertSame('1.25', NumberFormat::rate(1.250000));
        $this->assertSame('1.234568', NumberFormat::rate(1.2345678));
        $this->assertSame('0', NumberFormat::rate(0));
    }

    public function test_parse_accepts_formatted_numbers(): void
    {
        $this->assertSame(1234.5, NumberFormat::parse('1,234.50'));
        $this->assertSame(0.0, NumberFormat::parse('abc'));
        $this->assertSame(50.0, NumberFormat::parse(50));
    }
}
