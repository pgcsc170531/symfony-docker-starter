<?php

namespace App\Entity\Tenant;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Manual attendance totals for one pupil, one term.
 *
 * Used only while the school's report-card attendance mode is "Manual totals":
 * a form teacher enters days present and days absent, the card multiplies each
 * by two (morning + afternoon sittings) and uses the school calendar for the
 * opening total. The daily register remains untouched, so switching back to
 * register mode next term is a settings change, not a data conversion.
 */
#[ORM\Entity]
#[ORM\Table(name: 'student_term_attendance')]
#[ORM\UniqueConstraint(name: 'uniq_student_term_attendance', columns: ['student_id', 'term_id'])]
#[ORM\Index(name: 'idx_student_term_attendance_term', columns: ['term_id'])]
class StudentTermAttendance
{
    public const SESSIONS_PER_DAY = 2;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Student::class)]
    #[ORM\JoinColumn(name: 'student_id', nullable: false, onDelete: 'CASCADE')]
    private ?Student $student = null;

    #[ORM\ManyToOne(targetEntity: Term::class)]
    #[ORM\JoinColumn(name: 'term_id', nullable: false, onDelete: 'CASCADE')]
    private ?Term $term = null;

    #[ORM\Column(name: 'present_days')]
    private int $presentDays = 0;

    #[ORM\Column(name: 'absent_days')]
    private int $absentDays = 0;

    #[ORM\ManyToOne(targetEntity: Staff::class)]
    #[ORM\JoinColumn(name: 'recorded_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?Staff $recordedBy = null;

    #[ORM\Column(name: 'updated_by', length: 180, nullable: true)]
    private ?string $updatedBy = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getStudent(): ?Student { return $this->student; }
    public function setStudent(Student $student): static { $this->student = $student; return $this; }

    public function getTerm(): ?Term { return $this->term; }
    public function setTerm(Term $term): static { $this->term = $term; return $this; }

    public function getPresentDays(): int { return $this->presentDays; }
    public function setPresentDays(int $days): static { $this->presentDays = max(0, $days); return $this; }

    public function getAbsentDays(): int { return $this->absentDays; }
    public function setAbsentDays(int $days): static { $this->absentDays = max(0, $days); return $this; }

    public function getRecordedBy(): ?Staff { return $this->recordedBy; }
    public function setRecordedBy(?Staff $staff): static { $this->recordedBy = $staff; return $this; }

    public function getUpdatedBy(): ?string { return $this->updatedBy; }
    public function getUpdatedAt(): ?\DateTimeImmutable { return $this->updatedAt; }

    public function touch(?Staff $staff, string $actor): static
    {
        $this->recordedBy = $staff;
        $this->updatedBy = $actor;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
