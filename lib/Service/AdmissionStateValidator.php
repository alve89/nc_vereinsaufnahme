<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;

class AdmissionStateValidator {

    public function validateApplication(
        Application $application,
        int $applicationId,
        bool $allowAssignmentId = false,
        bool $allowNcUserId = false
    ): array {

        if (
            $applicationId <= 0 ||
            $application->getId() !== $applicationId ||
            $application->getStatus() !==
                Application::STATUS_PROCESSING ||
            $application->getProcessingStartedAt() === null ||
            $application->getProcessingAttempts() < 1 ||
            $application->getProcessingError() !== null ||
            (
                !$allowAssignmentId &&
                $application->getAssignmentId() !== null
            ) ||
            (
                !$allowNcUserId &&
                $application->getNcUserId() !== null
            ) ||
            $application->getCompletedAt() !== null
        ) {
            throw new DomainException(
                'Der Antrag ist nicht zur Aufnahmeverarbeitung freigegeben.'
            );
        }

        $decidedAt = $application->getDecidedAt();
        $verifiedAt = $application->getVerifiedAt();
        $votingStartedAt = $application->getVotingStartedAt();
        $createdAt = $application->getCreatedAt();
        $processingStartedAt =
            $application->getProcessingStartedAt();

        if (
            $createdAt === null ||
            $createdAt <= 0 ||
            $verifiedAt === null ||
            $verifiedAt < $createdAt ||
            $votingStartedAt === null ||
            $votingStartedAt < $verifiedAt ||
            $decidedAt === null ||
            $decidedAt < $votingStartedAt ||
            $processingStartedAt < $decidedAt ||
            $processingStartedAt > time()
        ) {
            throw new DomainException(
                'Ungültige Aufnahmezeitstempel.'
            );
        }

        $plan = json_decode(
            $application->getAdmissionPlan() ?? 'null',
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $joinedAt = (
            new \DateTimeImmutable('@' . $decidedAt)
        )->setTimezone(
            new \DateTimeZone('Europe/Berlin')
        )->format('Y-m-d');

        if (
            !is_array($plan) ||
            ($plan['planVersion'] ?? null) !== 1 ||
            ($plan['applicationId'] ?? null) !==
                $applicationId ||
            ($plan['status'] ?? null) !==
                Application::STATUS_APPROVED ||
            ($plan['automaticAdmissionEnabled'] ?? null)
                !== true ||
            ($plan['joinedAt'] ?? null) !== $joinedAt ||
            $application->getJoinedAt() !== $joinedAt ||
            ($plan['plannedAt'] ?? null) !==
                $processingStartedAt ||
            ($plan['membershipType'] ?? null) !==
                $application->getMembershipType() ||
            !in_array(
                $application->getMembershipType(),
                [
                    Application::MEMBERSHIP_ACTIVE,
                    Application::MEMBERSHIP_PASSIVE,
                ],
                true
            ) ||
            ($plan['accountAction'] ?? null) !==
                $application->getAccountAction() ||
            ($plan['plannedNcUserId'] ?? null) !==
                $application->getPlannedNcUserId() ||
            !in_array(
                $application->getAccountAction(),
                ['create_new', 'link_existing'],
                true
            ) ||
            !is_string($application->getPlannedNcUserId()) ||
            trim($application->getPlannedNcUserId()) === ''
        ) {
            throw new DomainException(
                'Der gespeicherte Aufnahmeplan ist ungültig.'
            );
        }
        return $plan;
    }

    public function validateNumber(
        ?string $number,
        string $joinedAt
    ): void {

        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $joinedAt
        );

        if (
            $date === false ||
            $date->format('Y-m-d') !== $joinedAt
        ) {
            throw new DomainException(
                'Ungültiges Beitrittsdatum.'
            );
        }

        $year = substr($joinedAt, 0, 4);

        if (
            $number === null ||
            preg_match(
                '/^' . $year . '-([0-9]{4,19})$/D',
                $number,
                $matches
            ) !== 1
        ) {
            throw new DomainException(
                'Ungültige reservierte Mitgliedsnummer.'
            );
        }

        $digits = ltrim($matches[1], '0');
        $maximum = (string) PHP_INT_MAX;

        if (
            $digits === '' ||
            strlen($digits) > strlen($maximum) ||
            (
                strlen($digits) === strlen($maximum) &&
                strcmp($digits, $maximum) > 0
            ) ||
            sprintf(
                '%04d-%04d',
                (int)$year,
                (int)$digits
            ) !== $number
        ) {
            throw new DomainException(
                'Ungültige reservierte Mitgliedsnummer.'
            );
        }
    }
}
