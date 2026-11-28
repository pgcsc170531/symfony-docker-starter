<?php

namespace App\Entity\Tenant;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Money the school owes back to a family.
 *
 * Created when an ONLINE payment is reversed: the gateway money is already in
 * the school's account, so undoing the receipt must give it back. For now the
 * payout is a bank transfer made by management, not an automatic gateway
 * refund — Paystack refunds take time to settle, and a bursar needs to see a
 * list of what is owed and tick each one off.
 *
 * Cash / POS / transfer payments at the desk never create one of these: the
 * cash is handed back there and then.
 */
#[ORM\Entity]
#[ORM\Table(name: 'refund_request')]
class RefundRequest
{
    public const STATUS_PENDING  = 'PENDING';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_PAID     = 'PAID';
    public const STATUS_REJECTED = 'REJECTED';

    public const STATUSES = [
        self::STATUS_PENDING => 'Awaiting approval',
        self::STATUS_APPROVED => 'Approved — pay the parent',
        self::STATUS_PAID => 'Paid',
        self::STATUS_REJECTED => 'Rejected',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** The reversed payment this refund belongs to. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'CASCADE')]
    private ?Payment $payment = null;

    /** What the family is owed back — the reversed payment's amount. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private string $amount = '0.00';

    /** Why the payment was reversed. Chosen by whoever reversed it. */
    #[ORM\Column(type: Types::TEXT)]
    private ?string $reason = null;

    #[ORM\Column(length: 20, options: ['default' => 'PENDING'])]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(name: 'requested_by', length: 180, nullable: true)]
    private ?string $requestedBy = null;

    #[ORM\Column(name: 'requested_at')]
    private \DateTimeImmutable $requestedAt;

    #[ORM\Column(name: 'approved_by', length: 180, nullable: true)]
    private ?string $approvedBy = null;

    #[ORM\Column(name: 'approved_at', nullable: true)]
    private ?\DateTimeImmutable $approvedAt = null;

    /** Who transferred the money to the family, and when. */
    #[ORM\Column(name: 'settled_by', length: 180, nullable: true)]
    private ?string $settledBy = null;

    #[ORM\Column(name: 'settled_at', nullable: true)]
    private ?\DateTimeImmutable $settledAt = null;

    /** The bank/transfer reference management used — the paper trail. */
    #[ORM\Column(name: 'transfer_reference', length: 120, nullable: true)]
    private ?string $transferReference = null;

    #[ORM\Column(name: 'rejection_reason', type: Types::TEXT, nullable: true)]
    private ?string $rejectionReason = null;

    public function __construct()
    {
        $this->requestedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getPayment(): ?Payment { return $this->payment; }
    public function setPayment(Payment $payment): static { $this->payment = $payment; return $this; }

    public function getAmount(): string { return $this->amount; }
    public function setAmount(string $amount): static { $this->amount = $amount; return $this; }

    public function getReason(): ?string { return $this->reason; }
    public function setReason(?string $reason): static { $this->reason = $reason; return $this; }

    public function getStatus(): string { return $this->status; }
    public function setStatus(string $status): static { $this->status = $status; return $this; }

    public function getRequestedBy(): ?string { return $this->requestedBy; }
    public function setRequestedBy(?string $requestedBy): static { $this->requestedBy = $requestedBy; return $this; }

    public function getRequestedAt(): \DateTimeImmutable { return $this->requestedAt; }

    public function getApprovedBy(): ?string { return $this->approvedBy; }
    public function getApprovedAt(): ?\DateTimeImmutable { return $this->approvedAt; }

    public function getSettledBy(): ?string { return $this->settledBy; }
    public function getSettledAt(): ?\DateTimeImmutable { return $this->settledAt; }

    public function getTransferReference(): ?string { return $this->transferReference; }

    public function getRejectionReason(): ?string { return $this->rejectionReason; }

    public function getStatusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** Nothing moves unless it is still waiting for a decision. */
    public function approve(string $by): bool
    {
        if ($this->status !== self::STATUS_PENDING) {
            return false;
        }

        $this->status = self::STATUS_APPROVED;
        $this->approvedBy = $by;
        $this->approvedAt = new \DateTimeImmutable();

        return true;
    }

    /** Only an approved refund may be paid, and only with a transfer reference. */
    public function markPaid(string $by, string $transferReference): bool
    {
        if ($this->status !== self::STATUS_APPROVED) {
            return false;
        }

        $reference = trim($transferReference);
        if ($reference === '') {
            return false;
        }

        $this->status = self::STATUS_PAID;
        $this->settledBy = $by;
        $this->settledAt = new \DateTimeImmutable();
        $this->transferReference = mb_substr($reference, 0, 120);

        return true;
    }

    public function reject(string $by, string $reason): bool
    {
        if (!in_array($this->status, [self::STATUS_PENDING, self::STATUS_APPROVED], true)) {
            return false;
        }

        $clean = trim($reason);
        if ($clean === '') {
            return false;
        }

        $this->status = self::STATUS_REJECTED;
        $this->rejectionReason = mb_substr($clean, 0, 500);
        $this->approvedBy = $by;

        return true;
    }
}
