<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsbuchhaltung\Service\ContributionGroupService;
use OCP\IConfig;

class AdmissionService {

    private const APP_ID = 'vereinsaufnahme';

    public function __construct(
        private ApplicationMapper $applicationMapper,
        private AdmissionDecisionValidator $decisionValidator,
        private ContributionGroupService $contributionGroupService,
        private GroupMappingService $groupMappingService,
        private CountryService $countryService,
        private IConfig $config,
        private DuplicateCheckService $duplicateCheckService
    ) {
    }

    public function preflight(int $applicationId): array {

        $application = $this->applicationMapper->find(
            $applicationId
        );

        if ($application->getStatus() !== Application::STATUS_APPROVED) {
            throw new \DomainException(
                'Der Antrag wurde nicht genehmigt.'
            );
        }

        if (
            $application->getMemberId() !== null ||
            $application->getNcUserId() !== null ||
            $application->getIntegrationStep() !== null ||
            $application->getProcessingStartedAt() !== null ||
            $application->getProcessingAttempts() !== 0 ||
            $application->getAdmissionPlan() !== null ||
            $application->getMemberNumber() !== null ||
            $application->getAssignmentId() !== null ||
            $application->getJoinedAt() !== null ||
            $application->getAccountAction() !== null ||
            $application->getPlannedNcUserId() !== null ||
            $application->getCompletedAt() !== null ||
            $application->getProcessingError() !== null
        ) {
            throw new \DomainException(
                'Der Antrag wurde bereits verarbeitet.'
            );
        }

        $decision = $this->decisionValidator->validate(
            $application,
            $applicationId
        );

        $duplicateCheck = $this->duplicateCheckService
            ->check($application);

        if ($duplicateCheck['hasDuplicates']) {
            throw new \DomainException(
                'Die E-Mail-Adresse oder Kontozuordnung '
                . 'ist nicht eindeutig.'
            );
        }

        $configKey = match ($application->getMembershipType()) {
            Application::MEMBERSHIP_ACTIVE =>
                'contribution_group_active',

            Application::MEMBERSHIP_PASSIVE =>
                'contribution_group_passive',

            default => throw new \DomainException(
                'Unbekannte Mitgliedschaftsart.'
            ),
        };

        $groupId = (int)$this->config->getAppValue(
            self::APP_ID,
            $configKey,
            '0'
        );

        if ($groupId <= 0) {
            throw new \DomainException(
                'Keine Beitragsgruppe konfiguriert.'
            );
        }

        $group = $this->contributionGroupService->find($groupId);

        if (!$group->getIsActive()) {
            throw new \DomainException(
                'Die Beitragsgruppe ist nicht aktiv.'
            );
        }

        $amount = $group->getDefaultMonthlyAmountCents();
        $interval = $group->getDefaultInterval();

        if (
            $amount < $group->getMinMonthlyAmountCents() ||
            $amount < 0 ||
            !in_array(
                $interval,
                $group->getAllowedIntervalsArray(),
                true
            )
        ) {
            throw new \DomainException(
                'Ungültige Beitragskonfiguration.'
            );
        }

        $nextcloudGroup = $this->groupMappingService
            ->resolveGroup($groupId);

        $country = $this->countryService->normalize(
            $application->getCountry()
        );

        return [
            'applicationId' => $applicationId,
            'status' => $application->getStatus(),
            'approvals' => $decision['approvals'],
            'rejections' => $decision['rejections'],
            'membershipType' => $application->getMembershipType(),
            'country' => $country,
            'contributionGroupId' => $groupId,
            'contributionGroupName' => $group->getName(),
            'monthlyAmountCents' => $amount,
            'intervalMonths' => $interval,
            'nextcloudGroup' => $nextcloudGroup,
            'accountAction' => $duplicateCheck['accountAction'],
            'existingNcUserId' => $duplicateCheck['existingNcUserId'],
            'automaticAdmissionEnabled' =>
                $this->config->getAppValue(
                    self::APP_ID,
                    'automatic_admission_enabled',
                    'no'
                ) === 'yes',
        ];
    }
}
