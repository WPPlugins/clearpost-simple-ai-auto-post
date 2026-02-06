/**
 * Onboarding Wizard JavaScript
 *
 * Handles the wizard modal for empty sites during trial signup.
 *
 * @package Simple_AI_Auto_Post
 * @since 2.7.0
 */

(function($) {
    'use strict';

    var SaiapWizard = {
        $modal: null,
        $form: null,
        $submitBtn: null,
        seedTopics: [],
        isSubmitting: false,

        /**
         * Initialize the wizard.
         */
        init: function() {
            this.$modal = $('#saiap-onboarding-wizard-modal');
            this.$form = $('#saiap-onboarding-wizard-form');
            this.$submitBtn = $('#saiap-wizard-submit');

            if (!this.$modal.length) {
                return;
            }

            this.bindEvents();
        },

        /**
         * Bind event handlers.
         */
        bindEvents: function() {
            var self = this;

            // Back button
            this.$modal.on('click', '.saiap-wizard-modal__back', function(e) {
                e.preventDefault();
                self.hide();
            });

            // Backdrop click
            this.$modal.on('click', '.saiap-wizard-modal__backdrop', function(e) {
                e.preventDefault();
                self.hide();
            });

            // Escape key
            $(document).on('keydown', function(e) {
                if (e.key === 'Escape' && self.$modal.is(':visible')) {
                    self.hide();
                }
            });

            // Seed topics tag input
            this.initTagInput();

            // Competitor URL repeater
            this.initRepeater();

            // Form submission
            this.$form.on('submit', function(e) {
                e.preventDefault();
                self.submit();
            });
        },

        /**
         * Initialize the tag input for seed topics.
         */
        initTagInput: function() {
            var self = this;
            var $input = $('#saiap-wizard-seed-topics-input');
            var $list = $('#saiap-wizard-seed-topics-list');
            var $hidden = $('#saiap-wizard-seed-topics');

            $input.on('keydown', function(e) {
                if (e.key === 'Enter' || e.key === ',') {
                    e.preventDefault();
                    var value = $.trim($input.val().replace(/,/g, ''));

                    if (value) {
                        if (self.addTopic(value, $list, $hidden)) {
                            $input.val('');
                        }
                    }
                }

                // Backspace to remove last tag
                if (e.key === 'Backspace' && !$input.val() && self.seedTopics.length) {
                    self.removeTopic(self.seedTopics.length - 1, $list, $hidden);
                }
            });

            // Also add on blur if there's content
            $input.on('blur', function() {
                var value = $.trim($input.val().replace(/,/g, ''));
                if (value) {
                    if (self.addTopic(value, $list, $hidden)) {
                        $input.val('');
                    }
                }
            });
        },

        /**
         * Add a topic tag.
         */
        addTopic: function(topic, $list, $hidden) {
            // Check for duplicates (case-insensitive)
            var lowerTopic = topic.toLowerCase();
            for (var i = 0; i < this.seedTopics.length; i++) {
                if (this.seedTopics[i].toLowerCase() === lowerTopic) {
                    return false;
                }
            }

            this.seedTopics.push(topic);
            this.updateTopicsList($list, $hidden);
            return true;
        },

        /**
         * Remove a topic tag by index.
         */
        removeTopic: function(index, $list, $hidden) {
            this.seedTopics.splice(index, 1);
            this.updateTopicsList($list, $hidden);
        },

        /**
         * Update the topics list display and hidden input.
         */
        updateTopicsList: function($list, $hidden) {
            var self = this;
            $list.empty();

            this.seedTopics.forEach(function(topic, index) {
                var $tag = $('<span class="saiap-wizard__tag">' +
                    '<span class="saiap-wizard__tag-text">' + self.escapeHtml(topic) + '</span>' +
                    '<button type="button" class="saiap-wizard__tag-remove" data-index="' + index + '" aria-label="Remove">' +
                    '<span class="dashicons dashicons-no-alt"></span>' +
                    '</button>' +
                    '</span>');
                $list.append($tag);
            });

            // Bind remove handlers
            $list.find('.saiap-wizard__tag-remove').on('click', function() {
                var idx = $(this).data('index');
                self.removeTopic(idx, $list, $hidden);
            });

            // Update hidden input
            $hidden.val(JSON.stringify(this.seedTopics));
        },

        /**
         * Initialize the competitor URL repeater.
         */
        initRepeater: function() {
            var self = this;
            var $container = $('#saiap-wizard-competitor-urls');
            var $addBtn = $('#saiap-wizard-add-competitor');
            var maxItems = 3;

            // Add new URL field
            $addBtn.on('click', function() {
                var itemCount = $container.find('.saiap-wizard__repeater-item').length;
                if (itemCount >= maxItems) {
                    return;
                }

                var $newItem = $('<div class="saiap-wizard__repeater-item">' +
                    '<input type="url" name="competitor_urls[]" class="saiap-wizard__input saiap-wizard__repeater-input" placeholder="https://example.com" />' +
                    '<button type="button" class="saiap-wizard__repeater-remove" aria-label="Remove">' +
                    '<span class="dashicons dashicons-no-alt"></span>' +
                    '</button>' +
                    '</div>');
                $container.append($newItem);
                self.updateRepeaterState($container, $addBtn, maxItems);
            });

            // Remove URL field
            $container.on('click', '.saiap-wizard__repeater-remove', function() {
                $(this).closest('.saiap-wizard__repeater-item').remove();
                self.updateRepeaterState($container, $addBtn, maxItems);
            });
        },

        /**
         * Update repeater button visibility.
         */
        updateRepeaterState: function($container, $addBtn, maxItems) {
            var $items = $container.find('.saiap-wizard__repeater-item');
            var count = $items.length;

            // Show/hide add button
            $addBtn.toggle(count < maxItems);

            // Show/hide remove buttons (hide if only one item)
            $items.find('.saiap-wizard__repeater-remove').toggle(count > 1);
        },

        /**
         * Show the wizard modal.
         *
         * @param {Object|null} prefillData Pre-filled wizard data from backend LLM analysis.
         */
        show: function(prefillData) {
            var self = this;

            // Populate form with prefill data if provided
            if (prefillData && typeof prefillData === 'object') {
                this.populateWithPrefill(prefillData);
            }

            this.$modal.fadeIn(200).attr('aria-hidden', 'false');
            $('body').addClass('saiap-wizard-open');

            // Focus first input that needs attention
            setTimeout(function() {
                // If site description is empty, focus it; otherwise focus the first empty required field
                var $siteDesc = $('#saiap-wizard-site-description');
                if (!$siteDesc.val()) {
                    $siteDesc.focus();
                } else {
                    var $niche = $('#saiap-wizard-niche');
                    if (!$niche.val()) {
                        $niche.focus();
                    } else if (self.seedTopics.length < 3) {
                        $('#saiap-wizard-seed-topics-input').focus();
                    }
                }
            }, 200);
        },

        /**
         * Populate wizard form fields with prefill data.
         *
         * @param {Object} prefillData Pre-filled data from backend.
         */
        populateWithPrefill: function(prefillData) {
            // Site name
            if (prefillData.site_name) {
                var $siteName = $('#saiap-wizard-site-name');
                if (!$siteName.val()) { // Only fill if empty
                    $siteName.val(prefillData.site_name);
                }
            }

            // Site description
            if (prefillData.site_description) {
                var $siteDesc = $('#saiap-wizard-site-description');
                if (!$siteDesc.val()) {
                    $siteDesc.val(prefillData.site_description);
                }
            }

            // Niche
            if (prefillData.niche) {
                var $niche = $('#saiap-wizard-niche');
                if (!$niche.val()) {
                    $niche.val(prefillData.niche);
                }
            }

            // Target audience
            if (prefillData.target_audience) {
                var $audience = $('#saiap-wizard-target-audience');
                if (!$audience.val()) {
                    $audience.val(prefillData.target_audience);
                }
            }

            // Seed topics (add as tags)
            if (prefillData.seed_topics && Array.isArray(prefillData.seed_topics)) {
                var $list = $('#saiap-wizard-seed-topics-list');
                var $hidden = $('#saiap-wizard-seed-topics');

                // Only add if no topics exist yet
                if (this.seedTopics.length === 0) {
                    for (var i = 0; i < prefillData.seed_topics.length; i++) {
                        this.addTopic(prefillData.seed_topics[i], $list, $hidden);
                    }
                }
            }

            // Competitor URLs
            if (prefillData.competitor_urls && Array.isArray(prefillData.competitor_urls) && prefillData.competitor_urls.length > 0) {
                var $container = $('#saiap-wizard-competitor-urls');
                var $existingInputs = $container.find('input[name="competitor_urls[]"]');

                // Only fill if first input is empty
                if ($existingInputs.length > 0 && !$existingInputs.first().val()) {
                    prefillData.competitor_urls.forEach(function(url, index) {
                        if (index === 0) {
                            $existingInputs.first().val(url);
                        } else if (index < 3) {
                            // Add new input for additional URLs (max 3)
                            var $newItem = $('<div class="saiap-wizard__repeater-item">' +
                                '<input type="url" name="competitor_urls[]" class="saiap-wizard__input saiap-wizard__repeater-input" value="' + url + '" />' +
                                '<button type="button" class="saiap-wizard__repeater-remove" aria-label="Remove">' +
                                '<span class="dashicons dashicons-no-alt"></span>' +
                                '</button>' +
                                '</div>');
                            $container.append($newItem);
                        }
                    });
                }
            }
        },

        /**
         * Hide the wizard modal.
         */
        hide: function() {
            this.$modal.fadeOut(200).attr('aria-hidden', 'true');
            $('body').removeClass('saiap-wizard-open');
        },

        /**
         * Submit the wizard form.
         */
        submit: function() {
            var self = this;

            if (this.isSubmitting) {
                return;
            }

            // Validate seed topics
            if (this.seedTopics.length < 3) {
                alert(saiapWizard.strings.minTopics);
                $('#saiap-wizard-seed-topics-input').focus();
                return;
            }

            // Gather form data
            var formData = {
                action: 'saiap_submit_onboarding_wizard',
                nonce: saiapWizard.nonce,
                email: saiapWizard.adminEmail || '',
                site_name: $('#saiap-wizard-site-name').val(),
                site_description: $('#saiap-wizard-site-description').val(),
                niche: $('#saiap-wizard-niche').val(),
                target_audience: $('#saiap-wizard-target-audience').val(),
                seed_topics: this.seedTopics,
                competitor_urls: []
            };

            // Collect competitor URLs
            $('input[name="competitor_urls[]"]').each(function() {
                var url = $.trim($(this).val());
                if (url) {
                    formData.competitor_urls.push(url);
                }
            });

            // Show loading state
            this.isSubmitting = true;
            var originalText = this.$submitBtn.text();
            this.$submitBtn.prop('disabled', true).text(saiapWizard.strings.submitting);

            // Submit via AJAX
            $.ajax({
                url: saiapWizard.ajaxurl,
                type: 'POST',
                data: formData,
                success: function(response) {
                    if (response.success) {
                        // Redirect to dashboard
                        window.location.href = saiapWizard.redirectUrl;
                    } else {
                        var message = response.data && response.data.message
                            ? response.data.message
                            : saiapWizard.strings.error;
                        alert(message);
                        self.isSubmitting = false;
                        self.$submitBtn.prop('disabled', false).text(originalText);
                    }
                },
                error: function() {
                    alert(saiapWizard.strings.error);
                    self.isSubmitting = false;
                    self.$submitBtn.prop('disabled', false).text(originalText);
                }
            });
        },

        /**
         * Escape HTML entities.
         */
        escapeHtml: function(text) {
            var div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
    };

    // Initialize on document ready
    $(document).ready(function() {
        SaiapWizard.init();

        // Expose show method for external triggering
        window.saiapShowOnboardingWizard = function(prefillData) {
            SaiapWizard.show(prefillData);
        };

        // Auto-show wizard for post-checkout flow (license key entered but no wizard data)
        if (typeof saiapAdmin !== 'undefined' && saiapAdmin.needsWizard) {
            // Small delay to ensure page is fully rendered
            setTimeout(function() {
                SaiapWizard.show();
            }, 500);
        }
    });

})(jQuery);
