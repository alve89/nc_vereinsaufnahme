<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\IUserManager;

class DuplicateCheckService {

    public function __construct(
        private IUserManager $userManager,
        private MemberService $memberService
    ) {
    }

    private function normalizeEmail(?string $value): string {
        return mb_strtolower(trim($value ?? ''));
    }

    public function check(Application $application): array {

        $email = $this->normalizeEmail(
            $application->getEmail()
        );

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException(
                'Ungültige E-Mail-Adresse.'
            );
        }

        $accountMatches = [];
        $emailMatches = [];
        $linkedMemberMatches = [];

        foreach (
            $this->userManager->getByEmail($email)
            as $user
        ) {
            $accountMatches[] = $user->getUID();
        }

        $accountMatches = array_values(
            array_unique($accountMatches)
        );

        foreach ($this->memberService->findAll() as $member) {

            if (
                $this->normalizeEmail($member->getEmail())
                === $email
            ) {
                $emailMatches[] = (int)$member->getId();
            }

            if (
                $member->getNcUserId() !== null &&
                in_array(
                    $member->getNcUserId(),
                    $accountMatches,
                    true
                )
            ) {
                $linkedMemberMatches[] = (int)$member->getId();
            }
        }

        $hasDuplicates =
            count($emailMatches) > 0 ||
            count($linkedMemberMatches) > 0 ||
            count($accountMatches) > 1;

        $accountAction = match (true) {
            $hasDuplicates => 'blocked',
            count($accountMatches) === 1 => 'link_existing',
            default => 'create_new',
        };

        return [
            'hasDuplicates' => $hasDuplicates,
            'nextcloudAccounts' => $accountMatches,
            'memberEmailMatches' => $emailMatches,
            'linkedMemberMatches' => $linkedMemberMatches,
            'accountAction' => $accountAction,
            'existingNcUserId' =>
                $accountAction === 'link_existing'
                    ? $accountMatches[0]
                    : null,
        ];
    }

    public function assertNoDuplicates(
        Application $application
    ): void {

        $result = $this->check($application);

        if ($result['hasDuplicates']) {
            throw new \DomainException(
                'Die E-Mail-Adresse oder Kontozuordnung '
                . 'ist nicht eindeutig. '
                . 'Eine manuelle Prüfung ist erforderlich.'
            );
        }
    }
}
