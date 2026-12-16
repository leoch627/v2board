<?php

namespace Tests\Unit;

use App\Utils\Helper;
use PHPUnit\Framework\TestCase;

class HelperTest extends TestCase
{
    public function testGuidFormats()
    {
        $this->assertSame(32, strlen(Helper::guid()));
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', Helper::guid(true));
    }
}
