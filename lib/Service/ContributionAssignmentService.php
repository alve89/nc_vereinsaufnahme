<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use LogicException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsbuchhaltung\Db\Assignment;
use OCA\Vereinsbuchhaltung\Db\AssignmentEvent;
use OCA\Vereinsbuchhaltung\Service\AssignmentService;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\IConfig;
use OCP\IDBConnection;

class ContributionAssignmentService {

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private AdmissionStateValidator $stateValidator,
        private AdmissionDecisionValidator $decisionValidator,
        private MemberService $memberService,
        private AdmissionConfigurationValidator $configurationValidator,
        private AssignmentService $assignmentService,
        private AdmissionMemberValidator $memberValidator
    ) {
    }

    public function create(int $applicationId): int {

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

        $this->db->beginTransaction();

        try {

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

            $application = $this->applicationMapper
                ->find($applicationId);

            $plan = $this->stateValidator
                ->validateApplication(
                    $application,
                    $applicationId,
                    true
                );

            $decision = $this->decisionValidator
                ->validate($application, $applicationId);

            if (
                ($plan['approvals'] ?? null) !==
                    $decision['approvals'] ||
                ($plan['rejections'] ?? null) !==
                    $decision['rejections']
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

            $memberId = $application->getMemberId();
            $assignmentId = $application->getAssignmentId();
            $step = $application->getIntegrationStep();

            if (
                $memberId === null ||
                $memberId <= 0 ||
                !in_array(
                    $step,
                    ['member_created', 'assignment_created'],
                    true
                )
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

            if ($step === 'assignment_created') {

                if ($assignmentId === null || $assignmentId <= 0) {
                    throw new DomainException(
                        'Ungültige gespeicherte Beitragszuordnung.'
                    );
                }

                $assignment = $this->assignmentService
                    ->find($assignmentId);

                $this->validateAssignment(
                    $assignment,
                    $application,
                    $plan,
                    $assignmentId
                );

                $this->db->commit();

                return $assignmentId;
            }

            if ($assignmentId !== null) {
                throw new DomainException(
                    'Der Antrag besitzt bereits eine Beitragszuordnung.'
                );
            }

            $this->configurationValidator
                ->validateBeforeCreation($application, $plan);

            if (
                count(
                    $this->assignmentService->findByMember($memberId)
                ) !== 0
            ) {
                throw new DomainException(
                    'Das Mitglied besitzt bereits Beitragszuordnungen. '
                    . 'Eine manuelle Prüfung ist erforderlich.'
                );
            }

            $assignment = $this->assignmentService->create(
                $memberId,
                $plan['contributionGroupId'],
                $plan['intervalMonths'],
                $plan['monthlyAmountCents'],
                Assignment::PAYMENT_METHOD_DIRECT_DEBIT,
                $plan['contributionStart'],
                null,
                null,
                null,
                AssignmentEvent::ACTOR_SYSTEM,
                null,
                'Automatische Vereinsaufnahme, Antrag #'
                    . $applicationId
            );

            $assignmentId = $assignment->getId();

            if ($assignmentId === null || $assignmentId <= 0) {
                throw new DomainException(
                    'Die Beitragszuordnung besitzt keine gültige ID.'
                );
            }

            $this->validateAssignment(
                $assignment,
                $application,
                $plan,
                $assignmentId
            );

            $application->setAssignmentId($assignmentId);
            $application->setIntegrationStep('assignment_created');
            $application->setUpdatedAt(time());

            $this->applicationMapper->update($application);

            $this->db->commit();

            return $assignmentId;

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }

    private function validateAssignment(
        Assignment $assignment,
        Application $application,
        array $plan,
        int $assignmentId
    ): void {

        if (
            $assignment->getId() !== $assignmentId ||
            $assignment->getMemberId() !==
                $application->getMemberId() ||
            $assignment->getGroupId() !==
                $plan['contributionGroupId'] ||
            $assignment->getIntervalMonths() !==
                $plan['intervalMonths'] ||
            $assignment->getMonthlyAmountCents() !==
                $plan['monthlyAmountCents'] ||
            $assignment->getPaymentMethod() !==
                Assignment::PAYMENT_METHOD_DIRECT_DEBIT ||
            $assignment->getValidFrom() !==
                $plan['contributionStart'] ||
            $assignment->getValidTo() !== null ||
            $assignment->getMinMonthlyAmountOverrideCents() !== null ||
            $assignment->getOverrideReason() !== null
        ) {
            throw new DomainException(
                'Die Beitragszuordnung stimmt nicht '
                . 'mit dem Aufnahmeplan überein.'
            );
        }
    }
}
