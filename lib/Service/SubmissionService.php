<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use RuntimeException;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\TokenMapper;

class SubmissionService {

    public function __construct(
        private IDBConnection $db,
        private ApplicationService $applicationService,
        private ApplicationMapper $applicationMapper,
        private VerificationService $verificationService,
        private TokenMapper $tokenMapper,
        private MailService $mailService,
        private IURLGenerator $urlGenerator,
        private LoggerInterface $logger
    ) {
    }

    public function submit(array $data): void {

        // Validierung vor Beginn der Transaktion.

        $data = $this->applicationService->validate($data);

        $email = $data['email'];
        $emailHash = hash('sha256', $email);

        $application = null;
        $rawToken = null;

        $this->db->beginTransaction();

        try {

            // Exklusive Sperre für diese E-Mail-Adresse.

            $this->db->executeStatement(
                'INSERT INTO *PREFIX*va_submission_locks
                    (email_hash)
                 VALUES (?)
                 ON DUPLICATE KEY UPDATE
                    email_hash = email_hash',
                [$emailHash]
            );

            if (!$this->hasBlockingApplication($email)) {

                $application =
                    $this->applicationService->create($data);

                $rawToken =
                    $this->verificationService->createToken(
                        $application
                    );
            }

            // Sperreintrag innerhalb der Transaktion entfernen.

            $qb = $this->db->getQueryBuilder();

            $qb->delete('va_submission_locks')
                ->where(
                    $qb->expr()->eq(
                        'email_hash',
                        $qb->createNamedParameter($emailHash)
                    )
                )
                ->executeStatement();

            $this->db->commit();

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }

        // Bei einem Duplikat keine weitere Mail versenden.

        if ($application === null || $rawToken === null) {
            return;
        }

        // E-Mail erst nach erfolgreichem Commit versenden.

        try {

            $verificationUrl =
                $this->urlGenerator->linkToRouteAbsolute(
                    'vereinsaufnahme.verification.show',
                    ['token' => $rawToken]
                );

            $this->mailService->sendVerificationMail(
                $application,
                $verificationUrl
            );

        } catch (\Throwable $e) {

            $this->logger->error(
                'Versand der Verifizierungsmail fehlgeschlagen.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $application->getId(),
                    'exceptionClass' => get_class($e),
                ]
            );

            // Nicht zugestellten Token ungültig machen,
            // damit ein neuer Antrag möglich bleibt.

            $token = $this->tokenMapper->findByHash(
                hash('sha256', $rawToken)
            );

            $token->setExpiresAt(time());

            $this->tokenMapper->update($token);

            throw new RuntimeException(
                'Die Bestätigungsmail konnte nicht versendet werden.'
            );
        }
    }

    private function hasBlockingApplication(
        string $email
    ): bool {

        $applications =
            $this->applicationMapper->findByEmail($email);

        foreach ($applications as $application) {

            $status = $application->getStatus();

            if ($status === Application::STATUS_REJECTED) {
                continue;
            }

            if (
                $status ===
                Application::STATUS_PENDING_VERIFICATION
            ) {

                $tokens = $this->tokenMapper->findByApplication(
                    $application->getId()
                );

                foreach ($tokens as $token) {

                    if (
                        $token->getPurpose() ===
                            \OCA\Vereinsaufnahme\Db\Token::PURPOSE_EMAIL_VERIFICATION
                        && $token->getUsedAt() === null
                        && $token->getExpiresAt() > time()
                    ) {
                        return true;
                    }
                }

                continue;
            }

            // Alle anderen Status blockieren einen neuen Antrag.

            return true;
        }

        return false;
    }
}
