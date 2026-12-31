<?php

namespace App\Entity\Tenant;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'school_settings')]
class School
{
    /**
     * Values stored in `institution_type`. `combined` is a school that runs
     * both a primary and a secondary section — it uses the secondary calendar
     * and the word "student", because only a pure primary school says "pupil".
     */
    public const TYPE_NURSERY = 'nursery';
    public const TYPE_PRIMARY = 'primary';
    public const TYPE_JUNIOR_SECONDARY = 'junior_secondary';
    public const TYPE_SENIOR_SECONDARY = 'senior_secondary';
    /** Legacy umbrella type: a school that runs both halves of secondary. */
    public const TYPE_SECONDARY = 'secondary';
    public const TYPE_COMBINED = 'combined';
    public const TYPE_TERTIARY = 'tertiary';

    /** What the school calls the children on roll. */
    public const LEARNER_AUTO = 'auto';
    public const LEARNER_STUDENT = 'student';
    public const LEARNER_PUPIL = 'pupil';

    /** How many teaching periods make up one academic session. */
    public const TERMS_TWO = 2;
    public const TERMS_THREE = 3;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $name = 'My School'; // Default name

    /**
     * ISO 3166-1 alpha-2 of the country the school operates in. Decides which
     * word its first-level division carries ("State" in Nigeria, "Governorate"
     * in Iraq) and, from the currency phase, which currency it bills in.
     * Null/empty reads as NG: every school that existed before this column did.
     */
    #[ORM\Column(name: 'country', length: 2, nullable: true)]
    private ?string $country = 'NG';

    // 🟢 NEW: This is the field causing the error. 
    // It MUST have the getter and setter methods below.
    #[ORM\Column(name: "institution_type", length: 20, options: ['default' => 'secondary'])]
    private ?string $institutionType = 'secondary'; 

    /**
     * Explicit override for the word used for children on roll — `auto`
     * follows the institution type, `student` / `pupil` forces that word even
     * where the school's own usage differs from its section (e.g. a secondary
     * school that still calls its learners pupils).
     */
    #[ORM\Column(name: 'learner_wording', length: 20, options: ['default' => self::LEARNER_AUTO])]
    private ?string $learnerWording = self::LEARNER_AUTO;

    /**
     * Three terms, or two semesters.
     *
     * Separate from `institution_type`: a nursery, a secondary and a college can
     * each run either calendar. It decides what the next period is CALLED and
     * when the session rolls over — never which class a pupil is in.
     */
    #[ORM\Column(name: 'terms_per_session', type: Types::SMALLINT, options: ['default' => 3])]
    private int $termsPerSession = self::TERMS_THREE;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $address = null;

    #[ORM\Column(name: 'phone_number', length: 20, nullable: true)]
    private ?string $phoneNumber = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $motto = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $website = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(name: 'bank_name', length: 100, nullable: true)]
    private ?string $bankName = null;

    #[ORM\Column(name: 'account_number', length: 20, nullable: true)]
    private ?string $accountNumber = null;

    #[ORM\Column(name: 'account_name', length: 255, nullable: true)]
    private ?string $accountName = null;

    /**
     * The school's Paystack subaccount (ACCT_xxxx). Money from an online payment
     * is split here at the moment of payment, so Edus never holds school funds.
     * Empty means "online payment is not available yet for this school".
     */
    #[ORM\Column(name: 'paystack_subaccount_code', length: 100, nullable: true)]
    private ?string $paystackSubaccountCode = null;

    /**
     * The settlement bank **code** (058 GTBank, 033 UBA…). Paystack identifies a
     * bank by code, not name, and the payout cannot be sent without it.
     */
    #[ORM\Column(name: 'paystack_bank_code', length: 12, nullable: true)]
    private ?string $paystackBankCode = null;

    /**
     * Paystack's transfer recipient (RCP_xxxx) for the account above. Created once
     * and reused, so a payout is one API call instead of two — and so the account
     * cannot silently change between payouts.
     */
    #[ORM\Column(name: 'paystack_recipient_code', length: 100, nullable: true)]
    private ?string $paystackRecipientCode = null;

    #[ORM\Column(name: 'logo_filename', length: 255, nullable: true)]
    private ?string $logoFilename = null;

    #[ORM\Column(name: 'primary_color', length: 7, nullable: true)]
    private ?string $primaryColor = '#1e40af'; // Default Blue

    // ── Report card signatures & release settings (phase 2) ──────────
    #[ORM\Column(name: 'principal_name', length: 255, nullable: true)]
    private ?string $principalName = null;

    #[ORM\Column(name: 'principal_title', length: 100, nullable: true)]
    private ?string $principalTitle = 'Principal';

    #[ORM\Column(name: 'principal_signature_filename', length: 255, nullable: true)]
    private ?string $principalSignatureFilename = null;

    /** When true, a report is withheld while the pupil has an outstanding balance. */
    #[ORM\Column(name: 'report_fee_gate_enabled', options: ['default' => false])]
    private ?bool $reportFeeGateEnabled = false;

    // ── Report card presentation (6 Dec 2026) ────────────────────────
    // A rule on the platform is not a rule in every school: many hide class
    // position for the youngest pupils, and a card's shape is part of a
    // school's identity. These three answers are the school's, not ours.
    public const REPORT_POSITION_ALWAYS = 'always';
    public const REPORT_POSITION_HIDE_NURSERY = 'hide_nursery';
    public const REPORT_POSITION_HIDE_NURSERY_PRIMARY = 'hide_nursery_primary';
    public const REPORT_POSITION_NEVER = 'never';

    public const REPORT_LAYOUT_CLASSIC = 'classic';
    public const REPORT_LAYOUT_COMPACT = 'compact';

    /**
     * Where class position may be printed: always, hidden for nursery, hidden
     * for nursery + primary, or never. Read through
     * App\Service\Results\ReportCardPresentation, which resolves the class
     * level — the entity only stores the school's answer.
     */
    #[ORM\Column(name: 'report_position_mode', length: 30, options: ['default' => 'always'])]
    private ?string $reportPositionMode = self::REPORT_POSITION_ALWAYS;

    /** Which card layout the printed PDF uses: classic or compact. */
    #[ORM\Column(name: 'report_layout', length: 20, options: ['default' => 'classic'])]
    private ?string $reportLayout = self::REPORT_LAYOUT_CLASSIC;

    /** Centre the school logo behind the card's content, at low opacity. */
    #[ORM\Column(name: 'report_logo_watermark', options: ['default' => false])]
    private ?bool $reportLogoWatermark = false;

    /**
     * Whether a class position is printed at all. On by default — a school
     * expects a rank on its card until it says otherwise. `report_position_mode`
     * refines *where* a rank may appear (never / not for the youngest classes);
     * this switch decides whether one appears, so turning it off cannot be
     * quietly undone by a mode that still reads "always".
     */
    #[ORM\Column(name: 'report_show_position', options: ['default' => true])]
    private ?bool $reportShowPosition = true;

    public const REPORT_ATTENDANCE_REGISTER = 'register';
    public const REPORT_ATTENDANCE_MANUAL = 'manual';
    public const REPORT_ATTENDANCE_SCHOOL_DAYS = 'school_days';
    public const REPORT_ATTENDANCE_OFF = 'off';

    /**
     * What the card's attendance block says: the term's register (present,
     * absent, rate), the number of days the school was open in the term, or
     * nothing at all.
     *
     * The two numbers are different on purpose: a register count is how many
     * times a register was actually taken, a school-days count is how long the
     * term was. A school that is behind on its registers wants the second.
     */
    #[ORM\Column(name: 'report_attendance_mode', length: 20, options: ['default' => 'register'])]
    private ?string $reportAttendanceMode = self::REPORT_ATTENDANCE_REGISTER;

    /**
     * An image uploaded purely to sit behind the marks, centred on the sheet.
     * Kept apart from the logo so the letterhead mark and the watermark can be
     * different pictures — many schools watermark with a crest they do not print
     * at the top of the page.
     */
    #[ORM\Column(name: 'report_watermark_filename', length: 255, nullable: true)]
    private ?string $reportWatermarkFilename = null;

    /**
     * How many continuous-assessment tests a subject carries — 2 or 3.
     *
     * This is the school's own answer, not a platform rule: one school runs
     * CA1/CA2 only, the next insists on CA1/CA2/CA3. The teacher's entry sheet
     * shows exactly this many fields and the report card prints exactly this many
     * columns, both read from here, so the two can never disagree.
     *
     * A per-class or per-subject AssessmentScheme row still wins over this; it
     * is the school-wide default (see App\Service\Results\AssessmentSchemeResolver).
     */
    #[ORM\Column(name: 'ca_count', options: ['default' => AssessmentScheme::CA_COUNT_THREE])]
    private ?int $caCount = AssessmentScheme::CA_COUNT_THREE;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $subdomain = null;

    // 🟢 NEW: Store the permanent ID from the Landlord Database
    #[ORM\Column(name: 'landlord_school_id', type: 'integer', nullable: true)]
    private ?int $landlordSchoolId = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $heroTagline = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $heroImageFilename = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $aboutContent = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $admissionsIntro = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $mapEmbedUrl = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $facebookUrl = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $twitterUrl = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $instagramUrl = null;

    // ============================================================
    // 🆕 PUBLIC SITE — see docs/websites/SCHOOL-PUBLIC-SITE.md §6
    // ============================================================

    /**
     * WhatsApp is the default contact channel in this market — a school site
     * without it loses the parent at the moment of highest intent. Falls back to
     * `phoneNumber` when empty.
     */
    #[ORM\Column(name: 'whatsapp_number', type: Types::STRING, length: 24, nullable: true)]
    private ?string $whatsappNumber = null;

    /**
     * A short answer to "how much?" — the most asked question before applying.
     * Free text on purpose: schools quote ranges differently (per term, per year,
     * by class), and a rigid schema would force them to lie.
     */
    #[ORM\Column(name: 'fees_summary', type: Types::TEXT, nullable: true)]
    private ?string $feesSummary = null;

    /**
     * OFF by default. Publishing the roll leaks it, and on a new school it prints
     * "0" — a claim that the school is empty. Never render a zero.
     */
    #[ORM\Column(name: 'show_student_count', options: ['default' => false])]
    private bool $showStudentCount = false;

    /**
     * The year the school opened — the one fact a parent uses to judge how
     * established a school is. Null means "not stated", and the website simply
     * omits the trust line rather than inventing a date.
     */
    #[ORM\Column(name: 'founded_year', type: Types::SMALLINT, nullable: true)]
    private ?int $foundedYear = null;

    /**
     * What the school actually has, one per line ("Science laboratory",
     * "Boarding house", "ICT suite"). Free text on purpose: a school knows its
     * own estate better than any fixed list of checkboxes.
     */
    #[ORM\Column(name: 'facilities', type: Types::TEXT, nullable: true)]
    private ?string $facilities = null;

    /**
     * The school's own values, one per line as "Title: what it means". This is
     * the school's words, not ours — the public About page falls back to four
     * sensible defaults only until the school writes its own.
     */
    #[ORM\Column(name: 'core_values', type: Types::TEXT, nullable: true)]
    private ?string $coreValues = null;

    public function getId(): ?int { return $this->id; }

    public function getName(): ?string { return $this->name; }
    public function setName(string $name): static { $this->name = $name; return $this; }

    #[ORM\Column(name: 'sms_on_enrollment', options: ["default" => true])]
    private ?bool $smsOnEnrollment = true;

    #[ORM\Column(name: 'sms_on_fee_payment', options: ["default" => true])]
    private ?bool $smsOnFeePayment = true;

    #[ORM\Column(name: 'sms_on_calendar_event', options: ["default" => true])]
    private ?bool $smsOnCalendarEvent = true;

    // ============================================================
    // 🆕 APPLICATION MODE — parent self-registration & child application
    //    See docs/parent-application/DESIGN.md
    // ============================================================
    public const PAYMENT_OFFLINE = 'offline'; // parent transfers to the school account + uploads proof
    public const PAYMENT_ONLINE  = 'online';  // parent pays through the payment gateway
    public const PAYMENT_BOTH    = 'both';    // school accepts either

    #[ORM\Column(name: 'applications_open', options: ['default' => false])]
    private ?bool $applicationsOpen = false;

    #[ORM\Column(name: 'applications_open_at', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $applicationsOpenAt = null;

    #[ORM\Column(name: 'applications_close_at', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $applicationsCloseAt = null;

    #[ORM\Column(name: 'application_instructions', type: 'text', nullable: true)]
    private ?string $applicationInstructions = null;

    #[ORM\Column(name: 'application_classes_note', length: 255, nullable: true)]
    private ?string $applicationClassesNote = null;

    #[ORM\Column(name: 'application_require_approval', options: ['default' => true])]
    private ?bool $applicationRequireApproval = true;

    /** Amount charged for the application form; 0/null = free. Processing waits until this is settled. */
    #[ORM\Column(name: 'application_fee_amount', type: 'decimal', precision: 10, scale: 2, nullable: true)]
    private ?string $applicationFeeAmount = null;

    /** offline | online | both — see docs/payments/PAYMENT-COLLECTION.md */
    #[ORM\Column(name: 'payment_method', length: 10, options: ['default' => 'offline'])]
    private ?string $paymentMethod = self::PAYMENT_BOTH;

    /**
     * The operator's (landlord's) per-school switch for online payment.
     *
     * Deliberately separate from `payment_method`, which is the school's OWN
     * choice. A school that opened online payment keeps its setting when Edus
     * switches it off here; it simply cannot be offered again until Edus turns
     * this back on. Off means no "Pay online" button anywhere for this school —
     * school fees and the admission form fee alike — while bank transfer with
     * proof of payment keeps working.
     *
     * Written only by the landlord screen (`SchoolSubaccountService`), which also
     * deactivates the school's Paystack subaccount so money cannot be routed
     * there by a stale checkout link.
     */
    #[ORM\Column(name: 'online_payment_allowed', options: ['default' => true])]
    private ?bool $onlinePaymentAllowed = true;

    /**
     * Does the parent pay the online payment charge on top of the fee?
     *
     * ON (default): the parent pays a **flat ₦750** on every online school-fees
     * payment — part or full — so the school receives its fee in full. The
     * application form fee uses Paystack's card cost plus ₦350 instead. OFF: the
     * parent pays exactly the fee and the school's settlement is short by
     * whatever the gateway takes.
     *
     * The number lives in ProcessingFeeCalculator; this flag is only the switch.
     */
    #[ORM\Column(name: 'online_processing_fee_enabled', options: ['default' => true])]
    private ?bool $onlineProcessingFeeEnabled = true;

    /**
     * How this school writes admission numbers, e.g. "ADM/{YEAR}/{SEQ}" or
     * "SMC/26/{SEQ:3}". Only the final integer increments; see
     * AdmissionNumberGenerator.
     */
    #[ORM\Column(name: 'admission_number_pattern', length: 60, nullable: true)]
    private ?string $admissionNumberPattern = null;

    #[ORM\Column(name: 'sms_on_application', options: ['default' => true])]
    private ?bool $smsOnApplication = true;

    #[ORM\Column(name: 'notify_bursar_on_application', options: ['default' => true])]
    private ?bool $notifyBursarOnApplication = true;

    #[ORM\Column(name: 'bursar_notification_phone', length: 20, nullable: true)]
    private ?string $bursarNotificationPhone = null;

    // ============================================================
    // 📧 EMAIL NOTIFICATIONS — every trigger carries its own switch, so a
    //    school worried about sending costs can turn one off without losing
    //    the rest. See docs/operations/EMAIL-SETUP.md.
    // ============================================================
    public const EMAIL_APPLICATION_SUBMITTED = 'application_submitted';
    public const EMAIL_ADMISSION_DECISION    = 'admission_decision';
    public const EMAIL_INVOICE_ISSUED        = 'invoice_issued';
    public const EMAIL_PAYMENT_RECEIPT       = 'payment_receipt';
    public const EMAIL_RESULT_PUBLISHED      = 'result_published';
    /** Staff-facing: the end-of-term fee summary sent to the proprietor. */
    public const EMAIL_TERM_SUMMARY          = 'term_summary';
    /** Staff-facing: the weekly outstanding-fees position. */
    public const EMAIL_AGING_REMINDER        = 'aging_reminder';

    /** Master switch — when off, no notification email is sent at all. */
    #[ORM\Column(name: 'email_notifications_enabled', options: ['default' => true])]
    private ?bool $emailNotificationsEnabled = true;

    #[ORM\Column(name: 'email_on_application_submitted', options: ['default' => true])]
    private ?bool $emailOnApplicationSubmitted = true;

    #[ORM\Column(name: 'email_on_admission_decision', options: ['default' => true])]
    private ?bool $emailOnAdmissionDecision = true;

    #[ORM\Column(name: 'email_on_invoice_issued', options: ['default' => true])]
    private ?bool $emailOnInvoiceIssued = true;

    #[ORM\Column(name: 'email_on_payment_receipt', options: ['default' => true])]
    private ?bool $emailOnPaymentReceipt = true;

    #[ORM\Column(name: 'email_on_result_published', options: ['default' => true])]
    private ?bool $emailOnResultPublished = true;

    // ── Application Mode accessors ────────────────────────────────────
    public function isApplicationsOpen(): bool { return (bool) $this->applicationsOpen; }
    public function setApplicationsOpen(bool $applicationsOpen): static { $this->applicationsOpen = $applicationsOpen; return $this; }

    public function getApplicationsOpenAt(): ?\DateTimeImmutable { return $this->applicationsOpenAt; }
    public function setApplicationsOpenAt(?\DateTimeImmutable $applicationsOpenAt): static { $this->applicationsOpenAt = $applicationsOpenAt; return $this; }

    public function getApplicationsCloseAt(): ?\DateTimeImmutable { return $this->applicationsCloseAt; }
    public function setApplicationsCloseAt(?\DateTimeImmutable $applicationsCloseAt): static { $this->applicationsCloseAt = $applicationsCloseAt; return $this; }

    public function getApplicationInstructions(): ?string { return $this->applicationInstructions; }
    public function setApplicationInstructions(?string $applicationInstructions): static { $this->applicationInstructions = $applicationInstructions; return $this; }

    public function getApplicationClassesNote(): ?string { return $this->applicationClassesNote; }
    public function setApplicationClassesNote(?string $applicationClassesNote): static { $this->applicationClassesNote = $applicationClassesNote; return $this; }

    public function isApplicationRequireApproval(): bool { return (bool) $this->applicationRequireApproval; }
    public function setApplicationRequireApproval(bool $applicationRequireApproval): static { $this->applicationRequireApproval = $applicationRequireApproval; return $this; }

    public function getApplicationFeeAmount(): ?string { return $this->applicationFeeAmount; }
    public function setApplicationFeeAmount(?string $applicationFeeAmount): static { $this->applicationFeeAmount = $applicationFeeAmount; return $this; }

    public function getAdmissionNumberPattern(): ?string { return $this->admissionNumberPattern; }
    public function setAdmissionNumberPattern(?string $admissionNumberPattern): static { $this->admissionNumberPattern = $admissionNumberPattern; return $this; }

    public function getPaymentMethod(): ?string { return $this->paymentMethod; }
    public function setPaymentMethod(string $paymentMethod): static { $this->paymentMethod = $paymentMethod; return $this; }

    public function acceptsOnlinePayment(): bool
    {
        return in_array($this->paymentMethod, [self::PAYMENT_ONLINE, self::PAYMENT_BOTH], true);
    }

    public function acceptsOfflinePayment(): bool
    {
        return in_array($this->paymentMethod, [self::PAYMENT_OFFLINE, self::PAYMENT_BOTH], true);
    }

    /** The operator's per-school switch — independent of the school's own choice. */
    public function isOnlinePaymentAllowed(): bool
    {
        return (bool) ($this->onlinePaymentAllowed ?? true);
    }

    public function setOnlinePaymentAllowed(bool $allowed): static
    {
        $this->onlinePaymentAllowed = $allowed;

        return $this;
    }

    /** Read by PaymentChargePolicy — the parent pays the capped online charge. */
    public function isOnlineProcessingFeeEnabled(): bool { return (bool) $this->onlineProcessingFeeEnabled; }
    public function setOnlineProcessingFeeEnabled(bool $enabled): static { $this->onlineProcessingFeeEnabled = $enabled; return $this; }

    public function isSmsOnApplication(): bool { return (bool) $this->smsOnApplication; }
    public function setSmsOnApplication(bool $smsOnApplication): static { $this->smsOnApplication = $smsOnApplication; return $this; }

    public function isNotifyBursarOnApplication(): bool { return (bool) $this->notifyBursarOnApplication; }
    public function setNotifyBursarOnApplication(bool $notifyBursarOnApplication): static { $this->notifyBursarOnApplication = $notifyBursarOnApplication; return $this; }

    public function getBursarNotificationPhone(): ?string { return $this->bursarNotificationPhone; }
    public function setBursarNotificationPhone(?string $bursarNotificationPhone): static { $this->bursarNotificationPhone = $bursarNotificationPhone; return $this; }

    // ── Email notification accessors ──────────────────────────────────
    public function isEmailNotificationsEnabled(): bool { return (bool) $this->emailNotificationsEnabled; }
    public function setEmailNotificationsEnabled(bool $value): static { $this->emailNotificationsEnabled = $value; return $this; }

    public function isEmailOnApplicationSubmitted(): bool { return (bool) $this->emailOnApplicationSubmitted; }
    public function setEmailOnApplicationSubmitted(bool $value): static { $this->emailOnApplicationSubmitted = $value; return $this; }

    public function isEmailOnAdmissionDecision(): bool { return (bool) $this->emailOnAdmissionDecision; }
    public function setEmailOnAdmissionDecision(bool $value): static { $this->emailOnAdmissionDecision = $value; return $this; }

    public function isEmailOnInvoiceIssued(): bool { return (bool) $this->emailOnInvoiceIssued; }
    public function setEmailOnInvoiceIssued(bool $value): static { $this->emailOnInvoiceIssued = $value; return $this; }

    public function isEmailOnPaymentReceipt(): bool { return (bool) $this->emailOnPaymentReceipt; }
    public function setEmailOnPaymentReceipt(bool $value): static { $this->emailOnPaymentReceipt = $value; return $this; }

    public function isEmailOnResultPublished(): bool { return (bool) $this->emailOnResultPublished; }
    public function setEmailOnResultPublished(bool $value): static { $this->emailOnResultPublished = $value; return $this; }

    /**
     * The single gate every outgoing notification email passes through.
     * Both the master switch and the per-event switch must be on.
     */
    public function isEmailEnabledFor(string $event): bool
    {
        if (!$this->isEmailNotificationsEnabled()) {
            return false;
        }

        return match ($event) {
            self::EMAIL_APPLICATION_SUBMITTED => $this->isEmailOnApplicationSubmitted(),
            self::EMAIL_ADMISSION_DECISION    => $this->isEmailOnAdmissionDecision(),
            self::EMAIL_INVOICE_ISSUED        => $this->isEmailOnInvoiceIssued(),
            self::EMAIL_PAYMENT_RECEIPT       => $this->isEmailOnPaymentReceipt(),
            self::EMAIL_RESULT_PUBLISHED      => $this->isEmailOnResultPublished(),
            // Administrative report to the school's own admin users; the
            // master switch still applies, but there is no per-event toggle.
            self::EMAIL_TERM_SUMMARY          => true,
            self::EMAIL_AGING_REMINDER        => true,
            default => false,
        };
    }

    /**
     * Event => parent-facing label, for the settings screen and for docs.
     *
     * @return array<string, string>
     */
    public static function emailEventLabels(): array
    {
        return [
            self::EMAIL_APPLICATION_SUBMITTED => 'Application received',
            self::EMAIL_ADMISSION_DECISION    => 'Admission decision / child enrolled',
            self::EMAIL_INVOICE_ISSUED        => 'Invoice issued or fee reminder',
            self::EMAIL_PAYMENT_RECEIPT       => 'Payment receipt',
            self::EMAIL_RESULT_PUBLISHED      => 'Result published',
        ];
    }

    // 🟢 CRITICAL: These are the methods the form needs to "read" the property
    public function getInstitutionType(): ?string { 
        return $this->institutionType; 
    }

    /** ISO 3166-1 alpha-2. Everything written before this column was Nigerian. */
    public function getCountry(): string
    {
        $code = strtoupper(trim((string) $this->country));

        return strlen($code) === 2 ? $code : 'NG';
    }

    public function setCountry(?string $country): static
    {
        $code = strtoupper(trim((string) $country));
        $this->country = strlen($code) === 2 ? $code : null;

        return $this;
    }
    public function setInstitutionType(string $institutionType): static { 
        $this->institutionType = $institutionType; 
        return $this; 
    }

    public function getLearnerWording(): string
    {
        return \in_array($this->learnerWording, [self::LEARNER_STUDENT, self::LEARNER_PUPIL], true)
            ? $this->learnerWording
            : self::LEARNER_AUTO;
    }

    public function setLearnerWording(?string $learnerWording): static
    {
        $this->learnerWording = \in_array($learnerWording, [self::LEARNER_STUDENT, self::LEARNER_PUPIL], true)
            ? $learnerWording
            : self::LEARNER_AUTO;

        return $this;
    }

    public function getTermsPerSession(): int
    {
        return \in_array($this->termsPerSession, [self::TERMS_TWO, self::TERMS_THREE], true)
            ? $this->termsPerSession
            : self::TERMS_THREE;
    }

    public function setTermsPerSession(int $termsPerSession): static
    {
        $this->termsPerSession = \in_array($termsPerSession, [self::TERMS_TWO, self::TERMS_THREE], true)
            ? $termsPerSession
            : self::TERMS_THREE;

        return $this;
    }

    /** "Term" or "Semester" — the word this school prints. */
    public function getTermLabel(): string
    {
        return $this->getTermsPerSession() === self::TERMS_TWO ? 'Semester' : 'Term';
    }

    /**
     * The line under the school name on a report card — "Secondary Section".
     *
     * A school's report sheet names the section the pupil sits in, not just the
     * school. It is derived from the school type the owner already set, so no
     * extra configuration is needed; an unknown type returns null and the line is
     * simply omitted rather than printing something invented.
     */
    public function getSectionLabel(): ?string
    {
        return match ($this->institutionType) {
            self::TYPE_NURSERY => 'Nursery Section',
            self::TYPE_PRIMARY => 'Primary Section',
            self::TYPE_JUNIOR_SECONDARY => 'Junior Secondary Section',
            self::TYPE_SENIOR_SECONDARY => 'Senior Secondary Section',
            self::TYPE_SECONDARY => 'Secondary Section',
            self::TYPE_COMBINED => 'Primary & Secondary Section',
            self::TYPE_TERTIARY => 'College Section',
            default => null,
        };
    }

    /**
     * The short category tag that rides with the school's name — "Nursery",
     * "Primary", "Junior Secondary", "Senior Secondary", "Secondary",
     * "Primary & Secondary", "College".
     *
     * A group that runs one tenant per section has four schools whose names all
     * begin with the same words, and nothing on the screen tells them apart: a
     * parent who lands on the wrong subdomain, a bursar printing the wrong
     * receipt, a report card stapled into the wrong file. So the tag is printed
     * wherever the name is, not only on the report card.
     *
     * Deliberately shorter than getSectionLabel(): no "Section" suffix, because
     * this one sits in a 14px app header and inside document titles. It also says
     * nothing about terms or semesters — how many terms a school runs is not part
     * of what kind of school it is.
     */
    public function getTypeTag(): ?string
    {
        return match ($this->institutionType) {
            self::TYPE_NURSERY => 'Nursery',
            self::TYPE_PRIMARY => 'Primary',
            self::TYPE_JUNIOR_SECONDARY => 'Junior Secondary',
            self::TYPE_SENIOR_SECONDARY => 'Senior Secondary',
            self::TYPE_SECONDARY => 'Secondary',
            self::TYPE_COMBINED => 'Primary & Secondary',
            self::TYPE_TERTIARY => 'College',
            default => null,
        };
    }

    /**
     * "Gobarau Academy (Nursery)" — the name with its category attached, for the
     * one-line places that cannot stack two lines: document titles, "Back to …"
     * links, a receipt's plain-text name.
     */
    public function getDisplayName(): string
    {
        $name = (string) $this->name;
        $tag = $this->getTypeTag();

        return $tag === null || $tag === '' ? $name : sprintf('%s (%s)', $name, $tag);
    }

    /**
     * Young children are "pupils"; secondary and tertiary learners are "students".
     * Nursery and primary share the wording, which is why this is one check and not
     * a list repeated at every call site.
     */
    public function usesPupilWording(): bool
    {
        if ($this->getLearnerWording() === self::LEARNER_PUPIL) {
            return true;
        }
        if ($this->getLearnerWording() === self::LEARNER_STUDENT) {
            return false;
        }

        return \in_array($this->institutionType, [self::TYPE_NURSERY, self::TYPE_PRIMARY], true);
    }

    public function getAddress(): ?string { return $this->address; }
    public function setAddress(?string $address): static { $this->address = $address; return $this; }

    public function getPhoneNumber(): ?string { return $this->phoneNumber; }
    public function setPhoneNumber(?string $phoneNumber): static { $this->phoneNumber = $phoneNumber; return $this; }

    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $email): static { $this->email = $email; return $this; }

    public function getLogoFilename(): ?string { return $this->logoFilename; }
    public function setLogoFilename(?string $logoFilename): static { $this->logoFilename = $logoFilename; return $this; }

    public function getPrimaryColor(): ?string { return $this->primaryColor; }
    public function setPrimaryColor(?string $primaryColor): static { $this->primaryColor = $primaryColor; return $this; }

    public function getPrincipalName(): ?string { return $this->principalName; }
    public function setPrincipalName(?string $principalName): static { $this->principalName = $principalName; return $this; }

    public function getPrincipalTitle(): ?string { return $this->principalTitle; }
    public function setPrincipalTitle(?string $principalTitle): static { $this->principalTitle = $principalTitle; return $this; }

    public function getPrincipalSignatureFilename(): ?string { return $this->principalSignatureFilename; }
    public function setPrincipalSignatureFilename(?string $filename): static { $this->principalSignatureFilename = $filename; return $this; }

    public function isReportFeeGateEnabled(): bool { return (bool) $this->reportFeeGateEnabled; }
    public function setReportFeeGateEnabled(bool $enabled): static { $this->reportFeeGateEnabled = $enabled; return $this; }

    /**
     * A stored value outside the known modes (an old row, a bad import) reads as
     * "always" rather than silently hiding a school's positions.
     */
    public function getReportPositionMode(): string
    {
        return in_array($this->reportPositionMode, [
            self::REPORT_POSITION_ALWAYS,
            self::REPORT_POSITION_HIDE_NURSERY,
            self::REPORT_POSITION_HIDE_NURSERY_PRIMARY,
            self::REPORT_POSITION_NEVER,
        ], true)
            ? (string) $this->reportPositionMode
            : self::REPORT_POSITION_ALWAYS;
    }

    public function setReportPositionMode(string $mode): static
    {
        $this->reportPositionMode = $mode;

        return $this;
    }

    public function getReportLayout(): string
    {
        return in_array($this->reportLayout, [self::REPORT_LAYOUT_CLASSIC, self::REPORT_LAYOUT_COMPACT], true)
            ? (string) $this->reportLayout
            : self::REPORT_LAYOUT_CLASSIC;
    }

    public function setReportLayout(string $layout): static
    {
        $this->reportLayout = $layout;

        return $this;
    }

    public function hasReportLogoWatermark(): bool { return (bool) $this->reportLogoWatermark; }
    public function setReportLogoWatermark(bool $value): static { $this->reportLogoWatermark = $value; return $this; }

    /**
     * `isReportShowPosition` — not `showsReportPosition` — because Symfony's
     * form binder reads a boolean property through is/get/has only. The name
     * reads oddly in the entity; the alternative is a form that cannot be
     * bound to it at all.
     */
    public function isReportShowPosition(): bool { return $this->reportShowPosition ?? true; }
    public function setReportShowPosition(bool $show): static { $this->reportShowPosition = $show; return $this; }

    /**
     * Always one of the three modes — a stored value the renderer does not know
     * (an older row, a hand-edited database) reads as the register.
     */
    public function getReportAttendanceMode(): string
    {
        return in_array($this->reportAttendanceMode, [
            self::REPORT_ATTENDANCE_REGISTER,
            self::REPORT_ATTENDANCE_MANUAL,
            self::REPORT_ATTENDANCE_SCHOOL_DAYS,
            self::REPORT_ATTENDANCE_OFF,
        ], true)
            ? (string) $this->reportAttendanceMode
            : self::REPORT_ATTENDANCE_REGISTER;
    }

    public function setReportAttendanceMode(string $mode): static
    {
        $this->reportAttendanceMode = $mode;

        return $this;
    }

    public function getReportWatermarkFilename(): ?string { return $this->reportWatermarkFilename; }
    public function setReportWatermarkFilename(?string $filename): static { $this->reportWatermarkFilename = $filename; return $this; }

    /**
     * Always 2 or 3 — a stored value outside that range (an old row, a bad import)
     * is read as 3 rather than producing a fourth CA column nobody can fill.
     */
    public function getCaCount(): int
    {
        return in_array($this->caCount, [AssessmentScheme::CA_COUNT_TWO, AssessmentScheme::CA_COUNT_THREE], true)
            ? (int) $this->caCount
            : AssessmentScheme::CA_COUNT_THREE;
    }
    public function setCaCount(int $caCount): static { $this->caCount = $caCount; return $this; }

    public function getMotto(): ?string { return $this->motto; }
    public function setMotto(?string $motto): static { $this->motto = $motto; return $this; }

    public function getWebsite(): ?string { return $this->website; }
    public function setWebsite(?string $website): static { $this->website = $website; return $this; }

    public function getBankName(): ?string { return $this->bankName; }
    public function setBankName(?string $bankName): static { 
        $this->bankName = $bankName; 
        return $this; 
    }

    public function getAccountNumber(): ?string { return $this->accountNumber; }
    public function setAccountNumber(?string $accountNumber): static { 
        $this->accountNumber = $accountNumber; 
        return $this; 
    }

    public function getAccountName(): ?string { return $this->accountName; }
    public function setAccountName(?string $accountName): static { 
        $this->accountName = $accountName; 
        return $this; 
    }

    public function getPaystackSubaccountCode(): ?string { return $this->paystackSubaccountCode; }
    public function setPaystackSubaccountCode(?string $code): static { $this->paystackSubaccountCode = $code; return $this; }

    public function getPaystackBankCode(): ?string { return $this->paystackBankCode; }
    public function setPaystackBankCode(?string $code): static { $this->paystackBankCode = $code; return $this; }

    public function getPaystackRecipientCode(): ?string { return $this->paystackRecipientCode; }
    public function setPaystackRecipientCode(?string $code): static { $this->paystackRecipientCode = $code; return $this; }

    public function getLandlordSchoolId(): ?int 
    { 
        return $this->landlordSchoolId; 
    }

    public function setLandlordSchoolId(?int $id): static 
    { 
        $this->landlordSchoolId = $id; 
        return $this; 
    }

    public function getSubdomain(): ?string
    {
        return $this->subdomain;
    }

    public function setSubdomain(?string $subdomain): self
    {
        $this->subdomain = $subdomain;
        return $this;
    }

    public function isSmsOnEnrollment(): ?bool { return $this->smsOnEnrollment; }
    public function setSmsOnEnrollment(bool $val): self { $this->smsOnEnrollment = $val; return $this; }

    public function isSmsOnFeePayment(): ?bool { return $this->smsOnFeePayment; }
    public function setSmsOnFeePayment(bool $val): self { $this->smsOnFeePayment = $val; return $this; }

    public function isSmsOnCalendarEvent(): ?bool { return $this->smsOnCalendarEvent; }
    public function setSmsOnCalendarEvent(bool $val): self { $this->smsOnCalendarEvent = $val; return $this; }

    // ============================================================
    // 🆕 WEBSITE PERSONALISATION FIELDS
    // ============================================================
    public function getHeroTagline(): ?string { return $this->heroTagline; }
    public function setHeroTagline(?string $heroTagline): static { $this->heroTagline = $heroTagline; return $this; }

    public function getHeroImageFilename(): ?string { return $this->heroImageFilename; }
    public function setHeroImageFilename(?string $heroImageFilename): static { $this->heroImageFilename = $heroImageFilename; return $this; }

    public function getWhatsappNumber(): ?string { return $this->whatsappNumber; }
    public function setWhatsappNumber(?string $whatsappNumber): static { $this->whatsappNumber = $whatsappNumber; return $this; }

    public function getFeesSummary(): ?string { return $this->feesSummary; }
    public function setFeesSummary(?string $feesSummary): static { $this->feesSummary = $feesSummary; return $this; }

    public function isShowStudentCount(): bool { return $this->showStudentCount; }
    public function setShowStudentCount(bool $showStudentCount): static { $this->showStudentCount = $showStudentCount; return $this; }

    public function getFoundedYear(): ?int { return $this->foundedYear; }
    public function setFoundedYear(?int $foundedYear): static { $this->foundedYear = $foundedYear; return $this; }

    public function getFacilities(): ?string { return $this->facilities; }
    public function setFacilities(?string $facilities): static { $this->facilities = $facilities; return $this; }

    public function getCoreValues(): ?string { return $this->coreValues; }
    public function setCoreValues(?string $coreValues): static { $this->coreValues = $coreValues; return $this; }

    public function getAboutContent(): ?string { return $this->aboutContent; }
    public function setAboutContent(?string $aboutContent): static { $this->aboutContent = $aboutContent; return $this; }

    public function getAdmissionsIntro(): ?string { return $this->admissionsIntro; }
    public function setAdmissionsIntro(?string $admissionsIntro): static { $this->admissionsIntro = $admissionsIntro; return $this; }

    public function getMapEmbedUrl(): ?string { return $this->mapEmbedUrl; }
    public function setMapEmbedUrl(?string $mapEmbedUrl): static { $this->mapEmbedUrl = $mapEmbedUrl; return $this; }

    public function getFacebookUrl(): ?string { return $this->facebookUrl; }
    public function setFacebookUrl(?string $facebookUrl): static { $this->facebookUrl = $facebookUrl; return $this; }

    public function getTwitterUrl(): ?string { return $this->twitterUrl; }
    public function setTwitterUrl(?string $twitterUrl): static { $this->twitterUrl = $twitterUrl; return $this; }

    public function getInstagramUrl(): ?string { return $this->instagramUrl; }
    public function setInstagramUrl(?string $instagramUrl): static { $this->instagramUrl = $instagramUrl; return $this; }
}