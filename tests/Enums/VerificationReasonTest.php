<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Enums;

use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Enums\VerificationReason;

class VerificationReasonTest extends TestCase
{
    public function test_an_unknown_code_is_null_and_never_throws(): void
    {
        $this->assertNull(VerificationReason::tryFrom('future.check.not_invented_yet'));
    }

    public function test_outcome_and_scope_of_a_known_code(): void
    {
        $reason = VerificationReason::tryFrom('aml.blocklist.face_match');

        $this->assertSame(VerificationReason::AML_BLOCKLIST_FACE_MATCH, $reason);
        $this->assertSame('declined', $reason->outcome());
        $this->assertSame(VerificationReason::OUTCOME_DECLINED, $reason->outcome());
        $this->assertSame('aml', $reason->scope());
    }

    public function test_a_resubmission_reason_has_the_resubmission_outcome(): void
    {
        $resubmissions = array_filter(VerificationReason::cases(), static fn (VerificationReason $r): bool => $r->outcome() === VerificationReason::OUTCOME_RESUBMISSION);

        $this->assertNotEmpty($resubmissions);
    }

    public function test_a_code_with_dots_becomes_an_upper_case_name(): void
    {
        $this->assertSame('DOCUMENT_FRONT_SPOOF_SCREEN_SUSPECTED', VerificationReason::from('document.front.spoof.screen_suspected')->name);
    }
}
