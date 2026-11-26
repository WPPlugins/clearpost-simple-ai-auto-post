<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
return array(
    'root' => array(
        'name' => 'clearpost/abilities-bundle-tmp',
        'pretty_version' => '1.0.0+no-version-set',
        'version' => '1.0.0.0',
        'reference' => null,
        'type' => 'library',
        'install_path' => __DIR__ . '/../../',
        'aliases' => array(),
        'dev' => false,
    ),
    'versions' => array(
        'clearpost/abilities-bundle-tmp' => array(
            'pretty_version' => '1.0.0+no-version-set',
            'version' => '1.0.0.0',
            'reference' => null,
            'type' => 'library',
            'install_path' => __DIR__ . '/../../',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
        'wordpress/abilities-api' => array(
            'pretty_version' => 'v0.5.0-rc',
            'version' => '0.5.0.0-RC',
            'reference' => 'b2a53856c1ce0919539dbdc120c864a14de00384',
            'type' => 'library',
            'install_path' => __DIR__ . '/../wordpress/abilities-api',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
    ),
);
