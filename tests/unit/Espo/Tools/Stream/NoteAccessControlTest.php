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

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\AclManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\NoteHelper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class NoteAccessControlTest extends TestCase
{
    /** @var UserAclManagerProvider&MockObject */
    private UserAclManagerProvider $userAclManagerProvider;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var NoteHelper&MockObject */
    private NoteHelper $noteHelper;
    private NoteAccessControl $noteAccessControl;

    protected function setUp(): void
    {
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->noteHelper = $this->createMock(NoteHelper::class);

        $this->noteAccessControl = new NoteAccessControl(
            $this->userAclManagerProvider,
            $this->metadata,
            $this->noteHelper,
        );
    }

    public function testApplyFailsClosedOnNotAvailableForUpdateNote(): void
    {
        $user = $this->createMock(User::class);
        $savedData = null;

        $note = $this->createCloningNote(
            Note::TYPE_UPDATE,
            'Opportunity',
            (object) [
                'fields' => ['stage', 'contacts'],
                'attributes' => (object) [
                    'was' => (object) ['stage' => 'Prospecting', 'contactsNames' => (object) ['c1' => 'Secret']],
                    'became' => (object) ['stage' => 'Closed Won', 'contactsNames' => (object) ['c1' => 'Secret']],
                ],
                'value' => 'Closed Won',
            ],
            $savedData,
        );

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable('No active portal.'));

        $this->noteHelper->expects($this->never())->method('prepare');
        $this->noteHelper->expects($this->never())->method('prepareCollection');

        $this->noteAccessControl->apply($note, $user);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertSame([], $savedData->fields);
        $this->assertEquals((object) [], $savedData->attributes->was);
        $this->assertEquals((object) [], $savedData->attributes->became);
        $this->assertFalse(property_exists($savedData, 'value'));
    }

    public function testApplyFailsClosedOnNotAvailableForCreateNote(): void
    {
        $user = $this->createMock(User::class);
        $savedData = null;

        $note = $this->createCloningNote(
            Note::TYPE_CREATE,
            'Case',
            (object) [
                'statusField' => 'status',
                'statusValue' => 'New',
                'statusStyle' => 'primary',
            ],
            $savedData,
        );

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable('No active portal.'));

        $this->noteAccessControl->apply($note, $user);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertNull($savedData->statusValue);
        $this->assertNull($savedData->statusStyle);
    }

    public function testApplyHandlesMalformedFieldsAndAttributesWithoutCrashing(): void
    {
        $user = $this->createMock(User::class);
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn(['secretField']);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['secretField']);
        $aclManager->method('checkField')->willReturn(true);

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($user)
            ->willReturn($aclManager);

        $this->metadata->method('get')->willReturn(null);

        $saved1 = null;
        $note1 = $this->createCloningNote(
            Note::TYPE_UPDATE,
            'Opportunity',
            (object) [
                'fields' => 'not-an-array',
                'attributes' => 'not-an-object',
            ],
            $saved1,
        );

        $saved2 = null;
        $note2 = $this->createCloningNote(
            Note::TYPE_UPDATE,
            'Opportunity',
            (object) [
                'fields' => ['name', ['nested'], 123, 'secretField'],
                'attributes' => (object) [
                    'was' => 'bad-was',
                    'became' => (object) ['name' => 'Deal', 'secretField' => 'Leaked'],
                ],
            ],
            $saved2,
        );

        $this->noteHelper->expects($this->once())
            ->method('prepareCollection')
            ->with([$note1, $note2], $user);

        $this->noteAccessControl->applyCollection([$note1, $note2], $user);

        $this->assertInstanceOf(stdClass::class, $saved1);
        $this->assertSame([], $saved1->fields);
        $this->assertEquals((object) [], $saved1->attributes->was);
        $this->assertEquals((object) [], $saved1->attributes->became);

        $this->assertInstanceOf(stdClass::class, $saved2);
        $this->assertSame(['name'], $saved2->fields);
        $this->assertEquals((object) [], $saved2->attributes->was);
        $this->assertEquals((object) ['name' => 'Deal'], $saved2->attributes->became);
    }

    private function createCloningNote(
        string $type,
        ?string $parentType,
        stdClass $initialData,
        ?stdClass &$savedData,
    ): Note {
        $currentData = $initialData;

        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getData')->willReturnCallback(
            static function () use (&$currentData): stdClass {
                /** @var stdClass */
                return unserialize(serialize($currentData));
            }
        );
        $note->method('setData')->willReturnCallback(
            static function (mixed $data) use (&$currentData, &$savedData, $note): Note {
                $cloned = unserialize(serialize($data));
                $currentData = $cloned;
                $savedData = $cloned;

                return $note;
            }
        );

        return $note;
    }
}
