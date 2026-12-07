<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Db;

use OCP\AppFramework\Db\Entity;

class Token extends Entity {

    public const PURPOSE_EMAIL_VERIFICATION = 'email_verification';
    public const PURPOSE_PASSWORD_SETUP = 'password_setup';

    protected $applicationId;
    protected $tokenHash;
    protected $purpose;
    protected $createdAt;
    protected $expiresAt;
    protected $usedAt;

    public function __construct() {

        foreach ([
            'id',
            'applicationId',
            'createdAt',
            'expiresAt',
            'usedAt',
        ] as $field) {
            $this->addType($field, 'integer');
        }
    }
}
