<?php

namespace tests\unit\Espo\Tools\OAuth;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Field\DateTime;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Crypt;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\OAuthAccount;
use Espo\Entities\OAuthProvider;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\DataPrivacy\Erasor;
use Espo\Tools\OAuth\GenericProviderFactory;
use Espo\Tools\OAuth\TokenSetter;
use Espo\Tools\OAuth\TokensProvider;
use Espo\Tools\Pipeline\CacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Token\AccessTokenInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class OAuthPipelineAndErasorLockHardeningTest extends TestCase
{
    public function testTokensProviderFetchUsesRunAndRefreshLocksRechecksDedupsAndPreservesRefreshToken(): void
    {
        $crypt = $this->createMock(Crypt::class);
        $crypt->method('encrypt')->willReturnCallback(static fn (string $s): string => 'enc:' . $s);
        $crypt->method('decrypt')->willReturnCallback(static fn (string $s): string => str_starts_with($s, 'enc:') ? substr($s, 4) : $s);
        $tokenSetter = new TokenSetter($crypt);

        $makeProvider = function (): OAuthProvider {
            $p = $this->createMock(OAuthProvider::class);
            $p->method('isActive')->willReturn(true);

            return $p;
        };

        $makeAccount = function (string $id, ?string $access, ?string $refresh, ?DateTime $expiresAt) use ($makeProvider): OAuthAccount {
            $provider = $makeProvider();
            $currentExpires = $expiresAt;
            $acc = $this->getMockBuilder(OAuthAccount::class)
                ->setConstructorArgs([
                    OAuthAccount::ENTITY_TYPE,
                    [
                        'attributes' => [
                            'id' => ['type' => AttributeType::ID],
                            'accessToken' => ['type' => AttributeType::PASSWORD],
                            'refreshToken' => ['type' => AttributeType::PASSWORD],
                            'expiresAt' => ['type' => AttributeType::DATETIME],
                            'providerId' => ['type' => AttributeType::FOREIGN_ID],
                        ],
                    ],
                ])
                ->onlyMethods(['getProvider', 'getExpiresAt', 'setExpiresAt'])
                ->getMock();
            $acc->method('getProvider')->willReturn($provider);
            $acc->method('getExpiresAt')->willReturnCallback(static function () use (&$currentExpires): ?DateTime {
                return $currentExpires;
            });
            $acc->method('setExpiresAt')->willReturnCallback(static function (?DateTime $dt) use ($acc, &$currentExpires): OAuthAccount {
                $currentExpires = $dt;

                return $acc;
            });
            $acc->set('id', $id);
            $acc->set('accessToken', $access);
            $acc->set('refreshToken', $refresh);
            $acc->set('expiresAt', $expiresAt?->getString());
            $acc->setAsFetched();

            return $acc;
        };

        // Part 1: fetch() must use TransactionManager::run() (never raw start()/commit() that leaks on throw).
        $rawStartCalls = 0;
        $runCalls = 0;
        $tmThrow = $this->createMock(TransactionManager::class);
        $tmThrow->method('start')->willReturnCallback(static function () use (&$rawStartCalls): void {
            $rawStartCalls++;
        });
        $tmThrow->method('run')->willReturnCallback(static function (Closure $fn) use (&$runCalls): mixed {
            $runCalls++;

            return $fn();
        });
        $sbThrow = $this->createMock(RDBSelectBuilder::class);
        $sbThrow->method('forShare')->willReturn($sbThrow);
        $sbThrow->method('select')->willReturn($sbThrow);
        $sbThrow->method('where')->willReturn($sbThrow);
        $sbThrow->method('findOne')->willThrowException(new RuntimeException('db error'));
        $repoThrow = $this->createMock(RDBRepository::class);
        $repoThrow->method('forShare')->willReturn($sbThrow);
        $repoThrow->method('select')->willReturn($sbThrow);
        $emThrow = $this->createMock(EntityManager::class);
        $emThrow->method('getTransactionManager')->willReturn($tmThrow);
        $emThrow->method('getRDBRepositoryByClass')->willReturn($repoThrow);
        $emThrow->method('getDefs')->willReturn($this->createMock(Defs::class));

        $providerThrow = new TokensProvider(
            $emThrow,
            $this->createMock(GenericProviderFactory::class),
            $tokenSetter,
            $crypt,
        );

        $caught = false;
        try {
            $providerThrow->get('oa-1');
        } catch (RuntimeException) {
            $caught = true;
        }
        $this->assertTrue($caught);
        $this->assertSame(0, $rawStartCalls, 'R38-F1: fetch() must not call unguarded start()/commit().');
        $this->assertSame(1, $runCalls, 'R38-F1: fetch() must execute forShare() inside TransactionManager::run().');

        // Part 2: Concurrent worker already refreshed token before FOR UPDATE -> no HTTP call, returns fresh tokens.
        $expiredAt = DateTime::createNow()->modify('-5 minutes');
        $freshAt = DateTime::createNow()->modify('+1 hour');
        $staleAccount = $makeAccount('oa-2', 'enc:old-access', 'enc:old-refresh', $expiredAt);
        $alreadyRefreshedAccount = $makeAccount('oa-2', 'enc:peer-access', 'enc:peer-refresh', $freshAt);

        $tm2 = $this->createMock(TransactionManager::class);
        $tm2->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $forUpdateFindOneCalls = 0;
        $forUpdateLazyFindCalls = 0;
        $repo2 = $this->createMock(RDBRepository::class);
        $makeSb2 = function (bool $isForUpdateInit) use ($staleAccount, $alreadyRefreshedAccount, &$forUpdateFindOneCalls, &$forUpdateLazyFindCalls): RDBSelectBuilder {
            $isForUpdate = $isForUpdateInit;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('forShare')->willReturn($sb);
            $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                $isForUpdate = true;

                return $sb;
            });
            $sb->method('sth')->willReturn($sb);
            $sb->method('select')->willReturn($sb);
            $sb->method('where')->willReturn($sb);
            $sb->method('findOne')->willReturnCallback(static function () use (&$isForUpdate, &$forUpdateFindOneCalls, $staleAccount, $alreadyRefreshedAccount): OAuthAccount {
                if ($isForUpdate) {
                    $forUpdateFindOneCalls++;

                    return $alreadyRefreshedAccount;
                }

                return $staleAccount;
            });
            $sb->method('find')->willReturnCallback(static function () use (&$isForUpdate, &$forUpdateLazyFindCalls): EntityCollection {
                if ($isForUpdate) {
                    $forUpdateLazyFindCalls++;
                }

                return new EntityCollection([], OAuthAccount::ENTITY_TYPE);
            });

            return $sb;
        };
        $repo2->method('forShare')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb2(false));
        $repo2->method('forUpdate')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb2(true));
        $repo2->method('select')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb2(false));

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($tm2);
        $em2->method('getRDBRepositoryByClass')->willReturn($repo2);
        $em2->method('getDefs')->willReturn($this->createMock(Defs::class));

        $httpCalls2 = 0;
        $gpFactory2 = $this->createMock(GenericProviderFactory::class);
        $gpFactory2->method('create')->willReturnCallback(function () use (&$httpCalls2): GenericProvider {
            $httpCalls2++;

            return $this->createMock(GenericProvider::class);
        });

        $tp2 = new TokensProvider($em2, $gpFactory2, $tokenSetter, $crypt);
        $tokens2 = $tp2->get('oa-2');

        $this->assertSame(0, $forUpdateLazyFindCalls, 'R38-F1: Must not discard lazy forUpdate()->find() SthCollection.');
        $this->assertSame(1, $forUpdateFindOneCalls, 'R38-F1: Must eagerly lock and reload OAuthAccount via forUpdate()->findOne().');
        $this->assertSame(0, $httpCalls2, 'R38-F1: Already-refreshed row under FOR UPDATE must skip OAuth HTTP refresh.');
        $this->assertSame('peer-access', $tokens2->getAccessToken());
        $this->assertSame('peer-refresh', $tokens2->getRefreshToken());

        // Part 3: Refresh reads locked DB refreshToken, dedups HTTP across deadlock retry, preserves refreshToken on RFC 6749 §6 omit.
        $stale3 = $makeAccount('oa-3', 'enc:old-a', 'enc:stale-refresh', $expiredAt);
        $locked3a = $makeAccount('oa-3', 'enc:old-a', 'enc:live-locked-refresh', $expiredAt);
        $locked3b = $makeAccount('oa-3', 'enc:old-a', 'enc:live-locked-refresh', $expiredAt);
        $lockedFetchIdx = 0;
        $saveAttempts = 0;
        $savedAccount = null;

        $tm3 = $this->createMock(TransactionManager::class);
        $tm3->method('run')->willReturnCallback(static function (Closure $fn) use (&$saveAttempts): mixed {
            try {
                return $fn();
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'deadlock' && $saveAttempts === 1) {
                    return $fn();
                }

                throw $e;
            }
        });

        $repo3 = $this->createMock(RDBRepository::class);
        $makeSb3 = function (bool $isForUpdateInit) use ($stale3, $locked3a, $locked3b, &$lockedFetchIdx): RDBSelectBuilder {
            $isForUpdate = $isForUpdateInit;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('forShare')->willReturn($sb);
            $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                $isForUpdate = true;

                return $sb;
            });
            $sb->method('select')->willReturn($sb);
            $sb->method('where')->willReturn($sb);
            $sb->method('findOne')->willReturnCallback(static function () use (&$isForUpdate, &$lockedFetchIdx, $stale3, $locked3a, $locked3b): OAuthAccount {
                if ($isForUpdate) {
                    $lockedFetchIdx++;

                    return $lockedFetchIdx === 1 ? $locked3a : $locked3b;
                }

                return $stale3;
            });

            return $sb;
        };
        $repo3->method('forShare')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb3(false));
        $repo3->method('forUpdate')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb3(true));
        $repo3->method('select')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb3(false));

        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getTransactionManager')->willReturn($tm3);
        $em3->method('getRDBRepositoryByClass')->willReturn($repo3);
        $em3->method('getDefs')->willReturn($this->createMock(Defs::class));
        $em3->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$saveAttempts, &$savedAccount): void {
            $saveAttempts++;
            if ($saveAttempts === 1) {
                throw new RuntimeException('deadlock');
            }
            $savedAccount = $e;
        });

        $newTokenMock = $this->createMock(AccessTokenInterface::class);
        $newTokenMock->method('getToken')->willReturn('brand-new-access');
        $newTokenMock->method('getRefreshToken')->willReturn(null); // RFC 6749 §6 omit
        $newTokenMock->method('getExpires')->willReturn(time() + 3600);

        $usedRefreshTokens = [];
        $gp3 = $this->createMock(GenericProvider::class);
        $gp3->method('getAccessToken')->willReturnCallback(
            static function (string $grant, array $options) use (&$usedRefreshTokens, $newTokenMock): AccessTokenInterface {
                $usedRefreshTokens[] = $options['refresh_token'] ?? null;

                return $newTokenMock;
            }
        );
        $gpFactory3 = $this->createMock(GenericProviderFactory::class);
        $gpFactory3->method('create')->willReturn($gp3);

        $tp3 = new TokensProvider($em3, $gpFactory3, $tokenSetter, $crypt);
        $tokens3 = $tp3->get('oa-3');

        $this->assertSame(['live-locked-refresh'], $usedRefreshTokens, 'R38-F1/R35-F2: Must use locked DB refreshToken and deduplicate HTTP call across deadlock retry.');
        $this->assertSame(2, $saveAttempts);
        $this->assertInstanceOf(OAuthAccount::class, $savedAccount);
        $this->assertSame('enc:live-locked-refresh', $savedAccount->getRefreshToken(), 'R35-F2: Omitted refresh_token during refresh must preserve existing refreshToken.');
        $this->assertSame('brand-new-access', $tokens3->getAccessToken());
        $this->assertSame('live-locked-refresh', $tokens3->getRefreshToken());

        // 2-arg TokenSetter BC: initial auth code exchange with null refresh token still clears refreshToken.
        $bcAcc = $makeAccount('oa-bc', 'enc:a', 'enc:r', $freshAt);
        $tokenSetter->set($bcAcc, $newTokenMock);
        $this->assertNull($bcAcc->getRefreshToken());

        // Part 4 (#141 R2): provider deactivated between deadlock attempt 1 (HTTP refresh cached) and attempt 2 (cache hit) -> ProviderNotAvailable!
        $providerActive = true;
        $toggleProvider = $this->createMock(OAuthProvider::class);
        $toggleProvider->method('isActive')->willReturnCallback(static function () use (&$providerActive): bool {
            return $providerActive;
        });
        $makeToggleAcc = function (string $id, ?string $access, ?string $refresh, ?DateTime $exp) use ($toggleProvider): OAuthAccount {
            $curExp = $exp;
            $acc = $this->getMockBuilder(OAuthAccount::class)
                ->setConstructorArgs([
                    OAuthAccount::ENTITY_TYPE,
                    [
                        'attributes' => [
                            'id' => ['type' => AttributeType::ID],
                            'accessToken' => ['type' => AttributeType::PASSWORD],
                            'refreshToken' => ['type' => AttributeType::PASSWORD],
                            'expiresAt' => ['type' => AttributeType::DATETIME],
                            'providerId' => ['type' => AttributeType::FOREIGN_ID],
                        ],
                    ],
                ])
                ->onlyMethods(['getProvider', 'getExpiresAt', 'setExpiresAt'])
                ->getMock();
            $acc->method('getProvider')->willReturn($toggleProvider);
            $acc->method('getExpiresAt')->willReturnCallback(static function () use (&$curExp): ?DateTime {
                return $curExp;
            });
            $acc->method('setExpiresAt')->willReturnCallback(static function (?DateTime $dt) use ($acc, &$curExp): OAuthAccount {
                $curExp = $dt;

                return $acc;
            });
            $acc->set(['id' => $id, 'accessToken' => $access, 'refreshToken' => $refresh, 'providerId' => 'p-1']);
            $acc->setAsFetched();

            return $acc;
        };
        $stale4 = $makeToggleAcc('oa-4', 'enc:old', 'enc:ref-4', $expiredAt);
        $locked4a = $makeToggleAcc('oa-4', 'enc:old', 'enc:ref-4', $expiredAt);
        $locked4b = $makeToggleAcc('oa-4', 'enc:old', 'enc:ref-4', $expiredAt);
        $fetch4Idx = 0;
        $save4Attempts = 0;
        $tm4 = $this->createMock(TransactionManager::class);
        $tm4->method('run')->willReturnCallback(static function (Closure $fn) use (&$save4Attempts, &$providerActive): mixed {
            try {
                return $fn();
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'deadlock' && $save4Attempts === 1) {
                    $providerActive = false; // admin deactivates provider before retry

                    return $fn();
                }

                throw $e;
            }
        });
        $repo4 = $this->createMock(RDBRepository::class);
        $makeSb4 = function (bool $fu) use ($stale4, $locked4a, $locked4b, &$fetch4Idx): RDBSelectBuilder {
            $isFu = $fu;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('forShare')->willReturn($sb);
            $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isFu): RDBSelectBuilder {
                $isFu = true;

                return $sb;
            });
            $sb->method('select')->willReturn($sb);
            $sb->method('where')->willReturn($sb);
            $sb->method('findOne')->willReturnCallback(static function () use (&$isFu, &$fetch4Idx, $stale4, $locked4a, $locked4b): OAuthAccount {
                if (!$isFu) {
                    return $stale4;
                }
                $fetch4Idx++;

                return $fetch4Idx === 1 ? $locked4a : $locked4b;
            });

            return $sb;
        };
        $repo4->method('forShare')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb4(false));
        $repo4->method('forUpdate')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb4(true));
        $em4 = $this->createMock(EntityManager::class);
        $em4->method('getTransactionManager')->willReturn($tm4);
        $em4->method('getRDBRepositoryByClass')->willReturn($repo4);
        $em4->method('getDefs')->willReturn($this->createMock(Defs::class));
        $em4->method('saveEntity')->willReturnCallback(static function () use (&$save4Attempts): void {
            $save4Attempts++;
            if ($save4Attempts === 1) {
                throw new RuntimeException('deadlock');
            }
        });
        $tp4 = new TokensProvider($em4, $gpFactory3, $tokenSetter, $crypt);
        $threwInactive = false;
        try {
            $tp4->get('oa-4');
        } catch (\Espo\Tools\OAuth\Exceptions\ProviderNotAvailable) {
            $threwInactive = true;
        }
        $this->assertTrue($threwInactive, '#141 R2: Deactivated provider on deadlock-retry cache hit must throw ProviderNotAvailable.');
        $this->assertSame(1, $save4Attempts, '#141 R2: Must not save token after provider was deactivated.');
    }

    public function testPipelineMoveServiceDrainsForUpdateScopesStageAndDefersCacheClear(): void
    {
        $makeStage = static function (string $id, int $order): PipelineStage {
            $s = new PipelineStage(PipelineStage::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'order' => ['type' => AttributeType::INT],
                    'pipelineId' => ['type' => AttributeType::FOREIGN_ID],
                ],
            ]);
            $s->set(['id' => $id, 'order' => $order, 'pipelineId' => 'pipe-1']);
            $s->setAsFetched();

            return $s;
        };

        $sB = $makeStage('s-b', 10);
        $sA = $makeStage('s-a', 30);

        $lockQueries = [];
        $nonLockQueries = 0;
        $drainedItems = 0;
        $savedIds = [];

        $makeTrackingCollection = static function (array $items, string $entityType, int &$count): EntityCollection {
            return new class ($items, $entityType, $count) extends EntityCollection {
                private int $countRef;

                /** @param Entity[] $data */
                public function __construct(array $data, string $entityType, int &$count)
                {
                    parent::__construct($data, $entityType);
                    $this->countRef = &$count;
                }

                public function next(): void
                {
                    $this->countRef++;
                    parent::next();
                }
            };
        };

        $stageRepo = $this->createMock(RDBRepository::class);
        $makeStageSb = function () use ($sA, $sB, $makeTrackingCollection, &$lockQueries, &$nonLockQueries, &$drainedItems): RDBSelectBuilder {
            $state = ['select' => null, 'where' => null, 'order' => null, 'forUpdate' => false];
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturnCallback(static function (mixed $cols) use ($sb, &$state): RDBSelectBuilder {
                $state['select'] = $cols;

                return $sb;
            });
            $sb->method('where')->willReturnCallback(static function (array $w) use ($sb, &$state): RDBSelectBuilder {
                $state['where'] = $w;

                return $sb;
            });
            $sb->method('order')->willReturnCallback(static function (string $col) use ($sb, &$state): RDBSelectBuilder {
                $state['order'] = $col;

                return $sb;
            });
            $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$state): RDBSelectBuilder {
                $state['forUpdate'] = true;

                return $sb;
            });
            $sb->method('sth')->willReturn($sb);
            $sb->method('find')->willReturnCallback(
                static function () use (&$state, &$lockQueries, &$nonLockQueries, &$drainedItems, $makeTrackingCollection, $sA, $sB): EntityCollection {
                    if ($state['forUpdate']) {
                        $lockQueries[] = $state;

                        return $makeTrackingCollection([$sA, $sB], PipelineStage::ENTITY_TYPE, $drainedItems);
                    }
                    $nonLockQueries++;

                    return new EntityCollection([$sB, $sA], PipelineStage::ENTITY_TYPE);
                }
            );

            return $sb;
        };
        $stageRepo->method('select')->willReturnCallback(static fn (mixed $cols): RDBSelectBuilder => $makeStageSb()->select($cols));
        $stageRepo->method('sth')->willReturnCallback(static fn (): RDBSelectBuilder => $makeStageSb());
        $stageRepo->method('where')->willReturnCallback(static fn (array $w): RDBSelectBuilder => $makeStageSb()->where($w));
        $stageRepo->method('order')->willReturnCallback(static fn (string $c): RDBSelectBuilder => $makeStageSb()->order($c));

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getRDBRepositoryByClass')->willReturn($stageRepo);
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e, array $opts = []) use (&$savedIds): void {
            $savedIds[] = [$e->getId(), $e->get('order'), $opts[SaveOption::SKIP_HOOKS] ?? false];
        });

        $svc = new PipelineMoveService(
            $em,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(CacheClearer::class),
        );
        $svc->reOrder(PipelineStage::class, 'pipe-1');

        $this->assertCount(1, $lockQueries);
        $this->assertSame([PipelineStage::ATTR_PIPELINE_ID => 'pipe-1'], $lockQueries[0]['where'], 'R38-F1/R37-F2: PipelineStage FOR UPDATE must be scoped to pipelineId.');
        $this->assertSame(Attribute::ID, $lockQueries[0]['order'], 'R38-F1/R37-F2: FOR UPDATE must lock in ascending id order.');
        $this->assertSame([Attribute::ID, Pipeline::FIELD_ORDER], $lockQueries[0]['select'], 'R37-F2: Select direct columns only to prevent LEFT JOIN lock amplification.');
        $this->assertSame(2, $drainedItems, 'R38-F1: Lazy SthCollection from forUpdate()->find() must be drained to EOF.');
        $this->assertSame(0, $nonLockQueries, 'R38-F1: reOrderInternal must not issue a separate non-locking read.');
        // Sorted by order: s-b (10 -> 1), s-a (30 -> 2); saved in ascending id order: s-a then s-b.
        $this->assertSame([['s-a', 2, true], ['s-b', 1, true]], $savedIds);

        // Part 2: move() wraps lock + move + reOrder in ONE tx, syncs stale entity order, defers cacheClearer until after commit.
        $p1 = new Pipeline(Pipeline::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'order' => ['type' => AttributeType::INT]],
        ]);
        $p1->set(['id' => 'p-1', 'order' => 1]);
        $p1->setAsFetched();

        $p2Stale = new Pipeline(Pipeline::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'order' => ['type' => AttributeType::INT]],
        ]);
        // Starts at order=1 (fetched=1) while concurrent worker moved it to 2 in DB;
        // moving UP back to 1 requires setFetched(2) so isAttributeChanged('order') is true!
        $p2Stale->set(['id' => 'p-2', 'order' => 1]);
        $p2Stale->setAsFetched();

        $p2Live = new Pipeline(Pipeline::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'order' => ['type' => AttributeType::INT]],
        ]);
        $p2Live->set(['id' => 'p-2', 'order' => 2]);
        $p2Live->setAsFetched();

        $txRuns = 0;
        $inTx = false;
        $afterCommitCallbacks = [];
        $cacheClearedDuringTx = false;
        $cacheClearedCount = 0;

        $tmMove = $this->createMock(TransactionManager::class);
        $tmMove->method('run')->willReturnCallback(static function (Closure $fn) use (&$txRuns, &$inTx, &$afterCommitCallbacks): mixed {
            $txRuns++;
            $inTx = true;
            try {
                return $fn();
            } finally {
                $inTx = false;
                $cbs = $afterCommitCallbacks;
                $afterCommitCallbacks = [];
                foreach ($cbs as $cb) {
                    $cb();
                }
            }
        });
        $tmMove->method('addAfterCommitCallback')->willReturnCallback(static function (Closure $cb) use (&$afterCommitCallbacks): void {
            $afterCommitCallbacks[] = $cb;
        });

        $cacheClearer = $this->createMock(CacheClearer::class);
        $cacheClearer->method('clear')->willReturnCallback(static function () use (&$inTx, &$cacheClearedDuringTx, &$cacheClearedCount): void {
            if ($inTx) {
                $cacheClearedDuringTx = true;
            }
            $cacheClearedCount++;
        });

        $pipeRows = ['p-1' => $p1, 'p-2' => $p2Live];
        $pipeRepo = $this->createMock(RDBRepository::class);
        $makePipeSb = function () use (&$pipeRows): RDBSelectBuilder {
            $where = [];
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturn($sb);
            $sb->method('order')->willReturn($sb);
            $sb->method('forUpdate')->willReturn($sb);
            $sb->method('sth')->willReturn($sb);
            $sb->method('where')->willReturnCallback(static function (array $w) use ($sb, &$where): RDBSelectBuilder {
                $where = $w;

                return $sb;
            });
            $sb->method('find')->willReturnCallback(static fn (): EntityCollection => new EntityCollection(array_values($pipeRows), Pipeline::ENTITY_TYPE));
            $sb->method('findOne')->willReturnCallback(static function () use (&$where, &$pipeRows): ?Pipeline {
                if (isset($where['id']) && is_string($where['id'])) {
                    return $pipeRows[$where['id']] ?? null;
                }
                if (isset($where['order<']) && $where['order<'] === 2) {
                    return $pipeRows['p-1'];
                }

                return null;
            });

            return $sb;
        };
        $pipeRepo->method('select')->willReturnCallback(static fn (): RDBSelectBuilder => $makePipeSb());
        $pipeRepo->method('where')->willReturnCallback(static fn (array $w): RDBSelectBuilder => $makePipeSb()->where($w));
        $pipeRepo->method('clone')->willReturnCallback(static fn (Select $q): RDBSelectBuilder => $makePipeSb());
        $pipeRepo->method('sth')->willReturnCallback(static fn (): RDBSelectBuilder => $makePipeSb());

        $emMove = $this->createMock(EntityManager::class);
        $emMove->method('getTransactionManager')->willReturn($tmMove);
        $emMove->method('getRDBRepositoryByClass')->willReturn($pipeRepo);
        $emMove->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$pipeRows, &$inTx): void {
            if (!$inTx) {
                throw new RuntimeException('saveEntity called outside transaction!');
            }
            // Mirror real BaseMapper::getValueMapForUpdate(): skip UPDATE if attribute is not changed vs fetched!
            if (!$e->isAttributeChanged(Pipeline::FIELD_ORDER)) {
                return;
            }
            $pipeRows[$e->getId()]->set('order', $e->get('order'));
            $pipeRows[$e->getId()]->setFetched('order', $e->get('order'));
        });

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturn($coreSb);
        $coreSb->method('withSearchParams')->willReturn($coreSb);
        $coreSb->method('withStrictAccessControl')->willReturn($coreSb);
        $coreSb->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Pipeline::ENTITY_TYPE));
        $sbFactory = $this->createMock(SelectBuilderFactory::class);
        $sbFactory->method('create')->willReturn($coreSb);

        $moveSvc = new PipelineMoveService($emMove, $sbFactory, $cacheClearer);
        $moveSvc->move($p2Stale, PipelineMoveService::TYPE_UP, SearchParams::create());

        $this->assertSame(1, $txRuns, 'R37-F2: move() + reOrder() must run inside ONE transaction.');
        $this->assertSame(1, $p2Live->getOrder(), 'R1 Blocker #1: move() must sync fetched order (1 -> 2) so swapping back to 1 executes UPDATE instead of skipping.');
        $this->assertSame(2, $p1->getOrder());
        $this->assertSame(1, $p2Stale->getOrder());
        $this->assertFalse($p2Stale->isAttributeChanged(Pipeline::FIELD_ORDER), 'R1 Blocker #1: $entity fetched order must be synced after move().');
        $this->assertFalse($cacheClearedDuringTx, 'R37-F2: cacheClearer->clear() must be deferred via addAfterCommitCallback().');
        $this->assertSame(1, $cacheClearedCount);

        // Part 3 (#141 R2 Blocker): LIFO afterRollbackCallback restores S0 LAST, beating saveEntity()'s mid-swap S2 callback!
        $pRollback = new Pipeline(Pipeline::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'order' => ['type' => AttributeType::INT]],
        ]);
        $pRollback->set(['id' => 'p-0', 'order' => 1]);
        $pRollback->setAsFetched(); // S0: order=1, fetched=1, writtenMap=[]

        $p1Rb = new Pipeline(Pipeline::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'order' => ['type' => AttributeType::INT]],
        ]);
        $p1Rb->set(['id' => 'p-1', 'order' => 1]);
        $p1Rb->setAsFetched();

        $p2RbLive = new Pipeline(Pipeline::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => AttributeType::ID], 'order' => ['type' => AttributeType::INT]],
        ]);
        $p2RbLive->set(['id' => 'p-0', 'order' => 2]);
        $p2RbLive->setAsFetched();

        /** @var list<Closure> $rbCallbacks */
        $rbCallbacks = [];
        $tmRb = $this->createMock(TransactionManager::class);
        $tmRb->method('addAfterRollbackCallback')->willReturnCallback(static function (Closure $cb) use (&$rbCallbacks): void {
            $rbCallbacks[] = $cb;
        });
        $tmRb->method('run')->willReturnCallback(static function (Closure $fn) use (&$rbCallbacks): mixed {
            $rbCallbacks = [];
            try {
                return $fn();
            } catch (\Throwable $e) {
                // Mirror real TransactionManager::executeAfterRollbackCallbacks() LIFO order!
                foreach (array_reverse($rbCallbacks) as $cb) {
                    $cb();
                }

                throw $e;
            }
        });

        $rbRepo = $this->createMock(RDBRepository::class);
        $makeRbSb = function () use ($p1Rb, $p2RbLive): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturn($sb);
            $sb->method('order')->willReturn($sb);
            $sb->method('forUpdate')->willReturn($sb);
            $sb->method('where')->willReturn($sb);
            $sb->method('find')->willReturn(new EntityCollection([$p1Rb, $p2RbLive], Pipeline::ENTITY_TYPE));
            $sb->method('findOne')->willReturn($p1Rb);

            return $sb;
        };
        $rbRepo->method('select')->willReturnCallback(static fn (): RDBSelectBuilder => $makeRbSb());
        $rbRepo->method('where')->willReturnCallback(static fn (): RDBSelectBuilder => $makeRbSb());
        $rbRepo->method('clone')->willReturnCallback(static fn (): RDBSelectBuilder => $makeRbSb());

        $saveRbCount = 0;
        $emRb = $this->createMock(EntityManager::class);
        $emRb->method('getTransactionManager')->willReturn($tmRb);
        $emRb->method('getRDBRepositoryByClass')->willReturn($rbRepo);
        $emRb->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$saveRbCount, &$rbCallbacks): void {
            $saveRbCount++;
            if ($saveRbCount === 1 && $e instanceof \Espo\ORM\BaseEntity) {
                // Simulate RDBRepository::saveInternal() capturing mid-swap S2 (order=1, fetched=2)!
                $s2 = $e->captureSaveState();
                $rbCallbacks[] = static fn () => $e->restoreSaveState($s2);

                return;
            }

            throw new RuntimeException('save another failed');
        });

        $moveRbSvc = new PipelineMoveService($emRb, $sbFactory, $cacheClearer);
        $threwRb = false;
        try {
            $moveRbSvc->move($pRollback, PipelineMoveService::TYPE_UP, SearchParams::create());
        } catch (RuntimeException) {
            $threwRb = true;
        }
        $this->assertTrue($threwRb);
        $this->assertSame(1, $pRollback->get(Pipeline::FIELD_ORDER));
        $this->assertSame(1, $pRollback->getFetched(Pipeline::FIELD_ORDER), '#141 R2 Blocker: LIFO afterRollbackCallback must restore S0 fetched order=1 (not mid-swap S2 fetched=2).');
        $this->assertFalse($pRollback->isAttributeChanged(Pipeline::FIELD_ORDER));
    }

    public function testDataPrivacyErasorMaterializesEmailAttachmentsCollectionOnce(): void
    {
        $makeAttachment = static function (string $id): Attachment {
            $a = new Attachment(Attachment::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'role' => ['type' => AttributeType::VARCHAR],
                    'isBeingUploaded' => ['type' => AttributeType::BOOL],
                    'parentType' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'field' => ['type' => AttributeType::VARCHAR],
                ],
            ]);
            $a->set([
                'id' => $id,
                'role' => Attachment::ROLE_ATTACHMENT,
                'isBeingUploaded' => false,
                'parentType' => Email::ENTITY_TYPE,
                'parentId' => 'em-1',
                'field' => 'attachments',
            ]);
            $a->setAsFetched();

            return $a;
        };

        $att1 = $makeAttachment('att-1');
        $att2 = $makeAttachment('att-2');
        $rewindCount = 0;

        $singlePassCollection = new class ([$att1, $att2], Attachment::ENTITY_TYPE, $rewindCount) extends EntityCollection {
            private int $rewindRef;

            /** @param Entity[] $data */
            public function __construct(array $data, string $entityType, int &$rewindCount)
            {
                parent::__construct($data, $entityType);
                $this->rewindRef = &$rewindCount;
            }

            public function rewind(): void
            {
                $this->rewindRef++;
                parent::rewind();
            }
        };

        $email = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'attachmentsIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
            ],
            'relations' => [
                'attachments' => ['type' => Entity::HAS_MANY, 'entity' => Attachment::ENTITY_TYPE],
            ],
        ]);
        $email->set(['id' => 'em-1']);
        $email->setAsFetched();

        $attSb = $this->createMock(RDBSelectBuilder::class);
        $attSb->method('select')->willReturn($attSb);
        $attSb->method('forUpdate')->willReturn($attSb);
        $attSb->method('where')->willReturn($attSb);
        $attSb->method('order')->willReturn($attSb);
        $attSb->method('find')->willReturn($singlePassCollection);
        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('select')->willReturn($attSb);

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('select')->willReturn($emailSb);
        $emailSb->method('forUpdate')->willReturn($emailSb);
        $emailSb->method('where')->willReturn($emailSb);
        $emailSb->method('findOne')->willReturn($email);
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($emailSb);
        $emailRepo->method('forUpdate')->willReturn($emailSb);
        $emailRepo->method('where')->willReturn($emailSb);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $emailDefs = $this->createMock(EntityDefs::class);
        $emailDefs->method('getAttributeNameList')->willReturn(['id']);
        $idAttr = $this->createMock(AttributeDefs::class);
        $idAttr->method('isNotStorable')->willReturn(false);
        $idAttr->method('getType')->willReturn(AttributeType::ID);
        $idAttr->method('getParam')->willReturn(null);
        $emailDefs->method('tryGetAttribute')->willReturn($idAttr);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($emailDefs);

        $removed = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Email::class ? $emailRepo : $attRepo
        );
        $em->method('getRDBRepository')->willReturn($emailRepo);
        $em->method('getEntityById')->willReturn($email);
        $em->method('removeEntity')->willReturnCallback(static function (Entity $e) use (&$removed): void {
            $removed[] = $e->getId();
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->willReturn(Table::LEVEL_YES);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('check')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === ['entityDefs', Email::ENTITY_TYPE, 'fields']) {
                return [
                    'attachments' => ['type' => 'attachmentMultiple', 'isPersonalData' => true],
                ];
            }
            if ($key === ['entityDefs', Email::ENTITY_TYPE, 'fields', 'attachments', 'type']) {
                return 'attachmentMultiple';
            }

            return null;
        });

        $fieldUtil = $this->createMock(\Espo\Core\Utils\FieldUtil::class);
        $fieldUtil->method('getAttributeList')->willReturn(['attachmentsIds']);

        $user = $this->createMock(User::class);
        $user->method('isAdmin')->willReturn(true);
        $user->method('isSystem')->willReturn(false);
        $user->method('getId')->willReturn('u-admin');

        $serviceContainer = $this->createMock(\Espo\Core\Record\ServiceContainer::class);
        $recordService = $this->createMock(\Espo\Core\Record\Service::class);
        $recordService->method('getEntity')->willReturn($email);
        $serviceContainer->method('get')->willReturn($recordService);

        $erasor = new Erasor(
            $serviceContainer,
            $this->createMock(\Espo\Core\FieldProcessing\EmailAddress\AccessChecker::class),
            $this->createMock(\Espo\Core\FieldProcessing\PhoneNumber\AccessChecker::class),
        );
        $erasor->setEntityManager($em);
        $erasor->setAcl($acl);
        $erasor->setMetadata($meta);
        $erasor->setFieldUtil($fieldUtil);
        $erasor->setUser($user);
        $erasor->erase(Email::ENTITY_TYPE, 'em-1', ['attachments']);

        $this->assertSame(1, $rewindCount, 'R37-F6: Email.attachments FOR UPDATE SthCollection must be iterated ONCE (materialized before removeEntity).');
        $this->assertSame(['att-1', 'att-2'], $removed);
    }
}
