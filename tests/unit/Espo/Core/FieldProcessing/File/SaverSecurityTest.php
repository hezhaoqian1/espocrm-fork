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

namespace tests\unit\Espo\Core\FieldProcessing\File;

use Espo\Core\FieldProcessing\File\Saver;
use Espo\Core\FieldProcessing\Saver\Params;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Entities\Attachment;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use PHPUnit\Framework\TestCase;

class SaverSecurityTest extends TestCase
{
    private function createDefs(string $entityType = 'Document', string $fieldName = 'file'): Defs
    {
        $relDefs = $this->createMock(RelationDefs::class);
        $relDefs->method('getType')->willReturn(Entity::BELONGS_TO);
        $relDefs->method('hasForeignEntityType')->willReturn(true);
        $relDefs->method('getForeignEntityType')->willReturn(Attachment::ENTITY_TYPE);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getRelationNameList')->willReturn([$fieldName]);
        $entityDefs->method('getRelation')->with($fieldName)->willReturn($relDefs);
        $entityDefs->method('hasAttribute')->with($fieldName . 'Id')->willReturn(true);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with($entityType)->willReturn($entityDefs);

        return $defs;
    }

    private function createAttachment(
        string $id,
        ?string $parentType = null,
        ?string $parentId = null,
        ?string $relatedType = null,
        ?string $relatedId = null,
        ?string $field = 'file',
        ?string $role = Attachment::ROLE_ATTACHMENT,
        bool $beingUploaded = false,
    ): Attachment {
        $attachment = new Attachment(Attachment::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'field' => ['type' => Entity::VARCHAR],
                'role' => ['type' => Entity::VARCHAR],
                'isBeingUploaded' => ['type' => Entity::BOOL],
            ],
        ]);
        $attachment->setMultiple([
            'id' => $id,
            'parentType' => $parentType,
            'parentId' => $parentId,
            'relatedType' => $relatedType,
            'relatedId' => $relatedId,
            'field' => $field,
            'role' => $role,
            'isBeingUploaded' => $beingUploaded,
        ]);

        return $attachment;
    }

    public function testF3ClearsDanglingMatchingParentTypeWhenBindingRelatedAttachment(): void
    {
        // UI upload sets parentType='Document', parentId=null; binding relatedType/relatedId MUST clear parentType
        // so Attachment\AccessChecker does not reject it as a cross-half-pair.
        $attachment = $this->createAttachment(
            id: 'att-ui-1',
            parentType: 'Document',
            parentId: null,
            relatedType: null,
            relatedId: null,
            field: 'file',
            role: Attachment::ROLE_ATTACHMENT,
        );

        $savedAttachment = null;
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($this->createDefs());
        $em->method('getEntityById')->with(Attachment::ENTITY_TYPE, 'att-ui-1')->willReturn($attachment);
        $em->expects($this->once())
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $e) use (&$savedAttachment): void {
                $savedAttachment = $e;
            });

        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Document');
        $entity->method('getId')->willReturn('doc-1');
        $entity->method('isNew')->willReturn(true);
        $entity->method('isAttributeChanged')->with('fileId')->willReturn(true);
        $entity->method('get')->with('fileId')->willReturn('att-ui-1');

        $saver = new Saver($em);
        $saver->process($entity, Params::create());

        $this->assertInstanceOf(Attachment::class, $savedAttachment);
        $this->assertSame('Document', $savedAttachment->getRelatedType());
        $this->assertSame('doc-1', $savedAttachment->getRelatedId());
        $this->assertNull(
            $savedAttachment->getParentType(),
            'F3: File\Saver must clear dangling parentType when binding relatedId/relatedType to avoid cross-half-pair lockout.'
        );
    }

    public function testF3RefusesToRebindUploadingWrongRoleWrongFieldForeignLinkedOrMismatchedTypeAttachments(): void
    {
        $forbiddenCases = [
            'isBeingUploaded=true' => $this->createAttachment('att-1', beingUploaded: true),
            'role=Export File' => $this->createAttachment('att-2', role: 'Export File'),
            'role=Inline Attachment' => $this->createAttachment('att-3', role: Attachment::ROLE_INLINE_ATTACHMENT),
            'mismatched field' => $this->createAttachment('att-4', field: 'otherFile'),
            'already linked to another Document via relatedId' => $this->createAttachment(
                'att-5',
                relatedType: 'Document',
                relatedId: 'doc-other',
            ),
            'already linked to another entity via parentId' => $this->createAttachment(
                'att-6',
                parentType: 'Account',
                parentId: 'acc-1',
            ),
            'unbound mismatched parentType hint (Note draft)' => $this->createAttachment(
                'att-7',
                parentType: 'Note',
                parentId: null,
            ),
            'unbound mismatched relatedType hint' => $this->createAttachment(
                'att-8',
                relatedType: 'Account',
                relatedId: null,
            ),
        ];

        foreach ($forbiddenCases as $label => $attachment) {
            $em = $this->createMock(EntityManager::class);
            $em->method('getDefs')->willReturn($this->createDefs());
            $em->method('getEntityById')->with(Attachment::ENTITY_TYPE, $attachment->getId())->willReturn($attachment);
            $em->expects($this->never())->method('saveEntity');

            $entity = $this->createMock(Entity::class);
            $entity->method('getEntityType')->willReturn('Document');
            $entity->method('getId')->willReturn('doc-1');
            $entity->method('isNew')->willReturn(true);
            $entity->method('isAttributeChanged')->with('fileId')->willReturn(true);
            $entity->method('get')->with('fileId')->willReturn($attachment->getId());

            $saver = new Saver($em);
            $saver->process($entity, Params::create());

            $this->assertNotSame(
                'doc-1',
                $attachment->getRelatedId(),
                "F3: File\\Saver must refuse to rebind attachment ({$label})."
            );
        }
    }
}
