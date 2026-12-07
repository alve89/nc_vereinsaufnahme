<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Db;

use OCP\AppFramework\Db\Entity;

class Vote extends Entity {

    public const DECISION_APPROVE = 'approve';
    public const DECISION_REJECT = 'reject';

    protected $applicationId;
    protected $voterUid;
    protected $decision;
    protected $votedAt;

    public function __construct() {

        $this->addType('id', 'integer');
        $this->addType('applicationId', 'integer');
        $this->addType('votedAt', 'integer');
    }
}
