<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use LogicException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCP\IConfig;
use OCP\IDBConnection;

class MemberNumberReservationService {

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private MemberNumberService $memberNumberService,
        private AdmissionStateValidator $stateValidator
    ) {
    }

    public function reserve(int $applicationId): string {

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
                $lockedId === false ||
                $lockedId === null ||
                (string)$lockedId !== (string)$applicationId
            ) {
                throw new DomainException(
                    'Der Antrag wurde nicht gefunden.'
                );
            }

            $application = $this->applicationMapper
                ->find($applicationId);

            $this->stateValidator->validateApplication(
                $application,
                $applicationId
            );

            if ($application->getMemberId() !== null) {
                throw new DomainException(
                    'Der Antrag besitzt bereits eine Mitglieds-ID.'
                );
            }

            $number = $application->getMemberNumber();

            if (
                $application->getIntegrationStep() ===
                'number_reserved'
            ) {
                $this->stateValidator->validateNumber(
                    $number,
                    $application->getJoinedAt()
                );

                $this->db->commit();

                return $number;
            }

            if (
                $application->getIntegrationStep() !==
                'validated' ||
                $number !== null
            ) {
                throw new DomainException(
                    'Ungültiger Integrationszustand.'
                );
            }

            $number = $this->memberNumberService
                ->generateWithinTransaction(
                    $application->getJoinedAt()
                );

            $this->stateValidator->validateNumber(
                $number,
                $application->getJoinedAt()
            );

            $application->setMemberNumber($number);
            $application->setIntegrationStep(
                'number_reserved'
            );
            $application->setUpdatedAt(time());

            $this->applicationMapper->update(
                $application
            );

            $this->db->commit();

            return $number;

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }

}
