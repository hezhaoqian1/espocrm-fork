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

namespace Espo\Tools\DataPrivacy;

use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Di;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Date as DateField;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\FieldProcessing\EmailAddress\AccessChecker as EmailAddressAccessChecker;
use Espo\Core\FieldProcessing\PhoneNumber\AccessChecker as PhoneNumberAccessChecker;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\SthCollection;
use InvalidArgumentException;
use stdClass;

class Erasor implements

    Di\AclAware,
    Di\AclManagerAware,
    Di\MetadataAware,
    Di\ServiceFactoryAware,
    Di\EntityManagerAware,
    Di\FieldUtilAware,
    Di\UserAware
{
    use Di\AclSetter;
    use Di\AclManagerSetter;
    use Di\MetadataSetter;
    use Di\ServiceFactorySetter;
    use Di\EntityManagerSetter;
    use Di\FieldUtilSetter;
    use Di\UserSetter;

    public function __construct(
        private RecordServiceContainer $recordServiceContainer,
        private EmailAddressAccessChecker $emailAddressAccessChecker,
        private PhoneNumberAccessChecker $phoneNumberAccessChecker,
    ) {}

    /**
     * @param string[] $fieldList
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     */
    public function erase(string $entityType, string $id, array $fieldList): void
    {
        if ($this->acl->getPermissionLevel(Permission::DATA_PRIVACY) === Table::LEVEL_NO) {
            throw new Forbidden();
        }

        if (!$this->metadata->get(['scopes', $entityType, 'entity'])) {
            throw new BadRequest("Entity type '$entityType' does not exist.");
        }

        if (!$this->acl->tryCheck($entityType, Table::ACTION_EDIT)) {
            throw new Forbidden("No edit access.");
        }

        $service = $this->recordServiceContainer->get($entityType);

        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->tryCheck($entity, Table::ACTION_EDIT)) {
            throw new Forbidden("No edit access.");
        }

        $fieldList = array_values(array_unique($fieldList));

        if ($fieldList === []) {
            return;
        }

        $forbiddenFieldList = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_EDIT);
        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_EDIT);
        $forbiddenLinkList = $this->acl->getScopeForbiddenLinkList($entityType, Table::ACTION_EDIT);
        $forbiddenLinkAttributeMap = $this->getForbiddenLinkAttributeMap($entityType, $forbiddenLinkList);
        $readOnlyAfterCreateAttributeMap = $this->getReadOnlyAfterCreateAttributeMap($entityType);

        foreach ($fieldList as $field) {
            if (
                in_array($field, $forbiddenFieldList, true) ||
                in_array($field, $forbiddenLinkList, true)
            ) {
                throw new Forbidden("Field '$field' is forbidden to edit.");
            }

            $fieldAttributeList = $this->fieldUtil->getAttributeList($entityType, $field);

            foreach ($fieldAttributeList as $attribute) {
                if (in_array($attribute, $forbiddenAttributeList, true)) {
                    throw new Forbidden("Field '$field' is forbidden to edit.");
                }
            }

            $fieldType = $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'type']);

            if (!$fieldType) {
                throw new BadRequest("Field '$field' does not exist.");
            }

            if (
                ($fieldType === FieldType::EMAIL && in_array(Link::EMAIL_ADDRESSES, $forbiddenLinkList, true)) ||
                ($fieldType === FieldType::PHONE && in_array(Link::PHONE_NUMBERS, $forbiddenLinkList, true))
            ) {
                throw new Forbidden("Field '$field' is forbidden to edit.");
            }

            foreach ($fieldAttributeList as $attribute) {
                if (isset($forbiddenLinkAttributeMap[$attribute])) {
                    throw new Forbidden("Field '$field' is forbidden to edit.");
                }
            }

            if ($this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'readOnlyAfterCreate'])) {
                throw new Forbidden("Field '$field' is forbidden to edit.");
            }

            foreach ($fieldAttributeList as $attribute) {
                if (isset($readOnlyAfterCreateAttributeMap[$attribute])) {
                    throw new Forbidden("Field '$field' is forbidden to edit.");
                }
            }
        }

        $service->loadAdditionalFields($entity);

        $fieldUtil = $this->fieldUtil;

        $eraseEmail = false;
        $erasePhone = false;
        /** @var string[] $fileAttachmentIdList */
        $fileAttachmentIdList = [];
        /** @var string[] $attachmentMultipleFieldList */
        $attachmentMultipleFieldList = [];
        /** @var string[] $noSaveLinkMultipleFieldList */
        $noSaveLinkMultipleFieldList = [];

        foreach ($fieldList as $field) {
            $type = $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'type']);

            if ($type === FieldType::EMAIL && $entity->hasRelation(Link::EMAIL_ADDRESSES)) {
                $eraseEmail = true;
                $entity->clear($field);
                $entity->clear($field . 'Data');

                continue;
            }

            if ($type === FieldType::PHONE && $entity->hasRelation(Link::PHONE_NUMBERS)) {
                $erasePhone = true;
                $entity->clear($field);
                $entity->clear($field . 'Data');

                continue;
            }

            if ($type === FieldType::LINK_MULTIPLE) {
                $isNoSave = (bool) $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'noSave']);

                if ($isNoSave && $entity->hasRelation($field)) {
                    $noSaveLinkMultipleFieldList[] = $field;
                    $entity->clear($field . 'Ids');
                } else {
                    $entity->set($field . 'Ids', []);
                }

                $entity->clear($field . 'Names');
                $entity->clear($field . 'Columns');

                continue;
            }

            if ($type === FieldType::ATTACHMENT_MULTIPLE) {
                $attachmentMultipleFieldList[] = $field;
                $entity->clear($field . 'Ids');
                $entity->clear($field . 'Names');
                $entity->clear($field . 'Types');

                if ($entityType === Email::ENTITY_TYPE && $field === 'attachments') {
                    $entity->set('hasAttachment', false);
                }

                continue;
            }

            if ($type === FieldType::FILE || $type === FieldType::IMAGE) {
                $attachmentId = $entity->get($field . 'Id');

                if (is_string($attachmentId) && $attachmentId !== '') {
                    $fileAttachmentIdList[] = $attachmentId;
                }

                $entity->clear($field . 'Name');
            }

            $attributeList = $fieldUtil->getActualAttributeList($entityType, $field);

            foreach ($attributeList as $attribute) {
                $entity->set(
                    $attribute,
                    $this->getErasedAttributeValue($entity, $entityType, $field, $attribute, $type)
                );
            }

            foreach ($fieldUtil->getNotActualAttributeList($entityType, $field) as $notActualAttribute) {
                $entity->clear($notActualAttribute);
            }
        }

        $this->entityManager->saveEntity($entity, [
            SaveOption::SKIP_AUDITED => true,
            SaveOption::NO_STREAM => true,
        ]);

        if ($eraseEmail) {
            $this->eraseEmailAddresses($entity);
        }

        if ($erasePhone) {
            $this->erasePhoneNumbers($entity);
        }

        foreach ($noSaveLinkMultipleFieldList as $field) {
            $this->unrelateAllLinkMultiple($entity, $field);
        }

        foreach ($attachmentMultipleFieldList as $field) {
            if (!$entity->hasRelation($field)) {
                continue;
            }

            $this->eraseAttachmentMultiple($entity, $field);
        }

        foreach (array_unique($fileAttachmentIdList) as $attachmentId) {
            $attachment = $this->entityManager->getEntityById(Attachment::ENTITY_TYPE, $attachmentId);

            if ($attachment) {
                $this->entityManager->removeEntity($attachment);
            }
        }
    }

    private function eraseEmailAddresses(Entity $entity): void
    {
        $relation = $this->entityManager->getRelation($entity, Link::EMAIL_ADDRESSES);

        /** @var EntityCollection<EmailAddress>|SthCollection<EmailAddress> $emailAddresses */
        $emailAddresses = $relation->find();

        $emailAddressList = $emailAddresses instanceof SthCollection
            ? iterator_to_array($emailAddresses, false)
            : $emailAddresses;

        $unrelated = false;
        /** @var EmailAddress[] $keptList */
        $keptList = [];

        foreach ($emailAddressList as $emailAddress) {
            if ($this->emailAddressAccessChecker->checkEdit($this->user, $emailAddress, $entity)) {
                $emailAddress->set(Field::NAME, 'ERASED:' . $emailAddress->getId());
                $emailAddress->setOptedOut(true);

                $this->entityManager->saveEntity($emailAddress);

                $keptList[] = $emailAddress;
            } else {
                $relation->unrelate($emailAddress, [SaveOption::NO_STREAM => true]);

                $unrelated = true;
            }
        }

        if ($unrelated && $keptList !== []) {
            $hasPrimary = false;

            foreach ($keptList as $kept) {
                if ($relation->getColumn($kept, 'primary')) {
                    $hasPrimary = true;

                    break;
                }
            }

            if (!$hasPrimary) {
                $relation->updateColumns($keptList[0], ['primary' => true]);
            }
        }
    }

    private function erasePhoneNumbers(Entity $entity): void
    {
        $relation = $this->entityManager->getRelation($entity, Link::PHONE_NUMBERS);

        /** @var EntityCollection<PhoneNumber>|SthCollection<PhoneNumber> $phoneNumbers */
        $phoneNumbers = $relation->find();

        $phoneNumberList = $phoneNumbers instanceof SthCollection
            ? iterator_to_array($phoneNumbers, false)
            : $phoneNumbers;

        $unrelated = false;
        /** @var PhoneNumber[] $keptList */
        $keptList = [];

        foreach ($phoneNumberList as $phoneNumber) {
            if ($this->phoneNumberAccessChecker->checkEdit($this->user, $phoneNumber, $entity)) {
                $phoneNumber->set(Field::NAME, 'ERASED:' . $phoneNumber->getId());
                $phoneNumber->setOptedOut(true);

                $this->entityManager->saveEntity($phoneNumber);

                $keptList[] = $phoneNumber;
            } else {
                $relation->unrelate($phoneNumber, [SaveOption::NO_STREAM => true]);

                $unrelated = true;
            }
        }

        if ($unrelated && $keptList !== []) {
            $hasPrimary = false;

            foreach ($keptList as $kept) {
                if ($relation->getColumn($kept, 'primary')) {
                    $hasPrimary = true;

                    break;
                }
            }

            if (!$hasPrimary) {
                $relation->updateColumns($keptList[0], ['primary' => true]);
            }
        }
    }

    private function unrelateAllLinkMultiple(Entity $entity, string $field): void
    {
        $relation = $this->entityManager->getRelation($entity, $field);
        $relatedCollection = $relation->find();

        $relatedList = $relatedCollection instanceof SthCollection
            ? iterator_to_array($relatedCollection, false)
            : $relatedCollection;

        foreach ($relatedList as $related) {
            $relation->unrelate($related, [SaveOption::NO_STREAM => true]);
        }
    }

    private function eraseAttachmentMultiple(Entity $entity, string $field): void
    {
        $attachmentMultipleFieldList = $this->fieldUtil->getFieldByTypeList(
            $entity->getEntityType(),
            FieldType::ATTACHMENT_MULTIPLE
        );

        $includeNullField = $field === 'attachments' || count($attachmentMultipleFieldList) <= 1;

        $relation = $this->entityManager->getRelation($entity, $field);

        $where = $includeNullField
            ? ['OR' => [['field' => $field], ['field' => null]]]
            : ['field' => $field];

        /** @var EntityCollection<Attachment>|SthCollection<Attachment> $attachmentList */
        $attachmentList = $relation
            ->where($where)
            ->find();

        $attachments = $attachmentList instanceof SthCollection
            ? iterator_to_array($attachmentList, false)
            : $attachmentList;

        foreach ($attachments as $attachment) {
            $this->entityManager->removeEntity($attachment);
        }
    }

    private function getErasedAttributeValue(
        Entity $entity,
        string $entityType,
        string $field,
        string $attribute,
        mixed $fieldType,
    ): mixed {

        $attributeType = $entity->getAttributeType($attribute);

        if ($attributeType === Entity::BOOL || $fieldType === FieldType::BOOL) {
            return false;
        }

        if ($attributeType === Entity::JSON_ARRAY) {
            return [];
        }

        $isSingleFieldAttribute = $attribute === $field;

        $isNotNull = (
            $entity instanceof BaseEntity &&
            $entity->getAttributeParam($attribute, AttributeParam::NOT_NULL)
        ) || (
            $isSingleFieldAttribute &&
            (bool) $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'notNull'])
        );

        if (!$isNotNull) {
            return null;
        }

        $default = $entity instanceof BaseEntity
            ? $entity->getAttributeParam($attribute, AttributeParam::DEFAULT)
            : null;

        if ($default === null && $isSingleFieldAttribute) {
            $default = $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'default']);
        }

        if (is_string($default) && preg_match('/^\s*javascript:/i', $default)) {
            $default = null;
        }

        $isDecimal = $entity instanceof BaseEntity &&
            $entity->getAttributeParam($attribute, AttributeParam::DB_TYPE) === 'decimal';

        if ($isDecimal && $default !== null) {
            if (is_string($default)) {
                $default = trim($default);
            }

            if (
                !is_scalar($default) ||
                is_bool($default) ||
                (is_float($default) && !is_finite($default)) ||
                preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/', (string) $default) !== 1
            ) {
                $default = null;
            }
        }

        if ($attributeType === Entity::FLOAT && $default !== null) {
            if (
                !is_scalar($default) ||
                is_bool($default) ||
                !is_numeric($default) ||
                !is_finite((float) $default)
            ) {
                $default = null;
            }
        }

        if ($attributeType === Entity::DATE && $default !== null) {
            if (!is_string($default)) {
                $default = null;
            } else {
                try {
                    $default = DateField::fromString(trim($default))->toString();
                } catch (InvalidArgumentException) {
                    $default = null;
                }
            }
        }

        if ($attributeType === Entity::DATETIME && $default !== null) {
            if (!is_string($default)) {
                $default = null;
            } else {
                try {
                    $default = DateTimeField::fromString(trim($default))->toString();
                } catch (InvalidArgumentException) {
                    $default = null;
                }
            }
        }

        if ($attributeType === Entity::JSON_OBJECT && $default !== null) {
            $isValidJsonObject = $default instanceof stdClass ||
                (is_string($default) && json_decode($default) instanceof stdClass) ||
                (is_array($default) && ($default === [] || !array_is_list($default)));

            if (!$isValidJsonObject) {
                $default = null;
            }
        }

        if ($default !== null) {
            return $default;
        }

        if ($isDecimal) {
            return '0';
        }

        return match ($attributeType) {
            Entity::INT => 0,
            Entity::FLOAT => 0.0,
            Entity::DATE => '1970-01-01',
            Entity::DATETIME => '1970-01-01 00:00:00',
            Entity::JSON_OBJECT => (object) [],
            default => '',
        };
    }

    /**
     * @param string[] $forbiddenLinkList
     * @return array<string, true>
     */
    private function getForbiddenLinkAttributeMap(string $entityType, array $forbiddenLinkList): array
    {
        if ($forbiddenLinkList === []) {
            return [];
        }

        $map = [];

        $fields = $this->metadata->get(['entityDefs', $entityType, 'fields']);
        $fieldsMap = is_array($fields) ? $fields : [];

        foreach ($forbiddenLinkList as $link) {
            if (array_key_exists($link, $fieldsMap)) {
                foreach ($this->fieldUtil->getAttributeList($entityType, $link) as $attribute) {
                    $map[$attribute] = true;
                }
            }
        }

        $forbidEmail = in_array(Link::EMAIL_ADDRESSES, $forbiddenLinkList, true);
        $forbidPhone = in_array(Link::PHONE_NUMBERS, $forbiddenLinkList, true);

        if ((!$forbidEmail && !$forbidPhone) || $fieldsMap === []) {
            return $map;
        }

        foreach ($fieldsMap as $fieldName => $fieldDefs) {
            if (!is_string($fieldName) || !is_array($fieldDefs)) {
                continue;
            }

            $type = $fieldDefs['type'] ?? null;

            if (
                ($forbidEmail && $type === FieldType::EMAIL) ||
                ($forbidPhone && $type === FieldType::PHONE)
            ) {
                foreach ($this->fieldUtil->getAttributeList($entityType, $fieldName) as $attribute) {
                    $map[$attribute] = true;
                }
            }
        }

        return $map;
    }

    /**
     * @return array<string, true>
     */
    private function getReadOnlyAfterCreateAttributeMap(string $entityType): array
    {
        $fields = $this->metadata->get(['entityDefs', $entityType, 'fields']);

        if (!is_array($fields)) {
            return [];
        }

        $map = [];

        foreach ($fields as $fieldName => $fieldDefs) {
            if (!is_string($fieldName) || !is_array($fieldDefs)) {
                continue;
            }

            if (empty($fieldDefs['readOnlyAfterCreate'])) {
                continue;
            }

            foreach ($this->fieldUtil->getAttributeList($entityType, $fieldName) as $attribute) {
                $map[$attribute] = true;
            }
        }

        return $map;
    }
}
