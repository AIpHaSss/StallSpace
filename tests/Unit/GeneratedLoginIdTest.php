<?php

namespace Tests\Unit;

use App\Support\GeneratedLoginId;
use PHPUnit\Framework\TestCase;

class GeneratedLoginIdTest extends TestCase
{
    public function test_login_ids_are_padded_without_truncating_large_primary_keys(): void
    {
        $this->assertSame('SA-0001', GeneratedLoginId::format('SA', 1));
        $this->assertSame('ADM-9999', GeneratedLoginId::format('ADM', 9999));
        $this->assertSame('SA-10000', GeneratedLoginId::format('SA', 10000));
        $this->assertSame('ADM-2147483647', GeneratedLoginId::format('ADM', 2147483647));
    }

    public function test_only_canonical_role_specific_login_ids_are_parsed(): void
    {
        $this->assertSame(1, GeneratedLoginId::parse('SA-0001', 'SA'));
        $this->assertSame(10000, GeneratedLoginId::parse('ADM-10000', 'ADM'));
        $this->assertNull(GeneratedLoginId::parse('SA-0001', 'ADM'));
        $this->assertNull(GeneratedLoginId::parse('ADM-0001', 'SA'));
        $this->assertNull(GeneratedLoginId::parse('SA-1', 'SA'));
        $this->assertNull(GeneratedLoginId::parse('SA-00001', 'SA'));
        $this->assertNull(GeneratedLoginId::parse('sa-0001', 'SA'));
        $this->assertNull(GeneratedLoginId::parse('SA-0000', 'SA'));
        $this->assertNull(GeneratedLoginId::parse('SA-999999999999999999999999', 'SA'));
    }
}
