<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\AccountProvisioningService;
use OCA\Vereinsaufnahme\Service\AdmissionCompletionService;
use OCA\Vereinsaufnahme\Service\AdmissionFailureService;
use OCA\Vereinsaufnahme\Service\AdmissionLockService;
use OCA\Vereinsaufnahme\Service\AdmissionProcessor;
use OCA\Vereinsaufnahme\Service\ContributionAssignmentService;
use OCA\Vereinsaufnahme\Service\GroupAssignmentService;
use OCA\Vereinsaufnahme\Service\InvitationService;
use OCA\Vereinsaufnahme\Service\MemberCreationService;
use OCA\Vereinsaufnahme\Service\MemberLinkService;
use OCA\Vereinsaufnahme\Service\MemberNumberReservationService;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdmissionProcessorTest extends TestCase {

    private const NEXT = [
        'claim' => 'validated',
        'reserve' => 'number_reserved',
        'createMember' => 'member_created',
        'assign' => 'assignment_created',
        'provision' => 'account_ready',
        'link' => 'member_linked',
        'group' => 'group_assigned',
        'invite' => 'invitation_sent',
        'complete' => 'completed',
    ];

    private function createFixture(array $options = []): array {

        $world = (object)[
            'calls' => [],
            'recorded' => [],
            'finds' => 0,
        ];

        $a = new Application();
        $a->setId(7);
        $a->setStatus($options['status'] ?? Application::STATUS_APPROVED);
        $a->setIntegrationStep($options['step'] ?? null);
        $a->setProcessingError($options['error'] ?? null);

        $world->stored = $a;

        $config = $this->createStub(IConfig::class);
        $config->method('getAppValue')
            ->willReturn($options['enabled'] ?? 'yes');

        $mapper = $this->createStub(ApplicationMapper::class);
        $mapper->method('find')->willReturnCallback(
            static function () use ($world) {
                $world->finds++;

                return clone $world->stored;
            }
        );

        $step = static function (string $name) use ($world, $options) {
            return static function (int $id) use ($world, $options, $name) {
                self::assertSame(7, $id);
                $world->calls[] = $name;

                if (isset($options['fail'][$name])) {
                    throw $options['fail'][$name];
                }

                if (!in_array($name, $options['stuck'] ?? [], true)) {
                    $world->stored->setIntegrationStep(self::NEXT[$name]);
                }

                return $name === 'reserve' ? '2026-0001' : 1;
            };
        };

        $lock = $this->createStub(AdmissionLockService::class);
        $lock->method('claim')->willReturnCallback(
            static function (int $id) use ($step) {
                $step('claim')($id);

                return [];
            }
        );

        $reserve = $this->createStub(MemberNumberReservationService::class);
        $reserve->method('reserve')->willReturnCallback(
            static fn (int $id) => (string)$step('reserve')($id)
        );

        $create = $this->createStub(MemberCreationService::class);
        $create->method('create')->willReturnCallback(
            static fn (int $id) => $step('createMember')($id)
        );

        $assign = $this->createStub(ContributionAssignmentService::class);
        $assign->method('create')->willReturnCallback(
            static fn (int $id) => $step('assign')($id)
        );

        $provision = $this->createStub(AccountProvisioningService::class);
        $provision->method('provision')->willReturnCallback(
            static function (int $id) use ($step) {
                $step('provision')($id);

                return 'peter.meier';
            }
        );

        $link = $this->createStub(MemberLinkService::class);
        $link->method('link')->willReturnCallback(
            static fn (int $id) => $step('link')($id)
        );

        $group = $this->createStub(GroupAssignmentService::class);
        $group->method('assign')->willReturnCallback(
            static function (int $id) use ($step) {
                $step('group')($id);

                return 'Gesangstalente';
            }
        );

        $invite = $this->createStub(InvitationService::class);
        $invite->method('send')->willReturnCallback(
            static function (int $id) use ($step) {
                $step('invite')($id);

                return 'invitation_sent';
            }
        );

        $complete = $this->createStub(AdmissionCompletionService::class);
        $complete->method('complete')->willReturnCallback(
            static function (int $id) use ($step) {
                $step('complete')($id);

                return 'completed';
            }
        );

        $failure = $this->createStub(AdmissionFailureService::class);
        $failure->method('record')->willReturnCallback(
            static function (int $id, \Throwable $e) use ($world) {
                $world->recorded[] = [$id, $e];

                return 'x';
            }
        );

        return [
            'service' => new AdmissionProcessor(
                $config,
                $mapper,
                $lock,
                $reserve,
                $create,
                $assign,
                $provision,
                $link,
                $group,
                $invite,
                $complete,
                $failure
            ),
            'world' => $world,
        ];
    }

    private function expectStop(array $f, ?string $message = null): \Throwable {
        try {
            $f['service']->process(7);
        } catch (\Throwable $e) {
            if ($message !== null) {
                self::assertStringContainsString($message, $e->getMessage());
            }

            return $e;
        }

        self::fail('Expected exception');
    }

    public function testFullRunFromApproval(): void {

        $f = $this->createFixture();

        self::assertSame('completed', $f['service']->process(7));

        self::assertSame(
            ['claim', 'reserve', 'createMember', 'assign', 'provision', 'link', 'group', 'invite', 'complete'],
            $f['world']->calls
        );
        self::assertSame([], $f['world']->recorded);
    }

    #[DataProvider('resumePoints')]
    public function testResumeFromCheckpoint(
        string $step,
        array $expectedCalls
    ): void {

        $f = $this->createFixture([
            'status' => Application::STATUS_PROCESSING,
            'step' => $step,
        ]);

        self::assertSame('completed', $f['service']->process(7));
        self::assertSame($expectedCalls, $f['world']->calls);
    }

    public static function resumePoints(): array {
        return [
            ['validated', ['reserve', 'createMember', 'assign', 'provision', 'link', 'group', 'invite', 'complete']],
            ['number_reserved', ['createMember', 'assign', 'provision', 'link', 'group', 'invite', 'complete']],
            ['member_created', ['assign', 'provision', 'link', 'group', 'invite', 'complete']],
            ['assignment_created', ['provision', 'link', 'group', 'invite', 'complete']],
            ['account_pending', ['provision', 'link', 'group', 'invite', 'complete']],
            ['account_ready', ['link', 'group', 'invite', 'complete']],
            ['member_linked', ['group', 'invite', 'complete']],
            ['group_assigned', ['invite', 'complete']],
            ['invitation_pending', ['invite', 'complete']],
            ['invitation_sent', ['complete']],
            ['completed', []],
        ];
    }

    public function testRepeatedProcessingIsIdempotent(): void {

        $f = $this->createFixture();

        $f['service']->process(7);
        self::assertSame('completed', $f['service']->process(7));

        self::assertCount(9, $f['world']->calls);
    }

    #[DataProvider('failingSteps')]
    public function testStopIsRecordedAndRethrown(
        string $failingStep,
        \Throwable $error
    ): void {

        $f = $this->createFixture(['fail' => [$failingStep => $error]]);

        $thrown = $this->expectStop($f);

        self::assertSame($error, $thrown);
        self::assertSame([[7, $error]], $f['world']->recorded);
        self::assertSame($failingStep, end($f['world']->calls));
    }

    public static function failingSteps(): array {
        return [
            ['claim', new DomainException('Beitragsbeginn vorbei.')],
            ['reserve', new RuntimeException('DB down')],
            ['createMember', new DomainException('Duplikat.')],
            ['assign', new \InvalidArgumentException('Vergangenheit')],
            ['provision', new DomainException('Name vergeben.')],
            ['link', new DomainException('Bereits verknüpft.')],
            ['group', new DomainException('Gruppe nicht mehr ausgewählt.')],
            ['invite', new DomainException('Versand unklar.')],
            ['complete', new RuntimeException('DB down')],
        ];
    }

    public function testNoProgressStops(): void {

        $f = $this->createFixture(['stuck' => ['assign']]);

        $this->expectStop($f, 'nicht voran');

        self::assertCount(1, $f['world']->recorded);
        self::assertSame('assign', end($f['world']->calls));
    }

    public function testUnknownStepStops(): void {

        $f = $this->createFixture([
            'status' => Application::STATUS_PROCESSING,
            'step' => 'something_else',
        ]);

        $this->expectStop($f, 'Unbekannter');

        self::assertSame([], $f['world']->calls);
        self::assertCount(1, $f['world']->recorded);
    }

    #[DataProvider('notApproved')]
    public function testUnapprovedApplicationIsNotClaimed(string $status): void {

        $f = $this->createFixture(['status' => $status]);

        $this->expectStop($f, 'nicht zur Aufnahme freigegeben');

        self::assertSame([], $f['world']->calls);
    }

    public static function notApproved(): array {
        return [
            [Application::STATUS_PENDING_VOTE],
            [Application::STATUS_REJECTED],
            [Application::STATUS_PROCESSING],
            [Application::STATUS_COMPLETED],
        ];
    }

    public function testStoppedApplicationIsNotProcessed(): void {

        $f = $this->createFixture([
            'status' => Application::STATUS_PROCESSING,
            'step' => 'member_created',
            'error' => 'Erster Grund.',
        ]);

        $this->expectStop($f, 'gestoppt');

        self::assertSame([], $f['world']->calls);
        self::assertSame([], $f['world']->recorded);
    }

    #[DataProvider('rejectedRequests')]
    public function testRejectedRequestIsNotRecorded(
        array $options,
        int $id
    ): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->process($id);
            self::fail('Expected exception');
        } catch (DomainException $e) {
        }

        self::assertSame([], $f['world']->calls);
        self::assertSame([], $f['world']->recorded);
        self::assertSame(0, $f['world']->finds);
    }

    public static function rejectedRequests(): array {
        return [
            'disabled' => [['enabled' => 'no'], 7],
            'invalid id' => [[], 0],
            'negative id' => [[], -1],
        ];
    }
}
