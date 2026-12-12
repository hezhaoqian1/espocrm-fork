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

namespace tests\unit\Espo\Core\Action\Actions;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Action\Actions\Merge;
use Espo\Core\Action\Actions\Merge\Merger;
use Espo\Core\Action\Data;
use Espo\Core\Action\Params;
use Espo\Core\Exceptions\Forbidden;
use PHPUnit\Framework\TestCase;

class MergeTest extends TestCase
{
    public function testProcessRequiresReadEditAndDeleteScopeAccess(): void
    {
        foreach ([Table::ACTION_READ, Table::ACTION_EDIT, Table::ACTION_DELETE] as $deniedAction) {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturnCallback(
                fn (string $scope, ?string $action = null): bool => $action !== $deniedAction
            );

            $merger = $this->createMock(Merger::class);
            $merger->expects($this->never())->method('process');

            $action = new Merge($acl, $merger);

            try {
                $action->process(
                    new Params('Account', 'acc-1'),
                    Data::fromRaw((object) ['sourceIdList' => ['acc-2'], 'attributes' => (object) []])
                );
                $this->fail("Expected Forbidden when scope '$deniedAction' access is denied.");
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
