import React, { useState, useRef } from 'react';
import {
	MainContainer,
	ChatContainer,
	MessageList,
	Message,
	MessageInput,
	TypingIndicator
} from '@chatscope/chat-ui-kit-react';
import '@chatscope/chat-ui-kit-styles/dist/default/styles.min.css';

const { data, plugins, editor, components } = wp;
const { useSelect, useDispatch } = data;
const { Panel, PanelBody } = components;
const { PluginSidebar, PluginSidebarMoreMenuItem } = editor;
const { registerPlugin } = plugins;

/**
 * AI Editor Chat Component
 */
const EditorChatComponent = () => {
	const [messages, setMessages] = useState([
		{
			message: "Hi! I'm your AI editor assistant. I can help you improve your content. Try asking me to make something more engaging, add a conclusion, or fix the tone.",
			sentTime: "just now",
			sender: "AI Assistant",
			direction: "incoming"
		}
	]);
	const [isTyping, setIsTyping] = useState(false);
	const [inputValue, setInputValue] = useState('');
	const [selectedModel, setSelectedModel] = useState('');
	const [selectedProvider, setSelectedProvider] = useState('');
	const messageListRef = useRef(null);

	// Initialize model selection from session storage or defaults
	React.useEffect(() => {
		const savedModel = sessionStorage.getItem('saiap-selected-model');
		const savedProvider = sessionStorage.getItem('saiap-selected-provider');
		
		if (savedModel && savedProvider) {
			setSelectedModel(savedModel);
			setSelectedProvider(savedProvider);
		} else {
			// Use current defaults
			setSelectedModel(window.saiapEditorChat.currentModel);
			setSelectedProvider(window.saiapEditorChat.currentProvider);
		}
	}, []);

	// Get current post content using WordPress data store
	const { postContent, postId } = useSelect((select) => {
		const editor = select('core/editor');
		const post = editor.getCurrentPost();
		return {
			postContent: editor.getEditedPostContent(),
			postId: post ? post.id : 0
		};
	}, []);

	// Get dispatch functions for updating post content
	const { editPost: updatePost } = useDispatch('core/editor');

	/**
	 * Create flattened model options for the dropdown
	 */
	const getModelOptions = () => {
		const models = window.saiapEditorChat.availableModels;
		const options = [];
		
		// Create options in format "Provider: Model Name"
		Object.entries(models).forEach(([provider, providerModels]) => {
			const providerName = provider.charAt(0).toUpperCase() + provider.slice(1);
			Object.entries(providerModels).forEach(([modelId, modelName]) => {
				options.push({
					value: `${provider}:${modelId}`,
					label: `${providerName}: ${modelName}`,
					provider: provider,
					model: modelId
				});
			});
		});
		
		return options;
	};

	/**
	 * Handle model selection change
	 */
	const handleModelChange = (event) => {
		const [provider, model] = event.target.value.split(':');
		setSelectedProvider(provider);
		setSelectedModel(model);
		
		// Save to session storage
		sessionStorage.setItem('saiap-selected-provider', provider);
		sessionStorage.setItem('saiap-selected-model', model);
	};

	/**
	 * Handle sending a message
	 */
	const handleSend = async (message) => {
		if (!message.trim()) {
			return;
		}

		// Clear input
		setInputValue('');

		// Add user message
		const userMessage = {
			message: message,
			sentTime: "just now",
			sender: "You",
			direction: "outgoing"
		};

		setMessages(prevMessages => [...prevMessages, userMessage]);
		setIsTyping(true);

		try {
			// Send request to backend
			const formData = new FormData();
			formData.append('action', 'saiap_chat_message');
			formData.append('nonce', window.saiapEditorChat.nonce);
			formData.append('message', message);
			formData.append('content', postContent);
			formData.append('post_id', postId);
			formData.append('provider', selectedProvider);
			formData.append('model', selectedModel);

			const response = await fetch(window.saiapEditorChat.ajaxurl, {
				method: 'POST',
				body: formData
			});

			const data = await response.json();

			if (data.success) {
				const aiMessage = {
					message: data.data.chat_message,
					sentTime: "just now",
					sender: "AI Assistant",
					direction: "incoming"
				};
				setMessages(prevMessages => [...prevMessages, aiMessage]);

				// Check if the AI made any edits
				if (data.data.has_edit && data.data.edited_content) {
					// Update post content with AI edits
					updatePost({ content: data.data.edited_content });

					// Show a separate "Post edited" message
					const editConfirmation = {
						message: "Post edited.",
						sentTime: "just now",
						sender: "System",
						direction: "incoming"
					};
					setMessages(prevMessages => [...prevMessages, editConfirmation]);
				}
			} else {
				// Add error message
				const errorMessage = {
					message: data.data?.message || window.saiapEditorChat.i18n.errorGeneral,
					sentTime: "just now",
					sender: "AI Assistant",
					direction: "incoming"
				};

				setMessages(prevMessages => [...prevMessages, errorMessage]);
			}
		} catch (error) {
			console.error('Chat error:', error);
			
			// Add error message
			const errorMessage = {
				message: window.saiapEditorChat.i18n.errorConnection,
				sentTime: "just now",
				sender: "AI Assistant",
				direction: "incoming"
			};

			setMessages(prevMessages => [...prevMessages, errorMessage]);
		} finally {
			setIsTyping(false);
		}
	};

	/**
	 * Handle input change
	 */
	const handleInputChange = (innerHtml, textContent) => {
		setInputValue(textContent);
	};

	/**
	 * Handle key down in input
	 */
	const handleKeyDown = (event) => {
		if (event.key === 'Enter' && !event.shiftKey) {
			event.preventDefault();
			handleSend(inputValue);
		}
		// Allow Shift+Enter to create new line (default behavior)
	};

	return (
		<PanelBody 
			title={window.saiapEditorChat.i18n.chatTitle} 
			initialOpen={true}
		>
			<div className="saiap-chat-body-wrapper">
				<MainContainer>
					<ChatContainer>
						<MessageList 
							ref={messageListRef}
							typingIndicator={isTyping ? <TypingIndicator content={window.saiapEditorChat.i18n.thinking} /> : null}
						>
							{messages.map((message, i) => (
								<Message 
									key={i} 
									model={message}
								/>
							))}
						</MessageList>
						<MessageInput 
							placeholder={window.saiapEditorChat.i18n.placeholder}
							onSend={handleSend}
							onChange={handleInputChange}
							onKeyDown={handleKeyDown}
							value={inputValue}
							disabled={isTyping}
							attachButton={false}
							sendButton={true}
							style={{
								fontSize: "14px"
							}}
						/>
					</ChatContainer>
				</MainContainer>
			</div>
			{/* Model Selection Dropdown */}
			<div className="saiap-model-selector" style={{
				marginBottom: '16px',
				padding: '12px',
				backgroundColor: '#f6f7f7',
				border: '1px solid #ddd',
				borderRadius: '4px'
			}}>
				<select 
					id="saiap-model-select"
					value={`${selectedProvider}:${selectedModel}`}
					onChange={handleModelChange}
					style={{
						width: '100%',
						padding: '2px 8px',
						fontSize: '12px',
						border: '1px solid #8c8f94',
						borderRadius: '3px',
						backgroundColor: '#fff'
					}}
				>
					{getModelOptions().map((option) => (
						<option key={option.value} value={option.value}>
							{option.label}
						</option>
					))}
				</select>
			</div>
			<div style={{ marginTop: "10px", fontSize: "12px !important", color: "#666", "marginLeft": "0.75rem", "marginRight": "0.75rem" }}>
				<p style={{ marginTop: "5px" }}>
					<em>Try "Make this more engaging" or "Add a conclusion paragraph"</em>
				</p>
			</div>
		</PanelBody>
	);
};

/**
 * Register the plugin
 */
const EditorChatPlugin = () => {
	return (
		<>
			<PluginSidebarMoreMenuItem
				target="saiap-editor-chat-sidebar"
				icon="format-chat"
			>
				{window.saiapEditorChat.i18n.toggleChat}
			</PluginSidebarMoreMenuItem>
			<PluginSidebar
				name="saiap-editor-chat-sidebar"
				title={window.saiapEditorChat.i18n.chatTitle}
				icon="format-chat"
			>
				<div className="saiap-editor-chat-wrapper">
					<EditorChatComponent />
				</div>
			</PluginSidebar>
		</>
	);
};

// Register the plugin with WordPress
registerPlugin('saiap-editor-chat', {
	render: EditorChatPlugin,
	icon: 'format-chat'
});

// Export for potential testing
export default EditorChatComponent;