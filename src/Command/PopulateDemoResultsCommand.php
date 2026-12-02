<?php

namespace App\Command;

use App\Entity\Tenant\Term;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Fills a demo term with realistic, deterministic results for every pupil and
 * subject. Development/demo only — it overwrites existing component scores.
 *
 * Run:
 *   php bin/console app:demo:populate-results --term=1 --approve
 */
#[AsCommand(
    name: 'app:demo:populate-results',
    description: 'Populate realistic demo scores for all pupils and subjects in a term',
)]
final class PopulateDemoResultsCommand extends Command
{
    public function __construct(private EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('term', null, InputOption::VALUE_REQUIRED, 'Term id (defaults to the active term)')
            ->addOption('classroom', null, InputOption::VALUE_REQUIRED, 'Limit to one classroom id')
            ->addOption('approve', null, InputOption::VALUE_NONE, 'Final-approve every class subject after populating');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $conn = $this->em->getConnection();

        $termId = (int) $input->getOption('term');
        $term = $termId > 0
            ? $this->em->getRepository(Term::class)->find($termId)
            : $this->em->getRepository(Term::class)->findOneBy(['isActive' => true]);

        if (!$term) {
            $io->error('No term found. Pass --term=<id> or activate a term.');
            return Command::FAILURE;
        }

        $sessionId = $term->getSession()?->getId();
        if (!$sessionId) {
            $io->error('The term has no session.');
            return Command::FAILURE;
        }

        $classroomFilter = (int) $input->getOption('classroom');

        /** @var list<array{id: int, classroom_id: int, subject_id: int, subject_name: string}> $classSubjects */
        $sql = 'SELECT cs.id, cs.classroom_id, cs.subject_id, s.name AS subject_name
                  FROM class_subject cs
                  INNER JOIN subject s ON s.id = cs.subject_id
                 WHERE cs.session_id = :session';
        $params = ['session' => $sessionId];
        if ($classroomFilter > 0) {
            $sql .= ' AND cs.classroom_id = :classroom';
            $params['classroom'] = $classroomFilter;
        }
        $classSubjects = $conn->fetchAllAssociative($sql, $params);

        if ($classSubjects === []) {
            $io->error('No class subjects found for this session.');
            return Command::FAILURE;
        }

        $rosters = $this->rosters($conn, (int) $sessionId);
        $schemes = $this->schemes($conn, (int) $term->getId());
        $subjectOffsets = [
            'Mathematics' => 6,
            'Basic Science' => -6,
            'Computer Studies' => 2,
            'Agricultural Science' => -3,
            'English Language' => 3,
            'Hausa Language' => 1,
            'Social Studies' => -1,
            'Civic Education' => 2,
            'Business Studies' => 0,
            'Islamic Studies' => 1,
        ];

        $conn->beginTransaction();
        try {
            $statement = $conn->prepare(
                'INSERT INTO result_component_score
                    (student_id, class_subject_id, term_id, component, score, status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE score = VALUES(score), status = VALUES(status), updated_at = NOW()'
            );

            $rows = 0;
            $uniqueStudents = [];
            foreach ($classSubjects as $classSubject) {
                $classroomId = (int) $classSubject['classroom_id'];
                $students = $rosters[$classroomId] ?? [];
                if ($students === []) {
                    continue;
                }

                $scheme = $this->resolveScheme($schemes, $classroomId, (int) $classSubject['subject_id']);
                $components = $this->components($scheme);
                $offset = $subjectOffsets[$classSubject['subject_name']] ?? 0;

                foreach ($students as $studentId) {
                    $uniqueStudents[$studentId] = true;
                    // A stable base ability, so rerunning the command gives the same story.
                    $base = 38 + (crc32('student-' . $studentId) % 41); // 38..78

                    foreach ($components as $component => $max) {
                        $noise = (crc32($studentId . '-' . $classSubject['id'] . '-' . $component) % 13) - 6;
                        $percent = max(18, min(98, $base + $offset + $noise));
                        $score = (int) round($percent / 100 * $max);

                        $statement->bindValue(1, $studentId);
                        $statement->bindValue(2, (int) $classSubject['id']);
                        $statement->bindValue(3, (int) $term->getId());
                        $statement->bindValue(4, $component);
                        $statement->bindValue(5, $score);
                        $statement->bindValue(6, 'submitted');
                        $statement->executeStatement();
                        $rows++;
                    }
                }
            }

            if ($input->getOption('approve')) {
                $approve = $conn->prepare(
                    "INSERT INTO result_approval
                        (class_subject_id, term_id, form_teacher_status, hod_status, year_group_status,
                         form_teacher_at, hod_at, year_group_at)
                     VALUES (?, ?, 'approved', 'approved', 'approved', NOW(), NOW(), NOW())
                     ON DUPLICATE KEY UPDATE
                        form_teacher_status = 'approved', hod_status = 'approved', year_group_status = 'approved',
                        form_teacher_at = NOW(), hod_at = NOW(), year_group_at = NOW()"
                );
                foreach ($classSubjects as $classSubject) {
                    $approve->bindValue(1, (int) $classSubject['id']);
                    $approve->bindValue(2, (int) $term->getId());
                    $approve->executeStatement();
                }
            }

            // Remarks and behaviour: a demo card is only complete when every
            // section carries something, not just the marks.
            $this->seedRemarksAndBehaviour($conn, (int) $term->getId());

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            $io->error('Population failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Populated %d component scores for %d pupils across %d class subjects in %s.%s',
            $rows,
            count($uniqueStudents),
            count($classSubjects),
            $term->getName(),
            $input->getOption('approve') ? ' Term final-approved.' : ''
        ));

        return Command::SUCCESS;
    }

    /**
     * Form teacher / HOD / principal remarks and behaviour ratings for every
     * pupil, chosen from the same stable "ability" the marks use.
     */
    private function seedRemarksAndBehaviour(Connection $conn, int $termId): void
    {
        $students = $conn->fetchFirstColumn('SELECT id FROM student ORDER BY id');
        $traits = $conn->fetchFirstColumn('SELECT id FROM behaviour_trait ORDER BY id');

        $remark = $conn->prepare(
            "INSERT INTO student_term_remark
                (student_id, term_id, text, hod_text, principal_text, updated_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 'Demo seeder', NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                text = VALUES(text), hod_text = VALUES(hod_text),
                principal_text = VALUES(principal_text), updated_at = NOW()"
        );

        $rating = $conn->prepare(
            "INSERT INTO behaviour_rating
                (student_id, term_id, trait_id, score, rated_at, updated_by, updated_at)
             VALUES (?, ?, ?, ?, NOW(), 'Demo seeder', NOW())
             ON DUPLICATE KEY UPDATE score = VALUES(score), updated_at = NOW()"
        );

        foreach ($students as $studentId) {
            $studentId = (int) $studentId;
            $ability = 38 + (crc32('student-' . $studentId) % 41); // 38..78
            [$form, $hod, $principal] = $this->remarkTexts($ability);

            $remark->bindValue(1, $studentId);
            $remark->bindValue(2, $termId);
            $remark->bindValue(3, $form);
            $remark->bindValue(4, $hod);
            $remark->bindValue(5, $principal);
            $remark->executeStatement();

            foreach ($traits as $traitId) {
                // 3..5, stable per pupil and trait, so the dots tell a story.
                $score = 3 + (crc32($studentId . '-' . (int) $traitId) % 3);
                $rating->bindValue(1, $studentId);
                $rating->bindValue(2, $termId);
                $rating->bindValue(3, (int) $traitId);
                $rating->bindValue(4, $score);
                $rating->executeStatement();
            }
        }
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function remarkTexts(int $ability): array
    {
        if ($ability >= 72) {
            return [
                'An excellent result. Keep up the hard work and maintain this standard.',
                'A strong performance across all the subjects. Well done.',
                'An outstanding term. We look forward to even better next term.',
            ];
        }

        if ($ability >= 60) {
            return [
                'A very good result. A little more consistency will take you to the top.',
                'Good progress this term. Keep the momentum going.',
                'A commendable effort. We expect continued improvement next term.',
            ];
        }

        if ($ability >= 50) {
            return [
                'A fair result. More attention to homework will improve your grades.',
                'You can do better with regular revision and class participation.',
                'An average term. Greater focus next term will pay off.',
            ];
        }

        return [
            'You need to work much harder next term. Seek help in your weak subjects.',
            'The result is below expectation. A steady study routine is required.',
            'More effort is needed next term. Please see your form teacher for guidance.',
        ];
    }

    /** @return array<int, list<int>> classroomId => studentIds */
    private function rosters(Connection $conn, int $sessionId): array
    {
        $rows = $conn->fetchAllAssociative(
            'SELECT student_id, classroom_id FROM enrollment WHERE session_id = :session',
            ['session' => $sessionId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['classroom_id']][] = (int) $row['student_id'];
        }

        if ($out === []) {
            $rows = $conn->fetchAllAssociative(
                'SELECT id, current_classroom_id FROM student WHERE current_classroom_id IS NOT NULL'
            );
            foreach ($rows as $row) {
                $out[(int) $row['current_classroom_id']][] = (int) $row['id'];
            }
        }

        return $out;
    }

    /**
     * @return array<string, array<string, int|string>>
     */
    private function schemes(Connection $conn, int $termId): array
    {
        $rows = $conn->fetchAllAssociative(
            'SELECT classroom_id, subject_id, ca_count, exam_mode, ca_max, theory_max, practical_max
               FROM assessment_scheme
              WHERE term_id = :term',
            ['term' => $termId]
        );

        $out = [];
        foreach ($rows as $row) {
            $key = ($row['classroom_id'] ?? 'all') . ':' . ($row['subject_id'] ?? 'all');
            $out[$key] = $row;
        }

        return $out;
    }

    /**
     * @param array<string, array<string, int|string>> $schemes
     *
     * @return array{ca_count: int, exam_mode: string, ca_max: int, theory_max: int, practical_max: int}
     */
    private function resolveScheme(array $schemes, int $classroomId, int $subjectId): array
    {
        $candidates = [
            $classroomId . ':' . $subjectId,
            $classroomId . ':all',
            'all:all',
        ];

        foreach ($candidates as $key) {
            if (isset($schemes[$key])) {
                $row = $schemes[$key];
                return [
                    'ca_count' => (int) $row['ca_count'],
                    'exam_mode' => (string) $row['exam_mode'],
                    'ca_max' => (int) $row['ca_max'],
                    'theory_max' => (int) $row['theory_max'],
                    'practical_max' => (int) $row['practical_max'],
                ];
            }
        }

        return [
            'ca_count' => 3,
            'exam_mode' => 'single',
            'ca_max' => 20,
            'theory_max' => 60,
            'practical_max' => 40,
        ];
    }

    /**
     * @param array{ca_count: int, exam_mode: string, ca_max: int, theory_max: int, practical_max: int} $scheme
     *
     * @return array<string, int>
     */
    private function components(array $scheme): array
    {
        $out = [];
        for ($i = 1; $i <= $scheme['ca_count']; $i++) {
            $out['ca' . $i] = $scheme['ca_max'];
        }
        $out['theory'] = $scheme['theory_max'];
        if ($scheme['exam_mode'] === 'dual') {
            $out['practical'] = $scheme['practical_max'];
        }

        return $out;
    }
}
