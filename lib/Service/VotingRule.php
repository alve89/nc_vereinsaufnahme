<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

/**
 * When the board's vote decides an application.
 *
 * The board has at least three active members. An application is approved
 * as soon as the required number of yes votes is reached, and rejected as
 * soon as that number can no longer be reached (also a tie when everyone
 * has voted). The required number must be a majority of the voters, so a
 * minority never decides (administrator's decision, 07.12.2026). Voters
 * and the number are frozen per application when the vote opens.
 */
final class VotingRule {

    public const MIN_BOARD_SIZE = 3;

    /** Two of three, the rule before the number became configurable. */
    public const DEFAULT_REQUIRED_VOTES = 2;

    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    public static function isValid(int $requiredVotes, int $voters): bool {
        return self::problem($requiredVotes, $voters) === null;
    }

    /** Why the number does not fit the board, or null if it does. */
    public static function problem(int $requiredVotes, int $voters): ?string {

        if ($voters < self::MIN_BOARD_SIZE) {
            return 'Die Gruppe „Vorstand“ braucht mindestens '
                . self::MIN_BOARD_SIZE . ' aktive Mitglieder.';
        }

        if (2 * $requiredVotes <= $voters || $requiredVotes > $voters) {
            return 'Bei ' . $voters . ' Stimmberechtigten muss die Mindestzahl '
                . 'gleicher Stimmen zwischen ' . self::smallestMajority($voters)
                . ' und ' . $voters . ' liegen.';
        }

        return null;
    }

    public static function smallestMajority(int $voters): int {
        return intdiv($voters, 2) + 1;
    }

    /**
     * The decision for the votes so far, or null while it is open.
     *
     * @return self::APPROVED|self::REJECTED|null
     */
    public static function outcome(int $approvals, int $rejections, int $requiredVotes, int $voters): ?string {

        if ($approvals >= $requiredVotes) {
            return self::APPROVED;
        }

        // Even if every remaining voter says yes, the number is not reached.
        if ($voters - $rejections < $requiredVotes) {
            return self::REJECTED;
        }

        return null;
    }

    /**
     * The stored list of voters if it is valid: at least three distinct,
     * non-empty user ids.
     *
     * @return list<string>|null
     */
    public static function voters(mixed $decoded): ?array {

        if (!is_array($decoded) || !array_is_list($decoded) || count($decoded) < self::MIN_BOARD_SIZE) {
            return null;
        }

        foreach ($decoded as $uid) {
            if (!is_string($uid) || $uid === '' || trim($uid) !== $uid) {
                return null;
            }
        }

        if (count(array_unique($decoded)) !== count($decoded)) {
            return null;
        }

        return $decoded;
    }
}
