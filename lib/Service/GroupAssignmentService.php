<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use LogicException;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;

/**
 * Adds the linked account to the Nextcloud group frozen in the
 * admission plan: member_linked → group_assigned.
 *
 * Only adds, never removes: existing group memberships stay untouched.
 * The group must still be one of the groups selected in the admin
 * settings. Adding is idempotent; a retry after a crash finds the
 * account already in the group and only persists the checkpoint.
 */
class GroupAssignmentService {

    public const STEP_ASSIGNED = 'group_assigned';

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private AdmissionCheckpointGuard $guard,
        private GroupMappingService $groupMappingService,
        private IGroupManager $groupManager
    ) {
    }

    /**
     * @return string the assigned group id
     */
    public function assign(int $applicationId): string {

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
            throw new DomainException('Ungültige Antrags-ID.');
        }

        if ($this->db->inTransaction()) {
            throw new LogicException(
                'Es ist bereits eine Datenbanktransaktion aktiv.'
            );
        }

        $this->db->beginTransaction();

        try {

            $application = $this->guard->lock($applicationId);

            $plan = $this->guard
                ->validateAdmission($application, $applicationId)['plan'];

            $step = $application->getIntegrationStep();
            $groupId = $plan['nextcloudGroup'] ?? null;

            $this->guard->assertReferences($application);

            if (
                !is_string($groupId) ||
                trim($groupId) === '' ||
                !in_array(
                    $step,
                    [MemberLinkService::STEP_LINKED, self::STEP_ASSIGNED],
                    true
                )
            ) {
                throw new DomainException(
                    AdmissionCheckpointGuard::INVALID_STATE
                );
            }

            $user = $this->guard
                ->validateLinkedMember($application, $applicationId);

            if ($step === self::STEP_ASSIGNED) {
                // Done before; a later manual removal is an admin
                // decision and is not undone automatically.
                $this->db->commit();

                return $groupId;
            }

            try {
                $this->groupMappingService->assertUsableGroup($groupId);
            } catch (\RuntimeException $e) {
                throw new DomainException(
                    'Die geplante Nextcloud-Gruppe ist nicht mehr '
                    . 'ausgewählt oder existiert nicht. Eine manuelle '
                    . 'Prüfung ist erforderlich.',
                    0,
                    $e
                );
            }

            $group = $this->groupManager->get($groupId);

            if (!$group instanceof IGroup || $group->getGID() !== $groupId) {
                throw new DomainException(
                    'Die geplante Nextcloud-Gruppe wurde nicht gefunden.'
                );
            }

            if (!$group->inGroup($user)) {

                if (!$group->canAddUser()) {
                    throw new DomainException(
                        'Zur geplanten Nextcloud-Gruppe können keine '
                        . 'Konten hinzugefügt werden. Eine manuelle '
                        . 'Prüfung ist erforderlich.'
                    );
                }

                $group->addUser($user);

                // addUser() returns silently if no backend added the
                // account.
                if (!$group->inGroup($user)) {
                    throw new DomainException(
                        'Das Konto konnte der Nextcloud-Gruppe nicht '
                        . 'hinzugefügt werden.'
                    );
                }
            }

            $application->setIntegrationStep(self::STEP_ASSIGNED);
            $application->setUpdatedAt(time());

            $this->applicationMapper->update($application);

            $this->db->commit();

            return $groupId;

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }
}
