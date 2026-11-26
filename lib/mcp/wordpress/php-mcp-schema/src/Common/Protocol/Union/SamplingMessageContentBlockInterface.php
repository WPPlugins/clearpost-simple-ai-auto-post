<?php

declare(strict_types=1);

namespace WP\McpSchema\Common\Protocol\Union; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Bundled wordpress/php-mcp-schema keeps its own namespace.

/**
 * Union type members:
 * - TextContent
 * - ImageContent
 * - AudioContent
 * - ToolUseContent
 * - ToolResultContent
 *
 * @mcp-domain Common
 * @mcp-subdomain Protocol
 * @mcp-version 2025-11-25
 */
interface SamplingMessageContentBlockInterface
{
    /**
     * Converts the instance to an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
