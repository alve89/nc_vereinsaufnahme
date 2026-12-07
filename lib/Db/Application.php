<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Db;

use OCP\AppFramework\Db\Entity;

class Application extends Entity {

    public const STATUS_PENDING_VERIFICATION = 'pending_verification';
    public const STATUS_PENDING_VOTE = 'pending_vote';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';

    public const MEMBERSHIP_ACTIVE = 'active';
    public const MEMBERSHIP_PASSIVE = 'passive';

    protected $firstName;
    protected $lastName;
    protected $street;
    protected $postalCode;
    protected $city;
    protected $country;
    protected $email;
    protected $phone;

    protected $membershipType;
    protected $remarks;

    protected $bindingApplication;
    protected $acceptStatutes;
    protected $acceptContributionRules;
    protected $acknowledgePrivacy;
    protected $mediaConsent;

    protected $statutesVersion;
    protected $contributionRulesVersion;
    protected $privacyVersion;
    protected $mediaConsentVersion;

    protected $status;
    protected $eligibleVoters;

    protected $createdAt;
    protected $updatedAt;
    protected $verifiedAt;
    protected $votingStartedAt;
    protected $decidedAt;
    protected $processingStartedAt;
    protected $completedAt;

    protected $memberId;
    protected $ncUserId;
    protected $integrationStep;
    protected $processingError;
    protected $processingAttempts;

    protected $admissionPlan;
    protected $memberNumber;
    protected $assignmentId;
    protected $joinedAt;
    protected $accountAction;
    protected $plannedNcUserId;
    protected $testApplication;

    /** Equal votes that decide; frozen when the vote opens (VotingRule). */
    protected $requiredVotes = 2;

    public function __construct() {
        $this->addType('assignmentId', 'integer');

        foreach ([
            'id',
            'bindingApplication',
            'acceptStatutes',
            'acceptContributionRules',
            'acknowledgePrivacy',
            'mediaConsent',
            'createdAt',
            'updatedAt',
            'verifiedAt',
            'votingStartedAt',
            'decidedAt',
            'processingStartedAt',
            'completedAt',
            'memberId',
            'processingAttempts',
            'testApplication',
            'requiredVotes',
        ] as $field) {
            $this->addType($field, 'integer');
        }
    }
}
