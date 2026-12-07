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

class MemberCreationService {

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private AdmissionStateValidator $stateValidator,
        private AdmissionDecisionValidator $decisionValidator,
        private DuplicateCheckService $duplicateCheckService,
        private MemberService $memberService,
        private CountryService $countryService,
        private AdmissionConfigurationValidator $configurationValidator,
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
                    $applicationId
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

            $country = $this->countryService->normalize(
                $application->getCountry()
            );

            if (($plan['country'] ?? null) !== $country) {
                throw new DomainException(
                    'Der Ländercode stimmt nicht mit '
                    . 'dem Aufnahmeplan überein.'
                );
            }

            $step = $application->getIntegrationStep();
            $memberId = $application->getMemberId();

            if ($step === 'member_created') {

                if ($memberId === null || $memberId <= 0) {
                    throw new DomainException(
                        'Die gespeicherte Mitglieds-ID ist ungültig.'
                    );
                }

                $member = $this->memberService->find($memberId);

                $this->validateMember(
                    $member,
                    $application,
                    $memberId
                );

                $this->db->commit();

                return $memberId;
            }

            if (
                $step !== 'number_reserved' ||
                $memberId !== null
            ) {
                throw new DomainException(
                    'Ungültiger Integrationszustand.'
                );
            }

            $duplicates = $this->duplicateCheckService
                ->check($application);

            $expectedExistingUid =
                $application->getAccountAction() === 'link_existing'
                    ? $application->getPlannedNcUserId()
                    : null;

            if (
                !array_key_exists('existingNcUserId', $plan) ||
                $plan['existingNcUserId'] !== $expectedExistingUid ||
                ($duplicates['hasDuplicates'] ?? null) !== false ||
                ($duplicates['accountAction'] ?? null) !==
                    $application->getAccountAction() ||
                !array_key_exists('existingNcUserId', $duplicates) ||
                $duplicates['existingNcUserId'] !==
                    $expectedExistingUid
            ) {
                throw new DomainException(
                    'Die E-Mail-Adresse oder Kontozuordnung '
                    . 'hat sich verändert. '
                    . 'Eine manuelle Prüfung ist erforderlich.'
                );
            }

            // Stop before the first external side effect if the
            // contribution assignment could not be created afterwards.
            $this->configurationValidator
                ->validateBeforeCreation($application, $plan);

            $member = $this->memberService->create([
                'memberType' => 'person',
                'firstName' => $application->getFirstName(),
                'lastName' => $application->getLastName(),
                'email' => $application->getEmail(),
                'phone' => $application->getPhone(),
                'street' => $application->getStreet(),
                'postalCode' => $application->getPostalCode(),
                'city' => $application->getCity(),
                'country' => $country,
                'memberNumber' => $application->getMemberNumber(),
                'joinedAt' => $application->getJoinedAt(),
            ]);

            $memberId = $member->getId();

            if ($memberId === null || $memberId <= 0) {
                throw new DomainException(
                    'Das Mitglied besitzt keine gültige ID.'
                );
            }

            $this->validateMember(
                $member,
                $application,
                $memberId
            );

            $application->setMemberId($memberId);
            $application->setIntegrationStep('member_created');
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
        int $memberId
    ): void {
        $this->memberValidator->validate(
            $member,
            $application,
            $memberId
        );
    }
}
