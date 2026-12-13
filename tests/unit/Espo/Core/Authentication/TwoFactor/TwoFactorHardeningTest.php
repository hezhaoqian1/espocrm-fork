<?php
/************************************************************************
 * This file is part of EspoCRM.
 *
 * EspoCRM – Open Source CRM application.
 * Copyright (C) 2014-2026 EspoCRM, Inc.
 * Website: https://www.espocrm.com
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * The interactive user interfaces in modified source and object code versions
 * of this program must display Appropriate Legal Notices, as required under
 * Section 5 of the GNU Affero General Public License version 3.
 *
 * In accordance with Section 7(b) of the GNU Affero General Public License version 3,
 * these Appropriate Legal Notices must retain the display of the "EspoCRM" word.
 ************************************************************************/

namespace tests\unit\Espo\Core\Authentication\TwoFactor;

use Espo\Core\Api\Request;
use Espo\Core\Authentication\HeaderKey;
use Espo\Core\Authentication\Result;
use Espo\Core\Authentication\Result\FailReason;
use Espo\Core\Authentication\TwoFactor\Email\EmailLogin;
use Espo\Core\Authentication\TwoFactor\Email\Util as EmailUtil;
use Espo\Core\Authentication\TwoFactor\Sms\SmsLogin;
use Espo\Core\Authentication\TwoFactor\Sms\Util as SmsUtil;
use Espo\Core\Authentication\TwoFactor\Totp\TotpLogin;
use Espo\Core\Authentication\TwoFactor\Totp\TotpUserSetup;
use Espo\Core\Authentication\TwoFactor\Totp\Util as TotpUtil;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTime;
use Espo\Core\Field\EmailAddress;
use Espo\Core\Field\EmailAddressGroup;
use Espo\Core\Field\PhoneNumber;
use Espo\Core\Field\PhoneNumberGroup;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Mail\EmailFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Name\Field;
use Espo\Core\Sms\SmsFactory;
use Espo\Core\Sms\SmsSender;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\Sms;
use Espo\Entities\TwoFactorCode;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Where\AndGroup;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Repositories\UserData as UserDataRepository;
use PDOStatement;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use RobThree\Auth\TwoFactorAuth;
use RuntimeException;

class TwoFactorHardeningTest extends TestCase
{
    public function testEmailSendCodeLocksUserChecksAllCodesWithoutAttemptsLeftFilterAndSendsAfterCommit(): void
    {
        $events = [];
        $capturedLimitCondition = null;
        $executedUpdates = [];
        $createdData = null;

        $user = $this->createUserWithEmail('u-1', 'alice@example.com');

        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-1'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use (&$events, $userLockSelect): RDBSelectBuilder {
                $events[] = 'lock_user';

                return $userLockSelect;
            }
        );
        $userLockSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID])
            ->willReturn($userLockSelect);

        $limitSelect = $this->createMock(RDBSelectBuilder::class);
        $limitSelect->expects($this->once())->method('count')->willReturnCallback(
            function () use (&$events): int {
                $events[] = 'check_limit';

                return 4;
            }
        );

        $codeRepo = $this->createMock(RDBRepository::class);
        $codeRepo->expects($this->once())
            ->method('where')
            ->willReturnCallback(function (mixed $clause) use (&$capturedLimitCondition, $limitSelect): RDBSelectBuilder {
                $capturedLimitCondition = $clause;

                return $limitSelect;
            });

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('rowCount')->willReturn(1);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$events, &$executedUpdates, $sth): PDOStatement {
                $events[] = 'inactivate_existing';
                $executedUpdates[] = $query;

                return $sth;
            });

        $createdCode = $this->createMock(TwoFactorCode::class);
        $createdCode->method('getId')->willReturn('code-1');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            function (callable $fn) use (&$events): mixed {
                $events[] = 'tx_start';
                $result = $fn();
                $events[] = 'tx_end';

                return $result;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [TwoFactorCode::class, $codeRepo],
        ]);
        $em->expects($this->once())
            ->method('createEntity')
            ->with(TwoFactorCode::ENTITY_TYPE, $this->anything())
            ->willReturnCallback(function (string $entityType, array $data) use (&$events, &$createdData, $createdCode): TwoFactorCode {
                $events[] = 'create_code';
                $createdData = $data;

                return $createdCode;
            });

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->expects($this->once())
            ->method('send')
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'send_email';
            });

        $util = $this->createEmailUtil($em, $emailSender);
        $util->sendCode($user, 'alice@example.com');

        $this->assertSame(
            ['tx_start', 'lock_user', 'check_limit', 'inactivate_existing', 'create_code', 'tx_end', 'send_email'],
            $events,
            'sendCode() must lock User, enforce CODE_LIMIT, inactivate old codes, persist new code inside TX, and send email only after commit.'
        );

        $this->assertInstanceOf(AndGroup::class, $capturedLimitCondition);
        $this->assertSame(3, $capturedLimitCondition->getItemCount());
        $rawConditionJson = (string) json_encode($capturedLimitCondition->getRaw());
        $this->assertStringContainsString(EmailLogin::NAME, $rawConditionJson);
        $this->assertStringContainsString('userId', $rawConditionJson);
        $this->assertStringContainsString('createdAt', $rawConditionJson);
        $this->assertStringNotContainsString(
            'attemptsLeft',
            $rawConditionJson,
            'checkCodeLimit() must count all created codes, not only those with attemptsLeft <= 0.'
        );

        $this->assertCount(1, $executedUpdates);
        $this->assertInstanceOf(Update::class, $executedUpdates[0]);
        $this->assertSame(TwoFactorCode::ENTITY_TYPE, $executedUpdates[0]->getIn());
        $this->assertSame(['isActive' => false], $executedUpdates[0]->getSet());
        $this->assertSame(
            ['userId' => 'u-1', 'method' => EmailLogin::NAME, 'isActive' => true],
            $executedUpdates[0]->getWhere()?->getRawValue()
        );

        $this->assertIsArray($createdData);
        $this->assertSame('u-1', $createdData['userId']);
        $this->assertSame(EmailLogin::NAME, $createdData['method']);
        $this->assertSame(5, $createdData['attemptsLeft']);
        $this->assertTrue($createdData['isActive']);
        $this->assertMatchesRegularExpression('/^\d{7}$/', (string) $createdData['code']);
    }

    public function testEmailSendCodeRejectsUnownedEmailBeforeStartingTransaction(): void
    {
        $user = $this->createUserWithEmail('u-1', 'alice@example.com');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->never())->method('run');

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->expects($this->never())->method('send');

        $util = $this->createEmailUtil($em, $emailSender);

        $this->expectException(Forbidden::class);
        $util->sendCode($user, 'attacker@evil.example');
    }

    public function testEmailSendCodeThrowsForbiddenWhenRateLimitReachedWithoutInactivatingOrSending(): void
    {
        $user = $this->createUserWithEmail('u-1', 'alice@example.com');

        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-1'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $userLockSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->with([Attribute::ID])->willReturn($userLockSelect);

        $limitSelect = $this->createMock(RDBSelectBuilder::class);
        $limitSelect->expects($this->once())->method('count')->willReturn(5);

        $codeRepo = $this->createMock(RDBRepository::class);
        $codeRepo->method('where')->willReturn($limitSelect);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->never())->method('execute');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [TwoFactorCode::class, $codeRepo],
        ]);
        $em->expects($this->never())->method('createEntity');

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->expects($this->never())->method('send');

        $util = $this->createEmailUtil($em, $emailSender);

        $this->expectException(Forbidden::class);
        $util->sendCode($user, 'alice@example.com');
    }

    public function testEmailSendCodeInactivatesCreatedCodeOnSendErrorWithoutDeletingRow(): void
    {
        $events = [];
        $executedUpdates = [];

        $user = $this->createUserWithEmail('u-1', 'alice@example.com');

        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-1'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $userLockSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->with([Attribute::ID])->willReturn($userLockSelect);

        $limitSelect = $this->createMock(RDBSelectBuilder::class);
        $limitSelect->method('count')->willReturn(0);

        $codeRepo = $this->createMock(RDBRepository::class);
        $codeRepo->method('where')->willReturn($limitSelect);

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('rowCount')->willReturn(1);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$events, &$executedUpdates, $sth): PDOStatement {
                $executedUpdates[] = $query;
                $events[] = count($executedUpdates) === 1 ? 'inactivate_existing' : 'inactivate_created_on_error';

                return $sth;
            });

        $createdCode = $this->createMock(TwoFactorCode::class);
        $createdCode->method('getId')->willReturn('code-created');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            function (callable $fn) use (&$events): mixed {
                $events[] = 'tx_start';
                $res = $fn();
                $events[] = 'tx_end';

                return $res;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [TwoFactorCode::class, $codeRepo],
        ]);
        $em->method('createEntity')->willReturnCallback(function () use (&$events, $createdCode): TwoFactorCode {
            $events[] = 'create_code';

            return $createdCode;
        });
        $em->expects($this->never())->method('removeEntity');

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->expects($this->once())
            ->method('send')
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'send_email';

                throw new SendingError('SMTP unavailable');
            });

        $util = $this->createEmailUtil($em, $emailSender);

        try {
            $util->sendCode($user, 'alice@example.com');
            $this->fail('Expected SendingError to be rethrown.');
        } catch (SendingError $e) {
            $this->assertSame('SMTP unavailable', $e->getMessage());
        }

        $this->assertSame(
            ['tx_start', 'inactivate_existing', 'create_code', 'tx_end', 'send_email', 'inactivate_created_on_error'],
            $events
        );

        $this->assertCount(2, $executedUpdates);
        $this->assertInstanceOf(Update::class, $executedUpdates[1]);
        $this->assertSame(
            [Attribute::ID => 'code-created', 'isActive' => true],
            $executedUpdates[1]->getWhere()?->getRawValue()
        );
        $this->assertSame(['isActive' => false], $executedUpdates[1]->getSet());
    }

    public function testEmailVerifyCodeSucceedsOnFinalFifthAttemptWithCanonicalLockAndAtomicConsume(): void
    {
        $events = [];
        $executedUpdates = [];

        $user = $this->createUserWithEmail('u-1', 'alice@example.com');

        $codeEntity = $this->createMock(TwoFactorCode::class);
        $codeEntity->method('getId')->willReturn('code-1');
        $codeEntity->method('getCode')->willReturn('1234567');
        $codeEntity->method('getAttemptsLeft')->willReturn(1);
        $codeEntity->method('getCreatedAt')->willReturn(DateTime::createNow()->modify('-1 minute'));

        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-1'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use (&$events, $userLockSelect): RDBSelectBuilder {
                $events[] = 'lock_user';

                return $userLockSelect;
            }
        );
        $userLockSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($userLockSelect);

        $codeLockSelect = $this->createMock(RDBSelectBuilder::class);
        $codeLockSelect->expects($this->once())
            ->method('order')
            ->with([
                [Field::CREATED_AT, Order::DESC],
                [Attribute::ID, Order::DESC],
            ])
            ->willReturnSelf();
        $codeLockSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use (&$events, $codeLockSelect): RDBSelectBuilder {
                $events[] = 'lock_code';

                return $codeLockSelect;
            }
        );
        $codeLockSelect->method('findOne')->willReturn($codeEntity);

        $codeRepo = $this->createMock(RDBRepository::class);
        $codeRepo->expects($this->once())
            ->method('where')
            ->with([
                'method' => EmailLogin::NAME,
                'userId' => 'u-1',
                'isActive' => true,
            ])
            ->willReturn($codeLockSelect);

        $consumeSth = $this->createMock(PDOStatement::class);
        $consumeSth->expects($this->once())->method('rowCount')->willReturn(1);

        $inactivateSth = $this->createMock(PDOStatement::class);
        $inactivateSth->method('rowCount')->willReturn(0);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$events, &$executedUpdates, $consumeSth, $inactivateSth): PDOStatement {
                $executedUpdates[] = $query;

                if (count($executedUpdates) === 1) {
                    $events[] = 'consume_code';

                    return $consumeSth;
                }

                $events[] = 'inactivate_existing';

                return $inactivateSth;
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            function (callable $fn) use (&$events): mixed {
                $events[] = 'tx_start';
                $res = $fn();
                $events[] = 'tx_end';

                return $res;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [TwoFactorCode::class, $codeRepo],
        ]);
        $em->expects($this->never())->method('saveEntity');

        $util = $this->createEmailUtil($em, $this->createMock(EmailSender::class));

        $this->assertTrue(
            $util->verifyCode($user, '1234567'),
            'Valid code on the final (5th) attempt with attemptsLeft === 1 must succeed.'
        );

        $this->assertSame(
            ['tx_start', 'lock_user', 'lock_code', 'consume_code', 'inactivate_existing', 'tx_end'],
            $events
        );

        $this->assertInstanceOf(Update::class, $executedUpdates[0]);
        $this->assertSame(
            [Attribute::ID => 'code-1', 'isActive' => true],
            $executedUpdates[0]->getWhere()?->getRawValue()
        );
        $this->assertSame(['isActive' => false], $executedUpdates[0]->getSet());

        $this->assertInstanceOf(Update::class, $executedUpdates[1]);
        $this->assertSame(
            ['userId' => 'u-1', 'method' => EmailLogin::NAME, 'isActive' => true],
            $executedUpdates[1]->getWhere()?->getRawValue()
        );
    }

    public function testEmailVerifyCodeReturnsFalseWhenAtomicConsumeRowCountIsZero(): void
    {
        $user = $this->createUserWithEmail('u-1', 'alice@example.com');

        $codeEntity = $this->createMock(TwoFactorCode::class);
        $codeEntity->method('getId')->willReturn('code-1');
        $codeEntity->method('getCode')->willReturn('1234567');
        $codeEntity->method('getAttemptsLeft')->willReturn(5);
        $codeEntity->method('getCreatedAt')->willReturn(DateTime::createNow()->modify('-1 minute'));

        $consumeSth = $this->createMock(PDOStatement::class);
        $consumeSth->expects($this->once())->method('rowCount')->willReturn(0);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->willReturn($consumeSth);

        $em = $this->createVerifyEntityManager($user, EmailLogin::NAME, $codeEntity, $queryExecutor);

        $util = $this->createEmailUtil($em, $this->createMock(EmailSender::class));

        $this->assertFalse(
            $util->verifyCode($user, '1234567'),
            'verifyCode() must return false if conditional UPDATE affects 0 rows (already consumed).'
        );
    }

    public function testEmailVerifyCodeWrongCodeOnFinalAttemptClampsToZeroAndInactivates(): void
    {
        $user = $this->createUserWithEmail('u-1', 'alice@example.com');

        $codeEntity = $this->createMock(TwoFactorCode::class);
        $codeEntity->method('getId')->willReturn('code-1');
        $codeEntity->method('getCode')->willReturn('1234567');
        $codeEntity->method('getAttemptsLeft')->willReturn(1);
        $codeEntity->method('getCreatedAt')->willReturn(DateTime::createNow()->modify('-1 minute'));
        $codeEntity->expects($this->once())->method('set')->with('attemptsLeft', 0)->willReturnSelf();
        $codeEntity->expects($this->once())->method('setInactive');

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->never())->method('execute');

        $em = $this->createVerifyEntityManager($user, EmailLogin::NAME, $codeEntity, $queryExecutor);
        $em->expects($this->once())->method('saveEntity')->with($codeEntity);

        $util = $this->createEmailUtil($em, $this->createMock(EmailSender::class));

        $this->assertFalse($util->verifyCode($user, '0000000'));
    }

    public function testEmailVerifyCodeWrongCodeWithRemainingAttemptsDecrementsWithoutInactivating(): void
    {
        $user = $this->createUserWithEmail('u-1', 'alice@example.com');

        $codeEntity = $this->createMock(TwoFactorCode::class);
        $codeEntity->method('getId')->willReturn('code-1');
        $codeEntity->method('getCode')->willReturn('1234567');
        $codeEntity->method('getAttemptsLeft')->willReturn(3);
        $codeEntity->method('getCreatedAt')->willReturn(DateTime::createNow()->modify('-1 minute'));
        $codeEntity->expects($this->once())->method('set')->with('attemptsLeft', 2)->willReturnSelf();
        $codeEntity->expects($this->never())->method('setInactive');

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->never())->method('execute');

        $em = $this->createVerifyEntityManager($user, EmailLogin::NAME, $codeEntity, $queryExecutor);
        $em->expects($this->once())->method('saveEntity')->with($codeEntity);

        $util = $this->createEmailUtil($em, $this->createMock(EmailSender::class));

        $this->assertFalse($util->verifyCode($user, '9999999'));
    }

    public function testEmailVerifyCodeExpiredOrZeroAttemptsInactivatesAndReturnsFalse(): void
    {
        $user = $this->createUserWithEmail('u-1', 'alice@example.com');

        // Subcase 1: attemptsLeft === 0 even with matching code.
        $zeroAttemptsCode = $this->createMock(TwoFactorCode::class);
        $zeroAttemptsCode->method('getId')->willReturn('code-zero');
        $zeroAttemptsCode->method('getCode')->willReturn('1234567');
        $zeroAttemptsCode->method('getAttemptsLeft')->willReturn(0);
        $zeroAttemptsCode->method('getCreatedAt')->willReturn(DateTime::createNow()->modify('-1 minute'));

        $sth1 = $this->createMock(PDOStatement::class);
        $queryExecutor1 = $this->createMock(QueryExecutor::class);
        $queryExecutor1->expects($this->once())->method('execute')->willReturn($sth1);

        $em1 = $this->createVerifyEntityManager($user, EmailLogin::NAME, $zeroAttemptsCode, $queryExecutor1);
        $em1->expects($this->never())->method('saveEntity');

        $util1 = $this->createEmailUtil($em1, $this->createMock(EmailSender::class));
        $this->assertFalse($util1->verifyCode($user, '1234567'));

        // Subcase 2: expired code even with attemptsLeft === 5 and matching code.
        $expiredCode = $this->createMock(TwoFactorCode::class);
        $expiredCode->method('getId')->willReturn('code-expired');
        $expiredCode->method('getCode')->willReturn('1234567');
        $expiredCode->method('getAttemptsLeft')->willReturn(5);
        $expiredCode->method('getCreatedAt')->willReturn(DateTime::createNow()->modify('-20 minutes'));

        $sth2 = $this->createMock(PDOStatement::class);
        $queryExecutor2 = $this->createMock(QueryExecutor::class);
        $queryExecutor2->expects($this->once())->method('execute')->willReturn($sth2);

        $em2 = $this->createVerifyEntityManager($user, EmailLogin::NAME, $expiredCode, $queryExecutor2);
        $em2->expects($this->never())->method('saveEntity');

        $util2 = $this->createEmailUtil($em2, $this->createMock(EmailSender::class));
        $this->assertFalse($util2->verifyCode($user, '1234567'));
    }

    public function testSmsSendCodeChecksOwnershipLocksUserEnforcesLimitSendsAfterCommitAndInactivatesOnError(): void
    {
        // Case 1: Unowned phone rejected before starting transaction.
        $user = $this->createUserWithPhone('u-2', '+15550001111');

        $txNever = $this->createMock(TransactionManager::class);
        $txNever->expects($this->never())->method('run');

        $emNever = $this->createMock(EntityManager::class);
        $emNever->method('getTransactionManager')->willReturn($txNever);

        $smsSenderNever = $this->createMock(SmsSender::class);
        $smsSenderNever->expects($this->never())->method('send');

        $smsUtilUnowned = $this->createSmsUtil($emNever, $smsSenderNever);

        try {
            $smsUtilUnowned->sendCode($user, '+15559999999');
            $this->fail('Expected Forbidden for unowned phone number.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Case 2: Happy path + checkCodeLimit has NO attemptsLeft filter + sends after commit + inactivates on error.
        $events = [];
        $capturedLimitCondition = null;
        $executedUpdates = [];

        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-2'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use (&$events, $userLockSelect): RDBSelectBuilder {
                $events[] = 'lock_user';

                return $userLockSelect;
            }
        );
        $userLockSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($userLockSelect);

        $limitSelect = $this->createMock(RDBSelectBuilder::class);
        $limitSelect->expects($this->once())->method('count')->willReturnCallback(
            function () use (&$events): int {
                $events[] = 'check_limit';

                return 2;
            }
        );

        $codeRepo = $this->createMock(RDBRepository::class);
        $codeRepo->expects($this->once())
            ->method('where')
            ->willReturnCallback(function (mixed $clause) use (&$capturedLimitCondition, $limitSelect): RDBSelectBuilder {
                $capturedLimitCondition = $clause;

                return $limitSelect;
            });

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('rowCount')->willReturn(1);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$events, &$executedUpdates, $sth): PDOStatement {
                $executedUpdates[] = $query;
                $events[] = count($executedUpdates) === 1 ? 'inactivate_existing' : 'inactivate_created_on_error';

                return $sth;
            });

        $createdCode = $this->createMock(TwoFactorCode::class);
        $createdCode->method('getId')->willReturn('sms-code-1');

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            function (callable $fn) use (&$events): mixed {
                $events[] = 'tx_start';
                $res = $fn();
                $events[] = 'tx_end';

                return $res;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [TwoFactorCode::class, $codeRepo],
        ]);
        $em->expects($this->once())
            ->method('createEntity')
            ->with(TwoFactorCode::ENTITY_TYPE, $this->callback(
                fn (array $data): bool =>
                    $data['userId'] === 'u-2' &&
                    $data['method'] === SmsLogin::NAME &&
                    $data['attemptsLeft'] === 5 &&
                    $data['isActive'] === true
            ))
            ->willReturnCallback(function () use (&$events, $createdCode): TwoFactorCode {
                $events[] = 'create_code';

                return $createdCode;
            });
        $em->expects($this->never())->method('removeEntity');

        $smsSender = $this->createMock(SmsSender::class);
        $smsSender->expects($this->once())
            ->method('send')
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'send_sms';

                throw new RuntimeException('SMS gateway down');
            });

        $smsUtil = $this->createSmsUtil($em, $smsSender);

        try {
            $smsUtil->sendCode($user, '+15550001111');
            $this->fail('Expected RuntimeException from SMS gateway.');
        } catch (RuntimeException $e) {
            $this->assertSame('SMS gateway down', $e->getMessage());
        }

        $this->assertSame(
            ['tx_start', 'lock_user', 'check_limit', 'inactivate_existing', 'create_code', 'tx_end', 'send_sms', 'inactivate_created_on_error'],
            $events
        );

        $this->assertInstanceOf(AndGroup::class, $capturedLimitCondition);
        $this->assertSame(3, $capturedLimitCondition->getItemCount());
        $rawConditionJson = (string) json_encode($capturedLimitCondition->getRaw());
        $this->assertStringContainsString(SmsLogin::NAME, $rawConditionJson);
        $this->assertStringNotContainsString('attemptsLeft', $rawConditionJson);

        $this->assertInstanceOf(Update::class, $executedUpdates[1]);
        $this->assertSame(
            [Attribute::ID => 'sms-code-1', 'isActive' => true],
            $executedUpdates[1]->getWhere()?->getRawValue()
        );
    }

    public function testSmsVerifyCodeSucceedsOnFinalAttemptEnforcesAtomicConsumeAndInactivatesOnFinalMismatch(): void
    {
        $user = $this->createUserWithPhone('u-2', '+15550001111');

        // Case 1: 5th attempt (attemptsLeft = 1) with valid code succeeds atomically.
        $validFinalCode = $this->createMock(TwoFactorCode::class);
        $validFinalCode->method('getId')->willReturn('sms-code-1');
        $validFinalCode->method('getCode')->willReturn('654321');
        $validFinalCode->method('getAttemptsLeft')->willReturn(1);
        $validFinalCode->method('getCreatedAt')->willReturn(DateTime::createNow()->modify('-1 minute'));

        $consumeSth = $this->createMock(PDOStatement::class);
        $consumeSth->expects($this->once())->method('rowCount')->willReturn(1);
        $inactivateSth = $this->createMock(PDOStatement::class);

        $executed = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executed, $consumeSth, $inactivateSth): PDOStatement {
                $executed[] = $query;

                return count($executed) === 1 ? $consumeSth : $inactivateSth;
            });

        $em = $this->createVerifyEntityManager($user, SmsLogin::NAME, $validFinalCode, $queryExecutor);
        $smsUtil = $this->createSmsUtil($em, $this->createMock(SmsSender::class));

        $this->assertTrue($smsUtil->verifyCode($user, '654321'));

        // Case 2: rowCount === 0 fails verification (concurrent replay blocked).
        $raceSth = $this->createMock(PDOStatement::class);
        $raceSth->expects($this->once())->method('rowCount')->willReturn(0);
        $raceExecutor = $this->createMock(QueryExecutor::class);
        $raceExecutor->expects($this->once())->method('execute')->willReturn($raceSth);

        $emRace = $this->createVerifyEntityManager($user, SmsLogin::NAME, $validFinalCode, $raceExecutor);
        $smsUtilRace = $this->createSmsUtil($emRace, $this->createMock(SmsSender::class));

        $this->assertFalse($smsUtilRace->verifyCode($user, '654321'));

        // Case 3: Wrong code on final attempt sets attemptsLeft = 0, marks inactive, and saves.
        $mismatchCode = $this->createMock(TwoFactorCode::class);
        $mismatchCode->method('getId')->willReturn('sms-code-2');
        $mismatchCode->method('getCode')->willReturn('654321');
        $mismatchCode->method('getAttemptsLeft')->willReturn(1);
        $mismatchCode->method('getCreatedAt')->willReturn(DateTime::createNow()->modify('-1 minute'));
        $mismatchCode->expects($this->once())->method('set')->with('attemptsLeft', 0)->willReturnSelf();
        $mismatchCode->expects($this->once())->method('setInactive');

        $mismatchExecutor = $this->createMock(QueryExecutor::class);
        $mismatchExecutor->expects($this->never())->method('execute');

        $emMismatch = $this->createVerifyEntityManager($user, SmsLogin::NAME, $mismatchCode, $mismatchExecutor);
        $emMismatch->expects($this->once())->method('saveEntity')->with($mismatchCode);

        $smsUtilMismatch = $this->createSmsUtil($emMismatch, $this->createMock(SmsSender::class));

        $this->assertFalse($smsUtilMismatch->verifyCode($user, '111111'));
    }

    // Suppresses PHP 8.4 compile-time implicitly nullable deprecations inside upstream vendor/robthree/twofactorauth.
    #[IgnoreDeprecations]
    public function testTotpUtilVerifyCodeWithTimeSliceReturnsExactSliceWithinWindowAndNullOutside(): void
    {
        $totpUtil = new TotpUtil();
        $tfa = new TwoFactorAuth();
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

        $timestamp = 1700000010;

        while (true) {
            $prevCode = $tfa->getCode($secret, $timestamp - 30);
            $currCode = $tfa->getCode($secret, $timestamp);
            $nextCode = $tfa->getCode($secret, $timestamp + 30);
            $oldCode = $tfa->getCode($secret, $timestamp - 60);

            if (count(array_unique([$prevCode, $currCode, $nextCode, $oldCode])) === 4) {
                break;
            }

            $timestamp += 30;
        }

        $expectedSlice = intdiv($timestamp, 30);

        $this->assertSame($expectedSlice - 1, $totpUtil->verifyCodeWithTimeSlice($secret, $prevCode, $timestamp));
        $this->assertSame($expectedSlice, $totpUtil->verifyCodeWithTimeSlice($secret, $currCode, $timestamp));
        $this->assertSame($expectedSlice + 1, $totpUtil->verifyCodeWithTimeSlice($secret, $nextCode, $timestamp));
        $this->assertNull($totpUtil->verifyCodeWithTimeSlice($secret, $oldCode, $timestamp));
        $this->assertNull($totpUtil->verifyCodeWithTimeSlice($secret, 'invalid', $timestamp));
    }

    public function testTotpLoginFirstUseCreatesTrackingRowUnderCanonicalUserThenUserDataThenCodeLocks(): void
    {
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $prefix = substr(hash('sha256', $secret), 0, 16);
        $timeSlice = 56666667;
        $lockEvents = [];

        $user = $this->createUserWithEmail('u-totp', 'totp@example.com');
        $userData = $this->createTotpUserData($secret);

        $em = $this->createTotpEntityManager($user, $userData, [], $lockEvents);
        $em->expects($this->once())
            ->method('createEntity')
            ->with(
                TwoFactorCode::ENTITY_TYPE,
                $this->callback(function (array $data) use ($prefix, $timeSlice): bool {
                    return ($data['userId'] ?? null) === 'u-totp'
                        && ($data['method'] ?? null) === TotpLogin::NAME
                        && ($data['code'] ?? null) === $prefix . ':' . $timeSlice
                        && ($data['isActive'] ?? null) === false
                        && ($data['attemptsLeft'] ?? null) === 0
                        && is_string($data[Field::CREATED_AT] ?? null)
                        && $data[Field::CREATED_AT] !== '';
                })
            )
            ->willReturn($this->createMock(TwoFactorCode::class));
        $em->expects($this->never())->method('saveEntity');

        $totpUtil = $this->createTotpUtilReturningSlice($secret, '123456', $timeSlice);

        $login = new TotpLogin($em, $totpUtil);
        $result = $login->login(Result::success($user), $this->createCodeRequest('123456'));

        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            ['lock_user', 'lock_user_data', 'lock_two_factor_code'],
            $lockEvents,
            'TotpLogin must follow global lock order User -> UserData -> TwoFactorCode.'
        );
    }

    public function testTotpLoginRejectsSameSliceOlderSliceMalformedSuffixAndDuplicateRowReplay(): void
    {
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $prefix = substr(hash('sha256', $secret), 0, 16);
        $lastSlice = 56666667;

        $user = $this->createUserWithEmail('u-totp', 'totp@example.com');

        // Same slice & older slice rejected.
        foreach ([$lastSlice, $lastSlice - 1] as $replayedSlice) {
            $userData = $this->createTotpUserData($secret);

            $trackingEntity = $this->createMock(TwoFactorCode::class);
            $trackingEntity->method('getCode')->willReturn($prefix . ':' . $lastSlice);
            $trackingEntity->expects($this->never())->method('setMultiple');

            $em = $this->createTotpEntityManager($user, $userData, [$trackingEntity]);
            $em->expects($this->never())->method('saveEntity');
            $em->expects($this->never())->method('createEntity');

            $totpUtil = $this->createTotpUtilReturningSlice($secret, '123456', $replayedSlice);

            $login = new TotpLogin($em, $totpUtil);
            $result = $login->login(Result::success($user), $this->createCodeRequest('123456'));

            $this->assertTrue($result->isFail(), "Replay with slice {$replayedSlice} <= {$lastSlice} must fail.");
            $this->assertSame(FailReason::CODE_NOT_VERIFIED, $result->getFailReason());
        }

        // Duplicate legacy rows where an older-ordered row holds a HIGHER slice -> still rejected!
        $lowerRow = $this->createMock(TwoFactorCode::class);
        $lowerRow->method('getCode')->willReturn($prefix . ':' . ($lastSlice - 2));
        $higherRow = $this->createMock(TwoFactorCode::class);
        $higherRow->method('getCode')->willReturn($prefix . ':' . $lastSlice);

        $emDup = $this->createTotpEntityManager($user, $this->createTotpUserData($secret), [$lowerRow, $higherRow]);
        $emDup->expects($this->never())->method('saveEntity');
        $emDup->expects($this->never())->method('removeEntity');

        $loginDup = new TotpLogin($emDup, $this->createTotpUtilReturningSlice($secret, '123456', $lastSlice));
        $this->assertTrue($loginDup->login(Result::success($user), $this->createCodeRequest('123456'))->isFail());

        // Malformed/corrupted suffix on matching secret prefix -> fail-closed!
        $corruptedRow = $this->createMock(TwoFactorCode::class);
        $corruptedRow->method('getCode')->willReturn($prefix . ':corrupted');

        $emCorrupt = $this->createTotpEntityManager($user, $this->createTotpUserData($secret), [$corruptedRow]);
        $emCorrupt->expects($this->never())->method('saveEntity');

        $loginCorrupt = new TotpLogin($emCorrupt, $this->createTotpUtilReturningSlice($secret, '123456', $lastSlice + 1));
        $this->assertTrue(
            $loginCorrupt->login(Result::success($user), $this->createCodeRequest('123456'))->isFail(),
            'Corrupted TOTP tracking suffix must fail closed instead of casting to 0.'
        );
    }

    public function testTotpLoginAcceptsNewerSliceRefreshesCreatedAtAndDeduplicatesExtraRows(): void
    {
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $prefix = substr(hash('sha256', $secret), 0, 16);
        $lastSlice = 56666667;
        $nextSlice = 56666668;

        $user = $this->createUserWithEmail('u-totp', 'totp@example.com');
        $userData = $this->createTotpUserData($secret);

        $trackingEntity = $this->createMock(TwoFactorCode::class);
        $trackingEntity->method('getCode')->willReturn($prefix . ':' . $lastSlice);
        $trackingEntity->expects($this->once())
            ->method('setMultiple')
            ->with($this->callback(function (array $data) use ($prefix, $nextSlice): bool {
                return ($data['code'] ?? null) === $prefix . ':' . $nextSlice
                    && ($data['isActive'] ?? null) === false
                    && ($data['attemptsLeft'] ?? null) === 0
                    && is_string($data[Field::CREATED_AT] ?? null)
                    && $data[Field::CREATED_AT] !== '';
            }))
            ->willReturnSelf();

        $duplicateRow = $this->createMock(TwoFactorCode::class);
        $duplicateRow->method('getCode')->willReturn($prefix . ':' . ($lastSlice - 5));

        $em = $this->createTotpEntityManager($user, $userData, [$trackingEntity, $duplicateRow]);
        $em->expects($this->once())->method('saveEntity')->with($trackingEntity);
        $em->expects($this->once())->method('removeEntity')->with($duplicateRow);
        $em->expects($this->never())->method('createEntity');

        $totpUtil = $this->createTotpUtilReturningSlice($secret, '654321', $nextSlice);

        $login = new TotpLogin($em, $totpUtil);
        $result = $login->login(Result::success($user), $this->createCodeRequest('654321'));

        $this->assertTrue($result->isSuccess());
    }

    public function testTotpLoginSecretRotationDoesNotCauseFalseLockout(): void
    {
        $oldSecret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $newSecret = 'KRUGS4ZANFZSAYJAONSWG4TFOQQHO33S';
        $oldPrefix = substr(hash('sha256', $oldSecret), 0, 16);
        $newPrefix = substr(hash('sha256', $newSecret), 0, 16);
        $sameSlice = 56666667;

        $user = $this->createUserWithEmail('u-totp', 'totp@example.com');
        $userData = $this->createTotpUserData($newSecret);

        $trackingEntity = $this->createMock(TwoFactorCode::class);
        $trackingEntity->method('getCode')->willReturn($oldPrefix . ':' . $sameSlice);
        $trackingEntity->expects($this->once())
            ->method('setMultiple')
            ->with($this->callback(function (array $data) use ($newPrefix, $sameSlice): bool {
                return ($data['code'] ?? null) === $newPrefix . ':' . $sameSlice
                    && ($data['isActive'] ?? null) === false
                    && ($data['attemptsLeft'] ?? null) === 0
                    && is_string($data[Field::CREATED_AT] ?? null)
                    && $data[Field::CREATED_AT] !== '';
            }))
            ->willReturnSelf();

        $em = $this->createTotpEntityManager($user, $userData, [$trackingEntity]);
        $em->expects($this->once())->method('saveEntity')->with($trackingEntity);
        $em->expects($this->never())->method('createEntity');

        $totpUtil = $this->createTotpUtilReturningSlice($newSecret, '987654', $sameSlice);

        $login = new TotpLogin($em, $totpUtil);
        $result = $login->login(Result::success($user), $this->createCodeRequest('987654'));

        $this->assertTrue(
            $result->isSuccess(),
            'Secret rotation must reset replay tracking scope so a code for the new secret in the same slice succeeds.'
        );
    }

    public function testTotpUserSetupVerifyDataConsumesTimeSliceUnderUserLockPreventingSetupToLoginReplay(): void
    {
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $prefix = substr(hash('sha256', $secret), 0, 16);
        $timeSlice = 56666670;

        $user = $this->createUserWithEmail('u-setup', 'setup@example.com');
        $userData = $this->createTotpUserData($secret);

        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-setup'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $userLockSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($userLockSelect);

        $userDataRepo = $this->createMock(UserDataRepository::class);
        $userDataRepo->method('getByUserId')->with('u-setup')->willReturn($userData);

        $codeSelect = $this->createMock(RDBSelectBuilder::class);
        $codeSelect->expects($this->once())
            ->method('order')
            ->with([
                [Field::CREATED_AT, Order::DESC],
                [Attribute::ID, Order::DESC],
            ])
            ->willReturnSelf();
        $codeSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $codeSelect->method('find')->willReturn(new EntityCollection([], TwoFactorCode::ENTITY_TYPE));

        $codeRepo = $this->createMock(RDBRepository::class);
        $codeRepo->expects($this->once())
            ->method('where')
            ->with([
                'userId' => 'u-setup',
                'method' => TotpLogin::NAME,
            ])
            ->willReturn($codeSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRepository')->with(UserData::ENTITY_TYPE)->willReturn($userDataRepo);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [TwoFactorCode::class, $codeRepo],
        ]);
        $em->expects($this->once())
            ->method('createEntity')
            ->with(
                TwoFactorCode::ENTITY_TYPE,
                $this->callback(function (array $data) use ($prefix, $timeSlice): bool {
                    return ($data['userId'] ?? null) === 'u-setup'
                        && ($data['method'] ?? null) === TotpLogin::NAME
                        && ($data['code'] ?? null) === $prefix . ':' . $timeSlice;
                })
            )
            ->willReturn($this->createMock(TwoFactorCode::class));

        $totpUtil = $this->createTotpUtilReturningSlice($secret, '123456', $timeSlice);
        $setup = new TotpUserSetup($totpUtil, $this->createMock(Config::class), $em);

        $this->assertTrue($setup->verifyData($user, (object) ['code' => '123 456']));
    }

    public function testTotpLoginRejectsMissingDisabledWrongMethodOrEmptySecretUserData(): void
    {
        $user = $this->createUserWithEmail('u-totp', 'totp@example.com');

        $invalidCases = [
            null,
            $this->createTotpUserData('JBSWY3DPEHPK3PXP', enabled: false),
            $this->createTotpUserData('JBSWY3DPEHPK3PXP', method: EmailLogin::NAME),
            $this->createTotpUserData(''),
            $this->createTotpUserData(null),
        ];

        foreach ($invalidCases as $userData) {
            $userLockSelect = $this->createMock(RDBSelectBuilder::class);
            $userLockSelect->method('where')->with([Attribute::ID => 'u-totp'])->willReturnSelf();
            $userLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
            $userLockSelect->method('findOne')->willReturn($user);

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($userLockSelect);

            $userDataSelect = $this->createMock(RDBSelectBuilder::class);
            $userDataSelect->method('where')->with(['userId' => 'u-totp'])->willReturnSelf();
            $userDataSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
            $userDataSelect->method('findOne')->willReturn($userData);

            $userDataRepo = $this->createMock(RDBRepository::class);
            $userDataRepo->expects($this->once())
                ->method('select')
                ->with([Attribute::ID, 'auth2FA', 'auth2FAMethod', 'auth2FATotpSecret'])
                ->willReturn($userDataSelect);

            $txManager = $this->createMock(TransactionManager::class);
            $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($txManager);
            $em->method('getRDBRepositoryByClass')->willReturnMap([
                [User::class, $userRepo],
                [UserData::class, $userDataRepo],
            ]);
            $em->expects($this->never())->method('saveEntity');
            $em->expects($this->never())->method('createEntity');

            $totpUtil = $this->createMock(TotpUtil::class);
            $totpUtil->expects($this->never())->method('verifyCodeWithTimeSlice');

            $login = new TotpLogin($em, $totpUtil);
            $result = $login->login(Result::success($user), $this->createCodeRequest('123456'));

            $this->assertTrue($result->isFail());
            $this->assertSame(FailReason::CODE_NOT_VERIFIED, $result->getFailReason());
        }
    }

    private function createUserWithEmail(string $id, string $email): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getEmailAddressGroup')->willReturn(
            EmailAddressGroup::create([new EmailAddress($email)])
        );

        return $user;
    }

    private function createUserWithPhone(string $id, string $phone): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getPhoneNumberGroup')->willReturn(
            PhoneNumberGroup::create([new PhoneNumber($phone)])
        );

        return $user;
    }

    private function createEmailUtil(EntityManager $em, EmailSender $emailSender): EmailUtil
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(null);

        $templateFileManager = $this->createMock(TemplateFileManager::class);
        $templateFileManager->method('getTemplate')->willReturn('{{code}}');

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('rendered-code');

        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createNoAcl')->willReturn($htmlizer);

        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('setSubject')->willReturnSelf();
        $emailEntity->method('setBody')->willReturnSelf();
        $emailEntity->method('addToAddress')->willReturnSelf();
        $emailEntity->method('set')->willReturnSelf();

        $emailFactory = $this->createMock(EmailFactory::class);
        $emailFactory->method('create')->willReturn($emailEntity);

        return new EmailUtil(
            $em,
            $config,
            $emailSender,
            $templateFileManager,
            $htmlizerFactory,
            $emailFactory
        );
    }

    private function createSmsUtil(EntityManager $em, SmsSender $smsSender): SmsUtil
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key): mixed => $key === 'outboundSmsFromNumber' ? '+15550000000' : null
        );

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturn('Your code: {code}');

        $smsEntity = $this->createMock(Sms::class);
        $smsEntity->method('setFromNumber')->willReturnSelf();
        $smsEntity->method('setBody')->willReturnSelf();
        $smsEntity->method('addToNumber')->willReturnSelf();

        $smsFactory = $this->createMock(SmsFactory::class);
        $smsFactory->method('create')->willReturn($smsEntity);

        return new SmsUtil(
            $em,
            $config,
            $smsSender,
            $language,
            $smsFactory
        );
    }

    private function createVerifyEntityManager(
        User $user,
        string $method,
        ?TwoFactorCode $codeEntity,
        QueryExecutor $queryExecutor
    ): EntityManager {
        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => $user->getId()])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $userLockSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($userLockSelect);

        $codeLockSelect = $this->createMock(RDBSelectBuilder::class);
        $codeLockSelect->expects($this->once())
            ->method('order')
            ->with([
                [Field::CREATED_AT, Order::DESC],
                [Attribute::ID, Order::DESC],
            ])
            ->willReturnSelf();
        $codeLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $codeLockSelect->method('findOne')->willReturn($codeEntity);

        $codeRepo = $this->createMock(RDBRepository::class);
        $codeRepo->expects($this->once())
            ->method('where')
            ->with([
                'method' => $method,
                'userId' => $user->getId(),
                'isActive' => true,
            ])
            ->willReturn($codeLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [TwoFactorCode::class, $codeRepo],
        ]);

        return $em;
    }

    private function createTotpUserData(
        ?string $secret,
        bool $enabled = true,
        string $method = TotpLogin::NAME
    ): UserData {
        $userData = $this->createMock(UserData::class);
        $userData->method('get')->willReturnMap([
            ['auth2FA', $enabled],
            ['auth2FAMethod', $method],
            ['auth2FATotpSecret', $secret],
        ]);

        return $userData;
    }

    private function createTotpUtilReturningSlice(string $secret, string $code, ?int $timeSlice): TotpUtil
    {
        $totpUtil = $this->getMockBuilder(TotpUtil::class)
            ->onlyMethods(['verifyCodeWithTimeSlice'])
            ->getMock();
        $totpUtil->expects($this->once())
            ->method('verifyCodeWithTimeSlice')
            ->with($secret, $code)
            ->willReturn($timeSlice);

        return $totpUtil;
    }

    /**
     * @param TwoFactorCode[] $trackingEntities
     * @param string[] $lockEvents
     */
    private function createTotpEntityManager(
        User $user,
        UserData $userData,
        array $trackingEntities,
        array &$lockEvents = []
    ): EntityManager {
        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => $user->getId()])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use (&$lockEvents, $userLockSelect): RDBSelectBuilder {
                $lockEvents[] = 'lock_user';

                return $userLockSelect;
            }
        );
        $userLockSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($userLockSelect);

        $userDataSelect = $this->createMock(RDBSelectBuilder::class);
        $userDataSelect->method('where')->with(['userId' => $user->getId()])->willReturnSelf();
        $userDataSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use (&$lockEvents, $userDataSelect): RDBSelectBuilder {
                $lockEvents[] = 'lock_user_data';

                return $userDataSelect;
            }
        );
        $userDataSelect->method('findOne')->willReturn($userData);

        $userDataRepo = $this->createMock(RDBRepository::class);
        $userDataRepo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID, 'auth2FA', 'auth2FAMethod', 'auth2FATotpSecret'])
            ->willReturn($userDataSelect);

        $codeSelect = $this->createMock(RDBSelectBuilder::class);
        $codeSelect->expects($this->once())
            ->method('order')
            ->with([
                [Field::CREATED_AT, Order::DESC],
                [Attribute::ID, Order::DESC],
            ])
            ->willReturnSelf();
        $codeSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use (&$lockEvents, $codeSelect): RDBSelectBuilder {
                $lockEvents[] = 'lock_two_factor_code';

                return $codeSelect;
            }
        );
        $codeSelect->method('find')->willReturn(new EntityCollection($trackingEntities, TwoFactorCode::ENTITY_TYPE));

        $codeRepo = $this->createMock(RDBRepository::class);
        $codeRepo->expects($this->once())
            ->method('where')
            ->with([
                'userId' => $user->getId(),
                'method' => TotpLogin::NAME,
            ])
            ->willReturn($codeSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [UserData::class, $userDataRepo],
            [TwoFactorCode::class, $codeRepo],
        ]);

        return $em;
    }

    private function createCodeRequest(string $code): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getHeader')
            ->with(HeaderKey::AUTHORIZATION_CODE)
            ->willReturn($code);

        return $request;
    }
}
