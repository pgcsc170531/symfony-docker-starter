<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\DepartmentHead;
use App\Entity\Tenant\FormTeacher;
use App\Entity\Tenant\Guardian;
use App\Entity\Tenant\School;
use App\Entity\Tenant\Session;
use App\Entity\Tenant\Staff;
use App\Entity\Tenant\Term;
use App\Entity\Tenant\User;
use App\Entity\Tenant\YearGroupMaster;
use App\Form\StaffEditType;
use App\Form\StaffType;
use App\Service\Staff\StaffImporter;
use App\Service\Staff\StaffParentLinker;
use App\Service\Phone\PhoneMatcher;
use App\Service\Phone\PhoneNumber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/staff')]
#[IsGranted('ROLE_ADMIN')] // Only Principal can access
class StaffController extends AbstractController
{
    public function __construct(private readonly PhoneMatcher $phones)
    {
    }

    /**
     * What the role filter accepts.
     *
     * The first five are login roles. The last three are *assignments* — a form
     * teacher, an HOD or a year group master holds no extra login role, so
     * without this they were invisible in the only directory that lists staff.
     */
    private const ROLE_FILTERS = ['super', 'admin', 'admission', 'bursar', 'store', 'teacher', 'hod', 'form', 'ygm'];

    #[Route('/', name: 'app_tenant_staff_index', methods: ['GET'])]
    public function index(Request $request, EntityManagerInterface $entityManager): Response
    {
        $q = trim((string) $request->query->get('q', ''));
        $role = (string) $request->query->get('role', '');
        if (!in_array($role, self::ROLE_FILTERS, true)) {
            $role = '';
        }

        // List only staff accounts (exclude parents and any non-staff users)
        $allUsers = $entityManager->getRepository(User::class)->findAll();
        $users = array_values(array_filter(
            $allUsers,
            fn (User $user) => $this->isStaffAccount($user)
        ));
        $total = count($users);

        $assignments = $this->assignmentMap($entityManager);
        $staffIds = $this->staffIdByUser($entityManager);
        $needle = $q === '' ? '' : mb_strtolower($q);

        $users = array_values(array_filter($users, function (User $user) use ($role, $needle, $assignments, $staffIds): bool {
            $staffId = $staffIds[(int) $user->getId()] ?? null;
            $mine = $staffId !== null ? ($assignments[$staffId] ?? []) : [];

            if ($role !== '' && !$this->matchesRole($user, $role, $mine)) {
                return false;
            }

            if ($needle === '') {
                return true;
            }

            // Search what is on the row, including the assignment names — typing
            // "Sciences" should find the HOD, and "JSS 1A" should find the form
            // teacher, without the office knowing which table that lives in.
            $haystack = mb_strtolower(implode(' ', array_filter([
                $user->getFullName(),
                $user->getEmail(),
                $mine['form'] ?? null,
                $mine['hod'] ?? null,
                $mine['ygm'] ?? null,
            ])));

            return str_contains($haystack, $needle);
        }));

        return $this->render('tenant/staff/index.html.twig', [
            'users' => $users,
            'assignments' => $assignments,
            'staffIds' => $staffIds,
            'q' => $q,
            'role' => $role,
            'total' => $total,
        ]);
    }

    #[Route('/new', name: 'app_tenant_staff_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher
    ): Response {
        $user = new User();

        // Everyone starts as a class teacher. The office can promote the person
        // afterwards; the role dropdown no longer starts on an empty option that
        // only failed after the form was submitted.
        $user->setRoles([User::ROLE_TEACHER]);

        $form = $this->createForm(StaffType::class, $user, [
            'allow_super_admin' => $this->isGranted('ROLE_TENANT_SUPER_ADMIN'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $phone = preg_replace('/\D+/', '', (string) $form->get('phone')->getData()) ?? '';
            $email = mb_strtolower(trim((string) $user->getEmail()));

            // The office has told us this person is already a parent here.
            // That is a statement of fact we can check: if nothing matches, say
            // so instead of quietly opening the second login they asked us to
            // avoid.
            $theyAreParent = (bool) $form->get('existingParent')->getData();

            // The phone is the login when no inbox was given — same derivation
            // the student importer uses for parents.
            if ($email === '') {
                if ($phone === '') {
                    $form->get('email')->addError(new FormError(
                        'Give a phone number or an email address — the account signs in with one of them.'
                    ));
                } else {
                    $email = PhoneNumber::loginEmail(PhoneNumber::national($phone));
                }
            }

            // An existing parent is often the person being hired. Resolve them
            // before the branch below, so a phone-only submission continues with
            // their login instead of refusing it or opening a second account.
            //
            // Either contact is enough: the same LOGIN address (any spelling of a
            // phone-derived one), the same phone on their family record, or the
            // same email on their family record. The office does not always know
            // which of the three they typed last year.
            $existing = null;
            $existingFromGuardian = false;
            $ambiguousContact = false;

            if ($email !== '') {
                $existing = $this->findExistingLogin($entityManager, $email);

                // The parent's login may be a real inbox (ada@gmail.com), so the
                // derived 803…@edus.ng will not match it. The guardian record is
                // the reliable link between a phone and the person.
                if ($existing === null && $phone !== '') {
                    $guardians = $this->guardiansForPhone($entityManager, $phone);

                    if (count($guardians) > 1) {
                        // A handset can be shared by two families. Never guess which
                        // person the office meant — ask for the staff email instead.
                        $ambiguousContact = true;
                        $form->get('email')->addError(new FormError(
                            'That phone number belongs to more than one family. Enter this staff member’s email address instead.'
                        ));
                    } elseif (count($guardians) === 1 && $guardians[0]->getUser() !== null) {
                        $existing = $guardians[0]->getUser();
                        $existingFromGuardian = true;
                    }
                }

                // The office may only know the family's contact address — the one
                // typed on the admission form, which was never their login. Same
                // email is the same person just as much as the same phone is.
                if ($existing === null && !$ambiguousContact) {
                    $guardians = $this->guardiansForEmail($entityManager, $email);

                    if (count($guardians) > 1) {
                        $ambiguousContact = true;
                        $form->get('email')->addError(new FormError(
                            'That email address is shared by more than one family. Enter this staff member’s phone number instead.'
                        ));
                    } elseif (count($guardians) === 1 && $guardians[0]->getUser() !== null) {
                        $existing = $guardians[0]->getUser();
                        $existingFromGuardian = true;
                    }
                }
            }

            if ($email === '' || $ambiguousContact) {
                // Already reported above; fall through to re-render.
            } elseif ($existing !== null) {
                /*
                 * A teacher is very often already a parent here: their child was
                 * admitted first, so the phone number is already a login. Refusing
                 * the second job because the address is taken locked the school out
                 * of ever registering that teacher. Give the existing login a staff
                 * profile instead and leave its password alone — it is the person's
                 * own, and resetting it would lock them out of their children.
                 *
                 * The Staff row is looked up through the repository rather than
                 * User::$staff: the inverse side may not be hydrated yet, and this
                 * decision must not create a second profile for the same person.
                 */
                $alreadyStaff = $entityManager->getRepository(Staff::class)->findOneBy(['user' => $existing]) !== null;

                if ($alreadyStaff) {
                    $form->get('email')->addError(new FormError(sprintf('Another staff account already uses %s.', $email)));
                } elseif ($existing->getStudent() !== null
                    || (!$existingFromGuardian && !in_array('ROLE_PARENT', $existing->getRoles(), true))) {
                    // A pupil login, or some other account, must not silently gain
                    // a staff role from a typo in the office. A login found through
                    // a guardian record is a parent by definition.
                    $form->get('email')->addError(new FormError(sprintf(
                        '%s already belongs to a non-parent account. Use a different phone number or email address.',
                        $email
                    )));
                } else {
                    $role = current(array_filter($user->getRoles(), static fn (string $r): bool => $r !== 'ROLE_USER'))
                        ?: User::ROLE_TEACHER;

                    // The office typed an address this person can actually read.
                    // The parent login was found through the *guardian* record, so
                    // its own address may be the derived 803…@edus.ng — keeping
                    // that would leave the teacher unable to receive a reset mail.
                    // Attach the real address when it is free; the password and
                    // every family record stay exactly where they are.
                    $addressChanged = false;
                    if ($existingFromGuardian
                        && $email !== ''
                        && strcasecmp($email, (string) $existing->getEmail()) !== 0
                        && $this->findExistingLogin($entityManager, $email) === null) {
                        $previousAddress = (string) $existing->getEmail();
                        $existing->setEmail($email);
                        $addressChanged = true;

                        // The family record carries its own contact address, and
                        // every parent-facing email is sent to it. Left behind on
                        // the old derived address, the teacher would still never
                        // receive anything the school sends their family.
                        foreach ($entityManager->getRepository(Guardian::class)->findBy(['user' => $existing]) as $guardian) {
                            if (strcasecmp((string) $guardian->getEmail(), $previousAddress) === 0) {
                                $guardian->setEmail($email);
                            }
                        }
                    }

                    $existing->setRoles(User::staffRoles($role, array_merge($existing->getRoles(), ['ROLE_PARENT'])));
                    $existing->setFullName($existing->getFullName() ?: (string) $user->getFullName());
                    $this->attachSchool($entityManager, $existing);

                    $staff = new Staff();
                    $staff->setUser($existing)
                        ->setPhone($phone !== '' ? $phone : null)
                        ->setAddress($this->cleanOrNull($form->get('address')->getData(), 255))
                        ->setEmployeeNumber($this->cleanOrNull($form->get('employeeNumber')->getData(), 50))
                        ->setTitle(StaffImporter::titleFor('', $role));
                    $entityManager->persist($staff);

                    // The parent record may exist with this phone but no login.
                    // Claim it, or the person would be two unrelated accounts.
                    $this->linkUnclaimedGuardian($entityManager, $existing, $phone, $email);

                    $entityManager->flush();

                    $this->addFlash('success', $addressChanged
                        ? sprintf(
                            '%s is now also a staff member. Their existing parent login was kept, and now signs in as %s as well.',
                            $existing->getFullName(),
                            $email
                        )
                        : sprintf(
                            '%s is now also a staff member. Their existing parent login and password were kept.',
                            $existing->getFullName()
                        ));
                    return $this->redirectToRoute('app_tenant_staff_index');
                }
            } elseif ($theyAreParent) {
                // They told us this person is a parent here, but no parent login
                // answered to that phone number or email. Creating a staff account
                // now is exactly the split login the box exists to prevent.
                $form->get('existingParent')->addError(new FormError(
                    'No parent account matches that phone number or email. Check the number with the parent, '
                    . 'or untick the box to create a new staff account.'
                ));
            } else {
                $user->setEmail($email);

                $plainPassword = trim((string) $form->get('plainPassword')->getData());
                $usingDefault = $plainPassword === '';

                // A password the person did not choose is a doorway, not a
                // credential: they are stopped at the door and asked for their own.
                $user->setMustChangePassword($usingDefault);
                $user->setPassword($passwordHasher->hashPassword(
                    $user,
                    $usingDefault ? StaffImporter::DEFAULT_PASSWORD : $plainPassword
                ));

                $entityManager->persist($user);

                // A teacher is very often already on file as a parent (an old
                // application, an earlier admission). Give that guardian row this
                // login and ROLE_PARENT, so sign-in offers both portals.
                $this->linkUnclaimedGuardian($entityManager, $user, $phone, $email);

                $role = current(array_filter($user->getRoles(), static fn (string $r): bool => $r !== 'ROLE_USER'))
                    ?: User::ROLE_TEACHER;

                // A Super Admin added here gets the same stored role set as the
                // account created with the school — ROLE_ADMIN and ROLE_BURSAR
                // travel with ROLE_TENANT_SUPER_ADMIN so direct role checks and
                // existing reports treat both accounts alike.
                $user->setRoles(User::staffRoles($role, $user->getRoles()));
                $this->attachSchool($entityManager, $user);

                // Link a Staff profile so the user appears in academic assignments.
                $staff = new Staff();
                $staff->setUser($user)
                    ->setPhone($phone !== '' ? $phone : null)
                    ->setAddress($this->cleanOrNull($form->get('address')->getData(), 255))
                    ->setEmployeeNumber($this->cleanOrNull($form->get('employeeNumber')->getData(), 50))
                    ->setTitle(StaffImporter::titleFor('', $role));
                $entityManager->persist($staff);

                $entityManager->flush();

                $this->addFlash('success', $usingDefault
                    ? sprintf('%s created. Sign in as %s with the default password %s — they will be asked to change it.', $user->getFullName(), $email, StaffImporter::DEFAULT_PASSWORD)
                    : sprintf('%s created.', $user->getFullName()));

                return $this->redirectToRoute('app_tenant_staff_index');
            }
        }

        return $this->render('tenant/staff/new.html.twig', [
            'form' => $form,
        ]);
    }

    /**
     * Bulk registration from a CSV file.
     *
     * The same idea as the student import: one file, one click, every account
     * created with the shared default password, and a report of exactly which
     * rows were left alone and why. Staff are forced to change that password on
     * first sign-in (MustChangePasswordSubscriber), so handing out the same
     * password to a whole school is not the security problem it looks like.
     */
    #[Route('/import', name: 'app_tenant_staff_import', methods: ['GET', 'POST'])]
    public function import(Request $request, StaffImporter $importer): Response
    {
        $result = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('staff_import', (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'That form expired. Please try again.');

                return $this->redirectToRoute('app_tenant_staff_import');
            }

            $file = $request->files->get('csv_file');

            if (!$file instanceof UploadedFile || !$file->isValid()) {
                $this->addFlash('error', 'Choose a CSV file to upload.');

                return $this->redirectToRoute('app_tenant_staff_import');
            }

            try {
                $result = $importer->import($file);

                if ($result->created > 0) {
                    $message = sprintf(
                        '%d staff account%s created. Everyone signs in with %s and is asked to change it.',
                        $result->created,
                        $result->created === 1 ? '' : 's',
                        StaffImporter::DEFAULT_PASSWORD
                    );

                    if ($result->linked > 0) {
                        $message .= sprintf(
                            ' %d of them %s matched to an existing parent record, so the same sign-in offers both portals.',
                            $result->linked,
                            $result->linked === 1 ? 'was' : 'were'
                        );
                    }

                    $this->addFlash('success', $message);
                }

                if ($result->promoted > 0) {
                    $this->addFlash('success', sprintf(
                        '%d existing parent account%s %s given a staff profile — same login, and it now asks which portal to open. Their password was not touched.',
                        $result->promoted,
                        $result->promoted === 1 ? '' : 's',
                        $result->promoted === 1 ? 'was' : 'were'
                    ));
                }

                if ($result->skipped !== []) {
                    $this->addFlash('warning', sprintf(
                        '%d row%s skipped — see the list below.',
                        $result->skippedCount(),
                        $result->skippedCount() === 1 ? '' : 's'
                    ));
                }
            } catch (\Throwable $e) {
                /*
                 * 1366 is "Incorrect string value" — bytes the database cannot store,
                 * which in practice means the file was saved in Excel's ANSI encoding
                 * rather than UTF-8. Rows are decoded on the way in, so this is the
                 * last-resort message: say what to do, not what SQLSTATE says.
                 */
                if (str_contains($e->getMessage(), '1366') || stripos($e->getMessage(), 'Incorrect string value') !== false) {
                    $this->addFlash('error', 'That file contains characters this system cannot store — it was '
                        . 'most likely saved in the old ANSI encoding. Open it in Excel and save it as '
                        . '"CSV UTF-8 (Comma delimited)", then upload it again.');
                } else {
                    $this->addFlash('error', $e->getMessage());
                }
            }
        }

        return $this->render('tenant/staff/import.html.twig', [
            'result' => $result,
            'default_password' => StaffImporter::DEFAULT_PASSWORD,
            'columns' => StaffImporter::templateHeader(),
        ]);
    }

    /** The CSV to fill in — same header the importer parses. */
    #[Route('/import/template', name: 'app_tenant_staff_import_template', methods: ['GET'])]
    public function importTemplate(): Response
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, StaffImporter::templateHeader(), ',', '"', '\\');
        fputcsv($handle, ['Aisha Bello', '08031234567', '', '12 Kofar Kaura, Katsina', 'Class Teacher', 'STF-001'], ',', '"', '\\');
        fputcsv($handle, ['Musa Ibrahim', '08037654321', 'musa@school.com', '5 Sabon Gari, Katsina', 'Bursar', 'STF-002'], ',', '"', '\\');
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="staff-template.csv"',
        ]);
    }

    #[Route('/{id}/edit', name: 'app_tenant_staff_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(
        User $user,
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
        StaffParentLinker $parentLinker,
    ): Response {
        $this->assertCanManage($user);

        /** @var User|null $me */
        $me = $this->getUser();
        $isSelf = $me !== null && $me->getId() === $user->getId();

        // Captured before the form binds: the role dropdown replaces the stored
        // role array, and ROLE_PARENT / ROLE_HOD must survive that replacement.
        $existingRoles = $user->getRoles();

        $form = $this->createForm(StaffEditType::class, $user, [
            'allow_super_admin' => $this->isGranted('ROLE_TENANT_SUPER_ADMIN'),
            'lock_role' => $isSelf,
            'staff' => $user->getStaff(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $email = mb_strtolower(trim((string) $user->getEmail()));
            $user->setEmail($email);

            $role = current(array_filter($user->getRoles(), static fn (string $r): bool => $r !== 'ROLE_USER'))
                ?: User::ROLE_TEACHER;
            $user->setRoles(User::staffRoles($role, $existingRoles));
            $this->attachSchool($entityManager, $user);

            $clash = $this->findExistingLogin($entityManager, $email);
            if ($clash !== null && $clash->getId() !== $user->getId()) {
                $form->get('email')->addError(new FormError('Another account already uses that email address.'));
            } else {
                $plainPassword = $form->get('plainPassword')->getData();
                if (is_string($plainPassword) && $plainPassword !== '') {
                    $user->setPassword($passwordHasher->hashPassword($user, $plainPassword));
                }

                // Phone, home address and staff number live on the Staff profile.
                // A user without one (an old account) gets it here rather than
                // silently dropping what the office typed.
                $staff = $user->getStaff();
                if ($staff === null) {
                    $staff = new Staff();
                    $staff->setUser($user);
                    $entityManager->persist($staff);
                }

                $staff->setPhone(preg_replace('/\D+/', '', (string) $form->get('phone')->getData()) ?: null)
                    ->setAddress($this->cleanOrNull($form->get('address')->getData(), 255))
                    ->setEmployeeNumber($this->cleanOrNull($form->get('employeeNumber')->getData(), 50));

                $entityManager->flush();

                $this->addFlash('success', sprintf('%s updated.', $user->getFullName() ?: $user->getEmail()));

                return $this->redirectToRoute('app_tenant_staff_index');
            }
        }

        // Separate logins are what a school gets when the parent registered first
        // and the staff account was created before this screen could join them.
        // Show the office the candidate(s) so the join is a decision, not a guess.
        $linkCandidates = [];
        foreach ($parentLinker->candidates($user, (string) $user->getStaff()?->getPhone(), (string) $user->getEmail()) as $candidate) {
            $linkCandidates[] = [
                'user' => $candidate,
                'family' => $entityManager->getRepository(Guardian::class)->findOneBy(['user' => $candidate]),
            ];
        }

        return $this->render('tenant/staff/edit.html.twig', [
            'form' => $form->createView(),
            'staffUser' => $user,
            'isSelf' => $isSelf,
            'linkCandidates' => $linkCandidates,
        ]);
    }

    /**
     * Join a separate parent login to this staff login.
     *
     * The two rows already exist because of history — the parent registered first,
     * or the staff account was created by a command or an older import. This is the
     * repair: the staff login survives (it carries the timetable and staff number),
     * the family row and children move to it, it gains ROLE_PARENT, and the orphan
     * parent login is removed. The parent's password is discarded, so the person
     * signs in with the staff address from then on.
     */
    #[Route('/{id}/link-parent', name: 'app_tenant_staff_link_parent', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function linkParent(
        User $user,
        Request $request,
        EntityManagerInterface $entityManager,
        StaffParentLinker $parentLinker,
    ): Response {
        $this->assertCanManage($user);

        $back = $this->redirectToRoute('app_tenant_staff_edit', ['id' => $user->getId()]);

        if (!$this->isCsrfTokenValid('link_parent', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'That form expired. Please try again.');

            return $back;
        }

        $parent = $entityManager->find(User::class, (int) $request->request->get('parent_id'));

        // The office may not know the login, only the contact they have on file.
        // Same rule as everything else: a phone numbers OR an email finds them.
        if (!$parent instanceof User && trim((string) $request->request->get('contact')) !== '') {
            $contact = (string) $request->request->get('contact');

            foreach ($parentLinker->familyRows($contact, $contact) as $row) {
                $candidate = $row->getUser();

                if ($candidate !== null && $parentLinker->isParentOnly($candidate)) {
                    $parent = $candidate;
                    break;
                }
            }
        }

        if (!$parent instanceof User) {
            $this->addFlash('error', 'No separate parent login matches that phone number or email. Check the parent directory and try again.');

            return $back;
        }

        try {
            $result = $parentLinker->link($user, $parent, $this->getUser()?->getUserIdentifier());
        } catch (\LogicException $e) {
            $this->addFlash('error', $e->getMessage());

            return $back;
        }

        $this->addFlash('success', sprintf(
            '%s now holds one login for both jobs. They sign in as %s and open the parent portal from the account menu.%s',
            $user->getFullName() ?: $user->getEmail(),
            (string) $user->getEmail(),
            $result['moved'] === [] ? '' : ' Moved across: ' . implode(', ', $result['moved']) . '.'
        ));

        return $this->redirectToRoute('app_tenant_staff_index');
    }

    // ──────────────────────────────────────────────────────────────────
    //  Who may edit whom
    // ──────────────────────────────────────────────────────────────────

    /**
     * Guardian rows whose email matches, however it was capitalised.
     *
     * Two rows mean two families on one address (a shared office mailbox, or a
     * copy-paste slip) — the caller refuses to guess in that case.
     *
     * @return Guardian[]
     */
    private function guardiansForEmail(EntityManagerInterface $em, string $email): array
    {
        if (trim($email) === '') {
            return [];
        }

        return $em->getRepository(Guardian::class)->createQueryBuilder('g')
            ->andWhere('LOWER(g.email) = :email')
            ->setParameter('email', mb_strtolower(trim($email)))
            ->setMaxResults(2)
            ->getQuery()
            ->getResult();
    }

    /**
     * Guardian rows whose phone matches, in every stored spelling.
     *
     * Two rows mean a shared handset or two families on one number — the caller
     * refuses to guess in that case. At most two are needed to answer the question.
     *
     * @return Guardian[]
     */
    private function guardiansForPhone(EntityManagerInterface $em, string $phone): array
    {
        // Digits only, in SQL: a number stored as "0803 965 8200", "+234-803…"
        // or "803…" is the same subscriber, and a string IN() would miss it.
        return $this->phones->guardiansByPhone($phone, 2);
    }

    /**
     * Give a staff login the guardian record that already belongs to their phone
     * or their email.
     *
     * The office usually has the parent on file — from an application or an older
     * admission — with no login of its own. Creating the staff account and leaving
     * that record unclaimed is what made "teacher" and "parent" two different
     * people. Linking it (and adding ROLE_PARENT) gives them both doors at sign-in.
     *
     * Phone first: it is what the school collects for every family. The email is
     * the fallback for a row whose number was typed differently or left blank.
     */
    private function linkUnclaimedGuardian(EntityManagerInterface $em, User $user, string $phone, string $email = ''): bool
    {
        $national = PhoneNumber::national($phone);
        $guardian = null;

        if ($national !== '') {
            // Digits only, in SQL — see PhoneMatcher.
            $guardian = $this->phones->guardiansByPhone($national, 1, true)[0] ?? null;
        }

        if (!$guardian instanceof Guardian && $email !== '') {
            $guardian = $em->getRepository(Guardian::class)->createQueryBuilder('g')
                ->andWhere('LOWER(g.email) = :email')
                ->andWhere('g.user IS NULL')
                ->setParameter('email', mb_strtolower($email))
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
        }

        if (!$guardian instanceof Guardian) {
            return false;
        }

        $guardian->setUser($user);

        $user->setRoles(array_values(array_unique(array_filter(
            array_merge($user->getRoles(), ['ROLE_PARENT']),
            static fn (string $r): bool => $r !== 'ROLE_USER'
        ))));

        return true;
    }

    /**
     * Point an account at the tenant's single School row.
     *
     * The owner created at sign-up has it set by the provisioner; staff added
     * later did not, which left a new Super Admin without the school that
     * settings, subscription and wallet screens read. Never replace one that is
     * already set.
     */
    private function attachSchool(EntityManagerInterface $em, User $user): void
    {
        if ($user->getSchool() !== null) {
            return;
        }

        $school = $em->getRepository(School::class)->findOneBy([]);
        if ($school !== null) {
            $user->setSchool($school);
        }
    }

    /** Blank text from an optional field means "nothing", not an empty string. */
    private function cleanOrNull(mixed $value, int $maxLength): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }

    /**
     * The account that owns this address, across every spelling of a phone login.
     *
     * A parent imported years ago may hold 08031234567@edus.ng while the office
     * types 0803 123 4567 today and we build 8031234567@edus.ng. Same person, two
     * strings — so a plain findOneBy miss here is what turned "also a teacher"
     * into "account already exists".
     */
    private function findExistingLogin(EntityManagerInterface $em, string $email): ?User
    {
        return $em->getRepository(User::class)->createQueryBuilder('u')
            ->andWhere('u.email IN (:emails)')
            ->setParameter('emails', PhoneNumber::loginCandidates($email))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function assertCanManage(User $target): void
    {
        if (!$this->isStaffAccount($target)) {
            throw $this->createNotFoundException('That account is not a staff member.');
        }

        /** @var User|null $me */
        $me = $this->getUser();
        $iAmOwner = $me !== null && in_array(User::ROLE_TENANT_SUPER_ADMIN, $me->getRoles(), true);
        $isSelf = $me !== null && $me->getId() === $target->getId();
        $targetIsOwner = in_array(User::ROLE_TENANT_SUPER_ADMIN, $target->getRoles(), true);
        $targetIsAdmin = in_array(User::ROLE_ADMIN, $target->getRoles(), true);

        // The owner account is the owner's, full stop.
        if ($targetIsOwner && !$iAmOwner) {
            throw $this->createAccessDeniedException('Only the school owner can change the owner account.');
        }

        // A principal manages staff, not other principals. Everyone may edit
        // their own name, email and password; the role field is locked then.
        if (!$iAmOwner && !$isSelf && $targetIsAdmin) {
            throw $this->createAccessDeniedException('Only the school owner can change an administrator account.');
        }
    }

    private function isStaffAccount(User $user): bool
    {
        foreach (['ROLE_TENANT_SUPER_ADMIN', 'ROLE_ADMIN', 'ROLE_ADMISSION_OFFICER', 'ROLE_BURSAR', 'ROLE_STORE', 'ROLE_TEACHER', 'ROLE_HOD'] as $role) {
            if (in_array($role, $user->getRoles(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{form?: string, hod?: string, ygm?: string} $mine
     */
    private function matchesRole(User $user, string $role, array $mine): bool
    {
        return match ($role) {
            'hod' => isset($mine['hod']) || in_array(User::ROLE_HOD, $user->getRoles(), true),
            'form' => isset($mine['form']),
            'ygm' => isset($mine['ygm']),
            default => $this->primaryRole($user->getRoles()) === $role,
        };
    }

    /**
     * The seat the account sits in — the same priority the dashboard uses, so the
     * directory badge and the role filter can never tell two different stories.
     *
     * @param list<string> $roles
     */
    private function primaryRole(array $roles): string
    {
        foreach ([
            User::ROLE_TENANT_SUPER_ADMIN => 'super',
            User::ROLE_ADMIN => 'admin',
            User::ROLE_ADMISSION_OFFICER => 'admission',
            'ROLE_BURSAR' => 'bursar',
            'ROLE_STORE' => 'store',
            User::ROLE_TEACHER => 'teacher',
            User::ROLE_HOD => 'hod',
        ] as $constant => $key) {
            if (in_array($constant, $roles, true)) {
                return $key;
            }
        }

        return 'staff';
    }

    /**
     * Assignment names by staff id, for the active term/session.
     *
     * @return array<int, array{form?: string, hod?: string, ygm?: string}>
     */
    private function assignmentMap(EntityManagerInterface $em): array
    {
        $term = $em->getRepository(Term::class)->findOneBy(['isActive' => true]);
        $session = $term?->getSession() ?? $em->getRepository(Session::class)->findOneBy(['isActive' => true]);

        $map = [];

        if ($term) {
            foreach ($em->getRepository(FormTeacher::class)->findBy(['term' => $term]) as $assignment) {
                $staffId = $assignment->getStaff()?->getId();
                if ($staffId !== null) {
                    $map[$staffId]['form'] = $assignment->getClassroom()?->getName();
                }
            }
        }

        if ($session) {
            foreach ($em->getRepository(DepartmentHead::class)->findBy(['session' => $session]) as $assignment) {
                $staffId = $assignment->getStaff()?->getId();
                if ($staffId !== null) {
                    $map[$staffId]['hod'] = $assignment->getDepartment()?->getName();
                }
            }

            foreach ($em->getRepository(YearGroupMaster::class)->findBy(['session' => $session]) as $assignment) {
                $staffId = $assignment->getStaff()?->getId();
                if ($staffId !== null) {
                    $map[$staffId]['ygm'] = $assignment->getYearGroup()?->getName();
                }
            }
        }

        return $map;
    }

    /** @return array<int, int> user id → staff id */
    private function staffIdByUser(EntityManagerInterface $em): array
    {
        $rows = $em->createQueryBuilder()
            ->select('s.id AS staffId, IDENTITY(s.user) AS userId')
            ->from(Staff::class, 's')
            ->getQuery()
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['userId']] = (int) $row['staffId'];
        }

        return $map;
    }
}
