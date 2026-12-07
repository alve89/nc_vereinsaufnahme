<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use LogicException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;

/**
 * Provides the Nextcloud account of an admission.
 *
 * link_existing: the single existing account with the application's
 * email address is re-validated and recorded. No external side effect.
 *
 * create_new: the intent is persisted first (account_pending), then the
 * account is created outside of a transaction, immediately marked with
 * the application id, disabled until the member sets an own password,
 * and finally recorded (account_ready). A retry adopts an existing
 * account only if it carries the marker of this application, never
 * logged in, uses the database backend and has no foreign email
 * address. Every other case stops for manual review.
 */
class AccountProvisioningService {

    public const MARKER_APP = 'vereinsaufnahme';
    public const MARKER_KEY = 'application_id';

    public const STEP_PENDING = 'account_pending';
    public const STEP_READY = 'account_ready';

    private const PREVIOUS_STEP = 'assignment_created';
    private const DATABASE_BACKEND = 'Database';

    /** Value of \OC\User\Backend::CREATE_USER (not part of OCP). */
    private const BACKEND_CREATE_USER = 1;

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private AdmissionStateValidator $stateValidator,
        private AdmissionDecisionValidator $decisionValidator,
        private AdmissionConfigurationValidator $configurationValidator,
        private MemberService $memberService,
        private IUserManager $userManager,
        private ISecureRandom $secureRandom,
        private AdmissionMemberValidator $memberValidator
    ) {
    }

    public function provision(int $applicationId): string {

        if (
            $this->config->getAppValue(
                'vereinsaufnahme',
                'automatic_admission_enabled',
                'no'
            ) !== 'yes'
        ) {
            throw new DomainException(
                'Die automatische Aufnahme ist deaktiviert.'
            );
        }

        if ($applicationId <= 0) {
            throw new DomainException(
                'Ungültige Antrags-ID.'
            );
        }

        if ($this->db->inTransaction()) {
            throw new LogicException(
                'Es ist bereits eine Datenbanktransaktion aktiv.'
            );
        }

        $result = $this->prepare($applicationId);

        if ($result['done']) {
            return $result['uid'];
        }

        // External side effect outside of any own transaction.
        $user = $result['user'] ?? $this->createAccount(
            $result['uid']
        );

        $this->finalizeAccount(
            $user,
            $result['application'],
            $applicationId
        );

        return $this->complete($applicationId, $result['uid']);
    }

    /**
     * First transaction: validation, link_existing, intent.
     *
     * @return array{done: bool, uid: string, application?: Application, user?: IUser}
     */
    private function prepare(int $applicationId): array {

        $this->db->beginTransaction();

        try {

            $application = $this->lockAndValidate($applicationId);

            $uid = $application->getPlannedNcUserId();
            $step = $application->getIntegrationStep();
            $action = $application->getAccountAction();

            if ($step === self::STEP_READY) {

                if ($application->getNcUserId() !== $uid) {
                    throw new DomainException(
                        'Das gespeicherte Konto stimmt nicht '
                        . 'mit dem Aufnahmeplan überein.'
                    );
                }

                $this->validateRecordedAccount(
                    $application,
                    $applicationId
                );

                $this->db->commit();

                return ['done' => true, 'uid' => $uid];
            }

            if ($application->getNcUserId() !== null) {
                throw new DomainException(
                    'Ungültiger Integrationszustand.'
                );
            }

            if ($action === 'link_existing') {

                if ($step !== self::PREVIOUS_STEP) {
                    throw new DomainException(
                        'Ungültiger Integrationszustand.'
                    );
                }

                $this->validateExistingAccount($application);

                $this->persistStep(
                    $application,
                    self::STEP_READY,
                    $uid
                );

                $this->db->commit();

                return ['done' => true, 'uid' => $uid];
            }

            if (
                $step !== self::PREVIOUS_STEP &&
                $step !== self::STEP_PENDING
            ) {
                throw new DomainException(
                    'Ungültiger Integrationszustand.'
                );
            }

            $this->assertDatabaseBackendOnly();

            $user = null;

            if ($this->userManager->userExists($uid)) {

                if ($step !== self::STEP_PENDING) {
                    throw new DomainException(
                        'Der geplante Benutzername ist inzwischen '
                        . 'vergeben. Eine manuelle Prüfung ist '
                        . 'erforderlich.'
                    );
                }

                $user = $this->adoptOwnAccount(
                    $application,
                    $applicationId
                );

            } else {

                $this->assertEmailUnused($application);
            }

            if ($step !== self::STEP_PENDING) {
                $this->persistStep(
                    $application,
                    self::STEP_PENDING,
                    null
                );
            }

            $this->db->commit();

            $result = [
                'done' => false,
                'uid' => $uid,
                'application' => $application,
            ];

            if ($user !== null) {
                $result['user'] = $user;
            }

            return $result;

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }

    /**
     * Second transaction: record the finalized account.
     */
    private function complete(int $applicationId, string $uid): string {

        $this->db->beginTransaction();

        try {

            $application = $this->lockAndValidate($applicationId);

            if (
                $application->getIntegrationStep() !==
                    self::STEP_PENDING ||
                $application->getNcUserId() !== null ||
                $application->getAccountAction() !== 'create_new' ||
                $application->getPlannedNcUserId() !== $uid
            ) {
                throw new DomainException(
                    'Der Antrag wurde während der Kontoanlage verändert. '
                    . 'Eine manuelle Prüfung ist erforderlich.'
                );
            }

            $user = $this->userManager->get($uid);

            if (!$user instanceof IUser) {
                throw new DomainException(
                    'Das angelegte Konto wurde nicht gefunden.'
                );
            }

            $this->validateOwnAccount(
                $user,
                $application,
                $applicationId,
                true
            );

            $this->persistStep(
                $application,
                self::STEP_READY,
                $uid
            );

            $this->db->commit();

            return $uid;

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }

    private function lockAndValidate(int $applicationId): Application {

        $result = $this->db->executeQuery(
            'SELECT id FROM *PREFIX*va_applications
             WHERE id = ? FOR UPDATE',
            [$applicationId]
        );

        try {
            $lockedId = $result->fetchOne();
        } finally {
            $result->closeCursor();
        }

        if (
            (!is_int($lockedId) && !is_string($lockedId)) ||
            (string)$lockedId !== (string)$applicationId
        ) {
            throw new DomainException(
                'Der Antrag wurde nicht gefunden.'
            );
        }

        $application = $this->applicationMapper->find($applicationId);

        $plan = $this->stateValidator->validateApplication(
            $application,
            $applicationId,
            true,
            true
        );

        $decision = $this->decisionValidator
            ->validate($application, $applicationId);

        if (
            ($plan['approvals'] ?? null) !== $decision['approvals'] ||
            ($plan['rejections'] ?? null) !== $decision['rejections']
        ) {
            throw new DomainException(
                'Der Aufnahmeplan stimmt nicht mit '
                . 'dem Vorstandsbeschluss überein.'
            );
        }

        $this->stateValidator->validateNumber(
            $application->getMemberNumber(),
            $application->getJoinedAt()
        );

        $this->configurationValidator
            ->validatePlan($application, $plan);

        $action = $application->getAccountAction();
        $uid = $application->getPlannedNcUserId();

        $expectedExistingUid = $action === 'link_existing'
            ? $uid
            : null;

        if (
            !array_key_exists('existingNcUserId', $plan) ||
            $plan['existingNcUserId'] !== $expectedExistingUid
        ) {
            throw new DomainException(
                'Der gespeicherte Aufnahmeplan ist ungültig.'
            );
        }

        $memberId = $application->getMemberId();
        $assignmentId = $application->getAssignmentId();

        if (
            $memberId === null ||
            $memberId <= 0 ||
            $assignmentId === null ||
            $assignmentId <= 0
        ) {
            throw new DomainException(
                'Ungültiger Integrationszustand.'
            );
        }

        $this->memberValidator->validate(
            $this->memberService->find($memberId),
            $application,
            $memberId
        );

        return $application;
    }

    private function validateExistingAccount(
        Application $application
    ): void {

        $uid = $application->getPlannedNcUserId();
        $email = $this->normalizeEmail($application->getEmail());

        $matches = [];

        foreach ($this->userManager->getByEmail($email) as $user) {
            $matches[] = $user->getUID();
        }

        $matches = array_values(array_unique($matches));

        if ($matches !== [$uid]) {
            throw new DomainException(
                'Die Kontozuordnung hat sich verändert. '
                . 'Eine manuelle Prüfung ist erforderlich.'
            );
        }

        $user = $this->userManager->get($uid);

        if (
            !$user instanceof IUser ||
            $user->getUID() !== $uid ||
            !$user->isEnabled() ||
            $this->normalizeEmail($user->getSystemEMailAddress()) !==
                $email
        ) {
            throw new DomainException(
                'Das vorhandene Konto kann nicht übernommen werden. '
                . 'Eine manuelle Prüfung ist erforderlich.'
            );
        }

        $this->assertAccountNotLinked($uid);
    }

    private function validateRecordedAccount(
        Application $application,
        int $applicationId
    ): void {

        $this->validateAccountIdentity($application, $applicationId);

        $this->assertAccountNotLinked(
            $application->getPlannedNcUserId()
        );
    }

    /**
     * Checks that the planned account still is the account of this
     * admission: existing account still enabled with the application's
     * email address, or own account carrying the marker of this
     * application. Does not check member links; usable after linking.
     */
    public function validateAccountIdentity(
        Application $application,
        int $applicationId
    ): IUser {

        $uid = $application->getPlannedNcUserId();

        $user = is_string($uid) && $uid !== ''
            ? $this->userManager->get($uid)
            : null;

        if (!$user instanceof IUser || $user->getUID() !== $uid) {
            throw new DomainException(
                'Das gespeicherte Konto wurde nicht gefunden.'
            );
        }

        $emailMatches =
            $this->normalizeEmail($user->getSystemEMailAddress()) ===
                $this->normalizeEmail($application->getEmail());

        $valid = match ($application->getAccountAction()) {
            'link_existing' =>
                $user->isEnabled() && $emailMatches,
            'create_new' =>
                $emailMatches &&
                $this->hasMarker($uid, $applicationId) &&
                $user->getBackendClassName() === self::DATABASE_BACKEND,
            default => false,
        };

        if (!$valid) {
            throw new DomainException(
                'Das gespeicherte Konto stimmt nicht '
                . 'mit dem Aufnahmeantrag überein. '
                . 'Eine manuelle Prüfung ist erforderlich.'
            );
        }

        if ($application->getAccountAction() === 'create_new') {
            $this->assertNoForeignEmailAccounts($application, $uid);
        }

        return $user;
    }

    /**
     * Retry after an interrupted creation: adopt only an account that
     * provably belongs to this application.
     */
    private function adoptOwnAccount(
        Application $application,
        int $applicationId
    ): IUser {

        $uid = $application->getPlannedNcUserId();
        $user = $this->userManager->get($uid);

        if (
            !$user instanceof IUser ||
            $user->getUID() !== $uid ||
            !$this->hasMarker($uid, $applicationId) ||
            $user->getLastLogin() !== 0 ||
            $user->getBackendClassName() !== self::DATABASE_BACKEND
        ) {
            throw new DomainException(
                'Ein Konto mit dem geplanten Benutzernamen existiert '
                . 'bereits und stammt nicht nachweislich aus diesem '
                . 'Antrag. Eine manuelle Prüfung ist erforderlich.'
            );
        }

        $email = $this->normalizeEmail($user->getSystemEMailAddress());

        if (
            $email !== '' &&
            $email !== $this->normalizeEmail($application->getEmail())
        ) {
            throw new DomainException(
                'Das teilweise angelegte Konto besitzt eine fremde '
                . 'E-Mail-Adresse. Eine manuelle Prüfung ist '
                . 'erforderlich.'
            );
        }

        $this->assertNoForeignEmailAccounts($application, $uid);
        $this->assertAccountNotLinked($uid);

        return $user;
    }

    private function validateOwnAccount(
        IUser $user,
        Application $application,
        int $applicationId,
        bool $requireFresh
    ): void {

        $uid = $application->getPlannedNcUserId();

        if (
            $user->getUID() !== $uid ||
            !$this->hasMarker($uid, $applicationId) ||
            $user->getBackendClassName() !== self::DATABASE_BACKEND ||
            $this->normalizeEmail($user->getSystemEMailAddress()) !==
                $this->normalizeEmail($application->getEmail()) ||
            (
                $requireFresh &&
                (
                    $user->isEnabled() ||
                    $user->getLastLogin() !== 0
                )
            )
        ) {
            throw new DomainException(
                'Das angelegte Konto stimmt nicht mit dem '
                . 'Aufnahmeantrag überein. Eine manuelle Prüfung '
                . 'ist erforderlich.'
            );
        }

        $this->assertNoForeignEmailAccounts($application, $uid);
        $this->assertAccountNotLinked($uid);
    }

    private function createAccount(string $uid): IUser {

        // Random password that is never stored, logged or returned.
        // It contains every character class to satisfy password policies.
        $password = $this->secureRandom->generate(
            12,
            ISecureRandom::CHAR_UPPER
        ) . $this->secureRandom->generate(
            12,
            ISecureRandom::CHAR_LOWER
        ) . $this->secureRandom->generate(
            12,
            ISecureRandom::CHAR_DIGITS
        ) . $this->secureRandom->generate(
            12,
            ISecureRandom::CHAR_SYMBOLS
        );

        $user = $this->userManager->createUser($uid, $password);

        unset($password);

        if (!$user instanceof IUser || $user->getUID() !== $uid) {
            throw new DomainException(
                'Das Konto konnte nicht angelegt werden.'
            );
        }

        return $user;
    }

    /**
     * Idempotent completion of a newly created (or adopted) account.
     * The marker is written first to keep the window without proof of
     * origin as small as possible.
     */
    private function finalizeAccount(
        IUser $user,
        Application $application,
        int $applicationId
    ): void {

        $uid = $user->getUID();

        if (!$this->hasMarker($uid, $applicationId)) {
            $this->config->setUserValue(
                $uid,
                self::MARKER_APP,
                self::MARKER_KEY,
                (string)$applicationId
            );
        }

        if ($user->getBackendClassName() !== self::DATABASE_BACKEND) {
            throw new DomainException(
                'Das Konto wurde nicht in der Nextcloud-Datenbank '
                . 'angelegt. Eine manuelle Prüfung ist erforderlich.'
            );
        }

        if ($user->isEnabled()) {
            $user->setEnabled(false);
        }

        $email = $this->normalizeEmail($application->getEmail());

        if ($this->normalizeEmail($user->getSystemEMailAddress()) !== $email) {
            $user->setSystemEMailAddress($email);
        }

        $displayName = trim(
            trim($application->getFirstName() ?? '')
            . ' '
            . trim($application->getLastName() ?? '')
        );

        if ($displayName !== '' && $user->getDisplayName() !== $displayName) {
            $user->setDisplayName($displayName);
        }
    }

    private function assertDatabaseBackendOnly(): void {

        foreach ($this->userManager->getBackends() as $backend) {

            // getBackendName() is not part of OCP\UserInterface.
            $name = method_exists($backend, 'getBackendName')
                ? $backend->getBackendName()
                : null;

            if (
                $backend->implementsActions(self::BACKEND_CREATE_USER) &&
                $name !== self::DATABASE_BACKEND
            ) {
                throw new DomainException(
                    'Ein weiteres Benutzer-Backend kann Konten anlegen. '
                    . 'Die automatische Kontoanlage wird nicht '
                    . 'unterstützt.'
                );
            }
        }
    }

    private function assertEmailUnused(Application $application): void {

        $email = $this->normalizeEmail($application->getEmail());

        if (count($this->userManager->getByEmail($email)) !== 0) {
            throw new DomainException(
                'Inzwischen existiert ein Konto mit dieser '
                . 'E-Mail-Adresse. Eine manuelle Prüfung ist '
                . 'erforderlich.'
            );
        }
    }

    private function assertNoForeignEmailAccounts(
        Application $application,
        string $uid
    ): void {

        $email = $this->normalizeEmail($application->getEmail());

        foreach ($this->userManager->getByEmail($email) as $user) {
            if ($user->getUID() !== $uid) {
                throw new DomainException(
                    'Inzwischen existiert ein weiteres Konto mit '
                    . 'dieser E-Mail-Adresse. Eine manuelle Prüfung '
                    . 'ist erforderlich.'
                );
            }
        }
    }

    private function assertAccountNotLinked(string $uid): void {

        foreach ($this->memberService->findAll() as $member) {
            if ($member->getNcUserId() === $uid) {
                throw new DomainException(
                    'Das Konto ist bereits mit einem Mitglied '
                    . 'verknüpft. Eine manuelle Prüfung ist '
                    . 'erforderlich.'
                );
            }
        }
    }

    private function hasMarker(string $uid, int $applicationId): bool {
        return $this->config->getUserValue(
            $uid,
            self::MARKER_APP,
            self::MARKER_KEY,
            ''
        ) === (string)$applicationId;
    }

    private function persistStep(
        Application $application,
        string $step,
        ?string $ncUserId
    ): void {

        $application->setIntegrationStep($step);
        $application->setNcUserId($ncUserId);
        $application->setUpdatedAt(time());

        $this->applicationMapper->update($application);
    }

    private function normalizeEmail(?string $value): string {
        return mb_strtolower(trim($value ?? ''));
    }
}
