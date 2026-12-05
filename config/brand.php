<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Site Presets
    |--------------------------------------------------------------------------
    |
    | The colour themes an operator can pick in the admin settings page. Each
    | one only moves the tokens the design system already exposes, so a new
    | preset is a data change rather than a CSS change — and none of them can
    | break the layout, because spacing, radii and typography are untouched.
    |
    | `ink_950` / `ink_900` are the page and panel backgrounds, `flare` is the
    | primary action colour, `signal` is the "healthy / paid" colour. Keep
    | `theme_color` in step with `ink_950`: mobile browsers paint their chrome
    | with it.
    |
    */

    'default_preset' => 'console',

    'presets' => [
        'console' => [
            'label' => '控制台',
            'flare' => '#ff8a4c',
            'flare_deep' => '#e2703a',
            'signal' => '#37d6a8',
            'ink_950' => '#071215',
            'ink_900' => '#0b1a1e',
            'theme_color' => '#071215',
        ],
        'ocean' => [
            'label' => '深海',
            'flare' => '#4aa8ff',
            'flare_deep' => '#2f8ee0',
            'signal' => '#35e0c8',
            'ink_950' => '#061019',
            'ink_900' => '#0a1a28',
            'theme_color' => '#061019',
        ],
        'ember' => [
            'label' => '熔岩',
            'flare' => '#ff5f57',
            'flare_deep' => '#d9423b',
            'signal' => '#f5c451',
            'ink_950' => '#100b0b',
            'ink_900' => '#1b1112',
            'theme_color' => '#100b0b',
        ],
        'mono' => [
            'label' => '素白',
            'flare' => '#e8f1f2',
            'flare_deep' => '#c2d0d2',
            'signal' => '#8fa9b0',
            'ink_950' => '#0a0d0e',
            'ink_900' => '#111718',
            'theme_color' => '#0a0d0e',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Site Icon
    |--------------------------------------------------------------------------
    |
    | Uploads land in `public/brand/` rather than on the `public` disk: the
    | installer never runs `storage:link`, so a symlinked disk would 404 on a
    | freshly installed panel. The directory is written at runtime, ignored by
    | git, and excluded from release packages.
    |
    */

    'icon_path' => 'brand',

    'icon_max_kb' => 512,

];
