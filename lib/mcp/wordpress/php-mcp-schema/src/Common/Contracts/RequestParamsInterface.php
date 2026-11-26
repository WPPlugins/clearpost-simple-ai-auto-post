<?php

declare(strict_types=1);

namespace WP\McpSchema\Common\Contracts; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Bundled wordpress/php-mcp-schema keeps its own namespace.

/**
 * Interface for types that extend RequestParams.
 *
 * This interface is auto-generated from TypeScript extends metadata.
 * Types implementing this interface: TaskAugmentedRequestParams, InitializeRequestParams, PaginatedRequestParams, ResourceRequestParams, ReadResourceRequestParams, SubscribeRequestParams, UnsubscribeRequestParams, GetPromptRequestParams, CallToolRequestParams, SetLevelRequestParams, CreateMessageRequestParams, CompleteRequestParams, ElicitRequestFormParams, ElicitRequestURLParams
 *
 * @mcp-version 2025-11-25
 */
interface RequestParamsInterface extends WithArrayTransformationInterface
{
}
