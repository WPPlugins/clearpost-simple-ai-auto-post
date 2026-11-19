<?php

declare(strict_types=1);

namespace WP\McpSchema\Common\JsonRpc\Union; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Bundled wordpress/php-mcp-schema keeps its own namespace.

use WP\McpSchema\Common\JsonRpc\Union\JSONRPCMessageInterface;

/**
 * A response to a request, containing either the result or error.
 *
 * Union type members:
 * - JSONRPCResultResponse
 * - JSONRPCErrorResponse
 *
 * @mcp-domain Common
 * @mcp-subdomain JsonRpc
 * @mcp-version 2025-11-25
 */
interface JSONRPCResponseInterface extends JSONRPCMessageInterface
{
}
