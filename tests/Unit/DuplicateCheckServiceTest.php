<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\DuplicateCheckService;
use OCA\Vereinsbuchhaltung\Db\Member;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DuplicateCheckServiceTest extends TestCase {

    #[DataProvider('scenarios')]
    public function testDuplicateCheck(
        array $accounts,
        array $members,
        string $expectedAction,
        ?string $expectedUid
    ): void {

        $application = new Application();
        $application->setFirstName('Peter');
        $application->setLastName('Meier');
        $application->setEmail('peter@example.org');

        $users = [];

        foreach ($accounts as $uid) {
            $user = $this->createStub(IUser::class);

            $user->method('getUID')
                ->willReturn($uid);

            $users[] = $user;
        }

        $userManager = $this->createMock(
            IUserManager::class
        );

        $userManager->expects(self::once())
            ->method('getByEmail')
            ->with('peter@example.org')
            ->willReturn($users);

        $memberEntities = [];

        foreach ($members as $i => $data) {

            $member = new Member();

            $member->setId($i + 1);
            $member->setFirstName(
                $data['firstName'] ?? 'Max'
            );
            $member->setLastName(
                $data['lastName'] ?? 'Mustermann'
            );
            $member->setEmail($data['email']);
            $member->setNcUserId(
                $data['ncUserId'] ?? null
            );

            $memberEntities[] = $member;
        }

        $memberService = $this->createStub(
            MemberService::class
        );

        $memberService->method('findAll')
            ->willReturn($memberEntities);

        $service = new DuplicateCheckService(
            $userManager,
            $memberService
        );

        $result = $service->check($application);

        self::assertSame(
            $expectedAction,
            $result['accountAction']
        );

        self::assertSame(
            $expectedUid,
            $result['existingNcUserId']
        );

        self::assertSame(
            $expectedAction === 'blocked',
            $result['hasDuplicates']
        );
    }

    public static function scenarios(): array {

        return [

            'New member and account' => [
                [],
                [],
                'create_new',
                null,
            ],

            'Existing member email' => [
                [],
                [
                    ['email' => 'peter@example.org'],
                ],
                'blocked',
                null,
            ],

            'Case insensitive member email' => [
                [],
                [
                    ['email' => 'PETER@EXAMPLE.ORG'],
                ],
                'blocked',
                null,
            ],

            'Identical name different email' => [
                [],
                [
                    [
                        'firstName' => 'Peter',
                        'lastName' => 'Meier',
                        'email' => 'other@example.org',
                    ],
                ],
                'create_new',
                null,
            ],

            'One existing Nextcloud account' => [
                ['peter.meier'],
                [],
                'link_existing',
                'peter.meier',
            ],

            'Multiple matching accounts' => [
                ['peter.meier', 'peter.meier2'],
                [],
                'blocked',
                null,
            ],

            'Account already linked to another member' => [
                ['peter.meier'],
                [
                    [
                        'email' => 'other@example.org',
                        'ncUserId' => 'peter.meier',
                    ],
                ],
                'blocked',
                null,
            ],

            'Existing member and account' => [
                ['peter.meier'],
                [
                    ['email' => 'peter@example.org'],
                ],
                'blocked',
                null,
            ],

            'Unrelated existing member' => [
                [],
                [
                    [
                        'email' => 'other@example.org',
                        'ncUserId' => 'max.mustermann',
                    ],
                ],
                'create_new',
                null,
            ],

            'Duplicate results for same account' => [
                ['peter.meier', 'peter.meier'],
                [],
                'link_existing',
                'peter.meier',
            ],

            'Account with unrelated username' => [
                ['completely.different'],
                [],
                'link_existing',
                'completely.different',
            ],
        ];
    }
}
