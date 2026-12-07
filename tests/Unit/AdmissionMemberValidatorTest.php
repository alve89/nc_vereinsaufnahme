<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\AdmissionMemberValidator;
use OCA\Vereinsbuchhaltung\Db\Member;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdmissionMemberValidatorTest extends TestCase {

    private function fixture(): array {

        $a = new Application();
        $a->setId(7);
        $a->setEmail('peter@example.org');
        $a->setMemberNumber('2026-0001');
        $a->setJoinedAt('2026-12-03');

        $m = new Member();
        $m->setId(42);
        $m->setMemberType('person');
        $m->setEmail('peter@example.org');
        $m->setMemberNumber('2026-0001');
        $m->setJoinedAt('2026-12-03');

        return [$a, $m];
    }

    public function testValidUnlinkedMember(): void {

        [$a, $m] = $this->fixture();

        (new AdmissionMemberValidator())->validate($m, $a, 42);

        $this->addToAssertionCount(1);
    }

    public function testValidLinkedMember(): void {

        [$a, $m] = $this->fixture();
        $m->setNcUserId('peter.meier');

        (new AdmissionMemberValidator())
            ->validate($m, $a, 42, 'peter.meier');

        $this->addToAssertionCount(1);
    }

    public function testEmailIsNormalized(): void {

        [$a, $m] = $this->fixture();
        $a->setEmail(' Peter@Example.ORG ');
        $m->setEmail('PETER@example.org');

        (new AdmissionMemberValidator())->validate($m, $a, 42);

        $this->addToAssertionCount(1);
    }

    #[DataProvider('invalidMembers')]
    public function testInvalidMember(
        string $field,
        mixed $value,
        ?string $expectedUid = null
    ): void {

        [$a, $m] = $this->fixture();
        $m->{'set' . $field}($value);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('manuelle Prüfung');

        (new AdmissionMemberValidator())
            ->validate($m, $a, 42, $expectedUid);
    }

    public static function invalidMembers(): array {
        return [
            'other id' => ['Id', 43],
            'organisation' => ['MemberType', 'organisation'],
            'no number' => ['MemberNumber', null],
            'other number' => ['MemberNumber', '2026-0002'],
            'no joined at' => ['JoinedAt', null],
            'other joined at' => ['JoinedAt', '2026-12-04'],
            'no email' => ['Email', null],
            'empty email' => ['Email', '  '],
            'other email' => ['Email', 'other@example.org'],
            'linked unexpectedly' => ['NcUserId', 'peter.meier'],
            'linked to other' => ['NcUserId', 'peter', 'peter.meier'],
            'not linked' => ['NcUserId', null, 'peter.meier'],
            'left' => ['LeftAt', '2026-12-31'],
            'redacted' => ['RedactedAt', '2026-12-31 12:00:00'],
        ];
    }

    #[DataProvider('invalidIds')]
    public function testInvalidMemberId(int $id): void {

        [$a, $m] = $this->fixture();
        $m->setId($id);

        $this->expectException(DomainException::class);

        (new AdmissionMemberValidator())->validate($m, $a, $id);
    }

    public static function invalidIds(): array {
        return [[0], [-1]];
    }

    public function testApplicationWithoutNumber(): void {

        [$a, $m] = $this->fixture();
        $a->setMemberNumber(null);
        $m->setMemberNumber(null);

        $this->expectException(DomainException::class);

        (new AdmissionMemberValidator())->validate($m, $a, 42);
    }

    public function testApplicationWithoutEmail(): void {

        [$a, $m] = $this->fixture();
        $a->setEmail('');
        $m->setEmail('');

        $this->expectException(DomainException::class);

        (new AdmissionMemberValidator())->validate($m, $a, 42);
    }
}
