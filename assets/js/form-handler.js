/**
 * Form Handler for ClearPost Simple AI Auto Post
 * 
 * This file handles the form submission for generating posts with AI.
 * It manages the AJAX request, form validation, and response handling.
 */
jQuery(document).ready(function($) {
    // Cache DOM elements
    const $form = $('#saiap-generate-form');
    const $submit = $('#saiap-generate-button');
    const $prompt = $('#saiap-prompt');
    
    // Timer variables
    let generationTimer = null;
    let secondsElapsed = 0;
    let originalButtonText = '';
    const MAX_TIMER_SECONDS = 300; // 5 minutes max
    
    // Update post type changes
    $('#saiap-post-type').on('change', function() {
        $.ajax({
            url: saiapAdmin.ajaxurl,
            type: 'POST',
            data: {
                'action': 'saiap_get_custom_fields',
                'post_type': $(this).val(),
                'nonce': saiapAdmin.customFieldsNonce 
            },
            success: function(response) {
                if (response.success) {
                    $('#saiap_link_field_name').html(response.data);
                } else {
                    $('#saiap_link_field_name').html('');
                }
            },
            error: function() {
                $('#saiap_link_field_name').html('');
            }
        });
    });

    // Provider change handler
    $('#saiap-provider').on('change', function() {
        const provider = $(this).val();
        $('.openai-settings, .anthropic-settings, .gemini-settings').hide();
        $(`.${provider}-settings`).show();
    });

    /**
     * Handle form submission
     */
    $form.on('submit', function(e) {
        // Prevent default form submission
        e.preventDefault();
        
        // Validate form
        if (!validateForm()) {
            return false;
        }
        
        // Store original button text
        originalButtonText = $submit.text().trim();
        
        // Disable submit button and update text
        $submit.prop('disabled', true).addClass('disabled');
        $submit.text('Generating...');
        
        // Start the timer
        secondsElapsed = 0;
        
        // Clear any existing timer first
        if (generationTimer) {
            clearInterval(generationTimer);
        }
        
        // Set up the count-up timer
        generationTimer = setInterval(function() {
            secondsElapsed++;
            $submit.text('Generating... ' + secondsElapsed + 's');
            
            // Safety check - stop timer after MAX_TIMER_SECONDS
            if (secondsElapsed >= MAX_TIMER_SECONDS) {
                clearInterval(generationTimer);
                generationTimer = null;
            }
        }, 1000);
        
        // Add skeleton loader only to the context display container, not the ideas container
        $('#saiap-context-display').each(function() {
            if ($(this).is(':empty')) {
                $(this).html('<div class="skeleton-loader" style="height: 200px;"></div>');
            }
        });
        
        // Send form data via AJAX
        $.ajax({
            url: saiapAdmin.ajaxurl,
            type: 'POST',
            data: prepareFormData(),
            success: handleSuccess,
            error: handleError
        });
    });
    
    /**
     * Validate the form before submission
     * @returns {boolean} Whether the form is valid
     */
    function validateForm() {
        // Check if prompt is empty
        if ($prompt.val().trim() === '') {
            showErrorMessage(saiapAdmin.i18n.errorEmptyPrompt);
            $prompt.focus();
            return false;
        }
        
        return true;
    }
    
    /**
     * Prepare form data for submission
     * @returns {Object} The prepared form data
     */
    function prepareFormData() {
        // Get the form data
        const formData = $form.serializeArray();
        const data = {};
        
        // First, capture provider so we know which model field to use
        let selectedProvider = null;

        // Collect non-model fields
        $.each(formData, function(i, field) {
            if (field.name === 'saiap_default_provider') {
                selectedProvider = field.value;
                data['provider'] = field.value;
            } else if (field.name === 'saiap_ai_prompt') {
                data['prompt'] = field.value;
            } else if (
                field.name !== 'saiap_openai_model' &&
                field.name !== 'saiap_anthropic_model' &&
                field.name !== 'saiap_gemini_model'
            ) {
                // Copy any other fields verbatim
                data[field.name] = field.value;
            }
        });

        // Determine the correct model based on the selected provider
        if (!selectedProvider) {
            // Fallback to current UI selection if provider wasn't serialized first
            selectedProvider = $('#saiap-provider').val();
            data['provider'] = selectedProvider;
        }

        switch (selectedProvider) {
            case 'anthropic':
                data['model'] = $('#saiap-anthropic-model').val();
                break;
            case 'gemini':
                data['model'] = $('#saiap-gemini-model').val();
                break;
            case 'openai':
            default:
                data['model'] = $('#saiap-model').val();
                break;
        }

        // Add the action and nonce
        data['action'] = 'saiap_generate_post';
        data['nonce'] = saiapAdmin.formNonce;

        return data;
    }
    
    /**
     * Handle successful AJAX response
     * @param {Object} response The response from the server
     */
    function handleSuccess(response) {
        // Stop the timer
        clearTimerAndResetButton();
        
        // Hide loader (kept as a safeguard)
        if (typeof window.hideLoader === 'function') {
            window.hideLoader();
        }
        
        if (response.success) {
            // Show success message
            showSuccessMessage(response.data.message, response.data.edit_url);
        } else {
            // Show error message
            showErrorMessage(response.data.message || 'An error occurred while generating the post.');
        }
    }
    
    /**
     * Handle AJAX error
     */
    function handleError() {
        // Stop the timer
        clearTimerAndResetButton();
        
        // Hide loader (kept as a safeguard)
        if (typeof window.hideLoader === 'function') {
            window.hideLoader();
        }
        
        // Show error message
        showErrorMessage(saiapAdmin.i18n.errorServer);
    }
    
    /**
     * Clear the timer and reset the button state
     */
    function clearTimerAndResetButton() {
        // Clear the timer
        if (generationTimer) {
            clearInterval(generationTimer);
            generationTimer = null;
        }
        
        // Reset the button
        $submit.prop('disabled', false).removeClass('disabled');
        $submit.text(originalButtonText || 'Generate Post');
    }
    
    /**
     * Show a success message
     * @param {string} message The success message
     * @param {string} editUrl The URL to edit the generated post
     */
    function showSuccessMessage(message, editUrl) {
        const noticeId = 'saiap-success-notice-' + Date.now(); // Unique ID for the notice
        const successMessageHTML = `
            <div id="${noticeId}" class="notice notice-success is-dismissible">
                <p>${message}</p>
                <p><a href="${editUrl}" target="_blank">${saiapAdmin.i18n.editPost}</a></p>
                <button type="button" class="notice-dismiss">
                    <span class="screen-reader-text">Dismiss this notice.</span>
                </button>
            </div>
        `;
        $form.before(successMessageHTML);

        // Add click handler for the dismiss button
        $('#' + noticeId + ' .notice-dismiss').on('click', function(e) {
            e.preventDefault();
            $('#' + noticeId).remove();
        });
    }
    
    /**
     * Show an error message
     * @param {string} message The error message
     */
    function showErrorMessage(message) {
        const noticeId = 'saiap-error-notice-' + Date.now(); // Unique ID for the notice
        const errorMessageHTML = `
            <div id="${noticeId}" class="notice notice-error is-dismissible">
                <p>${message}</p>
                <button type="button" class="notice-dismiss">
                    <span class="screen-reader-text">Dismiss this notice.</span>
                </button>
            </div>
        `;
        $form.before(errorMessageHTML);

        // Add click handler for the dismiss button
        $('#' + noticeId + ' .notice-dismiss').on('click', function(e) {
            e.preventDefault();
            $('#' + noticeId).remove();
        });
    }
    
    // Clean up timers when page is unloaded
    $(window).on('beforeunload', function() {
        if (generationTimer) {
            clearInterval(generationTimer);
        }
    });
});
