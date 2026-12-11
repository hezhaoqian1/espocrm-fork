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

namespace Espo\Tools\Email;

use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Utils\InlineAttachment\InlineAttachmentUtil;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailTemplate;
use Espo\Entities\Preferences;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;

/**
 * @internal
 */
class BodyCheck
{
    private const string FIELD_BODY = 'body';
    private const int MAX_REPLY_ANCESTOR_HOPS = 20;

    /** @var string[] */
    private const array REUSABLE_INLINE_OWNER_TYPE_LIST = [
        EmailTemplate::ENTITY_TYPE,
        Preferences::ENTITY_TYPE,
        'KnowledgeBaseArticle',
    ];

    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
    ) {}

    /**
     * @throws Forbidden
     */
    public function assert(Email $email): void
    {
        if (
            !$email->isAttributeChanged(self::FIELD_BODY) &&
            !$email->isAttributeChanged(Field::IS_HTML)
        ) {
            return;
        }

        if (!$email->isHtml()) {
            return;
        }

        $contents = $email->getBody();
        $previousContents = $email->getFetched(self::FIELD_BODY);

        if (!$email->getFetched(Field::IS_HTML)) {
            $previousContents = null;
        }

        if (!is_string($contents)) {
            return;
        }

        $ids = InlineAttachmentUtil::extractDecodedIds($contents);
        $previousIds = InlineAttachmentUtil::extractAttributeIds($previousContents ?? '');
        $repliedIds = $this->getRepliedEmailAttachmentIds($email);

        foreach (array_diff($ids, $previousIds, $repliedIds) as $id) {
            $attachment = $this->entityManager->getRDBRepositoryByClass(Attachment::class)->getById($id);

            if (!$attachment) {
                continue;
            }

            if ($attachment->getId() !== $id) {
                throw new Forbidden("Not allowed inline attachment '$id'.");
            }

            if ($attachment->isBeingUploaded()) {
                throw new Forbidden("Not allowed inline attachment '$id'. Attachment is still being uploaded.");
            }

            if ($attachment->getRole() !== Attachment::ROLE_INLINE_ATTACHMENT) {
                throw new Forbidden("Not allowed inline attachment '$id'. Not inline attachment record.");
            }

            if (!$this->acl->checkEntityRead($attachment)) {
                throw new Forbidden("No access to inline attachment '$id'.");
            }

            $emailId = $email->hasId() ? $email->getId() : null;

            $parentType = self::normalizeNullableString($attachment->getParentType());
            $parentId = self::normalizeNullableString($attachment->getParentId());
            $relatedType = self::normalizeNullableString($attachment->getRelatedType());
            $relatedId = self::normalizeNullableString($attachment->getRelatedId());

            $boundToOtherEmail =
                (
                    $parentType === Email::ENTITY_TYPE &&
                    $parentId !== null &&
                    $parentId !== $emailId
                ) ||
                (
                    $relatedType === Email::ENTITY_TYPE &&
                    $relatedId !== null &&
                    $relatedId !== $emailId
                );

            if ($boundToOtherEmail) {
                throw new Forbidden("Not allowed inline attachment '$id'. Already bound to another email.");
            }

            if (
                !self::isAllowedOwnerSide($parentType, $parentId) ||
                !self::isAllowedOwnerSide($relatedType, $relatedId)
            ) {
                throw new Forbidden("Not allowed inline attachment '$id'. Already bound to another record.");
            }
        }
    }

    /**
     * @return string[]
     */
    private function getRepliedEmailAttachmentIds(Email $email): array
    {
        $replied = $email->getReplied();
        $repliedIdRaw = $email->get('repliedId');

        if (
            !$replied ||
            !is_string($repliedIdRaw) ||
            $replied->getId() !== $repliedIdRaw ||
            !$replied->isHtml() ||
            (bool) $replied->get('isSystem') ||
            !$this->acl->checkEntityRead($replied)
        ) {
            return [];
        }

        $ids = InlineAttachmentUtil::extractAttributeIds($replied->getBody() ?? '');

        if (!$ids) {
            return [];
        }

        $requestedIdMap = array_fill_keys($ids, true);
        $repliedId = $replied->getId();

        $attachments = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->where([Attribute::ID => $ids])
            ->find();

        $allowedIds = [];
        /** @var array<string, array{valid: bool, inlineIds: array<string, true>, nextRepliedId: ?string}> $ancestorCache */
        $ancestorCache = [];

        foreach ($attachments as $attachment) {
            $attId = $attachment->getId();

            if (!isset($requestedIdMap[$attId]) || $attachment->isBeingUploaded()) {
                continue;
            }

            $parentType = self::normalizeNullableString($attachment->getParentType());
            $parentId = self::normalizeNullableString($attachment->getParentId());
            $relatedType = self::normalizeNullableString($attachment->getRelatedType());
            $relatedId = self::normalizeNullableString($attachment->getRelatedId());

            $ownerEmailId = self::resolveSingleEmailOwnerId($parentType, $parentId, $relatedType, $relatedId);

            if ($ownerEmailId !== null) {
                $isValidRole = in_array(
                    $attachment->getRole(),
                    [Attachment::ROLE_INLINE_ATTACHMENT, Attachment::ROLE_ATTACHMENT],
                    true
                );

                if (!$isValidRole || !$this->acl->checkEntityRead($attachment)) {
                    continue;
                }

                if ($ownerEmailId === $repliedId) {
                    $allowedIds[] = $attId;

                    continue;
                }

                if (!$replied->isImported()) {
                    $nextRaw = $replied->get('repliedId');
                    $nextRepliedId = is_string($nextRaw) && $nextRaw !== '' ? $nextRaw : null;

                    if (
                        $nextRepliedId !== null &&
                        $this->isReadableEmailAncestorReferencingAttachment(
                            $ownerEmailId,
                            $attId,
                            $nextRepliedId,
                            $repliedId,
                            $ancestorCache
                        )
                    ) {
                        $allowedIds[] = $attId;
                    }
                }

                continue;
            }

            if (
                !$replied->isImported() &&
                $attachment->getRole() === Attachment::ROLE_INLINE_ATTACHMENT &&
                self::isReusableTemplateOrSignatureOwner($parentType, $parentId, $relatedType, $relatedId)
            ) {
                $allowedIds[] = $attId;
            }
        }

        return $allowedIds;
    }

    /**
     * Resolve the unique Email ID owning $attachment if and only if at least one side is bound to an Email
     * and the other side is either empty (null/null) or bound to the exact same Email ID.
     */
    private static function resolveSingleEmailOwnerId(
        ?string $parentType,
        ?string $parentId,
        ?string $relatedType,
        ?string $relatedId,
    ): ?string {
        $parentIsEmail = $parentType === Email::ENTITY_TYPE && $parentId !== null;
        $relatedIsEmail = $relatedType === Email::ENTITY_TYPE && $relatedId !== null;

        if (!$parentIsEmail && !$relatedIsEmail) {
            return null;
        }

        if ($parentIsEmail && $relatedIsEmail) {
            return $parentId === $relatedId ? $parentId : null;
        }

        if ($parentIsEmail) {
            return ($relatedType === null && $relatedId === null) ? $parentId : null;
        }

        return ($parentType === null && $parentId === null) ? $relatedId : null;
    }

    /**
     * @param array<string, array{valid: bool, inlineIds: array<string, true>, nextRepliedId: ?string}> $ancestorCache
     */
    private function isReadableEmailAncestorReferencingAttachment(
        string $ownerEmailId,
        string $attachmentId,
        string $startAncestorId,
        string $rootRepliedId,
        array &$ancestorCache,
    ): bool {
        $currentId = $startAncestorId;
        /** @var array<string, true> $visited */
        $visited = [$rootRepliedId => true];

        while (
            $currentId !== null &&
            count($visited) < self::MAX_REPLY_ANCESTOR_HOPS &&
            !isset($visited[$currentId])
        ) {
            $visited[$currentId] = true;

            if (!array_key_exists($currentId, $ancestorCache)) {
                $hop = $this->entityManager->getEntityById(Email::ENTITY_TYPE, $currentId);

                if (
                    $hop instanceof Email &&
                    $hop->getId() === $currentId &&
                    !(bool) $hop->get('isSystem') &&
                    $hop->isHtml() &&
                    $this->acl->checkEntityRead($hop)
                ) {
                    $nextRaw = $hop->get('repliedId');
                    $nextId = is_string($nextRaw) && $nextRaw !== '' ? $nextRaw : null;

                    $ancestorCache[$currentId] = [
                        'valid' => true,
                        'inlineIds' => array_fill_keys(
                            InlineAttachmentUtil::extractAttributeIds($hop->getBody() ?? ''),
                            true
                        ),
                        'nextRepliedId' => $nextId,
                    ];
                } else {
                    $ancestorCache[$currentId] = [
                        'valid' => false,
                        'inlineIds' => [],
                        'nextRepliedId' => null,
                    ];
                }
            }

            $entry = $ancestorCache[$currentId];

            if (!$entry['valid'] || !isset($entry['inlineIds'][$attachmentId])) {
                return false;
            }

            if ($currentId === $ownerEmailId) {
                return true;
            }

            $currentId = $entry['nextRepliedId'];
        }

        return false;
    }

    private static function normalizeNullableString(?string $value): ?string
    {
        return $value !== null && $value !== '' ? $value : null;
    }

    private static function isAllowedOwnerSide(?string $type, ?string $id): bool
    {
        if ($type === null) {
            return $id === null;
        }

        return $type === Email::ENTITY_TYPE || in_array($type, self::REUSABLE_INLINE_OWNER_TYPE_LIST, true);
    }

    private static function isReusableTemplateOrSignatureOwner(
        ?string $parentType,
        ?string $parentId,
        ?string $relatedType,
        ?string $relatedId,
    ): bool {
        $parentReusable =
            $parentType !== null &&
            $parentId !== null &&
            in_array($parentType, self::REUSABLE_INLINE_OWNER_TYPE_LIST, true);
        $relatedReusable =
            $relatedType !== null &&
            $relatedId !== null &&
            in_array($relatedType, self::REUSABLE_INLINE_OWNER_TYPE_LIST, true);

        if (!$parentReusable && !$relatedReusable) {
            return false;
        }

        $parentOk = $parentReusable || ($parentType === null && $parentId === null);
        $relatedOk = $relatedReusable || ($relatedType === null && $relatedId === null);

        return $parentOk && $relatedOk;
    }
}
