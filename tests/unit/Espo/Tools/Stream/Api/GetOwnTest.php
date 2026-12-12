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

namespace tests\unit\Espo\Tools\Stream\Api;

use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\ORM\EntityCollection;
use Espo\Tools\Stream\Api\GetOwn;
use Espo\Tools\Stream\UserRecordService;
use PHPUnit\Framework\TestCase;

class GetOwnTest extends TestCase
{
    public function testProcessAddsBeforeNumberKeysetWhereItemForValidDigits(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('u-1');
        $request->method('getQueryParam')->with('beforeNumber')->willReturn('42');

        $fetcher = $this->createMock(SearchParamsFetcher::class);
        $fetcher->method('fetch')->with($request)->willReturn(SearchParams::create());

        $captured = null;
        $service = $this->createMock(UserRecordService::class);
        $service->expects($this->once())
            ->method('findOwn')
            ->willReturnCallback(function (string $id, SearchParams $sp) use (&$captured): RecordCollection {
                $captured = $sp;

                return new RecordCollection(new EntityCollection([], 'Note'), 0);
            });

        $action = new GetOwn($fetcher, $service);
        $action->process($request);

        $this->assertInstanceOf(SearchParams::class, $captured);
        $where = $captured->getWhere();
        $this->assertNotNull($where);
        $raw = json_encode($where->getRaw()) ?: '';
        $this->assertStringContainsString('"attribute":"number"', $raw);
        $this->assertStringContainsString('"type":"lessThan"', $raw);
        $this->assertStringContainsString('"value":42', $raw);
    }

    public function testProcessRejectsNonDigitOrOverflowBeforeNumberWithBadRequest(): void
    {
        foreach (['not-a-number', '-1', '9223372036854775808', '99999999999999999999'] as $bad) {
            $request = $this->createMock(Request::class);
            $request->method('getRouteParam')->with('id')->willReturn('u-1');
            $request->method('getQueryParam')->with('beforeNumber')->willReturn($bad);

            $fetcher = $this->createMock(SearchParamsFetcher::class);
            $fetcher->method('fetch')->with($request)->willReturn(SearchParams::create());

            $service = $this->createMock(UserRecordService::class);
            $service->expects($this->never())->method('findOwn');

            $action = new GetOwn($fetcher, $service);

            try {
                $action->process($request);
                $this->fail("Expected BadRequest for beforeNumber '$bad'.");
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
