<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use LogicException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCA\Vereinsbuchhaltung\Service\SelfServiceService;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Sends the welcome mail after the account is in its group:
 * group_assigned → invitation_pending → (mail) → invitation_sent.
 *
 * New accounts receive a one-time link to set their password; existing
 * accounts only a welcome. The intent invitation_pending is persisted
 * before sending. If a run ends there, it is unknown whether the mail
 * went out: the admission stops instead of sending blindly again, and
 * an administrator may send a new invitation explicitly (resend()).
 */
class InvitationService {

    public const STEP_PENDING = 'invitation_pending';
    public const STEP_SENT = 'invitation_sent';

    public const UNCLEAR_DELIVERY =
        'Es ist unklar, ob die Einladung versendet wurde. Bitte prüfen '
        . 'und die Einladung bei Bedarf erneut senden.';

    private const START = 'start';
    private const SKIP = 'skip';
    private const COMPLETED = 'completed';

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private AdmissionCheckpointGuard $guard,
        private PasswordSetupService $passwordSetupService,
        private MailService $mailService,
        private IURLGenerator $urlGenerator,
        private LoggerInterface $logger,
        private IAppManager $appManager,
        private IUserManager $userManager
    ) {
    }

    /**
     * Automatic step of the admission.
     *
     * @return string the reached checkpoint
     */
    public function send(int $applicationId): string {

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

        $this->assertCallable($applicationId);

        $application = $this->begin(
            $applicationId,
            static function (Application $application): string {

                $step = $application->getIntegrationStep();

                if ($step === self::STEP_SENT) {
                    return self::SKIP;
                }

                if ($step === self::STEP_PENDING) {
                    // Never send twice without a human decision.
                    throw new DomainException(self::UNCLEAR_DELIVERY);
                }

                if ($step !== GroupAssignmentService::STEP_ASSIGNED) {
                    throw new DomainException(
                        'Ungültiger Integrationszustand.'
                    );
                }

                return self::START;
            }
        );

        if ($application === null) {
            return self::STEP_SENT;
        }

        $this->deliver($application, $applicationId);

        return self::STEP_SENT;
    }

    /**
     * Sends a new invitation on an administrator's explicit request,
     * also after an unclear delivery. A new password link invalidates
     * the older ones.
     */
    public function resend(int $applicationId, string $actorUid): void {

        $this->assertCallable($applicationId);

        $application = $this->begin(
            $applicationId,
            static function (Application $application): string {

                if (AdmissionCompletionService::isCompleted($application)) {
                    // Completed admissions keep their state; the
                    // administrator sees the result directly.
                    return self::COMPLETED;
                }

                $step = $application->getIntegrationStep();

                if (
                    !in_array(
                        $step,
                        [self::STEP_PENDING, self::STEP_SENT],
                        true
                    )
                ) {
                    throw new DomainException(
                        'Für diesen Antrag kann noch keine Einladung '
                        . 'gesendet werden.'
                    );
                }

                // Only a stop caused by the invitation itself may be
                // released here; other stops need their own review.
                if ($application->getProcessingError() !== null) {

                    if ($step !== self::STEP_PENDING) {
                        throw new DomainException(
                            'Die Aufnahme ist gestoppt. Bitte zuerst '
                            . 'den Stopp prüfen.'
                        );
                    }

                    $application->setProcessingError(null);
                }

                return self::START;
            }
        );

        $this->logger->info(
            'Einladung zur Mitgliedschaft wird erneut gesendet.',
            [
                'app' => 'vereinsaufnahme',
                'applicationId' => $applicationId,
                'actor' => $actorUid,
            ]
        );

        $this->deliver(
            $application,
            $applicationId,
            !AdmissionCompletionService::isCompleted($application)
        );
    }

    private function assertCallable(int $applicationId): void {

        if ($applicationId <= 0) {
            throw new DomainException('Ungültige Antrags-ID.');
        }

        if ($this->db->inTransaction()) {
            throw new LogicException(
                'Es ist bereits eine Datenbanktransaktion aktiv.'
            );
        }
    }

    /**
     * Validates the admission and persists the intent
     * invitation_pending (START), does nothing (SKIP) or only validates
     * a completed admission (COMPLETED).
     *
     * @param callable(Application): string $decide
     */
    private function begin(
        int $applicationId,
        callable $decide
    ): ?Application {

        $this->db->beginTransaction();

        try {

            $application = $this->guard->lock($applicationId);

            $action = $decide($application);

            if ($action === self::COMPLETED) {
                $this->validateCompleted($application, $applicationId);
                $this->db->commit();

                return $application;
            }

            $this->validate($application, $applicationId);

            if ($action === self::SKIP) {
                $this->db->commit();

                return null;
            }

            if ($action !== self::START) {
                throw new LogicException('Unbekannte Aktion.');
            }

            $application->setIntegrationStep(self::STEP_PENDING);
            $application->setUpdatedAt(time());

            $this->applicationMapper->update($application);

            $this->db->commit();

            return $application;

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }

    /**
     * Link to the self-service of vereinsbuchhaltung, only if it is
     * switched on and the member may open the app (Nextcloud's "limit to
     * groups" setting); otherwise the link would lead nowhere.
     */
    private function selfServiceUrl(string $uid, int $applicationId): ?string {

        if ($this->config->getAppValue(
            'vereinsbuchhaltung',
            SelfServiceService::SETTING_ENABLED,
            '0'
        ) !== '1') {
            return null;
        }

        $user = $this->userManager->get($uid);

        if (
            $user === null ||
            !$this->appManager->isEnabledForUser('vereinsbuchhaltung', $user)
        ) {
            $this->logger->info(
                'Self-Service-Link nicht in der Einladung: kein Zugang zu vereinsbuchhaltung.',
                ['app' => 'vereinsaufnahme', 'applicationId' => $applicationId]
            );

            return null;
        }

        return $this->urlGenerator->linkToRouteAbsolute(
            'vereinsbuchhaltung.page.index'
        );
    }

    /**
     * Sends the mail and, with $track, persists invitation_sent. Any
     * error then leaves invitation_pending, i.e. an unclear delivery.
     */
    private function deliver(
        Application $application,
        int $applicationId,
        bool $track = true
    ): void {

        $uid = (string)$application->getNcUserId();

        $passwordUrl = null;

        if ($application->getAccountAction() === 'create_new') {
            $passwordUrl = $this->urlGenerator->linkToRouteAbsolute(
                'vereinsaufnahme.password_setup.show',
                [
                    'token' => $this->passwordSetupService
                        ->createToken($applicationId),
                ]
            );
        }

        $selfServiceUrl = $this->selfServiceUrl($uid, $applicationId);

        $this->mailService->sendInvitationMail(
            $application,
            $uid,
            $passwordUrl,
            $this->urlGenerator->linkToRouteAbsolute(
                'core.login.showLoginForm'
            ),
            $selfServiceUrl
        );

        if (!$track) {
            return;
        }

        $this->db->beginTransaction();

        try {

            $stored = $this->guard->lock($applicationId);

            if ($stored->getIntegrationStep() !== self::STEP_PENDING) {
                throw new DomainException(
                    'Ungültiger Integrationszustand.'
                );
            }

            $stored->setIntegrationStep(self::STEP_SENT);
            $stored->setUpdatedAt(time());

            $this->applicationMapper->update($stored);

            $this->db->commit();

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }

    /**
     * A completed admission: state, account and member still match.
     */
    private function validateCompleted(
        Application $application,
        int $applicationId
    ): void {

        $uid = $application->getPlannedNcUserId();
        $memberId = $application->getMemberId();

        if (
            $application->getId() !== $applicationId ||
            !AdmissionCompletionService::isCompleted($application) ||
            $memberId === null ||
            $memberId <= 0 ||
            !is_string($uid) ||
            $uid === '' ||
            $application->getNcUserId() !== $uid
        ) {
            throw new DomainException('Ungültiger Integrationszustand.');
        }

        $this->guard->validateLinkedMember($application, $applicationId);
    }

    private function validate(
        Application $application,
        int $applicationId
    ): void {

        $this->guard->validateAdmission($application, $applicationId);
        $this->guard->assertReferences($application);
        $this->guard->validateLinkedMember($application, $applicationId);
    }
}
