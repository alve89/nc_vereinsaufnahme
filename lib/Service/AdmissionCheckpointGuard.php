<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\IDBConnection;
use OCP\IUser;

/**
 * Shared checks of the admission steps after the member was created
 * (linking, group, invitation, completion): lock the application, check
 * decision, plan and member number, the stored references and that
 * account and member still belong to the application.
 *
 * The callers keep their own step checks and their transactions.
 */
class AdmissionCheckpointGuard {

    public const INVALID_STATE = 'Ungültiger Integrationszustand.';

    public function __construct(
        private IDBConnection $db,
        private ApplicationMapper $applicationMapper,
        private AdmissionStateValidator $stateValidator,
        private AdmissionDecisionValidator $decisionValidator,
        private AdmissionConfigurationValidator $configurationValidator,
        private AccountProvisioningService $accountProvisioningService,
        private MemberService $memberService,
        private AdmissionMemberValidator $memberValidator
    ) {
    }

    /**
     * Locks the application row (FOR UPDATE) inside the caller's
     * transaction and loads the application.
     */
    public function lock(int $applicationId): Application {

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
            throw new DomainException('Der Antrag wurde nicht gefunden.');
        }

        return $this->applicationMapper->find($applicationId);
    }

    /**
     * Processing state, board decision, member number and plan.
     *
     * @return array{plan: array, decision: array}
     */
    public function validateAdmission(
        Application $application,
        int $applicationId
    ): array {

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

        $this->configurationValidator->validatePlan($application, $plan);

        return ['plan' => $plan, 'decision' => $decision];
    }

    /**
     * Member, contribution assignment and account are stored and the
     * account is the planned one.
     */
    public function assertReferences(Application $application): void {

        $memberId = $application->getMemberId();

        if (
            $memberId === null ||
            $memberId <= 0 ||
            $application->getAssignmentId() === null ||
            $application->getAssignmentId() <= 0 ||
            $application->getNcUserId() === null ||
            $application->getNcUserId() !==
                $application->getPlannedNcUserId()
        ) {
            throw new DomainException(self::INVALID_STATE);
        }
    }

    /**
     * The account belongs to the application and the member is linked
     * with it.
     */
    public function validateLinkedMember(
        Application $application,
        int $applicationId
    ): IUser {

        $user = $this->validateAccount($application, $applicationId);

        $memberId = (int)$application->getMemberId();

        $this->memberValidator->validate(
            $this->memberService->find($memberId),
            $application,
            $memberId,
            $application->getPlannedNcUserId()
        );

        return $user;
    }

    public function validateAccount(
        Application $application,
        int $applicationId
    ): IUser {

        return $this->accountProvisioningService
            ->validateAccountIdentity($application, $applicationId);
    }
}
