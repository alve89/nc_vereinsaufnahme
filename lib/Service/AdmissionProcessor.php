<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCP\IConfig;

/**
 * Runs the implemented admission steps one after another, starting at
 * the persisted checkpoint. Any stop is recorded as visible processing
 * error and the original exception is rethrown.
 *
 * Not wired to the voting yet (see ROADMAP: orchestration).
 */
class AdmissionProcessor {

    /** Last checkpoint implemented so far. */
    public const FINAL_STEP = AdmissionCompletionService::STEP_COMPLETED;

    private const MAX_STEPS = 10;

    public function __construct(
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private AdmissionLockService $lockService,
        private MemberNumberReservationService $numberReservation,
        private MemberCreationService $memberCreation,
        private ContributionAssignmentService $contributionAssignment,
        private AccountProvisioningService $accountProvisioning,
        private MemberLinkService $memberLink,
        private GroupAssignmentService $groupAssignment,
        private InvitationService $invitation,
        private AdmissionCompletionService $completion,
        private AdmissionFailureService $failureService
    ) {
    }

    /**
     * @return string the reached checkpoint
     */
    public function process(int $applicationId): string {

        if (
            $this->config->getAppValue(
                'vereinsaufnahme',
                'automatic_admission_enabled',
                'no'
            ) !== 'yes'
        ) {
            // Not a stop of this admission; nothing to record.
            throw new DomainException(
                'Die automatische Aufnahme ist deaktiviert.'
            );
        }

        if ($applicationId <= 0) {
            throw new DomainException('Ungültige Antrags-ID.');
        }

        $application = $this->applicationMapper->find($applicationId);

        if ($application->getProcessingError() !== null) {
            // Already stopped: wait for manual review, keep first reason.
            throw new DomainException(
                'Die Aufnahme ist gestoppt. '
                . 'Eine manuelle Prüfung ist erforderlich.'
            );
        }

        try {

            for ($i = 0; $i < self::MAX_STEPS; $i++) {

                $step = $application->getIntegrationStep();

                if ($step === self::FINAL_STEP) {
                    return $step;
                }

                $this->runStep($application, $applicationId);

                $application = $this->applicationMapper
                    ->find($applicationId);

                if ($application->getIntegrationStep() === $step) {
                    throw new DomainException(
                        'Die Aufnahmeverarbeitung kommt nicht voran.'
                    );
                }
            }

            throw new DomainException(
                'Die Aufnahmeverarbeitung kommt nicht voran.'
            );

        } catch (\Throwable $e) {

            $this->failureService->record($applicationId, $e);

            throw $e;
        }
    }

    private function runStep(
        Application $application,
        int $applicationId
    ): void {

        $step = $application->getIntegrationStep();
        $status = $application->getStatus();

        if ($step === null) {

            if ($status !== Application::STATUS_APPROVED) {
                throw new DomainException(
                    'Der Antrag ist nicht zur Aufnahme freigegeben.'
                );
            }

            $this->lockService->claim($applicationId);

            return;
        }

        match ($step) {
            'validated' =>
                $this->numberReservation->reserve($applicationId),
            'number_reserved' =>
                $this->memberCreation->create($applicationId),
            'member_created' =>
                $this->contributionAssignment->create($applicationId),
            'assignment_created',
            AccountProvisioningService::STEP_PENDING =>
                $this->accountProvisioning->provision($applicationId),
            AccountProvisioningService::STEP_READY =>
                $this->memberLink->link($applicationId),
            MemberLinkService::STEP_LINKED =>
                $this->groupAssignment->assign($applicationId),
            GroupAssignmentService::STEP_ASSIGNED,
            InvitationService::STEP_PENDING =>
                $this->invitation->send($applicationId),
            InvitationService::STEP_SENT =>
                $this->completion->complete($applicationId),
            default => throw new DomainException(
                'Unbekannter Integrationszustand.'
            ),
        };
    }
}
