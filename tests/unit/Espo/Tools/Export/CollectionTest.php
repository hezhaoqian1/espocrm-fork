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

namespace tests\unit\Espo\Tools\Export;

use Espo\Classes\Record\Note\OutputFilter as NoteOutputFilter;
use Espo\Classes\Record\User\OutputFilter as UserOutputFilter;
use Espo\Core\Acl;
use Espo\Core\Authentication\Logins\Hmac;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\ApiKey;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\DataLoader\Loader as EntityDataLoader;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\Tools\Export\Collection;
use Espo\Tools\Export\Processor\Params as ProcessorParams;
use Espo\Tools\Stream\NoteAccessControl;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class CollectionTest extends TestCase
{
    public function testAppliesPrepareEntityForOutputBeforeAttributeClearingWhenAccessControlEnabled(): void
    {
        $em = $this->createMock(EntityManager::class);
        $entity = new CoreEntity('Note', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
        ], $em);
        $entity->setMultiple([
            'id' => 'note-1',
            'type' => 'Update',
            'parentType' => 'Account',
            'data' => (object) ['secretField' => 'classified', 'publicField' => 'ok'],
        ]);

        $ormCollection = new EntityCollection([$entity], 'Note');
        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $recordService = $this->createMock(RecordService::class);

        $seenTypeInOutputFilter = null;
        $seenParentTypeInOutputFilter = null;

        $recordService->expects($this->once())
            ->method('prepareEntityForOutput')
            ->with($entity)
            ->willReturnCallback(
                function (Entity $e) use (&$seenTypeInOutputFilter, &$seenParentTypeInOutputFilter): void {
                    $seenTypeInOutputFilter = $e->get('type');
                    $seenParentTypeInOutputFilter = $e->get('parentType');

                    $data = $e->get('data');
                    unset($data->secretField);
                    $e->set('data', $data);
                }
            );

        // Export only 'id' and 'data'; 'type' and 'parentType' must still exist during prepareEntityForOutput
        // and be cleared afterward.
        $processorParams = new ProcessorParams('Export_Note.csv', ['id', 'data'], null);

        $exportCollection = new Collection(
            collection: $ormCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: LoaderParams::create(),
            additionalFieldsLoader: null,
            recordService: $recordService,
            processorParams: $processorParams,
        );

        $items = iterator_to_array($exportCollection);

        $this->assertCount(1, $items);
        $this->assertSame('Update', $seenTypeInOutputFilter, 'Output filter must run before attribute clearing.');
        $this->assertSame('Account', $seenParentTypeInOutputFilter);
        $this->assertFalse(property_exists($items[0]->get('data'), 'secretField'));
        $this->assertSame('ok', $items[0]->get('data')->publicField);
        $this->assertFalse($items[0]->has('type'), 'Non-exported dependency attributes must be cleared after filtering.');
        $this->assertFalse($items[0]->has('parentType'));
    }

    public function testSkipsPrepareEntityForOutputWhenAccessControlDisabled(): void
    {
        $em = $this->createMock(EntityManager::class);
        $entity = new CoreEntity('Note', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
        ], $em);
        $entity->setMultiple(['id' => 'note-2', 'data' => (object) ['secretField' => 'raw']]);

        $ormCollection = new EntityCollection([$entity], 'Note');
        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('prepareEntityForOutput');

        $processorParams = new ProcessorParams('Export_Note.csv', ['id', 'data'], null);

        $exportCollection = new Collection(
            collection: $ormCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: LoaderParams::create(),
            additionalFieldsLoader: null,
            recordService: $recordService,
            processorParams: $processorParams,
            applyAccessControl: false,
        );

        $items = iterator_to_array($exportCollection);

        $this->assertCount(1, $items);
        $this->assertSame('raw', $items[0]->get('data')->secretField);
    }

    public function testUserOutputFilterBlocksScopedAdminAndPartialListSecretKeyLeak(): void
    {
        $raw = file_get_contents('application/Espo/Resources/metadata/recordDefs/User.json');
        $this->assertIsString($raw);
        $decoded = json_decode($raw, true);
        $this->assertIsArray($decoded);
        $this->assertNotContains('authMethod', $decoded['mandatoryAttributeList'] ?? []);

        $em = $this->createMock(EntityManager::class);

        $makeApiUser = function (bool $partiallyLoaded, EntityDataLoader $loader) use ($em): User {
            $apiUser = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
            (new ReflectionMethod(BaseEntity::class, '__construct'))->invoke(
                $apiUser,
                User::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'isActive' => ['type' => Entity::BOOL],
                        'userName' => ['type' => Entity::VARCHAR],
                        'type' => ['type' => Entity::VARCHAR],
                        'authMethod' => ['type' => Entity::VARCHAR],
                        'apiKey' => ['type' => Entity::VARCHAR],
                        'secretKey' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    ],
                ],
                $em,
                null,
                null,
                $loader,
            );

            $data = [
                'id' => 'api-u1',
                'isActive' => true,
                'userName' => 'api-bot',
                'type' => User::TYPE_API,
                'apiKey' => 'ak-123',
            ];

            if (!$partiallyLoaded) {
                $data['authMethod'] = Hmac::NAME;
            }

            $apiUser->setMultiple($data);
            $apiUser->setAsFetched();

            if ($partiallyLoaded) {
                $apiUser->setAsPartiallyLoaded();
            }

            return $apiUser;
        };

        // Case 1: Full admin on partially-loaded list/autocomplete query MUST NOT reload AND MUST NOT leak secretKey.
        $spyLoader = $this->createMock(EntityDataLoader::class);
        $spyLoader->expects($this->never())->method('load');

        $partialApiUser = $makeApiUser(true, $spyLoader);
        $fullAdminAcl = $this->createMock(Acl::class);
        $fullAdminAcl->method('checkAdmin')->willReturn(true);

        $apiKeyNoCall = $this->createMock(ApiKey::class);
        $apiKeyNoCall->expects($this->never())->method('getSecretKeyForUserId');

        (new UserOutputFilter($apiKeyNoCall, $fullAdminAcl))->filter($partialApiUser);

        $this->assertFalse($partialApiUser->has('secretKey'));
        $this->assertObjectNotHasProperty('secretKey', $partialApiUser->getValueMap());

        // Case 2: OAuth2-scoped admin (isEffectiveAdmin=true, Acl::checkAdmin()=false) MUST NOT receive apiKey/secretKey.
        $fullApiUserForScopedAdmin = $makeApiUser(false, $this->createMock(EntityDataLoader::class));
        $scopedAdminAcl = $this->createMock(Acl::class);
        $scopedAdminAcl->method('checkAdmin')->willReturn(false);

        (new UserOutputFilter($apiKeyNoCall, $scopedAdminAcl))->filter($fullApiUserForScopedAdmin);

        $this->assertFalse($fullApiUserForScopedAdmin->has('apiKey'));
        $this->assertFalse($fullApiUserForScopedAdmin->has('secretKey'));

        // Case 3: Full admin on fully-loaded HMAC API user detail read STILL receives secretKey.
        $fullApiUserForAdmin = $makeApiUser(false, $this->createMock(EntityDataLoader::class));
        $apiKeyAllow = $this->createMock(ApiKey::class);
        $apiKeyAllow->expects($this->once())
            ->method('getSecretKeyForUserId')
            ->with('api-u1')
            ->willReturn('top-secret-hmac');

        (new UserOutputFilter($apiKeyAllow, $fullAdminAcl))->filter($fullApiUserForAdmin);

        $this->assertSame('top-secret-hmac', $fullApiUserForAdmin->get('secretKey'));
    }

    public function testNoteRecordDefsAndSelectDefsPreventNoteAccessControlNPlusOneReloads(): void
    {
        $recordDefsRaw = file_get_contents('application/Espo/Resources/metadata/recordDefs/Note.json');
        $this->assertIsString($recordDefsRaw);
        $recordDefs = json_decode($recordDefsRaw, true);
        $this->assertIsArray($recordDefs);

        $selectDefsRaw = file_get_contents('application/Espo/Resources/metadata/selectDefs/Note.json');
        $this->assertIsString($selectDefsRaw);
        $selectDefs = json_decode($selectDefsRaw, true);
        $this->assertIsArray($selectDefs);

        $forceSelectAll = (bool) ($recordDefs['forceSelectAllAttributes'] ?? false);
        $mandatoryAttrs = $recordDefs['mandatoryAttributeList'] ?? [];
        $dataDeps = $selectDefs['selectAttributesDependencyMap']['data'] ?? [];

        $expectedMandatory = [
            'type',
            'parentType',
            'relatedType',
            'relatedId',
            'createdById',
            'createdByName',
            'createdByGender',
            'modifiedById',
            'modifiedByName',
            'data',
        ];

        $this->assertFalse(
            $forceSelectAll,
            'recordDefs/Note.json must use mandatoryAttributeList instead of forceSelectAllAttributes so post MEDIUMTEXT blobs are not eagerly fetched on narrow queries.'
        );
        $this->assertIsArray($mandatoryAttrs);
        $this->assertNotContains('post', $mandatoryAttrs, 'post MEDIUMTEXT blob must NOT be forced into mandatoryAttributeList.');

        foreach ($expectedMandatory as $attr) {
            $this->assertContains($attr, $mandatoryAttrs, "recordDefs/Note.json mandatoryAttributeList must include '$attr'.");
        }

        foreach (array_values(array_diff($expectedMandatory, ['data'])) as $dep) {
            $this->assertContains($dep, $dataDeps, "selectDefs/Note.json data dependencies must include '$dep'.");
        }

        // Simulate a partially-loaded Note selected with ['id', 'data'] + mandatoryAttributeList (WITHOUT `post`):
        // NoteOutputFilter / NoteAccessControl must trigger ZERO EntityDataLoader::load() calls across all note types!
        $em = $this->createMock(EntityManager::class);
        $spyLoader = $this->createMock(EntityDataLoader::class);
        $spyLoader->expects($this->never())->method('load');

        $noteDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'createdByName' => ['type' => Entity::FOREIGN],
                'createdByGender' => ['type' => Entity::FOREIGN],
                'modifiedById' => ['type' => Entity::FOREIGN_ID],
                'modifiedByName' => ['type' => Entity::FOREIGN],
                'post' => ['type' => Entity::TEXT],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
        ];

        $aclManager = $this->createMock(\Espo\Core\AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getLevel')->willReturn(\Espo\Core\Acl\Table::LEVEL_ALL);

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->willReturn($aclManager);

        $user = $this->createMock(User::class);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $noteAccessControl = new NoteAccessControl($aclProvider, $this->createMock(Metadata::class));
        $filter = new NoteOutputFilter($noteAccessControl, $user);

        $selectedKeys = array_flip(array_merge(['id'], $mandatoryAttrs));

        foreach ([
            Note::TYPE_UPDATE,
            Note::TYPE_POST,
            Note::TYPE_CREATE,
            Note::TYPE_ASSIGN,
            Note::TYPE_STATUS,
            Note::TYPE_EMAIL_RECEIVED,
            Note::TYPE_EMAIL_SENT,
        ] as $noteType) {
            $note = new Note(Note::ENTITY_TYPE, $noteDefs, $em, loader: $spyLoader);

            $fullRowWithoutPost = [
                'id' => 'n-' . $noteType,
                'type' => $noteType,
                'parentType' => 'Account',
                'parentId' => 'acc-1',
                'relatedType' => $noteType === Note::TYPE_EMAIL_RECEIVED ? 'Email' : null,
                'relatedId' => null,
                'createdById' => null,
                'createdByName' => null,
                'createdByGender' => null,
                'modifiedById' => null,
                'modifiedByName' => null,
                'data' => (object) ['fields' => ['name']],
            ];

            $hydrated = array_intersect_key($fullRowWithoutPost, $selectedKeys);
            $this->assertArrayNotHasKey('post', $hydrated, 'post MEDIUMTEXT column must not be selected by mandatoryAttributeList.');
            $note->setMultiple($hydrated);
            $note->setAsFetched();
            $note->setAsPartiallyLoaded();

            $filter->filter($note);
            $this->assertTrue($note->isPartiallyLoaded(), 'Note must remain partially loaded without full reload.');
        }
    }
}
