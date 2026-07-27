/**
 * @author Improntus Dev Team
 * @copyright Copyright (c) 2024 Improntus (http://www.improntus.com)
 */

define([
    'jquery',
    'jquery/ui',
    'Magento_Ui/js/modal/modal',
    'mage/translate'
], function ($) {
    'use strict';
    $.widget('mage.orderUberPod', {
        options: {
            order_id: null,
            modal:  null,
            url: null,
            form_key: null
        },

        /**
         * @protected
         */
        _create: function () {
            this._prepareDialog();
        },

        /**
         * Open Proof of Delivery Panel
         */
        showPOD: function () {
            var self = this;
            $.ajax({
                showLoader: true,
                url: this.options.url,
                data: {
                    order_id: this.options.order_id,
                    form_key: this.options.form_key
                },
                type: 'POST',
                dataType: 'json'
            }).done(function (response) {
                var $content = $('<div></div>');
                if (response.error) {
                    $content.text(response.msg);
                } else {
                    $content.append(self.prepareContent(response));
                }
                self.options.dialog.empty().append($content).append('<br>').modal('openModal');
            });
        },

        /**
         * isValidImageSrc
         *
         * Only allow inline base64 images or images served from *.uber.com over https.
         * @param {String} url
         * @returns {boolean}
         */
        isValidImageSrc: function (url) {
            var parsed, hostname;

            if (typeof url !== 'string' || url.length === 0) {
                return false;
            }

            if (/^data:image\//.test(url)) {
                return true;
            }

            try {
                parsed = new URL(url);
            } catch (e) {
                return false;
            }

            if (parsed.protocol !== 'https:') {
                return false;
            }

            hostname = parsed.hostname.toLowerCase();
            return hostname === 'uber.com' || hostname.endsWith('.uber.com');
        },

        /**
         * appendImage
         *
         * Append an <img> (and optional new-tab link) only when the source passes the allow-list.
         * @param {Object} $container
         * @param {String} url
         * @param {Number} width
         */
        appendImage: function ($container, url, width) {
            var $img;

            if (!this.isValidImageSrc(url)) {
                return;
            }

            $img = $('<img draggable="false"/>').attr('src', url);
            if (width) {
                $img.attr('width', width);
            }
            $container.append($img).append('<br>');

            if (!/^data:image\//.test(url)) {
                $('<a target="_blank"></a>')
                    .attr('href', url)
                    .text($.mage.__('Open in New Tab'))
                    .appendTo($container);
            }
        },

        /**
         * prepareContent
         *
         * Return Verification Data as safe DOM nodes.
         * @param verificationData
         * @returns {Object}
         */
        prepareContent: function (verificationData) {
            var $container = $('<div></div>'),
                verificationType = Object.keys(verificationData).toString();

            // API or UberOrderShipmentRepository
            if (verificationData.origin === 'api') {
                this.appendImage($container, 'data:image/png;base64,' + verificationData.document);
                return $container;
            }

            // Set Method Title
            $('<h2></h2>')
                .text($.mage.__('Verification Method: ') + verificationType)
                .appendTo($container);

            // Prepare content
            switch (verificationType) {
                case 'signature':
                    $('<p></p>')
                        .text($.mage.__('Signer Name: ') + (verificationData.signature.signer_name || ''))
                        .appendTo($container);
                    $('<p></p>')
                        .text($.mage.__('Signer Relationship: ') + (verificationData.signature.signer_relationship || ''))
                        .appendTo($container);
                    $('<p></p>').text($.mage.__('Signature:')).appendTo($container);
                    this.appendImage($container, verificationData.signature.image_url, 350);
                    break;
                case 'pincode':
                    $('<p></p>')
                        .text($.mage.__('Pin Code: ') + (verificationData.pin_code.entered || ''))
                        .appendTo($container);
                    break;
                case 'barcode':
                    $('<p></p>')
                        .text($.mage.__('Barcode: ') + (verificationData.barcodes.value || ''))
                        .appendTo($container);
                    $('<p></p>')
                        .text($.mage.__('Result: ') + (verificationData.barcodes.scan_result.outcome || ''))
                        .appendTo($container);
                    break;
                case 'picture':
                    this.appendImage($container, verificationData.picture.image_url, 350);
                    break;
                default:
                    $container.append(document.createTextNode('Unknown'));
                    break;
            }

            return $container;
        },

        /**
         * Prepare modal
         * @protected
         */
        _prepareDialog: function () {
            this.options.dialog = $('<div class="ui-dialog-content ui-widget-content"></div>').modal({
                type: 'popup',
                responsive: true,
                buttons: []
            });
        }
    });
    return $.mage.orderUberPod;
});
