jQuery(document).ready(function ($) {
    const schedulerGrid = $('.scheduler-grid');

    function showLoadingState() {
        schedulerGrid.css('opacity', '0.5');
    }

    function hideLoadingState() {
        schedulerGrid.css('opacity', '1');
    }

    function renderSchedule(prompts) {
        // Clear existing prompts
        $('.prompt-card-wrapper').each(function () {
            const wrapper = $(this);
            wrapper.html(`
                <div class="prompt-card empty">
                    <div class="prompt-content">
                        <p>${saiapAdmin.i18n.noPromptScheduled}</p>
                    </div>
                    <div class="prompt-actions">
                        <button class="button-secondary edit-prompt" data-date="${wrapper.data('date')}">${saiapAdmin.i18n.add}</button>
                    </div>
                </div>
            `);
        });

        // Populate with new prompts
        if (prompts && prompts.length > 0) {
            prompts.forEach(prompt => {
                const promptDate = new Date(prompt.scheduled_at).toISOString().split('T')[0];
                const wrapper = $(`.prompt-card-wrapper[data-date="${promptDate}"]`);
                if (wrapper.length) {
                    wrapper.html(`
                        <div class="prompt-card" data-id="${prompt.id}">
                            <div class="prompt-content">
                                <p>${prompt.prompt}</p>
                            </div>
                            <div class="prompt-actions">
                                <button class="button-secondary edit-prompt">${saiapAdmin.i18n.edit}</button>
                                <button class="button-secondary regenerate-prompt">${saiapAdmin.i18n.regenerate}</button>
                            </div>
                        </div>
                    `);
                }
            });
        }
    }

    function fetchSchedule() {
        showLoadingState();
        $.ajax({
            url: saiapAdmin.ajaxurl,
            method: 'POST',
            data: {
                action: 'saiap_get_schedule',
                nonce: saiapAdmin.schedulerNonce
            },
            success: function (response) {
                if (response.success) {
                    renderSchedule(response.data);
                } else {
                    handleScheduleError(response.data);
                }
            },
            error: function () {
                alert(saiapAdmin.i18n.errorLoadingSchedule);
            },
            complete: function () {
                hideLoadingState();
            }
        });
    }

    function getErrorMessage(errorData) {
        // Handle both string error messages (from wp_send_json_error) and object errors
        if (typeof errorData === 'string') {
            return errorData;
        } else if (errorData && errorData.error) {
            return errorData.error;
        } else if (errorData && errorData.message) {
            return errorData.message;
        } else {
            return 'Unknown error';
        }
    }

    function handleScheduleError(errorData) {
        const errorMessage = getErrorMessage(errorData);

        // Check if this is a missing license key error for free users
        if (errorMessage.includes('Missing license key') || errorMessage.includes('license key')) {
            showFreeUserMessage();
        } else {
            alert(saiapAdmin.i18n.errorLoadingSchedule + ': ' + errorMessage);
        }
    }

    function showFreeUserMessage() {
        // Show an admin notice above the scheduler grid because this feature requires use of our cloud service
        const noticeHtml = `
            <div class="notice notice-info saiap-scheduler-premium-notice">
                <p><strong>Post Scheduler - Premium Feature</strong></p>
                <p>This feature allows you to schedule AI-generated posts up to 7 days in advance with automated content creation. It uses your site's context architecture saved in our premium cloud service.</p>
                <p>
                    <button class="button-primary premium-upgrade-btn">Upgrade to Premium</button>
                    <button class="button-secondary notice-dismiss-btn" style="margin-left: 10px;">Dismiss</button>
                </p>
            </div>
        `;
        
        // Add notice before the scheduler grid if it doesn't already exist
        if (!$('.saiap-scheduler-premium-notice').length) {
            schedulerGrid.before(noticeHtml);
        }

        // Handle upgrade button click
        $('.premium-upgrade-btn').on('click', function(e) {
            e.preventDefault();
            window.open('https://clearpostplugin.com/#pricing', '_blank');
        });

        // Handle dismiss button
        $('.notice-dismiss-btn').on('click', function(e) {
            e.preventDefault();
            $(this).closest('.notice').fadeOut();
        });
    }

    // Initial load - only if scheduler tab is active scheduler-grid is visible
    if ($('.scheduler-grid').length && $('.scheduler-grid').is(':visible')) {
        fetchSchedule();
    }

    // Check when tab changes
    $(document).on('click', 'a[href*="tab=scheduler"]', function() {
        // Small delay to allow tab content to load
        setTimeout(function() {
            if ($('.scheduler-grid').length && $('.scheduler-grid').is(':visible')) {
                fetchSchedule();
            }
        }, 100);
    });

    // Event handler for regenerating a prompt
    schedulerGrid.on('click', '.regenerate-prompt', function () {
        const button = $(this);
        const card = button.closest('.prompt-card');
        const promptId = card.data('id');

        if (!promptId) {
            alert('Could not find prompt ID.');
            return;
        }

        // Add loading state
        card.css('opacity', '0.5');
        button.prop('disabled', true);

        $.ajax({
            url: saiapAdmin.ajaxurl,
            method: 'POST',
            data: {
                action: 'saiap_ajax_regenerate_prompt',
                nonce: saiapAdmin.schedulerNonce,
                prompt_id: promptId
            },
            success: function (response) {
                if (response.success) {
                    // Update the UI with the new prompt
                    card.find('.prompt-content p').text(response.data.prompt);
                } else {
                    const errorMessage = getErrorMessage(response.data);
                    alert('Error regenerating prompt: ' + errorMessage);
                }
            },
            error: function () {
                alert('Server error while regenerating prompt.');
            },
            complete: function () {
                // Remove loading state
                card.css('opacity', '1');
                button.prop('disabled', false);
            }
        });
    });

    // Modal handling
    const modal = $('#saiap-scheduler-modal');
    const form = $('#saiap-scheduler-form');
    const promptIdField = $('#saiap-modal-prompt-id');
    const dateField = $('#saiap-modal-date');
    const promptTextField = $('#saiap-modal-prompt-text');
    const modalTitle = $('#saiap-modal-title');

    function openModalForEdit(promptId, promptText) {
        promptIdField.val(promptId);
        dateField.val('');
        promptTextField.val(promptText);
        modalTitle.text(saiapAdmin.i18n.editPrompt);
        modal.show();
    }

    function openModalForAdd(date) {
        promptIdField.val('');
        dateField.val(date);
        promptTextField.val('');
        modalTitle.text(saiapAdmin.i18n.addPrompt);
        modal.show();
    }

    function closeModal() {
        modal.hide();
        form[0].reset();
    }

    schedulerGrid.on('click', '.edit-prompt', function() {
        const button = $(this);
        const card = button.closest('.prompt-card');
        
        if (card.hasClass('empty')) {
            const date = button.data('date');
            openModalForAdd(date);
        } else {
            const promptId = card.data('id');
            const promptText = card.find('.prompt-content p').text();
            openModalForEdit(promptId, promptText);
        }
    });

    $('#saiap-modal-cancel').on('click', closeModal);

    form.on('submit', function(e) {
        e.preventDefault();
        const promptId = promptIdField.val();
        const promptText = promptTextField.val();
        const scheduledDate = dateField.val();

        if (!promptText) {
            alert('Prompt text cannot be empty.');
            return;
        }

        const isUpdate = !!promptId;
        const ajaxAction = isUpdate ? 'saiap_ajax_update_prompt' : 'saiap_ajax_create_prompt';
        
        const data = {
            action: ajaxAction,
            nonce: saiapAdmin.schedulerNonce,
            prompt_text: promptText,
        };

        if (isUpdate) {
            data.prompt_id = promptId;
        } else {
            data.scheduled_date = scheduledDate;
        }

        // Show loading state on save button
        const saveButton = $('#saiap-modal-save');
        saveButton.prop('disabled', true).text('Saving...');

        $.ajax({
            url: saiapAdmin.ajaxurl,
            method: 'POST',
            data: data,
            success: function (response) {
                if (response.success) {
                    closeModal();
                    fetchSchedule(); // Refresh the schedule
                } else {
                    const errorMessage = getErrorMessage(response.data);
                    alert('Error saving prompt: ' + errorMessage);
                }
            },
            error: function () {
                alert('Server error while saving prompt.');
            },
            complete: function () {
                saveButton.prop('disabled', false).text(saiapAdmin.i18n.savePrompt);
            }
        });
    });
}); 