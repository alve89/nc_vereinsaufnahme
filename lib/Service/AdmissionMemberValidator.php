<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsbuchhaltung\Db\Member;

/**
 * Shared check that a member of the accounting app is the member
 * created for an admission.
 */
class AdmissionMemberValidator {

    /**
     * @param string|null $expectedNcUserId the account the member must be
     *                                      linked to; null = not linked
     */
    public function validate(
        Member $member,
        Application $application,
        int $memberId,
        ?string $expectedNcUserId = null
    ): void {

        if (
            $memberId <= 0 ||
            $member->getId() !== $memberId ||
            $member->getMemberType() !== 'person' ||
            $member->getMemberNumber() === null ||
            $member->getMemberNumber() !==
                $application->getMemberNumber() ||
            $member->getJoinedAt() === null ||
            $member->getJoinedAt() !== $application->getJoinedAt() ||
            $this->normalizeEmail($member->getEmail()) === '' ||
            $this->normalizeEmail($member->getEmail()) !==
                $this->normalizeEmail($application->getEmail()) ||
            $member->getNcUserId() !== $expectedNcUserId ||
            $member->getLeftAt() !== null ||
            $member->getRedactedAt() !== null
        ) {
            throw new DomainException(
                'Das Mitglied stimmt nicht mit dem Aufnahmeantrag '
                . 'überein. Eine manuelle Prüfung ist erforderlich.'
            );
        }
    }

    private function normalizeEmail(?string $value): string {
        return mb_strtolower(trim($value ?? ''));
    }
}
