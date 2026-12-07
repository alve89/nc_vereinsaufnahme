<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use InvalidArgumentException;
use LogicException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Token;
use OCA\Vereinsaufnahme\Db\TokenMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\HintException;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Security\Events\ValidatePasswordPolicyEvent;

/**
 * Lets a newly admitted member choose an own password for the account
 * created during admission. Using the one-time link sets the password
 * and enables the account; no administrator approval is involved.
 *
 * The native password reset refuses disabled accounts, hence this own
 * flow. Only the SHA-256 hash of a token is stored (va_tokens,
 * purpose password_setup). A new link invalidates older ones.
 */
class PasswordSetupService {

    public const LIFETIME = 7 * 24 * 60 * 60;

    public const MIN_LENGTH = 10;

    /** Nextcloud refuses longer passwords at login. */
    public const MAX_LENGTH = 469;

    /** Checkpoints after which the account is complete. */
    private const READY_STEPS = [
        GroupAssignmentService::STEP_ASSIGNED,
        InvitationService::STEP_PENDING,
        InvitationService::STEP_SENT,
    ];

    private const INVALID_LINK =
        'Dieser Link ist ungültig, abgelaufen oder wurde bereits verwendet.';

    public function __construct(
        private IDBConnection $db,
        private ApplicationMapper $applicationMapper,
        private TokenMapper $tokenMapper,
        private AccountProvisioningService $accountProvisioningService,
        private IEventDispatcher $eventDispatcher
    ) {
    }

    /**
     * Creates a new link token for the admitted member and invalidates
     * all unused older ones.
     *
     * @return string the raw token, to be sent to the member only
     */
    public function createToken(int $applicationId): string {

        if ($applicationId <= 0) {
            throw new DomainException('Ungültige Antrags-ID.');
        }

        $this->assertNoTransaction();

        $this->db->beginTransaction();

        try {

            $application = $this->lock($applicationId);

            $this->assertEligibleUser($application, $applicationId);

            $now = time();

            $qb = $this->db->getQueryBuilder();

            $qb->update('va_tokens')
                ->set(
                    'expires_at',
                    $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)
                )
                ->where($qb->expr()->eq(
                    'application_id',
                    $qb->createNamedParameter(
                        $applicationId,
                        IQueryBuilder::PARAM_INT
                    )
                ))
                ->andWhere($qb->expr()->eq(
                    'purpose',
                    $qb->createNamedParameter(Token::PURPOSE_PASSWORD_SETUP)
                ))
                ->andWhere($qb->expr()->isNull('used_at'))
                ->andWhere($qb->expr()->gt(
                    'expires_at',
                    $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)
                ))
                ->executeStatement();

            $rawToken = bin2hex(random_bytes(32));

            $token = new Token();
            $token->setApplicationId($applicationId);
            $token->setTokenHash(hash('sha256', $rawToken));
            $token->setPurpose(Token::PURPOSE_PASSWORD_SETUP);
            $token->setCreatedAt($now);
            $token->setExpiresAt($now + self::LIFETIME);

            $this->tokenMapper->insert($token);

            $this->db->commit();

            return $rawToken;

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }

    /**
     * Checks a link without using it.
     *
     * @return string the login name of the account
     */
    public function inspect(string $rawToken): string {

        $token = $this->findToken($rawToken);

        $application = $this->applicationMapper
            ->find($token->getApplicationId());

        return $this->assertEligibleUser(
            $application,
            $token->getApplicationId()
        )->getUID();
    }

    /**
     * Uses the link: sets the password and enables the account in one
     * transaction together with marking the token as used.
     *
     * @throws InvalidArgumentException password rejected, link unchanged
     * @throws DomainException link or account not (or no longer) valid
     * @return string the login name of the account
     */
    public function setPassword(string $rawToken, string $password): string {

        $this->validatePassword($password);

        $token = $this->findToken($rawToken);

        $this->assertNoTransaction();

        $this->db->beginTransaction();

        try {

            $application = $this->lock($token->getApplicationId());

            $user = $this->assertEligibleUser(
                $application,
                $token->getApplicationId()
            );

            $now = time();

            $qb = $this->db->getQueryBuilder();

            $affected = $qb->update('va_tokens')
                ->set(
                    'used_at',
                    $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)
                )
                ->where($qb->expr()->eq(
                    'id',
                    $qb->createNamedParameter(
                        $token->getId(),
                        IQueryBuilder::PARAM_INT
                    )
                ))
                ->andWhere($qb->expr()->eq(
                    'purpose',
                    $qb->createNamedParameter(Token::PURPOSE_PASSWORD_SETUP)
                ))
                ->andWhere($qb->expr()->isNull('used_at'))
                ->andWhere($qb->expr()->gt(
                    'expires_at',
                    $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)
                ))
                ->executeStatement();

            if ($affected !== 1) {
                throw new DomainException(self::INVALID_LINK);
            }

            try {
                $changed = $user->setPassword($password);
            } catch (HintException $e) {
                throw new InvalidArgumentException(
                    $this->hint($e),
                    0,
                    $e
                );
            }

            if ($changed !== true) {
                throw new \RuntimeException(
                    'Das Passwort konnte nicht gespeichert werden.'
                );
            }

            $user->setEnabled(true);

            if (!$user->isEnabled()) {
                throw new \RuntimeException(
                    'Das Konto konnte nicht aktiviert werden.'
                );
            }

            $this->db->commit();

            return $user->getUID();

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }

    /**
     * Length and the configured Nextcloud password policy, checked
     * before any lock is taken.
     */
    private function validatePassword(string $password): void {

        $length = mb_strlen($password);

        if ($length < self::MIN_LENGTH) {
            throw new InvalidArgumentException(
                'Das Passwort muss mindestens '
                . self::MIN_LENGTH . ' Zeichen lang sein.'
            );
        }

        if ($length > self::MAX_LENGTH || strlen($password) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('Das Passwort ist zu lang.');
        }

        try {
            $this->eventDispatcher->dispatchTyped(
                new ValidatePasswordPolicyEvent($password)
            );
        } catch (HintException $e) {
            throw new InvalidArgumentException($this->hint($e), 0, $e);
        }
    }

    private function hint(HintException $e): string {

        $hint = trim($e->getHint());

        return $hint !== ''
            ? $hint
            : 'Das Passwort erfüllt die Passwortrichtlinie nicht.';
    }

    private function findToken(string $rawToken): Token {

        if (!preg_match('/\A[a-f0-9]{64}\z/', $rawToken)) {
            throw new DomainException(self::INVALID_LINK);
        }

        try {
            $token = $this->tokenMapper->findByHash(hash('sha256', $rawToken));
        } catch (DoesNotExistException $e) {
            throw new DomainException(self::INVALID_LINK);
        }

        if (
            $token->getPurpose() !== Token::PURPOSE_PASSWORD_SETUP ||
            $token->getUsedAt() !== null ||
            $token->getExpiresAt() === null ||
            $token->getExpiresAt() <= time() ||
            $token->getApplicationId() === null ||
            $token->getApplicationId() <= 0
        ) {
            throw new DomainException(self::INVALID_LINK);
        }

        return $token;
    }

    /**
     * Only the account created by this admission, never used so far.
     * Existing accounts (link_existing) keep their own password.
     */
    private function assertEligibleUser(
        Application $application,
        int $applicationId
    ): IUser {

        $uid = $application->getPlannedNcUserId();

        // Still running (account ready, invitation under way) or
        // completed: the link must keep working after completion.
        $stateAllowed =
            (
                $application->getStatus() === Application::STATUS_PROCESSING &&
                $application->getCompletedAt() === null &&
                $application->getProcessingError() === null &&
                in_array(
                    $application->getIntegrationStep(),
                    self::READY_STEPS,
                    true
                )
            ) ||
            AdmissionCompletionService::isCompleted($application);

        if (
            $application->getId() !== $applicationId ||
            !$stateAllowed ||
            $application->getAccountAction() !== 'create_new' ||
            !is_string($uid) ||
            $uid === '' ||
            $application->getNcUserId() !== $uid
        ) {
            throw new DomainException(self::INVALID_LINK);
        }

        $user = $this->accountProvisioningService
            ->validateAccountIdentity($application, $applicationId);

        if ($user->getUID() !== $uid || $user->getLastLogin() !== 0) {
            throw new DomainException(self::INVALID_LINK);
        }

        return $user;
    }

    private function assertNoTransaction(): void {

        if ($this->db->inTransaction()) {
            throw new LogicException(
                'Es ist bereits eine Datenbanktransaktion aktiv.'
            );
        }
    }

    private function lock(int $applicationId): Application {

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
            throw new DomainException(self::INVALID_LINK);
        }

        return $this->applicationMapper->find($applicationId);
    }
}
