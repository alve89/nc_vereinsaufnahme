<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCP\IDBConnection;
use OCP\IConfig;

class AdmissionLockService {

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private AdmissionService $admissionService,
        private UsernameService $usernameService,
        private AdmissionConfigurationValidator $configurationValidator
    ) {
    }

    public function claim(int $applicationId): array {

        if (
            $this->config->getAppValue(
                'vereinsaufnahme',
                'automatic_admission_enabled',
                'no'
            ) !== 'yes'
        ) {
            throw new \DomainException(
                'Die automatische Aufnahme ist deaktiviert.'
            );
        }

        $application = $this->applicationMapper
            ->find($applicationId);

        $email = mb_strtolower(
            trim($application->getEmail())
        );

        $emailHash = hash('sha256', $email);

        $this->db->beginTransaction();

        try {

            // Antragsübergreifende E-Mail-Sperre
            $this->db->executeStatement(
                'INSERT INTO *PREFIX*va_submission_locks
                 (email_hash) VALUES (?)
                 ON DUPLICATE KEY UPDATE
                 email_hash = email_hash',
                [$emailHash]
            );

            // Exklusive Sperre des Antrags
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

            if ($lockedId === false || $lockedId === null) {
                throw new \DomainException(
                    'Der Antrag wurde nicht gefunden.'
                );
            }

            $application = $this->applicationMapper
                ->find($applicationId);

            if (
                mb_strtolower(trim($application->getEmail()))
                !== $email
            ) {
                throw new \DomainException(
                    'Die E-Mail-Adresse wurde verändert.'
                );
            }

            // Andere laufende Aufnahmen ausschließen
            foreach (
                $this->applicationMapper->findByEmail($email)
                as $other
            ) {
                if (
                    (int)$other->getId() !== $applicationId &&
                    in_array(
                        $other->getStatus(),
                        [
                            Application::STATUS_PROCESSING,
                            Application::STATUS_COMPLETED,
                        ],
                        true
                    )
                ) {
                    throw new \DomainException(
                        'Eine andere Aufnahme mit dieser '
                        . 'E-Mail-Adresse existiert bereits.'
                    );
                }
            }

            // Vollständige erneute Vorprüfung
            $plan = $this->admissionService
                ->preflight($applicationId);

            $now = time();

            $joinedAt = (
                new \DateTimeImmutable(
                    '@' . $application->getDecidedAt()
                )
            )->setTimezone(
                new \DateTimeZone('Europe/Berlin')
            )->format('Y-m-d');

            $contributionStart = (
                new \DateTimeImmutable(
                    $joinedAt,
                    new \DateTimeZone('Europe/Berlin')
                )
            )->modify(
                'first day of next month'
            )->format('Y-m-d');

            $plannedNcUserId =
                $plan['accountAction'] === 'link_existing'
                    ? $plan['existingNcUserId']
                    : $this->usernameService->generate(
                        $application->getFirstName(),
                        $application->getLastName()
                    );

            $plan['joinedAt'] = $joinedAt;
            $plan['contributionStart'] = $contributionStart;
            $plan['plannedNcUserId'] = $plannedNcUserId;
            $plan['plannedAt'] = $now;
            $plan['planVersion'] = 1;

            $application->setAdmissionPlan(
                json_encode(
                    $plan,
                    JSON_THROW_ON_ERROR |
                    JSON_UNESCAPED_UNICODE
                )
            );

            $application->setJoinedAt($joinedAt);

            // Do not start processing if the frozen plan could not be
            // completed (e.g. contribution start already passed).
            $this->configurationValidator
                ->validateBeforeCreation($application, $plan);

            $application->setAccountAction(
                $plan['accountAction']
            );
            $application->setPlannedNcUserId(
                $plannedNcUserId
            );

            $application->setStatus(
                Application::STATUS_PROCESSING
            );

            $application->setProcessingStartedAt($now);

            $application->setProcessingAttempts(
                $application->getProcessingAttempts() + 1
            );

            $application->setIntegrationStep('validated');
            $application->setProcessingError(null);
            $application->setUpdatedAt($now);

            $this->applicationMapper->update($application);

            $this->db->executeStatement(
                'DELETE FROM *PREFIX*va_submission_locks
                 WHERE email_hash = ?',
                [$emailHash]
            );

            $this->db->commit();

            return $plan;

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }
}
