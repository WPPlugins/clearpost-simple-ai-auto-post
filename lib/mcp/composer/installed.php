<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
return array(
    'root' => array(
        'name' => 'purposego/simple-ai-auto-post',
        'pretty_version' => '1.0.0+no-version-set',
        'version' => '1.0.0.0',
        'reference' => null,
        'type' => 'wordpress-plugin',
        'install_path' => __DIR__ . '/../../',
        'aliases' => array(),
        'dev' => false,
    ),
    'versions' => array(
        'purposego/simple-ai-auto-post' => array(
            'pretty_version' => '1.0.0+no-version-set',
            'version' => '1.0.0.0',
            'reference' => null,
            'type' => 'wordpress-plugin',
            'install_path' => __DIR__ . '/../../',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
        'wordpress/mcp-adapter' => array(
            'pretty_version' => 'v0.5.0',
            'version' => '0.5.0.0',
            'reference' => '7bfc49f46b3ea7544dded49d5a606089f825a80b',
            'type' => 'wordpress-plugin',
            'install_path' => __DIR__ . '/../wordpress/mcp-adapter',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
        'wordpress/php-mcp-schema' => array(
            'pretty_version' => 'v0.1.2',
            'version' => '0.1.2.0',
            'reference' => '95df8a50a3bd54f6b7c4869c6e2185db380d4d63',
            'type' => 'library',
            'install_path' => __DIR__ . '/../wordpress/php-mcp-schema',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
    ),
);
