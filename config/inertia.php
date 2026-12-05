<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Page Components
    |--------------------------------------------------------------------------
    |
    | Inertia 的默认值是 `resources/js/pages`（全小写），而本项目的目录是
    | `resources/js/Pages`。Windows 的文件系统大小写不敏感，所以本地一直正常；
    | 但 Linux（CI 与生产）是敏感的，`FileViewFinder` 会一个页面都找不到 ——
    | 表现为所有 Inertia 断言报 "page component file [Home] does not exist"。
    |
    | 这里显式写成真实目录，别依赖操作系统的宽容。
    |
    */

    'pages' => [

        'ensure_pages_exist' => false,

        'paths' => [
            resource_path('js/Pages'),
        ],

        'extensions' => [
            'js',
            'jsx',
            'svelte',
            'ts',
            'tsx',
            'vue',
        ],

    ],

];
