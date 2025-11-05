<?php
/**
 * AI Requests
 *
 * This file contains all AI model provider requests.
 *
 * @package Simple_Ai_Auto_Post
 * @since 1.0.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// Make sure this file is being included by a parent file.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Make a generic AI request to any supported provider
 *
 * @param string $user_message The user's message
 * @param string $provider The AI provider (openai, anthropic, or gemini)
 * @param string $model The AI model to use
 * @param string $system_prompt Optional system prompt
 * @return string|WP_Error The AI response content or error
 */
function saiap_make_ai_request( $user_message, $provider = 'openai', $model = '', $system_prompt = '' ) {
	// Get API key
	$api_key = get_option( 'saiap_' . $provider . '_api_key' );
	if ( empty( $api_key ) ) {
		return new WP_Error( 'missing_api_key', 'API key not configured for ' . $provider );
	}

	// Prepare messages
	$messages = array();
	if ( ! empty( $system_prompt ) ) {
		$messages[] = array( 'role' => 'system', 'content' => $system_prompt );
	}
	$messages[] = array( 'role' => 'user', 'content' => $user_message );

    // Make API call based on provider
    if ( $provider === 'openai' ) {
        $schema = array(
            'type'       => 'object',
            'properties' => array(
                'chat_message'   => array(
                    'type'        => 'string',
                    'description' => 'Brief explanation of what you changed or a conversational response.',
                ),
                'has_edit'       => array(
                    'type'        => 'boolean',
                    'description' => 'Whether an edit was made to the content.',
                ),
                'edited_content' => array(
                    'type'        => 'string',
                    'description' => 'The complete edited content. If no edit is made, this should be an empty string.',
                ),
            ),
            'required'   => array( 'chat_message', 'has_edit', 'edited_content' ),
            'additionalProperties' => false,
        );

        // Convert messages to Responses API input format
        $input = array();
        foreach ( $messages as $m ) {
            $input[] = array(
                'role'    => $m['role'],
                'content' => array(
                    array( 'type' => 'input_text', 'text' => $m['content'] ),
                ),
            );
        }

        $response = wp_remote_post( 'https://api.openai.com/v1/responses', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type' => 'application/json',
            ),
            'body' => wp_json_encode( array(
                'model' => $model ?: 'gpt-5',
                'tools' => array( array( 'type' => 'web_search' ) ),
                'input' => $input,
                'text' => array(
                    'format' => array(
                        'type' => 'json_schema',
                        'name' => 'json_responder',
                        'schema' => $schema,
                        'strict' => true,
                    )
				),
            ) ),
            'timeout' => 180,
        ) );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );

        // Responses API returns output_text or output tree
        if ( isset( $data['output_text'] ) && is_string( $data['output_text'] ) && $data['output_text'] !== '' ) {
            return $data['output_text'];
        }
        if ( isset( $data['output'][0]['content'][0]['text'] ) && is_string( $data['output'][0]['content'][0]['text'] ) ) {
            return $data['output'][0]['content'][0]['text'];
        }

        if ( isset( $data['error']['message'] ) ) {
            return new WP_Error( 'api_error', 'OpenAI API Error: ' . sanitize_text_field( $data['error']['message'] ) );
        }

        return new WP_Error( 'invalid_response', 'Invalid response from OpenAI Responses API' );
		
	} elseif ( $provider === 'anthropic' ) {
		$tool_schema = array(
			'type'          => 'custom',
			'name'          => 'json_responder',
			'description'   => 'Responds with a JSON object containing a chat message and edited content.',
			'input_schema'  => array(
				'type'       => 'object',
				'properties' => array(
					'chat_message'   => array(
						'type'        => 'string',
						'description' => 'Brief explanation of what you changed or a conversational response.',
					),
					'has_edit'       => array(
						'type'        => 'boolean',
						'description' => 'Whether an edit was made to the content.',
					),
					'edited_content' => array(
						'type'        => 'string',
						'description' => 'The complete edited content. If no edit is made, this should be an empty string.',
					),
				),
				'required'   => array( 'chat_message', 'has_edit', 'edited_content' ),
			),
		);

		// Extract system message for Anthropic API format
		$system_content = '';
		$anthropic_messages = array();
		
		foreach ( $messages as $message ) {
			if ( $message['role'] === 'system' ) {
				$system_content = $message['content'];
			} else {
				$anthropic_messages[] = $message;
			}
		}

		// Prepare request body for Anthropic (enable web search + JSON tool)
		$request_body = array(
			'model'       => $model ?: 'claude-sonnet-4-20250514',
			'messages'    => $anthropic_messages,
			'tool_choice' => array( 'type' => 'tool', 'name' => 'json_responder' ),
			'tools'       => array( array( 'type' => 'web_search_20250305', 'name' => 'web_search' ), $tool_schema ),
		);

		// Add system parameter if we have system content
		if ( ! empty( $system_content ) ) {
			$request_body['system'] = $system_content;
		}

		$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', array(
			'headers' => array(
				'x-api-key'         => $api_key,
				'anthropic-version' => '2023-06-01',
				'Content-Type'      => 'application/json',
			),
			'body'    => wp_json_encode( $request_body ),
			'timeout' => 120,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( $status_code !== 200 ) {
			$error_message = 'Anthropic API error: ';
			$body          = wp_remote_retrieve_body( $response );
			$data          = json_decode( $body, true );

			if ( isset( $data['error']['message'] ) ) {
				$error_message .= sanitize_text_field( $data['error']['message'] );
			} else {
				$error_message .= 'HTTP status ' . $status_code;
			}

			return new WP_Error( 'api_error', $error_message );
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( isset( $data['content'] ) && is_array( $data['content'] ) ) {
			foreach ( $data['content'] as $content_block ) {
				if (
					isset( $content_block['type'] ) &&
					'tool_use' === $content_block['type'] &&
					isset( $content_block['name'] ) &&
					'json_responder' === $content_block['name'] &&
					isset( $content_block['input'] )
				) {
					return wp_json_encode( $content_block['input'] );
				}
			}
		}

		if ( isset( $data['error']['message'] ) ) {
			return new WP_Error( 'api_error', 'Anthropic API Error: ' . sanitize_text_field( $data['error']['message'] ) );
		}

		return new WP_Error( 'invalid_response', 'Invalid response from Anthropic API. Expected a tool_use block.' );

	} elseif ( $provider === 'gemini' ) {
		// Convert messages to Gemini format
		$gemini_messages = array();
		foreach ( $messages as $message ) {
			if ( $message['role'] === 'system' ) {
				// Add system message as user message
				$gemini_messages[] = array(
					'role'  => 'user',
					'parts' => array(
						array( 'text' => $message['content'] ),
					),
				);
				// Add a model response
				$gemini_messages[] = array(
					'role'  => 'model',
					'parts' => array(
						array( 'text' => "I understand. I'll follow these instructions." ),
					),
				);
			} elseif ( $message['role'] === 'user' ) {
				$gemini_messages[] = array(
					'role'  => 'user',
					'parts' => array(
						array( 'text' => $message['content'] ),
					),
				);
			} elseif ( $message['role'] === 'assistant' ) {
				$gemini_messages[] = array(
					'role'  => 'model',
					'parts' => array(
						array( 'text' => $message['content'] ),
					),
				);
			}
		}

		$schema = array(
			'type'       => 'OBJECT',
			'properties' => array(
				'chat_message'   => array(
					'type' => 'STRING',
					'description' => 'Brief explanation of what you changed or a conversational response.',
				),
				'has_edit'       => array(
					'type' => 'BOOLEAN',
					'description' => 'Whether an edit was made to the content.',
				),
				'edited_content' => array(
					'type' => 'STRING',
					'description' => 'The complete edited content. If no edit is made, this should be an empty string.',
				),
			),
			'required'   => array( 'chat_message', 'has_edit', 'edited_content' ),
		);

		// Prepare Gemini request body
		$gemini_request = array(
			'contents'         => $gemini_messages,
			'generationConfig' => array(
				'response_mime_type' => 'application/json',
				'response_schema'    => $schema,
				'maxOutputTokens'    => 4096,
				'temperature'        => 0.7,
				'topP'               => 0.95,
				'topK'               => 40,
			),
		);

		// Build URL with API key
		$model_id = $model ?: 'gemini-2.5-flash-preview-04-17';
		$url      = "https://generativelanguage.googleapis.com/v1beta/models/{$model_id}:generateContent?key={$api_key}";

		// Make request to Gemini API
		$response = wp_remote_post(
			$url,
			array(
				'headers' => array(
					'Content-Type' => 'application/json',
				),
				'body'    => wp_json_encode( $gemini_request ),
				'timeout' => 120,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( $status_code !== 200 ) {
			$error_message = 'Gemini API error: ';
			$body          = wp_remote_retrieve_body( $response );
			$data          = json_decode( $body, true );

			if ( isset( $data['error']['message'] ) ) {
				$error_message .= sanitize_text_field( $data['error']['message'] );
			} else {
				$error_message .= 'HTTP status ' . $status_code;
			}

			return new WP_Error( 'api_error', $error_message );
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		// Check for error in response body, even with 200 status
		if ( isset( $data['error']['message'] ) ) {
			return new WP_Error( 'api_error', 'Gemini API Error: ' . sanitize_text_field( $data['error']['message'] ) );
		}

		// Check response structure
		if ( ! $data ||
			! isset( $data['candidates'] ) ||
			! isset( $data['candidates'][0] ) ||
			! isset( $data['candidates'][0]['content'] ) ||
			! isset( $data['candidates'][0]['content']['parts'] ) ||
			! isset( $data['candidates'][0]['content']['parts'][0] ) ||
			! isset( $data['candidates'][0]['content']['parts'][0]['text'] ) ) {
			return new WP_Error( 'invalid_response', 'Invalid response from Gemini API. Please check your API key and try again.' );
		}

		return $data['candidates'][0]['content']['parts'][0]['text'];
	}
	
	return new WP_Error( 'unsupported_provider', 'Unsupported provider: ' . $provider );
}

/**
 * Generate post content using AI APIs
 *
 * @param string $prompt The user's prompt
 * @param string $model The AI model to use
 * @param string $provider The AI provider (openai or anthropic)
 * @return array Generated content with title, content, link and link title
 */
function saiap_generate_post_content( $prompt, $model = 'gpt-5', $provider = 'openai' ) {
	// Prepare the request data
	$request_data = array(
		'model'      => $model,
		'messages'   => array(
			array(
				'role'    => 'system',
				'content' => saiap_get_system_prompt(),
			),
			array(
				'role'    => 'user',
				'content' => $prompt,
			),
		),
	);

	// For users with premium license keys, try premium API first. If it fails due to auth, fall back to local API
	$license_key = get_option( 'saiap_license_key', '' );
	if ( ! empty( $license_key ) ) {
		try {
			return saiap_generate_premium_content( $request_data, $provider );
		} catch ( Exception $e ) {
			// If premium service fails due to auth issues, fall back to local API
			// This allows graceful degradation for invalid keys
			if ( strpos( $e->getMessage(), 'license' ) !== false || strpos( $e->getMessage(), 'auth' ) !== false ) {
				// Continue to local API below
			} else {
				// Re-throw non-auth errors
				throw $e;
			}
		}
	}

	// Make direct request to the appropriate API (either no license key or auth failed)
	$api_key = '';

	if ( $provider === 'anthropic' ) {
		// Request to Anthropic API
		$api_key = get_option( 'saiap_anthropic_api_key' );

		if ( empty( $api_key ) ) {
			throw new Exception( 'Anthropic API key is required. Please enter your API key in the settings.' );
		}

		// Extract system message for Anthropic API format
		$system_content = '';
		$anthropic_messages = array();
		
		foreach ( $request_data['messages'] as $message ) {
			if ( $message['role'] === 'system' ) {
				$system_content = $message['content'];
			} else {
				$anthropic_messages[] = $message;
			}
		}

		// Prepare request body for Anthropic
		$anthropic_request_data = array(
			'model'      => $request_data['model'],
			'messages'   => $anthropic_messages,
		);

		// Add system parameter if we have system content
		if ( ! empty( $system_content ) ) {
			$anthropic_request_data['system'] = $system_content;
		}

		$response = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			array(
				'headers' => array(
					'x-api-key'         => $api_key,
					'anthropic-version' => '2023-06-01',
					'Content-Type'      => 'application/json',
				),
				'body'    => wp_json_encode( $anthropic_request_data ),
				'timeout' => 120,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( $response->get_error_message() ) );
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( $status_code !== 200 ) {
			$error_message = 'Anthropic API error: ';
			$body          = wp_remote_retrieve_body( $response );
			$data          = json_decode( $body, true );

			if ( isset( $data['error']['message'] ) ) {
				$error_message .= sanitize_text_field( $data['error']['message'] );
			} else {
				$error_message .= 'HTTP status ' . $status_code;
			}

			throw new Exception( esc_html( $error_message ) );
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( ! $data || ! isset( $data['content'][0]['text'] ) ) {
			throw new Exception( 'Invalid response from Anthropic API. Please check your API key and try again.' );
		}

		$content = $data['content'][0]['text'];

	} elseif ( $provider === 'gemini' ) {
		// Request to Gemini API
		$api_key = get_option( 'saiap_gemini_api_key' );

		if ( empty( $api_key ) ) {
			throw new Exception( 'Gemini API key is required. Please enter your API key in the settings.' );
		}

		// Convert messages to Gemini format
		$gemini_messages = array();
		foreach ( $request_data['messages'] as $message ) {
			if ( $message['role'] === 'system' ) {
				// Add system message as user message
				$gemini_messages[] = array(
					'role'  => 'user',
					'parts' => array(
						array( 'text' => $message['content'] ),
					),
				);
				// Add a model response
				$gemini_messages[] = array(
					'role'  => 'model',
					'parts' => array(
						array( 'text' => "I understand. I'll follow these instructions." ),
					),
				);
			} elseif ( $message['role'] === 'user' ) {
				$gemini_messages[] = array(
					'role'  => 'user',
					'parts' => array(
						array( 'text' => $message['content'] ),
					),
				);
			} elseif ( $message['role'] === 'assistant' ) {
				$gemini_messages[] = array(
					'role'  => 'model',
					'parts' => array(
						array( 'text' => $message['content'] ),
					),
				);
			}
		}

		// Prepare Gemini request body
		$gemini_request = array(
			'contents'         => $gemini_messages,
			'generationConfig' => array(
				'temperature'     => 0.7,
				'topP'            => 0.95,
				'topK'            => 40,
			),
		);

		// Build URL with API key
		$model_id = $model;
		$url      = "https://generativelanguage.googleapis.com/v1beta/models/{$model_id}:generateContent?key={$api_key}";

		// Make request to Gemini API
		$response = wp_remote_post(
			$url,
			array(
				'headers' => array(
					'Content-Type' => 'application/json',
				),
				'body'    => wp_json_encode( $gemini_request ),
				'timeout' => 120,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( $response->get_error_message() ) );
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( $status_code !== 200 ) {
			$error_message = 'Gemini API error: ';
			$body          = wp_remote_retrieve_body( $response );
			$data          = json_decode( $body, true );

			if ( isset( $data['error']['message'] ) ) {
				$error_message .= sanitize_text_field( $data['error']['message'] );
			} else {
				$error_message .= 'HTTP status ' . $status_code;
			}

			throw new Exception( esc_html( $error_message ) );
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		// Check response structure
		if ( ! $data ||
			! isset( $data['candidates'] ) ||
			! isset( $data['candidates'][0] ) ||
			! isset( $data['candidates'][0]['content'] ) ||
			! isset( $data['candidates'][0]['content']['parts'] ) ||
			! isset( $data['candidates'][0]['content']['parts'][0] ) ||
			! isset( $data['candidates'][0]['content']['parts'][0]['text'] ) ) {
			throw new Exception( 'Invalid response from Gemini API. Please check your API key and try again.' );
		}

		$content = $data['candidates'][0]['content']['parts'][0]['text'];

    } elseif ( $provider === 'openai' ) {
        // Request to OpenAI Responses API
        $api_key = get_option( 'saiap_openai_api_key' );

        if ( empty( $api_key ) ) {
            throw new Exception( 'OpenAI API key is required. Please enter your API key in the settings.' );
        }

        // Convert messages to Responses API input format
        $input = array();
        foreach ( $request_data['messages'] as $m ) {
            $input[] = array(
                'role'    => $m['role'],
                'content' => array(
                    array( 'type' => 'input_text', 'text' => $m['content'] ),
                ),
            );
        }

        $response = wp_remote_post(
            'https://api.openai.com/v1/responses',
            array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $api_key,
                    'Content-Type'  => 'application/json',
                ),
                'body'    => wp_json_encode( array(
                    'model' => $request_data['model'],
                    'tools' => array( array( 'type' => 'web_search' ) ),
                    'input' => $input,
                ) ),
                'timeout' => 180,
            )
        );

        if ( is_wp_error( $response ) ) {
            throw new Exception( esc_html( $response->get_error_message() ) );
        }

        $status_code = wp_remote_retrieve_response_code( $response );
        if ( $status_code !== 200 ) {
            $error_message = 'OpenAI API error: ';
            $body          = wp_remote_retrieve_body( $response );
            $data          = json_decode( $body, true );

            if ( isset( $data['error']['message'] ) ) {
                $error_message .= sanitize_text_field( $data['error']['message'] );
            } else {
                $error_message .= 'HTTP status ' . $status_code;
            }

            throw new Exception( esc_html( $error_message ) );
        }

        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );

        // Responses API returns output_text or output tree
        if ( isset( $data['output_text'] ) && is_string( $data['output_text'] ) && $data['output_text'] !== '' ) {
            $content = $data['output_text'];
        } elseif ( isset( $data['output'][0]['content'][0]['text'] ) && is_string( $data['output'][0]['content'][0]['text'] ) ) {
            $content = $data['output'][0]['content'][0]['text'];
        } else {
            throw new Exception( 'Invalid response from OpenAI Responses API. Please check your API key and try again.' );
        }
	} else {
		// Unknown provider
		throw new Exception( 'Unknown AI provider: ' . esc_html( $provider ) . '. Please select OpenAI, Anthropic, or Gemini.' );
	}

	// Parse the response
	$regex   = '/Title: (.+)\n\nContent: (.+)\n\nLink: (.+)\nLink Title: (.+)/s';
	$matches = preg_match( $regex, $content, $parts );

	if ( ! $matches ) {
		return array(
			'title'     => 'AI Generated Post',
			'content'   => $content,
			'link'      => '',
			'linkTitle' => '',
		);
	}

	return array(
		'title'     => trim( $parts[1] ),
		'content'   => trim( $parts[2] ),
		'link'      => trim( $parts[3] ),
		'linkTitle' => trim( $parts[4] ),
	);
}


/**
 * Get available AI models for all providers
 *
 * @return array Array of models grouped by provider
 */
function saiap_get_ai_models() {
	$models = array(
		'openai'    => array(
			'gpt-5'       => 'GPT-5',
			'gpt-4.1'       => 'GPT-4.1',
		),
		'anthropic' => array(
			'claude-opus-4-20250514'	 => 'Claude Opus 4',
			'claude-sonnet-4-20250514'   => 'Claude Sonnet 4',
			'claude-3-7-sonnet-20250219' => 'Claude 3.7 Sonnet',
			'claude-3-5-sonnet-20241022' => 'Claude 3.5 Sonnet',
			'claude-3-5-haiku-20241022'  => 'Claude 3.5 Haiku',
			'claude-3-5-sonnet-20240620' => 'Claude 3.5 Sonnet (Old)',
			'claude-3-haiku-20240307'    => 'Claude 3 Haiku',
			'claude-3-opus-20240229'     => 'Claude 3 Opus',
			'claude-3-sonnet-20240229'   => 'Claude 3 Sonnet',
		),
		'gemini'    => array(
			'gemini-2.5-pro'                 => 'Gemini 2.5 Pro',
			'gemini-2.5-flash'               => 'Gemini 2.5 Flash',
			'gemini-2.0-flash'               => 'Gemini 2.0 Flash',
			'gemini-2.0-flash-lite'          => 'Gemini 2.0 Flash-Lite',
			'gemini-1.5-pro'                 => 'Gemini 1.5 Pro',
			'gemini-1.5-flash'               => 'Gemini 1.5 Flash',
			'gemini-1.5-flash-8b'            => 'Gemini 1.5 Flash-8B',
		),
	);

	return $models;
}