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

namespace tests\unit\Espo\Entities;

use Espo\Core\Repositories\Database;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use PHPUnit\Framework\TestCase;

class EmailTest extends TestCase
{
    /** @var Email */
    private $email;

    /** @var RDBRepository */
    private $attachmentRepository;

    // TODO defs test helper
    protected $defs = [
    'attributes' =>
    [
      'id' =>
      [
        'type' => 'id',
        'dbType' => 'varchar',
        'len' => '24',
      ],
      'name' =>
      [
        'type' => 'varchar',
        'len' => 255,
      ],
      'isSystem' =>
      [
        'type' => 'bool',
      ],
      'subject' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
        'len' => 255,
      ],
      'fromName' =>
      [
        'type' => 'varchar',
        'len' => 255,
      ],
      'from' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
        'len' => 255,
      ],
      'to' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
        'len' => 255,
      ],
      'cc' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
        'len' => 255,
      ],
      'bcc' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
        'len' => 255,
      ],
      'replyTo' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
        'len' => 255,
      ],
      'emailAddress' =>
      [
        'type' => 'base',
        'notStorable' => true,
      ],
      'bodyPlain' =>
      [
        'type' => 'text',
      ],
      'body' =>
      [
        'type' => 'text',
      ],
      'isHtml' =>
      [
        'type' => 'bool',
        'default' => true,
      ],
      'status' =>
      [
        'type' => 'varchar',
        'default' => 'Archived',
        'len' => 255,
      ],
      'parent' =>
      [
        'type' => 'linkParent',
        'notStorable' => true,
      ],
      'dateSent' =>
      [
        'type' => 'datetime',
        'notNull' => false,
      ],
      'createdAt' =>
      [
        'type' => 'datetime',
        'notNull' => false,
      ],
      'modifiedAt' =>
      [
        'type' => 'datetime',
        'notNull' => false,
      ],
      'deleted' =>
      [
        'type' => 'bool',
        'default' => false,
      ],
      'bccEmailAddressesIds' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
      'bccEmailAddressesNames' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
      'ccEmailAddressesIds' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
      'ccEmailAddressesNames' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
      'toEmailAddressesIds' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
      'toEmailAddressesNames' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
      'fromEmailAddressName' =>
      [
        'type' => 'foreign',
        'relation' => 'fromEmailAddress',
        'foreign' => 'name',
      ],
      'fromEmailAddressId' =>
      [
        'type' => 'foreignId',
        'index' => true,
        'dbType' => 'varchar',
        'len' => '24',
        'notNull' => false,
      ],
      'attachmentsIds' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
      'attachmentsNames' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
      'assignedUserName' =>
      [
        'type' => 'foreign',
        'relation' => 'assignedUser',
        'foreign' =>
        [
          0 => 'firstName',
          1 => ' ',
          2 => 'lastName',
        ],
      ],
      'assignedUserId' =>
      [
        'type' => 'foreignId',
        'index' => true,
        'dbType' => 'varchar',
        'len' => '24',
        'notNull' => false,
      ],
      'modifiedByName' =>
      [
        'type' => 'foreign',
        'relation' => 'modifiedBy',
        'foreign' =>
        [
          0 => 'firstName',
          1 => ' ',
          2 => 'lastName',
        ],
      ],
      'modifiedById' =>
      [
        'type' => 'foreignId',
        'index' => true,
        'dbType' => 'varchar',
        'len' => '24',
        'notNull' => false,
      ],
      'createdByName' =>
      [
        'type' => 'foreign',
        'relation' => 'createdBy',
        'foreign' =>
        [
          0 => 'firstName',
          1 => ' ',
          2 => 'lastName',
        ],
      ],
      'createdById' =>
      [
        'type' => 'foreignId',
        'index' => true,
        'dbType' => 'varchar',
        'len' => '24',
        'notNull' => false,
      ],
      'parentId' =>
      [
        'type' => 'foreignId',
        'index' => 'parent',
        'dbType' => 'varchar',
        'len' => '24',
        'notNull' => false,
      ],
      'parentType' =>
      [
        'type' => 'foreignType',
        'notNull' => false,
        'index' => 'parent',
        'dbType' => 'varchar',
        'len' => 255,
      ],
      'parentName' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
      'teamsIds' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
      'teamsNames' =>
      [
        'type' => 'varchar',
        'notStorable' => true,
      ],
    ],
    'relations' =>
    [
      'bccEmailAddresses' =>
      [
        'type' => 'manyMany',
        'entity' => 'EmailAddress',
        'foreignKey' => 'id',
        'midKeys' =>
        [
          0 => 'emailId',
          1 => 'emailAddressId',
        ],
        'relationName' => 'EmailEmailAddress',
        'conditions' =>
        [
          'addressType' => 'bcc',
        ],
        'additionalColumns' =>
        [
          'addressType' =>
          [
            'type' => 'varchar',
            'len' => '4',
          ],
        ],
      ],
      'ccEmailAddresses' =>
      [
        'type' => 'manyMany',
        'entity' => 'EmailAddress',
        'foreignKey' => 'id',
        'midKeys' =>
        [
          0 => 'emailId',
          1 => 'emailAddressId',
        ],
        'relationName' => 'EmailEmailAddress',
        'conditions' =>
        [
          'addressType' => 'cc',
        ],
        'additionalColumns' =>
        [
          'addressType' =>
          [
            'type' => 'varchar',
            'len' => '4',
          ],
        ],
      ],
      'toEmailAddresses' =>
      [
        'type' => 'manyMany',
        'entity' => 'EmailAddress',
        'foreignKey' => 'id',
        'midKeys' =>
        [
          0 => 'emailId',
          1 => 'emailAddressId',
        ],
        'relationName' => 'EmailEmailAddress',
        'conditions' =>
        [
          'addressType' => 'to',
        ],
        'additionalColumns' =>
        [
          'addressType' =>
          [
            'type' => 'varchar',
            'len' => '4',
          ],
        ],
      ],
      'fromEmailAddress' =>
      [
        'type' => 'belongsTo',
        'entity' => 'EmailAddress',
        'key' => 'fromEmailAddressId',
        'foreignKey' => 'id',
      ],
      'attachments' =>
      [
        'type' => 'hasChildren',
        'entity' => 'Attachment',
        'foreignKey' => 'parentId',
        'foreignType' => 'parentType',
      ],
      'teams' =>
      [
        'type' => 'manyMany',
        'entity' => 'Team',
        'relationName' => 'entityTeam',
        'midKeys' =>
        [
          0 => 'entity_id',
          1 => 'team_id',
        ],
        'conditions' =>
        [
          'entityType' => 'Email',
        ],
        'additionalColumns' =>
        [
          'entityType' =>
          [
            'type' => 'varchar',
            'len' => 100,
          ],
        ],
      ],
      'assignedUser' =>
      [
        'type' => 'belongsTo',
        'entity' => 'User',
        'key' => 'assignedUserId',
        'foreignKey' => 'id',
      ],
      'modifiedBy' =>
      [
        'type' => 'belongsTo',
        'entity' => 'User',
        'key' => 'modifiedById',
        'foreignKey' => 'id',
      ],
      'createdBy' =>
      [
        'type' => 'belongsTo',
        'entity' => 'User',
        'key' => 'createdById',
        'foreignKey' => 'id',
      ],
    ],
    ];


    protected function setUp() : void
    {
        $entityManager = $this->createMock(EntityManager::class);

        $this->attachmentRepository = $this->createMock(RDBRepository::class);

        $entityManager
            ->expects($this->any())
            ->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Attachment::class, $this->attachmentRepository],
            ]);

        $repository = $this->createMock(Database::class);

        $entityManager
            ->expects($this->any())
            ->method('getRepository')
            ->willReturn($repository);

        $this->email = new Email(
            entityType: 'Email',
            defs: $this->defs,
            entityManager: $entityManager,
        );
    }

    public function testGetInlineAttachments(): void
    {
        $this->email
            ->setIsHtml()
            ->setBody('test <img src="?entryPoint=attachment&amp;id=Id01">');

        $this->attachmentRepository
            ->expects($this->once())
            ->method('getById')
            ->with('Id01');

        $this->email->getInlineAttachmentList();
    }

    public function testGetBodyForSending(): void
    {
        $attachment = $this->createMock(Attachment::class);

        $attachment
            ->expects($this->any())
            ->method('getId')
            ->willReturn('Id01');
        $attachment
            ->expects($this->any())
            ->method('getRole')
            ->willReturn(Attachment::ROLE_INLINE_ATTACHMENT);

        $this->attachmentRepository
            ->expects($this->once())
            ->method('getById')
            ->with('Id01')
            ->willReturn($attachment);

        $body = 'test <img src="?entryPoint=attachment&amp;id=Id01">';

        $this->email->setBody($body);
        $this->email->setIsHtml();

        $body = $this->email->getBodyForSending();

        $this->assertEquals('test <img src="cid:Id01@espo">', $body);
    }

    public function testBodyPlain(): void
    {
        $this->email->setBody('Test<br />&nbsp;&amp;');
        $this->email->setIsHtml();
        $bodyPlain = $this->email->getBodyPlain();

        $this->assertEquals("Test  \r\n &", $bodyPlain);
    }

    public function testBodyPlainWithoutQuotePart(): void
    {
        $body = "Test\r\nHello\r\n\r\nOn {date} {one} wrote:\r\n> Test\n> Test\r\n>> Test\r\n";

        $this->email->set('bodyPlain', $body);

        $expected = "Test\r\nHello";

        $this->assertEquals($expected, $this->email->getBodyPlainWithoutReplyPart());
    }

    public function testSubjectBody(): void
    {
        $email = $this->email;

        $email->setSubject('1');
        $email->setBody('2');
        $email->setIsHtml();

        $this->assertEquals('1', $email->getSubject());
        $this->assertEquals('2', $email->getBody());
        $this->assertEquals(true, $email->isHtml());
    }

    public function testPlain(): void
    {
        $email = $this->email;

        $email->setIsPlain();

        $this->assertEquals(false, $email->isHtml());
    }

    public function testAddressList(): void
    {
        $email = $this->email;

        $email->addToAddress('test1@test.com');
        $email->addToAddress('test2@test.com');

        $this->assertEquals(
            ['test1@test.com', 'test2@test.com'],
            $email->getToAddressList()
        );

        $email->addCcAddress('test3@test.com');
        $email->addCcAddress('test4@test.com');

        $this->assertEquals(
            ['test3@test.com', 'test4@test.com'],
            $email->getCcAddressList()
        );

        $email->addBccAddress('test5@test.com');
        $email->addBccAddress('test6@test.com');

        $this->assertEquals(
            ['test5@test.com', 'test6@test.com'],
            $email->getBccAddressList()
        );

        $email->addReplyToAddress('test7@test.com');
        $email->addReplyToAddress('test8@test.com');

        $this->assertEquals(
            ['test7@test.com', 'test8@test.com'],
            $email->getReplyToAddressList()
        );
    }

    public function testB1mInlineAttachmentListRejectsPlainTextNonInlineUploadingAndSystemEmails(): void
    {
        $makeAttachment = function (
            string $id,
            ?string $role = Attachment::ROLE_INLINE_ATTACHMENT,
            bool $uploading = false,
            ?string $parentType = null,
            ?string $parentId = null,
        ): Attachment {
            $att = $this->createMock(Attachment::class);
            $att->method('getId')->willReturn($id);
            $att->method('getRole')->willReturn($role);
            $att->method('isBeingUploaded')->willReturn($uploading);
            $att->method('getParentType')->willReturn($parentType);
            $att->method('getParentId')->willReturn($parentId);
            $att->method('getRelatedType')->willReturn(null);
            $att->method('getRelatedId')->willReturn(null);

            return $att;
        };

        $map = [
            'plain01' => $makeAttachment('plain01', Attachment::ROLE_INLINE_ATTACHMENT),
            'export01' => $makeAttachment('export01', Attachment::ROLE_EXPORT_FILE),
            'upload01' => $makeAttachment('upload01', Attachment::ROLE_INLINE_ATTACHMENT, uploading: true),
            'case01' => $makeAttachment('CASE01', Attachment::ROLE_INLINE_ATTACHMENT),
            'other01' => $makeAttachment('other01', Attachment::ROLE_INLINE_ATTACHMENT, parentType: 'Email', parentId: 'emailOther99'),
            'valid01' => $makeAttachment('valid01', Attachment::ROLE_INLINE_ATTACHMENT, parentType: 'Email', parentId: 'emailSelf01'),
        ];

        $this->attachmentRepository
            ->method('getById')
            ->willReturnCallback(static fn (string $id): ?Attachment => $map[$id] ?? null);

        // 1. Plain/HTML-escaped text, non-inline role, uploading, non-canonical ID, and other-Email attachment must all be excluded;
        //    only valid01 inside quoted <img src="..."> is allowed.
        $this->email->set('id', 'emailSelf01');
        $this->email->setIsHtml();
        $this->email->setBody(
            '<p>Meeting name: ?entryPoint=attachment&amp;id=plain01</p>' .
            '<img src="?entryPoint=attachment&amp;id=export01">' .
            '<img src="?entryPoint=attachment&amp;id=upload01">' .
            '<img src="?entryPoint=attachment&amp;id=case01">' .
            '<img src="?entryPoint=attachment&amp;id=other01">' .
            '<img src="?entryPoint=attachment&amp;id=valid01">'
        );

        $list = $this->email->getInlineAttachmentList();
        $ids = array_map(static fn (Attachment $a): string => $a->getId(), $list);
        $this->assertSame(
            ['valid01'],
            $ids,
            'B1m/CRITICAL-1: Email::getInlineAttachmentList() must return ONLY valid, canonical, uploaded ROLE_INLINE_ATTACHMENT inside HTML src/href.'
        );

        // 2. System email (isSystem=true) must return ZERO inline attachments even for a valid <img src="...">.
        $this->email->set('isSystem', true);
        $this->assertSame(
            [],
            $this->email->getInlineAttachmentList(),
            'B1m/CRITICAL-1: System emails (isSystem=true) must never auto-extract inline attachments.'
        );
    }

    public function testB1n1InlineAttachmentListBlocksNonEmailRecordOwnersAndAllowsTemplatesAndPreferences(): void
    {
        $makeAttachment = function (
            string $id,
            ?string $parentType = null,
            ?string $parentId = null,
            ?string $relatedType = null,
            ?string $relatedId = null,
        ): Attachment {
            $att = $this->createMock(Attachment::class);
            $att->method('getId')->willReturn($id);
            $att->method('getRole')->willReturn(Attachment::ROLE_INLINE_ATTACHMENT);
            $att->method('isBeingUploaded')->willReturn(false);
            $att->method('getParentType')->willReturn($parentType);
            $att->method('getParentId')->willReturn($parentId);
            $att->method('getRelatedType')->willReturn($relatedType);
            $att->method('getRelatedId')->willReturn($relatedId);

            return $att;
        };

        $map = [
            'note01' => $makeAttachment('note01', relatedType: 'Note', relatedId: 'n1'),
            'case01' => $makeAttachment('case01', parentType: 'Case', parentId: 'c1'),
            'kb01' => $makeAttachment('kb01', relatedType: 'KnowledgeBaseArticle', relatedId: 'k1'),
            'kbNullId01' => $makeAttachment('kbNullId01', relatedType: 'KnowledgeBaseArticle', relatedId: null),
            'user01' => $makeAttachment('user01', relatedType: 'User', relatedId: 'u1'),
            'orphanid01' => $makeAttachment('orphanid01', relatedType: null, relatedId: 'stray1'),
            'tpl01' => $makeAttachment('tpl01', relatedType: 'EmailTemplate', relatedId: 't1'),
            'pref01' => $makeAttachment('pref01', relatedType: 'Preferences', relatedId: 'u1'),
            'self01' => $makeAttachment('self01', relatedType: 'Email', relatedId: 'emailSelf01'),
            'deletedRepliedAtt' => $makeAttachment('deletedRepliedAtt', relatedType: 'Email', relatedId: 'emailDeleted99'),
        ];

        $this->attachmentRepository
            ->method('getById')
            ->willReturnCallback(static fn (string $id): ?Attachment => $map[$id] ?? null);

        // Deleted/non-existent repliedId (mocked EntityManager::getEntityById returns null) must FAIL CLOSED.
        $this->email->set('id', 'emailSelf01');
        $this->email->set('repliedId', 'emailDeleted99');
        $this->email->setIsHtml();
        $this->email->setBody(
            '<img src="?entryPoint=attachment&amp;id=note01">' .
            '<img src="?entryPoint=attachment&amp;id=case01">' .
            '<img src="?entryPoint=attachment&amp;id=kb01">' .
            '<img src="?entryPoint=attachment&amp;id=kbNullId01">' .
            '<img src="?entryPoint=attachment&amp;id=user01">' .
            '<img src="?entryPoint=attachment&amp;id=orphanid01">' .
            '<img src="?entryPoint=attachment&amp;id=deletedRepliedAtt">' .
            '<img src="?entryPoint=attachment&amp;id=tpl01">' .
            '<img src="?entryPoint=attachment&amp;id=pref01">' .
            '<img src="?entryPoint=attachment&amp;id=self01">'
        );

        $ids = array_map(static fn (Attachment $a): string => $a->getId(), $this->email->getInlineAttachmentList());

        $this->assertSame(
            ['kb01', 'tpl01', 'pref01', 'self01'],
            $ids,
            'B1n-1/DEFECT-1+R2: Email::getInlineAttachmentList() must reject Note/Case/KB-without-id/User/orphanId/deleted-replied inline attachments while allowing bound KnowledgeBaseArticle/EmailTemplate/Preferences/self Email.'
        );
    }
}
