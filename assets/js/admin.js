jQuery(document).ready(function($) {
    // Initialize SAIAP global namespace
    window.SAIAP = window.SAIAP || {};
    
    // UI functions namespace
    SAIAP.ui = {
        // Function to add animation classes to elements
        animateElements: function() {
            // Add fade-in animation to cards
            $('.card').addClass('fade-in');
            
            // Add slide-in animation for prompt items
            $('.saiap-all-prompts-list .saiap-prompt-item').addClass('slide-in');
            
            // Add staggered animations to lists
            $('.saiap-prompt-buttons button').each(function(index) {
                $(this).css('animation-delay', (index * 0.1) + 's');
                $(this).addClass('fade-in');
            });
        },

        // Function to create skeleton loaders
        createSkeletonLoader: function(lines = 3, container) {
            let html = '<div class="skeleton-loader" style="height: auto; padding: 16px;">';
            
            // Add a heading skeleton
            html += '<div class="skeleton-line short" style="height: 24px; margin-bottom: 16px;"></div>';
            
            // Add paragraph skeletons
            for (let i = 0; i < lines; i++) {
                const width = i === lines - 1 ? 'medium' : 'long';
                html += `<div class="skeleton-line ${width}"></div>`;
            }
            
            html += '</div>';
            
            if (container) {
                $(container).html(html);
            }
            
            return html;
        },

        // Function to show loading state on buttons
        showButtonLoading: function(button, isLoading) {
            const $button = $(button);
            
            if (isLoading) {
                const originalText = $button.text();
                $button.data('original-text', originalText);
                $button.addClass('button-loading');
                $button.prop('disabled', true);
            } else {
                const originalText = $button.data('original-text');
                $button.removeClass('button-loading');
                $button.prop('disabled', false);
                
                if (originalText) {
                    $button.text(originalText);
                }
            }
        },
        
        // Initialize tooltips
        initTooltips: function() {
            $('.tooltip').each(function() {
                const tooltipText = $(this).data('tooltip');
                if (tooltipText) {
                    $(this).append(`<span class="tooltip-text">${tooltipText}</span>`);
                }
            });
        }
    };
    
    // Initialize animations
    SAIAP.ui.animateElements();
    
    // Initialize tooltips
    SAIAP.ui.initTooltips();
    
    // Add tooltip class to elements with title attribute
    $('[title]').each(function() {
        const title = $(this).attr('title');
        $(this).addClass('tooltip');
        $(this).data('tooltip', title);
        $(this).removeAttr('title');
    });

    // Handle license key clearing
    $('#saiap-clear-license').on('click', function(e) {
        e.preventDefault();
        
        if (!confirm('Are you sure you want to clear your license key? This will deactivate the premium features.')) {
            return;
        }
        
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                'action': 'saiap_save_license',
                'saiap_license_key': '',
                'saiap_license_form_nonce': $('#saiap_license_form_nonce').val()
            },
            success: function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('Failed to clear license key. Please try again.');
                }
            }
        });
    });

    // Handle license form submission (manual license key entry)
    $('#saiap-activate-license').on('click', function(e) {
        e.preventDefault();
        
        const licenseKey = $('#saiap-license-key').val().trim();
        const $submitButton = $(this);
        const originalText = $submitButton.text();
        
        if (!licenseKey) {
            alert('Please enter a license key.');
            return;
        }
        
        // Show loading state
        $submitButton.prop('disabled', true).text('Validating...');
        
        // Save and validate the license key
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                'action': 'saiap_save_license',
                'saiap_license_key': licenseKey,
                'saiap_license_form_nonce': $('#saiap_license_form_nonce').val()
            },
            success: function(response) {
                if (response.success) {
                    // License key saved - show validation result
                    if (response.data && response.data.validation) {
                        if (response.data.validation.isValid) {
                            alert('License key saved and validated successfully!');
                            location.reload();
                        } else {
                            alert('License key saved but validation failed: ' + (response.data.validation.error || 'Unknown error'));
                            $submitButton.prop('disabled', false).text(originalText);
                        }
                    } else {
                        alert('License key saved successfully!');
                        location.reload();
                    }
                } else {
                    alert('Failed to save license key. Please try again.');
                    $submitButton.prop('disabled', false).text(originalText);
                }
            },
            error: function() {
                alert('Error saving license key. Please try again.');
                $submitButton.prop('disabled', false).text(originalText);
            }
        });
    });

    // API Settings save function
    window.saveApiKeys = function() {
        var form = document.getElementById('saiap-api-settings-form');
        var btn = document.getElementById('saiap-save-api-keys');
        
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Saving...';
        }
        
        var formData = new FormData(form);
        formData.append('action', 'saiap_save_api_keys');
        
        var nonceField = document.querySelector('input[name="saiap_api_keys_nonce"]');
        if (nonceField) {
            formData.append('saiap_api_keys_nonce', nonceField.value);
        }
        
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function(response) {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Save API Settings';
                }
                
                var messageType = response.success ? 'success' : 'error';
                var message = response.success 
                    ? (response.data?.message || 'API keys saved successfully.') 
                    : (response.data || 'Error saving API keys.');
                
                showApiMessage(messageType, message);
            },
            error: function() {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Save API Settings';
                }
                showApiMessage('error', 'Server error occurred. Please try again later.');
            }
        });
    };
    
    function showApiMessage(type, message) {
        var msgElem = document.getElementById('api-settings-message');
        if (msgElem) {
            msgElem.innerHTML = '<div class="notice notice-' + type + ' inline"><p>' + message + '</p></div>';
            msgElem.style.display = 'block';
            
            setTimeout(function() {
                msgElem.style.display = 'none';
            }, 5000);
        }
    }

    // Privacy Settings save function
    window.savePrivacySettings = function() {
        var form = document.getElementById('saiap-privacy-settings-form');
        var btn = document.getElementById('saiap-save-privacy');
        
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Saving...';
        }
        
        var formData = new FormData(form);
        formData.append('action', 'saiap_save_privacy_settings');
        
        var nonceField = document.querySelector('input[name="saiap_privacy_nonce"]');
        if (nonceField) {
            formData.append('saiap_privacy_nonce', nonceField.value);
        }
        
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function(response) {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Save Privacy Settings';
                }
                
                var messageType = response.success ? 'success' : 'error';
                var message = response.success 
                    ? (response.data?.message || 'Privacy settings saved successfully.') 
                    : (response.data || 'Error saving privacy settings.');
                
                showPrivacyMessage(messageType, message);
            },
            error: function() {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Save Privacy Settings';
                }
                showPrivacyMessage('error', 'Server error occurred. Please try again later.');
            }
        });
    };
    
    function showPrivacyMessage(type, message) {
        var msgElem = document.getElementById('privacy-settings-message');
        if (msgElem) {
            msgElem.innerHTML = '<div class="notice notice-' + type + ' inline"><p>' + message + '</p></div>';
            msgElem.style.display = 'block';
            
            setTimeout(function() {
                msgElem.style.display = 'none';
            }, 5000);
        }
    }

    // Notification Settings save function
    window.saveNotificationSettings = function() {
        var form = document.getElementById('saiap-notifications-form');
        var btn = document.getElementById('saiap-save-notifications');

        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Saving...';
        }

        var formData = new FormData(form);
        formData.append('action', 'saiap_save_notifications');

        var nonceField = document.querySelector('input[name="saiap_notifications_nonce"]');
        if (nonceField) {
            formData.append('saiap_notifications_nonce', nonceField.value);
        }

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function(response) {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Save Notification Settings';
                }

                var messageType = response.success ? 'success' : 'error';
                var message = response.success 
                    ? (response.data?.message || 'Notification settings saved successfully.') 
                    : (response.data || 'Error saving notification settings.');

                showNotificationsMessage(messageType, message);
            },
            error: function() {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Save Notification Settings';
                }
                showNotificationsMessage('error', 'Server error occurred. Please try again later.');
            }
        });
    };

    function showNotificationsMessage(type, message) {
        var msgElem = document.getElementById('notifications-settings-message');
        if (msgElem) {
            msgElem.innerHTML = '<div class="notice notice-' + type + ' inline"><p>' + message + '</p></div>';
            msgElem.style.display = 'block';

            setTimeout(function() {
                msgElem.style.display = 'none';
            }, 5000);
        }
    }

    // Tracking consent notice handlers
    $('#saiap-tracking-allow').on('click', function() {
        $.post(ajaxurl, {
            action: 'saiap_set_tracking_preference',
            preference: 'allow',
            nonce: saiapAdmin.trackingNonce || ''
        }, function() {
            $('#saiap-tracking-notice').fadeOut();
        });
    });
    
    $('#saiap-tracking-deny').on('click', function() {
        $.post(ajaxurl, {
            action: 'saiap_set_tracking_preference',
            preference: 'deny',
            nonce: saiapAdmin.trackingNonce || ''
        }, function() {
            $('#saiap-tracking-notice').fadeOut();
        });
    });

    // Generate tab CTA show/dismiss logic using sessionStorage
    (function initGenerateCta() {
        try {
            var dismissed = sessionStorage.getItem('saiap_generate_cta_dismissed') === '1';
            var $cta = $('#saiap-generate-cta');
            if ($cta.length) {
                if (!dismissed) {
                    $cta.show();
                }
                $('#saiap-generate-cta-dismiss').on('click', function(e) {
                    e.preventDefault();
                    sessionStorage.setItem('saiap_generate_cta_dismissed', '1');
                    $cta.fadeOut(150);
                });
            }
        } catch (e) {
            // no-op if sessionStorage is unavailable
        }
    })();
});