<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCP\IConfig;
use OCP\IGroupManager;

/**
 * Operating switches of the app (automatic admission, test mode, board
 * notifications), stored as app values 'yes'/'no', and the number of equal
 * board votes that decides an application ({@see VotingRule}).
 */
class OperationSettingsService {

    public const APP_ID = 'vereinsaufnahme';

    public const AUTOMATIC = 'automatic_admission_enabled';
    public const TEST_MODE = 'test_mode';
    public const BOARD_NOTIFICATIONS = 'board_notifications_enabled';
    public const BOARD_EMAIL = 'board_email_enabled';
    public const REQUIRED_VOTES = 'required_votes';

    public function __construct(
        private IConfig $config,
        private IGroupManager $groupManager,
    ) {
    }

    /**
     * @return array{automatic: bool, testMode: bool, boardNotifications: bool, boardEmail: bool, activeBoardMembers: int, requiredVotes: int, votingProblem: ?string}
     */
    public function get(): array {
        return [
            'automatic' => $this->isOn(self::AUTOMATIC),
            'testMode' => $this->isOn(self::TEST_MODE),
            'boardNotifications' => $this->isOn(self::BOARD_NOTIFICATIONS),
            'boardEmail' => $this->isOn(self::BOARD_EMAIL),
            'activeBoardMembers' => $this->activeBoardMembers(),
            'requiredVotes' => $this->requiredVotes(),
            'votingProblem' => VotingRule::problem($this->requiredVotes(), $this->activeBoardMembers()),
        ];
    }

    /**
     * @throws DomainException if the number of votes does not fit the board
     *                         (it may stay as it is while the board changes),
     *                         or automatic admission is switched on while it
     *                         does not fit; nothing is changed then
     */
    public function save(
        bool $automatic,
        bool $testMode,
        bool $boardNotifications,
        bool $boardEmail,
        ?int $requiredVotes = null,
    ): void {

        $requiredVotes ??= $this->requiredVotes();
        $problem = VotingRule::problem($requiredVotes, $this->activeBoardMembers());

        if ($problem !== null && $requiredVotes !== $this->requiredVotes()) {
            throw new DomainException($problem);
        }

        if ($automatic && !$this->isOn(self::AUTOMATIC) && $problem !== null) {
            throw new DomainException(
                'Der Automatikmodus kann erst eingeschaltet werden, wenn '
                . 'Vorstand und Mindestzahl der Stimmen zusammenpassen. ' . $problem
            );
        }

        $this->config->setAppValue(self::APP_ID, self::REQUIRED_VOTES, (string)$requiredVotes);

        $this->set(self::TEST_MODE, $testMode);
        $this->set(self::BOARD_NOTIFICATIONS, $boardNotifications);
        $this->set(self::BOARD_EMAIL, $boardEmail);

        // Last, so it never runs with outdated switches.
        $this->set(self::AUTOMATIC, $automatic);
    }

    /** Equal votes that decide; applies to applications whose vote opens from now on. */
    public function requiredVotes(): int {

        $value = $this->config->getAppValue(self::APP_ID, self::REQUIRED_VOTES, '');

        return ctype_digit($value) && (int)$value > 0 ? (int)$value : VotingRule::DEFAULT_REQUIRED_VOTES;
    }

    public function activeBoardMembers(): int {

        $group = $this->groupManager->get('Vorstand');

        if ($group === null) {
            return 0;
        }

        $count = 0;

        foreach ($group->getUsers() as $user) {
            if ($user->isEnabled()) {
                $count++;
            }
        }

        return $count;
    }

    private function isOn(string $key): bool {
        return $this->config->getAppValue(self::APP_ID, $key, 'no') === 'yes';
    }

    private function set(string $key, bool $on): void {
        $this->config->setAppValue(self::APP_ID, $key, $on ? 'yes' : 'no');
    }
}
