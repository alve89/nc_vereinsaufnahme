<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use InvalidArgumentException;
use RuntimeException;
use OCA\Vereinsaufnahme\Service\MemberNumberService;
use OCA\Vereinsbuchhaltung\Db\Member;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\IDBConnection;
use OCP\DB\IResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MemberNumberServiceTest extends TestCase {

    private function createFixture(
        mixed $lastNumber = 0,
        array $memberNumbers = [],
        array $mocks = [],
        int $updateCount = 1,
        bool $inTransaction = false
    ): array {

        $db = in_array('db', $mocks, true)
            ? $this->createMock(IDBConnection::class)
            : $this->createStub(IDBConnection::class);

        $memberService = in_array('members', $mocks, true)
            ? $this->createMock(MemberService::class)
            : $this->createStub(MemberService::class);

        $result = in_array('result', $mocks, true)
            ? $this->createMock(IResult::class)
            : $this->createStub(IResult::class);

        $db->method('inTransaction')
            ->willReturn($inTransaction);

        $result->method('fetchOne')
            ->willReturn($lastNumber);

        $db->method('executeQuery')
            ->willReturn($result);

        $db->method('executeStatement')
            ->willReturnOnConsecutiveCalls(
                1,
                $updateCount
            );

        $members = [];

        foreach ($memberNumbers as $number) {
            $member = new Member();
            $member->setMemberNumber($number);
            $members[] = $member;
        }

        $memberService->method('findAll')
            ->willReturn($members);

        return [
            'service' => new MemberNumberService(
                $db,
                $memberService
            ),
            'db' => $db,
            'members' => $memberService,
            'result' => $result,
        ];
    }

    #[DataProvider('numberCases')]
    public function testMemberNumberGeneration(
        string $joinedAt,
        int $lastNumber,
        array $existingNumbers,
        string $expected
    ): void {

        $f = $this->createFixture(
            $lastNumber,
            $existingNumbers
        );

        self::assertSame(
            $expected,
            $f['service']->generate($joinedAt)
        );
    }

    public static function numberCases(): array {

        return [
            'First member' => [
                '2026-12-03', 0, [],
                '2026-0001',
            ],
            'Second member' => [
                '2026-12-03', 1, [],
                '2026-0002',
            ],
            'Existing sequence' => [
                '2026-12-03', 42, [],
                '2026-0043',
            ],
            'New year' => [
                '2027-01-01', 0,
                ['2026-0042'],
                '2027-0001',
            ],
            'Existing manual number' => [
                '2026-12-03', 0,
                ['2026-0015'],
                '2026-0016',
            ],
            'Database sequence higher' => [
                '2026-12-03', 20,
                ['2026-0015'],
                '2026-0021',
            ],
            'Manual number higher' => [
                '2026-12-03', 5,
                ['2026-0015'],
                '2026-0016',
            ],
            'Multiple existing numbers' => [
                '2026-12-03', 0,
                ['2026-0002', '2026-0042', '2026-0010'],
                '2026-0043',
            ],
            'Other years ignored' => [
                '2026-12-03', 0,
                ['2025-9999', '2027-9999'],
                '2026-0001',
            ],
            'Null numbers ignored' => [
                '2026-12-03', 0,
                [null, null],
                '2026-0001',
            ],
            'Legacy numbers ignored' => [
                '2026-12-03', 0,
                ['12345', 'ABC-123', 'M-2026-9999'],
                '2026-0001',
            ],
            'Malformed numbers ignored' => [
                '2026-12-03', 0,
                [
                    '2026-ABC',
                    '2026-123A',
                    '2026--123',
                    '2026-',
                    '2026-123 ',
                    ' 2026-123',
                ],
                '2026-0001',
            ],
            'Unpadded manual number' => [
                '2026-12-03', 0,
                ['2026-42'],
                '2026-0043',
            ],
            'Last four-digit number' => [
                '2026-12-03', 9998, [],
                '2026-9999',
            ],
            'Five-digit number' => [
                '2026-12-03', 9999, [],
                '2026-10000',
            ],
            'Existing five-digit number' => [
                '2026-12-03', 0,
                ['2026-12345'],
                '2026-12346',
            ],
            'Leap year' => [
                '2028-02-29', 0, [],
                '2028-0001',
            ],
            'Sequence gaps not reused' => [
                '2026-12-03', 10,
                ['2026-0001', '2026-0003'],
                '2026-0011',
            ],
        ];
    }

    #[DataProvider('invalidDates')]
    public function testInvalidAdmissionDate(
        string $date
    ): void {

        $f = $this->createFixture(
            mocks: ['db', 'members']
        );

        $f['db']->expects(self::never())
            ->method('beginTransaction');

        $f['members']->expects(self::never())
            ->method('findAll');

        $this->expectException(
            InvalidArgumentException::class
        );

        $this->expectExceptionMessage(
            'Ungültiges Eintrittsdatum.'
        );

        $f['service']->generate($date);
    }

    public static function invalidDates(): array {

        return [
            [''],
            ['invalid'],
            ['03.12.2026'],
            ['2026/12/03'],
            ['2026-2-3'],
            ['2026-02-29'],
            ['2026-02-30'],
            ['2026-04-31'],
            ['2026-13-01'],
            ['2026-00-01'],
            ['2026-12-00'],
            ['2026-12-32'],
            ['2026-12-03T12:00:00'],
            [' 2026-12-03'],
            ['2026-12-03 '],
        ];
    }

    public function testSuccessfulTransaction(): void {

        $f = $this->createFixture(
            lastNumber: 5,
            memberNumbers: ['2026-0010'],
            mocks: ['db', 'members', 'result']
        );

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::once())
            ->method('commit');

        $f['db']->expects(self::never())
            ->method('rollBack');

        $f['db']->expects(self::once())
            ->method('executeQuery')
            ->with(
                self::stringContains('FOR UPDATE'),
                [2026]
            );

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['members']->expects(self::once())
            ->method('findAll');

        $statements = [];

        $f['db']->expects(self::exactly(2))
            ->method('executeStatement')
            ->willReturnCallback(
                function (
                    string $sql,
                    array $params = []
                ) use (&$statements): int {

                    $statements[] = [$sql, $params];

                    return 1;
                }
            );

        self::assertSame(
            '2026-0011',
            $f['service']->generate('2026-12-03')
        );

        self::assertStringContainsString(
            'INSERT INTO *PREFIX*va_member_seq',
            $statements[0][0]
        );

        self::assertSame(
            [2026],
            $statements[0][1]
        );

        self::assertStringContainsString(
            'UPDATE *PREFIX*va_member_seq',
            $statements[1][0]
        );

        self::assertSame(
            [11, 2026],
            $statements[1][1]
        );
    }

    private function expectRollback(array $f): void {

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('commit');

        $f['db']->expects(self::once())
            ->method('rollBack');
    }

    public function testRollbackOnInsertFailure(): void {

        $f = $this->createFixture(
            mocks: ['db', 'members']
        );

        $this->expectRollback($f);

        $f['db']->expects(self::once())
            ->method('executeStatement')
            ->willThrowException(
                new RuntimeException('Insert failed')
            );

        $f['db']->expects(self::never())
            ->method('executeQuery');

        $f['members']->expects(self::never())
            ->method('findAll');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Insert failed');

        $f['service']->generate('2026-12-03');
    }

    public function testRollbackOnSelectFailure(): void {

        $f = $this->createFixture(
            mocks: ['db', 'members']
        );

        $this->expectRollback($f);

        $f['db']->expects(self::once())
            ->method('executeQuery')
            ->willThrowException(
                new RuntimeException('Select failed')
            );

        $f['members']->expects(self::never())
            ->method('findAll');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Select failed');

        $f['service']->generate('2026-12-03');
    }

    public function testRollbackOnFetchFailure(): void {

        $f = $this->createFixture(
            mocks: ['db', 'result', 'members']
        );

        $this->expectRollback($f);

        $f['result']->expects(self::once())
            ->method('fetchOne')
            ->willThrowException(
                new RuntimeException('Fetch failed')
            );

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['members']->expects(self::never())
            ->method('findAll');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Fetch failed');

        $f['service']->generate('2026-12-03');
    }

    public function testRollbackOnMemberLookupFailure(): void {

        $f = $this->createFixture(
            mocks: ['db', 'members', 'result']
        );

        $this->expectRollback($f);

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['members']->expects(self::once())
            ->method('findAll')
            ->willThrowException(
                new RuntimeException('Member lookup failed')
            );

        $f['db']->expects(self::once())
            ->method('executeStatement');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Member lookup failed');

        $f['service']->generate('2026-12-03');
    }

    public function testRollbackOnUpdateFailure(): void {

        $f = $this->createFixture(
            mocks: ['db']
        );

        $this->expectRollback($f);

        $f['db']->expects(self::exactly(2))
            ->method('executeStatement')
            ->willReturnCallback(
                static function (string $sql): int {

                    if (str_starts_with(
                        trim($sql),
                        'UPDATE'
                    )) {
                        throw new RuntimeException(
                            'Update failed'
                        );
                    }

                    return 1;
                }
            );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Update failed');

        $f['service']->generate('2026-12-03');
    }

    #[DataProvider('invalidCounterValues')]
    public function testInvalidCounterValue(
        mixed $value
    ): void {

        $f = $this->createFixture(
            lastNumber: $value,
            mocks: ['db', 'result', 'members']
        );

        $this->expectRollback($f);

        $f['result']->expects(self::once())
            ->method('fetchOne');

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['members']->expects(self::never())
            ->method('findAll');

        $f['db']->expects(self::once())
            ->method('executeStatement');

        $this->expectException(RuntimeException::class);

        $f['service']->generate('2026-12-03');
    }

    public static function invalidCounterValues(): array {

        return [
            'Missing row' => [false],
            'Null' => [null],
            'Negative integer' => [-1],
            'Negative string' => ['-1'],
            'Non-numeric' => ['invalid'],
            'Decimal' => ['1.5'],
            'Empty string' => [''],
            'Boolean' => [true],
            'Integer overflow' => [
                (string) PHP_INT_MAX . '0'
            ],
        ];
    }

    public function testNumericStringCounter(): void {

        $f = $this->createFixture(
            lastNumber: '42',
            mocks: ['result']
        );

        $f['result']->expects(self::once())
            ->method('fetchOne');

        self::assertSame(
            '2026-0043',
            $f['service']->generate('2026-12-03')
        );
    }

    #[DataProvider('invalidUpdateCounts')]
    public function testUnexpectedUpdateCount(
        int $affectedRows
    ): void {

        $f = $this->createFixture(
            mocks: ['db'],
            updateCount: $affectedRows
        );

        $this->expectRollback($f);

        $f['db']->expects(self::exactly(2))
            ->method('executeStatement');

        $this->expectException(RuntimeException::class);

        $f['service']->generate('2026-12-03');
    }

    public static function invalidUpdateCounts(): array {
        return [
            [0],
            [2],
        ];
    }

    public function testCounterOverflow(): void {

        $f = $this->createFixture(
            lastNumber: PHP_INT_MAX,
            mocks: ['db']
        );

        $this->expectRollback($f);

        $f['db']->expects(self::once())
            ->method('executeStatement');

        $this->expectException(RuntimeException::class);

        $f['service']->generate('2026-12-03');
    }

    public function testExistingMemberNumberOverflow(): void {

        $f = $this->createFixture(
            memberNumbers: [
                '2026-' . PHP_INT_MAX . '0'
            ],
            mocks: ['db']
        );

        $this->expectRollback($f);

        $f['db']->expects(self::once())
            ->method('executeStatement');

        $this->expectException(RuntimeException::class);

        $f['service']->generate('2026-12-03');
    }

    private function expectNoTransactionControl(array $f): void {

        $f['db']->expects(self::never())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('commit');

        $f['db']->expects(self::never())
            ->method('rollBack');
    }

    private function expectNoDatabaseWrites(array $f): void {

        $f['db']->expects(self::never())
            ->method('executeStatement');

        $f['db']->expects(self::never())
            ->method('executeQuery');

        $f['members']->expects(self::never())
            ->method('findAll');
    }

    #[DataProvider('numberCases')]
    public function testGenerationWithinTransaction(
        string $joinedAt,
        int $lastNumber,
        array $existingNumbers,
        string $expected
    ): void {

        $f = $this->createFixture(
            lastNumber: $lastNumber,
            memberNumbers: $existingNumbers,
            mocks: ['db', 'result', 'members'],
            inTransaction: true
        );

        $this->expectNoTransactionControl($f);

        $f['db']->expects(self::exactly(2))
            ->method('executeStatement');

        $f['db']->expects(self::once())
            ->method('executeQuery')
            ->with(
                self::stringContains('FOR UPDATE'),
                [(int)substr($joinedAt, 0, 4)]
            );

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['members']->expects(self::once())
            ->method('findAll');

        self::assertSame(
            $expected,
            $f['service']->generateWithinTransaction($joinedAt)
        );
    }

    public function testMissingTransactionRejected(): void {

        $f = $this->createFixture(
            mocks: ['db', 'members'],
            inTransaction: false
        );

        $this->expectNoTransactionControl($f);
        $this->expectNoDatabaseWrites($f);

        $this->expectException(\LogicException::class);

        $f['service']->generateWithinTransaction('2026-12-03');
    }

    public function testNestedTransactionRejected(): void {

        $f = $this->createFixture(
            mocks: ['db', 'members'],
            inTransaction: true
        );

        $this->expectNoTransactionControl($f);
        $this->expectNoDatabaseWrites($f);

        $this->expectException(\LogicException::class);

        $f['service']->generate('2026-12-03');
    }

    #[DataProvider('invalidDates')]
    public function testInvalidDateWithinTransaction(
        string $date
    ): void {

        $f = $this->createFixture(
            mocks: ['db', 'members'],
            inTransaction: true
        );

        $this->expectNoTransactionControl($f);
        $this->expectNoDatabaseWrites($f);

        $this->expectException(
            InvalidArgumentException::class
        );

        $f['service']->generateWithinTransaction($date);
    }

    #[DataProvider('invalidCounterValues')]
    public function testInvalidCounterWithinTransaction(
        mixed $value
    ): void {

        $f = $this->createFixture(
            lastNumber: $value,
            mocks: ['db', 'result', 'members'],
            inTransaction: true
        );

        $this->expectNoTransactionControl($f);

        $f['db']->expects(self::once())
            ->method('executeStatement');

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['members']->expects(self::never())
            ->method('findAll');

        $this->expectException(RuntimeException::class);

        $f['service']->generateWithinTransaction('2026-12-03');
    }

    #[DataProvider('invalidUpdateCounts')]
    public function testUnexpectedUpdateWithinTransaction(
        int $affectedRows
    ): void {

        $f = $this->createFixture(
            mocks: ['db'],
            updateCount: $affectedRows,
            inTransaction: true
        );

        $this->expectNoTransactionControl($f);

        $f['db']->expects(self::exactly(2))
            ->method('executeStatement');

        $this->expectException(RuntimeException::class);

        $f['service']->generateWithinTransaction('2026-12-03');
    }

    public function testCounterOverflowWithinTransaction(): void {

        $f = $this->createFixture(
            lastNumber: PHP_INT_MAX,
            mocks: ['db'],
            inTransaction: true
        );

        $this->expectNoTransactionControl($f);

        $f['db']->expects(self::once())
            ->method('executeStatement');

        $this->expectException(RuntimeException::class);

        $f['service']->generateWithinTransaction('2026-12-03');
    }

    public function testMemberLookupFailureWithinTransaction(): void {

        $f = $this->createFixture(
            mocks: ['db', 'members', 'result'],
            inTransaction: true
        );

        $this->expectNoTransactionControl($f);

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['db']->expects(self::once())
            ->method('executeStatement');

        $f['members']->expects(self::once())
            ->method('findAll')
            ->willThrowException(
                new RuntimeException('Member lookup failed')
            );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Member lookup failed');

        $f['service']->generateWithinTransaction('2026-12-03');
    }
}
