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

use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Formula\Exceptions\NotAllowedUsage;
use Espo\Core\Formula\Manager as FormulaManager;
use Espo\Entities\AppSecret;
use Espo\Entities\InboundEmail;

class InboundEmailAndAppSecretAclTest extends \tests\integration\Core\BaseTestCase
{
    public function testInboundEmailHandlersAndAppSecretDeleteIdAreForbiddenToWrite(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getInjectableFactory()->create(FormulaManager::class);
        $systemRestriction = $this->getInjectableFactory()->create(SystemRestriction::class);

        $inboundEmail = $em->createEntity(InboundEmail::ENTITY_TYPE, [
            'name' => 'Acl Group Inbox',
            'status' => 'Inactive',
            'host' => 'imap.example.test',
            'port' => 993,
            'username' => 'inbox@example.test',
        ]);

        foreach (['imapHandler', 'smtpHandler'] as $handlerField) {
            $blocked = false;
            try {
                $fm->run("record\\update('InboundEmail', '{$inboundEmail->getId()}', '{$handlerField}', 'Espo\\\\Core\\\\Utils\\\\Log')");
            } catch (NotAllowedUsage) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "QA 03:24 HIGH-3: Formula write on InboundEmail.{$handlerField} must throw NotAllowedUsage."
            );
        }

        // Verify InboundEmail handlers remain empty in DB.
        $reloaded = $em->getEntityById(InboundEmail::ENTITY_TYPE, $inboundEmail->getId());
        $this->assertNotNull($reloaded);
        $this->assertNull($reloaded->get('imapHandler'));
        $this->assertNull($reloaded->get('smtpHandler'));

        // Verify AppSecret.deleteId is forbidden to write (matching User.deleteId).
        $this->assertFalse(
            $systemRestriction->checkAttributeWrite(AppSecret::ENTITY_TYPE, 'deleteId'),
            'QA 03:24 HIGH-3: AppSecret.deleteId must be forbidden to write.'
        );

        // Positive control: benign InboundEmail fields remain updatable via Formula.
        $fm->run("record\\update('InboundEmail', '{$inboundEmail->getId()}', 'name', 'Acl Group Inbox Renamed')");
        $reloaded2 = $em->getEntityById(InboundEmail::ENTITY_TYPE, $inboundEmail->getId());
        $this->assertNotNull($reloaded2);
        $this->assertSame('Acl Group Inbox Renamed', $reloaded2->get('name'));
    }
}
