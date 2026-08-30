<?php return array(
    'root' => array(
        'name' => 'carticy/checkout-shield',
        'pretty_version' => 'dev-master',
        'version' => 'dev-master',
        'reference' => 'e5da4a6ff6781165279a764044cdbeaf1e47349b',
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
            'reference' => 'e5da4a6ff6781165279a764044cdbeaf1e47349b',
            'type' => 'wordpress-plugin',
            'install_path' => __DIR__ . '/../../',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
        'freemius/wordpress-sdk' => array(
            'pretty_version' => '2.13.4',
            'version' => '2.13.4.0',
            'reference' => 'fa43eb92ae9dffa0d9f5ae11b5a1739bd7222308',
            'type' => 'library',
            'install_path' => __DIR__ . '/../freemius/wordpress-sdk',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
    ),
);
