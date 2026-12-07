<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsbuchhaltung\Service\ContributionGroupService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;

/**
 * Validates the contribution and group part of a frozen admission plan.
 *
 * The values frozen in the plan remain authoritative. Changed defaults
 * of a contribution group do not block an admission; a plan that is no
 * longer compatible with the current configuration does.
 */
class AdmissionConfigurationValidator {

    private const APP_ID = 'vereinsaufnahme';
    private const TIMEZONE = 'Europe/Berlin';
    private const SUPPORTED_INTERVALS = [1, 2, 3, 4, 6, 12];

    public function __construct(
        private IConfig $config,
        private ContributionGroupService $contributionGroupService,
        private GroupMappingService $groupMappingService,
        private ITimeFactory $timeFactory
    ) {
    }

    /**
     * Time-independent structural validation of the contribution plan.
     * Safe to use when re-validating already completed steps.
     */
    public function validatePlan(
        Application $application,
        array $plan
    ): void {

        $joinedAt = $application->getJoinedAt();

        $joinedDate = is_string($joinedAt)
            ? \DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $joinedAt,
                new \DateTimeZone(self::TIMEZONE)
            )
            : false;

        if (
            $joinedDate === false ||
            $joinedDate->format('Y-m-d') !== $joinedAt
        ) {
            throw new DomainException(
                'Ungültiges Beitrittsdatum.'
            );
        }

        $expectedStart = $joinedDate
            ->modify('first day of next month')
            ->format('Y-m-d');

        if (
            !is_int($plan['contributionGroupId'] ?? null) ||
            $plan['contributionGroupId'] <= 0 ||
            !is_int($plan['monthlyAmountCents'] ?? null) ||
            $plan['monthlyAmountCents'] < 0 ||
            !is_int($plan['intervalMonths'] ?? null) ||
            !in_array(
                $plan['intervalMonths'],
                self::SUPPORTED_INTERVALS,
                true
            ) ||
            ($plan['contributionStart'] ?? null) !== $expectedStart
        ) {
            throw new DomainException(
                'Ungültiger Beitragsplan.'
            );
        }
    }

    /**
     * Full validation before any new side effect (claim, member
     * creation, contribution assignment). Stops instead of silently
     * changing the contribution start or the frozen values.
     */
    public function validateBeforeCreation(
        Application $application,
        array $plan
    ): void {

        $this->validatePlan($application, $plan);

        $today = $this->timeFactory
            ->getDateTime(
                'now',
                new \DateTimeZone(self::TIMEZONE)
            )
            ->format('Y-m-d');

        if ($plan['contributionStart'] < $today) {
            throw new DomainException(
                'Der Beitragsbeginn liegt in der Vergangenheit. '
                . 'Eine manuelle Prüfung ist erforderlich.'
            );
        }

        $configKey = match ($application->getMembershipType()) {
            Application::MEMBERSHIP_ACTIVE =>
                'contribution_group_active',
            Application::MEMBERSHIP_PASSIVE =>
                'contribution_group_passive',
            default => throw new DomainException(
                'Unbekannte Mitgliedschaftsart.'
            ),
        };

        $configuredGroupId = $this->config->getAppValue(
            self::APP_ID,
            $configKey,
            ''
        );

        if (
            $configuredGroupId !==
                (string)$plan['contributionGroupId']
        ) {
            throw new DomainException(
                'Die konfigurierte Beitragsgruppe wurde verändert.'
            );
        }

        $group = $this->contributionGroupService
            ->find($plan['contributionGroupId']);

        if (
            $group->getId() !== $plan['contributionGroupId'] ||
            !$group->getIsActive() ||
            $plan['monthlyAmountCents'] <
                $group->getMinMonthlyAmountCents() ||
            !in_array(
                $plan['intervalMonths'],
                $group->getAllowedIntervalsArray(),
                true
            )
        ) {
            throw new DomainException(
                'Die Beitragsgruppenkonfiguration '
                . 'ist nicht mehr mit dem Aufnahmeplan vereinbar.'
            );
        }

        $nextcloudGroup = $plan['nextcloudGroup'] ?? null;

        if (
            !is_string($nextcloudGroup) ||
            trim($nextcloudGroup) === ''
        ) {
            throw new DomainException(
                'Ungültige Nextcloud-Gruppe im Aufnahmeplan.'
            );
        }

        $this->groupMappingService
            ->assertUsableGroup($nextcloudGroup);
    }
}
