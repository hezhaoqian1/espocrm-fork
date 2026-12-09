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

namespace tests\integration\Espo\ORM;

use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\OAuthAccount;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\ORM\BaseEntity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Type\AttributeType;
use tests\integration\Core\BaseTestCase;

class PartiallyLoadedEntityTest extends BaseTestCase
{
    private const string DESCRIPTION = 'Original description';
    private const string WEBSITE = 'https://original.example.com';
    private const string SIC_CODE = '1234';

    public function testEnsureFullyLoaded(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        $this->assertTrue($account->isPartiallyLoaded());

        $account->ensureFullyLoaded();

        $this->assertFalse($account->isPartiallyLoaded());
    }

    /**
     * @noinspection PhpConditionAlreadyCheckedInspection
     */
    public function testLeadedAfterRefresh(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        $this->assertTrue($account->isPartiallyLoaded());

        $this->getEntityManager()->refreshEntity($account);

        $this->assertFalse($account->isPartiallyLoaded());
    }

    public function testGetUnloadedAttributeTriggersLoad(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        $this->assertEquals(self::DESCRIPTION, $account->getDescription());
        $this->assertTrue($account->has('website'));
        $this->assertEquals(self::WEBSITE, $account->get('website'));
    }

    public function testGetValueMapDoesNotTriggerLoad(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        $valueMap = get_object_vars($account->getValueMap());

        $this->assertArrayNotHasKey('description', $valueMap);
        $this->assertArrayHasKey('name', $valueMap);

        // If getValueMap had loaded the entity, the old value would be returned below.
        $this->updateDescriptionDirectly($id, 'Changed behind the entity');

        $this->assertEquals('Changed behind the entity', $account->get('description'));
    }

    public function testClearedAttributeIsNotLoadedOnGet(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        $account->clear('description');

        $this->assertFalse($account->has('description'));
        $this->assertNull($account->get('description'));
    }

    public function testClearedAttributesSurviveLoadTriggeredByAnotherAttribute(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        $account->clear('description');
        $account->clear('website');

        // Triggers the full load.
        $this->assertEquals(self::SIC_CODE, $account->get('sicCode'));

        $this->assertFalse($account->has('description'));
        $this->assertFalse($account->has('website'));

        $valueMap = get_object_vars($account->getValueMap());

        $this->assertArrayNotHasKey('description', $valueMap);
        $this->assertArrayNotHasKey('website', $valueMap);
    }

    public function testClearedAttributesSurviveLoadTriggeredFromFetched(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        // Simulates field-level ACL clearing before output.
        $account->clear('description');
        $account->clear('website');

        // Triggers the full load via the fetched side.
        $this->assertEquals(self::SIC_CODE, $account->getFetched('sicCode'));

        $this->assertFalse($account->has('description'));
        $this->assertFalse($account->has('website'));

        // Fetched values of cleared attributes are still the real DB values.
        $this->assertEquals(self::DESCRIPTION, $account->getFetched('description'));
        $this->assertTrue($account->hasFetched('website'));
    }

    public function testValueSetAfterClearSurvivesLoad(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        $account->clear('description');
        $account->set('description', 'New description');

        // Fetched value is unknown, so this triggers the full load.
        $this->assertEquals(self::DESCRIPTION, $account->getFetched('description'));

        $this->assertEquals('New description', $account->get('description'));
        $this->assertTrue($account->isAttributeChanged('description'));
    }

    public function testSetUnloadedAttributeComparesWithDbValue(): void
    {
        $id = $this->createAccount();

        $account = $this->fetchPartial($id);
        $account->set('description', self::DESCRIPTION);

        $this->assertFalse($account->isAttributeChanged('description'));

        $account = $this->fetchPartial($id);
        $account->set('description', 'Different');

        $this->assertTrue($account->isAttributeChanged('description'));
    }

    public function testSavePartialDoesNotOverwriteUnloadedAttributes(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        $account->set('name', 'Renamed');

        $this->getEntityManager()->saveEntity($account);

        $reloaded = $this->getEntityManager()->getEntityById(Account::ENTITY_TYPE, $id);

        $this->assertNotNull($reloaded);
        $this->assertEquals('Renamed', $reloaded->get('name'));
        $this->assertEquals(self::DESCRIPTION, $reloaded->get('description'));
        $this->assertEquals(self::WEBSITE, $reloaded->get('website'));
    }

    public function testSavePartialDoesNotWriteClearedAttributes(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        $account->clear('description');
        $account->set('name', 'Renamed');

        $this->getEntityManager()->saveEntity($account);

        $reloaded = $this->getEntityManager()->getEntityById(Account::ENTITY_TYPE, $id);

        $this->assertNotNull($reloaded);
        $this->assertEquals(self::DESCRIPTION, $reloaded->get('description'));
    }

    public function testSavePartialUnfetchedStorablePreservesFetchedAndKeepDirty(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);

        $account->set('description', 'Updated via partial load');

        $this->getEntityManager()->saveEntity($account, [SaveOption::KEEP_DIRTY => true]);

        $this->assertTrue(
            $account->isAttributeChanged('description'),
            'QA 05:56 HIGH-1: Partial-load save with KEEP_DIRTY must preserve isAttributeChanged(description) === true.'
        );
        $this->assertSame(
            self::DESCRIPTION,
            $account->getFetched('description'),
            'QA 05:56 HIGH-1: Partial-load save must preserve pre-UPDATE getFetched(description).'
        );

        $reloaded = $this->getEntityManager()->getEntityById(Account::ENTITY_TYPE, $id);
        $this->assertNotNull($reloaded);
        $this->assertSame('Updated via partial load', $reloaded->get('description'));
    }

    public function testSavePartialUnfetchedStatusCreatesStreamNoteAndAuditedForeignPreservesOldName(): void
    {
        $acc1 = $this->getEntityManager()->createEntity(Account::ENTITY_TYPE, ['name' => 'Old Audited Account']);
        $acc2 = $this->getEntityManager()->createEntity(Account::ENTITY_TYPE, ['name' => 'New Audited Account']);

        $case = $this->getEntityManager()->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Partial Case',
            'status' => 'New',
            'priority' => 'Normal',
            'accountId' => $acc1->getId(),
        ]);

        // 1. Partial Case (select only id + name) changing unfetched audited status & priority -> Stream Update Note MUST record both!
        $partialCase = $this->getEntityManager()
            ->getRDBRepositoryByClass(CaseObj::class)
            ->select([Attribute::ID, Field::NAME])
            ->where([Attribute::ID => $case->getId()])
            ->findOne();
        $this->assertInstanceOf(BaseEntity::class, $partialCase);
        $partialCase->setAsPartiallyLoaded();
        $partialCase->set('status', 'Assigned');
        $partialCase->set('priority', 'High');

        $this->getEntityManager()->saveEntity($partialCase);

        $statusNote = $this->getEntityManager()
            ->getRDBRepositoryByClass(Note::class)
            ->where([
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => $case->getId(),
                'type' => Note::TYPE_UPDATE,
            ])
            ->order('number', 'DESC')
            ->findOne();
        $this->assertNotNull($statusNote, 'QA 05:56 HIGH-1: Updating unfetched status/priority on partial-load Case must trigger Stream Update Note.');
        $this->assertSame('Assigned', $statusNote->getData()?->value ?? null);
        $this->assertSame('Normal', $statusNote->getData()?->attributes?->was?->priority ?? null, 'QA 05:56 HIGH-1: Stream Update Note must record pre-UPDATE priority in was.priority.');
        $this->assertSame('High', $statusNote->getData()?->attributes?->became?->priority ?? null);

        // 2. Own-table complete Case changing audited belongsTo accountId -> Stream Update Note must record was.accountName === 'Old Audited Account'!
        $ownAttrs = [];
        $caseDefs = $this->getEntityManager()->getDefs()->getEntity(CaseObj::ENTITY_TYPE);
        foreach ($caseDefs->getAttributeNameList() as $attr) {
            $attrDefs = $caseDefs->getAttribute($attr);
            if (
                $attrDefs->isNotStorable() ||
                $attrDefs->getType() === AttributeType::FOREIGN ||
                $attrDefs->getParam('select') !== null
            ) {
                continue;
            }
            $source = $attrDefs->getParam('source');
            if (is_string($source) && $source !== '' && $source !== 'db') {
                continue;
            }
            $ownAttrs[] = $attr;
        }

        $ownCompleteCase = $this->getEntityManager()
            ->getRDBRepositoryByClass(CaseObj::class)
            ->select($ownAttrs)
            ->where([Attribute::ID => $case->getId()])
            ->findOne();
        $this->assertInstanceOf(BaseEntity::class, $ownCompleteCase);
        $ownCompleteCase->setAsPartiallyLoaded();
        $ownCompleteCase->set('accountId', $acc2->getId());
        $ownCompleteCase->set('accountName', 'New Audited Account');

        $this->getEntityManager()->saveEntity($ownCompleteCase);

        $updateNote = $this->getEntityManager()
            ->getRDBRepositoryByClass(Note::class)
            ->where([
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => $case->getId(),
                'type' => Note::TYPE_UPDATE,
            ])
            ->order('number', 'DESC')
            ->findOne();
        $this->assertNotNull($updateNote, 'Updating audited accountId on own-table complete Case must create Stream Update Note.');
        $this->assertSame('Old Audited Account', $updateNote->getData()?->attributes?->was?->accountName ?? null, 'Audited belongsTo FK change must preserve pre-UPDATE accountName in Stream was.*.');
        $this->assertSame('New Audited Account', $updateNote->getData()?->attributes?->became?->accountName ?? null);
    }

    public function testRemovePartialAttachmentPreservesStorageMetadata(): void
    {
        $att = $this->getEntityManager()->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'partial-del.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'storage' => 'EspoUploadDir',
            'sourceId' => 'src-partial-1',
            'contents' => 'hello partial remove',
        ]);

        $partialAtt = $this->getEntityManager()
            ->getRDBRepositoryByClass(Attachment::class)
            ->select([Attribute::ID])
            ->where([Attribute::ID => $att->getId()])
            ->findOne();
        $this->assertInstanceOf(BaseEntity::class, $partialAtt);
        $partialAtt->setAsPartiallyLoaded();

        $this->getEntityManager()->removeEntity($partialAtt);

        $this->assertSame('src-partial-1', $partialAtt->get('sourceId'), 'QA 05:56 HIGH-2: Partial-load Attachment remove must preserve sourceId.');
        $this->assertSame('EspoUploadDir', $partialAtt->get('storage'), 'QA 05:56 HIGH-2: Partial-load Attachment remove must preserve storage.');
        $this->assertSame('text/plain', $partialAtt->get('type'), 'QA 05:56 HIGH-2: Partial-load Attachment remove must preserve type.');
    }

    public function testPartialLoadSavePreservesZeroRdbLoaderOnSkipHooksAndOwnTableComplete(): void
    {
        $id = $this->createAccount();
        $account = $this->fetchPartial($id);
        $account->set('name', 'SkipHooks Rename');

        $this->getEntityManager()->saveEntity($account, [SaveOption::SKIP_HOOKS => true]);
        $this->assertTrue($account->isPartiallyLoaded(), '#143 hot path: Plain Database SKIP_HOOKS save must not force RDBLoader::load().');

        $oauth = $this->getEntityManager()->createEntity(OAuthAccount::ENTITY_TYPE, [
            'name' => 'HotPath OAuth',
            'isActive' => true,
        ]);
        $ownAttrs = [];
        $oauthDefs = $this->getEntityManager()->getDefs()->getEntity(OAuthAccount::ENTITY_TYPE);
        foreach ($oauthDefs->getAttributeNameList() as $attr) {
            $attrDefs = $oauthDefs->getAttribute($attr);
            if (
                $attrDefs->isNotStorable() ||
                $attrDefs->getType() === AttributeType::FOREIGN ||
                $attrDefs->getParam('select') !== null
            ) {
                continue;
            }
            $source = $attrDefs->getParam('source');
            if (is_string($source) && $source !== '' && $source !== 'db') {
                continue;
            }
            $ownAttrs[] = $attr;
        }
        $partialOauth = $this->getEntityManager()
            ->getRDBRepositoryByClass(OAuthAccount::class)
            ->select($ownAttrs)
            ->where([Attribute::ID => $oauth->getId()])
            ->findOne();
        $this->assertInstanceOf(BaseEntity::class, $partialOauth);
        $partialOauth->setAsPartiallyLoaded();
        $partialOauth->set('name', 'HotPath OAuth Updated');

        $this->getEntityManager()->saveEntity($partialOauth);
        $this->assertTrue($partialOauth->isPartiallyLoaded(), '#143 hot path: Own-table complete OAuthAccount save must not force RDBLoader::load().');
    }

    private function createAccount(): string
    {
        $account = $this->getEntityManager()->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Test',
            'description' => self::DESCRIPTION,
            'website' => self::WEBSITE,
            'sicCode' => self::SIC_CODE,
        ]);

        return $account->getId();
    }

    private function fetchPartial(string $id): Account
    {
        $account = $this->getEntityManager()
            ->getRDBRepositoryByClass(Account::class)
            ->select([Attribute::ID, Field::NAME])
            ->where([Attribute::ID => $id])
            ->findOne();

        $this->assertInstanceOf(BaseEntity::class, $account);

        // Remove once the mapper marks entities fetched with a select as partially loaded.
        $account->setAsPartiallyLoaded();

        return $account;
    }

    /**
     * @noinspection PhpSameParameterValueInspection
     */
    private function updateDescriptionDirectly(string $id, string $description): void
    {
        $query = $this->getEntityManager()
            ->getQueryBuilder()
            ->update()
            ->in(Account::ENTITY_TYPE)
            ->set(['description' => $description])
            ->where([Attribute::ID => $id])
            ->build();

        $this->getEntityManager()->getQueryExecutor()->execute($query);
    }
}

