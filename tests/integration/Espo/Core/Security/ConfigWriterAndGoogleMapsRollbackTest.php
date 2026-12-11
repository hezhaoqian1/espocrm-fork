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

namespace tests\integration\Espo\Core\Security;

use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Entities\Integration;
use Espo\ORM\Name\Attribute;
use RuntimeException;

class ConfigWriterAndGoogleMapsRollbackTest extends \tests\integration\Core\BaseTestCase
{
    #[\integration\Core\NoTransaction]
    public function testGoogleMapsHookAndConfigWriterLockLifecycle(): void
    {
        $em = $this->getEntityManager();
        $config = $this->getContainer()->getByClass(Config::class);
        $configWriter = $this->getInjectableFactory()->create(ConfigWriter::class);

        $origApiKey = $config->get('googleMapsApiKey');
        $origMapId = $config->get('googleMapsMapId');

        // Use where()->findOne() because Repositories\Integration::getById() returns a synthetic new entity when absent.
        $existingGm = $em->getRDBRepositoryByClass(Integration::class)
            ->where([Attribute::ID => 'GoogleMaps'])
            ->findOne();
        $existedBefore = $existingGm !== null && !$existingGm->isNew();
        $origGmEnabled = $existedBefore ? (bool) $existingGm->get('enabled') : false;
        $origGmData = $existedBefore ? clone $existingGm->getData() : null;

        $loadOrCreateGoogleMaps = static function () use ($em): Integration {
            $gm = $em->getRDBRepositoryByClass(Integration::class)
                ->where([Attribute::ID => 'GoogleMaps'])
                ->findOne();

            if ($gm !== null && !$gm->isNew()) {
                return $gm;
            }

            /** @var Integration $fresh */
            $fresh = $em->getNewEntity(Integration::ENTITY_TYPE);
            $fresh->set(Attribute::ID, 'GoogleMaps');

            return $fresh;
        };

        try {
            // 1. Mid-TX non-leak + outer rollback must NOT write apiKey/mapId into config.php.
            $rolledBack = false;
            try {
                $em->getTransactionManager()->run(function () use ($em, $config, $loadOrCreateGoogleMaps, $origApiKey): void {
                    $gm = $loadOrCreateGoogleMaps();
                    $gm->set([
                        'enabled' => true,
                        'apiKey' => 'ROLLED_BACK_GMAPS_KEY',
                        'mapId' => 'ROLLED_BACK_GMAPS_MAP',
                    ]);
                    $em->saveEntity($gm);

                    // Mid-transaction check: config.php must still reflect pre-TX value before commit.
                    $config->update();
                    $this->assertSame(
                        $origApiKey,
                        $config->get('googleMapsApiKey'),
                        'QA 03:24 MED-5: GoogleMaps hook must NOT write config.php mid-transaction before commit.'
                    );

                    throw new RuntimeException('Force outer rollback');
                });
            } catch (RuntimeException) {
                $rolledBack = true;
            }
            $this->assertTrue($rolledBack);

            $config->update();
            $this->assertSame($origApiKey, $config->get('googleMapsApiKey'));
            $this->assertSame($origMapId, $config->get('googleMapsMapId'));

            // 2. Positive control: committed save syncs apiKey/mapId to config.php.
            $em->getTransactionManager()->run(static function () use ($em, $loadOrCreateGoogleMaps): void {
                $gm = $loadOrCreateGoogleMaps();
                $gm->set([
                    'enabled' => true,
                    'apiKey' => 'COMMITTED_GMAPS_KEY',
                    'mapId' => 'COMMITTED_GMAPS_MAP',
                ]);
                $em->saveEntity($gm);
            });

            $config->update();
            $this->assertSame('COMMITTED_GMAPS_KEY', $config->get('googleMapsApiKey'));
            $this->assertSame('COMMITTED_GMAPS_MAP', $config->get('googleMapsMapId'));

            // 3. Rolled-back update over an existing committed key AND inner savepoint rollback inside committed outer TX.
            $em->getTransactionManager()->run(function () use ($em, $loadOrCreateGoogleMaps): void {
                try {
                    $em->getTransactionManager()->run(static function () use ($em, $loadOrCreateGoogleMaps): void {
                        $gm = $loadOrCreateGoogleMaps();
                        $gm->set([
                            'enabled' => true,
                            'apiKey' => 'SAVEPOINT_ROLLED_BACK_KEY',
                            'mapId' => 'SAVEPOINT_ROLLED_BACK_MAP',
                        ]);
                        $em->saveEntity($gm);

                        throw new RuntimeException('Abort inner savepoint');
                    });
                } catch (RuntimeException) {}
            });
            $config->update();
            $this->assertSame(
                'COMMITTED_GMAPS_KEY',
                $config->get('googleMapsApiKey'),
                'QA 03:24 MED-5: Rolled-back inner savepoint must NOT overwrite committed googleMapsApiKey.'
            );

            // 4. Disabling GoogleMaps commits null back to config.php.
            $em->getTransactionManager()->run(static function () use ($em, $loadOrCreateGoogleMaps): void {
                $gm = $loadOrCreateGoogleMaps();
                $gm->set(['enabled' => false]);
                $em->saveEntity($gm);
            });
            $config->update();
            $this->assertNull($config->get('googleMapsApiKey'));
            $this->assertNull($config->get('googleMapsMapId'));

            // 5. Re-enable, verify rolled-back remove preserves key, and committed afterRemove() clears config.php to null.
            $em->getTransactionManager()->run(static function () use ($em, $loadOrCreateGoogleMaps): void {
                $gm = $loadOrCreateGoogleMaps();
                $gm->set([
                    'enabled' => true,
                    'apiKey' => 'TO_BE_REMOVED_KEY',
                    'mapId' => 'TO_BE_REMOVED_MAP',
                ]);
                $em->saveEntity($gm);
            });
            $config->update();
            $this->assertSame('TO_BE_REMOVED_KEY', $config->get('googleMapsApiKey'));

            try {
                $em->getTransactionManager()->run(static function () use ($em, $loadOrCreateGoogleMaps): void {
                    $em->removeEntity($loadOrCreateGoogleMaps());

                    throw new RuntimeException('Abort remove');
                });
            } catch (RuntimeException) {}
            $config->update();
            $this->assertSame('TO_BE_REMOVED_KEY', $config->get('googleMapsApiKey'));

            $em->getTransactionManager()->run(static function () use ($em, $loadOrCreateGoogleMaps): void {
                $em->removeEntity($loadOrCreateGoogleMaps());
            });
            $config->update();
            $this->assertNull(
                $config->get('googleMapsApiKey'),
                'QA 03:24 MED-5: Committed GoogleMaps soft-delete (afterRemove) must clear googleMapsApiKey.'
            );
            $this->assertNull($config->get('googleMapsMapId'));

            // 6. Real ConfigWriter lockfile location (outside data/cache), exclusive LOCK_EX probe,
            //    re-entrancy, and lock/depth release on outer & caught inner exceptions.
            $lockDir = realpath(dirname($config->getConfigPath())) ?: dirname($config->getConfigPath());
            $lockPath = $lockDir . DIRECTORY_SEPARATOR . '.config-writer.lock';

            $probeLockAcquiredInside = null;
            $probeLockAcquiredAfterInnerException = null;
            $nestedRan = $configWriter->runWithLock(function () use (
                $configWriter,
                $lockDir,
                $lockPath,
                &$probeLockAcquiredInside,
                &$probeLockAcquiredAfterInnerException,
            ): bool {
                $this->assertFileExists($lockPath);
                $this->assertNotSame('cache', strtolower(basename($lockDir)));

                // Second independent file descriptor must fail non-blocking LOCK_EX while lock is held.
                $probe = fopen($lockPath, 'c');
                $this->assertNotFalse($probe);
                try {
                    $probeLockAcquiredInside = flock($probe, LOCK_EX | LOCK_NB);
                    if ($probeLockAcquiredInside) {
                        flock($probe, LOCK_UN);
                    }
                } finally {
                    fclose($probe);
                }

                // Caught inner re-entrant exception must keep outer lock intact and balance depth.
                try {
                    $configWriter->runWithLock(static function (): void {
                        throw new RuntimeException('Inner re-entrant error');
                    });
                } catch (RuntimeException) {}

                $probe2 = fopen($lockPath, 'c');
                $this->assertNotFalse($probe2);
                try {
                    $probeLockAcquiredAfterInnerException = flock($probe2, LOCK_EX | LOCK_NB);
                    if ($probeLockAcquiredAfterInnerException) {
                        flock($probe2, LOCK_UN);
                    }
                } finally {
                    fclose($probe2);
                }

                return true;
            });
            $this->assertTrue($nestedRan);
            $this->assertFalse(
                $probeLockAcquiredInside,
                'QA 03:24 MED-5: ConfigWriter::runWithLock() must hold an active cross-handle LOCK_EX.'
            );
            $this->assertFalse(
                $probeLockAcquiredAfterInnerException,
                'QA 03:24 MED-5: Caught inner re-entrant exception must NOT release outer LOCK_EX.'
            );

            // Outer exception must also cleanly release the lock.
            $outerThrew = false;
            try {
                $configWriter->runWithLock(static function (): void {
                    throw new RuntimeException('Outer lock error');
                });
            } catch (RuntimeException) {
                $outerThrew = true;
            }
            $this->assertTrue($outerThrew);

            // After release, an independent probe handle must immediately acquire LOCK_EX | LOCK_NB.
            $probeAfter = fopen($lockPath, 'c');
            $this->assertNotFalse($probeAfter);
            try {
                $acquiredAfter = flock($probeAfter, LOCK_EX | LOCK_NB);
                $this->assertTrue(
                    $acquiredAfter,
                    'QA 03:24 MED-5: ConfigWriter lock must be cleanly released after return and exception.'
                );
                if ($acquiredAfter) {
                    flock($probeAfter, LOCK_UN);
                }
            } finally {
                fclose($probeAfter);
            }
        } finally {
            $gmRow = $em->getRDBRepositoryByClass(Integration::class)
                ->clone(
                    $em->getQueryBuilder()
                        ->select()
                        ->from(Integration::ENTITY_TYPE)
                        ->where([Attribute::ID => 'GoogleMaps'])
                        ->withDeleted()
                        ->build()
                )
                ->findOne();

            if (!$existedBefore) {
                if ($gmRow !== null) {
                    $em->getRDBRepositoryByClass(Integration::class)->deleteFromDb('GoogleMaps');
                }
            } else if ($gmRow !== null) {
                $em->getQueryExecutor()->execute(
                    $em->getQueryBuilder()
                        ->update()
                        ->in(Integration::ENTITY_TYPE)
                        ->set([Attribute::DELETED => false])
                        ->where([Attribute::ID => 'GoogleMaps'])
                        ->build()
                );
                $gmRestore = $em->getRDBRepositoryByClass(Integration::class)
                    ->where([Attribute::ID => 'GoogleMaps'])
                    ->findOne();
                if ($gmRestore !== null) {
                    $gmRestore->set('enabled', $origGmEnabled);
                    $gmRestore->set('data', $origGmData);
                    $em->saveEntity($gmRestore);
                }
            }

            $configWriter->runWithLock(static function () use ($configWriter, $origApiKey, $origMapId): void {
                $configWriter->set('googleMapsApiKey', $origApiKey);
                $configWriter->set('googleMapsMapId', $origMapId);
                $configWriter->save();
            });
        }
    }
}
