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

namespace tests\integration\Espo\Stream;

use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Tools\Stream\RecordService;
use tests\integration\Core\BaseTestCase;

class RecordTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortal(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Test']);

        $portalUser = $this->createUser([
            'userName' => 'test',
            'portalsIds' => [$portal->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ]
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Test',
        ], [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note->setParent($case);
        $note->setType(Note::TYPE_POST);
        $em->saveEntity($note);

        $notePinned = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $notePinned->setParent($case);
        $notePinned->setType(Note::TYPE_POST);
        $notePinned->setIsPinned(true);
        $em->saveEntity($notePinned);

        $noteInternal = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $noteInternal->setParent($case);
        $noteInternal->setType(Note::TYPE_POST);
        $noteInternal->setIsInternal(true);
        $em->saveEntity($noteInternal);

        $noteInternalPinned = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $noteInternalPinned->setParent($case);
        $noteInternalPinned->setType(Note::TYPE_POST);
        $noteInternalPinned->setIsPinned(true);
        $noteInternalPinned->setIsInternal(true);
        $em->saveEntity($noteInternalPinned);

        $this->auth(
            userName: 'test',
            portalId: $portal->getId(),
        );

        $app = $this->createApplication(
            portalId: $portal->getId(),
            reuse: true,
        );

        $this->setApplication($app);

        $service = $this->getInjectableFactory()->create(RecordService::class);

        $collection = $service->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();
        $pinnedCollection = $service->getPinned(CaseObj::ENTITY_TYPE, $case->getId());

        $this->assertCount(2, $collection);
        $this->assertEquals($note->getId(), $collection[1]->getId());
        $this->assertEquals($notePinned->getId(), $collection[0]->getId());

        $this->assertCount(1, $pinnedCollection);
        $this->assertEquals($notePinned->getId(), $collection[0]->getId());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWhereDataForbidden(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('tester', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Test']);

        $this->auth(userName: 'tester');
        $this->reCreateApplication(reuse: true);

        $service = $this->getInjectableFactory()->create(RecordService::class);

        $searchParams = SearchParams::fromRaw([
            'where' => [
                [
                    'type' => 'contains',
                    'attribute' => 'data',
                    'value' => 'test',
                ],
            ],
        ]);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Not allowed 'data' attribute in where.");

        $service->find(Account::ENTITY_TYPE, $account->getId(), $searchParams);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSuperParentStreamHidesChildScopeWithStreamNoEvenWhenAllScopesReadable(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Parent Corp']);
        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Secret Deal',
            'accountId' => $account->getId(),
        ]);

        $accountNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'Visible account post',
        ]);

        $oppNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opportunity->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'post' => 'Secret opportunity stream post',
        ]);

        $oppAttachment = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'secret-opp.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $oppNote->getId(),
        ]);

        $accountUpdate = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_UPDATE,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'data' => (object) ['fields' => ['name']],
        ]);

        $oppUpdate = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_UPDATE,
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $opportunity->getId(),
            'superParentType' => Account::ENTITY_TYPE,
            'superParentId' => $account->getId(),
            'data' => (object) ['fields' => ['name']],
        ]);

        $roleDataStream = [];
        $roleDataAudit = [];

        foreach ($this->getMetadata()->get('scopes', []) as $scopeName => $scopeDefs) {
            if (!is_array($scopeDefs) || empty($scopeDefs['entity']) || empty($scopeDefs['object'])) {
                continue;
            }

            $roleDataStream[$scopeName] = [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_STREAM => $scopeName === Opportunity::ENTITY_TYPE ? Table::LEVEL_NO : Table::LEVEL_ALL,
            ];

            $roleDataAudit[$scopeName] = [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_STREAM => in_array($scopeName, [Account::ENTITY_TYPE, Opportunity::ENTITY_TYPE], true)
                    ? Table::LEVEL_NO
                    : Table::LEVEL_ALL,
            ];
        }

        $this->createUser('stream_all_read_user', [
            Role::FIELD_DATA => $roleDataStream,
        ]);

        $this->createUser('audit_no_stream_user', [
            'auditPermission' => Table::LEVEL_YES,
            Role::FIELD_DATA => $roleDataAudit,
        ]);

        // 1. User has READ=all on every object scope (so ignoreRelatedScopeList is empty)
        //    and STREAM=no on Opportunity: Account super-parent stream & attachments MUST hide Opportunity notes.
        $this->authenticate('stream_all_read_user');
        $service = $this->getInjectableFactory()->create(RecordService::class);

        $notes = $service->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())->getCollection();
        $noteIds = array_map(static fn (Note $n): string => $n->getId(), [...$notes]);

        $this->assertContains($accountNote->getId(), $noteIds);
        $this->assertNotContains(
            $oppNote->getId(),
            $noteIds,
            'Account super-parent stream must hide child Opportunity notes when Opportunity has STREAM=no.'
        );
        $this->assertNotContains(
            $oppUpdate->getId(),
            $noteIds,
            'Account super-parent stream must hide child Opportunity update notes when Opportunity has STREAM=no.'
        );

        $attachments = $service->findAttachments($account, SearchParams::create())->getCollection();
        $attachmentIds = array_map(static fn (Attachment $a): string => $a->getId(), [...$attachments]);

        $this->assertNotContains(
            $oppAttachment->getId(),
            $attachmentIds,
            'Account findAttachments() must hide attachments from child Opportunity notes when Opportunity has STREAM=no.'
        );

        // 2. Audit log user with auditPermission=yes, READ=all, Account STREAM=no, Opportunity STREAM=no:
        //    Account's own updates MUST remain visible, while child Opportunity updates MUST stay hidden.
        $this->authenticate('audit_no_stream_user');
        $auditService = $this->getInjectableFactory()->create(RecordService::class);

        $updates = $auditService->findUpdates(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())->getCollection();
        $updateIds = array_map(static fn (Note $n): string => $n->getId(), [...$updates]);

        $this->assertContains(
            $accountUpdate->getId(),
            $updateIds,
            'Audit log findUpdates() must still show target Account updates when Account has READ=all, STREAM=no, audit=yes.'
        );
        $this->assertNotContains(
            $oppUpdate->getId(),
            $updateIds,
            'Audit log findUpdates() must hide child Opportunity updates when Opportunity has STREAM=no.'
        );
    }
}
