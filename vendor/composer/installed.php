<?php return array(
    'root' => array(
        'name' => 'carticy/checkout-shield',
        'pretty_version' => 'dev-master',
        'version' => 'dev-master',
        'reference' => 'e5154a4318e6c8b17d0248ba9f384be695fc8e98',
        'type' => 'wordpress-plugin',
        'install_path' => __DIR__ . '/../../',
        'aliases' => array(),
        'dev' => false,
    ),
    'versions' => array(
        'carticy/admin-ui' => array(
            'pretty_version' => 'dev-master',
            'version' => 'dev-master',
            'reference' => '81173ffb0dc9f7f740d0a538acb8b4855e3d36c6',
            'type' => 'library',
            'install_path' => __DIR__ . '/../carticy/admin-ui',
            'aliases' => array(
                0 => '1.0.x-dev',
            ),
            'dev_requirement' => false,
        ),
        'carticy/checkout-shield' => array(
            'pretty_version' => 'dev-master',
            'version' => 'dev-master',
            'reference' => 'e5154a4318e6c8b17d0248ba9f384be695fc8e98',
            'type' => 'wordpress-plugin',
            'install_path' => __DIR__ . '/../../',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
        'freemius/wordpress-sdk' => array(
            'pretty_version' => '2.13.5',
            'version' => '2.13.5.0',
            'reference' => '0875c4ee3c941572f44d60cb2a687c54295db3d7',
            'type' => 'library',
            'install_path' => __DIR__ . '/../freemius/wordpress-sdk',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
    ),
);
