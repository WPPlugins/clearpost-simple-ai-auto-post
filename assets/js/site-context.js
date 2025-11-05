/**
 * Site Context Management functionality for ClearPost Simple AI Auto Post
 */
jQuery(document).ready(function($) {
    // Initialize SAIAP UI utilities if they don't exist
    window.SAIAP = window.SAIAP || {};
    window.SAIAP.ui = window.SAIAP.ui || {
        // Create skeleton loader for UI elements
        createSkeletonLoader: function(rows) {
            let html = '<div class="saiap-skeleton-loader">';
            for (let i = 0; i < rows; i++) {
                html += '<div class="skeleton-line"></div>';
            }
            html += '</div>';
            return html;
        },
        
        // Show loading state on a button
        showButtonLoading: function($button, isLoading) {
            if (isLoading) {
                $button.prop('disabled', true).addClass('button-loading');
            } else {
                $button.prop('disabled', false).removeClass('button-loading');
            }
        },
        
        // Apply animations to elements
        animateElements: function() {
            $('.saiap-context-section').addClass('animated');
        }
    };
    
    // Site Context Drawer Toggle functionality
    $('#saiap-toggle-context').on('click', function(e) {
        e.preventDefault();
        const $drawer = $('#saiap-context-display');
        const $toggleText = $('.saiap-toggle-text');
        const $toggleIcon = $('.saiap-toggle-icon');
        
        if ($drawer.is(':visible')) {
            // Close drawer
            $drawer.slideUp(300);
            $toggleText.text('View Details');
            $toggleIcon.text('▼');
        } else {
            // Open drawer
            $drawer.slideDown(300);
            $toggleText.text('Hide Details');
            $toggleIcon.text('▲');
            
            // Load context data if not already loaded and we're on the context tab
            if ($drawer.is(':empty') && window.location.search.includes('tab=site-context')) {
                loadSiteContext();
            }
        }
    });
    
    // Ensure drawer is open and load context on initial page load when on the site-context tab
    if ($('#saiap-context-display').length > 0 && window.location.search.includes('tab=site-context')) {
        const $drawer = $('#saiap-context-display');
        const $toggleText = $('.saiap-toggle-text');
        const $toggleIcon = $('.saiap-toggle-icon');

        // Open drawer immediately and show skeleton loader while fetching
        $drawer.show();
        if ($drawer.is(':empty')) {
            $drawer.html(SAIAP.ui.createSkeletonLoader(5));
        }
        $toggleText.text('Hide Details');
        $toggleIcon.text('▲');

        loadSiteContext();
    }
    
    /*
        Site Context Functions
    */
   
    // Update context button click handler
    $('#saiap-update-context').on('click', function(e) {
        e.preventDefault();
        const $button = $(this);
        $button.prop('disabled', true);
        
        // Show skeleton loader in context display
        $('#saiap-context-display').html(SAIAP.ui.createSkeletonLoader(5));
        
        // Make AJAX request
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'saiap_update_context',
                nonce: saiapAdmin.contextNonce
            },
            beforeSend: function() {
            },
            success: function(response) {
                SAIAP.ui.showButtonLoading($button, false);
                
                if (response.success) {
                    // Update the last updated timestamp if available
                    if (response.data && response.data.last_updated) {
                        $('.saiap-last-updated-time').text(response.data.last_updated);
                    }
                    
                    // Update the context display
                    $('#saiap-context-display').html('');
                    loadSiteContext();
                    
                    // Show success message with post count information
                    let postsMessage = '';
                    if (response.data && response.data.syncResult) {
                        const { totalProcessed, successCount } = response.data.syncResult;
                        postsMessage = totalProcessed > 0 ? 
                            `<p>Processed ${totalProcessed} posts (${successCount} successfully).</p>` : 
                            '<p>No posts were processed. Make sure your site has published content.</p>';
                    }
                    
                    const successMessage = `
                        <div class="notice notice-success is-dismissible">
                            <p class="body-text">${saiapAdmin.i18n.contextUpdated || 'Site context updated successfully.'}</p>
                            ${postsMessage}
                        </div>
                    `;
                    $('#saiap-context-display').before(successMessage);
                    
                    // Apply animations
                    setTimeout(SAIAP.ui.animateElements, 100);
                            } else {
                // Handle error with new error handling function
                const errorMessage = getErrorMessage(response.data);
                
                // Check if this is a license-related error for free users
                if (errorMessage.includes('Missing required fields') || 
                    errorMessage.includes('license key') || 
                    errorMessage.includes('License key not found')) {
                    showFreeUserMessage();
                } else {
                    // Show regular error message
                    const errorNotice = `
                        <div class="notice notice-error is-dismissible">
                            <p class="body-text">${errorMessage || saiapAdmin.i18n.contextError || 'Error updating site context.'}</p>
                        </div>
                    `;
                    $('#saiap-context-display').before(errorNotice);
                }
            }
            },
            error: function(xhr, status, error) {
                console.error('AJAX error occurred:', { xhr, status, error });
                SAIAP.ui.showButtonLoading($button, false);
                
                // Show error message
                const errorMessage = `
                    <div class="notice notice-error is-dismissible">
                        <p class="body-text">${saiapAdmin.i18n.contextError || 'Error updating site context.'}</p>
                    </div>
                `;
                $('#saiap-context-display').before(errorMessage);
            }
        });
    });

    // Function to load site context data asynchronously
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

    function handleContextError(errorData) {
        const errorMessage = getErrorMessage(errorData);

        // Check if this is a license-related error for free users
        if (errorMessage.includes('Missing required fields') || 
            errorMessage.includes('license key') || 
            errorMessage.includes('License key not found')) {
            showFreeUserMessage();
        } else {
            // Show regular error message
            $('#saiap-context-error').show();
        }
    }

    function showFreeUserMessage() {
        // Show an admin notice above the site context interface
        const noticeHtml = `
            <div class="notice notice-info saiap-site-context-premium-notice">
                <p><strong>The Secret to Posts that Rank (and Sound Like You)</strong></p>
                <p>This AI agent analyzes your existing content to understand your style, your audience, and your goals. It creates a custom context architecture that ensures your new posts naturally rank and sound like you.</p>
                <p>
                    <button class="button-primary premium-upgrade-btn">Grow organic traffic on autopilot</button>
                    <button class="button-secondary notice-dismiss-btn" style="margin-left: 10px;">Dismiss</button>
                </p>
            </div>
        `;
        
        // Add notice before the site context interface if it doesn't already exist
        if (!$('.saiap-site-context-premium-notice').length) {
            $('#saiap-context-display').before(noticeHtml);
        }

        // Handle upgrade button click
        $('.premium-upgrade-btn').on('click', function(e) {
            e.preventDefault();
            window.open('https://clearpostplugin.com/', '_blank');
        });

        // Handle dismiss button
        $('.notice-dismiss-btn').on('click', function(e) {
            e.preventDefault();
            $(this).closest('.notice').fadeOut();
        });
    }

    function loadSiteContext() {
        // Do not hide the drawer; keep it visible and update contents
        $('#saiap-context-error').hide();
        
        // Make AJAX request to fetch context data  
        $.ajax({
            url: saiapAdmin.ajaxurl,
            type: 'POST',
            data: {
                action: 'saiap_fetch_context',
                nonce: saiapAdmin.contextNonce
            },
            success: function(response) {
                
                if (response.success && response.data) {
                    // First-time experience: no context exists yet
                    if (response.data.no_context_yet) {
                        const firstTimeHtml = `
                            <div class="notice notice-info is-dismissible">
                                <p class="body-text"><strong>No site context yet</strong></p>
                                <p class="body-text">Click “Update Context Now” to generate your site summary, topics, style guide, and taxonomy rules. This helps the AI produce content that matches your site.</p>
                            </div>
                        `;
                        $('#saiap-context-display').html(firstTimeHtml);
                        return;
                    }
                    // Update the last updated timestamp if available
                    if (response.data.last_updated) {
                        $('.saiap-last-updated-time').text(response.data.last_updated);
                    }
                    
                    if (response.data.context) {
                        // If we don't already have the context display rendered (no cache)
                        if ($('#saiap-context-display .saiap-context-display').length === 0) {
                            // Render the context data
                            renderContextData(response.data.context);
                        }
                        
                        // Only show the context display if the drawer toggle indicates it should be visible
                        const $toggleText = $('.saiap-toggle-text');
                        if ($toggleText.text() === 'Hide Details') {
                            $('#saiap-context-display').show();
                        }
                    }
                } else {
                    // Handle error with new error handling function
                    handleContextError(response.data);
                }
            },
            error: function(xhr, status, error) {
                console.error('Context fetch AJAX error:', { xhr, status, error });
                $('#saiap-context-error').show();
            }
        });
    }
    
    // Function to render context data
    function renderContextData(context) {
        // Create the context display HTML
        const html = `
            <div class="saiap-context-display">
                <!-- Edit mode controls (hidden by default) -->
                <div id="saiap-edit-controls" style="display: none; margin-bottom: 20px;">
                    <button id="saiap-save-context" class="primary-button">
                        ${saiapAdmin.i18n.saveChanges || 'Save Changes'}
                    </button>
                    <button id="saiap-cancel-edit" class="secondary-button spacing-16">
                        ${saiapAdmin.i18n.cancel || 'Cancel'}
                    </button>
                    <div id="saiap-edit-loader" class="spinner" style="display: inline-block; margin-left: 10px; visibility: hidden;"></div>
                </div>
                
                <div class="saiap-context-section">
                    <h4>${saiapAdmin.i18n.siteSummary || 'Site Summary'}</h4>
                    <div class="saiap-context-content">
                        <!-- View mode -->
                        <div class="saiap-view-mode saiap-summary-view">
                            ${wpautop(escapeHtml(context.summary))}
                        </div>
                        <!-- Edit mode (hidden by default) -->
                        <div class="saiap-edit-mode saiap-summary-edit" style="display: none;">
                            <textarea id="saiap-summary-field" class="widefat" rows="6">${escapeHtml(context.summary)}</textarea>
                        </div>
                        <div class="spacing-16">
                            <button class="saiap-edit-context secondary-button">
                                ${saiapAdmin.i18n.edit || 'Edit'}
                            </button>
                        </div>
                    </div>
                </div>
                
                <div class="saiap-context-section">
                    <h4>${saiapAdmin.i18n.popularTopics || 'Popular Topics'}</h4>
                    <div class="saiap-context-content">
                        <div class="saiap-view-mode saiap-topics-view">
                            ${context.topics ? renderTopicsList(context.topics) : '<p>No popular topics found.</p>'}
                        </div>
                        <!-- Edit mode (hidden by default) -->
                        <div class="saiap-edit-mode saiap-topics-edit" style="display: none;">
                            <textarea id="saiap-topics-field" class="widefat" rows="6">${context.topics && Array.isArray(context.topics) ? context.topics.join('\n') : ''}</textarea>
                            <p class="small-text">${saiapAdmin.i18n.oneTopicPerLine || 'Enter one topic per line.'}</p>
                        </div>
                        <div class="spacing-16">
                            <button class="saiap-edit-context secondary-button">
                                ${saiapAdmin.i18n.edit || 'Edit'}
                            </button>
                        </div>
                    </div>
                </div>
                
                <div class="saiap-context-section">
                    <h4>${saiapAdmin.i18n.writingStyleGuide || 'Writing Style Guide'}</h4>
                    <div class="saiap-context-content">
                        <!-- View mode -->
                        <div class="saiap-view-mode saiap-style-guide-view">
                            ${context.style_guide ? wpautop(escapeHtml(context.style_guide)) : '<p>No style guide found.</p>'}
                        </div>
                        <!-- Edit mode (hidden by default) -->
                        <div class="saiap-edit-mode saiap-style-guide-edit" style="display: none;">
                            <textarea id="saiap-style-guide-field" class="widefat" rows="6">${escapeHtml(context.style_guide || '')}</textarea>
                        </div>
                        <div class="spacing-16">
                            <button class="saiap-edit-context secondary-button">
                                ${saiapAdmin.i18n.edit || 'Edit'}
                            </button>
                        </div>
                    </div>
                </div>
                
                <div class="saiap-context-section">
                    <h4>${saiapAdmin.i18n.customContext || 'Custom Context'}</h4>
                    <div class="saiap-context-content">
                        <div class="saiap-context-field" data-field="custom_context">
                            <!-- View mode -->
                            <div class="saiap-view-mode saiap-custom-context-view">
                                ${context.custom_context && context.custom_context.content ? wpautop(escapeHtml(context.custom_context.content)) : '<p>No custom context added yet. Click "Edit" to add your own context information.</p>'}
                            </div>
                            <!-- Edit mode (hidden by default) -->
                            <div class="saiap-edit-mode saiap-custom-context-edit" style="display: none;">
                                <textarea id="saiap-custom-context-field" class="widefat" rows="6">${context.custom_context && context.custom_context.content ? escapeHtml(context.custom_context.content) : ''}</textarea>
                                <p class="small-text">${saiapAdmin.i18n.customContextHelp || 'Add any additional context that will help the AI understand your site better.'}</p>
                            </div>
                            <div class="spacing-16">
                                <button class="saiap-edit-context secondary-button">
                                    ${saiapAdmin.i18n.edit || 'Edit'}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="saiap-context-section">
                    <h4>${saiapAdmin.i18n.taxonomySettings || 'Tag and Category Settings'}</h4>
                    <div class="saiap-context-content">
                        <div class="saiap-context-field" data-field="taxonomy_settings">
                            <!-- View mode -->
                            <div class="saiap-view-mode saiap-taxonomy-settings-view">
                                ${context.taxonomy_settings ? wpautop(escapeHtml(context.taxonomy_settings)) : '<p>No taxonomy rules defined yet. Click "Edit" to add rules for automatic categorization and tagging.</p>'}
                            </div>
                            <!-- Edit mode (hidden by default) -->
                            <div class="saiap-edit-mode saiap-taxonomy-settings-edit" style="display: none;">
                                <textarea id="saiap-taxonomy-settings-field" class="widefat" rows="8">${escapeHtml(context.taxonomy_settings || '')}</textarea>
                                <p class="small-text">${saiapAdmin.i18n.taxonomySettingsHelp || 'Define rules for automatic categorization and tagging. Example: "Technology posts should be in Tech category" or "Posts about AI should have artificial-intelligence tag".'}</p>
                                <div class="taxonomy-examples" style="margin-top: 10px; padding: 10px; background: #f5f5f5; border-radius: 4px;">
                                    <strong>Examples:</strong><br>
                                    • Technology posts should be in "Tech" category<br>
                                    • Posts about cooking should have "recipes" and "food" tags<br>
                                    • Business content should be in "Business" category with "entrepreneurship" tag<br>
                                    • How-to posts should have "tutorial" and "guide" tags
                                </div>
                            </div>
                            <div class="spacing-16">
                                <button class="saiap-edit-context secondary-button">
                                    ${saiapAdmin.i18n.edit || 'Edit'}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        `;
        
        // Add the HTML to the page
        $('#saiap-context-display').html(html);
        
        // Attach event handlers for edit buttons
        attachEditEventHandlers();
    }
    
    // Helper function to render topics list
    function renderTopicsList(topics) {
        if (!topics || !Array.isArray(topics) || topics.length === 0) {
            return `<p>${saiapAdmin.i18n.noTopicsFound || 'No topics found.'}</p>`;
        }
        
        return `<ul>${topics.map(topic => `<li>${escapeHtml(topic)}</li>`).join('')}</ul>`;
    }
    
    // Helper function to escape HTML
    function escapeHtml(text) {
        if (!text) return '';
        return text
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }
    
    // Helper function to convert newlines to paragraphs (like WordPress wpautop)
    function wpautop(text) {
        if (!text) return '';
        return '<p>' + text.replace(/\n\n/g, '</p><p>').replace(/\n/g, '<br>') + '</p>';
    }
    
    // Function to attach event handlers for edit buttons
    function attachEditEventHandlers() {
        // Handle Edit Context button click
        $('.saiap-edit-context').off('click').on('click', function(e) {
            e.preventDefault();
            
            // Show edit mode, hide view mode
            $('.saiap-edit-mode').show();
            $('.saiap-view-mode').hide();
            
            // Show edit controls, hide regular controls
            $('#saiap-edit-controls').show();
            $('#saiap-update-context, .saiap-edit-context').hide();
        });
        
        // Handle Cancel button click
        $('#saiap-cancel-edit').off('click').on('click', function(e) {
            e.preventDefault();
            
            // Hide edit mode, show view mode
            $('.saiap-edit-mode').hide();
            $('.saiap-view-mode').show();
            
            // Hide edit controls, show regular controls
            $('#saiap-edit-controls').hide();
            $('#saiap-update-context, .saiap-edit-context').show();
        });

        // Handle Save button click
        $('#saiap-save-context').off('click').on('click', function(e) {
            e.preventDefault();
            const $button = $(this);
            
            // Show loading state
            $('#saiap-edit-loader').css('visibility', 'visible');
            $button.prop('disabled', true);
            
            // Collect data from form
            const summary = $('#saiap-summary-field').val() || '';
            
            // Handle topics - convert from textarea to array
            const topicsText = $('#saiap-topics-field').val() || '';
            const topics = topicsText.split('\n')
                .map(line => line.trim())
                .filter(line => line.length > 0);
            
            // Handle style guide
            const styleGuide = $('#saiap-style-guide-field').val() || '';
            
            // Handle custom context
            const customContextContent = $('#saiap-custom-context-field').val() || '';
            
            // Handle taxonomy settings
            const taxonomySettings = $('#saiap-taxonomy-settings-field').val() || '';
            
            // Create data object
            const contextFields = {
                summary: summary,
                topics: topics,
                style_guide: styleGuide,
                custom_context: {
                    content: customContextContent
                },
                taxonomy_settings: taxonomySettings
            };
            
            // Send AJAX request to update context fields
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'saiap_update_context_fields',
                    nonce: saiapAdmin.contextNonce,
                    context_fields: contextFields
                },
                success: function(response) {
                    // Hide loading state
                    $('#saiap-edit-loader').css('visibility', 'hidden');
                    $button.prop('disabled', false);
                    
                    if (response.success) {
                        // Update the view mode with new values
                        $('.saiap-summary-view').html(wpautop(escapeHtml(summary)));
                        $('.saiap-topics-view').html(renderTopicsList(topics));
                        $('.saiap-style-guide-view').html(wpautop(escapeHtml(styleGuide)));
                        $('.saiap-custom-context-view').html(
                            customContextContent ? wpautop(escapeHtml(customContextContent)) : 
                            '<p>No custom context added yet. Click "Edit" to add your own context information.</p>'
                        );
                        $('.saiap-taxonomy-settings-view').html(
                            taxonomySettings ? wpautop(escapeHtml(taxonomySettings)) : 
                            '<p>No taxonomy rules defined yet. Click "Edit" to add rules for automatic categorization and tagging.</p>'
                        );
                        
                        // Hide edit mode, show view mode
                        $('.saiap-edit-mode').hide();
                        $('.saiap-view-mode').show();
                        
                        // Hide edit controls, show regular controls
                        $('#saiap-edit-controls').hide();
                        $('#saiap-update-context, .saiap-edit-context').show();
                        
                        // Show success message
                        const successMessage = `
                            <div class="notice notice-success is-dismissible">
                                <p class="body-text">${saiapAdmin.i18n.contextUpdated || 'Site context fields updated successfully!'}</p>
                            </div>
                        `;
                        $('#saiap-context-display').before(successMessage);
                        
                        // Apply animations
                        setTimeout(SAIAP.ui.animateElements, 100);
                    } else {
                        // Handle error with new error handling function
                        const errorMessage = getErrorMessage(response.data);
                        
                        // Check if this is a license-related error for free users
                        if (errorMessage.includes('Missing required fields') || 
                            errorMessage.includes('license key') || 
                            errorMessage.includes('License key not found')) {
                            showFreeUserMessage();
                        } else {
                            // Show regular error message
                            const errorNotice = `
                                <div class="notice notice-error is-dismissible">
                                    <p class="body-text">${errorMessage || saiapAdmin.i18n.contextUpdateError || 'Failed to update context fields. Please try again.'}</p>
                                </div>
                            `;
                            $('#saiap-context-display').before(errorNotice);
                        }
                    }
                },
                error: function(xhr, status, error) {
                    // Hide loading state
                    $('#saiap-edit-loader').css('visibility', 'hidden');
                    $button.prop('disabled', false);
                    
                    // Show error message
                    const errorMessage = `
                        <div class="notice notice-error is-dismissible">
                            <p class="body-text">${saiapAdmin.i18n.contextUpdateError || 'Failed to update context fields. Please try again.'}</p>
                        </div>
                    `;
                    $('#saiap-context-display').before(errorMessage);
                }
            });
        });
    }

    // Expose public functions
    window.SAIAP = window.SAIAP || {};
    window.SAIAP.context = {
        load: loadSiteContext,
        render: renderContextData
    };
}); 