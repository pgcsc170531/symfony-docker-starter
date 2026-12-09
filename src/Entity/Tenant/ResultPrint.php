<?php

namespace App\Entity\Tenant;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One report card handed out on paper.
 *
 * The parent portal is the live record; a printed card is a physical copy the
 * school gives a pupil to take home. The school needs to know how many copies
 * left the office, and which run they belonged to, so a lost card can be traced
 * and a reprint is a deliberate act rather than an accident.
 *
 * A print run is one "Print all" action for a class: every pupil on that run
 * shares the same `run_ref`, which is how "printed 3 times" is counted without
 * storing a separate batch table.
 */
#[ORM\Entity]
#[ORM\Table(name: 'result_print')]
#[ORM\Index(name: 'IDX_result_print_class_term', columns: ['classroom_id', 'term_id'])]
class ResultPrint
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Classroom::class)]
    #[ORM\JoinColumn(name: 'classroom_id', nullable: false, onDelete: 'CASCADE')]
    private ?Classroom $classroom = null;

    #[ORM\ManyToOne(targetEntity: Term::class)]
    #[ORM\JoinColumn(name: 'term_id', nullable: false, onDelete: 'CASCADE')]
    private ?Term $term = null;

    #[ORM\ManyToOne(targetEntity: Student::class)]
    #[ORM\JoinColumn(name: 'student_id', nullable: false, onDelete: 'CASCADE')]
    private ?Student $student = null;

    /** Shared by every card issued in the same print action. */
    #[ORM\Column(name: 'run_ref', length: 36)]
    private string $runRef;

    /** Kept as text, like ReportArchive: an admin login may have no Staff row. */
    #[ORM\Column(name: 'printed_by', length: 180, nullable: true)]
    private ?string $printedBy = null;

    #[ORM\Column(name: 'printed_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $printedAt;

    public function __construct()
    {
        $this->printedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getClassroom(): ?Classroom { return $this->classroom; }
    public function setClassroom(Classroom $classroom): static { $this->classroom = $classroom; return $this; }

    public function getTerm(): ?Term { return $this->term; }
    public function setTerm(Term $term): static { $this->term = $term; return $this; }

    public function getStudent(): ?Student { return $this->student; }
    public function setStudent(Student $student): static { $this->student = $student; return $this; }

    public function getRunRef(): string { return $this->runRef; }
    public function setRunRef(string $runRef): static { $this->runRef = $runRef; return $this; }

    public function getPrintedBy(): ?string { return $this->printedBy; }
    public function setPrintedBy(?string $printedBy): static { $this->printedBy = $printedBy; return $this; }

    public function getPrintedAt(): \DateTimeImmutable { return $this->printedAt; }
    public function setPrintedAt(\DateTimeImmutable $printedAt): static { $this->printedAt = $printedAt; return $this; }
}
