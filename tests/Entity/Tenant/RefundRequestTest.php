<?php

namespace App\Tests\Entity\Tenant;

use App\Entity\Tenant\Payment;
use App\Entity\Tenant\RefundRequest;
use PHPUnit\Framework\TestCase;

/**
 * A refund is a queue with rules: approve before paying, a written reason to
 * reject, and no payout without a transfer reference. These are the rules that
 * stop money leaving the school twice.
 */
final class RefundRequestTest extends TestCase
{
    public function testItStartsAwaitingApproval(): void
    {
        $refund = $this->refund(15_000.0);

        self::assertSame(RefundRequest::STATUS_PENDING, $refund->getStatus());
        self::assertSame('Awaiting approval', $refund->getStatusLabel());
        self::assertNull($refund->getApprovedAt());
    }

    public function testOnlyAPendingRefundCanBeApproved(): void
    {
        $refund = $this->refund(15_000.0);

        self::assertTrue($refund->approve('principal@school.ng'));
        self::assertSame(RefundRequest::STATUS_APPROVED, $refund->getStatus());
        self::assertSame('principal@school.ng', $refund->getApprovedBy());
        self::assertNotNull($refund->getApprovedAt());

        // Approving twice would rewrite who approved it.
        self::assertFalse($refund->approve('someone.else@school.ng'));
        self::assertSame('principal@school.ng', $refund->getApprovedBy());
    }

    public function testItCannotBePaidBeforeApproval(): void
    {
        $refund = $this->refund(15_000.0);

        self::assertFalse($refund->markPaid('bursar@school.ng', 'TRF-001'));
        self::assertSame(RefundRequest::STATUS_PENDING, $refund->getStatus());
    }

    public function testItNeedsATransferReferenceToBeMarkedPaid(): void
    {
        $refund = $this->refund(15_000.0);
        $refund->approve('principal@school.ng');

        self::assertFalse($refund->markPaid('bursar@school.ng', '   '));
        self::assertSame(RefundRequest::STATUS_APPROVED, $refund->getStatus());

        self::assertTrue($refund->markPaid('bursar@school.ng', ' TRF-0099 '));
        self::assertSame(RefundRequest::STATUS_PAID, $refund->getStatus());
        self::assertSame('TRF-0099', $refund->getTransferReference());
        self::assertSame('bursar@school.ng', $refund->getSettledBy());
        self::assertNotNull($refund->getSettledAt());
    }

    public function testRejectingNeedsAReason(): void
    {
        $refund = $this->refund(15_000.0);

        self::assertFalse($refund->reject('principal@school.ng', ''));
        self::assertSame(RefundRequest::STATUS_PENDING, $refund->getStatus());

        self::assertTrue($refund->reject('principal@school.ng', 'The family was refunded in cash at the desk.'));
        self::assertSame(RefundRequest::STATUS_REJECTED, $refund->getStatus());
        self::assertSame('The family was refunded in cash at the desk.', $refund->getRejectionReason());
    }

    public function testAPaidRefundCannotBeRejectedAfterwards(): void
    {
        $refund = $this->refund(15_000.0);
        $refund->approve('principal@school.ng');
        $refund->markPaid('bursar@school.ng', 'TRF-1');

        self::assertFalse($refund->reject('principal@school.ng', 'Too late'));
        self::assertSame(RefundRequest::STATUS_PAID, $refund->getStatus());
    }

    private function refund(float $amount): RefundRequest
    {
        return (new RefundRequest())
            ->setPayment(new Payment())
            ->setAmount(number_format($amount, 2, '.', ''))
            ->setReason('Reversed by mistake.')
            ->setRequestedBy('head@school.ng');
    }
}
