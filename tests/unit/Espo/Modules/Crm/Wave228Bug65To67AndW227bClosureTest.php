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

namespace tests\unit\Espo\Modules\Crm;

use Espo\Classes\FieldValidators\User\DefaultTeam\IsUserTeam;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\EmailAddress;
use Espo\Core\Field\Link;
use Espo\Core\FieldSanitize\Sanitizer\Data as SanitizeData;
use Espo\Core\FieldValidation\Validator\Data as ValidationData;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Mail\Sender\AttachmentContainer;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\RestorerFactory;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\UniqueId;
use Espo\Entities\User;
use Espo\Hooks\Attachment\RemoveFile;
use Espo\Modules\Crm\Business\Event\Invitations;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Tools\Activities\Api\GetComposeAddressList;
use Espo\Modules\Crm\Tools\Activities\ComposeEmailService;
use Espo\Modules\Crm\Tools\Case\Service as CaseService;
use Espo\Modules\Crm\Tools\Meeting\Invitation\Invitee;
use Espo\Modules\Crm\Tools\Meeting\Invitation\Sender as InvitationSender;
use Espo\Modules\Crm\Tools\Opportunity\Service as OpportunityService;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\DefsData;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Email\EmailAddressEntityPair;
use Espo\Tools\Email\SendService;
use Espo\Tools\User\Api\PutTeamUserPosition;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use stdClass;

/**
 * Wave #228 TDD tests covering:
 * - QA BUG-65 (Meeting/Call invitation .ics ACL leak + $targets=[] + Sender.php:111 immutable where + post-SMTP status reset)
 * - QA BUG-66 (GetComposeAddressList / ComposeEmailService / Case\Service / Opportunity\Service / EmailAddressEntityPair ACL)
 * - QA BUG-67 (User.teams teamsColumns.role Team.positionList allowlist + PutTeamUserPosition + IsUserTeam)
 * - QA W227B-04..06 (DefaultRestorer function precedence/unset, Attachment global PK check, RemoveFile log & id* thumb ref)
 */
class Wave228Bug65To67AndW227bClosureTest extends TestCase
{
    private function setMockEntityType(Entity $mock, string $entityType): void
    {
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($mock, $entityType);
    }

    public function testBug65InvitationsIcsEnforcesUserAclForInvitationAndCancellationAndRedactsExternalDescription(): void
    {
        $meeting = $this->createMock(Meeting::class);
        $this->setMockEntityType($meeting, Meeting::ENTITY_TYPE);
        $meeting->method('getId')->willReturn('meet-1');
        $meeting->method('getUid')->willReturn('uid-meet-1');
        $meeting->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'name' => 'Board M&A Meeting',
            'description' => 'TOP_SECRET_DEAL_NOTES_65',
            'dateStart' => '2026-12-22 10:00:00',
            'dateEnd' => '2026-12-22 11:00:00',
            default => null,
        });

        $organizer = $this->createMock(User::class);
        $this->setMockEntityType($organizer, User::ENTITY_TYPE);
        $organizer->method('getId')->willReturn('user-org');
        $organizer->method('getName')->willReturn('Alice Organizer');
        $organizer->method('getEmailAddress')->willReturn('organizer@example.com');

        $inviteeUser = $this->createMock(User::class);
        $this->setMockEntityType($inviteeUser, User::ENTITY_TYPE);
        $inviteeUser->method('getId')->willReturn('user-invitee');
        $inviteeUser->method('hasId')->willReturn(true);
        $inviteeUser->method('isFetched')->willReturn(true);
        $inviteeUser->method('isActive')->willReturn(true);
        $inviteeUser->method('has')->willReturnCallback(static fn (string $a): bool => $a === User::FIELD_TYPE);
        $inviteeUser->method('getName')->willReturn('Bob Invitee');
        $inviteeUser->method('getEmailAddress')->willReturn('bob@example.com');
        $inviteeUser->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'emailAddress' => 'bob@example.com',
            'name' => 'Bob Invitee',
            default => null,
        });

        $secretContact = $this->createMock(Contact::class);
        $this->setMockEntityType($secretContact, Contact::ENTITY_TYPE);
        $secretContact->method('getId')->willReturn('contact-secret');
        $secretContact->method('getName')->willReturn('VIP Secret Client');
        $secretContact->method('getEmailAddress')->willReturn('vip.client@secret.example');
        $secretContact->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'emailAddress' => 'vip.client@secret.example',
            'name' => 'VIP Secret Client',
            default => null,
        });

        $secretLead = $this->createMock(Lead::class);
        $this->setMockEntityType($secretLead, Lead::ENTITY_TYPE);
        $secretLead->method('getId')->willReturn('lead-secret');
        $secretLead->method('getName')->willReturn('Hidden Lead');
        $secretLead->method('getEmailAddress')->willReturn('hidden.lead@secret.example');

        $capturedIcs = [];
        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $mailSender->method('withAttachments')->willReturnCallback(
            static function (array $containers) use (&$capturedIcs, $mailSender): MailSender {
                foreach ($containers as $c) {
                    if ($c instanceof AttachmentContainer) {
                        $capturedIcs[] = (string) $c->attachment->get('contents');
                    }
                }

                return $mailSender;
            }
        );
        $mailSender->method('send');

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('create')->willReturn($mailSender);

        $renderedCalls = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            static function (?Entity $e, string $tpl, ?array $data) use (&$renderedCalls): string {
                $renderedCalls[] = ['entity' => $e, 'data' => $data];

                return 'rendered';
            }
        );
        $throwHtmlizerNotAvailable = false;
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createForUser')->willReturnCallback(
            static function () use (&$throwHtmlizerNotAvailable, $htmlizer): Htmlizer {
                if ($throwHtmlizerNotAvailable) {
                    throw new NotAvailable();
                }

                return $htmlizer;
            }
        );
        $htmlizerFactory->method('createNoAcl')->willReturn($htmlizer);

        $templateFileManager = $this->createMock(TemplateFileManager::class);
        $templateFileManager->method('getTemplate')->willReturn('tpl');
        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturn('Meeting');
        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://crm.example');
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $appConfig->method('getLanguage')->willReturn('en_US');
        $appConfig->method('getTimeFormat')->willReturn('HH:mm');
        $dateTimeUtil = $this->createMock(DateTimeUtil::class);
        $dateTimeUtil->method('convertSystemDateTime')->willReturn('10:00');

        $em = $this->createMock(EntityManager::class);
        $em->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use ($organizer, $inviteeUser, $secretContact, $secretLead): RDBRelation {
                $rel = $this->createMock(RDBRelation::class);
                if ($link === 'assignedUser') {
                    $rel->method('findOne')->willReturn($organizer);
                } elseif ($link === Meeting::LINK_USERS) {
                    $rel->method('find')->willReturn(new EntityCollection([$organizer, $inviteeUser]));
                } elseif ($link === Meeting::LINK_CONTACTS) {
                    $rel->method('find')->willReturn(new EntityCollection([$secretContact]));
                } elseif ($link === Meeting::LINK_LEADS) {
                    $rel->method('find')->willReturn(new EntityCollection([$secretLead]));
                }

                return $rel;
            }
        );

        $uidEntity = $this->createMock(UniqueId::class);
        $uidEntity->method('getIdValue')->willReturn('uid-tok-1');
        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('addToAddress')->willReturnSelf();
        $emailEntity->method('setSubject')->willReturnSelf();
        $emailEntity->method('setBody')->willReturnSelf();
        $emailEntity->method('setIsHtml')->willReturnSelf();
        $emailEntity->method('setParent')->willReturnSelf();

        $attContents = '';
        $attEntity = $this->createMock(Attachment::class);
        $attEntity->method('setName')->willReturnSelf();
        $attEntity->method('setType')->willReturnSelf();
        $attEntity->method('setContents')->willReturnCallback(static function (?string $c) use (&$attContents, $attEntity): Attachment {
            $attContents = (string) $c;

            return $attEntity;
        });
        $attEntity->method('get')->willReturnCallback(static function (string $attr) use (&$attContents): mixed {
            return $attr === 'contents' ? $attContents : null;
        });

        $uidRepo = $this->createMock(RDBRepository::class);
        $uidRepo->method('getNew')->willReturn($uidEntity);
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailEntity);
        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('getNew')->willReturn($attEntity);
        $prefRepo = $this->createMock(RDBRepository::class);
        $prefRepo->method('getById')->willReturn(null);

        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => match ($cls) {
                UniqueId::class => $uidRepo,
                Email::class => $emailRepo,
                Attachment::class => $attRepo,
                default => $prefRepo,
            }
        );
        $em->method('getRepositoryByClass')->willReturn($prefRepo);

        // Restricted internal User ACL: Meeting.description read=no, Contact=false, Lead=false, User read=own (cannot read organizer)
        $aclAllowAll = false;
        $userAcl = $this->createMock(Acl::class);
        $userAcl->method('checkEntityRead')->willReturnCallback(
            static function (Entity $e) use (&$aclAllowAll, $inviteeUser): bool {
                if ($aclAllowAll) {
                    return true;
                }
                if ($e->getEntityType() === Meeting::ENTITY_TYPE) {
                    return true;
                }

                return $e->getEntityType() === User::ENTITY_TYPE && $e->getId() === $inviteeUser->getId();
            }
        );
        $userAcl->method('checkScope')->willReturnCallback(
            static function (string $scope) use (&$aclAllowAll): bool {
                if ($aclAllowAll) {
                    return true;
                }

                return in_array($scope, [Meeting::ENTITY_TYPE, User::ENTITY_TYPE], true);
            }
        );
        $userAcl->method('checkField')->willReturnCallback(
            static function (string $scope, string $field) use (&$aclAllowAll): bool {
                if ($aclAllowAll) {
                    return true;
                }

                return !($scope === Meeting::ENTITY_TYPE && $field === 'description');
            }
        );
        $userAcl->method('checkLink')->willReturn(true);
        $userAcl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static function (string $scope) use (&$aclAllowAll): array {
                return (!$aclAllowAll && $scope === Meeting::ENTITY_TYPE) ? ['description'] : [];
            }
        );
        $userAcl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static function (string $scope) use (&$aclAllowAll): array {
                return (!$aclAllowAll && $scope === Meeting::ENTITY_TYPE) ? ['description'] : [];
            }
        );
        $userAcl->method('getScopeForbiddenLinkList')->willReturn([]);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->willReturn($userAcl);
        $uamp = $this->createMock(UserAclManagerProvider::class);
        $throwNotAvailable = false;
        $uamp->method('get')->willReturnCallback(
            static function () use (&$throwNotAvailable, $aclMgr): AclManager {
                if ($throwNotAvailable) {
                    throw new NotAvailable();
                }

                return $aclMgr;
            }
        );

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(UserAclManagerProvider::class)->willReturn($uamp);

        $invitations = new Invitations(
            $em,
            null,
            $emailSender,
            $language,
            $templateFileManager,
            $htmlizerFactory,
            $appConfig,
            $dateTimeUtil,
        );
        if (method_exists($invitations, 'setInjectableFactory')) {
            $invitations->setInjectableFactory($injectableFactory);
        }

        // 1. Invitation + Cancellation to restricted internal User MUST redact description, Contact, Lead, and unreadable organizer!
        $invitations->sendInvitation($meeting, $inviteeUser, Meeting::LINK_USERS);
        $invitations->sendCancellation($meeting, $inviteeUser, Meeting::LINK_USERS);

        $this->assertCount(2, $capturedIcs);
        foreach (['invitation' => $capturedIcs[0], 'cancellation' => $capturedIcs[1]] as $kind => $ics) {
            $this->assertStringNotContainsString('TOP_SECRET_DEAL_NOTES_65', $ics, "BUG-65 V1a ({$kind}): .ics must redact Meeting.description when read=no.");
            $this->assertStringNotContainsString('vip.client@secret.example', $ics, "BUG-65 V1b ({$kind}): .ics must redact Contact attendee email when Contact=false.");
            $this->assertStringNotContainsString('VIP Secret Client', $ics, "BUG-65 V1b ({$kind}): .ics must redact Contact attendee name when Contact=false.");
            $this->assertStringNotContainsString('hidden.lead@secret.example', $ics, "BUG-65 V1b ({$kind}): .ics must redact Lead attendee when Lead=false.");
            $this->assertStringNotContainsString('organizer@example.com', $ics, "BUG-65 ({$kind}): .ics must redact unreadable organizer.");
            $this->assertStringContainsString('bob@example.com', $ics, "BUG-65 ({$kind}): readable self attendee must remain.");
        }

        // 2. External Contact invitee: .ics must NOT leak internal Meeting.description (consistent with body.tpl {{#if isUser}}).
        $invitations->sendInvitation($meeting, $secretContact, Meeting::LINK_CONTACTS);
        $this->assertStringNotContainsString('TOP_SECRET_DEAL_NOTES_65', $capturedIcs[2], 'BUG-65: External Contact .ics must redact internal description.');
        $this->assertStringContainsString('Board M&A Meeting', $capturedIcs[2]);

        // 3. Fail-closed when UserAclManagerProvider / HtmlizerFactory throws NotAvailable (R1 #1):
        //    must NOT throw 500, must pass null entity to htmlizer, omit isUser/recordUrl/dateStartFull,
        //    and redact summary, description, attendees, and event timestamps in .ics.
        $throwNotAvailable = true;
        $throwHtmlizerNotAvailable = true;
        $renderedCalls = [];
        $invitations->sendInvitation($meeting, $inviteeUser, Meeting::LINK_USERS);
        $this->assertStringNotContainsString('TOP_SECRET_DEAL_NOTES_65', $capturedIcs[3]);
        $this->assertStringNotContainsString('Board M&A Meeting', $capturedIcs[3]);
        $this->assertStringNotContainsString('bob@example.com', $capturedIcs[3]);
        $this->assertStringNotContainsString('DTSTART:20261222T100000Z', $capturedIcs[3], 'R1 #1: Unreadable event must not leak original DTSTART.');
        $this->assertNotEmpty($renderedCalls);
        $this->assertNull($renderedCalls[0]['entity'], 'R1 #1: Unreadable event must pass null entity to Htmlizer::render().');
        $this->assertArrayNotHasKey('isUser', $renderedCalls[0]['data'] ?? [], 'R1 #1: Unreadable event must omit isUser flag.');
        $this->assertArrayNotHasKey('recordUrl', $renderedCalls[0]['data'] ?? [], 'R1 #1: Unreadable event must omit recordUrl.');
        $this->assertArrayHasKey('dateStartFull', $renderedCalls[0]['data'] ?? []);
        $this->assertNull($renderedCalls[0]['data']['dateStartFull'], 'R1 #1: Unreadable event must redact dateStartFull.');
        $throwNotAvailable = false;
        $throwHtmlizerNotAvailable = false;

        // 4. Positive BC control: full-read internal User still gets description + attendees + organizer.
        $aclAllowAll = true;
        $invitations->sendInvitation($meeting, $inviteeUser, Meeting::LINK_USERS);
        $this->assertStringContainsString('TOP_SECRET_DEAL_NOTES_65', $capturedIcs[4]);
        $this->assertStringContainsString('vip.client@secret.example', $capturedIcs[4]);
        $this->assertStringContainsString('organizer@example.com', $capturedIcs[4]);
    }

    public function testBug65SenderFixesEmptyTargetsBroadcastImmutableWhereReturnAndPostSmtpStatusReset(): void
    {
        $meeting = $this->createMock(Meeting::class);
        $this->setMockEntityType($meeting, Meeting::ENTITY_TYPE);
        $meeting->method('getId')->willReturn('meet-2');
        $status = Meeting::STATUS_PLANNED;
        $meeting->method('getStatus')->willReturnCallback(static function () use (&$status): string {
            return $status;
        });

        $uAccepted = $this->createMock(User::class);
        $this->setMockEntityType($uAccepted, User::ENTITY_TYPE);
        $uAccepted->method('getId')->willReturn('u-acc');
        $uAccepted->method('getEmailAddress')->willReturn('acc@example.com');

        $uPending = $this->createMock(User::class);
        $this->setMockEntityType($uPending, User::ENTITY_TYPE);
        $uPending->method('getId')->willReturn('u-pend');
        $uPending->method('getEmailAddress')->willReturn('pend@example.com');

        $uDup = $this->createMock(User::class);
        $this->setMockEntityType($uDup, User::ENTITY_TYPE);
        $uDup->method('getId')->willReturn('u-dup');
        $uDup->method('getEmailAddress')->willReturn('PEND@example.com');

        $updatedIds = [];
        $whereFilteredUsed = false;

        $filteredBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $filteredBuilder->method('find')->willReturnCallback(static function () use (&$whereFilteredUsed, $uPending): EntityCollection {
            $whereFilteredUsed = true;

            return new EntityCollection([$uPending]);
        });

        $usersRel = $this->createMock(RDBRelation::class);
        $usersRel->method('where')->with([
            'OR' => [
                ['@relation.status=' => Meeting::ATTENDEE_STATUS_NONE],
                ['@relation.status=' => null],
            ],
        ])->willReturn($filteredBuilder);
        $usersRel->method('find')->willReturn(new EntityCollection([$uAccepted, $uPending, $uDup]));
        $usersRel->method('updateColumns')->willReturnCallback(
            static function (Entity $e, array $cols) use (&$updatedIds): void {
                $updatedIds[] = [$e->getId(), $cols];
            }
        );

        $emptyFilteredBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $emptyFilteredBuilder->method('find')->willReturn(new EntityCollection([]));
        $emptyRel = $this->createMock(RDBRelation::class);
        $emptyRel->method('where')->willReturn($emptyFilteredBuilder);
        $emptyRel->method('find')->willReturn(new EntityCollection([]));

        $em = $this->createMock(EntityManager::class);
        $em->method('getRelation')->willReturnCallback(
            static fn (Entity $e, string $link): RDBRelation => $link === Meeting::LINK_USERS ? $usersRel : $emptyRel
        );

        $sentLog = [];
        $failEmail = null;
        $invitationsMock = $this->createMock(Invitations::class);
        $invitationsMock->method('sendInvitation')->willReturnCallback(
            static function (Entity $e, Entity $att, string $link, ?string $email) use (&$sentLog, &$failEmail): void {
                if ($failEmail !== null && $email === $failEmail) {
                    throw new SendingError('SMTP down');
                }
                $sentLog[] = ['inv', $att->getId(), $email];
            }
        );
        $invitationsMock->method('sendCancellation')->willReturnCallback(
            static function (Entity $e, Entity $att, string $link, ?string $email) use (&$sentLog): void {
                $sentLog[] = ['cancel', $att->getId(), $email];
            }
        );

        $factory = $this->createMock(InjectableFactory::class);
        $factory->method('createWithBinding')->willReturn($invitationsMock);
        $sendService = $this->createMock(SendService::class);
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(true);
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'scopes.Meeting.canceledStatusList' => [Meeting::STATUS_NOT_HELD],
            'scopes.Meeting.completedStatusList' => [Meeting::STATUS_HELD],
            default => [],
        });

        $sender = new InvitationSender(
            $sendService,
            $uAccepted,
            $factory,
            $em,
            $config,
            $metadata,
            $this->createMock(Log::class),
        );

        // 1. V2: Explicit empty $targets = [] MUST NOT broadcast or wipe statuses on invitation OR cancellation!
        $resEmptyInv = $sender->sendInvitation($meeting, []);
        $this->assertSame([], $resEmptyInv, 'BUG-65 V2: sendInvitation($meeting, []) must return [].');
        $this->assertSame([], $sentLog, 'BUG-65 V2: sendInvitation($meeting, []) must send 0 emails.');
        $this->assertSame([], $updatedIds, 'BUG-65 V2: sendInvitation($meeting, []) must make 0 status wipes.');

        $status = Meeting::STATUS_NOT_HELD;
        $resEmptyCancel = $sender->sendCancellation($meeting, []);
        $this->assertSame([], $resEmptyCancel, 'BUG-65 V2: sendCancellation($meeting, []) must return [].');
        $this->assertSame([], $sentLog);
        $this->assertSame([], $updatedIds);

        // 2. V2c (Sender.php:111): $targets = null on sendInvitation MUST capture immutable ->where() return value
        //    so already-Accepted attendees are NOT re-invited or wiped!
        $status = Meeting::STATUS_PLANNED;
        $resNull = $sender->sendInvitation($meeting, null);
        $this->assertTrue($whereFilteredUsed, 'BUG-65 V2c: Sender::getRecipients() must capture immutable $builder->where() return value.');
        $this->assertCount(1, $resNull);
        $this->assertSame('u-pend', $resNull[0]->getId());
        $this->assertSame([['u-pend', ['status' => Meeting::ATTENDEE_STATUS_NONE]]], $updatedIds);

        // 3. V3a: Partial SMTP SendingError + case-insensitive duplicate email:
        //    only the succeeded attendee (u-pend) gets status reset AFTER SMTP success; failed u-acc & dup u-dup keep status!
        $sentLog = [];
        $updatedIds = [];
        $failEmail = 'acc@example.com';
        $resPartial = $sender->sendInvitation($meeting, [
            new Invitee(User::ENTITY_TYPE, 'u-acc'),
            new Invitee(User::ENTITY_TYPE, 'u-pend'),
            new Invitee(User::ENTITY_TYPE, 'u-dup'),
        ]);
        $this->assertCount(1, $resPartial);
        $this->assertSame('u-pend', $resPartial[0]->getId());
        $this->assertSame(
            [['u-pend', ['status' => Meeting::ATTENDEE_STATUS_NONE]]],
            $updatedIds,
            'BUG-65 V3a: Failed SMTP attendee and deduplicated attendee must NOT have status wiped to None.'
        );

        // 4. V3b: sendCancellation MUST NEVER wipe RSVP status to None!
        $failEmail = null;
        $sentLog = [];
        $updatedIds = [];
        $status = Meeting::STATUS_NOT_HELD;
        $resCancel = $sender->sendCancellation($meeting, [new Invitee(User::ENTITY_TYPE, 'u-acc')]);
        $this->assertCount(1, $resCancel);
        $this->assertSame([], $updatedIds, 'BUG-65 V3b: sendCancellation must NOT wipe attendee acceptance status.');
    }

    public function testBug66ComposeAddressListServicesEnforceEmailCreateScopeParentLinkAclAndForeignNameAcl(): void
    {
        $ormRaw = [
            'Case' => [
                'attributes' => ['id' => ['type' => AttributeType::ID], 'accountId' => ['type' => AttributeType::FOREIGN_ID], 'contactId' => ['type' => AttributeType::FOREIGN_ID]],
                'fields' => ['id' => ['type' => AttributeType::ID]],
                'relations' => [
                    'account' => ['type' => RelationType::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
                    'contact' => ['type' => RelationType::BELONGS_TO, 'entity' => 'Contact', 'key' => 'contactId'],
                ],
            ],
            'Account' => [
                'attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR], 'emailAddress' => ['type' => AttributeType::VARCHAR]],
                'fields' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]],
                'relations' => [],
            ],
            'Contact' => [
                'attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR], 'firstName' => ['type' => AttributeType::VARCHAR], 'lastName' => ['type' => AttributeType::VARCHAR], 'emailAddress' => ['type' => AttributeType::VARCHAR]],
                'fields' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]],
                'relations' => [],
            ],
        ];
        $ormProvider = $this->createMock(MetadataDataProvider::class);
        $ormProvider->method('get')->willReturn($ormRaw);
        $ormDefs = new Defs(new DefsData(new OrmMetadata($ormProvider)));

        $case = $this->createMock(CaseObj::class);
        $this->setMockEntityType($case, CaseObj::ENTITY_TYPE);
        $case->method('getId')->willReturn('case-1');

        $account = $this->createMock(Account::class);
        $this->setMockEntityType($account, Account::ENTITY_TYPE);
        $account->method('getId')->willReturn('acc-1');
        $account->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'emailAddress' => 'acc@secret.example',
            'name' => 'Secret Corp Name',
            default => null,
        });
        $account->method('getEmailAddress')->willReturn('acc@secret.example');

        $contact = $this->createMock(Contact::class);
        $this->setMockEntityType($contact, Contact::ENTITY_TYPE);
        $contact->method('getId')->willReturn('con-1');
        $contact->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'emailAddress' => 'con@visible.example',
            'name' => 'Visible Contact',
            default => null,
        });

        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use ($account, $contact): RDBRelation {
                $rel = $this->createMock(RDBRelation::class);
                $rel->method('findOne')->willReturn($link === 'account' ? $account : $contact);

                return $rel;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($ormDefs);
        $em->method('getRDBRepository')->willReturn($caseRepo);
        $em->method('getRDBRepositoryByClass')->willReturn($caseRepo);
        $em->method('hasRepository')->willReturnCallback(static fn (string $t): bool => $t === CaseObj::ENTITY_TYPE);
        $em->method('getEntityById')->willReturn($case);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $p): mixed => match ($p) {
            'scopes.Account.type' => 'Company',
            'scopes.Contact.type' => 'Person',
            ['entityDefs', 'Contact', 'fields', 'name', 'type'] => 'personName',
            default => null,
        });

        $allowEmailCreate = false;
        $allowCaseAccountField = true;
        $allowAccountNameField = true;
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static function (string $scope, ?string $action = null) use (&$allowEmailCreate): bool {
                if ($scope === Email::ENTITY_TYPE) {
                    return $action === Table::ACTION_CREATE ? $allowEmailCreate : true;
                }

                return true;
            }
        );
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntity')->willReturn(true);
        $acl->method('checkField')->willReturnCallback(
            static function (string $scope, string $field) use (&$allowCaseAccountField, &$allowAccountNameField): bool {
                if ($scope === CaseObj::ENTITY_TYPE && $field === 'account') {
                    return $allowCaseAccountField;
                }
                if ($scope === Account::ENTITY_TYPE && $field === 'name') {
                    return $allowAccountNameField;
                }

                return true;
            }
        );
        $acl->method('checkLink')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $composeService = new ComposeEmailService($em, $metadata, $acl);
        $action = new GetComposeAddressList($acl, $em, $composeService);

        // 1. V3 / V3b: Email.create = no (even with Email.read = all) MUST throw Forbidden!
        $req = $this->createMock(Request::class);
        $req->method('getRouteParam')->willReturnMap([['parentType', CaseObj::ENTITY_TYPE], ['id', 'case-1']]);
        $threwApi = false;
        try {
            $action->process($req);
        } catch (Forbidden) {
            $threwApi = true;
        }
        $this->assertTrue($threwApi, 'BUG-66 V3b: GetComposeAddressList must require Email ACTION_CREATE.');

        $threwService = false;
        try {
            $composeService->getEmailAddressList($case);
        } catch (Forbidden) {
            $threwService = true;
        }
        $this->assertTrue($threwService, 'BUG-66 V3b: ComposeEmailService must require Email ACTION_CREATE.');

        // Sister Case\Service & Opportunity\Service must also require Email ACTION_CREATE!
        $recordContainer = $this->createMock(ServiceContainer::class);
        $caseSvc = new CaseService($recordContainer, $acl, $em, $this->createMock(SelectBuilderFactory::class), $metadata);
        $oppSvc = new OpportunityService($recordContainer, $acl, $em, $this->createMock(SelectBuilderFactory::class), $metadata);
        foreach ([$caseSvc, $oppSvc] as $svc) {
            $threw = false;
            try {
                $svc->getEmailAddressList('id-1');
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, 'BUG-66: Sister getEmailAddressList service must require Email ACTION_CREATE.');
        }

        // 2. Unknown parentType throws NotFound instead of 500.
        $allowEmailCreate = true;
        $badReq = $this->createMock(Request::class);
        $badReq->method('getRouteParam')->willReturnMap([['parentType', 'NoSuchEntity'], ['id', '1']]);
        $threwNotFound = false;
        try {
            $action->process($badReq);
        } catch (NotFound) {
            $threwNotFound = true;
        }
        $this->assertTrue($threwNotFound);

        // 2b. R1 #5: Internal entity without READ ACL (checkScope throws NotImplemented) throws Forbidden (403, not 500)!
        $aclNotImpl = $this->createMock(Acl::class);
        $aclNotImpl->method('checkScope')->willReturnCallback(
            static function (string $scope, ?string $action = null): bool {
                if ($scope === Email::ENTITY_TYPE && $action === Table::ACTION_CREATE) {
                    return true;
                }
                throw new NotImplemented();
            }
        );
        $emWithAuthToken = $this->createMock(EntityManager::class);
        $emWithAuthToken->method('hasRepository')->with('AuthToken')->willReturn(true);
        $actionNotImpl = new GetComposeAddressList($aclNotImpl, $emWithAuthToken, $composeService);
        $reqInternal = $this->createMock(Request::class);
        $reqInternal->method('getRouteParam')->willReturnMap([['parentType', 'AuthToken'], ['id', 'tok-1']]);
        $threwForbiddenInternal = false;
        try {
            $actionNotImpl->process($reqInternal);
        } catch (Forbidden) {
            $threwForbiddenInternal = true;
        }
        $this->assertTrue($threwForbiddenInternal, 'R1 #5: Internal entity without READ ACL must throw Forbidden instead of uncaught NotImplemented.');

        // 2c. R1 #3: Case\Service::getEmailAddressList() returns [] cleanly when getEntity() returns null (no TypeError)!
        $nullRecordSvc = $this->createMock(RecordService::class);
        $nullRecordSvc->method('getEntity')->willReturn(null);
        $nullRecordContainer = $this->createMock(ServiceContainer::class);
        $nullRecordContainer->method('get')->willReturn($nullRecordSvc);
        $caseSvcNull = new CaseService($nullRecordContainer, $acl, $em, $this->createMock(SelectBuilderFactory::class), $metadata);
        $this->assertSame([], $caseSvcNull->getEmailAddressList('missing-case-id'), 'R1 #3: Case\\Service must return [] when getEntity() returns null.');

        // 3. V1: Case.account read=no MUST skip Account and fall back to readable Contact!
        $allowCaseAccountField = false;
        $listV1 = $composeService->getEmailAddressList($case);
        $this->assertCount(1, $listV1);
        $this->assertSame('con@visible.example', $listV1[0]->getValueMap()->emailAddress, 'BUG-66 V1: Must skip forbidden Case.account and fall back to Contact.');

        // 4. V2: Account.name read=no MUST still return Account emailAddress with name=null (no name leak)!
        $allowCaseAccountField = true;
        $allowAccountNameField = false;
        $listV2 = $composeService->getEmailAddressList($case);
        $this->assertCount(1, $listV2);
        $this->assertSame('acc@secret.example', $listV2[0]->getValueMap()->emailAddress);
        $this->assertNull($listV2[0]->getValueMap()->name, 'BUG-66 V2: EmailAddressEntityPair must redact Account.name when read=no.');
    }

    public function testBug67UserTeamsPositionAllowlistSanitizerValidatorPutApiAndIsUserTeam(): void
    {
        // 1. Metadata wiring in User.json
        $userJsonPath = __DIR__ . '/../../../../../application/Espo/Resources/metadata/entityDefs/User.json';
        /** @var array<string, mixed> $userDefs */
        $userDefs = json_decode((string) file_get_contents($userJsonPath), true, 512, JSON_THROW_ON_ERROR);
        $teamsDef = $userDefs['fields']['teams'] ?? [];
        $this->assertContains('Espo\\Classes\\FieldSanitizers\\User\\Teams', $teamsDef['sanitizerClassNameList'] ?? [], 'BUG-67: User.json must register Teams sanitizer.');
        $this->assertContains('Espo\\Classes\\FieldValidators\\User\\Teams\\PositionsValid', $teamsDef['validatorClassNameList'] ?? [], 'BUG-67: User.json must register Teams\\PositionsValid validator.');

        // 2. Sanitizer normalizes empty role string '' -> null without mutating original caller stdClass.
        $sanitizerClass = 'Espo\\Classes\\FieldSanitizers\\User\\Teams';
        $this->assertTrue(class_exists($sanitizerClass));
        $sanitizer = new $sanitizerClass();
        $origTeamCol = (object) ['role' => ''];
        $raw = (object) ['teamsColumns' => (object) ['team-1' => $origTeamCol, 'team-2' => (object) ['role' => 'Manager']]];
        $sData = new SanitizeData($raw);
        $sanitizer->sanitize($sData, 'teams');
        $this->assertNull($sData->get('teamsColumns')->{'team-1'}->role);
        $this->assertSame('Manager', $sData->get('teamsColumns')->{'team-2'}->role);
        $this->assertSame('', $origTeamCol->role, 'Sanitizer must not mutate caller stdClass in place.');

        // 3. Validator checks Team.positionList allowlist on create/update/mass-update, allows null, exempts unchanged legacy role.
        $validatorClass = 'Espo\\Classes\\FieldValidators\\User\\Teams\\PositionsValid';
        $this->assertTrue(class_exists($validatorClass));

        $team = $this->createMock(Team::class);
        $team->method('getId')->willReturn('team-1');
        $team->method('getPositionList')->willReturn(['Manager', 'Sales']);

        $numericTeam = $this->createMock(Team::class);
        $numericTeam->method('getId')->willReturn('123');
        $numericTeam->method('getPositionList')->willReturn(['Manager']);

        $capturedTeamIdWheres = [];
        $teamSb = $this->createMock(RDBSelectBuilder::class);
        $teamSb->method('find')->willReturn(new EntityCollection([$team, $numericTeam]));
        $teamRepo = $this->createMock(RDBRepository::class);
        $teamRepo->method('where')->willReturnCallback(
            static function (array $where) use (&$capturedTeamIdWheres, $teamSb): RDBSelectBuilder {
                $capturedTeamIdWheres[] = $where;

                return $teamSb;
            }
        );
        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Team::class)->willReturn($teamRepo);

        $validator = new $validatorClass($em);
        $vData = new ValidationData(new stdClass());

        $makeUser = function (bool $isNew, mixed $teamsColumns, ?array $fetchedIds = null, ?stdClass $fetchedCols = null): User {
            $u = $this->createMock(User::class);
            $u->method('isNew')->willReturn($isNew);
            $u->method('has')->willReturnCallback(static fn (string $a): bool => $a === 'teamsColumns');
            $u->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'teamsColumns' ? $teamsColumns : null);
            $u->method('hasFetched')->willReturnCallback(static fn (string $a): bool => ($a === 'teamsIds' && $fetchedIds !== null) || ($a === 'teamsColumns' && $fetchedCols !== null));
            $u->method('getFetched')->willReturnCallback(static fn (string $a): mixed => match ($a) {
                'teamsIds' => $fetchedIds,
                'teamsColumns' => $fetchedCols,
                default => null,
            });

            return $u;
        };

        // Unlisted role on create (V1b) & update (V1/V2) -> Failure!
        $this->assertNotNull($validator->validate($makeUser(true, (object) ['team-1' => (object) ['role' => 'InjectedCEO']]), 'teams', $vData));
        $this->assertNotNull($validator->validate($makeUser(false, (object) ['team-1' => (object) ['role' => 'InjectedCEO']]), 'teams', $vData));
        // Unknown team -> Failure!
        $this->assertNotNull($validator->validate($makeUser(true, (object) ['team-unknown' => (object) ['role' => 'Manager']]), 'teams', $vData));
        // Valid listed role & null clear (Ctrl F) -> null (PASS)!
        $this->assertNull($validator->validate($makeUser(true, (object) ['team-1' => (object) ['role' => 'Manager']]), 'teams', $vData));
        $this->assertNull($validator->validate($makeUser(false, (object) ['team-1' => (object) ['role' => null]]), 'teams', $vData));
        // Legacy unchanged role on existing user -> null (PASS)!
        $this->assertNull(
            $validator->validate(
                $makeUser(false, (object) ['team-1' => (object) ['role' => 'LegacyTitle']], ['team-1'], (object) ['team-1' => (object) ['role' => 'LegacyTitle']]),
                'teams',
                $vData
            )
        );

        // R1 #2: Purely numeric Team ID ('123') must be passed as string '123' (not int 123) to Team->where()!
        $capturedTeamIdWheres = [];
        $this->assertNull($validator->validate($makeUser(true, (object) ['123' => (object) ['role' => 'Manager']]), 'teams', $vData));
        $this->assertSame([['id' => ['123']]], $capturedTeamIdWheres, 'R1 #2: Numeric team IDs must stay strings in where([id => ...]) for PostgreSQL/MariaDB parity.');

        // 4. PutTeamUserPosition: empty string normalizes to null, omitted body props don't emit PHP warnings, strict in_array.
        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);
        $targetUser = $this->createMock(User::class);
        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->willReturnMap([
            [User::class, 'u-1', $targetUser],
            [Team::class, 'team-1', $team],
        ]);
        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);

        $updatedRole = 'UNSET';
        $teamUsersRel = $this->createMock(RDBRelation::class);
        $teamUsersRel->method('isRelated')->willReturn(true);
        $teamUsersRel->method('updateColumns')->willReturnCallback(static function (Entity $e, array $cols) use (&$updatedRole): void {
            $updatedRole = $cols['role'];
        });
        $putEm = $this->createMock(EntityManager::class);
        $putEm->method('getRelation')->willReturn($teamUsersRel);

        $putAction = new PutTeamUserPosition($acl, $admin, $entityProvider, $putEm);
        $reqEmptyPos = $this->createMock(Request::class);
        $reqEmptyPos->method('getRouteParam')->with('id')->willReturn('team-1');
        $reqEmptyPos->method('getParsedBody')->willReturn((object) ['id' => 'u-1', 'position' => '']);
        $putAction->process($reqEmptyPos);
        $this->assertNull($updatedRole, 'BUG-67: PutTeamUserPosition must normalize empty string position to null.');

        $reqMissingId = $this->createMock(Request::class);
        $reqMissingId->method('getRouteParam')->with('id')->willReturn('team-1');
        $reqMissingId->method('getParsedBody')->willReturn((object) []);
        $threwMissing = false;
        try {
            $putAction->process($reqMissingId);
        } catch (BadRequest) {
            $threwMissing = true;
        }
        $this->assertTrue($threwMissing, 'PutTeamUserPosition must throw BadRequest cleanly without PHP warnings when id is missing.');

        // 5. IsUserTeam handles new User with teamsColumns (when teamsIds omitted), but rejects explicit teamsIds: [] (R1 #6)!
        $newUserColsOnly = $this->createMock(User::class);
        $newUserColsOnly->method('isNew')->willReturn(true);
        $newUserColsOnly->method('getDefaultTeam')->willReturn(Link::create('team-1'));
        $newUserColsOnly->method('getTeamIdList')->willReturn([]);
        $newUserColsOnly->method('has')->willReturnCallback(static fn (string $a): bool => $a === 'teamsColumns');
        $newUserColsOnly->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'teamsColumns' ? (object) ['team-1' => (object) ['role' => 'Manager']] : null);

        $this->assertNull((new IsUserTeam())->validate($newUserColsOnly, 'defaultTeam', $vData));

        $newUserEmptyIds = $this->createMock(User::class);
        $newUserEmptyIds->method('isNew')->willReturn(true);
        $newUserEmptyIds->method('getDefaultTeam')->willReturn(Link::create('team-1'));
        $newUserEmptyIds->method('getTeamIdList')->willReturn([]);
        $newUserEmptyIds->method('has')->willReturnCallback(static fn (string $a): bool => in_array($a, ['teamsIds', 'teamsColumns'], true));
        $newUserEmptyIds->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'teamsColumns' ? (object) ['team-1' => (object) ['role' => 'Manager']] : []);

        $this->assertNotNull(
            (new IsUserTeam())->validate($newUserEmptyIds, 'defaultTeam', $vData),
            'R1 #6: Explicit empty teamsIds: [] on new User must reject defaultTeamId even when teamsColumns is set.'
        );
    }

    public function testQaW227b04To06RestorerFunctionPrecedenceAttachmentGlobalPkAndRemoveFileLogAndIdThumb(): void
    {
        // 1. W227B-04: DefaultRestorer::isAllowedOrmFunction() must check Functions::FUNCTION_LIST BEFORE converter maps,
        //    AND when platform map unsets ABS/CURRENCY_RATE (absent from both platform & legacy maps), reject them!
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path): mixed => match (implode('.', $path)) {
            'app.orm.platforms.Mysql.functionConverterClassNameMap' => [
                'LOWER' => '', // Built-in Functions::FUNCTION_LIST takes precedence in BaseQueryComposer!
                'VALID_CUSTOM' => 'Custom\\Fn',
                // ABS intentionally omitted (simulating unset.json)
            ],
            default => null,
        });
        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $em = $this->createMock(EntityManager::class);
        $em->method('getPDO')->willReturn($pdo);

        $restorer = new DefaultRestorer($em, $metadata, $this->createMock(RestorerFactory::class));
        $isAllowed = new ReflectionMethod(DefaultRestorer::class, 'isAllowedOrmFunction');

        $this->assertTrue(
            $isAllowed->invoke($restorer, 'LOWER'),
            'W227B-04: Built-in Functions::FUNCTION_LIST (LOWER) takes precedence over converter map matching BaseQueryComposer.'
        );
        $this->assertFalse(
            $isAllowed->invoke($restorer, 'ABS'),
            'W227B-04: Platform converter function ABS removed via unset.json must NOT fall back to hardcoded EXTRA_ORM_FUNCTIONS.'
        );

        // 2. W227B-05: Repositories\Attachment::assertNoExistingStoredFileConflict() checks explicit ID globally (across all storages)!
        $capturedWheres = [];
        $repoEm = $this->createMock(EntityManager::class);
        $repoTm = $this->createMock(TransactionManager::class);
        $repoTm->method('isStarted')->willReturn(false);
        $repoEm->method('getTransactionManager')->willReturn($repoTm);

        $repoSb = $this->createMock(RDBSelectBuilder::class);
        $repoSb->method('limit')->willReturnSelf();
        $repoSb->method('findOne')->willReturn(null);
        $repoInner = $this->createMock(RDBRepository::class);
        $repoInner->method('clone')->willReturnCallback(
            static function (Select $q) use (&$capturedWheres, $repoSb): RDBSelectBuilder {
                $capturedWheres[] = $q->getWhere()->getRaw();

                return $repoSb;
            }
        );
        $repoEm->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($repoInner);
        $repoStorage = $this->createMock(FileStorageManager::class);
        $repoStorage->method('exists')->willReturn(false);

        $refRepo = new ReflectionClass(AttachmentRepository::class);
        /** @var AttachmentRepository $attRepository */
        $attRepository = $refRepo->newInstanceWithoutConstructor();
        (new ReflectionProperty(RDBRepository::class, 'entityManager'))->setValue($attRepository, $repoEm);
        (new ReflectionProperty(AttachmentRepository::class, 'fileStorageManager'))->setValue($attRepository, $repoStorage);

        $s3Att = new Attachment('Attachment', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'sourceId' => ['type' => AttributeType::VARCHAR],
                'storage' => ['type' => AttributeType::VARCHAR],
                'storageFilePath' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $s3Att->set(['id' => 'dup-pk-1', 'sourceId' => '2026/01/file1', 'storage' => 'AwsS3']);

        (new ReflectionMethod(AttachmentRepository::class, 'assertNoExistingStoredFileConflict'))->invoke($attRepository, $s3Att);
        $this->assertCount(2, $capturedWheres);
        $this->assertSame('AwsS3', $capturedWheres[0]['storage'] ?? null);
        $this->assertSame(['id' => 'dup-pk-1'], $capturedWheres[1], 'W227B-05 / R1 #4: Global O(1) PK check must query id without storage filter.');

        // 3. W227B-06: RemoveFile logs warning on Throwable and checks `id*` hierarchical basename in removeThumbs()!
        $logWarnings = [];
        $log = $this->createMock(Log::class);
        $log->method('warning')->willReturnCallback(static function (string $msg) use (&$logWarnings): void {
            $logWarnings[] = $msg;
        });

        $thumbWheres = [];
        $cnt = 0;
        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('where')->willReturnCallback(
            function (array $w) use (&$thumbWheres, &$cnt): RDBSelectBuilder {
                $thumbWheres[] = $w;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('count')->willReturnCallback(static function () use (&$cnt): int {
                    $cnt++;

                    return $cnt === 1 ? 0 : 1;
                });

                return $sb;
            }
        );
        $hookEm = $this->createMock(EntityManager::class);
        $hookEm->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);
        $hookEm->method('getTransactionManager')->willReturn($repoTm);
        $hookMeta = $this->createMock(Metadata::class);
        $hookMeta->method('get')->willReturnCallback(static fn (array $p): mixed => match (implode('.', $p)) {
            'app.image.resizableFileTypeList' => ['image/png'],
            'app.image.sizes' => ['small' => [128, 128]],
            default => null,
        });
        $s3Img = new Attachment('Attachment', [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'sourceId' => ['type' => AttributeType::VARCHAR],
                'storage' => ['type' => AttributeType::VARCHAR],
                'type' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $s3Img->set(['id' => 'img-1', 'sourceId' => '2026/01/pic1', 'storage' => 'AwsS3', 'type' => 'image/png']);

        $okSm = $this->createMock(FileStorageManager::class);
        $okSm->method('exists')->willReturn(false);
        $hookOk = new RemoveFile($hookMeta, $hookEm, $this->createMock(FileManager::class), $okSm);
        $hookOk->afterRemove($s3Img, RemoveOptions::fromAssoc([]));

        $thumbJson = json_encode($thumbWheres[1] ?? [], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"id*"', $thumbJson, 'W227B-06: removeThumbs() must also guard hierarchical `id*` basename matches.');

        $failSm = $this->createMock(FileStorageManager::class);
        $failSm->method('exists')->willThrowException(new RuntimeException('S3 down'));
        $cnt = 0;
        $hookFail = new RemoveFile($hookMeta, $hookEm, $this->createMock(FileManager::class), $failSm);
        if (method_exists($hookFail, 'setLog')) {
            $hookFail->setLog($log);
        }
        $hookFail->afterRemove($s3Img, RemoveOptions::fromAssoc([]));
        $this->assertNotEmpty($logWarnings, 'W227B-06: RemoveFile must log a warning when storage unlink/exists throws.');
    }
}
