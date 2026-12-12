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

import {inject} from 'di';
import Settings from 'models/settings';
import Preferences from 'models/preferences';
import AclManager from 'acl-manager';

class MailtoHelper {

    /**
     * @type {Settings}
     */
    @inject(Settings)
    config

    /**
     * @type {Preferences}
     */
    @inject(Preferences)
    preferences

    /**
     * @type {AclManager}
     */
    @inject(AclManager)
    acl

    /**
     * Whether mailto should be used.
     *
     * @return {boolean}
     */
    toUse() {
        return this.config.get('emailForceUseExternalClient') ||
            this.preferences.get('emailUseExternalClient') ||
            !this.acl.checkScope('Email', 'create');
    }

    /**
     * Compose a mailto link.
     *
     * @param {Record} attributes
     * @return {string}
     */
    composeLink(attributes) {
        let link = 'mailto:';

        const toList = (attributes.to || '')
            .split(';')
            .map(item => item.trim())
            .filter(item => item !== '')
            .map(item => encodeURIComponent(item).replace(/%40/g, '@'));

        link += toList.join(',');

        const params = {};

        if (attributes.cc) {
            const ccList = attributes.cc
                .split(';')
                .map(item => item.trim())
                .filter(item => item !== '');

            if (ccList.length) {
                params.cc = ccList.join(',');
            }
        }

        const bccParts = [];
        const configBcc = this.config.get('outboundEmailBccAddress');

        if (configBcc) {
            bccParts.push(configBcc);
        }

        if (attributes.bcc) {
            bccParts.push(attributes.bcc);
        }

        if (bccParts.length) {
            const bccList = bccParts
                .join(';')
                .split(';')
                .map(item => item.trim())
                .filter(item => item !== '');

            if (bccList.length) {
                params.bcc = bccList.join(',');
            }
        }

        if (attributes.name) {
            params.subject = attributes.name;
        }

        if (attributes.body) {
            params.body = /** @type {string} */attributes.body;

            if (attributes.isHtml) {
                params.body = this.htmlToPlain(params.body);
            }

            if (params.body.length > 700) {
                params.body = params.body.substring(0, 700) + '...';
            }
        }

        if (attributes.inReplyTo) {
            params['In-Reply-To'] = attributes.inReplyTo;
        }

        let part = '';

        for (const key in params) {
            if (part !== '') {
                part += '&';
            }
            else {
                part += '?';
            }

            part += key + '=' + encodeURIComponent(params[key]);
        }

        link += part;

        return link;
    }

    /**
     * @private
     * @param {string} text
     * @returns {string}
     */
    htmlToPlain(text) {
        text = text || '';

        const inertDoc = document.implementation.createHTMLDocument('');
        const div = inertDoc.createElement('div');
        div.innerHTML = text;

        div.querySelectorAll('script, style, link[rel~="stylesheet" i]').forEach(element => {
            element.remove();
        });

        let result = '';

        const walk = node => {
            if (node.nodeType === Node.TEXT_NODE) {
                result += node.nodeValue || '';

                return;
            }

            if (node.nodeType !== Node.ELEMENT_NODE) {
                return;
            }

            const tagName = node.tagName.toLowerCase();

            if (tagName === 'br') {
                result += '\n';

                return;
            }

            if (tagName === 'div' || tagName === 'p') {
                if (result !== '' && !result.endsWith('\n')) {
                    result += '\n';
                }

                Array.from(node.childNodes).forEach(walk);

                if (result !== '') {
                    if (tagName === 'p') {
                        if (!result.endsWith('\n\n')) {
                            result += result.endsWith('\n') ? '\n' : '\n\n';
                        }
                    } else if (!result.endsWith('\n')) {
                        result += '\n';
                    }
                }

                return;
            }

            Array.from(node.childNodes).forEach(walk);
        };

        Array.from(div.childNodes).forEach(walk);

        return result;
    }
}

export default MailtoHelper;
