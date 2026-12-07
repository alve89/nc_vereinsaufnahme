<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use LogicException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsbuchhaltung\Db\Member;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * Links the created member with the provided Nextcloud account through
 * the native MemberService. The native link and the checkpoint
 * member_linked are written in one transaction. The persisted board
 * decision is the human confirmation required for the link.
 *
 * An account the admission created itself is linked as a fresh account:
 * vereinsbuchhaltung then counts the link as confirmed right away and
 * sends no confirmation mail (the account cannot belong to anyone else).
 * An existing account keeps vereinsbuchhaltung's confirmation step,
 * because its mail address was set by its owner and is unverified.
 */
class MemberLinkService {

    public const STEP_LINKED = 'member_linked';

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private AdmissionCheckpointGuard $guard,
        private MemberService $memberService,
        private AdmissionMemberValidator $memberValidator
    ) {
    }

    public function link(int $applicationId): int {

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

            $application = $this->guard->lock($applicationId);

            $this->guard->validateAdmission($application, $applicationId);

            $uid = $application->getPlannedNcUserId();
            $memberId = (int)$application->getMemberId();
            $step = $application->getIntegrationStep();

            $this->guard->assertReferences($application);

            if (
                !in_array(
                    $step,
                    [
                        AccountProvisioningService::STEP_READY,
                        self::STEP_LINKED,
                    ],
                    true
                )
            ) {
                throw new DomainException(
                    AdmissionCheckpointGuard::INVALID_STATE
                );
            }

            $this->guard->validateAccount($application, $applicationId);

            $member = $this->memberService->find($memberId);
            $freshAccount = $application->getAccountAction() === 'create_new';

            if ($step === self::STEP_LINKED) {

                $this->validateMember(
                    $member,
                    $application,
                    $memberId,
                    $uid
                );

                $this->assertOnlyLinkedMember($uid, $memberId);

                // Linked before fresh accounts were confirmed directly.
                if ($freshAccount && !$member->isNcLinkConfirmed()) {
                    $this->validateMember(
                        $this->memberService->link($memberId, $uid, true),
                        $application,
                        $memberId,
                        $uid
                    );
                }

                $this->db->commit();

                return $memberId;
            }

            $this->validateMember(
                $member,
                $application,
                $memberId,
                null
            );

            $this->assertOnlyLinkedMember($uid, null);

            $linked = $this->memberService->link($memberId, $uid, $freshAccount);

            $this->validateMember(
                $linked,
                $application,
                $memberId,
                $uid
            );

            $application->setIntegrationStep(self::STEP_LINKED);
            $application->setUpdatedAt(time());

            $this->applicationMapper->update($application);

            $this->db->commit();

            return $memberId;

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }

    private function validateMember(
        Member $member,
        Application $application,
        int $memberId,
        ?string $expectedUid
    ): void {
        $this->memberValidator->validate(
            $member,
            $application,
            $memberId,
            $expectedUid
        );
    }

    /**
     * No other member may be linked to the account. With $memberId the
     * own member is allowed (retry after linking).
     */
    private function assertOnlyLinkedMember(
        string $uid,
        ?int $memberId
    ): void {

        foreach ($this->memberService->findAll() as $member) {
            if (
                $member->getNcUserId() === $uid &&
                $member->getId() !== $memberId
            ) {
                throw new DomainException(
                    'Das Konto ist bereits mit einem anderen Mitglied '
                    . 'verknüpft. Eine manuelle Prüfung ist erforderlich.'
                );
            }
        }
    }
}
