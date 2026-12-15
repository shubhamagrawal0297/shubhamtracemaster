<?php

namespace Tests\Unit;

use App\Support\LabelCodeAvailability;
use Tests\TestCase;

class LabelCodeAvailabilityTest extends TestCase
{
    public function test_assert_available_passes_for_blank_code(): void
    {
        LabelCodeAvailability::assertAvailable('');
        $this->assertFalse(LabelCodeAvailability::isTaken(''));
    }

    public function test_is_taken_returns_false_for_unused_code(): void
    {
        $this->assertFalse(LabelCodeAvailability::isTaken('UNUSED-LABEL-' . uniqid('', true)));
    }

    public function test_duplicate_message_is_user_friendly(): void
    {
        $this->assertStringContainsString('nomenclature pattern', LabelCodeAvailability::DUPLICATE_MESSAGE);
        $this->assertStringContainsString('serial reset', LabelCodeAvailability::DUPLICATE_MESSAGE);
    }
}
