# EspoCRM 10.1.4 Background Jobs ACL & User-Context Audit

**Status**: Complete (`ai-lab/hardening` @ `a3ff83aa40`, 2026-11-29)  
**Scope**: All **37 concrete Job classes** (plus `1` abstract base class `AbstractQueueJob`) under `application/Espo/`.

---

## 1. Executive Summary

EspoCRM's cron runner (`SetupSystemUser`) executes all background jobs inside a container authenticated as the privileged `system` user (`isAdmin = true`, unrestricted root `Acl`). Any background job that acts on behalf of a human/API user—or delivers CRM data to a recipient—without explicitly re-resolving the target user, verifying active/portal state, binding per-user `AclManager` / `Language` / `DateTime` / `Preferences`, and checking record/field ACL leaks data or executes unauthorized mutations under `system` privileges.

Across the hardening series (`b3c895a663` through `a3ff83aa40`), all **37 concrete Job classes** were audited and classified:

| Classification | Count | Summary |
|---|---:|---|
| **User-bound / ACL-enforced Jobs** | **13** | All 13 hardened (including all 8 high-risk user-context jobs + `MassAction`, `Export`, `Import\RunIdle`, `AutoFollow`, and `SendAccessInfo` target-state guard). **0 high-risk gaps remaining.** |
| **User-account-scoped polling Jobs** | **1** | `CheckEmailAccounts` — owner active & non-portal state enforced at execution time (`PersonalAccount\Account`). |
| **System-only by design** | **23** | Global maintenance, queue dispatching, metadata/cache rebuild, storage, or unauthenticated public lead-capture jobs; no per-user ACL applies (supporting infra hardened where needed). |
| **Total concrete Job classes** | **37** | (+ `1` abstract base class: `Espo\Core\Job\Job\Jobs\AbstractQueueJob`). |

---

## 2. User-Bound / ACL-Enforced Jobs (`13` Concrete Classes)

Every job in this table either acts on behalf of a requesting/acting user or renders/delivers tenant-scoped CRM records to specific users. All 13 have been hardened with real-MariaDB regression tests and Red-Team `APPROVE`.

| # | Concrete Job Class | Primary Implementation Path | User Binding, ACL & Atomicity Controls | Hardening Commits | QA Bugs Closed |
|---:|---|---|---|---|---|
| 1 | `Espo\Classes\Jobs\ProcessWebhookQueue` | `application/Espo/Core/Webhook/Queue.php` | Rejects missing/inactive/portal webhook owners; validates scope/entity read & `fieldUpdate` field-level read ACL; cleans up blocked queue items; safely handles `NULL` `entity_type`. | `5a5fb113d2`, `f406140410` | `BUG-15` (`JOB-06`) |
| 2 | `Espo\Classes\Jobs\SendScheduledEmails` | `application/Espo/Classes/Jobs/SendScheduledEmails.php`, `application/Espo/Tools/Email/SendService.php` | Atomic `Draft -> Sending` claim with `sendAt` recheck; enforces `isActive()`, `!isPortal()`, `Email` `ACTION_CREATE`, `checkEntityEdit` (preserving own-draft compat), and `checkEntityRead`; binds `SendService` to acting `User`/`Acl`; persists `MODIFIED_BY_ID`; `processFail()` recovers post-SMTP `Sending -> Sent` and clears `sendAt` on real `Draft` failures. | `5a5fb113d2`, `f406140410` | `BUG-21` (`JOB-07`) |
| 3 | `Espo\Classes\Jobs\SendEmailNotifications` | `application/Espo/Tools/EmailNotification/Processor.php`, `application/Espo/Core/Htmlizer/HtmlizerFactory.php` | Replaced shared `create(true)` (ACL-bypassing) Htmlizer with per-user `HtmlizerFactory::createForUser($user)`; enforces `isActive()`, portal `isInternal`, parent `checkEntityStream` + `checkEntityRead`, related/Email read ACL, active portal resolution (`resolveActivePortal()`), and field-level ACL on `name`/`subject`/`superParent`/`Email.from`/`personEntity`. | `46f4d2d9e6` | `BUG-22` (`JOB-10`) |
| 4 | `Espo\Tools\EmailNotification\Jobs\NotifyAboutAssignment` | `application/Espo/Tools/EmailNotification/AssignmentProcessor.php`, `application/Espo/Core/Htmlizer/HtmlizerFactory.php` | Removed `create(true)` Htmlizer; enforces `isActive()`, `!isPortal()`, `assignedUsers` link-multiple membership, `checkEntityRead()`, per-user `HtmlizerFactory::createForUser($user)`, and ACL-guarded `loadParentNameFields()`. | `46f4d2d9e6` | `BUG-23` |
| 5 | `Espo\Modules\Crm\Jobs\SendEmailReminders` | `application/Espo/Modules/Crm/Tools/Reminder/Sender/EmailReminder.php`, `application/Espo/Core/Htmlizer/HtmlizerFactory.php` | Checks `hasRepository()`, `isActive()`, `!isPortal()`, and `ACTION_READ` via `UserAclManagerProvider`; binds user/system-default `Language` (`QUALIFIER_DEFAULT`) and renders via `HtmlizerFactory::createForUser($user)`. | `46f4d2d9e6` | `BUG-16` (ch.2, `JOB-08`) |
| 6 | `Espo\Modules\Crm\Jobs\SubmitPopupReminders` | `application/Espo/Modules/Crm/Jobs/SubmitPopupReminders.php`, `application/Espo/Modules/Crm/Tools/Reminder/PopupNotificationsProvider.php` | Enforces `isActive()`, `!isPortal()`, and `ACTION_READ` in both background job and HTTP provider; deletes stale unauthorized reminders; gates `name` and `$dateField` (`Task` defaults to `dateEnd`) via field-level read ACL. | `46f4d2d9e6` | `BUG-16` (ch.1, `JOB-08`) |
| 7 | `Espo\Modules\Crm\Jobs\ProcessMassEmail` | `application/Espo/Modules/Crm/Tools/MassEmail/QueueCreator.php`, `SendingProcessor.php`, `Service.php`, `application/Espo/Tools/EmailTemplate/Processor.php`, `EntityMapProvider.php` | Atomic `TransactionManager::run()` + `FOR UPDATE` `Pending` queue creation; atomic `Pending -> Sending` item claim; resolves acting user preferring non-system `modifiedById` (`withDeleted()` fail-closed so deleted modifiers never escalate back to Admin `createdById`) and preserves `modifiedById` via `SaveOption::SKIP_MODIFIED_BY`; enforces active/non-portal + read ACL on `MassEmail`, `Campaign`, `EmailTemplate`, `TargetList`, and targets (`emailAddress` field read) while keeping `excludingTargetLists` unfiltered for legal/GDPR suppression; switched template rendering to `withApplyAcl(true)` + user binding + `$entityHash` ACL filtering; marks malformed/throwing items `Failed` and persists `Sent` immediately post-SMTP; scopes `processTest()` to exact created item IDs. | `a3ff83aa40` | `BUG-24` |
| 8 | `Espo\Tools\Stream\Jobs\ControlFollowers` | `application/Espo/Tools/Stream/Jobs/ControlFollowers.php`, `application/Espo/Tools/Stream/HookProcessor.php` | Queries `StreamSubscription` directly (instead of filtering `user.isActive = 1`); enforces `UserAclManagerProvider` + `checkEntityStream` + `checkEntityRead` for both internal and portal users (removed `if ($user->isPortal()) continue;`); purges inactive, unauthorized, and deleted/missing user subscriptions; `HookProcessor::afterSaveStreamNotNew2()` auto-schedules `ControlFollowers` on `accountId`/`accountsIds`/`contactId`/`contactsIds` changes. | `a3ff83aa40` | `BUG-25` (`JOB-09`) |
| 9 | `Espo\Tools\Stream\Jobs\AutoFollow` | `application/Espo/Tools/Stream/Jobs/AutoFollow.php`, `application/Espo/Tools/Stream/Service.php`, `application/Espo/Tools/Notification/Service.php` | Enforces `hasRepository()`, `isActive()`, and `UserAclManagerProvider` `checkEntityStream` + `checkEntityRead` before following or notifying; `Notification\Service` enforces active user, portal `isInternal`, portal `Email` read ACL, internal no-parent `Note` read ACL, `superParent` ACL on `isSuper`, active portal matching on `TARGET_PORTALS`, and sends WebSocket pings only to notified users. | `a3ff83aa40` | — (depth hardening) |
| 10 | `Espo\Core\MassAction\Jobs\Process` | `application/Espo/Core/MassAction/Jobs/Process.php`, `application/Espo/Core/MassAction/MassActionFactory.php`, `application/Espo/Core/Record/ServiceFactory.php` | Atomic `Pending -> Running` claim + `entityType` check; `getUser()`/`getParams()` inside `try/catch`; rejects missing/inactive/portal users and re-checks disabled mass-action rules & scope ACL; binds requesting `User`, `Acl`, `AclManager`, and `Preferences` at construction time (`Record\ServiceFactory::createForUser()` + `AssignmentCheckerFactory` + `Formula\FunctionFactory` + `AclManager` scope-aware cache). | `0189a33a64`, `0bf66fe658`, `cc6a543383`, `cd2794f24d`, `f406140410` | `BUG-12` (`JOB-03`) |
| 11 | `Espo\Tools\Export\Jobs\Process` | `application/Espo/Tools/Export/Jobs/Process.php`, `application/Espo/Tools/Export/Factory.php`, `Export.php` | Atomic `Pending -> Running` (`deleted = false`) claim; `getUser()` inside `try/catch` rejecting missing/inactive/portal users; re-verifies `config.exportDisabled`, `Permission::EXPORT`, scope `ACTION_READ`, and `recordDefs.*.exportDisabled`; binds requesting `User`, `Acl`, `AclManager` (via `UserAclManagerProvider`), `Preferences`, `Language` (portal-aware), and `DateTime` through all format processors and cell preparators. | `086ea5236b`, `f406140410` | `BUG-08` |
| 12 | `Espo\Tools\Import\Jobs\RunIdle` | `application/Espo/Tools/Import/Jobs/RunIdle.php`, `application/Espo/Tools/Import/Import.php`, `Service.php` | Atomic `Pending -> In Process` claim; validates stored `entityType`/`fileId`; non-nullable `AclManager` DI; rejects inactive/portal users and re-checks `Import` scope + target entity ACL; stamps importing user into `SaveOption::CREATED_BY_ID` and `MODIFIED_BY_ID` (avoiding spurious updates); `Import\Service::importById()` forces `idleMode = false` for synchronous resume; `revert()`/`removeDuplicates()` enforce target `ACTION_DELETE`. | `b3c895a663`, `0bf66fe658`, `cd2794f24d`, `a3ff83aa40` | `BUG-06`, `BUG-07`, `BUG-20` (`JOB-04`) |
| 13 | `Espo\Tools\UserSecurity\Password\Jobs\SendAccessInfo` | `application/Espo/Tools/UserSecurity/Password/Jobs/SendAccessInfo.php`, `Service.php`, `RecoveryService.php` | Target-user state & role guard: rejects inactive, API, `system`, and `super-admin` users and validates/creates `PasswordChangeRequest` *before* mutating the target user's password hash (rolling back request on failure). | `5a5fb113d2` | `BUG-26` |

---

## 3. User-Account-Scoped Polling Job (`1` Concrete Class)

| # | Concrete Job Class | Primary Implementation Path | Controls Applied | Hardening Commits |
|---:|---|---|---|---|
| 14 | `Espo\Classes\Jobs\CheckEmailAccounts` | `application/Espo/Classes/Jobs/CheckEmailAccounts.php`, `application/Espo/Core/Mail/Account/PersonalAccount/Account.php` | Background IMAP polling iterates configured `EmailAccount` records; `PersonalAccount\Account::isAvailableForFetching()` and `isAvailableForSending()` (plus `SendService::getUserSmtpParams()`) re-verify at execution time that the owning `User` exists, `isActive()`, and `!isPortal()`. | `5a5fb113d2`, `f406140410` |

---

## 4. System-Only Jobs by Design (`23` Concrete Classes + `1` Abstract Base)

These jobs perform global system maintenance, queue scheduling, external synchronization, or unauthenticated public workflows where no individual requesting user context exists.

| # | Concrete Job Class | File Path | Why System-Only by Design | Related Infra Hardening / Adjacent Notes |
|---:|---|---|---|---|
| 15 | `Espo\Classes\Jobs\AuthTokenControl` | `application/Espo/Classes/Jobs/AuthTokenControl.php` | Global expiration of stale `AuthToken` sessions across all users. | Hardened in `cc6a543383` (`AND` -> `OR` lifetime/idle check + explicit UTC, closes `BUG-10`). |
| 16 | `Espo\Classes\Jobs\CheckInboundEmails` | `application/Espo/Classes/Jobs/CheckInboundEmails.php` | Polls shared group `InboundEmail` mailboxes (not owned by a single user). | Group accounts have no personal user ACL context. |
| 17 | `Espo\Classes\Jobs\CheckNewExtensionVersion` | `application/Espo/Classes/Jobs/CheckNewExtensionVersion.php` | Delegates to global extension version check (`AdminNotifications`). | System-level version metadata check. |
| 18 | `Espo\Classes\Jobs\CheckNewVersion` | `application/Espo/Classes/Jobs/CheckNewVersion.php` | Delegates to global EspoCRM release check (`AdminNotifications`). | System-level version metadata check. |
| 19 | `Espo\Classes\Jobs\Cleanup` | `application/Espo/Classes/Jobs/Cleanup.php` | Global retention cleanup of logs, jobs, deleted rows, orphan attachments, notifications, audit records. | System housekeeping only. |
| 20 | `Espo\Classes\Jobs\Dummy` | `application/Espo/Classes/Jobs/Dummy.php` | No-op placeholder job. | No data access or side effects. |
| 21 | `Espo\Classes\Jobs\SyncCurrencyRates` | `application/Espo/Classes/Jobs/SyncCurrencyRates.php` | Global exchange-rate synchronization into `currency` table & config cache. | Hardened in `2dbd819190` (real `FOR UPDATE` lock, pre-cache clear, rate bounds & fixed-point formatting). |
| 22 | `Espo\Core\Job\Job\Jobs\ProcessJobGroup` | `application/Espo/Core/Job/Job/Jobs/ProcessJobGroup.php` | Internal job-queue dispatcher for grouped jobs. | Queue/runner hardened in `5a5fb113d2` (`QueueUtil::removePendingJobDuplicates` closes `BUG-11`; `JobRunner` preserves exception/log). |
| 23 | `Espo\Core\Job\Job\Jobs\ProcessJobQueueE0` | `application/Espo/Core/Job/Job/Jobs/ProcessJobQueueE0.php` | Internal queue worker extending `AbstractQueueJob` (`QueueName::E0`). | Same queue/runner infra (`5a5fb113d2`). |
| 24 | `Espo\Core\Job\Job\Jobs\ProcessJobQueueQ0` | `application/Espo/Core/Job/Job/Jobs/ProcessJobQueueQ0.php` | Internal queue worker extending `AbstractQueueJob` (`QueueName::Q0`). | Same queue/runner infra (`5a5fb113d2`). |
| 25 | `Espo\Core\Job\Job\Jobs\ProcessJobQueueQ1` | `application/Espo/Core/Job/Job/Jobs/ProcessJobQueueQ1.php` | Internal queue worker extending `AbstractQueueJob` (`QueueName::Q1`). | Same queue/runner infra (`5a5fb113d2`). |
| 26 | `Espo\Modules\Crm\Jobs\ControlKnowledgeBaseArticleStatus` | `application/Espo/Modules/Crm/Jobs/ControlKnowledgeBaseArticleStatus.php` | Global lifecycle transition marking expired `KnowledgeBaseArticle` rows `Archived`. | Global time-based rule; no user context. |
| 27 | `Espo\Tools\AdminNotifications\Jobs\CheckNewExtensionVersion` | `application/Espo/Tools/AdminNotifications/Jobs/CheckNewExtensionVersion.php` | Fetches global extension updates and notifies admins. | Global metadata check. |
| 28 | `Espo\Tools\AdminNotifications\Jobs\CheckNewVersion` | `application/Espo/Tools/AdminNotifications/Jobs/CheckNewVersion.php` | Fetches global EspoCRM release info and notifies admins. | Global metadata check. |
| 29 | `Espo\Tools\App\Jobs\ClearCache` | `application/Espo/Tools/App/Jobs/ClearCache.php` | Clears global application data cache. | System maintenance only. |
| 30 | `Espo\Tools\App\Jobs\Rebuild` | `application/Espo/Tools/App/Jobs/Rebuild.php` | Rebuilds global metadata & DB schema. | System maintenance only. |
| 31 | `Espo\Tools\Attachment\Jobs\MoveToStorage` | `application/Espo/Tools/Attachment/Jobs/MoveToStorage.php` | Migrates attachment binaries between storage backends. | Storage-layer maintenance; preserves existing ACL/metadata. |
| 32 | `Espo\Tools\Attachment\Jobs\RemoveUploadDirFile` | `application/Espo/Tools/Attachment/Jobs/RemoveUploadDirFile.php` | Removes unreferenced file from upload directory after delay. | Storage-layer garbage collection. |
| 33 | `Espo\Tools\LeadCapture\Jobs\OptInConfirmation` | `application/Espo/Tools/LeadCapture/Jobs/OptInConfirmation.php` | Sends double opt-in confirmation email for public web-form lead capture. | Unauthenticated public lead-capture flow; no CRM user session. |
| 34 | `Espo\Tools\OAuthServer\Jobs\OAuthServerControl` | `application/Espo/Tools/OAuthServer/Jobs/OAuthServerControl.php` | Purges expired OAuth2 access tokens, refresh tokens, and auth codes. | Global token table housekeeping (adjacent OAuth2 revocation/active checks tracked under `BUG-27`/`BUG-28`). |
| 35 | `Espo\Tools\Pdf\Jobs\RemoveMassFile` | `application/Espo/Tools/Pdf/Jobs/RemoveMassFile.php` | Deletes expired mass-PDF export zip attachments. | Scheduled temp-file cleanup (PDF generation ACL hardened in `4bacf9aaf9` & `f406140410`). |
| 36 | `Espo\Tools\Stream\Jobs\ProcessNoteAcl` | `application/Espo/Tools/Stream/Jobs/ProcessNoteAcl.php` | System-level precomputation of `note_user`/`note_team` ACL join tables for notes. | System ACL indexer (adjacent non-user-context window coupling `JOB-05` tracked separately). |
| 37 | `Espo\Tools\UserSecurity\Password\Jobs\RemoveRecoveryRequest` | `application/Espo/Tools/UserSecurity/Password/Jobs/RemoveRecoveryRequest.php` | Deletes expired `PasswordChangeRequest` records after TTL. | Global cleanup (adjacent server-side recovery expiry & active-user check tracked under `BUG-29`). |

*(Abstract base class counted separately: `Espo\Core\Job\Job\Jobs\AbstractQueueJob` at `application/Espo/Core/Job/Job/Jobs/AbstractQueueJob.php`.)*

---

## 5. Standard Hardening Patterns for Future Background Jobs

Any new background job that touches user-owned or tenant-scoped CRM data **MUST** follow these established guardrails:

1. **Re-resolve the acting/target `User` at execution time inside `try/catch`**: Never trust permissions checked only at schedule time. Always re-check `$user->isActive()`, and check `!$user->isPortal()` unless the workflow explicitly supports Portal users.
2. **Use `UserAclManagerProvider::get($user)` (never inject internal `AclManager` alone for portal-capable flows)**: `UserAclManagerProvider` returns `Portal\AclManager` bound to `resolveActivePortal($user)` (filtering `isActive = true`) and throws `NotAvailable` for portal users with no active portal.
3. **Never render templates with `HtmlizerFactory::create(true)` or `EmailTemplate\Processor` `withApplyAcl(false)`**: Always bind the recipient or acting user via `HtmlizerFactory::createForUser($user)` (which also isolates `Language` and `DateTime` per user) or `EmailTemplate\Params::create()->withApplyAcl(true)` with `TemplateData::create()->withUser($user)`.
4. **Bind `User`, `Acl`, `AclManager`, and `Preferences` at service construction time**: Use `Record\ServiceFactory::createForUser()` or `InjectableFactory::createWithBinding()` so constructor-injected sub-services (`AssignmentChecker`, `LinkChecker`, `Formula`, `SendService`, `Export`) never capture the root container's `system` user.
5. **Claim work atomically and preserve audit attribution**: Use `UPDATE ... WHERE id = ? AND status = 'Pending' AND deleted = 0` (or `TransactionManager::run()` + `forUpdate()`) to prevent duplicate processing across concurrent workers; pass `SaveOption::CREATED_BY_ID` / `MODIFIED_BY_ID` when acting on a user's behalf, or `SaveOption::SKIP_MODIFIED_BY => true` on background status transitions so `modifiedById` is not clobbered with `'system'`.
